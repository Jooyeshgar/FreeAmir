<?php

namespace App\Enums;

use App\Models\Invoice;

/** Printable and downloadable layouts of an invoice. */
enum InvoicePrintFormat: string
{
    /** The official form titled as a pre-invoice, for invoices that are not approved yet. */
    case PRE_INVOICE = 'pre_invoice';

    /** The one-page summary sheet. */
    case SIMPLE = 'simple';

    /** The official form of an approved invoice. */
    case OFFICIAL = 'official';

    public function label(): string
    {
        return match ($this) {
            self::PRE_INVOICE => __('Pre Invoice'),
            self::SIMPLE => __('Simple layout'),
            self::OFFICIAL => __('Official invoice'),
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::PRE_INVOICE => __('Official form titled as a pre-invoice, with seller, buyer and tax details'),
            self::SIMPLE => __('A summary sheet with the customer name, items and total'),
            self::OFFICIAL => __('The invoice is approved and only has this layout.'),
        };
    }

    public function printView(): string
    {
        return $this === self::SIMPLE ? 'invoices.draft' : 'invoices.print';
    }

    public function pdfView(): string
    {
        return $this === self::SIMPLE ? 'invoices.pdf-draft' : 'invoices.pdf-print';
    }

    public function orientation(): string
    {
        return $this === self::SIMPLE ? 'P' : 'L';
    }

    /** @return list<self> */
    public static function availableFor(Invoice $invoice): array
    {
        return match (true) {
            $invoice->invoice_type->isBeginningInventory() => [self::SIMPLE],
            $invoice->status->isApproved() => [self::OFFICIAL],
            default => [self::PRE_INVOICE, self::SIMPLE],
        };
    }

    /**
     * Keep only the requested formats this invoice offers, falling back to its first one: the invoice
     * may have been approved after the user opened the dialog.
     *
     * @return non-empty-list<self>
     */
    public static function resolve(Invoice $invoice, mixed $requested): array
    {
        $available = self::availableFor($invoice);
        $selected = array_values(array_filter($available, fn (self $format) => in_array($format->value, (array) $requested, true)));

        return $selected ?: [$available[0]];
    }
}
