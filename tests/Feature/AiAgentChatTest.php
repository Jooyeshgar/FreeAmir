<?php

namespace Tests\Feature;

use App\Ai\Agents\AccountingAssistantAgent;
use App\Ai\Support\SetupWriteProposal;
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
use App\Models\Bank;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\Config;
use App\Models\Customer;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Subject;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AiChatLogService;
use App\Services\AiConfigService;
use App\Services\AiRateLimitService;
use App\Services\OnboardingWizardService;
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

    public function test_web_assistant_can_read_and_cite_guides_without_accounting_permissions(): void
    {
        $agent = new AccountingAssistantAgent($this->user, $this->fiscalYear);
        $tools = collect($agent->tools())->keyBy(fn ($tool) => $tool->name());
        $this->assertFalse($this->user->can('api.access'));
        $this->assertFalse($tools->has('list_invoices'));

        $catalog = json_decode($tools['list_guides']->handle(new AiToolRequest([
            'language' => 'fa', 'section' => 'invoices', 'query' => 'موجودی ابتدای دوره',
        ])), true, flags: JSON_THROW_ON_ERROR);
        $entry = collect($catalog['guides'])->firstWhere('path', 'invoices/beginning-inventory/beginning-inventory.md');

        $guide = json_decode($tools['read_guide']->handle(new AiToolRequest([
            'path' => $entry['path'],
        ])), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('fa', $guide['language']);
        $this->assertSame($entry['url'], $guide['url']);
        $this->assertStringContainsString('موجودی ابتدای دوره', $guide['markdown']);
        $this->assertStringContainsString('Cite the title and URL returned by read_guide', $agent->instructions());
    }

    public function test_agent_exposes_and_runs_only_tools_permitted_for_web_user_without_api_access(): void
    {
        $this->assertFalse($this->user->can('api.access'));

        $this->user->givePermissionTo([
            Permission::firstOrCreate(['name' => 'documents.create']),
            Permission::firstOrCreate(['name' => 'documents.store']),
            Permission::firstOrCreate(['name' => 'cheques.index']),
            Permission::firstOrCreate(['name' => 'invoices.approve']),
        ]);

        $agent = new AccountingAssistantAgent($this->user, $this->fiscalYear);
        $toolNames = $agent->authorizedToolNames();

        $this->assertContains('create_document', $toolNames);
        $this->assertNotContains('approve_invoice', $toolNames);
        $this->assertContains('list_cheques', $toolNames);
        $this->assertNotContains('list_invoices', $toolNames);
        $this->assertNotContains('create_invoice', $toolNames);
        $this->assertNotContains('get_current_context', $toolNames);

        // User WITH documents.create/store can execute CreateDocumentTool without api.access or token.
        $bank = Subject::where('code', '050001')->firstOrFail();
        $expense = Subject::where('code', '040013')->firstOrFail();

        $createDocAdapter = new McpAccountingToolAdapter(app(CreateDocumentTool::class), $this->user, $this->fiscalYear->id);
        $result = $createDocAdapter->handle(new AiToolRequest([
            'date' => jalali_to_gregorian(1405, 2, 10, '-'),
            'title' => 'AI created draft document',
            'rows' => [
                ['subject_id' => $expense->id, 'debit' => 500, 'description' => 'Expense'],
                ['subject_id' => $bank->id, 'credit' => 500, 'description' => 'Bank'],
            ],
        ]));

        $this->assertStringNotContainsString('MCP tool error:', $result);
        $this->assertStringNotContainsString('Unauthorized', $result);
        $this->assertDatabaseHas('documents', [
            'fiscal_year_id' => $this->fiscalYear->id,
            'title' => 'AI created draft document',
            'approved_at' => null,
        ]);

        $createdDoc = Document::where('title', 'AI created draft document')->firstOrFail();
        $this->assertSame($this->user->id, $createdDoc->creator_id);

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
        $this->assertStringContainsString('do not call that tool just to read this', $instructions);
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

    public function test_setup_bank_account_requires_exact_one_time_confirmation(): void
    {
        $this->enableAiConfig();
        $this->grantSetupPermissions('bank-accounts.create', 'bank-accounts.store');
        $bank = Bank::create(['name' => 'Setup Test Bank', 'fiscal_year_id' => $this->fiscalYear->id]);
        $this->actingAs($this->user);

        $proposal = $this->proposeSetupAction('create_bank_account', [
            'name' => 'Business checking',
            'number' => '01234567',
            'type' => 1,
            'bank_id' => $bank->id,
            'fiscal_year_id' => 99999,
        ]);

        $this->assertArrayNotHasKey('fiscal_year_id', $proposal['arguments']);
        $this->assertDatabaseCount('bank_accounts', 0);
        $this->postJson(route('ai.chat.setup.review'), ['id' => (string) Str::uuid(), 'confirm' => true])->assertConflict();
        $this->assertDatabaseCount('bank_accounts', 0);

        $this->postJson(route('ai.chat.setup.review'), [
            'id' => $proposal['id'],
            'confirm' => true,
            'arguments' => ['number' => 'changed'],
        ])->assertOk()->assertJsonPath('successful', true);

        $account = BankAccount::query()->sole();
        $this->assertSame('01234567', $account->number);
        $this->assertEquals($this->fiscalYear->id, $account->fiscal_year_id);
        $this->assertSame('Business checking', $account->subject->name);

        $this->postJson(route('ai.chat.setup.review'), ['id' => $proposal['id'], 'confirm' => true])->assertConflict();
        $this->assertDatabaseCount('bank_accounts', 1);
    }

    public function test_setup_confirmation_checks_permissions_again_and_cancel_consumes_proposal(): void
    {
        $this->enableAiConfig();
        $this->grantSetupPermissions('subjects.store', 'subjects.create');
        $this->actingAs($this->user);

        $proposal = $this->proposeSetupAction('create_subject', ['name' => 'Petty cash', 'parent_id' => (int) config('amir.cash_book')]);
        $this->postJson(route('ai.chat.setup.review'), ['id' => $proposal['id'], 'confirm' => false])
            ->assertOk()->assertJsonPath('message', __('Setup action cancelled.'));
        $this->postJson(route('ai.chat.setup.review'), ['id' => $proposal['id'], 'confirm' => true])->assertConflict();

        $proposal = $this->proposeSetupAction('create_subject', ['name' => 'Petty cash', 'parent_id' => (int) config('amir.cash_book')]);
        $this->user->revokePermissionTo('subjects.store');
        $this->postJson(route('ai.chat.setup.review'), ['id' => $proposal['id'], 'confirm' => true])
            ->assertOk()->assertJsonPath('successful', false);
        $this->assertDatabaseMissing('subjects', ['name' => 'Petty cash']);
    }

    public function test_setup_partner_and_cash_accounts_reuse_existing_subjects(): void
    {
        $this->enableAiConfig();
        $this->grantSetupPermissions('subjects.create', 'subjects.store');
        $this->actingAs($this->user);
        $partners = Subject::create([
            'fiscal_year_id' => $this->fiscalYear->id, 'code' => '068', 'parent_id' => null, 'is_permanent' => true,
            'name' => 'Partners', 'type' => 3,
        ]);
        Config::upsert([[
            'type' => 3, 'category' => 1, 'key' => 'partners_current', 'value' => (string) $partners->id,
            'desc' => 'جاری شرکا', 'fiscal_year_id' => $this->fiscalYear->id,
        ]], ['key', 'fiscal_year_id'], ['value']);
        $cash = Subject::findOrFail((int) config('amir.cash_book'));

        foreach ([['Setup partner', $partners->id], ['Petty cash office', $cash->id]] as [$name, $parentId]) {
            $proposal = $this->proposeSetupAction('create_subject', ['name' => $name, 'parent_id' => $parentId]);
            $this->postJson(route('ai.chat.setup.review'), ['id' => $proposal['id'], 'confirm' => true])
                ->assertOk()->assertJsonPath('successful', true);
            $this->assertDatabaseHas('subjects', ['parent_id' => $parentId, 'name' => $name]);

            $proposal = $this->proposeSetupAction('create_subject', ['name' => $name, 'parent_id' => $parentId]);
            $this->postJson(route('ai.chat.setup.review'), ['id' => $proposal['id'], 'confirm' => true])
                ->assertOk()->assertJsonPath('message', __('The account already exists.'));
            $this->assertSame(1, Subject::where('parent_id', $parentId)->where('name', $name)->count());
        }
    }

    public function test_bank_account_form_keeps_account_and_subject_in_sync(): void
    {
        $this->grantSetupPermissions('bank-accounts.store', 'bank-accounts.update', 'bank-accounts.destroy');
        $this->actingAs($this->user);
        $bank = Bank::create(['name' => 'Local bank', 'fiscal_year_id' => $this->fiscalYear->id]);
        $otherYear = FiscalYear::factory()->create();
        $otherBank = Bank::create(['name' => 'Other bank', 'fiscal_year_id' => $otherYear->id]);
        $data = ['name' => 'Operating', 'number' => '1234', 'type' => 1];

        $this->postJson(route('bank-accounts.store'), $data + ['bank_id' => $otherBank->id])
            ->assertUnprocessable()->assertJsonValidationErrors('bank_id');
        $this->post(route('bank-accounts.store'), $data + ['bank_id' => $bank->id])
            ->assertRedirect(route('bank-accounts.index'));

        $account = BankAccount::query()->sole();
        $subjectId = $account->subject_id;
        $this->put(route('bank-accounts.update', $account), array_replace($data, ['bank_id' => $bank->id, 'name' => 'Renamed']))
            ->assertRedirect(route('bank-accounts.index'));
        $this->assertDatabaseHas('subjects', ['id' => $subjectId, 'name' => 'Renamed']);

        $this->delete(route('bank-accounts.destroy', $account))->assertRedirect(route('bank-accounts.index'));
        $this->assertDatabaseMissing('subjects', ['id' => $subjectId]);
        $this->assertDatabaseCount('bank_accounts', 0);
    }

    public function test_setup_skip_is_shared_between_chat_and_wizard_and_is_scoped_to_the_active_year(): void
    {
        $this->enableAiConfig();
        $this->grantSetupPermissions('customers.create', 'documents.create');
        $this->actingAs($this->user);

        $proposal = $this->proposeSetupAction('set_company_setup_step', ['step' => 'customers', 'skipped' => true]);
        $this->postJson(route('ai.chat.setup.review'), ['id' => $proposal['id'], 'confirm' => true])
            ->assertOk()->assertJsonPath('successful', true);
        $this->get(route('onboarding.wizard'))->assertOk()->assertViewHas('activeStep', 'opening');

        $anotherYear = FiscalYear::factory()->for($this->company)->create(['year' => 1404]);
        $this->user->fiscalYears()->attach($anotherYear);
        config(['active-fiscal-year-id' => $anotherYear->id]);
        $this->assertFalse(app(OnboardingWizardService::class)->stepDefinitions($this->user)[0]['skipped']);

        $this->post(route('onboarding.steps.update'), ['step' => 'customers', 'skipped' => '0'])
            ->assertRedirect(route('onboarding.wizard', ['step' => 'customers']));
        $this->get(route('onboarding.wizard'))->assertOk()->assertViewHas('activeStep', 'customers');
        $this->assertDatabaseMissing('onboarding_skipped_steps', ['fiscal_year_id' => $this->fiscalYear->id]);
    }

    public function test_opening_document_is_document_number_one_and_needs_review(): void
    {
        $this->enableAiConfig();
        $this->grantSetupPermissions('documents.store', 'documents.create');
        $this->actingAs($this->user);
        $subjects = Subject::whereIn('code', ['018001', '023001'])->orderBy('code')->get();
        Subject::whereKey($subjects->modelKeys())->update(['is_permanent' => true]);

        $payload = [
            'date' => $this->fiscalYear->range()[0]->toDateString(),
            'title' => __('Opening Document'),
            'number' => 1,
            'rows' => [
                ['subject_id' => $subjects[0]->id, 'description' => 'Opening', 'debit' => 1500.50],
                ['subject_id' => $subjects[1]->id, 'description' => 'Opening', 'credit' => 100],
            ],
        ];

        $proposal = $this->proposeSetupAction('create_document', $payload);
        $this->assertDatabaseCount('documents', 0);
        $this->postJson(route('ai.chat.setup.review'), ['id' => $proposal['id'], 'confirm' => true])
            ->assertOk()->assertJsonPath('successful', false);
        $this->assertDatabaseCount('documents', 0);

        $payload['rows'][1]['credit'] = 1500.50;
        $proposal = $this->proposeSetupAction('create_document', $payload);
        $this->postJson(route('ai.chat.setup.review'), ['id' => $proposal['id'], 'confirm' => true])
            ->assertOk()->assertJsonPath('successful', true);
        $document = Document::query()->sole();
        $this->assertEquals(1, $document->number);
        $this->assertNull($document->approved_at);
        $this->assertSame([-1500.5, 1500.5], $document->transactions()->orderBy('value')->pluck('value')->map(fn ($value) => (float) $value)->all());

        $proposal = $this->proposeSetupAction('create_document', $payload);
        $this->postJson(route('ai.chat.setup.review'), ['id' => $proposal['id'], 'confirm' => true])
            ->assertOk()->assertJsonPath('successful', false);
        $this->assertDatabaseCount('documents', 1);
        $this->assertTrue(app(OnboardingWizardService::class)->stepDefinitions($this->user)[0]['completed']);
    }

    public function test_setup_beginning_inventory_uses_form_validation_and_leaves_stock_unposted(): void
    {
        $this->enableAiConfig();
        $this->grantSetupPermissions('invoices.create', 'invoices.store');
        $this->actingAs($this->user);
        $warehouse = Warehouse::create(['name' => 'Setup warehouse', 'fiscal_year_id' => $this->fiscalYear->id]);
        $product = Product::factory()->create(['fiscal_year_id' => $this->fiscalYear->id]);

        $payload = [
            'invoice_type' => 'beginning_inventory',
            'date' => $this->fiscalYear->range()[0]->toDateString(),
            'warehouse_id' => $warehouse->id,
            'items' => [['item_type' => 'product', 'item_id' => $product->id, 'quantity' => 2, 'unit' => 1250]],
        ];

        $proposal = $this->proposeSetupAction('create_invoice', $payload);
        $this->assertDatabaseCount('invoices', 0);
        $this->postJson(route('ai.chat.setup.review'), ['id' => $proposal['id'], 'confirm' => true])
            ->assertOk()->assertJsonPath('successful', true);
        $invoice = Invoice::query()->sole();
        $this->assertSame(InvoiceType::BEGINNING_INVENTORY, $invoice->invoice_type);
        $this->assertSame(InvoiceStatus::PENDING, $invoice->status);
        $this->assertNull($invoice->customer_id);
        $this->assertNull($invoice->document_id);
        $this->assertEquals(2500, $invoice->amount);
        $this->assertEquals(2, $invoice->items()->sole()->quantity);
        $this->assertDatabaseCount('documents', 0);

        $proposal = $this->proposeSetupAction('create_invoice', $payload);
        $this->postJson(route('ai.chat.setup.review'), ['id' => $proposal['id'], 'confirm' => true])
            ->assertOk()->assertJsonPath('successful', false);
        $this->assertDatabaseCount('invoices', 1);
    }

    public function test_only_setup_documents_and_inventory_invoices_are_held_for_review(): void
    {
        $this->assertTrue(SetupWriteProposal::requiresReview('create_document', ['number' => 1]));
        $this->assertFalse(SetupWriteProposal::requiresReview('create_document', ['number' => 7]));
        $this->assertFalse(SetupWriteProposal::requiresReview('create_document', []));
        $this->assertTrue(SetupWriteProposal::requiresReview('create_invoice', ['invoice_type' => 'beginning_inventory']));
        $this->assertFalse(SetupWriteProposal::requiresReview('create_invoice', ['invoice_type' => 'sell']));
        $this->assertTrue(SetupWriteProposal::requiresReview('create_bank_account'));
    }

    public function test_setup_instructions_are_bilingual_and_loaded_on_demand_after_skipping(): void
    {
        $this->grantSetupPermissions('customers.create');
        $agent = new AccountingAssistantAgent($this->user, $this->fiscalYear);

        app()->setLocale('en');
        $this->assertStringContainsString('### Company setup and opening balances', $agent->instructions());
        app()->setLocale('fa');
        $this->assertStringContainsString('### راه‌اندازی شرکت و مانده‌های اول دوره', $agent->instructions());

        app(OnboardingWizardService::class)->setStepSkipped($this->user, 'customers', true);
        $this->assertStringNotContainsString('### راه‌اندازی شرکت و مانده‌های اول دوره', $agent->instructions());
        $tool = collect($agent->tools())->first(fn ($tool) => $tool->name() === 'get_company_setup');
        $result = json_decode($tool->handle(new AiToolRequest([])), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($result['steps'][0]['skipped']);
        $this->assertStringContainsString('read_guide', $result['instructions']);
    }

    private function grantSetupPermissions(string ...$permissions): void
    {
        foreach ($permissions as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission));
        }
    }

    private function proposeSetupAction(string $name, array $arguments): array
    {
        AccountingAssistantAgent::fake([
            new ToolCall('setup-tool', $name, $arguments),
            'Review the proposed setup action.',
        ]);

        $body = $this->post(route('ai.chat.stream'), ['message' => 'Continue company setup'])
            ->assertOk()
            ->streamedContent();
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        $this->assertMatchesRegularExpression('/^data: (.*"type":"setup_proposal".*)$/m', $body);
        preg_match('/^data: (.*"type":"setup_proposal".*)$/m', $body, $matches);

        return json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR)['proposal'];
    }
}
