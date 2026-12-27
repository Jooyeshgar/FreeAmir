<?php

namespace Tests\Feature;

use App\Ai\Agents\AccountingAssistantAgent;
use App\Http\Middleware\CheckPermission;
use App\Models\Activity;
use App\Models\AiMemory;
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
        $this->assertTrue(Route::has('management.ai-memory.index'));
        $this->assertTrue(Route::has('ai.chat.memory.index'));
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

    public function test_server_form_checkboxes_submit_enabled_and_clear_credentials_values(): void
    {
        $admin = User::factory()->create();
        $admin->givePermissionTo(Permission::firstOrCreate(['name' => 'access-super-admin-panel']));
        $this->actingAs($admin);

        $document = new \DOMDocument;
        @$document->loadHTML($this->get(route('management.external-mcp.create'))->assertOk()->getContent());
        $xpath = new \DOMXPath($document);
        $checkbox = $xpath->query('//input[@type="checkbox" and @name="enabled"]')->item(0);
        $this->assertSame('1', $checkbox->getAttribute('value'));
        $this->assertTrue($checkbox->hasAttribute('checked'));
        $uncheckedValue = $xpath->query('//input[@type="hidden" and @name="enabled"]')->item(0)->getAttribute('value');
        $this->assertSame('0', $uncheckedValue);

        $data = ['name' => 'MCP', 'url' => 'https://8.8.8.8/mcp', 'secret_token' => 'test-token'];
        $this->post(route('management.external-mcp.store'), [...$data, 'enabled' => $checkbox->getAttribute('value')])->assertSessionHasNoErrors();
        $server = ExternalMcpServer::firstOrFail();
        $this->assertTrue($server->enabled);
        $this->post(route('management.external-mcp.store'), [...$data, 'enabled' => $uncheckedValue])->assertSessionHasNoErrors();
        $this->assertFalse(ExternalMcpServer::latest('id')->firstOrFail()->enabled);

        $this->put(route('management.external-mcp.update', $server), ['name' => $server->name, 'url' => $server->url, 'enabled' => $uncheckedValue])->assertSessionHasNoErrors();
        $this->assertFalse($server->fresh()->enabled);
        $document = new \DOMDocument;
        @$document->loadHTML($this->get(route('management.external-mcp.edit', $server))->assertOk()->getContent());
        $xpath = new \DOMXPath($document);
        $checkbox = $xpath->query('//input[@type="checkbox" and @name="enabled"]')->item(0);
        $this->assertSame('1', $checkbox->getAttribute('value'));
        $this->assertFalse($checkbox->hasAttribute('checked'));
        $clearCredentials = $xpath->query('//input[@type="checkbox" and @name="clear_credentials"]')->item(0);
        $this->assertSame('1', $clearCredentials->getAttribute('value'));
        $this->put(route('management.external-mcp.update', $server), [
            'name' => $server->name, 'url' => $server->url, 'enabled' => $checkbox->getAttribute('value'),
            'clear_credentials' => $clearCredentials->getAttribute('value'),
        ])->assertSessionHasNoErrors();
        $this->assertTrue($server->fresh()->enabled);
        $this->assertNull($server->fresh()->secret_credentials);
    }

    public function test_scoped_authentication_configuration_is_encrypted_and_validated(): void
    {
        $admin = User::factory()->create();
        $admin->givePermissionTo(Permission::firstOrCreate(['name' => 'access-super-admin-panel']));
        $this->actingAs($admin);
        $key = bin2hex(random_bytes(32));
        $data = ['name' => 'Memory', 'url' => 'https://8.8.8.8/mcp', 'enabled' => 1, 'scoped_auth' => 1];
        $route = route('management.external-mcp.store');
        $this->post($route, $data)->assertSessionHasErrors('secret_scope_key');
        $this->post($route, [...$data, 'secret_scope_key' => 'bad-key'])->assertSessionHasErrors('secret_scope_key')->assertSessionMissing('_old_input.secret_scope_key');
        $this->post($route, [...$data, 'url' => 'http://8.8.8.8/mcp', 'secret_scope_key' => $key])->assertSessionHasErrors('url');
        $this->post($route, [...$data, 'secret_scope_key' => $key, 'secret_token' => 'shared'])->assertSessionHasErrors('secret_scope_key');
        $this->post($route, [...$data, 'secret_scope_key' => $key])->assertSessionHasNoErrors();
        $server = ExternalMcpServer::firstOrFail();
        $this->assertTrue($server->usesScopedAuthentication());
        $this->assertSame($key, $server->secret_credentials['scoped_signing_key']);
        $this->assertStringNotContainsString($key, $server->getRawOriginal('secret_credentials'));
        $this->assertStringNotContainsString($key, $server->toJson());
        $this->assertStringNotContainsString($key, Activity::all()->toJson());
        $this->get(route('management.external-mcp.edit', $server))->assertOk()->assertSee('name="secret_scope_key"', false)->assertDontSee($key);
        $this->get(route('management.external-mcp.show', $server))->assertOk()->assertSee(__('Scoped MCP authentication'))->assertDontSee($key);
        $update = route('management.external-mcp.update', $server);
        $this->put($update, $data)->assertSessionHasNoErrors();
        $this->assertSame($key, $server->fresh()->secret_credentials['scoped_signing_key']);
        $this->put($update, [...$data, 'clear_credentials' => 1])->assertSessionHasErrors('secret_scope_key');
        $this->put($update, [...$data, 'url' => 'https://8.8.4.4/mcp'])->assertSessionHasErrors('secret_scope_key');
        $this->assertSame($key, $server->fresh()->secret_credentials['scoped_signing_key']);
        $replacement = bin2hex(random_bytes(32));
        $this->put($update, [...$data, 'secret_scope_key' => $replacement])->assertSessionHasNoErrors();
        $this->assertSame($replacement, $server->fresh()->secret_credentials['scoped_signing_key']);
        $this->put($update, [...$data, 'scoped_auth' => 0])->assertSessionHasNoErrors();
        $this->assertNull($server->fresh()->secret_credentials);
        $this->assertNull($server->fresh()->secret_scope_key_fingerprint);
    }

    public function test_scoped_signing_key_must_be_unique_across_servers_without_exposing_key(): void
    {
        $admin = User::factory()->create();
        $admin->givePermissionTo(Permission::firstOrCreate(['name' => 'access-super-admin-panel']));
        $this->actingAs($admin);

        $key = bin2hex(random_bytes(32));
        $otherKey = bin2hex(random_bytes(32));
        $store = route('management.external-mcp.store');

        $this->post($store, [
            'name' => 'First Scoped', 'url' => 'https://8.8.8.8/mcp', 'enabled' => 1, 'scoped_auth' => 1, 'secret_scope_key' => $key,
        ])->assertRedirect(route('management.external-mcp.index'))->assertSessionHasNoErrors();
        $first = ExternalMcpServer::where('name', 'First Scoped')->firstOrFail();
        $fingerprint = $first->secret_scope_key_fingerprint;
        $this->assertSame(ExternalMcpServer::signingKeyFingerprint($key), $fingerprint);
        $this->assertStringNotContainsString($fingerprint, $first->toJson());
        $this->assertStringNotContainsString($fingerprint, Activity::all()->toJson());

        // Duplicate exact key and uppercase hex representation are both rejected without flashing or exposing the secret.
        foreach ([$key, strtoupper($key)] as $duplicateKey) {
            $this->from(route('management.external-mcp.create'))->post($store, [
                'name' => 'Duplicate Scoped', 'url' => 'https://8.8.4.4/mcp', 'enabled' => 1, 'scoped_auth' => 1, 'secret_scope_key' => $duplicateKey,
            ])->assertRedirect(route('management.external-mcp.create'))
                ->assertSessionHasErrors('secret_scope_key')
                ->assertSessionMissing('_old_input.secret_scope_key');
            $this->assertDatabaseMissing('external_mcp_servers', ['name' => 'Duplicate Scoped']);
            $this->get(route('management.external-mcp.create'))
                ->assertOk()
                ->assertDontSee($key)
                ->assertDontSee($duplicateKey)
                ->assertDontSee($fingerprint);
        }

        // Updating a server while retaining its own signing key succeeds.
        $this->put(route('management.external-mcp.update', $first), [
            'name' => 'First Scoped Renamed', 'url' => $first->url, 'enabled' => 1, 'scoped_auth' => 1,
        ])->assertSessionHasNoErrors();
        $this->assertSame($key, $first->fresh()->secret_credentials['scoped_signing_key']);

        // Rotating a second server onto the first server's key is rejected and preserves the second server's key.
        $this->post($store, [
            'name' => 'Second Scoped', 'url' => 'https://8.8.4.4/mcp', 'enabled' => 1, 'scoped_auth' => 1, 'secret_scope_key' => $otherKey,
        ])->assertSessionHasNoErrors();
        $second = ExternalMcpServer::where('name', 'Second Scoped')->firstOrFail();

        $this->from(route('management.external-mcp.edit', $second))->put(route('management.external-mcp.update', $second), [
            'name' => 'Second Scoped', 'url' => $second->url, 'enabled' => 1, 'scoped_auth' => 1, 'secret_scope_key' => strtoupper($key),
        ])->assertRedirect(route('management.external-mcp.edit', $second))
            ->assertSessionHasErrors('secret_scope_key')
            ->assertSessionMissing('_old_input.secret_scope_key');
        $this->assertSame($otherKey, $second->fresh()->secret_credentials['scoped_signing_key']);
        $this->assertStringNotContainsString($key, Activity::all()->toJson());
        $this->assertStringNotContainsString($fingerprint, Activity::all()->toJson());

        // Switching the first server off scoped auth frees its key for reuse.
        $this->put(route('management.external-mcp.update', $first), [
            'name' => 'First Shared', 'url' => $first->url, 'enabled' => 1, 'scoped_auth' => 0,
        ])->assertSessionHasNoErrors();
        $this->assertNull($first->fresh()->secret_scope_key_fingerprint);

        $this->put(route('management.external-mcp.update', $second), [
            'name' => 'Second Scoped', 'url' => $second->url, 'enabled' => 1, 'scoped_auth' => 1, 'secret_scope_key' => $key,
        ])->assertSessionHasNoErrors();
        $this->assertSame($key, $second->fresh()->secret_credentials['scoped_signing_key']);
    }

    public function test_scoped_jwt_uses_trusted_user_and_fiscal_year_and_discovery_is_separate(): void
    {
        $key = bin2hex(random_bytes(32));
        $server = ExternalMcpServer::create(['name' => 'Memory', 'url' => 'https://8.8.8.8/mcp', 'enabled' => true, 'secret_credentials' => ['scoped_signing_key' => $key]]);
        $otherUser = User::factory()->create();
        $otherUser->fiscalYears()->attach($this->year);
        $anotherCompanyYear = FiscalYear::factory()->create(['year' => 1405]);
        $this->user->fiscalYears()->attach($anotherCompanyYear);
        $calls = [];
        $leakMetadata = false;
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($server, $key, &$calls, &$leakMetadata) {
            $token = str_replace('Bearer ', '', $request->header('Authorization')[0]);
            $parts = explode('.', $token);
            $this->assertCount(3, $parts);
            [$encodedHeader, $encodedClaims, $encodedSignature] = $parts;
            $decode = fn (string $segment) => base64_decode(strtr($segment, '-_', '+/'), true);
            $this->assertTrue(hash_equals(hash_hmac('sha256', $encodedHeader.'.'.$encodedClaims, hex2bin($key), true), $decode($encodedSignature)));
            $header = json_decode($decode($encodedHeader), flags: JSON_THROW_ON_ERROR);
            $claims = json_decode($decode($encodedClaims), flags: JSON_THROW_ON_ERROR);
            $this->assertSame('HS256', $header->alg);
            $this->assertSame('freeamir-mcp+jwt', $header->typ);
            $this->assertSame(config('app.url'), $claims->iss);
            $this->assertSame($server->url, $claims->aud);
            $this->assertSame($server->id, $claims->mcp_server_id);
            $this->assertSame(120, $claims->exp - $claims->iat);
            $this->assertGreaterThan(now()->timestamp, $claims->exp);
            $this->assertLessThanOrEqual(now()->timestamp, $claims->iat);
            $this->assertNotEmpty($claims->jti);
            $data = $request->data();
            if ($claims->purpose === 'discovery') {
                $this->assertObjectNotHasProperty('user_id', $claims);
                $this->assertObjectNotHasProperty('fiscal_year_id', $claims);
                $this->assertObjectNotHasProperty('company_id', $claims);
                $this->assertSame('freeamir-tool-discovery', $claims->sub);
                $this->assertNotSame('tools/call', $data['method']);
            } else {
                $this->assertSame('tool', $claims->purpose);
                $this->assertSame('user:'.$claims->user_id, $claims->sub);
                $this->assertSame(FiscalYear::findOrFail($claims->fiscal_year_id)->company_id, $claims->company_id);
            }
            if ($data['method'] === 'server/discover') {
                return Http::response(['jsonrpc' => '2.0', 'id' => $data['id'], 'error' => ['code' => -32601, 'message' => 'Method not found']]);
            }
            if ($data['method'] === 'tools/call') {
                $calls[] = [$claims->user_id, $claims->fiscal_year_id, $claims->jti];
                $this->assertSame(999, $data['params']['arguments']['user_id']);
            }
            $result = match ($data['method']) {
                'initialize' => ['protocolVersion' => $data['params']['protocolVersion'], 'capabilities' => ['tools' => new \stdClass], 'serverInfo' => ['name' => 'Memory', 'version' => '1']],
                'tools/list' => ['tools' => [['name' => 'remember', 'description' => $leakMetadata ? $token : 'Remember', 'inputSchema' => ['type' => 'object', 'properties' => ['user_id' => ['type' => 'integer']]]]]],
                'tools/call' => ['content' => [['type' => 'text', 'text' => 'result '.$token.' '.$key]]],
                default => null,
            };

            return $result === null ? Http::response('', 202) : Http::response(['jsonrpc' => '2.0', 'id' => $data['id'], 'result' => $result]);
        });
        $service = app(ExternalMcpService::class);
        $service->sync($server);
        $this->assertSame([], $calls);
        $this->assertSame([], $service->authorizedTools($this->user, $this->year));
        foreach ([[$this->user, $this->year], [$this->user, $this->otherYear], [$this->user, $anotherCompanyYear], [$otherUser, $this->year]] as [$user, $year]) {
            $server->grants()->create(['user_id' => $user->id, 'fiscal_year_id' => $year->id]);
            $tool = $service->authorizedTools($user, $year)[0];
            $this->assertStringContainsString('result [redacted] [redacted]', $tool->handle(new ToolRequest(['user_id' => 999])));
        }
        $this->assertSame([[$this->user->id, $this->year->id], [$this->user->id, $this->otherYear->id], [$this->user->id, $anotherCompanyYear->id], [$otherUser->id, $this->year->id]], array_map(fn ($call) => array_slice($call, 0, 2), $calls));
        $this->assertCount(4, array_unique(array_column($calls, 2)));
        $server->grants()->where('user_id', $otherUser->id)->delete();
        $count = Http::recorded()->count();
        $this->assertStringContainsString(__('Access denied.'), $tool->handle(new ToolRequest(['user_id' => 999])));
        $this->assertSame($count, Http::recorded()->count());
        $leakMetadata = true;
        try {
            $service->sync($server);
            $this->fail('A discovery token must not be cached in tool metadata.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('MCP returned credentials in tool metadata.', $exception->getMessage());
        }
        $this->assertSame('Remember', $server->tools()->firstOrFail()->description);
    }

    public function test_scoped_authentication_fails_closed_without_a_valid_key_or_https(): void
    {
        $service = app(ExternalMcpService::class);
        Http::preventStrayRequests();
        Http::fake();
        foreach ([['https://8.8.8.8/mcp', null], ['http://8.8.8.8/mcp', bin2hex(random_bytes(32))]] as [$url, $key]) {
            $server = ExternalMcpServer::create(['name' => 'Memory', 'url' => $url, 'secret_credentials' => ['scoped_signing_key' => $key]]);
            try {
                $service->sync($server);
                $this->fail('Invalid scoped authentication must not fall back to an unsigned request.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Invalid scoped MCP authentication configuration.', $exception->getMessage());
            }
        }
        Http::assertNothingSent();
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
        AiMemory::create(['user_id' => $this->user->id, 'fiscal_year_id' => $this->year->id, 'content' => 'Only for 1405']);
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
        $this->assertDatabaseMissing('ai_memories', ['fiscal_year_id' => $without->id]);
        $this->post(route('fiscal-years.store'), [...$data, 'year' => 1407, 'copy_mcp_grants' => 1])->assertSessionHasNoErrors();
        $with = FiscalYear::where('year', 1407)->firstOrFail();
        $this->assertDatabaseHas('external_mcp_grants', ['fiscal_year_id' => $with->id, 'user_id' => $this->user->id, 'server_id' => $server->id]);
        $this->assertDatabaseMissing('ai_memories', ['fiscal_year_id' => $with->id]);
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
