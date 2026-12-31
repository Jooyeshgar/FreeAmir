<?php

namespace Tests\Feature;

use App\Ai\Agents\AccountingAssistantAgent;
use App\Ai\Tools\McpAccountingToolAdapter;
use App\Extensions\MenuItem;
use App\Extensions\NavigationRegistry;
use App\Mcp\Tools\FindMenuTool;
use App\Models\Company;
use App\Models\Employee;
use App\Models\FiscalYear;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Tools\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class FindMenuToolTest extends TestCase
{
    use RefreshDatabase;

    private FiscalYear $fiscalYear;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->fiscalYear = FiscalYear::factory()->for(Company::factory()->create())->create(['year' => 1405]);
        $this->user = User::factory()->create();
        $this->user->fiscalYears()->sync([$this->fiscalYear->id]);
    }

    private function grant(string ...$permissions): void
    {
        foreach ($permissions as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
    }

    private function find(array $arguments = []): array
    {
        $adapter = new McpAccountingToolAdapter(app(FindMenuTool::class), $this->user->fresh(), $this->fiscalYear->id);

        return json_decode($adapter->handle(new Request($arguments)), true, flags: JSON_THROW_ON_ERROR);
    }

    private function menu(array $result, string $path): ?array
    {
        return collect($result['menus'])->firstWhere('menu', $path);
    }

    public static function languages(): array
    {
        return [
            'fa' => ['fa', 'فاکتورها ← پرداخت‌ها', 'دسترسی به «پرداخت‌ها»', 'تغییر وضعیت پرداخت', 'از مدیر شرکت بخواهید آن را از «مدیریت ← سیستم ← کاربران» به شما بدهد.'],
            'en' => ['en', 'Invoices → Payments', 'Access to Payments', 'Change payment status', 'Ask your company manager to grant it from Management → System → Users.'],
        ];
    }

    #[DataProvider('languages')]
    public function test_allowed_menus_have_absolute_links_and_refused_ones_only_name_the_permission(string $language, string $path, string $required, string $action, string $help): void
    {
        $result = $this->find(['language' => $language]);

        $refused = $this->menu($result, $path);
        $this->assertFalse($refused['allowed']);
        $this->assertArrayNotHasKey('url', $refused);
        $this->assertSame($required, $refused['required_permission']);
        $this->assertSame($help, $result['how_to_get_access']);
        $this->assertStringNotContainsString('payments.', json_encode($result));

        $this->grant('payments.index');
        $allowed = $this->menu($this->find(['language' => $language]), $path);
        $this->assertTrue($allowed['allowed']);
        $this->assertSame(route('payments.index'), $allowed['url']);
        $this->assertStringStartsWith('http', $allowed['url']);
        $this->assertSame([['action' => $action, 'allowed' => false, 'required_permission' => $action]], $allowed['page_actions']);

        $this->grant('payments.change-status');
        $this->assertTrue($this->menu($this->find(['language' => $language]), $path)['page_actions'][0]['allowed']);
    }

    public function test_query_matches_either_language_and_falls_back_to_every_menu(): void
    {
        $this->assertSame(['Invoices → Payments'], array_column($this->find(['language' => 'en', 'query' => 'پرداخت‌ها'])['menus'], 'menu'));
        $this->assertGreaterThan(20, count($this->find(['query' => 'no such menu'])['menus']));
    }

    public function test_managers_get_the_page_where_access_is_granted(): void
    {
        $this->grant('users.*');
        $this->assertStringContainsString(route('users.index'), $this->find(['language' => 'en'])['how_to_get_access']);

        $this->grant('access-super-admin-panel', 'roles.*');
        $this->assertStringContainsString(route('roles.index'), $this->find(['language' => 'en'])['how_to_get_access']);
    }

    public function test_super_admin_and_disabled_items_are_not_shown(): void
    {
        $navigation = app(NavigationRegistry::class);
        $navigation->register(new MenuItem(id: 'test.roles', label: 'Test roles', route: 'roles.index'));
        $navigation->register(new MenuItem(id: 'test.disabled', label: 'Test disabled', route: 'about', visible: fn (array $context): bool => false));
        $navigation->register(new MenuItem(id: 'test.missing', label: 'Test missing', route: 'not.registered'));
        $this->grant('roles.*');

        $names = array_column($this->find(['language' => 'en'])['menus'], 'menu');
        $this->assertNotContains('Test roles', $names);
        $this->assertNotContains('Test disabled', $names);
        $this->assertNotContains('Test missing', $names);

        $this->grant('access-super-admin-panel');
        $this->assertContains('Test roles', array_column($this->find(['language' => 'en'])['menus'], 'menu'));
    }

    public function test_employee_pages_need_an_employee_record(): void
    {
        $this->grant('employee-portal.*');
        $refused = $this->menu($this->find(['language' => 'en']), 'My Portal → Dashboard');
        $this->assertFalse($refused['allowed']);
        $this->assertSame('An employee record linked to your account', $refused['required_permission']);

        Employee::factory()->create(['user_id' => $this->user->id, 'fiscal_year_id' => $this->fiscalYear->id]);
        $this->assertTrue($this->menu($this->find(['language' => 'en']), 'My Portal → Dashboard')['allowed']);
    }

    public function test_mcp_clients_get_the_menu_with_full_links(): void
    {
        $this->grant('api.access', 'payments.index');
        $token = $this->user->createToken('test', ['*'])->plainTextToken;

        $response = $this->withToken($token)->postJson('/api/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'find_menu', 'arguments' => ['language' => 'en', 'query' => 'Payments', 'fiscal_year_id' => $this->fiscalYear->id]],
        ])->assertOk();

        $result = json_decode($response->json('result.content.0.text'), true);
        $this->assertSame(route('payments.index'), $result['menus'][0]['url']);
    }

    public function test_assistant_instructions_cover_menus_support_and_internal_names(): void
    {
        $this->grant('ai.use');
        $agent = new AccountingAssistantAgent($this->user, $this->fiscalYear);
        $instructions = $agent->instructions();

        $this->assertContains('find_menu', $agent->authorizedToolNames());
        $this->assertStringContainsString('contact@freeamir.ir', $instructions);
        $this->assertStringContainsString('+98 31 3212 1091', $instructions);
        $this->assertStringContainsString('Never show internal tool names', $instructions);
    }

    public function test_payment_guides_say_where_the_approve_button_is(): void
    {
        foreach (['payments.md' => ['ستون **عملیات**', '**فاکتورها ← پرداخت‌ها**'], 'payments.en.md' => ['**Action** column', '**Invoices → Payments**']] as $file => $phrases) {
            $guide = file_get_contents(base_path("docs/invoices/payments/{$file}"));
            foreach ($phrases as $phrase) {
                $this->assertStringContainsString($phrase, $guide);
            }
        }
    }
}
