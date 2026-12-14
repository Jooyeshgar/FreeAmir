<?php

namespace App\Http\Middleware;

use App\Enums\InvoiceType;
use App\Models\Invoice;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RejectInventoryAdjustmentInvoice
{
    public function handle(Request $request, Closure $next): Response
    {
        $invoice = $request->route('invoice');
        abort_if($invoice instanceof Invoice && $invoice->invoice_type === InvoiceType::INVENTORY_ADJUSTMENT, 404);

        return $next($request);
    }
}
