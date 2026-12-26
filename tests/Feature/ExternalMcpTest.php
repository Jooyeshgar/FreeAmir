<?php

namespace Tests\Feature;

use App\Ai\Agents\AccountingAssistantAgent;
use App\Http\Middleware\CheckPermission;
use App\Models\Activity;
use App\Models\Company;
use App\Models\ExternalMcpGrant;
use App\Models\ExternalMcpServer;
use App\Models\FiscalYear;
use App\Models\User;
use App\Services\ExternalMcpService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Laravel\Ai\Tools\Request as ToolRequest;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ExternalMcpTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private FiscalYear $year;

    private FiscalYear $otherYear;

    protected function setUp(): void
    {
        parent::setUp();
        $company = Company::factory()->create();
        $this->year = FiscalYear::factory()->for($company)->create(['year' => 1405]);
        $this->otherYear = FiscalYear::factory()->for($company)->create(['year' => 1404]);
        $this->user = User::factory()->create();
        $this->user->fiscalYears()->attach([$this->year->id, $this->otherYear->id]);
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'ai.use']));
        config(['active-fiscal-year-id' => $this->year->id, 'active-company-id' => $company->id]);
        $this->withCookies(['active-fiscal-year-id' => (string) $this->year->id]);
        $_COOKIE['active-fiscal-year-id'] = (string) $this->year->id;
    }

    public function test_admin_credentials_are_encrypted_and_hidden_and_access_is_restricted(): void
    {
        $admin = User::factory()->create();
        $admin->givePermissionTo(Permission::firstOrCreate(['name' => 'access-super-admin-panel']));
        $this->actingAs($this->user)->get(route('management.external-mcp.index'))->assertForbidden();
        $this->get(route('management.external-mcp.create'))->assertForbidden();
        $this->actingAs($admin)->get(route('management.external-mcp.index'))
            ->assertOk()->assertSee(route('management.external-mcp.create'), false)->assertDontSee('name="secret_token"', false);
        $this->get(route('management.external-mcp.create'))->assertOk()
            ->assertSee('action="'.route('management.external-mcp.store').'"', false)
            ->assertSee('autocomplete="new-password"', false);
        $this->from(route('management.external-mcp.create'))->post(route('management.external-mcp.store'), [
            'name' => 'External', 'url' => 'https://8.8.8.8/mcp', 'enabled' => 1, 'secret_headers' => 'invalid-test-header',
        ])->assertRedirect(route('management.external-mcp.create'))->assertSessionHasErrors('secret_headers')->assertSessionMissing('_old_input.secret_headers');
        $this->from(route('management.external-mcp.create'))->post(route('management.external-mcp.store'), [
            'name' => 'External', 'url' => 'https://user:private-url-secret@8.8.8.8/mcp', 'enabled' => 1,
        ])->assertRedirect(route('management.external-mcp.create'))->assertSessionHasErrors('url');
        $this->get(route('management.external-mcp.create'))->assertOk()->assertDontSee('private-url-secret');
        $this->from(route('management.external-mcp.create'))->post(route('management.external-mcp.store'), [
            'name' => 'External', 'url' => 'https://8.8.8.8/mcp', 'enabled' => 1, 'secret_token' => 'private-token-2026',
        ])->assertRedirect(route('management.external-mcp.index'))->assertSessionHasNoErrors();
        $server = ExternalMcpServer::firstOrFail();
        $this->assertSame('private-token-2026', $server->secret_credentials['token']);
        $this->assertStringNotContainsString('private-token-2026', $server->getRawOriginal('secret_credentials'));
        $this->assertStringNotContainsString('private-token-2026', $server->toJson());
        $this->assertStringNotContainsString('private-token-2026', Activity::all()->toJson());
        $this->get(route('management.external-mcp.index'))
            ->assertOk()
            ->assertSee(route('management.external-mcp.index'), false)
            ->assertSee(route('management.external-mcp.create'), false)
            ->assertSee(route('management.external-mcp.edit', $server), false)
            ->assertDontSee('name="secret_token"', false)
            ->assertDontSee('private-token-2026');
        $this->actingAs($this->user)->get(route('management.external-mcp.edit', $server))->assertForbidden();
        $this->actingAs($admin)->get(route('management.external-mcp.edit', $server))->assertOk()
            ->assertSee('id="secret_token"', false)
            ->assertSee('autocomplete="new-password"', false)
            ->assertDontSee('private-token-2026');
        $this->get(route('management.ai-settings.index'))->assertOk()
            ->assertSee(route('management.external-mcp.index'), false);
        $this->assertFalse(Route::has('management.ai-memory.index'));
        $this->assertFalse(Route::has('ai.chat.memory.index'));
        $this->put(route('management.external-mcp.update', $server), [
            'name' => 'External', 'url' => $server->url, 'enabled' => 1, 'secret_headers' => '{"X-API-Key":"private-header-2026"}',
        ])->assertRedirect(route('management.external-mcp.index'))->assertSessionHasNoErrors();
        $this->assertSame(['X-API-Key' => 'private-header-2026'], $server->fresh()->secret_credentials['headers']);
        $this->assertStringNotContainsString('private-header-2026', Activity::all()->toJson());
        $this->get(route('management.external-mcp.index'))->assertOk()->assertDontSee('private-header-2026');
        $this->from(route('management.external-mcp.edit', $server))->put(route('management.external-mcp.update', $server), [
            'name' => 'External', 'url' => $server->url, 'enabled' => 1, 'secret_headers' => 'private-invalid-secret',
        ])->assertRedirect(route('management.external-mcp.edit', $server))->assertSessionHasErrors('secret_headers')->assertSessionMissing('_old_input.secret_headers');
        $this->get(route('management.external-mcp.edit', $server))->assertOk()->assertDontSee('private-invalid-secret')->assertDontSee('private-header-2026');
    }

    public function test_server_index_totals_and_details_support_editing_and_deletion(): void
    {
        $admin = User::factory()->create();
        $admin->givePermissionTo(Permission::firstOrCreate(['name' => 'access-super-admin-panel']));
        $first = ExternalMcpServer::create(['name' => 'First MCP', 'url' => 'https://8.8.8.8/mcp', 'enabled' => true, 'secret_credentials' => ['token' => 'private-server-token']]);
        $second = ExternalMcpServer::create(['name' => 'Second MCP', 'url' => 'https://8.8.4.4/mcp', 'enabled' => false]);
        $first->tools()->create(['name' => 'first_lookup', 'name_hash' => hash('sha256', 'first_lookup'), 'input_schema' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string']]], 'enabled' => true]);
        $second->tools()->create(['name' => 'second_lookup', 'name_hash' => hash('sha256', 'second_lookup'), 'input_schema' => ['type' => 'object'], 'enabled' => false]);
        ExternalMcpGrant::create(['server_id' => $first->id, 'user_id' => $this->user->id, 'fiscal_year_id' => $this->year->id]);

        $this->actingAs($this->user)->get(route('management.external-mcp.show', $first))->assertForbidden();
        $this->actingAs($admin)->get(route('management.external-mcp.index'))->assertOk()
            ->assertViewHas('servers', fn ($servers) => $servers->count() === 2
                && $servers->sum('tools_count') === 2 && $servers->sum('enabled_tools_count') === 1 && $servers->sum('grants_count') === 1)
            ->assertSee(route('management.external-mcp.show', $first), false)
            ->assertSee(route('management.external-mcp.edit', $first), false)
            ->assertSee('action="'.route('management.external-mcp.destroy', $first).'"', false)
            ->assertDontSee('private-server-token')->assertDontSee('first_lookup');

        $this->get(route('management.external-mcp.show', $first))->assertOk()
            ->assertSee('First MCP')->assertSee('first_lookup')->assertSee('query')
            ->assertSee($this->user->email)->assertDontSee('second_lookup')->assertDontSee('private-server-token')
            ->assertSee(route('management.external-mcp.edit', ['server' => $first, 'return_to' => 'show']), false)
            ->assertSee('action="'.route('management.external-mcp.destroy', $first).'"', false);
        $this->get(route('management.external-mcp.edit', ['server' => $first, 'return_to' => 'show']))->assertOk()->assertSee('name="return_to" value="show"', false);
        $this->put(route('management.external-mcp.update', $first), ['name' => 'Updated MCP', 'url' => $first->url, 'enabled' => 1, 'return_to' => 'show'])
            ->assertRedirect(route('management.external-mcp.show', $first));
        $this->assertSame('Updated MCP', $first->fresh()->name);
        $this->from(route('management.external-mcp.show', $first))->delete(route('management.external-mcp.destroy', $first))->assertRedirect(route('management.external-mcp.index'));
        $this->assertDatabaseMissing('external_mcp_servers', ['id' => $first->id]);
        $this->assertDatabaseMissing('external_mcp_tools', ['server_id' => $first->id]);
        $this->assertDatabaseMissing('external_mcp_grants', ['server_id' => $first->id]);
        $this->from(route('management.external-mcp.index'))->delete(route('management.external-mcp.destroy', $second))->assertRedirect(route('management.external-mcp.index'));
        $this->assertDatabaseMissing('external_mcp_servers', ['id' => $second->id]);
    }

    public function test_cached_tools_sync_and_execution_are_scoped_and_survive_outages(): void
    {
        $server = ExternalMcpServer::create(['name' => 'A', 'url' => 'https://8.8.8.8/mcp', 'secret_credentials' => ['token' => 'secret-token-xyz']]);
        $names = ['lookup'];
        $offline = false;
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$names, &$offline) {
            if ($offline) {
                return Http::response('unavailable', 503);
            }
            $this->assertSame(['Bearer secret-token-xyz'], $request->header('Authorization'));
            $data = $request->data();
            if ($data['method'] === 'server/discover') {
                return Http::response(['jsonrpc' => '2.0', 'id' => $data['id'], 'error' => ['code' => -32601, 'message' => 'Method not found']]);
            }
            $offset = (int) ($data['params']['cursor'] ?? 0);
            $result = match ($data['method']) {
                'initialize' => ['protocolVersion' => $data['params']['protocolVersion'], 'capabilities' => ['tools' => new \stdClass], 'serverInfo' => ['name' => 'Test', 'version' => '1']],
                'tools/list' => ['tools' => array_map(fn ($name) => ['name' => $name, 'description' => $name, 'inputSchema' => ['type' => 'object', 'properties' => new \stdClass]], array_slice($names, $offset, 1))],
                'tools/call' => ['content' => [['type' => 'text', 'text' => 'result secret-token-xyz']]],
                default => null,
            };

            if ($data['method'] === 'tools/list' && $offset + 1 < count($names)) {
                $result['nextCursor'] = (string) ($offset + 1);
            }

            return $result === null ? Http::response('', 202) : Http::response(['jsonrpc' => '2.0', 'id' => $data['id'], 'result' => $result]);
        });
        $service = app(ExternalMcpService::class);
        $service->sync($server);
        $lookup = $server->tools()->firstOrFail();
        $this->assertTrue($lookup->enabled);
        $lookup->update(['enabled' => false]);
        $names[] = 'new_tool';
        $service->sync($server);
        $this->assertFalse($lookup->fresh()->enabled);
        $this->assertTrue($server->tools()->where('name', 'new_tool')->firstOrFail()->enabled);
        config(['external-mcp.auto_enable_tools' => false]);
        $names[] = 'pending';
        $service->sync($server);
        $this->assertFalse($server->tools()->where('name', 'pending')->firstOrFail()->enabled);
        ExternalMcpGrant::create(['server_id' => $server->id, 'user_id' => $this->user->id, 'fiscal_year_id' => $this->year->id]);
        $count = Http::recorded()->count();
        $tools = $service->authorizedTools($this->user, $this->year);
        $this->assertCount(1, $tools);
        $this->assertSame([], $service->authorizedTools($this->user, $this->otherYear));
        $otherUser = User::factory()->create();
        $otherUser->fiscalYears()->attach($this->year);
        $this->assertSame([], $service->authorizedTools($otherUser, $this->year));
        $this->assertContains($tools[0]->name(), (new AccountingAssistantAgent($this->user, $this->year))->authorizedToolNames());
        $this->assertSame($count, Http::recorded()->count());
        $this->assertStringContainsString('result [redacted]', $tools[0]->handle(new ToolRequest));
        $offline = true;
        $this->assertStringContainsString(__('The external MCP tool is temporarily unavailable.'), $tools[0]->handle(new ToolRequest));
        $this->assertCount(1, $service->authorizedTools($this->user, $this->year));
        $server->grants()->delete();
        $count = Http::recorded()->count();
        $this->assertStringContainsString(__('Access denied.'), $tools[0]->handle(new ToolRequest));
        $this->assertSame($count, Http::recorded()->count());
    }

    public function test_admin_grants_and_allowlist_are_enforced_for_same_named_tools_on_separate_servers(): void
    {
        $admin = User::factory()->create();
        $admin->givePermissionTo(Permission::firstOrCreate(['name' => 'access-super-admin-panel']));
        $first = ExternalMcpServer::create(['name' => 'First', 'url' => 'https://8.8.8.8/mcp']);
        $second = ExternalMcpServer::create(['name' => 'Second', 'url' => 'https://8.8.4.4/mcp']);
        $metadata = ['name' => 'lookup', 'name_hash' => hash('sha256', 'lookup'), 'input_schema' => ['type' => 'object'], 'enabled' => true];
        $firstTool = $first->tools()->create($metadata);
        $second->tools()->create($metadata);
        $grant = ['user_id' => $this->user->id, 'fiscal_year_id' => $this->year->id];
        $this->actingAs($this->user)->post(route('management.external-mcp.grants.store', $first), $grant)->assertForbidden();
        $this->actingAs($admin)->post(route('management.external-mcp.grants.store', $first), $grant)->assertSessionHasNoErrors();
        $this->post(route('management.external-mcp.grants.store', $second), $grant)->assertSessionHasNoErrors();
        $service = app(ExternalMcpService::class);
        $tools = $service->authorizedTools($this->user, $this->year);
        $this->assertCount(2, $tools);
        $this->assertNotSame($tools[0]->name(), $tools[1]->name());
        $this->put(route('management.external-mcp.tools.update', [$second, $firstTool]), ['enabled' => 0])->assertNotFound();
        $this->put(route('management.external-mcp.tools.update', [$first, $firstTool]), ['enabled' => 0])->assertSessionHasNoErrors();
        $this->assertCount(1, $service->authorizedTools($this->user, $this->year));
        $this->delete(route('management.external-mcp.grants.destroy', [$second, $second->grants()->firstOrFail()]))->assertSessionHasNoErrors();
        $this->assertSame([], $service->authorizedTools($this->user, $this->year));
    }

    public function test_custom_headers_are_sent_and_private_endpoints_are_rejected_by_default(): void
    {
        $server = ExternalMcpServer::create(['name' => 'Headers', 'url' => 'https://8.8.8.8/mcp', 'secret_credentials' => ['headers' => ['X-API-Key' => 'private-header']]]);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $this->assertTrue($request->hasHeader('X-API-Key', 'private-header'));
            $data = $request->data();
            if ($data['method'] === 'server/discover') {
                return Http::response(['jsonrpc' => '2.0', 'id' => $data['id'], 'error' => ['code' => -32601, 'message' => 'Method not found']]);
            }
            $result = match ($data['method']) {
                'initialize' => ['protocolVersion' => $data['params']['protocolVersion'], 'capabilities' => ['tools' => new \stdClass], 'serverInfo' => ['name' => 'Test', 'version' => '1']],
                'tools/list' => ['tools' => []],
                default => null,
            };

            return $result === null ? Http::response('', 202) : Http::response(['jsonrpc' => '2.0', 'id' => $data['id'], 'result' => $result]);
        });
        $service = app(ExternalMcpService::class);
        $service->sync($server);
        $this->assertNotNull($server->fresh()->synced_at);
        $private = ExternalMcpServer::create(['name' => 'Private', 'url' => 'http://127.0.0.1/mcp']);
        $count = Http::recorded()->count();
        try {
            $service->sync($private);
            $this->fail('Private MCP endpoints must be rejected by default.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('permitted network', $exception->getMessage());
        }
        $this->assertSame($count, Http::recorded()->count());
    }

    public function test_copy_permission_is_managed_manually_across_role_seeding(): void
    {
        $permission = Permission::findByName('copy_mcp_grants', 'web');
        $seeder = app(RolesAndPermissionsSeeder::class);
        $seeder->seedPermissionsAndRoles();
        $this->assertSame(0, $permission->roles()->count());
        $this->assertSame(0, $permission->users()->count());

        $role = Role::findByName(__('Accountant'), 'web');
        $role->givePermissionTo($permission);
        $seeder->seedPermissionsAndRoles();

        $this->assertSame([$role->id], $permission->roles()->pluck('roles.id')->all());
    }

    public function test_year_creation_requires_copy_permission_and_opt_in_for_grants(): void
    {
        $permission = Permission::findByName('copy_mcp_grants', 'web');
        $this->assertSame(0, $permission->roles()->count());
        $this->assertSame(0, $permission->users()->count());
        $server = ExternalMcpServer::create(['name' => 'A', 'url' => 'https://8.8.8.8/mcp']);
        ExternalMcpGrant::create(['server_id' => $server->id, 'user_id' => $this->user->id, 'fiscal_year_id' => $this->year->id]);
        $data = ['company_id' => $this->year->company_id, 'source_year_id' => $this->year->id, 'tables_to_copy' => ['subjects']];
        $this->withoutMiddleware(CheckPermission::class)->actingAs($this->user);
        $this->get(route('fiscal-years.create'))->assertOk()->assertDontSee('name="copy_mcp_grants"', false);
        $this->post(route('fiscal-years.store'), [...$data, 'year' => 1406, 'copy_mcp_grants' => 1])->assertForbidden();
        $this->user->givePermissionTo($permission);
        $this->assertFalse($this->user->can('access-super-admin-panel'));
        $this->get(route('fiscal-years.create'))->assertOk()->assertSee('name="copy_mcp_grants"', false);
        $this->post(route('fiscal-years.store'), [...$data, 'year' => 1406])->assertSessionHasNoErrors();
        $without = FiscalYear::where('year', 1406)->firstOrFail();
        $this->assertDatabaseMissing('external_mcp_grants', ['fiscal_year_id' => $without->id]);
        $this->post(route('fiscal-years.store'), [...$data, 'year' => 1407, 'copy_mcp_grants' => 1])->assertSessionHasNoErrors();
        $with = FiscalYear::where('year', 1407)->firstOrFail();
        $this->assertDatabaseHas('external_mcp_grants', ['fiscal_year_id' => $with->id, 'user_id' => $this->user->id, 'server_id' => $server->id]);
    }

    public function test_mcp_grant_copy_preserves_source_grant(): void
    {
        $server = ExternalMcpServer::create(['name' => 'A', 'url' => 'https://8.8.8.8/mcp']);
        ExternalMcpGrant::create(['server_id' => $server->id, 'user_id' => $this->user->id, 'fiscal_year_id' => $this->year->id]);
        app(ExternalMcpService::class)->copyGrants($this->year, $this->otherYear);
        $this->assertDatabaseHas('external_mcp_grants', ['server_id' => $server->id, 'user_id' => $this->user->id, 'fiscal_year_id' => $this->otherYear->id]);
        $this->assertDatabaseHas('external_mcp_grants', ['server_id' => $server->id, 'user_id' => $this->user->id, 'fiscal_year_id' => $this->year->id]);
    }
}
