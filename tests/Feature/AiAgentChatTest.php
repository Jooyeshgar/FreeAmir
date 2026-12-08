<?php

namespace Tests\Feature;

use App\Ai\Agents\AccountingAssistantAgent;
use App\Ai\Tools\McpAccountingToolAdapter;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Mcp\Tools\CreateDocumentTool;
use App\Mcp\Tools\GetInvoicesSummaryTool;
use App\Mcp\Tools\ListChequesTool;
use App\Mcp\Tools\ListInvoicesTool;
use App\Models\AiChatMessage;
use App\Models\AiConversation;
use App\Models\AiRateLimit;
use App\Models\AiTokenUsage;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Subject;
use App\Models\User;
use App\Services\AiChatLogService;
use App\Services\AiConfigService;
use App\Services\AiRateLimitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\TextResponse;
use Laravel\Ai\Tools\Request as AiToolRequest;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Helpers\SeederHelper;
use Tests\TestCase;

class AiAgentChatTest extends TestCase
{
    use RefreshDatabase, SeederHelper;

    private Company $company;

    private FiscalYear $fiscalYear;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->company = Company::factory()->create(['currency' => 'Toman']);
        $this->fiscalYear = FiscalYear::factory()->for($this->company)->create(['year' => 1405]);
        $this->user = User::factory()->create();
        $this->user->fiscalYears()->sync([$this->fiscalYear->id]);
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'ai.use']));

        $this->withCookies(['active-fiscal-year-id' => (string) $this->fiscalYear->id]);
        $_COOKIE['active-fiscal-year-id'] = (string) $this->fiscalYear->id;
        config([
            'active-fiscal-year-id' => $this->fiscalYear->id,
            'active-company-id' => $this->company->id,
            'active-company-fiscal-year' => 1405,
        ]);

        $this->importSubjects($this->fiscalYear->id);
        $this->importConfigs($this->fiscalYear->id);

        RateLimiter::clear("ai-chat:{$this->company->id}:{$this->user->id}");
    }

    private function enableAiConfig(int $userDailyTokens = 50000, int $companyDailyTokens = 500000, int $rpm = 15): void
    {
        app(AiConfigService::class)->update([
            'ai_enabled' => true,
            'ai_provider' => 'openai',
            'ai_model' => 'gpt-4.1-mini',
            'ai_base_url' => null,
            'ai_api_token' => 'sk-test-token-1234',
            'ai_default_user_daily_tokens' => $userDailyTokens,
            'ai_default_company_daily_tokens' => $companyDailyTokens,
            'ai_default_rpm' => $rpm,
        ]);
    }

    public function test_stream_returns_503_when_ai_is_not_configured(): void
    {
        $this->actingAs($this->user)
            ->postJson(route('ai.chat.stream'), ['message' => 'سلام'])
            ->assertStatus(503);
    }

    public function test_streaming_chat_works_without_api_access_and_records_token_usage(): void
    {
        $this->enableAiConfig();
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'invoices.index']));

        AccountingAssistantAgent::fake([
            new TextResponse(
                'فاکتورهای در انتظار بررسی شدند.',
                new TextUsage(inputTokens: 120, outputTokens: 45),
                new Meta('openai', 'gpt-4.1-mini'),
            ),
        ]);

        $response = $this->actingAs($this->user)
            ->post(route('ai.chat.stream'), ['message' => 'فاکتورهای پیش‌نویس را نشان بده']);

        $response->assertOk();
        $this->assertStringContainsString('text/event-stream', (string) $response->headers->get('Content-Type'));

        $body = $response->streamedContent();
        $this->assertStringContainsString('"type":"delta"', $body);
        $this->assertStringContainsString('"type":"done"', $body);
        $this->assertStringContainsString('data: [DONE]', $body);

        $this->assertDatabaseHas('ai_token_usages', [
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'fiscal_year_id' => $this->fiscalYear->id,
            'provider' => 'openai',
            'model' => 'gpt-4.1-mini',
            'prompt_tokens' => 120,
            'completion_tokens' => 45,
            'total_tokens' => 165,
        ]);

        AccountingAssistantAgent::assertPrompted('فاکتورهای پیش‌نویس را نشان بده');

        $messages = AiChatMessage::orderBy('id')->get();
        $this->assertCount(2, $messages);
        $this->assertSame(['user', 'assistant'], $messages->pluck('role')->all());
        $this->assertSame('فاکتورهای پیش‌نویس را نشان بده', $messages[0]->content);
        $this->assertSame(1, $messages->pluck('conversation_id')->unique()->count());
        $this->assertSame(165, $messages[1]->prompt_tokens + $messages[1]->completion_tokens);
        $this->assertDatabaseHas('agent_conversations', [
            'id' => $messages[0]->conversation_id,
            'participant_id' => $this->user->id,
            'company_id' => $this->company->id,
        ]);
        $this->assertSame($this->fiscalYear->id, $messages[0]->fiscal_year_id);
        $this->assertSame(
            $messages->pluck('content')->all(),
            app(ConversationStore::class)->getLatestConversationMessages($messages[0]->conversation_id, 2)->pluck('content')->all(),
        );
        $this->assertDatabaseMissing('activity_log', ['model_type' => AiConversation::class]);
        $this->assertDatabaseMissing('activity_log', ['model_type' => AiChatMessage::class]);
    }

    public function test_reset_starts_a_new_stored_conversation(): void
    {
        $this->enableAiConfig();
        AccountingAssistantAgent::fake(['پاسخ اول', 'پاسخ دوم']);

        $this->actingAs($this->user)->post(route('ai.chat.stream'), ['message' => 'یک'])->streamedContent();
        $this->actingAs($this->user)->postJson(route('ai.chat.reset'))->assertOk();
        $this->actingAs($this->user)->post(route('ai.chat.stream'), ['message' => 'دو'])->streamedContent();

        $this->assertSame(2, AiChatMessage::distinct()->count('conversation_id'));
    }

    public function test_agent_exposes_and_runs_only_tools_permitted_for_web_user_without_api_access(): void
    {
        $this->assertFalse($this->user->can('api.access'));

        $this->user->givePermissionTo([
            Permission::firstOrCreate(['name' => 'documents.create']),
            Permission::firstOrCreate(['name' => 'documents.store']),
            Permission::firstOrCreate(['name' => 'cheques.index']),
        ]);

        $agent = new AccountingAssistantAgent($this->user, $this->fiscalYear);
        $toolNames = $agent->authorizedToolNames();

        $this->assertContains('create_document', $toolNames);
        $this->assertContains('list_cheques', $toolNames);
        $this->assertNotContains('list_invoices', $toolNames);
        $this->assertNotContains('create_invoice', $toolNames);
        $this->assertNotContains('get_current_context', $toolNames);

        // User WITHOUT invoices.index is denied by ListInvoicesTool even if invoked directly.
        $listInvoicesAdapter = new McpAccountingToolAdapter(app(ListInvoicesTool::class), $this->user, $this->fiscalYear->id);
        $denied = $listInvoicesAdapter->handle(new AiToolRequest([]));
        $this->assertStringContainsString('MCP tool error:', $denied);

        // User WITH cheques.index can execute ListChequesTool and defaults to active fiscal year.
        $listChequesAdapter = new McpAccountingToolAdapter(app(ListChequesTool::class), $this->user, $this->fiscalYear->id);
        $chequesResult = $listChequesAdapter->handle(new AiToolRequest([]));
        $decoded = json_decode($chequesResult, true);
        $this->assertIsArray($decoded);
        $this->assertSame($this->fiscalYear->id, $decoded['fiscal_year_id']);
    }

    public function test_accounting_write_requires_an_exact_single_use_web_decision(): void
    {
        $this->enableAiConfig();
        $this->user->givePermissionTo([
            Permission::firstOrCreate(['name' => 'documents.create']),
            Permission::firstOrCreate(['name' => 'documents.store']),
        ]);

        $arguments = [
            'date' => jalali_to_gregorian(1405, 2, 10, '-'),
            'title' => 'Reviewed draft document',
            'rows' => [
                ['subject_id' => Subject::where('code', '040013')->firstOrFail()->id, 'debit' => 500, 'description' => 'Expense'],
                ['subject_id' => Subject::where('code', '050001')->firstOrFail()->id, 'credit' => 500, 'description' => 'Bank'],
            ],
        ];

        $directAdapter = new McpAccountingToolAdapter(app(CreateDocumentTool::class), $this->user, $this->fiscalYear->id);
        $this->assertStringContainsString('require confirmation', $directAdapter->handle(new AiToolRequest($arguments)));

        AccountingAssistantAgent::fake([
            new ToolCall('first', 'create_document', $arguments + ['confirm' => true]),
            'Review the proposed document.',
            new ToolCall('second', 'create_document', $arguments),
            'Review the proposed document.',
        ])->preventStrayPrompts();

        $this->actingAs($this->user);
        $cancelled = $this->proposeAccountingAction();
        $this->assertSame('create_document', $cancelled['name']);
        $this->assertEquals($arguments + ['fiscal_year_id' => $this->fiscalYear->id], $cancelled['arguments']);
        $this->assertDatabaseMissing('documents', ['title' => $arguments['title']]);

        $cancelledUrl = route('ai.chat.accounting-actions.decide', $cancelled['id']);
        $this->postJson($cancelledUrl, ['decision' => 'cancel'])->assertOk();
        $this->postJson($cancelledUrl, ['decision' => 'confirm'])->assertNotFound();
        $this->assertDatabaseMissing('documents', ['title' => $arguments['title']]);

        $action = $this->proposeAccountingAction();
        $actionUrl = route('ai.chat.accounting-actions.decide', $action['id']);
        $otherUser = User::factory()->create();
        $otherUser->fiscalYears()->attach($this->fiscalYear);
        $otherUser->givePermissionTo($this->user->permissions);
        $this->actingAs($otherUser)->postJson($actionUrl, ['decision' => 'confirm'])->assertNotFound();

        $this->actingAs($this->user)->postJson($actionUrl, [
            'decision' => 'confirm',
            'arguments' => ['title' => 'Unreviewed replacement'],
            'name' => 'approve_invoice',
        ])->assertOk();
        $this->postJson($actionUrl, ['decision' => 'confirm'])->assertNotFound();

        $createdDoc = Document::where('title', $arguments['title'])->sole();
        $this->assertSame($this->user->id, $createdDoc->creator_id);
        $this->assertSame($this->fiscalYear->id, $createdDoc->fiscal_year_id);
        $this->assertNull($createdDoc->approved_at);
        $this->assertDatabaseMissing('documents', ['title' => 'Unreviewed replacement']);
        $this->assertDatabaseCount('ai_token_usages', 2);
    }

    private function proposeAccountingAction(): array
    {
        $response = $this->postJson(route('ai.chat.stream'), ['message' => 'Prepare a document for review'])->assertOk();
        $sessionCookie = $response->getCookie(config('session.cookie'));
        $this->withCredentials()->withCookie($sessionCookie->getName(), $sessionCookie->getValue());
        $body = $response->streamedContent();

        $this->assertSame(1, preg_match('/^data: (\{"type":"accounting_action".+\})$/m', $body, $matches), $body);

        return json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR)['proposal'];
    }

    public function test_adapter_pins_active_fiscal_year_even_when_model_passes_another(): void
    {
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'cheques.index']));
        $other = FiscalYear::factory()->for(Company::factory()->create())->create(['year' => 1404]);
        $this->user->fiscalYears()->syncWithoutDetaching([$other->id]);

        $adapter = new McpAccountingToolAdapter(app(ListChequesTool::class), $this->user, $this->fiscalYear->id);
        $decoded = json_decode($adapter->handle(new AiToolRequest(['fiscal_year_id' => $other->id, 'year' => 1404])), true);

        $this->assertSame($this->fiscalYear->id, $decoded['fiscal_year_id']);
    }

    public function test_stored_api_token_never_reaches_runtime_amir_config(): void
    {
        $this->enableAiConfig();

        $this->actingAs($this->user)->get(route('home'));

        $this->assertArrayNotHasKey('ai_api_token', (array) config('amir'));
        $this->assertStringNotContainsString('sk-test-token-1234', json_encode(config('amir')));
    }

    public function test_user_without_ai_use_permission_cannot_chat_and_does_not_see_widget(): void
    {
        $this->enableAiConfig();
        $this->user->revokePermissionTo('ai.use');

        $this->actingAs($this->user)
            ->postJson(route('ai.chat.stream'), ['message' => 'سلام'])
            ->assertForbidden();

        $this->actingAs($this->user)
            ->postJson(route('ai.chat.reset'))
            ->assertForbidden();

        $this->assertDatabaseCount('ai_token_usages', 0);
    }

    public function test_agent_instructions_embed_current_context_so_tool_call_is_not_needed(): void
    {
        $instructions = (new AccountingAssistantAgent($this->user, $this->fiscalYear->load('company')))->instructions();

        $this->assertStringContainsString('today_jalali', $instructions);
        $this->assertStringContainsString('active_fiscal_year', $instructions);
        $this->assertStringContainsString('"currency":"Toman"', $instructions);
        $this->assertStringContainsString('switch using the fiscal-year selector', $instructions);
        $this->assertStringContainsString('1 Toman / IRT = 10 Rial', $instructions);
        $this->assertStringNotContainsString('Always call get_current_context first', $instructions);
        $this->assertStringNotContainsString('ask the user using available_fiscal_years and retry', $instructions);

        $external = config('mcp-server.instructions');
        $this->assertStringContainsString('Always call get_current_context first', $external);
        $this->assertStringContainsString('ask the user using available_fiscal_years and retry', $external);
        $this->assertStringContainsString('1 Toman / IRT = 10 Rial', $external);
    }

    public function test_list_invoices_tool_finds_unapproved_invoices_via_alias_and_multiple_statuses(): void
    {
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'invoices.index']));
        $customer = Customer::factory()->withGroup()->withSubject()->create();

        foreach ([InvoiceStatus::UNAPPROVED, InvoiceStatus::PENDING, InvoiceStatus::APPROVED] as $i => $status) {
            Invoice::create([
                'number' => 9000 + $i,
                'date' => jalali_to_gregorian(1405, 2, 1 + $i, '-'),
                'invoice_type' => InvoiceType::SELL,
                'status' => $status,
                'customer_id' => $customer->id,
                'creator_id' => $this->user->id,
                'subtraction' => 0,
                'vat' => 0,
                'amount' => 100,
                'title' => 'test',
            ]);
        }

        $adapter = new McpAccountingToolAdapter(app(ListInvoicesTool::class), $this->user, $this->fiscalYear->id);
        $total = fn (string $status) => json_decode($adapter->handle(new AiToolRequest(['status' => $status])), true)['pagination']['total'] ?? null;

        $summary = new McpAccountingToolAdapter(app(GetInvoicesSummaryTool::class), $this->user, $this->fiscalYear->id);
        $summaryResult = json_decode($summary->handle(new AiToolRequest(['status' => 'awaiting_approval'])), true);
        $this->assertSame(['pending', 'pre_invoice', 'ready_to_approve', 'unapproved'], $summaryResult['filter_applied']['status_codes']);
        $this->assertSame(2, $summaryResult['summary']['total_sales_count']);
        $this->assertStringContainsString('awaiting_approval', $summary->handle(new AiToolRequest(['status' => 'bogus'])));

        $this->assertSame(2, $total('awaiting_approval'));
        $this->assertSame(1, $total('unapproved'));
        $this->assertSame(2, $total('unapproved, approved'));
        $this->assertStringContainsString('unapproved', $adapter->description().json_encode($adapter->schema(new JsonSchemaTypeFactory)['status']->toArray()));
        $this->assertStringContainsString('awaiting_approval', $adapter->handle(new AiToolRequest(['status' => 'bogus'])));
    }

    public function test_per_user_daily_token_limit_blocks_when_exceeded(): void
    {
        $this->enableAiConfig(userDailyTokens: 1000, companyDailyTokens: 500000);

        AiTokenUsage::create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'fiscal_year_id' => $this->fiscalYear->id,
            'provider' => 'openai',
            'model' => 'gpt-4.1-mini',
            'prompt_tokens' => 600,
            'completion_tokens' => 450,
            'total_tokens' => 1050,
            'usage_date' => now()->toDateString(),
        ]);

        $this->actingAs($this->user)
            ->postJson(route('ai.chat.stream'), ['message' => 'وضعیت اسناد چطور است؟'])
            ->assertStatus(429)
            ->assertJsonPath('quota.allowed', false);
    }

    public function test_per_company_daily_token_limit_and_override_block_across_users(): void
    {
        $this->enableAiConfig(userDailyTokens: 50000, companyDailyTokens: 500000);

        AiRateLimit::create([
            'company_id' => $this->company->id,
            'user_id' => null,
            'daily_token_limit' => 2000,
            'is_enabled' => true,
        ]);

        $teammate = User::factory()->create();
        $teammate->fiscalYears()->sync([$this->fiscalYear->id]);

        AiTokenUsage::create([
            'user_id' => $teammate->id,
            'company_id' => $this->company->id,
            'fiscal_year_id' => $this->fiscalYear->id,
            'provider' => 'openai',
            'model' => 'gpt-4.1-mini',
            'prompt_tokens' => 1500,
            'completion_tokens' => 600,
            'total_tokens' => 2100,
            'usage_date' => now()->toDateString(),
        ]);

        $this->actingAs($this->user)
            ->postJson(route('ai.chat.stream'), ['message' => 'گزارش بده'])
            ->assertStatus(429)
            ->assertJsonPath('quota.company_limit', 2000)
            ->assertJsonPath('quota.allowed', false);
    }

    public function test_reset_conversation_clears_the_active_conversation(): void
    {
        $key = app(AiChatLogService::class)->sessionKey($this->fiscalYear->id);

        $this->actingAs($this->user)
            ->withSession([$key => (string) Str::uuid()])
            ->postJson(route('ai.chat.reset'))
            ->assertOk()
            ->assertJson(['ok' => true])
            ->assertSessionMissing($key);
    }

    public function test_model_context_and_home_widget_both_come_from_the_stored_conversation(): void
    {
        $this->enableAiConfig();
        $service = app(AiChatLogService::class);
        $id = $service->newConversationId();
        $service->logExchange($id, $this->user, $this->company->id, $this->fiscalYear->id, 'first question', 'first answer', [['name' => 'list_invoices', 'successful' => true]], 10, 5);
        $service->logExchange($id, $this->user, $this->company->id, $this->fiscalYear->id, 'failed question', '', [], 10, 0, failed: true);
        $key = $service->sessionKey($this->fiscalYear->id);
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'home']), Permission::firstOrCreate(['name' => 'invoices.index']));

        // Failed/empty turns are shown to the user but never sent to the model.
        $this->assertSame(
            [['role' => 'user', 'content' => 'first question'], ['role' => 'assistant', 'content' => 'first answer']],
            $service->history($id, $this->user->id, $this->fiscalYear),
        );
        $this->assertSame([], $service->history($id, $this->user->id + 999, $this->fiscalYear));
        $otherCompanyYear = FiscalYear::factory()->for(Company::factory())->create();
        $this->assertSame([], $service->history($id, $this->user->id, $otherCompanyYear));

        $this->actingAs($this->user)->withSession([$key => $id])->get(route('home'))
            ->assertOk()
            ->assertSee('first question')
            ->assertSee('first answer')
            ->assertSee('failed question')
            ->assertSee('data-ai-history-toggle', false);
    }

    public function test_user_can_list_and_resume_only_their_own_previous_conversations(): void
    {
        // The web middleware never sets active-company-id; the company must come from the fiscal year.
        config(['active-company-id' => null]);

        $service = app(AiChatLogService::class);
        $mine = $service->newConversationId();
        $service->logExchange($mine, $this->user, $this->company->id, $this->fiscalYear->id, 'my old chat', 'my old answer', [], 1, 1);

        $other = User::factory()->create();
        $other->givePermissionTo('ai.use');
        $theirs = $service->newConversationId();
        $service->logExchange($theirs, $other, $this->company->id, $this->fiscalYear->id, 'secret chat', 'secret answer', [], 1, 1);
        $otherCompany = Company::factory()->create();
        $otherCompanyChat = $service->newConversationId();
        $service->logExchange($otherCompanyChat, $this->user, $otherCompany->id, null, 'other company chat', 'other company answer', [], 1, 1);

        $this->actingAs($this->user)->getJson(route('ai.chat.conversations'))
            ->assertOk()
            ->assertJsonCount(1, 'conversations')
            ->assertJsonPath('conversations.0.id', $mine)
            ->assertJsonPath('conversations.0.title', 'my old chat');

        $this->actingAs($this->user)->postJson(route('ai.chat.resume', $theirs))->assertNotFound();
        $this->actingAs($this->user)->postJson(route('ai.chat.resume', $otherCompanyChat))->assertNotFound();

        $this->actingAs($this->user)->postJson(route('ai.chat.resume', $mine))
            ->assertOk()
            ->assertJsonPath('messages.0.content', 'my old chat')
            ->assertJsonPath('messages.1.content', 'my old answer')
            ->assertSessionHas($service->sessionKey($this->fiscalYear->id), $mine);
    }

    public function test_saved_chat_history_uses_the_selected_fiscal_year(): void
    {
        $service = app(AiChatLogService::class);
        $previousYear = FiscalYear::factory()->for($this->company)->create(['year' => 1404]);
        $this->user->fiscalYears()->attach($previousYear->id);

        $priorChat = $service->newConversationId();
        $service->logExchange($priorChat, $this->user, $this->company->id, $previousYear->id, 'prior-year chat', 'prior-year answer', [], 1, 1);

        $mixedChat = $service->newConversationId();
        $service->logExchange($mixedChat, $this->user, $this->company->id, $previousYear->id, 'old title', 'old answer', [], 1, 1);
        $service->logExchange($mixedChat, $this->user, $this->company->id, $this->fiscalYear->id, 'current title', 'current answer', [], 1, 1);

        $key = $service->sessionKey($this->fiscalYear->id);
        $this->actingAs($this->user)->withSession([$key => $priorChat])
            ->getJson(route('ai.chat.conversations'))
            ->assertOk()
            ->assertJsonCount(1, 'conversations')
            ->assertJsonPath('conversations.0.id', $mixedChat)
            ->assertJsonPath('conversations.0.title', 'current title')
            ->assertJsonPath('current', '');

        $this->postJson(route('ai.chat.resume', $priorChat))->assertNotFound();
        $this->postJson(route('ai.chat.resume', $mixedChat))
            ->assertOk()
            ->assertJsonCount(2, 'messages')
            ->assertJsonPath('messages.0.content', 'current title')
            ->assertJsonPath('messages.1.content', 'current answer');

        $this->assertSame(
            [['role' => 'user', 'content' => 'current title'], ['role' => 'assistant', 'content' => 'current answer']],
            $service->history($mixedChat, $this->user->id, $this->fiscalYear),
        );
    }

    public function test_resuming_a_long_chat_returns_the_latest_messages_in_order(): void
    {
        $service = app(AiChatLogService::class);
        $id = $service->newConversationId();

        foreach (range(1, 101) as $turn) {
            $service->logExchange($id, $this->user, $this->company->id, $this->fiscalYear->id, "Question {$turn}", "Answer {$turn}", [], 1, 1);
        }

        $this->actingAs($this->user)->postJson(route('ai.chat.resume', $id))
            ->assertOk()
            ->assertJsonCount(200, 'messages')
            ->assertJsonPath('messages.0.content', 'Question 2')
            ->assertJsonPath('messages.1.content', 'Answer 2')
            ->assertJsonPath('messages.198.content', 'Question 101')
            ->assertJsonPath('messages.199.content', 'Answer 101');
    }

    public function test_transcript_failure_records_token_usage_once(): void
    {
        $this->enableAiConfig();
        AccountingAssistantAgent::fake([
            new TextResponse('An answer', new TextUsage(inputTokens: 10, outputTokens: 5), new Meta('openai', 'gpt-4.1-mini')),
        ]);
        $this->partialMock(AiChatLogService::class)
            ->shouldReceive('logExchange')
            ->once()
            ->andThrow(new \RuntimeException('Transcript write failed'));

        $response = $this->actingAs($this->user)
            ->post(route('ai.chat.stream'), ['message' => 'A question'])
            ->assertOk();
        $body = $response->streamedContent();

        $this->assertStringContainsString('"type":"error"', $body);
        $this->assertStringNotContainsString('"type":"done"', $body);
        $this->assertDatabaseCount('ai_token_usages', 1);
        $this->assertDatabaseHas('ai_token_usages', [
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'total_tokens' => 15,
        ]);
    }

    public function test_recording_usage_for_the_same_stream_returns_the_original_record(): void
    {
        $service = app(AiRateLimitService::class);
        $streamId = (string) Str::uuid();
        $record = $service->recordUsage($streamId, $this->user, $this->company->id, $this->fiscalYear->id, 'openai', 'gpt-4.1-mini', 10, 5);
        $retry = $service->recordUsage($streamId, $this->user, $this->company->id, $this->fiscalYear->id, 'openai', 'gpt-4.1-mini', 10, 5);

        $this->assertSame($record->id, $retry->id);
        $this->assertDatabaseCount('ai_token_usages', 1);
    }

    public function test_requests_per_minute_limit_blocks_burst_requests(): void
    {
        $this->enableAiConfig(userDailyTokens: 50000, companyDailyTokens: 500000, rpm: 1);

        AccountingAssistantAgent::fake(['اولین پاسخ']);

        $first = $this->actingAs($this->user)
            ->post(route('ai.chat.stream'), ['message' => 'سوال اول']);
        $first->assertOk();
        $first->streamedContent();

        $this->actingAs($this->user)
            ->postJson(route('ai.chat.stream'), ['message' => 'سوال دوم'])
            ->assertStatus(429)
            ->assertJsonPath('quota.allowed', false);
    }

    public function test_overlapping_streams_share_company_quota_and_recheck_after_settlement(): void
    {
        $this->enableAiConfig(userDailyTokens: 1000, companyDailyTokens: 1000, rpm: 100);

        $secondUser = User::factory()->create();
        $secondUser->fiscalYears()->attach($this->fiscalYear);
        $secondUser->givePermissionTo('ai.use');
        app(AiRateLimitService::class)->recordUsage(
            (string) Str::uuid(), $this->user, $this->company->id, $this->fiscalYear->id, 'openai', 'gpt-4.1-mini', 980, 10,
        );
        AccountingAssistantAgent::fake([
            new TextResponse('Response', new TextUsage(8, 2), new Meta('openai', 'gpt-4.1-mini')),
        ])->preventStrayPrompts();

        $first = $this->actingAs($this->user)
            ->postJson(route('ai.chat.stream'), ['message' => 'First request'])->assertOk();

        $this->actingAs($secondUser)
            ->postJson(route('ai.chat.stream'), ['message' => 'Overlapping request'])
            ->assertStatus(429)
            ->assertJsonPath('message', __('Another AI request for this company is in progress. Please try again when it finishes.'));

        $this->assertStringContainsString('"type":"done"', $first->streamedContent());

        $this->actingAs($this->user)
            ->postJson(route('ai.chat.stream'), ['message' => 'Same user after settlement'])
            ->assertStatus(429)
            ->assertJsonPath('quota.user_used', 1000)
            ->assertJsonPath('message', __('Your daily AI token limit has been reached.'));

        $this->actingAs($secondUser)
            ->postJson(route('ai.chat.stream'), ['message' => 'Other user after settlement'])
            ->assertStatus(429)
            ->assertJsonPath('quota.company_used', 1000)
            ->assertJsonPath('message', __('The company daily AI token limit has been reached.'));

        $this->assertDatabaseCount('ai_token_usages', 2);
    }

    public function test_provider_failure_settles_usage_and_releases_both_locks(): void
    {
        $this->enableAiConfig();
        AccountingAssistantAgent::fake([
            fn () => throw new \RuntimeException('Provider unavailable'),
        ]);

        $this->actingAs($this->user);
        $failed = $this->postJson(route('ai.chat.stream'), ['message' => 'Failed request'])
            ->assertOk()->streamedContent();
        $this->assertStringContainsString('"type":"error"', $failed);
        $this->assertDatabaseCount('ai_token_usages', 1);

        // A new fake tests recovery without retaining the deliberate provider exception.
        AccountingAssistantAgent::fake([
            new TextResponse('Recovered', new TextUsage(8, 2), new Meta('openai', 'gpt-4.1-mini')),
        ]);
        $retried = $this->postJson(route('ai.chat.stream'), ['message' => 'Next request'])
            ->assertOk()->streamedContent();
        $this->assertStringContainsString('"type":"done"', $retried);
        $this->assertDatabaseCount('ai_token_usages', 2);
    }

    public function test_second_stream_is_rejected_while_one_is_in_flight_and_lock_is_released_after(): void
    {
        $this->enableAiConfig(userDailyTokens: 50000, companyDailyTokens: 500000, rpm: 100);

        AccountingAssistantAgent::fake(['پاسخ']);

        $lock = Cache::lock('ai-chat-stream:'.$this->user->id, 130);
        $this->assertTrue($lock->get());

        $this->actingAs($this->user)
            ->postJson(route('ai.chat.stream'), ['message' => 'سوال همزمان'])
            ->assertStatus(429);

        $lock->release();

        $response = $this->actingAs($this->user)
            ->post(route('ai.chat.stream'), ['message' => 'سوال بعدی']);
        $response->assertOk();
        $response->streamedContent();

        $again = Cache::lock('ai-chat-stream:'.$this->user->id, 130);
        $this->assertTrue($again->get());
        $again->release();
    }
}
