<?php

namespace Tests\Feature;

use App\Ai\Agents\AccountingAssistantAgent;
use App\Ai\Tools\Memory\AddMemoryTool;
use App\Ai\Tools\Memory\DeleteMemoryTool;
use App\Ai\Tools\Memory\UpdateMemoryTool;
use App\Models\Activity;
use App\Models\AiMemory;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\User;
use App\Services\AiMemoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Tools\Request as ToolRequest;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AiMemoryTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $otherUser;

    private User $admin;

    private FiscalYear $year;

    private FiscalYear $otherYear;

    protected function setUp(): void
    {
        parent::setUp();

        config(['activitylog.enabled' => true]);
        config(['ai-memory.max_items' => 50, 'ai-memory.max_item_length' => 500]);

        $company = Company::factory()->create();
        $this->year = FiscalYear::factory()->for($company)->create(['year' => 1405]);
        $this->otherYear = FiscalYear::factory()->for($company)->create(['year' => 1404]);

        $aiUse = Permission::firstOrCreate(['name' => 'ai.use']);
        $superAdmin = Permission::firstOrCreate(['name' => 'access-super-admin-panel']);

        $this->user = User::factory()->create();
        $this->user->fiscalYears()->attach([$this->year->id, $this->otherYear->id]);
        $this->user->givePermissionTo($aiUse);

        $this->otherUser = User::factory()->create();
        $this->otherUser->fiscalYears()->attach([$this->year->id, $this->otherYear->id]);
        $this->otherUser->givePermissionTo($aiUse);

        $this->admin = User::factory()->create();
        $this->admin->givePermissionTo($superAdmin);

        config(['active-fiscal-year-id' => $this->year->id, 'active-company-id' => $company->id]);
        $this->withCookies(['active-fiscal-year-id' => (string) $this->year->id]);
        $_COOKIE['active-fiscal-year-id'] = (string) $this->year->id;
    }

    public function test_widget_memory_crud_is_scoped_limited_and_audited(): void
    {
        config(['ai-memory.max_items' => 2, 'ai-memory.max_item_length' => 21]);

        $otherYearMemory = AiMemory::create([
            'user_id' => $this->user->id,
            'fiscal_year_id' => $this->otherYear->id,
            'content' => 'Rule for 1404',
        ]);
        $otherUserMemory = AiMemory::create([
            'user_id' => $this->otherUser->id,
            'fiscal_year_id' => $this->year->id,
            'content' => 'Other user rule',
        ]);

        $this->actingAs($this->user)
            ->getJson(route('ai.chat.memory.index', ['expected_fiscal_year_id' => $this->year->id]))
            ->assertOk()
            ->assertJsonCount(0, 'memories')
            ->assertJsonPath('limits.max_items', 2)
            ->assertJsonPath('limits.max_item_length', 21);

        $created = $this->postJson(route('ai.chat.memory.store'), [
            'content' => 'فاکتور رسمی برای ۱۴۰۵',
            'expected_fiscal_year_id' => $this->year->id,
        ])->assertCreated()
            ->assertJsonPath('limits.count', 1)
            ->json('memory');

        $this->postJson(route('ai.chat.memory.store'), [
            'content' => str_repeat('الف', 22),
            'expected_fiscal_year_id' => $this->year->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('content');

        $this->postJson(route('ai.chat.memory.store'), [
            'content' => 'Second rule',
            'expected_fiscal_year_id' => $this->year->id,
        ])->assertCreated()->assertJsonPath('limits.count', 2);

        $this->postJson(route('ai.chat.memory.store'), [
            'content' => 'Third rule',
            'expected_fiscal_year_id' => $this->year->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('content');

        $this->putJson(route('ai.chat.memory.update', $created['id']), [
            'content' => 'Updated rule',
            'expected_fiscal_year_id' => $this->year->id,
        ])->assertOk()
            ->assertJsonPath('memory.content', 'Updated rule');

        // Cross-year and cross-user mutations are denied.
        $this->putJson(route('ai.chat.memory.update', $otherYearMemory), [
            'content' => 'Hijack',
            'expected_fiscal_year_id' => $this->year->id,
        ])->assertNotFound();
        $this->deleteJson(route('ai.chat.memory.destroy', [
            'memory' => $otherYearMemory,
            'expected_fiscal_year_id' => $this->year->id,
        ]))->assertNotFound();
        $this->putJson(route('ai.chat.memory.update', $otherUserMemory), [
            'content' => 'Hijack',
            'expected_fiscal_year_id' => $this->year->id,
        ])->assertNotFound();
        $this->deleteJson(route('ai.chat.memory.destroy', [
            'memory' => $otherUserMemory,
            'expected_fiscal_year_id' => $this->year->id,
        ]))->assertNotFound();

        $this->deleteJson(route('ai.chat.memory.destroy', [
            'memory' => $created['id'],
            'expected_fiscal_year_id' => $this->year->id,
        ]))
            ->assertOk()
            ->assertJsonPath('limits.count', 1);

        $this->assertDatabaseMissing('ai_memories', ['id' => $created['id']]);
        $this->assertDatabaseHas('ai_memories', ['id' => $otherYearMemory->id, 'content' => 'Rule for 1404']);
        $this->assertDatabaseHas('ai_memories', ['id' => $otherUserMemory->id, 'content' => 'Other user rule']);

        $logs = Activity::query()->where('user_id', $this->user->id)->get();
        $this->assertTrue($logs->contains(fn (Activity $log) => data_get($log->details, 'route') === 'ai.chat.memory.store'
            && data_get($log->details, 'fiscal_year_id') === $this->year->id
            && collect(data_get($log->details, 'models', []))->contains('model_type', AiMemory::class)));
        $this->assertTrue($logs->contains(fn (Activity $log) => data_get($log->details, 'route') === 'ai.chat.memory.update'
            && collect(data_get($log->details, 'models', []))->contains('event', 'updated')));
        $this->assertTrue($logs->contains(fn (Activity $log) => data_get($log->details, 'route') === 'ai.chat.memory.destroy'
            && collect(data_get($log->details, 'models', []))->contains('event', 'deleted')));
    }

    public function test_widget_memory_rejects_closed_fiscal_year_and_missing_permission(): void
    {
        $unauthorized = User::factory()->create();
        $unauthorized->fiscalYears()->attach($this->year);
        $this->actingAs($unauthorized)
            ->getJson(route('ai.chat.memory.index', ['expected_fiscal_year_id' => $this->year->id]))
            ->assertForbidden();

        $this->year->update(['closed_at' => now()]);
        $this->actingAs($this->user)
            ->postJson(route('ai.chat.memory.store'), [
                'content' => 'Blocked',
                'expected_fiscal_year_id' => $this->year->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('fiscal_year');
    }

    public function test_widget_memory_rejects_stale_or_missing_fiscal_year_context(): void
    {
        $this->user->givePermissionTo([
            Permission::firstOrCreate(['name' => 'home']),
            Permission::firstOrCreate(['name' => 'documents.show']),
            Permission::firstOrCreate(['name' => 'change-company']),
        ]);

        $memoryIn1405 = AiMemory::create([
            'user_id' => $this->user->id,
            'fiscal_year_id' => $this->year->id,
            'content' => 'Original 1405 rule',
        ]);
        AiMemory::create([
            'user_id' => $this->user->id,
            'fiscal_year_id' => $this->otherYear->id,
            'content' => 'Existing 1404 rule',
        ]);

        // Render the dashboard widget while fiscal year 1405 is active.
        $homeContent = html_entity_decode($this->actingAs($this->user)
            ->get(route('home'))
            ->assertOk()
            ->getContent());

        $this->assertSame(1, preg_match('/(?:\\\\u0022|")activeFiscalYearId(?:\\\\u0022|")\s*:\s*(\d+)/', $homeContent, $matches));
        $renderedFiscalYearId = (int) $matches[1];
        $this->assertSame($this->year->id, $renderedFiscalYearId);

        // Switch the active fiscal year in another tab via CompanyController::setActiveCompany().
        $switchResponse = $this->get(route('change-company', $this->otherYear))
            ->assertRedirect(route('home'));
        $switchResponse->assertCookie('active-fiscal-year-id', (string) $this->otherYear->id);

        config(['active-fiscal-year-id' => null]);
        $this->withCredentials();
        $this->withCookies(['active-fiscal-year-id' => (string) $this->otherYear->id]);
        $_COOKIE['active-fiscal-year-id'] = (string) $this->otherYear->id;

        $expectedMessage = __('The active fiscal year has changed. Please reload the page and try again.');

        // Stale tab requests using the originally rendered 1405 fiscal year are rejected without reading or writing 1404.
        $this->getJson(route('ai.chat.memory.index', ['expected_fiscal_year_id' => $renderedFiscalYearId]))
            ->assertStatus(409)
            ->assertJsonPath('reload_required', true)
            ->assertJsonPath('message', $expectedMessage)
            ->assertJsonMissingPath('memories');

        $this->postJson(route('ai.chat.memory.store'), [
            'content' => 'Stale tab rule',
            'expected_fiscal_year_id' => $renderedFiscalYearId,
        ])->assertStatus(409)
            ->assertJsonPath('reload_required', true)
            ->assertJsonPath('message', $expectedMessage);

        $this->putJson(route('ai.chat.memory.update', $memoryIn1405), [
            'content' => 'Stale tab update',
            'expected_fiscal_year_id' => $renderedFiscalYearId,
        ])->assertStatus(409)
            ->assertJsonPath('reload_required', true)
            ->assertJsonPath('message', $expectedMessage);

        $this->deleteJson(route('ai.chat.memory.destroy', [
            'memory' => $memoryIn1405,
            'expected_fiscal_year_id' => $renderedFiscalYearId,
        ]))->assertStatus(409)
            ->assertJsonPath('reload_required', true)
            ->assertJsonPath('message', $expectedMessage);

        // Missing expected_fiscal_year_id also fails closed with reload required.
        $this->getJson(route('ai.chat.memory.index'))
            ->assertStatus(409)
            ->assertJsonPath('reload_required', true)
            ->assertJsonPath('message', $expectedMessage);
        $this->postJson(route('ai.chat.memory.store'), [
            'content' => 'Missing context rule',
        ])->assertStatus(409)
            ->assertJsonPath('reload_required', true)
            ->assertJsonPath('message', $expectedMessage);

        // Non-integer and boolean values are rejected with validation errors.
        $this->postJson(route('ai.chat.memory.store'), [
            'content' => 'Invalid context',
            'expected_fiscal_year_id' => 'invalid',
        ])->assertUnprocessable()->assertJsonValidationErrors('expected_fiscal_year_id');
        $this->postJson(route('ai.chat.memory.store'), [
            'content' => 'Boolean context',
            'expected_fiscal_year_id' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('expected_fiscal_year_id');

        // Even if the stale expected year is now closed while the active year is open, mismatch still returns 409.
        $this->year->update(['closed_at' => now()]);
        $this->postJson(route('ai.chat.memory.store'), [
            'content' => 'Stale closed year rule',
            'expected_fiscal_year_id' => $renderedFiscalYearId,
        ])->assertStatus(409)
            ->assertJsonPath('reload_required', true)
            ->assertJsonPath('message', $expectedMessage);

        $this->assertDatabaseMissing('ai_memories', ['content' => 'Stale tab rule']);
        $this->assertDatabaseMissing('ai_memories', ['content' => 'Missing context rule']);
        $this->assertDatabaseMissing('ai_memories', ['content' => 'Stale closed year rule']);
        $this->assertDatabaseHas('ai_memories', ['id' => $memoryIn1405->id, 'content' => 'Original 1405 rule']);

        // Once the request matches the newly active fiscal year, access succeeds and stays scoped.
        $this->getJson(route('ai.chat.memory.index', ['expected_fiscal_year_id' => $this->otherYear->id]))
            ->assertOk()
            ->assertJsonCount(1, 'memories')
            ->assertJsonPath('memories.0.content', 'Existing 1404 rule');
    }

    public function test_assistant_memory_tools_inject_into_new_conversations_and_isolate_scope(): void
    {
        config(['ai-memory.max_items' => 2, 'ai-memory.max_item_length' => 100]);

        $agent = new AccountingAssistantAgent($this->user, $this->year);
        $toolNames = $agent->authorizedToolNames();
        $this->assertContains('add_my_memory', $toolNames);
        $this->assertContains('update_my_memory', $toolNames);
        $this->assertContains('delete_my_memory', $toolNames);

        $otherYearMemory = AiMemory::create([
            'user_id' => $this->user->id,
            'fiscal_year_id' => $this->otherYear->id,
            'content' => 'Memory strictly for 1404',
        ]);
        $otherUserMemory = AiMemory::create([
            'user_id' => $this->otherUser->id,
            'fiscal_year_id' => $this->year->id,
            'content' => 'Memory strictly for other user',
        ]);

        // Model-supplied user_id / fiscal_year_id are ignored.
        $this->actingAs($this->user);
        $addResult = json_decode((string) (new AddMemoryTool($this->user, $this->year))->handle(new ToolRequest([
            'content' => 'در سال ۱۴۰۵ فاکتورها با تخفیف نقدی صادر شوند',
            'user_id' => $this->otherUser->id,
            'fiscal_year_id' => $this->otherYear->id,
        ])), true);

        $this->assertTrue($addResult['saved']);
        $memoryId = $addResult['id'];
        $this->assertDatabaseHas('ai_memories', [
            'id' => $memoryId,
            'user_id' => $this->user->id,
            'fiscal_year_id' => $this->year->id,
        ]);

        // Fresh conversation in 1405 sees only its own memory.
        $freshInstructions = (new AccountingAssistantAgent($this->user, $this->year))->instructions();
        $this->assertStringContainsString('در سال ۱۴۰۵ فاکتورها با تخفیف نقدی صادر شوند', $freshInstructions);
        $this->assertStringNotContainsString('Memory strictly for 1404', $freshInstructions);
        $this->assertStringNotContainsString('Memory strictly for other user', $freshInstructions);

        // Fresh conversation in 1404 or for another user does NOT receive 1405 memory.
        $this->assertStringNotContainsString(
            'در سال ۱۴۰۵ فاکتورها با تخفیف نقدی صادر شوند',
            (new AccountingAssistantAgent($this->user, $this->otherYear))->instructions(),
        );
        $this->assertStringNotContainsString(
            'در سال ۱۴۰۵ فاکتورها با تخفیف نقدی صادر شوند',
            (new AccountingAssistantAgent($this->otherUser, $this->year))->instructions(),
        );

        // Tool update and delete cannot touch other users' or other fiscal years' items.
        $updateOther = json_decode((string) (new UpdateMemoryTool($this->user, $this->year))->handle(new ToolRequest([
            'id' => $otherYearMemory->id,
            'content' => 'Attempted cross-year edit',
        ])), true);
        $this->assertArrayHasKey('error', $updateOther);

        $deleteOther = json_decode((string) (new DeleteMemoryTool($this->user, $this->year))->handle(new ToolRequest([
            'id' => $otherUserMemory->id,
        ])), true);
        $this->assertArrayHasKey('error', $deleteOther);

        // Updating and deleting own memory works and records channel='ai' in activity_log.
        $updateOwn = json_decode((string) (new UpdateMemoryTool($this->user, $this->year))->handle(new ToolRequest([
            'id' => $memoryId,
            'content' => 'Updated AI preference',
        ])), true);
        $this->assertTrue($updateOwn['updated']);
        $this->assertDatabaseHas('ai_memories', ['id' => $memoryId, 'content' => 'Updated AI preference']);

        $deleteOwn = json_decode((string) (new DeleteMemoryTool($this->user, $this->year))->handle(new ToolRequest([
            'id' => $memoryId,
        ])), true);
        $this->assertTrue($deleteOwn['deleted']);
        $this->assertDatabaseMissing('ai_memories', ['id' => $memoryId]);

        $aiLogs = Activity::query()->where('source', 'model')->where('model_type', AiMemory::class)->get();
        $this->assertCount(3, $aiLogs);
        $this->assertTrue($aiLogs->every(fn (Activity $log) => data_get($log->details, 'channel') === 'ai'
            && data_get($log->details, 'fiscal_year_id') === $this->year->id
            && $log->user_id === $this->user->id));

        // Tools fail closed once fiscal year is closed and are not registered.
        $this->year->update(['closed_at' => now()]);
        $closedAgent = new AccountingAssistantAgent($this->user, $this->year);
        $this->assertNotContains('add_my_memory', $closedAgent->authorizedToolNames());
        $this->assertStringContainsString(
            __('Access denied.'),
            (string) (new AddMemoryTool($this->user, $this->year))->handle(new ToolRequest(['content' => 'Should fail'])),
        );
    }

    public function test_superadmin_can_manage_and_filter_user_memories_with_activity_logs(): void
    {
        $this->actingAs($this->user)->get(route('management.ai-memory.index'))->assertForbidden();
        $this->post(route('management.ai-memory.store'), [
            'user_id' => $this->user->id,
            'fiscal_year_id' => $this->year->id,
            'content' => 'Denied',
        ])->assertForbidden();

        $this->actingAs($this->admin);
        $this->post(route('management.ai-memory.store'), [
            'user_id' => $this->user->id,
            'fiscal_year_id' => $this->year->id,
            'content' => 'Admin rule 1405',
        ])->assertSessionHasNoErrors();

        $this->post(route('management.ai-memory.store'), [
            'user_id' => $this->otherUser->id,
            'fiscal_year_id' => $this->otherYear->id,
            'content' => 'Admin rule 1404',
        ])->assertSessionHasNoErrors();

        $memory = AiMemory::where('content', 'Admin rule 1405')->firstOrFail();

        $this->get(route('management.ai-memory.index', [
            'user_id' => $this->user->id,
            'fiscal_year_id' => $this->year->id,
        ]))->assertOk()
            ->assertSee('>Admin rule 1405</p>', false)
            ->assertSee(route('management.ai-memory.create'), false)
            ->assertSee(route('management.ai-memory.edit', $memory), false)
            ->assertDontSee('Admin rule 1404')
            ->assertDontSee('<select name="user_id"', false)
            ->assertDontSee('<select name="fiscal_year_id"', false)
            ->assertDontSee('btn btn-primary flex-1', false)
            ->assertSee('name="user_id"', false)
            ->assertSee('name="fiscal_year_id"', false);

        $this->get(route('management.ai-memory.create'))
            ->assertOk()
            ->assertSee('action="'.route('management.ai-memory.store').'"', false)
            ->assertSee('name="content"', false);

        $this->get(route('management.ai-memory.edit', $memory))
            ->assertOk()
            ->assertSee('action="'.route('management.ai-memory.update', $memory).'"', false)
            ->assertSee('Admin rule 1405');

        $this->actingAs($this->user)->get(route('management.ai-memory.create'))->assertForbidden();
        $this->get(route('management.ai-memory.edit', $memory))->assertForbidden();
        $this->actingAs($this->admin);

        $this->put(route('management.ai-memory.update', $memory), [
            'content' => 'Admin updated rule 1405',
        ])->assertRedirect(route('management.ai-memory.index'))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('ai_memories', ['id' => $memory->id, 'content' => 'Admin updated rule 1405']);

        $this->delete(route('management.ai-memory.destroy', $memory))
            ->assertRedirect(route('management.ai-memory.index'))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('ai_memories', ['id' => $memory->id]);

        $adminLogs = Activity::query()->where('user_id', $this->admin->id)->get();
        $this->assertTrue($adminLogs->contains(fn (Activity $log) => data_get($log->details, 'route') === 'management.ai-memory.store'
            && collect(data_get($log->details, 'models', []))->contains(fn (array $m) => $m['model_type'] === AiMemory::class && $m['fiscal_year_id'] === $this->year->id && $m['event'] === 'created')));
        $this->assertTrue($adminLogs->contains(fn (Activity $log) => data_get($log->details, 'route') === 'management.ai-memory.update'
            && collect(data_get($log->details, 'models', []))->contains(fn (array $m) => $m['model_type'] === AiMemory::class && $m['event'] === 'updated' && ($m['old']['content'] ?? null) === 'Admin rule 1405')));
        $this->assertTrue($adminLogs->contains(fn (Activity $log) => data_get($log->details, 'route') === 'management.ai-memory.destroy'
            && collect(data_get($log->details, 'models', []))->contains(fn (array $m) => $m['model_type'] === AiMemory::class && $m['event'] === 'deleted')));
    }

    public function test_memory_service_rejects_blank_or_oversized_content(): void
    {
        config(['ai-memory.max_item_length' => 10]);
        $service = app(AiMemoryService::class);

        try {
            $service->create($this->user, $this->year, '   ');
            $this->fail('Blank memory content must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('content', $exception->errors());
        }

        try {
            $service->create($this->user, $this->year, str_repeat('الف', 11));
            $this->fail('Oversized memory content must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('content', $exception->errors());
        }
    }

    public function test_home_widget_renders_memory_controls_for_ai_users(): void
    {
        $this->user->givePermissionTo([
            Permission::firstOrCreate(['name' => 'home']),
            Permission::firstOrCreate(['name' => 'documents.show']),
        ]);

        $response = $this->actingAs($this->user)
            ->get(route('home'))
            ->assertOk()
            ->assertSee('data-ai-memory-toggle', false)
            ->assertSee('data-ai-memory-panel', false)
            ->assertSee('data-ai-memory-reload', false)
            ->assertSee('memoryIndexUrl', false)
            ->assertSee('activeFiscalYearId', false);

        $decoded = preg_replace('#\\\\+/#', '/', html_entity_decode($response->getContent())) ?? '';
        $this->assertStringContainsString(route('ai.chat.memory.index'), $decoded);
        $this->assertMatchesRegularExpression('/(?:\\\\u0022|")activeFiscalYearId(?:\\\\u0022|")\s*:\s*'.$this->year->id.'\b/', $decoded);
    }

    public function test_superadmin_can_disable_built_in_memory_via_ai_settings(): void
    {
        $this->user->givePermissionTo([
            Permission::firstOrCreate(['name' => 'home']),
            Permission::firstOrCreate(['name' => 'documents.show']),
        ]);

        $memory = AiMemory::create([
            'user_id' => $this->user->id,
            'fiscal_year_id' => $this->year->id,
            'content' => 'Hidden when disabled',
        ]);

        $this->actingAs($this->admin)
            ->put(route('management.ai-settings.update'), [
                'ai_enabled' => '1',
                'ai_memory_enabled' => '0',
                'ai_provider' => 'openai',
                'ai_model' => 'gpt-4.1-mini',
                'ai_default_user_daily_tokens' => 50000,
                'ai_default_company_daily_tokens' => 500000,
                'ai_default_rpm' => 15,
            ])
            ->assertRedirect(route('management.ai-settings.index'));

        $this->assertFalse(app(AiMemoryService::class)->isEnabled());

        // Assistant omits memory tools and prompt injection, and tool handles fail closed.
        $agent = new AccountingAssistantAgent($this->user, $this->year);
        $this->assertNotContains('add_my_memory', $agent->authorizedToolNames());
        $this->assertNotContains('update_my_memory', $agent->authorizedToolNames());
        $this->assertNotContains('delete_my_memory', $agent->authorizedToolNames());
        $this->assertStringNotContainsString('Hidden when disabled', $agent->instructions());
        $this->assertStringContainsString(
            __('AI memory is disabled.'),
            (string) (new AddMemoryTool($this->user, $this->year))->handle(new ToolRequest(['content' => 'Blocked'])),
        );

        // User chat widget hides memory controls and endpoints return 403.
        $this->actingAs($this->user)
            ->get(route('home'))
            ->assertOk()
            ->assertDontSee('data-ai-memory-toggle', false)
            ->assertDontSee('data-ai-memory-panel', false);
        $this->getJson(route('ai.chat.memory.index', ['expected_fiscal_year_id' => $this->year->id]))->assertForbidden();
        $this->postJson(route('ai.chat.memory.store'), [
            'content' => 'Blocked',
            'expected_fiscal_year_id' => $this->year->id,
        ])->assertForbidden();
        $this->putJson(route('ai.chat.memory.update', $memory), [
            'content' => 'Blocked',
            'expected_fiscal_year_id' => $this->year->id,
        ])->assertForbidden();
        $this->deleteJson(route('ai.chat.memory.destroy', [
            'memory' => $memory,
            'expected_fiscal_year_id' => $this->year->id,
        ]))->assertForbidden();

        // Superadmin page clearly indicates disabled state while allowing cleanup.
        $this->actingAs($this->admin)
            ->get(route('management.ai-memory.index'))
            ->assertOk()
            ->assertSee(__('Disabled'))
            ->assertSee(route('management.ai-settings.index'), false);

        // Re-enabling restores normal behavior.
        $this->put(route('management.ai-settings.update'), [
            'ai_enabled' => '1',
            'ai_memory_enabled' => '1',
            'ai_provider' => 'openai',
            'ai_model' => 'gpt-4.1-mini',
            'ai_default_user_daily_tokens' => 50000,
            'ai_default_company_daily_tokens' => 500000,
            'ai_default_rpm' => 15,
        ])->assertRedirect(route('management.ai-settings.index'));

        $this->assertTrue(app(AiMemoryService::class)->isEnabled());
        $this->actingAs($this->user)
            ->getJson(route('ai.chat.memory.index', ['expected_fiscal_year_id' => $this->year->id]))
            ->assertOk()
            ->assertJsonCount(1, 'memories');
    }
}
