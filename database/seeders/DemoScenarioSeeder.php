<?php

namespace Database\Seeders;

use App\Enums\ChequeType;
use App\Enums\InvoiceType;
use App\Models\BankAccount;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Employee;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Subject;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WorkSite;
use App\Services\ChequeService;
use App\Services\InvoiceNumberService;
use App\Services\InvoiceService;
use App\Services\PaymentService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Fixed records the assistant test questions ask about. Keep demo-answers.md in step.
 * Runs with the clock pinned by DemoSeeder.
 */
class DemoScenarioSeeder extends Seeder
{
    public function run(): void
    {
        // Seeding runs unguarded, but the accounting services rely on guarded attributes.
        $unguarded = Model::isUnguarded();
        Model::reguard();

        try {
            $this->seedScenarios();
        } finally {
            Model::unguard($unguarded);
        }
    }

    private function seedScenarios(): void
    {
        $fiscalYearId = (int) getActiveFiscalYear();
        $user = User::query()->orderBy('id')->first();
        $group = CustomerGroup::withoutGlobalScopes()->where('fiscal_year_id', $fiscalYearId)->whereNotNull('subject_id')->orderBy('id')->first();
        $productGroup = ProductGroup::withoutGlobalScopes()->where('fiscal_year_id', $fiscalYearId)->orderBy('id')->first();
        if (! $user || ! $group || ! $productGroup) {
            return;
        }

        $this->seedEmployeesAndWorkSite($fiscalYearId);

        // Question 9: Milad paid the rent himself.
        $this->customer($group, 'میلاد رضایی');

        $this->seedCheques($user, $this->customer($group, 'فروشگاه نگین'), $this->customer($group, 'بازرگانی آراد'));
        $this->seedPendingPayment($user, $fiscalYearId, $this->customer($group, 'تأمین‌کنندهٔ پارس'), $productGroup);

        // Question 7: a product that was never bought.
        $this->product($productGroup, '90001', 'بارکدخوان بی‌سیم نمونه');
    }

    private function customer(CustomerGroup $group, string $name): Customer
    {
        return Customer::factory()->withGroup($group)->withSubject()->create(['name' => $name]);
    }

    private function product(ProductGroup $group, string $code, string $name): Product
    {
        return Product::factory()->withGroup($group)->withSubjects()->create([
            'code' => $code,
            'name' => $name,
            'selling_price' => 2_000_000,
        ]);
    }

    private function seedEmployeesAndWorkSite(int $fiscalYearId): void
    {
        WorkSite::withoutGlobalScopes()->updateOrCreate(
            ['fiscal_year_id' => $fiscalYearId, 'code' => 'DEMO-WS-1'],
            ['name' => 'کارگاه ۱', 'address' => 'اصفهان، شهرک علمی و تحقیقاتی', 'is_active' => true],
        );

        // 20 hours and 30 minutes of remaining paid leave, for the demo accounts only:
        // real employees' balances must not be overwritten.
        Employee::withoutGlobalScopes()
            ->where('fiscal_year_id', $fiscalYearId)
            ->whereIn('user_id', User::query()->where('email', 'like', '%@example.com')->select('id'))
            ->update(['leave_remain' => 1230]);
    }

    private function seedCheques(User $user, Customer $payer, Customer $payee): void
    {
        $account = BankAccount::query()->orderBy('id')->first();
        if (! $account) {
            return;
        }

        foreach ([
            [ChequeType::RECEIVABLE, $payer, 4, 85_000_000, '100001', '1000000000000001'],
            [ChequeType::PAYABLE, $payee, 6, 42_000_000, '200001', '2000000000000001'],
            // Outside the seven-day window.
            [ChequeType::RECEIVABLE, $payer, 30, 60_000_000, '100002', '1000000000000002'],
        ] as [$direction, $customer, $dueInDays, $amount, $number, $sayad]) {
            app(ChequeService::class)->register($user, [
                'direction' => $direction->value,
                'purpose' => ChequeType::SETTLEMENT->value,
                'customer_id' => $customer->id,
                'bank_account_id' => $direction === ChequeType::PAYABLE ? $account->id : null,
                'amount' => $amount,
                'issue_date' => now()->subDays(10)->toDateString(),
                'due_date' => now()->addDays($dueInDays)->toDateString(),
                'cheque_number' => $number,
                'sayad_number' => $sayad,
            ]);
        }
    }

    private function seedPendingPayment(User $user, int $fiscalYearId, Customer $supplier, ProductGroup $group): void
    {
        $product = $this->product($group, '90002', 'کاغذ رول حرارتی نمونه');
        $date = now()->subDays(2)->toDateString();
        $warehouse = Warehouse::withoutGlobalScopes()->where('fiscal_year_id', $fiscalYearId)->where('code', 'MAIN')->firstOrFail();

        $invoice = InvoiceService::createInvoice($user, [
            'title' => 'خرید کاغذ رول حرارتی',
            'date' => $date,
            'invoice_type' => InvoiceType::BUY,
            'number' => app(InvoiceNumberService::class)->nextNumber(InvoiceType::BUY, $fiscalYearId, $date),
            'warehouse_id' => $warehouse->id,
            'fiscal_year_id' => $fiscalYearId,
            'customer_id' => $supplier->id,
            'subtraction' => 0,
        ], [[
            'itemable_type' => 'product',
            'itemable_id' => $product->id,
            'quantity' => 10,
            'unit' => 1_500_000,
            'discount' => 0,
            'vat' => 0,
        ]], true)['invoice'];

        $decision = app(PaymentService::class)->createPayment($user, $invoice, [
            'amount' => 15_000_000,
            'subject_id' => Subject::withoutGlobalScopes()->where('fiscal_year_id', $fiscalYearId)->where('code', '011001')->value('id'),
            'date' => now()->subDay()->toDateString(),
            'description' => 'واریز بابت فاکتور خرید کاغذ',
        ]);

        if ($decision->hasErrors()) {
            throw new RuntimeException('Demo pending payment could not be recorded: '.$decision->messages->pluck('text')->implode(' '));
        }
    }
}
