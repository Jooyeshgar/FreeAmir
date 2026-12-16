<?php

namespace App\Http\Middleware;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\Invoice;
use App\Services\GroupActionService;
use Closure;
use Illuminate\Http\Request;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Symfony\Component\HttpFoundation\Response;

class EnsureInventoryAdjustmentPermission
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user->hasRole('Super-Admin')) {
            return $next($request);
        }

        $routeName = $request->route()?->getName();
        $permission = null;

        if (is_string($routeName) && str_starts_with($routeName, 'inventory-adjustments.')) {
            $permission = match ($routeName) {
                'inventory-adjustments.search-products', 'inventory-adjustments.search-expense-subjects' => 'inventory-adjustments.create',
                'inventory-adjustments.edit-search-products', 'inventory-adjustments.edit-search-expense-subjects' => 'inventory-adjustments.edit',
                default => $routeName,
            };
        }

        $invoice = $request->route('invoice');
        if ($invoice instanceof Invoice && $invoice->invoice_type === InvoiceType::INVENTORY_ADJUSTMENT) {
            $permission = match ($routeName) {
                'invoices.change-status' => $request->route('status') === 'unapproved' ? 'inventory-adjustments.unapprove' : 'inventory-adjustments.approve',
                'invoices.approve', 'invoices.group-action' => 'inventory-adjustments.unapprove',
                default => $permission,
            };
        }

        if ($routeName === 'invoices.group-action' && $invoice instanceof Invoice) {
            [$conflictingInvoices] = app(GroupActionService::class)->findAllConflictsRecursively($invoice);
            $affectsAdjustment = collect($conflictingInvoices)->push($invoice)->contains(fn ($candidate) => $candidate instanceof Invoice
                && $candidate->invoice_type === InvoiceType::INVENTORY_ADJUSTMENT
                && $candidate->status->isApproved()
            );

            if ($affectsAdjustment) {
                $permission = 'inventory-adjustments.unapprove';
            }
        } elseif ($routeName === 'invoices.inactive.approve' && Invoice::query()->where('invoice_type', InvoiceType::INVENTORY_ADJUSTMENT)->where('status', InvoiceStatus::APPROVED_INACTIVE)->exists()) {
            $permission = 'inventory-adjustments.approve';
        }

        if ($permission !== null && ! $user->can($permission) && ! $user->can('inventory-adjustments.*')) {
            throw UnauthorizedException::forPermissions([$permission]);
        }

        return $next($request);
    }
}
