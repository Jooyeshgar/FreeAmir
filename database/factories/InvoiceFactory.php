<?php

namespace Database\Factories;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\Service;
use App\Models\ServiceGroup;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InvoiceService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class InvoiceFactory extends Factory
{
    protected $model = Invoice::class;

    private const BUY_SERVICES_ONLY_MARKER = '[BUY_SERVICES_ONLY]';

    private const SELL_SERVICES_ONLY_MARKER = '[SELL_SERVICES_ONLY]';

    public function definition(): array
    {
        $customer = $this->pick(Customer::query(), 1)->first() ?? Customer::factory()->withGroup()->withSubject()->create();
        $creator = $this->pick(User::query(), 1)->first() ?? User::factory()->create();
        $invoiceType = $this->faker->randomElement([InvoiceType::BUY, InvoiceType::SELL]);

        return [
            'number' => $this->faker->unique()->numerify('#####'),
            'date' => $this->faker->dateTimeBetween(now()->startOfYear(), now()->endOfYear()),
            'invoice_type' => $invoiceType,
            'customer_id' => $customer->id,
            'warehouse_id' => Warehouse::withoutGlobalScopes()->where('fiscal_year_id', getActiveFiscalYear())->where('code', '!=', 'DAMAGED')->orderBy('id')->pluck('id')
                ->pipe(fn ($ids) => $this->faker->randomElement($ids->all())),
            'creator_id' => $creator->id,
            'subtraction' => 0,
            'status' => $this->faker->randomElement([InvoiceStatus::APPROVED, InvoiceStatus::UNAPPROVED]),
            'vat' => 0,
            'title' => $this->productInvoiceTitle($invoiceType),
            'description' => $this->faker->persianSentence(8),
            'amount' => 0,
        ];
    }

    /** Random rows chosen by Faker, so that a seeded generator reproduces them. */
    private function pick(Builder $query, int $count): Collection
    {
        $models = $query->orderBy('id')->get();

        return $models->make($this->faker->randomElements($models->all(), min($count, $models->count())));
    }

    private function productInvoiceTitle(InvoiceType $type): string
    {
        $prefix = $type === InvoiceType::SELL ? __('Sell invoice') : __('Buy invoice');

        return $prefix.' '.$this->faker->persianProductCategory();
    }

    private function serviceInvoiceTitle(InvoiceType $type): string
    {
        $prefix = $type === InvoiceType::SELL ? __('Service Sell Invoice') : __('Service Buy Invoice');

        return $prefix.' '.$this->faker->persianServiceName();
    }

    public function configure(): static
    {
        return $this->afterCreating(function (Invoice $invoice) {
            $targetApprove = $invoice->status->isApproved();

            $isBuyServicesOnly = Str::startsWith((string) $invoice->title, self::BUY_SERVICES_ONLY_MARKER);
            $isSellServicesOnly = Str::startsWith((string) $invoice->title, self::SELL_SERVICES_ONLY_MARKER);
            $isServicesOnly = $isBuyServicesOnly || $isSellServicesOnly;

            $cleanTitle = (string) $invoice->title;
            if ($isBuyServicesOnly) {
                $cleanTitle = trim(Str::after($cleanTitle, self::BUY_SERVICES_ONLY_MARKER));
            } elseif ($isSellServicesOnly) {
                $cleanTitle = trim(Str::after($cleanTitle, self::SELL_SERVICES_ONLY_MARKER));
            }

            $creator = User::find($invoice->creator_id) ?? User::factory()->create();
            auth()->setUser($creator);

            $customer = Customer::withoutGlobalScopes()->find($invoice->customer_id);
            if (! $customer || ! $customer->subject) {
                $customer = Customer::factory()->withGroup()->withSubject()->create([
                    'fiscal_year_id' => $invoice->fiscal_year_id,
                ]);
                $invoice->updateQuietly(['customer_id' => $customer->id]);
            }

            $items = [];

            if (! $isServicesOnly) {
                $products = Product::withoutGlobalScopes()->where('fiscal_year_id', $invoice->fiscal_year_id)
                    ->pipe(fn ($query) => $this->pick($query, mt_rand(1, 4)));

                if ($products->isEmpty()) {
                    $products = collect([
                        Product::factory()->withGroup()->withSubjects()->create([
                            'fiscal_year_id' => $invoice->fiscal_year_id,
                        ]),
                    ]);
                }

                $items = $products->map(function (Product $product) {
                    $quantity = mt_rand(3, 10);
                    $unit = (float) $this->faker->numberBetween(1_000_000, 4_000_000);

                    return [
                        'itemable_type' => 'product',
                        'itemable_id' => $product->id,
                        'quantity' => $quantity,
                        'unit' => $unit,
                        'discount' => 0,
                        'vat' => 0,
                        'vat_is_value' => false,
                    ];
                })->values()->all();
            }

            if ($invoice->invoice_type === InvoiceType::SELL || $isServicesOnly) {
                $services = Service::withoutGlobalScopes()->where('fiscal_year_id', $invoice->fiscal_year_id)
                    ->whereNotNull('subject_id')
                    ->whereNotNull('cogs_subject_id')
                    ->whereNotNull('sales_returns_subject_id')
                    ->pipe(fn ($query) => $this->pick($query, $isServicesOnly ? mt_rand(2, 6) : mt_rand(0, 2)));

                if ($services->isEmpty()) {
                    $serviceGroup = ServiceGroup::withoutGlobalScopes()->where('fiscal_year_id', $invoice->fiscal_year_id)
                        ->whereNotNull('subject_id')
                        ->whereNotNull('cogs_subject_id')
                        ->whereNotNull('sales_returns_subject_id')
                        ->pipe(fn ($query) => $this->pick($query, 1))
                        ->first();

                    $services = collect([Service::factory()->withGroup($serviceGroup)->withSubject()->create(['fiscal_year_id' => $invoice->fiscal_year_id])]);
                }

                $serviceItems = $services->map(function (Service $service) {
                    $unit = (float) $this->faker->numberBetween(100_000, 1_500_000);

                    return [
                        'itemable_type' => 'service',
                        'itemable_id' => $service->id,
                        'quantity' => 1,
                        'unit' => $unit,
                        'discount' => 0,
                        'vat' => 0,
                        'vat_is_value' => false,
                    ];
                })->values()->all();

                $items = array_merge($items, $serviceItems);
            }

            $totalVat = 0.0;
            $totalAmount = 0.0;

            foreach ($items as $item) {
                $quantity = (float) ($item['quantity'] ?? 1);
                $unitPrice = (float) ($item['unit'] ?? 0);
                $itemDiscount = (float) ($item['discount'] ?? 0);
                $vat = (float) ($item['vat'] ?? 0);
                $lineAmount = $quantity * $unitPrice - $itemDiscount + $vat;

                InvoiceItem::updateOrCreate(
                    [
                        'invoice_id' => $invoice->id,
                        'itemable_id' => $item['itemable_id'],
                        'itemable_type' => $item['itemable_type'] === 'product' ? Product::class : Service::class,
                    ],
                    [
                        'invoice_id' => $invoice->id,
                        'itemable_id' => $item['itemable_id'],
                        'itemable_type' => $item['itemable_type'] === 'product' ? Product::class : Service::class,
                        'quantity' => $quantity,
                        'unit_price' => $unitPrice,
                        'discount' => $itemDiscount,
                        'vat' => $vat,
                        'amount' => $lineAmount,
                        'description' => null,
                        'quantity_at' => 0,
                        'cog_after' => 0,
                    ]
                );

                $totalVat += $vat;
                $totalAmount += $lineAmount;
            }

            $invoice->updateQuietly([
                'status' => InvoiceStatus::UNAPPROVED,
                'title' => $cleanTitle,
                'vat' => $totalVat,
                'amount' => $totalAmount,
            ]);

            $invoice->refresh();

            $invoiceService = new InvoiceService;

            if ($targetApprove) {
                $decision = InvoiceService::getChangeStatusValidation($invoice);
                if ($decision->canProceed) {
                    $invoiceService->changeInvoiceStatus($invoice, 'approved');
                    $invoice->refresh();
                }
            } elseif ($invoice->status->isApproved()) {
                $decision = InvoiceService::getChangeStatusValidation($invoice);
                if ($decision->canProceed) {
                    $invoiceService->changeInvoiceStatus($invoice, 'unapproved');
                    $invoice->refresh();
                }
            }
        });
    }

    public function approved(): static
    {
        return $this->state(fn () => [
            'status' => InvoiceStatus::APPROVED,
        ]);
    }

    public function unapproved(): static
    {
        return $this->state(fn () => [
            'status' => InvoiceStatus::UNAPPROVED,
        ]);
    }

    public function buyServicesOnly(): static
    {
        return $this->state(fn () => [
            'invoice_type' => InvoiceType::BUY,
            'title' => self::BUY_SERVICES_ONLY_MARKER.' '.$this->serviceInvoiceTitle(InvoiceType::BUY),
        ]);
    }

    public function sellServicesOnly(): static
    {
        return $this->state(fn () => [
            'invoice_type' => InvoiceType::SELL,
            'title' => self::SELL_SERVICES_ONLY_MARKER.' '.$this->serviceInvoiceTitle(InvoiceType::SELL),
        ]);
    }
}
