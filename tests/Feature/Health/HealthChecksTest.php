<?php

namespace Tests\Feature\Health;

use App\Health\AiProviderCheck;
use App\Health\SmtpCheck;
use App\Providers\AppServiceProvider;
use App\Services\AiConfigService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Spatie\Health\Enums\Status;
use Spatie\Health\Facades\Health;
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

        foreach (['Database', 'UsedDiskSpace', 'Smtp', 'AiProvider'] as $name) {
            $this->assertContains($name, $names);
        }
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
        $events = collect(app(Schedule::class)->events())->map->command->implode("\n");

        $this->assertStringContainsString('health:check', $events);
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
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => $port]);

        $result = SmtpCheck::new()->run();

        $this->assertSame(Status::ok(), $result->status, $result->notificationMessage);
    }

    public function test_smtp_check_fails_when_connection_is_refused(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => $port]);

        $result = SmtpCheck::new()->timeout(2)->run();

        $this->assertSame(Status::failed(), $result->status);
        $this->assertStringContainsString('connection failed', $result->notificationMessage);
    }

    public function test_smtp_check_fails_when_host_is_missing(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '']);

        $this->assertSame(Status::failed(), SmtpCheck::new()->run()->status);
    }

    public function test_smtp_check_accepts_bare_final_reply_line(): void
    {
        $port = $this->startFakeSmtpServer(ehloReply: "250-test\r\n250\r\n");
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => $port]);

        $started = microtime(true);
        $result = SmtpCheck::new()->timeout(3)->run();

        $this->assertSame(Status::ok(), $result->status, $result->notificationMessage);
        $this->assertLessThan(2, microtime(true) - $started, 'Bare "250" line must end the reply without waiting for the timeout.');
    }

    public function test_ai_provider_check_is_skipped_when_not_configured(): void
    {
        $this->mockAiService(configured: false);

        $this->assertSame('skipped', AiProviderCheck::new()->run()->shortSummary);
    }

    public function test_ai_provider_check_reports_provider_failure(): void
    {
        $this->mockAiService(configured: true, test: [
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
        $this->mockAiService(configured: true, test: [
            'ok' => true,
            'message' => 'ok',
            'latency_ms' => 250,
            'provider' => 'openrouter',
            'model' => 'openai/gpt-4.1-mini',
        ]);

        $this->assertSame(Status::ok(), AiProviderCheck::new()->run()->status);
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

    private function mockAiService(bool $configured, ?array $test = null): void
    {
        $mock = Mockery::mock(AiConfigService::class);
        $mock->shouldReceive('isConfigured')->andReturn($configured);

        if ($test !== null) {
            $mock->shouldReceive('testConnection')->andReturn($test);
        }

        $this->app->instance(AiConfigService::class, $mock);
    }

    private function startFakeSmtpServer(string $ehloReply = "250-test\r\n250 PIPELINING\r\n"): int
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
fgets($client);
PHP;

        $this->serverProcess = proc_open([PHP_BINARY, '-r', $script, (string) $port, base64_encode($ehloReply)], [], $pipes);
        usleep(300_000);

        return $port;
    }
}
