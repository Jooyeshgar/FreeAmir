<?php

namespace Database\Seeders;

use App\Enums\InvoiceType;
use App\Models\FiscalYear;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InvoiceNumberService;
use App\Services\InvoiceService;
use App\Services\WarehouseService;
use Illuminate\Database\Seeder;

class ProductSeeder extends Seeder
{
    public function run(): void
    {
        $fiscalYearId = (int) getActiveFiscalYear();
        $fiscalYear = FiscalYear::withoutGlobalScopes()->findOrFail($fiscalYearId);
        $groups = ProductGroup::withoutGlobalScopes()->where('fiscal_year_id', $fiscalYearId)->get();
        $warehouses = Warehouse::withoutGlobalScopes()->where('fiscal_year_id', $fiscalYearId)->where('code', '!=', 'DAMAGED')->get();
        $damagedWarehouse = Warehouse::withoutGlobalScopes()->where('fiscal_year_id', $fiscalYearId)->where('code', 'DAMAGED')->first();
        $products = collect();

        foreach ($groups as $group) {
            $products = $products->concat(
                Product::factory()->count(10)->withGroup($group)->withSubjects()->create()
            );
        }

        $user = User::query()->inRandomOrder()->first() ?? User::factory()->create();
        $openingDate = $fiscalYear->range()[0]->toDateString();

        foreach ($warehouses as $warehouse) {
            $items = $products->map(fn (Product $product): array => [
                'itemable_type' => 'product',
                'itemable_id' => $product->id,
                'quantity' => 1_000,
                'unit' => (float) ($product->average_cost ?? 0),
                'discount' => 0,
                'vat' => 0,
            ])->all();

            if ($items === []) {
                continue;
            }

            InvoiceService::createInvoice($user, [
                'title' => __('Beginning Inventory'),
                'date' => $openingDate,
                'invoice_type' => InvoiceType::BEGINNING_INVENTORY,
                'number' => app(InvoiceNumberService::class)->nextNumber(InvoiceType::BEGINNING_INVENTORY, $fiscalYearId),
                'warehouse_id' => $warehouse->id,
                'fiscal_year_id' => $fiscalYearId,
                'customer_id' => null,
                'description' => 'Initial stock',
            ], $items, true);
        }

        $transferredToDamaged = false;
        foreach ($products as $product) {
            if ($damagedWarehouse && (! $transferredToDamaged || fake()->boolean(35))) {
                $sourceWarehouse = $warehouses->random();
                app(WarehouseService::class)->transfer($product, $sourceWarehouse, $damagedWarehouse, fake()->numberBetween(1, 20), 'خراب شده');
                $transferredToDamaged = true;
            }
        }
    }
}
