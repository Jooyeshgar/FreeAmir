<?php

namespace Database\Seeders;

use App\Enums\InvoiceType;
use App\Models\Config;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InvoiceNumberService;
use App\Services\InvoiceService;
use App\Services\WarehouseService;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use RuntimeException;

class ProductSeeder extends Seeder
{
    public function run(): void
    {
        $previousAmirConfig = config('amir');

        try {
            // Artisan seeding does not run the HTTP configuration middleware.
            $globalConfig = Config::withoutGlobalScopes()->whereNull('fiscal_year_id')->where('category', 1)->get();
            $yearConfig = Config::query()->where('category', 1)->get();
            config(['amir' => $globalConfig->concat($yearConfig)->whereNotNull('value')->pluck('value', 'key')->all()]);

            $this->seedProducts();
        } finally {
            config(['amir' => $previousAmirConfig]);
        }
    }

    private function seedProducts(): void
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

        $user = User::query()->orderBy('id')->first() ?? User::factory()->create();
        $date = $fiscalYear->range()[0]->toDateString();
        $type = InvoiceType::BEGINNING_INVENTORY;
        $customer = null;

        // A fiscal year with existing invoices may no longer accept opening inventory.
        if (Invoice::query()->exists()) {
            $type = InvoiceType::BUY;
            $customer = Customer::query()->whereNotNull('subject_id')->first()
                ?? Customer::factory()->withGroup()->withSubject()->create();
            $latestOpening = Invoice::where('invoice_type', InvoiceType::BEGINNING_INVENTORY)->max('date');
            $date = max($date, Invoice::max('date'), $latestOpening ? Carbon::parse($latestOpening)->addDay()->toDateString() : $date);
        }

        foreach ($warehouses as $warehouse) {
            $items = $products->map(fn (Product $product): array => [
                'itemable_type' => 'product',
                'itemable_id' => $product->id,
                'quantity' => 1_000,
                'unit' => max(1, round((float) $product->selling_price * 0.7, 2)),
                'discount' => 0,
                'vat' => 0,
            ])->all();

            if ($items === []) {
                continue;
            }

            $invoice = InvoiceService::createInvoice($user, [
                'title' => $type->label(),
                'date' => $date,
                'invoice_type' => $type,
                'number' => app(InvoiceNumberService::class)->nextNumber($type, $fiscalYearId, $date),
                'warehouse_id' => $warehouse->id,
                'fiscal_year_id' => $fiscalYearId,
                'customer_id' => $customer?->id,
                'subtraction' => 0,
                'description' => 'Initial stock',
            ], $items, true)['invoice'];

            if (! $invoice->status->isApproved()) {
                throw new RuntimeException('Demo stock invoice could not be approved.');
            }
        }

        $transferredToDamaged = false;
        foreach ($products as $product) {
            if ($damagedWarehouse && $warehouses->isNotEmpty() && (! $transferredToDamaged || fake()->boolean(35))) {
                $sourceWarehouse = fake()->randomElement($warehouses->all());
                app(WarehouseService::class)->transfer($product, $sourceWarehouse, $damagedWarehouse, fake()->numberBetween(1, 20), 'خراب شده');
                $transferredToDamaged = true;
            }
        }
    }
}
