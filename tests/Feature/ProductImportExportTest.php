<?php

namespace Tests\Feature;

use App\Models\FiscalYear;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Subject;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseProductStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ProductImportExportTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected ProductGroup $productGroup;

    protected int $fiscalYearId;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('en');

        $fiscalYear = FiscalYear::factory()->create();
        $this->fiscalYearId = $fiscalYear->id;

        $this->user = User::factory()->create();
        $fiscalYear->users()->attach($this->user);

        $this->user->givePermissionTo([
            Permission::firstOrCreate(['name' => 'products.index']),
            Permission::firstOrCreate(['name' => 'products.export']),
            Permission::firstOrCreate(['name' => 'products.report']),
            Permission::firstOrCreate(['name' => 'products.import']),
            Permission::firstOrCreate(['name' => 'products.import.store']),
        ]);

        $this->withCookies(['active-fiscal-year-id' => $this->fiscalYearId]);
        config(['active-fiscal-year-id' => $this->fiscalYearId]);

        $this->productGroup = ProductGroup::factory()->withSubjects()->create(['fiscal_year_id' => $this->fiscalYearId]);
    }

    private function upload(string $csv): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('products.csv', $csv);
    }

    private function parseCsv(string $content): array
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, preg_replace('/^\xEF\xBB\xBF/', '', $content));
        rewind($handle);

        $rows = [];
        while (($row = fgetcsv($handle)) !== false) {
            $rows[] = $row;
        }

        fclose($handle);

        return $rows;
    }

    public function test_product_weight_round_trips_through_csv_and_legacy_csv_preserves_it(): void
    {
        $product = Product::factory()->withGroup($this->productGroup)->withSubjects()->create([
            'name' => 'Weighted Widget', 'code' => 'W434', 'weight' => 0.125,
        ]);
        $csv = $this->actingAs($this->user)->get(route('products.export'))->streamedContent();
        [$headers, $values] = $this->parseCsv($csv);
        $this->assertSame('0.125', array_combine($headers, $values)['Unit weight (kg)']);

        $product->update(['weight' => 0]);
        $this->post(route('products.import.store'), ['file' => $this->upload($csv)])
            ->assertSessionHasNoErrors();
        $this->assertSame('0.125', $product->fresh()->weight);

        $this->post(route('products.import.store'), [
            'file' => $this->upload("code,name,group_name\nW434,Widget,{$this->productGroup->name}\n"),
        ])->assertSessionHasNoErrors();
        $this->assertSame('0.125', $product->fresh()->weight);
    }

    public function test_product_measurement_unit_round_trips_through_csv(): void
    {
        $product = Product::factory()->withGroup($this->productGroup)->withSubjects()->create([
            'name' => 'Boxed Widget', 'code' => 'W435', 'measurement_unit' => 'Box',
        ]);
        $csv = $this->actingAs($this->user)->get(route('products.export'))->streamedContent();

        $product->update(['measurement_unit' => null]);
        $this->post(route('products.import.store'), ['file' => $this->upload($csv)])->assertSessionHasNoErrors();

        $this->assertSame('Box', $product->fresh()->measurement_unit);
    }

    public function test_product_import_rejects_negative_or_invalid_weight(): void
    {
        foreach (['-1', 'invalid', '0.1234'] as $weight) {
            $this->actingAs($this->user)->post(route('products.import.store'), [
                'file' => $this->upload("code,name,group_name,weight\nW434,Widget,{$this->productGroup->name},{$weight}\n"),
            ])->assertSessionHasErrors();
            $this->assertDatabaseMissing('products', ['code' => 'W434']);
        }
    }

    public function test_product_export_rejects_columns_outside_the_allowlist(): void
    {
        $this->actingAs($this->user)->get(route('products.export', [
            'cols_submitted' => 1,
            'columns' => ['not_an_export_column'],
        ]))->assertSessionHasErrors('columns.0');
    }

    public function test_warehouse_pdf_report_preserves_numeric_filter_validation(): void
    {
        $this->actingAs($this->user)->get(route('products.report', ['min_quantity' => 'not-a-number']))->assertSessionHasErrors('min_quantity');
    }

    public function test_warehouse_pdf_report_renders_with_the_active_company(): void
    {
        $response = $this->actingAs($this->user)->get(route('products.report'));

        $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_export_returns_csv_with_products(): void
    {
        $product = Product::factory()->withGroup($this->productGroup)->create(['fiscal_year_id' => $this->fiscalYearId, 'name' => 'Widget', 'code' => '5001']);
        $response = $this->actingAs($this->user)->get(route('products.export'));
        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        [$headers, $values] = $this->parseCsv($response->streamedContent());
        $row = array_combine($headers, $values);

        $this->assertSame(['Product name', 'Inbound', 'Outbound', 'Stock', 'Category', 'Product code'], array_slice($headers, 0, 6));
        $this->assertSame('Widget', $row['Product name']);
        $this->assertSame((string) $product->code, $row['Product code']);
    }

    public function test_export_includes_all_requested_report_columns(): void
    {
        Product::factory()->withGroup($this->productGroup)->withSubjects()->create([
            'fiscal_year_id' => $this->fiscalYearId,
            'name' => 'Widget',
            'code' => '5003',
        ]);

        [$headers] = $this->parseCsv(
            $this->actingAs($this->user)->get(route('products.export'))->streamedContent()
        );

        $this->assertSame([
            'Product name',
            'Inbound',
            'Outbound',
            'Stock',
            'Category',
            'Product code',
            'Sale price',
            'Cost of goods',
            'Last item cost',
            'Sales profit',
            'Revenue account amount',
            'COGS account amount',
            'Inventory account amount',
            'Sales return account amount',
        ], array_slice($headers, 0, 14));
    }

    public function test_export_only_includes_selected_optional_columns(): void
    {
        Product::factory()->withGroup($this->productGroup)->withSubjects()->create([
            'fiscal_year_id' => $this->fiscalYearId,
            'name' => 'Selected Widget',
            'code' => '5004',
        ]);

        [$headers] = $this->parseCsv($this->actingAs($this->user)->get(route('products.export', [
            'cols_submitted' => 1,
            'columns' => ['stock', 'code', 'income_subject_code'],
        ]))->streamedContent());

        $this->assertSame(['Product name', 'Stock', 'Product code', 'Revenue subject code'], $headers);
    }

    public function test_export_includes_all_subject_codes(): void
    {
        $product = Product::factory()->withGroup($this->productGroup)->withSubjects()->create(['fiscal_year_id' => $this->fiscalYearId, 'name' => 'Widget', 'code' => '5002']);
        $product->loadMissing('incomeSubject', 'cogsSubject', 'inventorySubject', 'salesReturnsSubject');

        $response = $this->actingAs($this->user)->get(route('products.export'));
        $response->assertStatus(200);
        [$headers, $values] = $this->parseCsv($response->streamedContent());
        $row = array_combine($headers, $values);

        $this->assertSame($product->incomeSubject->code, $row['Revenue subject code']);
        $this->assertSame($product->cogsSubject->code, $row['COGS subject code']);
        $this->assertSame($product->inventorySubject->code, $row['Inventory subject code']);
        $this->assertSame($product->salesReturnsSubject->code, $row['Sales returns subject code']);
    }

    public function test_product_export_includes_warehouse_and_import_restores_it(): void
    {
        $warehouse = Warehouse::create([
            'fiscal_year_id' => $this->fiscalYearId,
            'name' => 'Central Warehouse',
            'code' => 'CENTRAL',
        ]);
        $product = Product::factory()->withGroup($this->productGroup)->withSubjects()->create([
            'fiscal_year_id' => $this->fiscalYearId,
            'name' => 'Warehouse Widget',
            'code' => '5010',
        ]);
        $product->warehouseStocks()->create([
            'warehouse_id' => $warehouse->id,
            'quantity' => 0,
            'average_cost' => 0,
        ]);

        [$headers, $values] = $this->parseCsv($this->actingAs($this->user)->get(route('products.export'))->streamedContent());
        $row = array_combine($headers, $values);

        $this->assertSame('0', $row['Central Warehouse']);

        $this->actingAs($this->user)->post(route('products.import.store'), [
            'file' => $this->upload("code,name,group_name,Warehouse\n5011,Imported Warehouse Widget,{$this->productGroup->name},Central Warehouse\n"),
        ])->assertSessionHas('success');

        $imported = Product::where('code', '5011')->firstOrFail();
        $this->assertDatabaseHas('warehouse_product_stocks', [
            'warehouse_id' => $warehouse->id,
            'product_id' => $imported->id,
        ]);
        $this->assertSame($warehouse->id, $imported->warehouseStocks()->first()->warehouse_id);
    }

    public function test_import_updates_each_exported_warehouse_quantity_without_duplicating_product_stock(): void
    {
        $firstWarehouse = Warehouse::create([
            'fiscal_year_id' => $this->fiscalYearId,
            'name' => 'First Warehouse',
            'code' => 'FIRST',
        ]);
        $secondWarehouse = Warehouse::create([
            'fiscal_year_id' => $this->fiscalYearId,
            'name' => 'Second Warehouse',
            'code' => 'SECOND',
        ]);
        $product = Product::factory()->withGroup($this->productGroup)->withSubjects()->create([
            'fiscal_year_id' => $this->fiscalYearId,
            'name' => 'Multi Warehouse Widget',
            'code' => '5012',
            'quantity' => 10,
        ]);
        WarehouseProductStock::create([
            'warehouse_id' => $firstWarehouse->id,
            'product_id' => $product->id,
            'quantity' => 4,
            'average_cost' => 100,
        ]);
        WarehouseProductStock::create([
            'warehouse_id' => $secondWarehouse->id,
            'product_id' => $product->id,
            'quantity' => 6,
            'average_cost' => 200,
        ]);

        $csv = $this->actingAs($this->user)->get(route('products.export'))->streamedContent();
        $rows = $this->parseCsv($csv);
        $headers = $rows[0];
        $values = $rows[1];
        $values[array_search('First Warehouse', $headers, true)] = '3';
        $values[array_search('Second Warehouse', $headers, true)] = '7';

        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, $headers);
        fputcsv($handle, $values);
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        $this->actingAs($this->user)->post(route('products.import.store'), [
            'file' => $this->upload($csv),
        ])->assertSessionHas('success');

        $this->assertSame(3.0, (float) WarehouseProductStock::where([
            'warehouse_id' => $firstWarehouse->id,
            'product_id' => $product->id,
        ])->value('quantity'));
        $this->assertSame(7.0, (float) WarehouseProductStock::where([
            'warehouse_id' => $secondWarehouse->id,
            'product_id' => $product->id,
        ])->value('quantity'));
        $this->assertSame(10.0, (float) $product->fresh()->quantity);
        $this->assertSame(10.0, (float) WarehouseProductStock::where('product_id', $product->id)->sum('quantity'));
    }

    public function test_import_creates_new_group_and_product_with_auto_code(): void
    {
        $csv = "name,group_name,selling_price\n"."Newest Widget,Brand New Group,1500\n";
        $response = $this->actingAs($this->user)->post(route('products.import.store'), ['file' => $this->upload($csv)]);
        $response->assertRedirect(route('products.index'));
        $response->assertSessionHas('success');
        $this->assertDatabaseHas('product_groups', ['name' => 'Brand New Group', 'fiscal_year_id' => $this->fiscalYearId]);
        $product = Product::where('name', 'Newest Widget')->first();
        $this->assertNotNull($product);
        $this->assertNotNull($product->code);
        $this->assertEquals(1500, $product->selling_price);
    }

    public function test_import_creates_product_subjects_under_the_group_accounts(): void
    {
        $csv = "name,group_name\nImported Product,{$this->productGroup->name}\n";

        $this->actingAs($this->user)->post(route('products.import.store'), ['file' => $this->upload($csv)])->assertSessionHas('success');

        $product = Product::with('incomeSubject', 'cogsSubject', 'inventorySubject', 'salesReturnsSubject')->where('name', 'Imported Product')->firstOrFail();
        $this->productGroup->loadMissing('incomeSubject', 'cogsSubject', 'inventorySubject', 'salesReturnsSubject');

        $relations = [
            [$product->incomeSubject, $this->productGroup->incomeSubject],
            [$product->cogsSubject, $this->productGroup->cogsSubject],
            [$product->inventorySubject, $this->productGroup->inventorySubject],
            [$product->salesReturnsSubject, $this->productGroup->salesReturnsSubject],
        ];

        foreach ($relations as [$subject, $parent]) {
            $this->assertNotNull($subject);
            $this->assertSame($parent->id, $subject->parent_id);
            $this->assertSame($product->name, $subject->name);
            $this->assertSame($product->fiscal_year_id, $subject->fiscal_year_id);
            $this->assertSame($product->id, $subject->subjectable_id);
            $this->assertSame($product->getMorphClass(), $subject->subjectable_type);
        }

        $this->assertSame(4, Subject::whereMorphedTo('subjectable', $product)->count());
    }

    public function test_import_reuses_existing_group(): void
    {
        $csv = "name,group_name\n"."Reuse Widget,{$this->productGroup->name}\n";
        $this->actingAs($this->user)->post(route('products.import.store'), ['file' => $this->upload($csv)])->assertSessionHas('success');
        $this->assertSame(1, ProductGroup::withoutGlobalScopes()->where('fiscal_year_id', $this->fiscalYearId)->where('name', $this->productGroup->name)->count());
        $product = Product::where('name', 'Reuse Widget')->first();
        $this->assertSame($this->productGroup->id, $product->group);
    }

    public function test_legacy_import_updates_existing_product_and_warehouse_quantity_together(): void
    {
        $product = Product::factory()->withGroup($this->productGroup)->withSubjects()->create([
            'fiscal_year_id' => $this->fiscalYearId,
            'code' => '7777',
            'quantity' => 2,
        ]);
        $csv = "code,name,group_name,quantity\n7777,Updated Name,{$this->productGroup->name},15\n";
        $this->actingAs($this->user)->post(route('products.import.store'), ['file' => $this->upload($csv)])
            ->assertSessionHas('success');

        $this->assertSame(15.0, (float) $product->fresh()->quantity);
        $this->assertSame(15.0, (float) $product->warehouseStocks()->sum('quantity'));
    }

    public function test_import_updates_existing_product_when_code_matches(): void
    {
        $existing = Product::factory()->withGroup($this->productGroup)->withSubjects()->create(['fiscal_year_id' => $this->fiscalYearId, 'name' => 'Old Name', 'code' => '7777', 'selling_price' => 100]);
        $csv = "code,name,group_name,selling_price\n"."7777,Updated Name,{$this->productGroup->name},250\n";
        $response = $this->actingAs($this->user)->post(route('products.import.store'), ['file' => $this->upload($csv)]);
        $response->assertRedirect(route('products.index'));
        $response->assertSessionHas('success');
        $this->assertSame(1, Product::where('code', '7777')->count());
        $existing->refresh();
        $this->assertSame('Updated Name', $existing->name);
        $this->assertEquals(250, $existing->selling_price);
    }

    public function test_import_accepts_translated_headers_and_restores_subject_codes(): void
    {
        $this->productGroup->loadMissing('incomeSubject', 'cogsSubject', 'inventorySubject', 'salesReturnsSubject');

        $codes = [
            'income' => $this->productGroup->incomeSubject->code.'701',
            'cogs' => $this->productGroup->cogsSubject->code.'702',
            'inventory' => $this->productGroup->inventorySubject->code.'703',
            'returns' => $this->productGroup->salesReturnsSubject->code.'704',
        ];

        $csv = "Product code,Product name,Category,Revenue subject code,COGS subject code,Inventory subject code,Sales returns subject code,Sale price\n".
            "9010,Translated Widget,{$this->productGroup->name},{$codes['income']},{$codes['cogs']},{$codes['inventory']},{$codes['returns']},3200\n";

        $this->actingAs($this->user)->post(route('products.import.store'), ['file' => $this->upload($csv)])->assertSessionHas('success');

        $product = Product::with('incomeSubject', 'cogsSubject', 'inventorySubject', 'salesReturnsSubject')->where('code', '9010')->firstOrFail();

        $this->assertSame($codes['income'], $product->incomeSubject->code);
        $this->assertSame($codes['cogs'], $product->cogsSubject->code);
        $this->assertSame($codes['inventory'], $product->inventorySubject->code);
        $this->assertSame($codes['returns'], $product->salesReturnsSubject->code);
        $this->assertSame(4, Subject::whereIn('id', [
            $product->income_subject_id,
            $product->cogs_subject_id,
            $product->inventory_subject_id,
            $product->sales_returns_subject_id,
        ])->where('subjectable_id', $product->id)->count());
    }

    public function test_import_requires_group_name_and_rolls_back(): void
    {
        $csv = "name,group_name\n"."Good Product,{$this->productGroup->name}\n"."Bad Product,\n";
        $response = $this->actingAs($this->user)->post(route('products.import.store'), ['file' => $this->upload($csv)]);
        $response->assertSessionHasErrors('file');
        $this->assertDatabaseMissing('products', ['name' => 'Good Product']);
        $this->assertDatabaseMissing('products', ['name' => 'Bad Product']);
    }
}
