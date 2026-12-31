<?php

namespace Tests\Feature;

use App\Models\FiscalYear;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Service;
use App\Models\ServiceGroup;
use App\Models\User;
use App\Models\Warehouse;
use App\Rules\FitsPriceColumn;
use App\Services\ProductService;
use App\Services\ServiceService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\Helpers\SeederHelper;
use Tests\TestCase;

/**
 * Regressions for server errors and lockouts found in production (issues #556 to #561).
 */
class ProductionErrorRegressionTest extends TestCase
{
    use RefreshDatabase, SeederHelper;

    private FiscalYear $year;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('en');
        $this->year = FiscalYear::factory()->create();
        $this->user = User::factory()->create();
        $this->year->users()->attach($this->user);
        config(['active-fiscal-year-id' => $this->year->id]);
        $this->withCookies(['active-fiscal-year-id' => $this->year->id]);

        // MySQL has this index; the SQLite table rebuild in an older migration drops it.
        Schema::table('products', fn (Blueprint $table) => $table->unique(['fiscal_year_id', 'code']));
    }

    private function grant(string ...$permissions): void
    {
        foreach ($permissions as $permission) {
            $this->user->givePermissionTo(Permission::firstOrCreate(['name' => $permission]));
        }
    }

    #[TestWith(['Admin'])]
    #[TestWith(['مدیر'])]
    public function test_admin_cannot_remove_their_own_admin_role(string $adminRole): void
    {
        $this->grant('users.*');
        $this->user->assignRole(Role::firstOrCreate(['name' => $adminRole]));
        Role::firstOrCreate(['name' => 'Employee']);
        $payload = ['name' => $this->user->name, 'email' => $this->user->email, 'fiscal_year' => [$this->year->id]];
        $this->actingAs($this->user);

        $this->put(route('users.update', $this->user), $payload + ['role' => ['Employee']])
            ->assertSessionHasErrors('role');
        $this->assertTrue($this->user->fresh()->hasRole($adminRole));

        $this->put(route('users.update', $this->user), $payload + ['role' => [$adminRole, 'Employee']])
            ->assertSessionHasNoErrors();
    }

    public function test_super_admin_cannot_remove_their_own_super_admin_role(): void
    {
        $this->grant('users.*');
        $this->user->assignRole(Role::firstOrCreate(['name' => 'Super-Admin']), Role::firstOrCreate(['name' => 'Admin']));
        $payload = ['name' => $this->user->name, 'email' => $this->user->email, 'fiscal_year' => [$this->year->id]];

        $this->actingAs($this->user)->put(route('users.update', $this->user), $payload + ['role' => ['Admin']])
            ->assertSessionHasErrors('role');

        $this->assertTrue($this->user->fresh()->hasRole('Super-Admin'));
    }

    public function test_employee_portal_denial_only_suggests_what_the_user_can_do(): void
    {
        $this->grant('employee-portal.dashboard');

        $this->actingAs($this->user)->get(route('employee-portal.dashboard'))
            ->assertForbidden()
            ->assertSee('ask your company administrator')
            ->assertDontSee('Create Employee');

        $this->grant('users.*');

        $this->actingAs($this->user->fresh())->get(route('employee-portal.dashboard'))
            ->assertForbidden()
            ->assertSee('Create Employee');
    }

    #[TestWith(['sell'])]
    #[TestWith(['buy'])]
    #[TestWith(['beginning_inventory'])]
    public function test_invoice_form_redisplays_an_empty_invoice_number(string $type): void
    {
        $this->grant('invoices.create');
        Warehouse::create(['name' => 'Main', 'code' => 'MAIN', 'fiscal_year_id' => $this->year->id]);

        $this->importSubjects($this->year->id);
        $this->importConfigs($this->year->id);

        $response = $this->actingAs($this->user)
            ->withSession(['_old_input' => ['invoice_number' => null]])
            ->get(route('invoices.create', ['invoice_type' => $type]));
        $response->assertOk();
    }

    public function test_price_limit_matches_what_the_column_can_store(): void
    {
        $rules = ['price' => [new FitsPriceColumn(FitsPriceColumn::PRODUCT_MAX)]];

        $this->assertTrue(Validator::make(['price' => '9,999,999,999.99'], $rules)->passes());
        $this->assertTrue(Validator::make(['price' => '9999999999.999'], $rules)->fails());
        $this->assertTrue(Validator::make(['price' => '10,000,000,000'], $rules)->fails());
    }

    #[TestWith(['products', '10000000000'])]
    #[TestWith(['services', '100000000'])]
    public function test_web_forms_and_imports_reject_an_oversized_selling_price(string $resource, string $price): void
    {
        $this->grant("$resource.store", "$resource.import.store");
        $group = $resource === 'products'
            ? ProductGroup::factory()->withSubjects()->create(['fiscal_year_id' => $this->year->id])
            : ServiceGroup::factory()->withSubject()->create(['fiscal_year_id' => $this->year->id]);
        $this->actingAs($this->user);

        $this->post(route("$resource.store"), ['name' => 'Big', 'group' => $group->id, 'selling_price' => $price])
            ->assertSessionHasErrors('selling_price');

        $csv = "code,name,group_name,selling_price\n1,Big,{$group->name},{$price}\n";
        $this->post(route("$resource.import.store"), ['file' => UploadedFile::fake()->createWithContent('items.csv', $csv)])
            ->assertSessionHasErrors('file');

        $this->assertDatabaseCount($resource, 0);
    }

    public function test_api_rejects_an_oversized_service_price(): void
    {
        $this->grant('api.access', 'services.store');
        $token = $this->user->createToken('test', ['services.store'])->plainTextToken;

        $this->withToken($token)
            ->postJson(route('api.services.store', $this->year->id), ['selling_price' => 100000000])
            ->assertJsonValidationErrors('selling_price');
    }

    public function test_mcp_rejects_an_oversized_selling_price(): void
    {
        $this->grant('api.access', 'products.store');
        ProductGroup::factory()->withSubjects()->create(['fiscal_year_id' => $this->year->id]);
        $token = $this->user->createToken('MCP', ['products.store'])->plainTextToken;

        $response = $this->withToken($token)->postJson('/api/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'create_product', 'arguments' => [
                'fiscal_year_id' => $this->year->id, 'name' => 'Big', 'selling_price' => 10000000000,
            ]],
        ]);

        $response->assertOk()->assertJsonPath('result.isError', true)->assertSee('Selling price');
        $this->assertDatabaseCount('products', 0);
    }

    #[TestWith(['products'])]
    #[TestWith(['services'])]
    public function test_array_selling_price_is_a_validation_error(string $resource): void
    {
        $this->grant('api.access', "$resource.store", "$resource.update");
        $group = $resource === 'products'
            ? ProductGroup::factory()->withSubjects()->create(['fiscal_year_id' => $this->year->id])
            : ServiceGroup::factory()->withSubject()->create(['fiscal_year_id' => $this->year->id]);
        $record = ($resource === 'products' ? Product::class : Service::class)::create([
            'name' => 'Widget', 'code' => '1', 'group' => $group->id, 'selling_price' => 1, 'quantity' => 0, 'fiscal_year_id' => $this->year->id,
        ]);
        $this->actingAs($this->user);

        $this->post(route("$resource.store"), ['selling_price' => [1]])->assertSessionHasErrors('selling_price');
        $this->put(route("$resource.update", $record), ['selling_price' => [1]])->assertSessionHasErrors('selling_price');

        if ($resource === 'services') {
            $token = $this->user->createToken('test', ['services.store'])->plainTextToken;
            app('auth')->forgetGuards();
            $this->withToken($token)->postJson(route('api.services.store', $this->year->id), ['selling_price' => [1]])
                ->assertJsonValidationErrors('selling_price');
        }
    }

    public function test_email_cannot_be_changed_while_verification_is_disabled(): void
    {
        config(['app.email_verification' => false]);
        $user = User::factory()->unverified()->create();
        $email = $user->email;

        $this->actingAs($user)->get(route('verification.notice'))->assertDontSee(route('verification.email'));
        $this->post(route('verification.email'), ['email' => 'other@example.com'])->assertForbidden();

        $this->assertSame($email, $user->fresh()->email);
    }

    public function test_binary_attendance_file_is_reported_as_a_validation_error(): void
    {
        Storage::fake();
        $this->grant('attendance.*');

        $this->actingAs($this->user)->post(route('attendance.attendance-logs.import.preview'), [
            'import_type' => 'device_tsv',
            'duplicate_mode' => 'ignore',
            'file' => UploadedFile::fake()->createWithContent('logs.dat', "1\t2026-01-01 08:00:00\0\t1\t0"),
        ])->assertSessionHasErrors(['file' => __('The file must be a text file exported from the attendance device.')]);

        $this->assertSame([], Storage::allFiles('attendance-import-tmp'));
    }

    public function test_duplicate_product_code_that_passed_form_validation_is_a_validation_error(): void
    {
        $data = $this->productData(['code' => '7']);
        app(ProductService::class)->create($data);

        try {
            app(ProductService::class)->create(['name' => 'Second'] + $data);
            $this->fail('A duplicate code must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertSame(['code'], array_keys($exception->errors()));
        }

        $this->assertSame(1, Product::count());
    }

    public function test_duplicate_external_sku_is_a_validation_error(): void
    {
        $data = $this->productData(['external_sku' => 'SKU-1']);
        app(ProductService::class)->create($data);

        try {
            app(ProductService::class)->create($data);
            $this->fail('A duplicate external SKU must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertSame(['external_sku'], array_keys($exception->errors()));
        }
    }

    #[TestWith([Product::class, ProductService::class])]
    #[TestWith([Service::class, ServiceService::class])]
    public function test_generated_code_taken_by_a_concurrent_request_moves_to_the_next_one(string $model, string $service): void
    {
        $data = $model === Product::class ? $this->productData() : [
            'name' => 'Widget',
            'group' => ServiceGroup::factory()->withSubject()->create(['fiscal_year_id' => $this->year->id])->id,
            'selling_price' => 1,
        ];
        $competitor = null;

        // Save a competing record right after the next code has been read.
        DB::listen(function (QueryExecuted $query) use (&$competitor, $model, $data): void {
            if ($competitor === null && str_contains($query->sql, 'max_code')) {
                $competitor = false;
                $competitor = $model::create(['name' => 'Other', 'code' => '1', 'fiscal_year_id' => $this->year->id] + $data);
            }
        });

        $record = app($service)->create($data);

        $this->assertSame('1', (string) $competitor->code);
        $this->assertSame('2', (string) $record->fresh()->code);
    }

    private function productData(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Widget',
            'group' => ProductGroup::factory()->withSubjects()->create(['fiscal_year_id' => $this->year->id])->id,
            'selling_price' => 1,
            'quantity' => 0,
        ];
    }

    private function fakeMailServer(int ...$replyCodes): object
    {
        $transport = new class($replyCodes) extends AbstractTransport
        {
            public int $attempts = 0;

            public function __construct(private readonly array $replyCodes)
            {
                parent::__construct();
            }

            protected function doSend(SentMessage $message): void
            {
                if ($code = $this->replyCodes[$this->attempts++] ?? null) {
                    throw new UnexpectedResponseException("Server replied $code.", $code);
                }
            }

            public function __toString(): string
            {
                return 'fake://';
            }
        };
        Mail::mailer()->setSymfonyTransport($transport);
        Sleep::fake();

        return $transport;
    }

    public function test_temporary_mail_failure_is_retried(): void
    {
        $server = $this->fakeMailServer(451, 451);
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->post(route('verification.send'))->assertSessionHas('success');

        $this->assertSame(3, $server->attempts);
    }

    public function test_rejected_address_is_not_retried_and_the_user_is_told_to_check_it(): void
    {
        $server = $this->fakeMailServer(550);
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->post(route('verification.send'))
            ->assertSessionHas('error', __('The mail server rejected the email address. Please check it and correct it if it is wrong.'));

        $this->assertSame(1, $server->attempts);
    }

    public function test_unverified_user_can_correct_their_email_address(): void
    {
        $server = $this->fakeMailServer();
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->get(route('verification.notice'))->assertSee(route('verification.email'));

        $this->post(route('verification.email'), ['email' => $this->user->email])->assertSessionHasErrors('email');
        $this->post(route('verification.email'), ['email' => 'Fixed@Example.com'])->assertSessionHas('success');

        $this->assertSame('fixed@example.com', $user->fresh()->email);
        $this->assertSame(1, $server->attempts);
    }

    public function test_verified_user_cannot_change_email_through_verification(): void
    {
        $email = $this->user->email;

        $this->actingAs($this->user)->post(route('verification.email'), ['email' => 'other@example.com']);

        $this->assertSame($email, $this->user->fresh()->email);
    }
}
