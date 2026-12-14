<span @class([
    'badge badge-outline',
    'badge-success' => $invoice->status->isApprovedOrSettled(),
    'badge-warning' => $invoice->status->isApprovedInactive(),
    'badge-info' => $invoice->status->isPending(),
])>{{ $invoice->status->isPending() ? __('Draft') : $invoice->status->label() }}</span>
