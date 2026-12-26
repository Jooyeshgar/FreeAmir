<?php

namespace App\View\Components;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\Invoice;
use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

class InvoiceSteps extends Component
{
    /** @var list<array{key: string, title: string, state: string}> */
    public array $steps;

    public function __construct(Invoice $invoice, float $remainingAmount)
    {
        $status = $invoice->status;
        // Only sell invoices pass through the pre-invoice and ready-to-approve statuses.
        $isSell = $invoice->invoice_type === InvoiceType::SELL;

        $titles = $isSell
            ? ['pre_invoice' => InvoiceStatus::PRE_INVOICE->label(), 'ready_to_approve' => InvoiceStatus::READY_TO_APPROVE->label()]
            : ['pending' => InvoiceStatus::PENDING->label()];
        $titles += ['approved' => __('Approved'), 'settlement' => __('Settlement')];

        $isSettled = $remainingAmount < 0.001;
        $current = match (true) {
            $status->isApproved() => $isSettled ? null : 'settlement',
            $status->isApprovedInactive() => 'approved',
            $isSell && ($status->isReadyToApprove() || $status->isUnapproved()) => 'ready_to_approve',
            default => array_key_first($titles),
        };

        if ($status->isApprovedInactive()) {
            $titles['approved'] = $status->label();
        } elseif ($status->isRejected()) {
            $titles[$current] = $status->label();
        }

        $currentIndex = $current === null ? count($titles) : array_search($current, array_keys($titles), true);
        $this->steps = [];
        foreach (array_keys($titles) as $index => $key) {
            $this->steps[] = ['key' => $key, 'title' => $titles[$key], 'state' => match (true) {
                $index < $currentIndex => 'completed',
                $index > $currentIndex => 'pending',
                default => $status->isRejected() ? 'rejected' : 'current',
            }];
        }
    }

    public function render(): View
    {
        return view('components.invoice-steps');
    }
}
