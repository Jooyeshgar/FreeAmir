<?php

namespace Tests\Feature;

use App\Models\AiTokenUsage;
use App\Models\Company;
use App\Models\User;
use App\Services\AiChatLogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ManagementAiUsageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create();
        $this->admin->givePermissionTo(Permission::firstOrCreate(['name' => 'access-super-admin-panel']));
        $this->member = User::factory()->create(['name' => 'Ali Member']);
        $this->company = Company::factory()->create(['name' => 'Acme Co']);
    }

    private function usage(int $prompt, int $completion, ?string $date = null): void
    {
        AiTokenUsage::create([
            'user_id' => $this->member->id,
            'company_id' => $this->company->id,
            'provider' => 'openai',
            'model' => 'gpt-4.1-mini',
            'prompt_tokens' => $prompt,
            'completion_tokens' => $completion,
            'total_tokens' => $prompt + $completion,
            'usage_date' => $date ?? today()->toDateString(),
        ]);
    }

    private function conversation(string $question, string $answer): string
    {
        $id = (string) Str::uuid();
        app(AiChatLogService::class)->logExchange(
            $id, $this->member, $this->company->id, null, $question, $answer,
            [['name' => 'list_invoices', 'arguments' => ['status' => 'unapproved'], 'successful' => true, 'result' => '{"data":[]}']],
            100, 20,
        );

        return $id;
    }

    public function test_non_admin_cannot_view_usage_or_conversations(): void
    {
        $id = $this->conversation('hello', 'hi');

        $this->actingAs($this->member)->get(route('management.ai-usage.index'))->assertForbidden();
        $this->actingAs($this->member)->get(route('management.ai-usage.show', $id))->assertForbidden();
    }

    public function test_admin_sees_totals_per_user_and_filters_by_range(): void
    {
        $this->usage(100, 50);
        $this->usage(10, 5, today()->subDays(40)->toDateString());

        $recent = $this->actingAs($this->admin)->get(route('management.ai-usage.index', ['range' => '7d']));
        $recent->assertOk()
            ->assertSee('Ali Member')
            ->assertSee('Acme Co')
            ->assertSee('data-ai-usage-totals', false)
            ->assertDontSee('<select name="company_id"', false)
            ->assertDontSee('<select name="user_id"', false)
            ->assertSee('name="company_id"', false)
            ->assertSee('name="user_id"', false)
            ->assertSee('searchSelect(', false);
        $this->assertSame(1, substr_count($recent->getContent(), 'data-usage-user-row'));
        $recent->assertSee(localizeNumber('150'))->assertDontSee(localizeNumber('165'));

        $this->actingAs($this->admin)->get(route('management.ai-usage.index', ['range' => 'all']))
            ->assertOk()->assertSee(localizeNumber('165'));
    }

    public function test_admin_can_list_and_read_a_stored_conversation_with_escaped_markdown(): void
    {
        $id = $this->conversation('Show invoices', "**Done** <script>alert(1)</script>\n\n- item");

        $this->actingAs($this->admin)->get(route('management.ai-usage.index'))
            ->assertOk()
            ->assertSee('data-conversation-row', false)
            ->assertSee(route('management.ai-usage.show', $id), false)
            ->assertSee(localizeNumber('120'));

        $this->actingAs($this->admin)->get(route('management.ai-usage.show', $id))
            ->assertOk()
            ->assertSee('Show invoices')
            ->assertSee('list_invoices')
            ->assertSee('data-ai-tool-call', false)
            ->assertSee('unapproved')
            ->assertSee('{&quot;data&quot;:[]}', false)
            ->assertSee('<strong>Done</strong>', false)
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_unknown_conversation_returns_not_found(): void
    {
        $this->actingAs($this->admin)->get(route('management.ai-usage.show', (string) Str::uuid()))->assertNotFound();
    }
}
