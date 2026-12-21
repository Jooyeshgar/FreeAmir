<?php

namespace App\Http\Controllers\Api;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Http\Controllers\Api\Concerns\NormalizesDates;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreInvoiceRequest;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Product;
use App\Services\InventoryAdjustmentService;
use App\Services\InvoiceService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InvoiceController extends Controller
{
    use NormalizesDates;

    public function show(int $company, int $id): JsonResponse
    {
        $invoice = Invoice::query()
            ->with([
                'customer',
                'warehouse',
                'document',
                'items.itemable',
                'returnedInvoice',
            ])
            ->findOrFail($id);

        $items = $invoice->items->map(function ($item) {
            $itemable = $item->itemable;

            return [
                'id' => $item->id,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'discount' => $item->discount,
                'vat' => $item->vat,
                'quantity_at' => $item->quantity_at,
                'cog_after' => $item->cog_after,
                'amount' => $item->amount,
                'description' => $item->description,
                'itemable_type' => class_basename($item->itemable_type),
                'itemable_id' => $item->itemable_id,
                'itemable' => $itemable ? [
                    'id' => $itemable->id,
                    'code' => $itemable->code ?? null,
                    'name' => $itemable->name ?? null,
                ] : null,
            ];
        });

        $data = [
            'id' => $invoice->id,
            'number' => $invoice->number,
            'date' => $invoice->date?->format('Y-m-d'),
            'title' => $invoice->title,
            'invoice_type' => $invoice->invoice_type?->valueName(),
            'invoice_type_label' => $invoice->invoice_type?->label(),
            'status' => $invoice->status?->valueName(),
            'status_label' => $invoice->status?->label(),
            'amount' => $invoice->amount,
            'vat' => $invoice->vat,
            'subtraction' => $invoice->subtraction,
            'taxID' => $invoice->taxID,
            'description' => $invoice->description,
            'ship_date' => $invoice->ship_date?->format('Y-m-d'),
            'ship_via' => $invoice->ship_via,
            'customer_id' => $invoice->customer_id,
            'customer' => $invoice->customer ? [
                'id' => $invoice->customer->id,
                'name' => $invoice->customer->name ?? null,
            ] : null,
            'warehouse_id' => $invoice->warehouse_id,
            'warehouse' => $invoice->warehouse ? [
                'id' => $invoice->warehouse->id,
                'name' => $invoice->warehouse->name ?? null,
            ] : null,
            'document_id' => $invoice->document_id,
            'document' => $invoice->document ? [
                'id' => $invoice->document->id,
                'number' => $invoice->document->number ?? null,
                'date' => optional($invoice->document->date)->format('Y-m-d'),
            ] : null,
            'returned_invoice_id' => $invoice->returned_invoice_id,
            'returned_invoice' => $invoice->returnedInvoice ? [
                'id' => $invoice->returnedInvoice->id,
                'number' => $invoice->returnedInvoice->number,
                'date' => $invoice->returnedInvoice->date?->format('Y-m-d'),
                'title' => $invoice->returnedInvoice->title,
            ] : null,
            'creator_id' => $invoice->creator_id,
            'approver_id' => $invoice->approver_id,
            'external_reference_id' => $invoice->external_reference_id,
            'items' => $items,
            'created_at' => $invoice->created_at,
            'updated_at' => $invoice->updated_at,
        ];

        return response()->json([
            'data' => $data,
        ]);
    }

    public function index(Request $request, $company): JsonResponse
    {
        $dateFilterRule = $this->apiDateFilterRule();

        $request->validate([
            'invoice_type' => ['nullable', 'string', Rule::in(InvoiceType::valueNames())],
            'status' => ['nullable', 'string', Rule::in(InvoiceStatus::valueNames())],
            'start_date' => ['nullable', 'string', $dateFilterRule],
            'end_date' => ['nullable', 'string', $dateFilterRule],
            'number' => ['nullable', 'string', 'max:50'],
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $invoiceType = InvoiceType::tryFromName($request->input('invoice_type'));
        $status = InvoiceStatus::tryFromName($request->input('status'));

        $canReadCustomers = $request->user()->can('customers.index');
        $currency = (string) (FiscalYear::query()->find(getActiveFiscalYear())?->company?->currency ?: 'Rial');

        $invoices = InvoiceService::searchQuery([
            'q' => $request->input('q'),
            'exact_number' => $request->filled('number') ? $request->input('number') : null,
            'invoice_type' => $invoiceType,
            'status' => $status,
            'date_from' => $request->filled('start_date') ? $this->normalizeApiDate($request->input('start_date')) : null,
            'date_to' => $request->filled('end_date') ? $this->normalizeApiDate($request->input('end_date')) : null,
            'with_customer' => $canReadCustomers,
        ])->paginate($request->integer('per_page', 15));

        $data = collect($invoices->items())
            ->map(fn (Invoice $invoice) => InvoiceService::formatSummary($invoice, $currency, $canReadCustomers))
            ->all();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $invoices->currentPage(),
                'per_page' => $invoices->perPage(),
                'total' => $invoices->total(),
                'last_page' => $invoices->lastPage(),
                'from' => $invoices->firstItem(),
                'to' => $invoices->lastItem(),
            ],
        ]);
    }

    public function store(StoreInvoiceRequest $request): JsonResponse
    {
        if ($request->boolean('approve')
            && (! $request->user()->can('invoices.approve') || ! $request->user()->tokenCan('invoices.approve'))) {
            return response()->json([
                'message' => __('You do not have permission to approve invoices.'),
            ], 403);
        }

        $validated = $request->validated();
        $fiscalYearId = getActiveFiscalYear();
        $shouldApprove = $request->boolean('approve');

        // SELL invoices are never approved at creation and beginning-inventory
        // invoices approve inside the service; every other type follows the
        // same confirmation gate as the /approve endpoint.
        $invoiceType = InvoiceType::tryFromName($validated['invoice_type'] ?? null);
        $approveAtCreation = $shouldApprove && $invoiceType !== null
            && in_array($invoiceType, [InvoiceType::SELL, InvoiceType::BEGINNING_INVENTORY], true);

        $result = DB::transaction(function () use ($request, $validated, $fiscalYearId, $approveAtCreation) {
            $externalReferenceId = trim((string) ($validated['external_reference_id'] ?? ''));

            if ($externalReferenceId !== '') {
                InvoiceService::lockExternalReferenceScope($fiscalYearId);

                if (InvoiceService::findActiveInvoiceByExternalReference($fiscalYearId, $externalReferenceId, lockForUpdate: true) !== null) {
                    throw ValidationException::withMessages([
                        'external_reference_id' => __('An invoice with this external reference ID already exists in the selected fiscal year.'),
                    ]);
                }
            }

            return InvoiceService::createInvoice(
                $request->user(),
                InvoiceService::extractInvoiceData($validated),
                InvoiceService::mapTransactionsToItems($validated['transactions']),
                $approveAtCreation
            );
        });

        $invoice = $result['invoice'];

        $approvalErrors = [];
        if ($shouldApprove && ! $approveAtCreation) {
            [$invoice, $decision] = $this->approveAfterCreation($request, $invoice, $validated['document_number'] ?? null);

            if ($decision->hasErrors()) {
                $approvalErrors = $decision->messages->where('type', 'error')->pluck('text')->values()->all();
            }
        }

        $invoice->load(['customer', 'items.itemable', 'warehouse']);

        return response()->json([
            'data' => [
                'id' => $invoice->id,
                'number' => $invoice->number,
                'date' => $invoice->date?->format('Y-m-d'),
                'title' => $invoice->title,
                'invoice_type' => $invoice->invoice_type?->valueName(),
                'status' => $invoice->status?->valueName(),
                'amount' => $invoice->amount,
                'vat' => $invoice->vat,
                'subtraction' => $invoice->subtraction,
                'customer_id' => $invoice->customer_id,
                'warehouse_id' => $invoice->warehouse_id,
                'document_id' => $invoice->document_id,
                'returned_invoice_id' => $invoice->returned_invoice_id,
                'external_reference_id' => $invoice->external_reference_id,
                'description' => $invoice->description,
                'items_count' => $invoice->items->count(),
                'created_at' => $invoice->created_at,
            ],
            'meta' => [
                'approved' => $invoice->status?->valueName() === 'approved',
                'document_id' => $invoice->document_id,
                'next_action' => $invoice->status?->valueName() === 'ready_to_approve'
                    ? 'POST /api/companies/{fiscal_year}/invoices/{id}/approve'
                    : null,
                ...($shouldApprove ? ['approval_errors' => $approvalErrors] : []),
            ],
        ], 201);
    }

    /**
     * Run the same confirmation gate as the /approve endpoint on a newly
     * created invoice: without confirmation a 409 is returned and the invoice
     * stays unposted; with confirmation it is approved like any other status
     * change. The validation decision is always returned so the caller can
     * report why the approval did not happen.
     */
    private function approveAfterCreation(Request $request, Invoice $invoice, ?string $documentNumber = null): array
    {
        $decision = app(InvoiceService::class)->getChangeStatusValidation($invoice->load('items'));

        if ($decision->hasErrors()) {
            return [$invoice, $decision];
        }

        auth()->setUser($request->user());

        if (! $decision->needsConfirmation || $request->boolean('confirm')) {
            $decision = DB::transaction(function () use ($invoice, $request, $documentNumber, $decision) {
                InvoiceService::lockExternalReferenceScope((int) $invoice->fiscal_year_id);
                InvoiceService::lockInventoryPostingScope((int) $invoice->fiscal_year_id);
                $confirmation = app(InvoiceService::class)->changeInvoiceStatus($invoice, 'approved', null, $documentNumber, $request->boolean('confirm'));
                if ($confirmation !== null) {
                    return $confirmation;
                }

                $invoice->approver_id = $invoice->approver_id ?? $request->user()->id;
                $invoice->save();

                return $decision;
            }, 5);
        }

        if ($decision->needsConfirmation && ! $request->boolean('confirm')) {
            $warning = $decision->messages->first(fn ($m) => $m->type === 'warning');

            // The invoice stays saved but unposted; the client can approve it
            // later through the /approve endpoint using this identifier.
            throw new HttpResponseException(response()->json([
                'message' => $warning?->text ?? __('Please confirm your action.'),
                'needs_confirmation' => true,
                'invoice_id' => (int) $invoice->id,
                'invoice_number' => $invoice->number !== null ? (string) $invoice->number : null,
                'conflicts' => $this->conflictPayload($decision->conflicts),
            ], 409));
        }

        return [$invoice, $decision];
    }

    public function approve(Request $request, int $company, int $invoice): JsonResponse
    {
        return $this->applyStatusChange($request, $invoice, 'approved');
    }

    public function unapprove(Request $request, int $company, int $invoice): JsonResponse
    {
        return $this->applyStatusChange($request, $invoice, 'unapproved');
    }

    private function applyStatusChange(Request $request, int $invoiceId, string $status): JsonResponse
    {
        $invoice = Invoice::query()->findOrFail($invoiceId);

        auth()->setUser($request->user());

        if ($invoice->invoice_type === InvoiceType::INVENTORY_ADJUSTMENT) {
            InventoryAdjustmentService::authorizeStatusChange(InvoiceStatus::fromName($status), $request->user());
        }

        $invoiceService = app(InvoiceService::class);
        // A commercial approval's decision belongs to the locked posting transaction.
        if ($status !== 'approved' || $invoice->invoice_type === InvoiceType::INVENTORY_ADJUSTMENT) {
            $decision = $invoiceService->getChangeStatusDecision($invoice, $status);

            if ($decision->hasErrors()) {
                $error = $decision->messages->first(fn ($m) => $m->type === 'error');

                throw ValidationException::withMessages([
                    'status' => $error?->text ?? __('The status change is not possible.'),
                ]);
            }

            if ($decision->needsConfirmation && ! $request->boolean('confirm')) {
                $warning = $decision->messages->first(fn ($m) => $m->type === 'warning');

                return response()->json([
                    'message' => $warning?->text ?? __('Please confirm your action.'),
                    'needs_confirmation' => true,
                    'conflicts' => $this->conflictPayload($decision->conflicts),
                ], 409);
            }
        }

        $confirmation = DB::transaction(function () use ($invoiceService, $invoice, $status, $request) {
            // Acquire the scopes before the service establishes a consistent-read snapshot.
            InvoiceService::lockExternalReferenceScope((int) $invoice->fiscal_year_id);
            InvoiceService::lockInventoryPostingScope((int) $invoice->fiscal_year_id);
            try {
                $confirmation = $invoiceService->changeInvoiceStatus($invoice, $status, confirmed: $request->boolean('confirm'));
            } catch (ValidationException $exception) {
                // Keep the approval endpoint's status error alongside the locked validation details.
                $errors = $exception->errors();
                $statusErrors = $errors['invoice'] ?? $errors['quantity'] ?? null;
                if ($status === 'approved' && $statusErrors !== null) {
                    throw ValidationException::withMessages(['status' => $statusErrors] + $errors);
                }

                throw $exception;
            }
            if ($confirmation !== null) {
                return $confirmation;
            }

            // The approver is read after the locked status change: a concurrent
            // approval that already posted the document keeps its original approver.
            $invoice->approver_id = $status === 'approved'
                ? ($invoice->approver_id ?? $request->user()->id)
                : null;
            $invoice->save();

            return null;
        }, 5);

        if ($confirmation !== null) {
            return response()->json([
                'message' => $confirmation->messages->first(fn ($m) => $m->type === 'warning')?->text ?? __('Please confirm your action.'),
                'needs_confirmation' => true,
                'conflicts' => $this->conflictPayload($confirmation->conflicts),
            ], 409);
        }

        $invoice->refresh();

        return response()->json([
            'data' => [
                'id' => $invoice->id,
                'number' => $invoice->number,
                'status' => $invoice->status?->valueName(),
                'document_id' => $invoice->document_id,
                'approver_id' => $invoice->approver_id,
            ],
        ]);
    }

    private function conflictPayload(Collection $conflicts): array
    {
        return $conflicts->map(function ($conflict): array {
            if ($conflict instanceof Invoice) {
                return [
                    'type' => 'invoice',
                    'id' => (int) $conflict->id,
                    'number' => $conflict->number !== null ? (string) $conflict->number : null,
                    'invoice_type' => $conflict->invoice_type?->valueName(),
                ];
            }

            if ($conflict instanceof Product) {
                return [
                    'type' => 'product',
                    'id' => (int) $conflict->id,
                    'code' => $conflict->code !== null ? (string) $conflict->code : null,
                    'name' => (string) $conflict->name,
                ];
            }

            return [
                'type' => strtolower(class_basename($conflict)),
                'id' => $conflict->id ?? null,
            ];
        })->values()->all();
    }
}
