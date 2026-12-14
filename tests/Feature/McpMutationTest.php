<?php

namespace Tests\Feature;

use App\Enums\CustomerType;
use App\Enums\InvoiceStatus;
use App\Mcp\Auth\TokenAuthenticator;
use App\Mcp\Support\ContextResolver;
use App\Models\Config;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Service;
use App\Models\Subject;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseProductStock;
use App\Services\SubjectService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Process\Process;
use Tests\Helpers\SeederHelper;
use Tests\TestCase;

class McpMutationTest extends TestCase
{
    use RefreshDatabase, SeederHelper;

    private User $user;

    private FiscalYear $year;

    private CustomerGroup $customerGroup;

    private ProductGroup $productGroup;

    private Customer $customer;

    private Product $product;

    private Warehouse $warehouse;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app()->setLocale('en');
        $this->user = User::factory()->create();
        $this->year = FiscalYear::factory()->create(['year' => 1405]);
        $this->user->fiscalYears()->sync([$this->year->id]);
        config(['active-fiscal-year-id' => $this->year->id]);
        $this->importSubjects($this->year->id);
        $this->importConfigs($this->year->id);
        $this->customerGroup = CustomerGroup::factory()->withSubject()->create(['fiscal_year_id' => $this->year->id]);
        $this->productGroup = ProductGroup::factory()->withSubjects()->create(['fiscal_year_id' => $this->year->id]);
        $this->customer = Customer::factory()->withGroup($this->customerGroup)->withSubject()->create();
        $this->product = Product::factory()->withGroup($this->productGroup)->withSubjects()->create(['quantity' => 0]);
        $this->warehouse = Warehouse::create(['name' => 'Main', 'code' => 'MAIN']);
        foreach (['api.access', 'customers.store', 'customers.update', 'products.store', 'invoices.store'] as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->token = $this->user->createToken('MCP writer', ['customers.store', 'customers.update', 'products.store', 'invoices.store'])->plainTextToken;
        app('auth')->forgetGuards();
    }

    private function arguments(string $tool): array
    {
        return ['fiscal_year_id' => $this->year->id] + match ($tool) {
            'create_customer' => ['name' => 'MCP Customer', 'group_id' => $this->customerGroup->id, 'type' => 'individual'],
            'update_customer' => ['customer_id' => $this->customer->id, 'type' => 'legal_entity'],
            'create_product' => ['name' => 'MCP Product', 'group_id' => $this->productGroup->id, 'oversell' => false, 'selling_price' => 125.5],
            'create_invoice' => [
                'invoice_type' => 'sell', 'customer_id' => $this->customer->id, 'warehouse_id' => $this->warehouse->id,
                'number' => 901, 'date' => '2026-11-16', 'subtraction' => 2,
                'items' => [['item_type' => 'product', 'item_id' => $this->product->id, 'quantity' => 2, 'unit' => 125.55, 'discount' => 1, 'vat' => 10]],
            ],
        };
    }

    private function callTool(string $name, array $arguments): TestResponse
    {
        return $this->withToken($this->token)->postJson('/api/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments],
        ]);
    }

    private function created(string $tool, array $arguments): array
    {
        $response = $this->callTool($tool, $arguments)->assertOk();
        self::assertFalse($response->json('result.isError'), $response->getContent());

        return json_decode($response->json('result.content.0.text'), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_creates_customer_with_contact_details_and_subject(): void
    {
        $result = $this->created('create_customer', $this->arguments('create_customer') + ['phone' => '02112345678', 'mobile' => '09123456789', 'email' => 'mcp@example.com']);
        $customer = Customer::findOrFail($result['id']);
        self::assertSame('MCP Customer', $result['name']);
        self::assertSame($this->year->id, $customer->fiscal_year_id);
        self::assertSame('mcp@example.com', $result['email']);
        self::assertSame($this->customerGroup->subject_id, $customer->subject->parent_id);
        self::assertSame($customer->subject_id, $result['subject_id']);
    }

    public function test_creates_legal_customer_with_registration_details_and_persian_punctuation(): void
    {
        $result = $this->created('create_customer', [
            'fiscal_year_id' => $this->year->id,
            'name' => 'شرکت آزمایشی',
            'type' => 'legal_entity',
            'personal_code' => '00123456789',
            'economic_code' => '001234567890',
            'registration_number' => '00123',
            'phone' => '02112345678',
            'company_phone' => '02612345678',
            'address' => 'تهران، کوچه دوم - پلاک ۳',
            'description' => 'دفتر مرکزی، واحد ۲ – طبقه اول',
        ]);

        self::assertSame('legal_entity', $result['type']);
        self::assertSame('001234567890', $result['economic_code']);
        self::assertSame('00123', $result['registration_number']);
        self::assertSame('02612345678', $result['company_phone']);
        $this->assertDatabaseHas('customers', [
            'id' => $result['id'],
            'personal_code' => '00123456789',
            'ecnmcs_code' => '001234567890',
            'registration_number' => '00123',
            'phone' => '02112345678',
            'company_phone' => '02612345678',
            'address' => 'تهران، کوچه دوم - پلاک ۳',
            'desc' => 'دفتر مرکزی، واحد ۲ – طبقه اول',
        ]);

        $this->user->givePermissionTo(Permission::findOrCreate('customers.show', 'web'));
        $this->token = $this->user->createToken('MCP customer reader', ['customers.show'])->plainTextToken;
        app('auth')->forgetGuards();
        $customer = $this->created('get_customer', [
            'fiscal_year_id' => $this->year->id,
            'customer_id' => $result['id'],
        ])['customer'];
        self::assertSame('001234567890', $customer['economic_code']);
        self::assertSame('00123', $customer['registration_number']);
        self::assertSame('02112345678', $customer['phone']);
        self::assertSame('02612345678', $customer['company_phone']);
    }

    public function test_converts_existing_customer_to_legal_entity_and_preserves_omitted_fields(): void
    {
        $this->customer->update([
            'type' => CustomerType::INDIVIDUAL,
            'phone' => '02112345678',
            'email' => 'original@example.com',
            'rep_via_email' => true,
        ]);
        $result = $this->created('update_customer', $this->arguments('update_customer') + [
            'company_phone' => '02612345678',
            'personal_code' => '00123456789',
            'economic_code' => '001234567890',
            'registration_number' => '00123',
            'address' => 'تهران، کوچه دوم - پلاک ۳',
            'description' => 'دفتر مرکزی، واحد ۲ – طبقه اول',
        ]);

        self::assertSame('legal_entity', $result['type']);
        self::assertSame('001234567890', $result['economic_code']);
        self::assertSame('02612345678', $result['company_phone']);
        self::assertSame($this->customer->subject_id, $result['subject_id']);
        $this->assertDatabaseHas('customers', [
            'id' => $this->customer->id,
            'type' => CustomerType::LEGAL_ENTITY->value,
            'personal_code' => '00123456789',
            'ecnmcs_code' => '001234567890',
            'registration_number' => '00123',
            'phone' => '02112345678',
            'company_phone' => '02612345678',
            'address' => 'تهران، کوچه دوم - پلاک ۳',
            'desc' => 'دفتر مرکزی، واحد ۲ – طبقه اول',
            'email' => 'original@example.com',
            'rep_via_email' => true,
        ]);

        $result = $this->created('update_customer', [
            'fiscal_year_id' => $this->year->id,
            'customer_id' => $this->customer->id,
            'registration_number' => null,
        ]);
        self::assertNull($result['registration_number']);
        self::assertSame('001234567890', $result['economic_code']);
        self::assertSame('02612345678', $result['company_phone']);
        self::assertNull($this->customer->fresh()->registration_number);

        $result = $this->created('update_customer', [
            'fiscal_year_id' => $this->year->id,
            'customer_id' => $this->customer->id,
            'company_phone' => null,
        ]);
        self::assertNull($result['company_phone']);
        self::assertSame('02112345678', $result['phone']);
        self::assertNull($this->customer->fresh()->company_phone);
    }

    public function test_customer_update_rejects_duplicate_phone_and_customer_from_another_assigned_year(): void
    {
        $otherYear = FiscalYear::factory()->create();
        $this->user->fiscalYears()->attach($otherYear);
        $foreignCustomer = Customer::create(['name' => 'Foreign', 'fiscal_year_id' => $otherYear->id]);
        $this->customer->update(['type' => CustomerType::INDIVIDUAL]);
        Customer::create(['name' => 'Other customer', 'phone' => '02112345678', 'fiscal_year_id' => $this->year->id]);

        $this->callTool('update_customer', $this->arguments('update_customer') + [
            'phone' => '02112345678',
        ])->assertOk()->assertJsonPath('result.isError', true);
        $this->callTool('update_customer', array_replace($this->arguments('update_customer'), [
            'customer_id' => $foreignCustomer->id,
        ]))->assertOk()->assertJsonPath('result.isError', true);
        self::assertSame(CustomerType::INDIVIDUAL, $this->customer->fresh()->type);
    }

    public function test_creates_customer_with_default_group_and_default_type(): void
    {
        $arguments = ['fiscal_year_id' => $this->year->id, 'name' => 'Default Group Customer'];
        $result = $this->created('create_customer', $arguments);
        self::assertSame('Default Group Customer', $result['name']);
        self::assertSame($this->customerGroup->id, $result['group_id']);
        self::assertSame('individual', $result['type']);
    }

    #[TestWith(['en'])]
    #[TestWith(['fa'])]
    public function test_context_includes_customer_groups_and_warehouses(string $locale): void
    {
        $this->year->company->update(['currency' => 'Rial']);
        Config::updateOrCreate(['key' => 'app_locale', 'fiscal_year_id' => $this->year->id], ['value' => $locale, 'type' => 1, 'category' => 1]);
        $result = $this->created('get_current_context', ['fiscal_year_id' => $this->year->id]);
        self::assertSame('Rial', $result['currency']);
        self::assertSame('Rial', $result['active_fiscal_year']['currency']);
        self::assertSame('Rial', $result['available_fiscal_years'][0]['currency']);
        self::assertNotEmpty($result['customer_groups']);
        self::assertSame($this->customerGroup->id, $result['customer_groups'][0]['id']);
        self::assertNotEmpty($result['warehouses']);
        self::assertSame($this->warehouse->id, $result['warehouses'][0]['id']);
        self::assertStringContainsString($locale === 'fa' ? 'گروه‌های طرف‌حساب' : 'Customer groups', $result['human_summary']);
        self::assertStringContainsString($locale === 'fa' ? 'انبارها' : 'Warehouses', $result['human_summary']);
        self::assertStringContainsString($locale === 'fa' ? 'شناسه '.$this->customerGroup->id : 'ID '.$this->customerGroup->id, $result['human_summary']);
    }

    #[TestWith(['create_product', 'USD', 'en'])]
    #[TestWith(['create_invoice', 'USD', 'en'])]
    #[TestWith(['create_product', 'Rial', 'en'])]
    #[TestWith(['create_invoice', 'Rial', 'en'])]
    #[TestWith(['create_product', 'Rial', 'fa'])]
    #[TestWith(['create_invoice', 'Rial', 'fa'])]
    public function test_creation_uses_selected_company_currency_and_translated_messages(string $tool, string $currency, string $locale): void
    {
        $this->year->company->update(['currency' => $currency]);
        $other = FiscalYear::factory()->create();
        $other->company->update(['currency' => 'EUR']);
        $this->user->fiscalYears()->attach($other);
        config(['active-fiscal-year-id' => $other->id, 'amir.currency' => 'EUR']);
        Config::updateOrCreate(['key' => 'currency', 'fiscal_year_id' => $this->year->id], ['value' => 'EUR', 'type' => 1, 'category' => 1]);
        Config::updateOrCreate(['key' => 'app_locale', 'fiscal_year_id' => $this->year->id], ['value' => $locale, 'type' => 1, 'category' => 1]);

        $result = $this->created($tool, $this->arguments($tool));

        self::assertSame($this->year->id, $result['fiscal_year_id']);
        self::assertSame($currency, $result['currency']);
        self::assertSame(__($tool === 'create_product' ? 'Product created successfully.' : 'Invoice created successfully.', [], $locale), $result['message']);
        self::assertEquals($tool === 'create_product' ? 125.5 : 273.11, $result[$tool === 'create_product' ? 'selling_price' : 'amount']);
    }

    public function test_creates_product_with_automatic_code_price_and_four_subjects(): void
    {
        $result = $this->created('create_product', $this->arguments('create_product'));
        $product = Product::findOrFail($result['id']);
        self::assertNotEmpty($result['code']);
        self::assertEquals(125.5, $result['selling_price']);
        self::assertEquals(0, $product->quantity);
        foreach (['income_subject_id', 'sales_returns_subject_id', 'cogs_subject_id', 'inventory_subject_id'] as $column) {
            self::assertNotNull($product->$column);
            self::assertEquals($this->year->id, Subject::findOrFail($product->$column)->fiscal_year_id);
        }
    }

    public function test_product_and_created_subjects_are_rolled_back_when_subject_creation_fails(): void
    {
        $subjects = Subject::count();
        $subjectService = $this->partialMock(SubjectService::class);
        $subjectService->shouldReceive('createSubject')->once()->ordered()->passthru();
        $subjectService->shouldReceive('createSubject')->once()->ordered()
            ->andThrow(new InvalidArgumentException('Subject creation failed.'));

        $this->callTool('create_product', $this->arguments('create_product'))
            ->assertOk()
            ->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', 'Subject creation failed.');

        self::assertSame(1, Product::count());
        self::assertSame($subjects, Subject::count());
    }

    public function test_product_vat_persists_at_two_decimal_places(): void
    {
        $result = $this->created('create_product', $this->arguments('create_product') + ['vat' => 0.00001]);

        self::assertSame('0.00', Product::findOrFail($result['id'])->vat);
    }

    public function test_product_code_accepts_20_digits_and_rejects_21_with_a_field_error(): void
    {
        $arguments = $this->arguments('create_product');
        $code = str_repeat('1', 20);
        $result = $this->created('create_product', $arguments + ['code' => $code]);
        self::assertSame($code, Product::findOrFail($result['id'])->code);

        $response = $this->callTool('create_product', $arguments + ['code' => $code.'1'])
            ->assertOk()->assertJsonPath('result.isError', true);
        $error = json_decode($response->json('result.content.0.text'), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('arguments.code', $error['errors']);
        self::assertSame(2, Product::count());
    }

    #[TestWith(['2025-11-16'])]
    #[TestWith(['2027-03-21'])]
    #[TestWith([null])]
    public function test_invoice_rejects_out_of_year_explicit_and_default_dates(?string $date): void
    {
        $this->travelTo(now()->setDate(2025, 11, 16));
        $arguments = $this->arguments('create_invoice');
        if ($date === null) {
            unset($arguments['date']);
        } else {
            $arguments['date'] = $date;
        }

        $response = $this->callTool('create_invoice', $arguments)
            ->assertOk()->assertJsonPath('result.isError', true);
        $error = json_decode($response->json('result.content.0.text'), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('date', $error['errors']);
        self::assertSame(0, Invoice::count());
    }

    #[TestWith(['2026-03-21'])]
    #[TestWith(['2027-03-20'])]
    public function test_invoice_accepts_both_fiscal_year_boundaries(string $date): void
    {
        $this->travelTo(now()->setDate(2025, 11, 16));
        $result = $this->created('create_invoice', array_replace($this->arguments('create_invoice'), ['date' => $date]));

        self::assertSame($date, Invoice::findOrFail($result['id'])->date->toDateString());
    }

    #[TestWith(['sell', 'en'])]
    #[TestWith(['sell', 'fa'])]
    #[TestWith(['buy', 'en'])]
    #[TestWith(['buy', 'fa'])]
    public function test_creates_only_draft_invoices_without_posting_or_inventory_changes(string $type, string $locale): void
    {
        app()->setLocale($locale);
        Config::updateOrCreate(['key' => 'app_locale', 'fiscal_year_id' => $this->year->id], ['value' => $locale, 'type' => 1, 'category' => 1]);
        $documents = Document::count();
        $arguments = $this->arguments('create_invoice');
        $arguments['invoice_type'] = $type;
        $result = $this->created('create_invoice', $arguments);
        $invoice = Invoice::findOrFail($result['id']);
        self::assertSame($type === 'sell' ? InvoiceStatus::PRE_INVOICE : InvoiceStatus::PENDING, $invoice->status);
        self::assertSame($this->user->id, $invoice->creator_id);
        self::assertSame('2026-11-16', $invoice->date->format('Y-m-d'));
        self::assertFalse($result['approved']);
        self::assertEquals(273.11, $result['amount']);
        self::assertEquals(25.01, $result['vat']);
        self::assertCount(1, $result['items']);
        self::assertNull($invoice->document_id);
        self::assertSame($documents, Document::count());
        self::assertEquals(0, $this->product->fresh()->quantity);
        self::assertSame(0, WarehouseProductStock::count());
    }

    #[TestWith(['en'])]
    #[TestWith(['fa'])]
    public function test_shared_invoice_request_preserves_product_and_service_items(string $locale): void
    {
        Config::updateOrCreate(['key' => 'app_locale', 'fiscal_year_id' => $this->year->id], ['value' => $locale, 'type' => 1, 'category' => 1]);
        $service = Service::factory()->withGroup()->withSubject()->create();
        $arguments = $this->arguments('create_invoice');
        $arguments['items'][] = ['item_type' => 'service', 'item_id' => $service->id, 'quantity' => 1, 'unit' => 50];

        $result = $this->created('create_invoice', $arguments);

        self::assertSame('2026-11-16', $result['date']);
        self::assertEquals(323.11, $result['amount']);
        self::assertSame(2, $result['item_count']);
        $items = collect($result['items'])->keyBy('item_type');
        self::assertSame($this->product->id, $items['product']['item_id']);
        self::assertSame($service->id, $items['service']['item_id']);
        self::assertEquals(2, Invoice::findOrFail($result['id'])->subtraction);
    }

    public function test_write_tools_and_context_require_both_user_and_token_permissions(): void
    {
        $response = $this->withToken($this->token)->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertOk();
        $tools = collect($response->json('result.tools'))->keyBy('name');
        foreach (['create_customer', 'update_customer', 'create_product', 'create_invoice'] as $tool) {
            self::assertFalse($tools[$tool]['annotations']['readOnlyHint']);
            self::assertFalse($tools[$tool]['inputSchema']['additionalProperties']);
        }
        self::assertTrue($tools['get_current_context']['annotations']['readOnlyHint']);
        self::assertSame(20, $tools['create_product']['inputSchema']['properties']['code']['maxLength']);
        self::assertFalse($tools['create_invoice']['inputSchema']['properties']['items']['items']['additionalProperties']);
        $this->created('get_current_context', ['fiscal_year_id' => $this->year->id]);
    }

    #[TestWith(['create_customer', 'customers.store'])]
    #[TestWith(['update_customer', 'customers.update'])]
    #[TestWith(['create_product', 'products.store'])]
    #[TestWith(['create_invoice', 'invoices.store'])]
    public function test_missing_user_or_token_permission_prevents_mutation(string $tool, string $permission): void
    {
        $this->user->revokePermissionTo($permission);
        $this->callTool($tool, $this->arguments($tool))->assertStatus(400);
        $this->user->givePermissionTo($permission);
        $this->token = $this->user->createToken('reader', ['customers.show'])->plainTextToken;
        app('auth')->forgetGuards();
        $this->callTool($tool, $this->arguments($tool))->assertStatus(400);
        self::assertSame(1, Customer::count());
        self::assertSame(1, Product::count());
        self::assertSame(0, Invoice::count());
    }

    #[TestWith(['create_customer'])]
    #[TestWith(['update_customer'])]
    #[TestWith(['create_product'])]
    #[TestWith(['create_invoice'])]
    public function test_closed_and_unassigned_fiscal_years_prevent_mutations(string $tool): void
    {
        $this->year->forceFill(['closed_at' => now()])->save();
        $this->callTool($tool, $this->arguments($tool))->assertOk()->assertJsonPath('result.isError', true);
        $other = FiscalYear::factory()->create();
        $this->user->fiscalYears()->detach($other);
        $arguments = $this->arguments($tool);
        $arguments['fiscal_year_id'] = $other->id;
        $this->callTool($tool, $arguments)->assertOk()->assertJsonPath('result.isError', true);
        self::assertEquals($this->year->id, config('active-fiscal-year-id'));
        self::assertSame(1, Customer::count());
        self::assertSame(1, Product::count());
        self::assertSame(0, Invoice::count());
    }

    #[TestWith(['create_customer'])]
    #[TestWith(['update_customer'])]
    #[TestWith(['create_product'])]
    #[TestWith(['create_invoice'])]
    public function test_explicit_year_is_required_and_approval_fields_are_rejected(string $tool): void
    {
        $arguments = $this->arguments($tool);
        unset($arguments['fiscal_year_id']);
        $this->callTool($tool, $arguments)->assertOk()->assertJsonPath('result.isError', true);
        $this->callTool($tool, $this->arguments($tool) + ['approve' => true])->assertOk()->assertJsonPath('result.isError', true);
        self::assertSame(0, Invoice::count());
    }

    public function test_rejects_foreign_groups_customer_warehouse_and_items(): void
    {
        $other = FiscalYear::factory()->create();
        $customerGroup = CustomerGroup::factory()->create(['fiscal_year_id' => $other->id]);
        $productGroup = ProductGroup::factory()->create(['fiscal_year_id' => $other->id]);
        $customer = Customer::create(['name' => 'Foreign', 'fiscal_year_id' => $other->id]);
        $warehouse = Warehouse::create(['name' => 'Foreign', 'code' => 'OTHER', 'fiscal_year_id' => $other->id]);
        $product = Product::factory()->create(['name' => 'Foreign', 'code' => 'OTHER', 'fiscal_year_id' => $other->id]);
        foreach ([['create_customer', 'group_id', $customerGroup->id], ['create_product', 'group_id', $productGroup->id], ['create_invoice', 'customer_id', $customer->id], ['create_invoice', 'warehouse_id', $warehouse->id]] as [$tool, $key, $id]) {
            $arguments = $this->arguments($tool);
            $arguments[$key] = $id;
            $this->callTool($tool, $arguments)->assertOk()->assertJsonPath('result.isError', true);
        }
        $arguments = $this->arguments('create_invoice');
        $arguments['items'][0]['item_id'] = $product->id;
        $this->callTool('create_invoice', $arguments)->assertOk()->assertJsonPath('result.isError', true);
        self::assertSame(0, Invoice::count());
    }

    #[TestWith(['create_customer'])]
    #[TestWith(['create_product'])]
    #[TestWith(['create_invoice'])]
    public function test_reuses_web_validation_to_reject_duplicates(string $tool): void
    {
        $arguments = $this->arguments($tool);
        if ($tool === 'create_product') {
            $arguments['code'] = '9001';
        }
        $this->created($tool, $arguments);
        $this->callTool($tool, $arguments)->assertOk()->assertJsonPath('result.isError', true);
    }

    #[TestWith(['discount', 999])]
    #[TestWith(['vat', 101])]
    #[TestWith(['quantity', 0])]
    #[TestWith(['quantity', 0.5])]
    #[TestWith(['unit', -1])]
    #[TestWith(['unit', 1e20])]
    #[TestWith(['creator_id', 123])]
    public function test_invalid_line_items_are_rejected_without_partial_invoice(string $key, int|float $value): void
    {
        $arguments = $this->arguments('create_invoice');
        $arguments['items'][0][$key] = $value;
        $this->callTool('create_invoice', $arguments)->assertOk()->assertJsonPath('result.isError', true);
        self::assertSame(0, Invoice::count());
    }

    public function test_duplicate_line_items_use_existing_invoice_validation(): void
    {
        $arguments = $this->arguments('create_invoice');
        $arguments['items'][] = $arguments['items'][0];
        $this->callTool('create_invoice', $arguments)->assertOk()->assertJsonPath('result.isError', true);
        self::assertSame(0, Invoice::count());
    }

    public function test_item_validation_batches_lookups_and_rejects_a_missing_item(): void
    {
        $arguments = $this->arguments('create_invoice');
        $arguments['items'] = array_fill(0, 100, $arguments['items'][0]);
        $arguments['items'][] = ['item_type' => 'service', 'item_id' => 999999, 'quantity' => 1, 'unit' => 10];
        DB::enableQueryLog();
        try {
            $response = $this->callTool('create_invoice', $arguments)->assertOk()->assertJsonPath('result.isError', true);
            $queries = collect(DB::getQueryLog())->filter(fn (array $query) => preg_match('/from ["`](products|services)["`]/i', $query['query']));
            self::assertCount(2, $queries);
            self::assertStringContainsString('items.100.item_id', $response->json('result.content.0.text'));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        self::assertSame(0, Invoice::count());
    }

    public function test_missing_warehouse_error_is_translated_in_persian(): void
    {
        Config::updateOrCreate(['key' => 'app_locale', 'fiscal_year_id' => $this->year->id], ['value' => 'fa', 'type' => 1, 'category' => 1]);
        $arguments = $this->arguments('create_invoice');
        $arguments['warehouse_id'] = 999999;
        $response = $this->callTool('create_invoice', $arguments)->assertOk()->assertJsonPath('result.isError', true);
        $error = json_decode($response->json('result.content.0.text'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('انبار انتخاب‌شده معتبر نیست.', $error['errors']['warehouse_id'][0]);
    }

    public function test_authentication_context_sets_stdio_actor_and_restores_it_after_failure(): void
    {
        $previous = User::factory()->create();
        auth()->guard()->setUser($previous);
        $context = app(TokenAuthenticator::class)->authenticate($this->token);
        try {
            ContextResolver::withAuthContext($context, function (): void {
                self::assertSame($this->user->id, auth()->id());
                throw new RuntimeException('stop');
            });
        } catch (RuntimeException) {
            self::assertSame($previous->id, auth()->id());
            self::assertNull(ContextResolver::authContext());
        }
    }

    public function test_stdio_transport_creates_customer_product_and_draft_invoice(): void
    {
        $call = fn (int $id, string $tool, array $arguments): string => json_encode([
            'jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments],
        ], JSON_THROW_ON_ERROR)."\n";
        $process = new Process([PHP_BINARY, base_path('tests/Fixtures/mcp-stdio.php'), 'writer'], base_path());
        $process->setInput(
            $call(1, 'create_customer', ['fiscal_year_id' => 1, 'name' => 'Stdio Customer', 'group_id' => 1, 'type' => 'individual'])
            .$call(2, 'create_product', ['fiscal_year_id' => 1, 'name' => 'Stdio Product', 'group_id' => 1, 'code' => '9002', 'oversell' => false])
            .$call(3, 'create_invoice', [
                'fiscal_year_id' => 1, 'invoice_type' => 'sell', 'customer_id' => 1, 'warehouse_id' => 1,
                'number' => 1, 'date' => '2026-11-16', 'items' => [
                    ['item_type' => 'product', 'item_id' => 1, 'quantity' => 1, 'unit' => 100],
                ],
            ])
        );
        $process->mustRun();
        $lines = array_values(array_filter(explode("\n", trim($process->getOutput()))));
        self::assertCount(3, $lines, $process->getOutput().$process->getErrorOutput());
        foreach ($lines as $line) {
            $result = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            self::assertFalse($result['result']['isError'], $line);
            $data = json_decode($result['result']['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(1, $data['id']);
            self::assertSame(1, $data['fiscal_year_id']);
        }
        self::assertSame('pre_invoice', $data['status']);
        self::assertFalse($data['approved']);
    }

    public function test_fiscal_context_loads_only_its_own_configuration_and_restores_host_state(): void
    {
        $other = FiscalYear::factory()->create(['year' => 1404]);
        Config::create(['key' => 'mcp_probe', 'value' => 'target', 'type' => 1, 'category' => 1, 'fiscal_year_id' => $this->year->id]);
        Config::create(['key' => 'mcp_probe', 'value' => 'global', 'type' => 1, 'category' => 1, 'fiscal_year_id' => null]);
        Config::create(['key' => 'mcp_probe', 'value' => 'other', 'type' => 1, 'category' => 1, 'fiscal_year_id' => $other->id]);
        Config::create(['key' => 'app_activity_logger_enabled', 'value' => '0', 'type' => 1, 'category' => 1, 'fiscal_year_id' => $this->year->id]);
        Config::create(['key' => 'app_locale', 'value' => 'en', 'type' => 1, 'category' => 1, 'fiscal_year_id' => $this->year->id]);
        $previous = ['mcp_probe' => 'host', 'foreign_only' => 'host-only'];
        $previousApp = config('app');
        $previousLocale = app()->getLocale();
        $previousActivityLog = config('activitylog.enabled');
        config(['amir' => $previous, 'active-fiscal-year-id' => $other->id]);
        $context = app(TokenAuthenticator::class)->authenticate($this->token);
        ContextResolver::withAuthContext($context, function (): void {
            try {
                ContextResolver::withContext(['fiscal_year_id' => $this->year->id], function (): void {
                    self::assertSame('target', config('amir.mcp_probe'));
                    self::assertNull(config('amir.foreign_only'));
                    self::assertSame($this->year->id, config('active-fiscal-year-id'));
                    self::assertFalse(config('activitylog.enabled'));
                    self::assertSame('en', app()->getLocale());
                    throw new RuntimeException('restore context');
                });
            } catch (RuntimeException) {
                // Assert the restoration below, including the exception path.
            }
        });
        self::assertSame($previous, config('amir'));
        self::assertSame($previousApp, config('app'));
        self::assertSame($previousLocale, app()->getLocale());
        self::assertSame($previousActivityLog, config('activitylog.enabled'));
        self::assertSame($other->id, config('active-fiscal-year-id'));
    }
}
