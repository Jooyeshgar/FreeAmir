<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\Company;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class InvoicePrintPartiesTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['invoices.print', InvoiceType::SELL, '02144444444'])]
    #[TestWith(['invoices.print', InvoiceType::BUY, '02144444444'])]
    #[TestWith(['invoices.print', InvoiceType::SELL, ''])]
    #[TestWith(['invoices.pdf-print', InvoiceType::SELL, '02144444444'])]
    #[TestWith(['invoices.pdf-print', InvoiceType::BUY, '02144444444'])]
    #[TestWith(['invoices.pdf-print', InvoiceType::SELL, ''])]
    public function test_each_party_is_printed_with_its_own_phone(string $view, InvoiceType $type, string $customerPhone): void
    {
        app()->setLocale('en');
        $company = new Company(['name' => 'Our Company', 'phone_number' => '02133333333']);
        $customer = new Customer;
        $customer->forceFill(['name' => 'Some Customer', 'phone' => $customerPhone, 'mobile' => '09120000000']);
        $invoice = new Invoice;
        $invoice->forceFill(['number' => 1003, 'date' => '2026-12-13', 'invoice_type' => $type, 'status' => InvoiceStatus::APPROVED]);
        $invoice->setRelation('fiscalYear', (new FiscalYear)->setRelation('company', $company));
        $invoice->setRelation('customer', $customer);
        $invoice->setRelation('items', $invoice->items()->getRelated()->newCollection());

        $html = view($view, ['invoice' => $invoice, 'autoPrint' => false])->render();

        preg_match_all('/شماره تلفن:\s*<bdo\s+dir="ltr">(.*?)<\/bdo>/su', $html, $matches);
        $this->assertSame(['02133333333', $customerPhone ?: '09120000000'], $matches[1]);
    }
}
