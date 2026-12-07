<?php

namespace Tests\Feature;

use App\Ai\Agents\AiConnectionTestAgent;
use App\Models\AiRateLimit;
use App\Models\Company;
use App\Models\Config;
use App\Models\Scopes\FiscalYearScope;
use App\Models\User;
use App\Services\AiConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ManagementAiSettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create();
        $this->admin->givePermissionTo(Permission::firstOrCreate(['name' => 'access-super-admin-panel']));
    }

    public function test_non_admin_cannot_access_ai_settings(): void
    {
        $regularUser = User::factory()->create();

        $this->actingAs($regularUser)
            ->get(route('management.ai-settings.index'))
            ->assertForbidden();

        $this->actingAs($regularUser)
            ->put(route('management.ai-settings.update'), [])
            ->assertForbidden();
    }

    public function test_admin_can_view_and_update_ai_settings_and_token_is_encrypted(): void
    {
        $this->actingAs($this->admin)
            ->get(route('management.ai-settings.index'))
            ->assertOk()
            ->assertSee(route('management.ai-settings.update'), false)
            ->assertSee(route('management.ai-settings.rate-limits.store'), false)
            ->assertSee('runConnectionTest()', false)
            ->assertSee('ai_provider', false)
            ->assertSee('ai_base_url', false)
            ->assertSee('ai_api_token', false);

        $this->actingAs($this->admin)
            ->put(route('management.ai-settings.update'), [
                'ai_enabled' => '1',
                'ai_provider' => 'openai-compatible',
                'ai_model' => 'gpt-4.1-mini',
                'ai_base_url' => 'https://proxy.example.com/v1',
                'ai_api_token' => 'sk-secret-token-9999',
                'ai_default_user_daily_tokens' => 40000,
                'ai_default_company_daily_tokens' => 250000,
                'ai_default_rpm' => 20,
            ])
            ->assertRedirect(route('management.ai-settings.index'));

        $storedToken = Config::withoutGlobalScope(FiscalYearScope::class)
            ->whereNull('fiscal_year_id')
            ->where('key', 'ai_api_token')
            ->value('value');

        $this->assertNotNull($storedToken);
        $this->assertNotSame('sk-secret-token-9999', $storedToken);
        $this->assertSame('sk-secret-token-9999', Crypt::decryptString($storedToken));

        $settings = app(AiConfigService::class)->all();
        $this->assertTrue($settings['enabled']);
        $this->assertSame('openai-compatible', $settings['provider']);
        $this->assertSame('gpt-4.1-mini', $settings['model']);
        $this->assertSame('https://proxy.example.com/v1', $settings['base_url']);
        $this->assertTrue($settings['has_token']);
        $this->assertSame('sk-s••••••••9999', $settings['masked_token']);
        $this->assertSame(40000, $settings['default_user_daily_tokens']);
        $this->assertSame(250000, $settings['default_company_daily_tokens']);
        $this->assertSame(20, $settings['default_rpm']);

        // Updating settings with an empty token preserves the saved encrypted token.
        $this->actingAs($this->admin)
            ->put(route('management.ai-settings.update'), [
                'ai_enabled' => '1',
                'ai_provider' => 'openai',
                'ai_model' => 'gpt-4.1',
                'ai_base_url' => '',
                'ai_api_token' => '',
                'ai_default_user_daily_tokens' => 50000,
                'ai_default_company_daily_tokens' => 500000,
                'ai_default_rpm' => 15,
            ])
            ->assertRedirect(route('management.ai-settings.index'));

        $updatedToken = Config::withoutGlobalScope(FiscalYearScope::class)
            ->whereNull('fiscal_year_id')
            ->where('key', 'ai_api_token')
            ->value('value');

        $this->assertSame('sk-secret-token-9999', Crypt::decryptString($updatedToken));
    }

    public function test_admin_can_test_ai_connection(): void
    {
        AiConnectionTestAgent::fake(['OK']);

        $response = $this->actingAs($this->admin)
            ->postJson(route('management.ai-settings.test'), [
                'ai_provider' => 'openai',
                'ai_model' => 'gpt-4.1-mini',
                'ai_base_url' => 'https://proxy.example.com/v1',
                'ai_api_token' => 'sk-test-1234',
            ]);

        $response->assertOk()
            ->assertJson([
                'ok' => true,
                'provider' => 'openai',
                'model' => 'gpt-4.1-mini',
            ]);

        AiConnectionTestAgent::assertPrompted('Reply with OK.');
    }

    public function test_ai_settings_show_persian_validation_field_names(): void
    {
        $this->actingAs($this->admin)
            ->withSession(['locale' => 'fa'])
            ->putJson(route('management.ai-settings.update'), [])
            ->assertUnprocessable()
            ->assertJsonPath('errors.ai_model.0', 'فیلد مدل پیش‌فرض هوش مصنوعی الزامی است.')
            ->assertJsonPath('errors.ai_default_rpm.0', 'فیلد حداکثر درخواست پیش‌فرض در دقیقه الزامی است.');
    }

    public function test_test_connection_reports_missing_token_cleanly(): void
    {
        $response = $this->actingAs($this->admin)
            ->postJson(route('management.ai-settings.test'), [
                'ai_provider' => 'openai',
                'ai_model' => 'gpt-4.1-mini',
                'ai_api_token' => '',
            ]);

        $response->assertStatus(422)
            ->assertJson([
                'ok' => false,
                'provider' => 'openai',
            ]);
    }

    public function test_admin_can_create_update_and_delete_per_company_and_per_user_rate_limits(): void
    {
        $company = Company::factory()->create();
        $targetUser = User::factory()->create();

        $this->actingAs($this->admin)
            ->post(route('management.ai-settings.rate-limits.store'), [
                'company_id' => $company->id,
                'user_id' => $targetUser->id,
                'daily_token_limit' => 120000,
                'requests_per_minute' => 25,
                'is_enabled' => '1',
            ])
            ->assertRedirect(route('management.ai-settings.index'));

        $limit = AiRateLimit::query()
            ->where('company_id', $company->id)
            ->where('user_id', $targetUser->id)
            ->firstOrFail();

        $this->assertSame(120000, $limit->daily_token_limit);
        $this->assertSame(25, $limit->requests_per_minute);
        $this->assertTrue($limit->is_enabled);

        // Re-submitting same scope updates existing record rather than duplicating.
        $this->actingAs($this->admin)
            ->post(route('management.ai-settings.rate-limits.store'), [
                'company_id' => $company->id,
                'user_id' => $targetUser->id,
                'daily_token_limit' => 80000,
                'requests_per_minute' => 10,
                'is_enabled' => '0',
            ])
            ->assertRedirect(route('management.ai-settings.index'));

        $this->assertSame(1, AiRateLimit::count());
        $limit->refresh();
        $this->assertSame(80000, $limit->daily_token_limit);
        $this->assertFalse($limit->is_enabled);

        $this->actingAs($this->admin)
            ->delete(route('management.ai-settings.rate-limits.destroy', $limit))
            ->assertRedirect(route('management.ai-settings.index'));

        $this->assertDatabaseMissing('ai_rate_limits', ['id' => $limit->id]);
    }
}
