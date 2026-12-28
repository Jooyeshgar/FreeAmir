<?php

namespace App\Http\Controllers;

use App\Enums\InventoryAdjustmentReason;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Http\Requests\StoreInventoryAdjustmentRequest;
use App\Models\Config;
use App\Models\FiscalYear;
use App\Models\InventoryAdjustment;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Subject;
use App\Models\Warehouse;
use App\Services\CostOfGoodsService;
use App\Services\InventoryAdjustmentService;
use App\Services\InvoiceService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class InventoryAdjustmentController extends Controller
{
    public function index(Request $request, InventoryAdjustmentService $service): View
    {
        $dates = $request->validate([
            'start_date' => ['nullable', 'string'],
            'end_date' => ['nullable', 'string'],
        ]);
        $startDate = isset($dates['start_date']) ? jalaliInputToGregorian($dates['start_date'], 'start_date') : null;
        $endDate = isset($dates['end_date']) ? jalaliInputToGregorian($dates['end_date'], 'end_date') : null;
        if ($startDate && $endDate && $endDate < $startDate) {
            throw ValidationException::withMessages([
                'end_date' => __('validation.after_or_equal', ['attribute' => __('End date'), 'date' => __('Start date')]),
            ]);
        }

        $query = Invoice::query()->where('invoice_type', InvoiceType::INVENTORY_ADJUSTMENT)
            ->with(['warehouse', 'inventoryAdjustment', 'document', 'inventoryAdjustments'])
            ->when($startDate, fn ($query) => $query->whereDate('date', '>=', $startDate))
            ->when($endDate, fn ($query) => $query->whereDate('date', '<=', $endDate));
        $statusFilter = $request->query('status');
        $status = is_string($statusFilter) ? InvoiceStatus::tryFromName($statusFilter) : null;
        $query->when($status, fn ($query) => $query->where('status', $status));
        $year = FiscalYear::findOrFail(getActiveFiscalYear());
        $fiscalYearClosed = $year->isClosed();
        $invoices = $query->orderByDesc('date')->orderByDesc('number')->paginate(20)->withQueryString();

        if (! $fiscalYearClosed) {
            $service->evaluateActions($invoices->getCollection(), $year);
        }

        return view('inventory-adjustments.index', [
            'invoices' => $invoices,
            'status' => $status,
            'fiscalYearClosed' => $fiscalYearClosed,
        ]);
    }

    public function create(Request $request): View
    {
        return $this->form($request);
    }

    public function edit(Request $request, InventoryAdjustment $adjustment): View
    {
        $adjustment = $adjustment->invoice->inventoryAdjustment;
        abort_if($adjustment->invoice->status->isApproved(), 403);

        return $this->form($request, $adjustment);
    }

    private function form(Request $request, ?InventoryAdjustment $adjustment = null): View
    {
        $invoice = $adjustment?->invoice;
        $invoice?->loadMissing('inventoryAdjustments', 'items', 'document');
        $adjustment = $invoice?->inventoryAdjustments->firstOrFail();
        [$start, $end] = FiscalYear::findOrFail(getActiveFiscalYear())->range();
        $manualCosts = $invoice?->inventoryAdjustments->where('manual_unit_cost', true)->pluck('unit_cost', 'product_id');
        $recoveryCosts = $invoice?->inventoryAdjustments->pluck('recovery_cost', 'product_id');
        $savedRows = $invoice?->items->sortBy('id')->values()->map(fn ($item) => [
            'product_id' => $item->itemable_id,
            'quantity' => $item->quantity,
            'unit_cost' => $manualCosts->get($item->itemable_id),
            'recovery_cost' => $recoveryCosts->get($item->itemable_id),
            'desc' => $item->description,
        ])->all();
        $rows = old('transactions', $savedRows ?: [[
            'product_id' => $request->input('product_id'), 'quantity' => 1, 'desc' => '',
        ]]);
        $rows = array_values(array_filter(is_array($rows) ? $rows : [], 'is_array'));
        $selectedIds = array_filter(array_column($rows, 'product_id'), fn ($id) => filter_var($id, FILTER_VALIDATE_INT));
        $products = $this->products()->limit(30)->get()->merge($this->products()->whereKey($selectedIds)->get());

        return view('inventory-adjustments.form', [
            'adjustment' => $adjustment,
            'products' => $products,
            'invoice' => $invoice,
            'editVersion' => $invoice ? InventoryAdjustmentService::editVersion($invoice) : null,
            'date' => $invoice?->date ?? today()->max($start)->min($end),
            'rows' => $rows,
            'prices' => $products->mapWithKeys(fn (Product $product) => [$product->id => $this->productPrices($product)]),
            'warehouses' => Warehouse::query()->orderBy('name')->get(),
        ]);
    }

    public function searchProducts(Request $request): JsonResponse
    {
        $validated = $request->validate(['q' => 'required|string|max:100']);
        $products = $this->products()->where('name', 'like', '%'.$validated['q'].'%')->limit(30)->get();

        return response()->json($products->isEmpty() ? [] : [[
            'id' => 'group_products',
            'headerGroup' => 'product',
            'options' => $products->map(fn (Product $product) => [
                'id' => $product->id,
                'groupId' => $product->productGroup?->id ?? 0,
                'groupName' => $product->productGroup?->name ?? __('General'),
                'text' => $product->name,
                'type' => 'product',
                'prices' => $this->productPrices($product),
            ])->groupBy('groupId'),
        ]]);
    }

    private function products(): Builder
    {
        return Product::query()->with('productGroup')->orderBy('name');
    }

    private function productPrices(Product $product): array
    {
        return [
            'average' => (float) $product->average_cost,
            'history' => collect(CostOfGoodsService::averageCostHistory($product))
                ->mapWithKeys(fn (float $cost, string $date) => [convertToJalali($date, true) => $cost])->all(),
        ];
    }

    public function store(StoreInventoryAdjustmentRequest $request, InventoryAdjustmentService $service): RedirectResponse
    {
        return $this->save($request, $service);
    }

    public function update(StoreInventoryAdjustmentRequest $request, InventoryAdjustment $adjustment, InventoryAdjustmentService $service): RedirectResponse
    {
        return $this->save($request, $service, $adjustment);
    }

    private function save(StoreInventoryAdjustmentRequest $request, InventoryAdjustmentService $service, ?InventoryAdjustment $adjustment = null): RedirectResponse
    {
        $data = $request->draftData();

        unset($data['attachment']);
        $path = null;

        if ($file = $request->file('attachment')) {
            $path = $file->store('inventory-adjustment-attachments', 'local');
            if ($path === false) {
                throw ValidationException::withMessages(['attachment' => __('The attachment could not be saved.')]);
            }

            $data['attachment_path'] = $path;
            $data['attachment_name'] = mb_substr($file->getClientOriginalName(), 0, 255);
        }

        try {
            [$adjustment, $replacedPath] = $service->saveDraft($adjustment, $request->user(), $data);
        } catch (Throwable $exception) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }

            throw $exception;
        }

        if ($replacedPath) {
            Storage::disk('local')->delete($replacedPath);
        }

        return redirect()->route('inventory_adjustment.show', $adjustment);
    }

    public function show(InventoryAdjustment $adjustment, InventoryAdjustmentService $service): View
    {
        $invoice = $adjustment->invoice->load(['items.itemable', 'inventoryAdjustments', 'document', 'warehouse']);
        $adjustment = $invoice->inventoryAdjustment->load(['approver']);
        $expenseSubject = null;
        if ($adjustment->destination === InventoryAdjustmentReason::LOSS) {
            $expenseSubjectId = $invoice->status->isApproved()
                ? $invoice->document?->transactions()->whereHas('subject', fn ($query) => $query->where('is_permanent', false))->orderBy('value')->orderBy('id')->value('subject_id')
                : Config::where('key', 'inventory_adjustment')->value('value');
            $expenseSubject = Subject::find($expenseSubjectId);
        }

        $recoverySubjectId = $invoice->status->isApproved()
            ? $invoice->document?->transactions()->where('value', '<', 0)->whereHas('subject', fn ($query) => $query->where('is_permanent', true))->value('subject_id')
            : Config::where('key', 'scrap_inventory')->value('value');

        $year = FiscalYear::findOrFail($adjustment->fiscal_year_id);
        $service->evaluateActions($invoice->newCollection([$invoice]), $year);

        return view('inventory-adjustments.show', [
            'adjustment' => $adjustment,
            'invoice' => $invoice,
            'expenseSubject' => $expenseSubject,
            'recoverySubject' => Subject::find($recoverySubjectId),
            'changeStatusValidation' => $invoice->changeStatusValidation,
            'fiscalYearClosed' => $year->isClosed(),
            'hasOtherFiscalYears' => auth()->user()->canAny(['invoices.transfer', 'invoices.*'])
                && auth()->user()->fiscalYears()->where('fiscal_years.id', '!=', $adjustment->fiscal_year_id)->exists(),
        ]);
    }

    public function approve(Request $request, InventoryAdjustment $adjustment, InventoryAdjustmentService $service): RedirectResponse
    {
        if (! $request->boolean('confirm') && ! $adjustment->invoice->status->isApproved()
            && InvoiceService::getChangeStatusValidation($adjustment->invoice)->hasWarning()) {
            return redirect()->route('inventory_adjustment.show', $adjustment)
                ->with('warning', __('This invoice has warnings for change its status, are you sure to change status?'));
        }

        $service->changeStatus($adjustment->invoice, InvoiceStatus::APPROVED, $request->user(), $request->boolean('confirm'));

        return redirect()->route('inventory_adjustment.show', $adjustment);
    }

    public function unapprove(Request $request, InventoryAdjustment $adjustment, InventoryAdjustmentService $service): RedirectResponse
    {
        $status = $request->boolean('inactive') ? InvoiceStatus::APPROVED_INACTIVE : InvoiceStatus::UNAPPROVED;
        $service->changeStatus($adjustment->invoice, $status, $request->user());

        return redirect()->route('inventory_adjustment.show', $adjustment);
    }

    public function destroy(InventoryAdjustment $adjustment, InventoryAdjustmentService $service): RedirectResponse
    {
        Storage::disk('local')->delete($service->deleteDraft($adjustment));

        return redirect()->route('inventory_adjustment.index')->with('info', __('Invoice deleted successfully.'));
    }

    public function download(InventoryAdjustment $adjustment): StreamedResponse
    {
        $disk = Storage::disk('local');
        abort_unless($adjustment->attachment_path && $disk->exists($adjustment->attachment_path), 404);

        return $disk->download($adjustment->attachment_path, $adjustment->attachment_name);
    }
}
