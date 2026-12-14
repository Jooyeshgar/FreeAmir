<?php

namespace Tests\Feature\Health;

use App\Health\AiProviderCheck;
use App\Health\SmtpCheck;
use App\Providers\AppServiceProvider;
use App\Services\AiConfigService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;
use Spatie\Health\Enums\Status;
use Spatie\Health\Facades\Health;
use Spatie\Health\ResultStores\EloquentHealthResultStore;
use Tests\TestCase;

class HealthChecksTest extends TestCase
{
    use RefreshDatabase;

    /** @var resource|null */
    private $serverProcess = null;

    protected function tearDown(): void
    {
        if (is_resource($this->serverProcess)) {
            proc_terminate($this->serverProcess);
            proc_close($this->serverProcess);
        }

        parent::tearDown();
    }

    public function test_expected_checks_are_registered(): void
    {
        $names = collect(Health::registeredChecks())->map->getName()->all();

        foreach (['Database', 'UsedDiskSpace', 'Smtp'] as $name) {
            $this->assertContains($name, $names);
        }
    }

    public function test_ai_provider_probe_is_registered_only_when_opted_in(): void
    {
        $this->assertNotContains('AiProvider', collect(Health::registeredChecks())->map->getName()->all());

        config(['health.ai_provider_probe_enabled' => true]);
        $this->refreshApplicationChecks();

        $this->assertContains('AiProvider', $this->runnableCheckNames());
    }

    public function test_environment_and_debug_checks_run_only_when_expected_environment_is_set(): void
    {
        $this->assertNotContains('Environment', $this->runnableCheckNames());

        config(['health.expected_environment' => 'production']);
        $this->refreshApplicationChecks();

        $this->assertContains('Environment', $this->runnableCheckNames());
        $this->assertContains('DebugMode', $this->runnableCheckNames());
    }

    public function test_health_check_command_is_scheduled(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains($event->command ?? '', 'health:check'));

        $this->assertNotNull($event);
        $this->assertSame('*/5 * * * *', $event->expression);
    }

    public function test_health_history_migration_can_be_rolled_back(): void
    {
        config([
            'database.connections.health_test' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'health.result_stores.'.EloquentHealthResultStore::class.'.connection' => 'health_test',
        ]);
        $migration = require database_path('migrations/2026_12_09_173734_create_health_tables.php');
        $schema = Schema::connection('health_test');
        $table = EloquentHealthResultStore::getHistoryItemInstance()->getTable();

        $migration->up();
        $this->assertTrue($schema->hasTable($table));
        $migration->down();
        $this->assertFalse($schema->hasTable($table));
    }

    public function test_smtp_failure_is_logged_even_after_an_unrelated_warning(): void
    {
        config([
            'cache.default' => 'array',
            'health.notifications.enabled' => true,
            'mail.default' => 'smtp',
            'mail.mailers.smtp.url' => null,
            'mail.mailers.smtp.host' => '',
        ]);
        $disk = new class extends Check
        {
            public function run(): Result
            {
                return Result::make()->warning('Disk space is low.');
            }
        };
        $disk->name('Disk');

        Log::shouldReceive('log')->once()->with('warning', 'Health check {check}: {status}', [
            'check' => 'Disk',
            'status' => 'warning',
            'message' => 'Disk space is low.',
        ]);

        Log::shouldReceive('log')->once()->with('error', 'Health check {check}: {status}', [
            'check' => 'Smtp',
            'status' => 'failed',
            'message' => 'SMTP host is not configured (MAIL_HOST).',
        ]);

        $this->freezeTime(function () use ($disk) {
            Health::clearChecks();
            Health::checks([$disk]);
            $this->artisan('health:check', ['--do-not-store-results' => true])->assertSuccessful();

            $this->travel(5)->minutes();
            Health::clearChecks();
            Health::checks([SmtpCheck::new()]);
            $this->artisan('health:check', ['--do-not-store-results' => true])->assertSuccessful();
        });
    }

    public function test_smtp_check_is_skipped_for_non_smtp_mailer(): void
    {
        config(['mail.default' => 'log']);

        $result = SmtpCheck::new()->run();

        $this->assertSame(Status::ok(), $result->status);
        $this->assertSame('skipped', $result->shortSummary);
    }

    public function test_smtp_check_passes_against_a_server_that_answers_ehlo(): void
    {
        $port = $this->startFakeSmtpServer();
        $this->configureFakeSmtp($port);

        $result = SmtpCheck::new()->run();

        $this->assertSame(Status::ok(), $result->status, $result->notificationMessage);
    }

    public function test_smtp_check_fails_when_connection_is_refused(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $this->configureFakeSmtp($port);

        $result = SmtpCheck::new()->timeout(2)->run();

        $this->assertSame(Status::failed(), $result->status);
        $this->assertStringContainsString('connection failed', $result->notificationMessage);
    }

    public function test_smtp_check_fails_when_host_is_missing(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.url' => null, 'mail.mailers.smtp.host' => '']);

        $this->assertSame(Status::failed(), SmtpCheck::new()->run()->status);
    }

    public function test_smtp_check_accepts_bare_final_reply_line(): void
    {
        $port = $this->startFakeSmtpServer(ehloReply: "250-test\r\n250\r\n");
        $this->configureFakeSmtp($port);

        $started = microtime(true);
        $result = SmtpCheck::new()->timeout(3)->run();

        $this->assertSame(Status::ok(), $result->status, $result->notificationMessage);
        $this->assertLessThan(2, microtime(true) - $started, 'Bare "250" line must end the reply without waiting for the timeout.');
    }

    public function test_smtp_check_fails_if_required_starttls_is_unavailable(): void
    {
        $this->configureFakeSmtp($this->startFakeSmtpServer(), 'tls');

        $result = SmtpCheck::new()->run();

        $this->assertSame(Status::failed(), $result->status);
        $this->assertStringContainsString('does not offer required STARTTLS', $result->notificationMessage);
    }

    public function test_smtp_check_attempts_tls_when_the_server_accepts_starttls(): void
    {
        $port = $this->startFakeSmtpServer("250-test\r\n250-STARTTLS\r\n250 PIPELINING\r\n", "220 Ready for TLS\r\n");
        $this->configureFakeSmtp($port, 'tls');
        config(['mail.mailers.smtp.url' => "smtp://127.0.0.1:{$port}", 'mail.mailers.smtp.host' => '']);

        $result = SmtpCheck::new()->run();

        $this->assertSame(Status::failed(), $result->status);
        $this->assertStringContainsString('STARTTLS handshake failed', $result->notificationMessage);
    }

    public function test_ai_provider_check_is_skipped_when_disabled(): void
    {
        $this->mock(AiConfigService::class)
            ->shouldReceive('all')->once()->andReturn(['enabled' => false]);

        $result = AiProviderCheck::new()->run();

        $this->assertSame(Status::ok(), $result->status);
        $this->assertSame('skipped', $result->shortSummary);
    }

    public function test_enabled_openrouter_without_a_token_fails_the_probe(): void
    {
        app(AiConfigService::class)->update([
            'ai_enabled' => true,
            'ai_provider' => 'openrouter',
            'ai_model' => 'openai/gpt-4.1-mini',
            'ai_default_user_daily_tokens' => 100,
            'ai_default_company_daily_tokens' => 1000,
            'ai_default_rpm' => 10,
        ]);

        $result = AiProviderCheck::new()->run();

        $this->assertSame(Status::failed(), $result->status);
        $this->assertSame(__('API token is required for the selected provider.'), $result->notificationMessage);
    }

    public function test_ai_provider_check_reports_provider_failure(): void
    {
        $this->mockAiService([
            'ok' => false,
            'message' => 'AI connection failed: HTTP request returned status code 403',
            'latency_ms' => 12,
            'provider' => 'openrouter',
            'model' => 'openai/gpt-4.1-mini',
        ]);

        $result = AiProviderCheck::new()->run();

        $this->assertSame(Status::failed(), $result->status);
        $this->assertStringContainsString('403', $result->notificationMessage);
    }

    public function test_ai_provider_check_passes_when_provider_answers(): void
    {
        $this->mockAiService([
            'ok' => true,
            'message' => 'ok',
            'latency_ms' => 250,
            'provider' => 'openrouter',
            'model' => 'openai/gpt-4.1-mini',
        ]);

        $this->assertSame(Status::ok(), AiProviderCheck::new()->run()->status);
    }

    public function test_ai_success_cache_expires_and_is_invalidated_by_connection_changes(): void
    {
        config(['cache.default' => 'array']);

        $runtime = [
            'provider' => 'openrouter',
            'model' => 'openai/gpt-4.1-mini',
            'base_url' => null,
            'token' => 'test-key',
        ];
        $success = [
            'ok' => true,
            'message' => 'ok',
            'latency_ms' => 12,
            'provider' => $runtime['provider'],
            'model' => $runtime['model'],
        ];
        $failure = array_replace($success, ['ok' => false, 'message' => 'Invalid API key']);
        $mock = $this->mock(AiConfigService::class);
        $mock->shouldReceive('all')->andReturn(['enabled' => true]);
        $mock->shouldReceive('applyRuntimeConfig')->andReturnUsing(function () use (&$runtime) {
            return $runtime;
        });
        $mock->shouldReceive('testConnection')->times(4)->andReturn($success, $success, $failure, $failure);

        $this->freezeTime(function () use (&$runtime) {
            $check = AiProviderCheck::new();
            $this->assertSame(Status::ok(), $check->run()->status);
            $this->travel(25)->minutes();
            $this->assertSame(Status::ok(), $check->run()->status);
            $this->travel(6)->minutes();
            $this->assertSame(Status::ok(), $check->run()->status);

            $runtime['token'] = 'changed-key';
            $this->assertSame(Status::failed(), $check->run()->status);
            $this->assertSame(Status::failed(), $check->run()->status);
        });
    }

    /**
     * @return list<string>
     */
    private function runnableCheckNames(): array
    {
        return collect(Health::registeredChecks())->filter->shouldRun()->map->getName()->values()->all();
    }

    private function refreshApplicationChecks(): void
    {
        // Re-run the provider registration with the new config value.
        Health::clearChecks();
        (new AppServiceProvider($this->app))->registerHealthChecks();
    }

    private function mockAiService(array $test): void
    {
        config(['cache.default' => 'array']);

        $mock = Mockery::mock(AiConfigService::class);
        $mock->shouldReceive('all')->andReturn(['enabled' => true]);
        $mock->shouldReceive('applyRuntimeConfig')->andReturn([
            'provider' => $test['provider'],
            'model' => $test['model'],
            'base_url' => null,
            'token' => 'test-key',
        ]);
        $mock->shouldReceive('testConnection')->andReturn($test);

        $this->app->instance(AiConfigService::class, $mock);
    }

    private function configureFakeSmtp(int $port, ?string $encryption = null): void
    {
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.url' => null,
            'mail.mailers.smtp.host' => '127.0.0.1',
            'mail.mailers.smtp.port' => $port,
            'mail.mailers.smtp.encryption' => $encryption,
        ]);
    }

    private function startFakeSmtpServer(string $ehloReply = "250-test\r\n250 PIPELINING\r\n", string $startTlsReply = ''): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        $script = <<<'PHP'
$server = stream_socket_server('tcp://127.0.0.1:'.$argv[1]);
$client = stream_socket_accept($server, 10);
fwrite($client, "220 test ESMTP\r\n");
fgets($client);
fwrite($client, base64_decode($argv[2]));
if (fgets($client) === "STARTTLS\r\n") {
    fwrite($client, base64_decode($argv[3]));
}
PHP;

        $this->serverProcess = proc_open([PHP_BINARY, '-r', $script, (string) $port, base64_encode($ehloReply), base64_encode($startTlsReply)], [], $pipes);
        usleep(300_000);

        return $port;
    }
}
