<?php

namespace App\Http\Controllers;

use App\Enums\InvoiceType;
use App\Models\AncillaryCost;
use App\Models\FiscalYear;
use App\Models\InventoryAdjustment;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Warehouse;
use App\Models\WarehouseTransfer;
use App\Services\FiscalYearMutationGuard;
use App\Services\TransferConflictService;
use App\Services\WarehouseService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class WarehouseController extends Controller
{
    public function __construct(private readonly WarehouseService $warehouseService) {}

    public function index(Request $request): View
    {
        $inventory = $request->input('Warehouse_inventory', $request->input('warehouse_inventory'));
        $warehouseCount = Warehouse::count();

        $query = Warehouse::query()->withSum('stocks', 'quantity')->withCount([
            'stocks as positive_stock_count' => fn ($query) => $query->where('quantity', '>', 0),
            'transfersFrom as outgoing_transfer_count',
            'transfersTo as incoming_transfer_count',
        ])
            ->when($request->filled('name'), fn ($query) => $query->where('name', 'like', '%'.$request->input('name').'%'))
            ->when($request->filled('code'), fn ($query) => $query->where('code', 'like', '%'.$request->input('code').'%'))
            ->when(is_numeric($inventory), function ($query) use ($inventory) {
                $query->whereRaw(
                    '(SELECT COALESCE(SUM(quantity), 0) FROM warehouse_product_stocks WHERE warehouse_product_stocks.warehouse_id = warehouses.id) = ?',
                    [(float) $inventory]
                );
            });

        $warehouses = $query->paginate(20)->withQueryString();

        return view('warehouses.index', compact('warehouses', 'warehouseCount'))->with('fiscalYearClosed', FiscalYear::find(getActiveFiscalYear())?->isClosed() ?? false);
    }

    public function create()
    {
        return view('warehouses.create', ['warehouse' => new Warehouse]);
    }

    public function show(Warehouse $warehouse)
    {
        $warehouseCount = Warehouse::count();
        $stocks = $warehouse->stocks()->with('product.productGroup')->whereHas('product')->orderByDesc('quantity')->paginate(20);

        return view('warehouses.show', compact('warehouse', 'stocks', 'warehouseCount'))->with('fiscalYearClosed', FiscalYear::find(getActiveFiscalYear())?->isClosed() ?? false);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->warehouseService->create($this->validateWarehouse($request));

        return redirect()->route('warehouses.index')->with('success', __('Warehouse created successfully.'));
    }

    public function edit(Warehouse $warehouse)
    {
        return view('warehouses.edit', compact('warehouse'));
    }

    public function update(Request $request, Warehouse $warehouse): RedirectResponse
    {
        $this->warehouseService->update($warehouse, $this->validateWarehouse($request, $warehouse));

        return redirect()->route('warehouses.index')->with('success', __('Warehouse updated successfully.'));
    }

    public function destroy(Warehouse $warehouse): RedirectResponse
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($warehouse);

        if (Warehouse::count() <= 1) {
            return back()->with('error', __('At least one warehouse must remain.'));
        }
        if ($warehouse->stocks()->where('quantity', '>', 0)->exists()) {
            return back()->with('error', __('A warehouse with stock cannot be deleted.'));
        }
        if ($warehouse->transfersFrom()->exists() || $warehouse->transfersTo()->exists()) {
            return back()->with('error', __('A warehouse with transfer history cannot be deleted.'));
        }
        if (InventoryAdjustment::query()->where('warehouse_id', $warehouse->id)->exists()) {
            return back()->with('error', __('A warehouse with adjustments cannot be deleted.'));
        }
        $warehouse->delete();

        return back()->with('success', __('Warehouse deleted successfully.'));
    }

    public function transferForm()
    {
        $selectedWarehouse = request()->filled('from_warehouse_id')
            ? Warehouse::find(request()->integer('from_warehouse_id'))
            : null;
        $selectedProduct = request()->filled('product_id')
            ? Product::with('productGroup')->find(request()->integer('product_id'))
            : null;

        if ($selectedProduct) {
            $products = collect([$selectedProduct]);
        } else {
            $oldProductId = old('product_id') ? (int) old('product_id') : null;
            $oldProduct = $oldProductId ? Product::with('productGroup')->find($oldProductId) : null;
            $products = Product::with('productGroup')->orderBy('name')->limit(30)->get();
            if ($oldProduct && ! $products->contains('id', $oldProduct->id)) {
                $products->prepend($oldProduct);
            }
        }

        [$start, $end] = FiscalYear::findOrFail(getActiveFiscalYear())->range();

        return view('warehouses.transfer', [
            'date' => today()->max($start)->min($end),
            'warehouses' => Warehouse::get(),
            'products' => $products,
            'selectedWarehouse' => $selectedWarehouse,
            'selectedProduct' => $selectedProduct,
        ]);
    }

    public function searchProducts(Request $request)
    {
        $validated = $request->validate(['q' => 'required|string|max:100']);
        $products = Product::with('productGroup')
            ->where('name', 'like', '%'.$validated['q'].'%')
            ->orderBy('name')
            ->limit(30)
            ->get();

        return response()->json($products->isEmpty() ? [] : [[
            'id' => 'group_products',
            'headerGroup' => 'product',
            'options' => $products->map(function (Product $product) {
                $group = $product->productGroup ?? (object) ['id' => 0, 'name' => 'General'];

                return [
                    'id' => $product->id,
                    'groupId' => $group->id,
                    'groupName' => $group->name,
                    'text' => $product->name,
                    'type' => 'product',
                ];
            })->groupBy('groupId'),
        ]]);
    }

    public function transferHistory(Request $request, TransferConflictService $service): View
    {
        $query = WarehouseTransfer::query()->with(['product', 'fromWarehouse', 'toWarehouse', 'transferor'])->latest('transferred_at')->latest('id');

        if ($request->filled('product_name')) {
            $query->whereHas('product', fn ($productQuery) => $productQuery->where('name', 'like', '%'.$request->input('product_name').'%'));
        }

        if ($request->filled('product_id')) {
            $query->where('product_id', $request->input('product_id'));
        }

        if ($request->filled('from_warehouse_id')) {
            $query->where('from_warehouse_id', $request->input('from_warehouse_id'));
        }

        if ($request->filled('to_warehouse_id')) {
            $query->where('to_warehouse_id', $request->input('to_warehouse_id'));
        }

        if ($request->filled('date_from')) {
            $query->whereDate('transferred_at', '>=', jalaliInputToGregorian($request->input('date_from'), 'date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('transferred_at', '<=', jalaliInputToGregorian($request->input('date_to'), 'date_to'));
        }

        $query->when($request->integer('transfer_id'), fn ($q, $id) => $q->whereKey($id));
        $transfers = $query->paginate(20)->withQueryString();
        $fiscalYearClosed = FiscalYear::find(getActiveFiscalYear())?->isClosed() ?? false;
        $conflictingTransferIds = collect();

        if (! $fiscalYearClosed && $request->user()->canAny(['warehouses.transfer-destroy', 'warehouses.*'])) {
            $conflictingTransferIds = $service->conflictingIds($transfers->getCollection());
        }

        return view('warehouses.transfer-history', [
            'transfers' => $transfers,
            'warehouses' => Warehouse::orderBy('name')->get(),
            'conflictingTransferIds' => $conflictingTransferIds,
            'fiscalYearClosed' => $fiscalYearClosed,
        ]);
    }

    public function activateTransfer(WarehouseTransfer $transfer): RedirectResponse
    {
        $this->warehouseService->activateTransfer($transfer);

        return back()->with('success', __('Stock transferred successfully.'));
    }

    public function transferConflicts(WarehouseTransfer $transfer, TransferConflictService $service): View
    {
        abort_unless($transfer->is_active, 404);
        $transfer->load(['product', 'fromWarehouse', 'toWarehouse']);
        $entries = $service->ordered($transfer);
        $invoices = $entries->whereInstanceOf(Invoice::class);
        (new Collection($invoices))->load('moadianHistories');
        [$adjustments, $ordinary] = $invoices->partition(fn ($invoice) => $invoice->invoice_type === InvoiceType::INVENTORY_ADJUSTMENT);

        $transfersPage = $service->paginate($entries->whereInstanceOf(WarehouseTransfer::class)->values(), page: 1);
        $invoicesPage = $service->paginate($ordinary->values(), page: 1);
        $adjustmentsPage = $service->paginate($adjustments->values(), page: 1);
        $costsPage = $service->paginate($entries->whereInstanceOf(AncillaryCost::class)->values(), page: 1);

        (new Collection($transfersPage->getCollection()))->load(['product', 'fromWarehouse', 'toWarehouse']);
        (new Collection($invoicesPage->getCollection()->concat($adjustmentsPage->getCollection())))->load(['warehouse', 'inventoryAdjustment']);

        return view('warehouses.transfer-conflicts', [
            'transfer' => $transfer,
            'snapshot' => $service->snapshot($transfer, $entries),
            'transfers' => $transfersPage,
            'invoices' => $invoicesPage,
            'adjustments' => $adjustmentsPage,
            'costs' => $costsPage,
            'sent' => $ordinary->filter->isSentToMoadian()->values(),
            'canResolve' => ! FiscalYear::findOrFail($transfer->fiscal_year_id)->isClosed()
                && ($entries->every(fn ($entry) => $entry instanceof WarehouseTransfer) || auth()->user()->canAny(['invoices.group-action', 'invoices.*']))
                && ($adjustments->isEmpty() || auth()->user()->canAny(['inventory_adjustment.unapprove', 'inventory_adjustment.*'])),
        ]);
    }

    public function showMoreTransferConflictsByType(WarehouseTransfer $transfer, string $type, TransferConflictService $service): View
    {
        abort_unless($transfer->is_active, 404);
        $transfer->load(['product', 'fromWarehouse', 'toWarehouse']);
        $entries = $service->ordered($transfer);

        [$title, $filtered] = match ($type) {
            'transfers' => ['Warehouse transfers', $entries->whereInstanceOf(WarehouseTransfer::class)],
            'invoices' => ['Invoices', $entries->whereInstanceOf(Invoice::class)->reject(fn ($invoice) => $invoice->invoice_type === InvoiceType::INVENTORY_ADJUSTMENT)],
            'adjustments' => ['Inventory adjustments', $entries->whereInstanceOf(Invoice::class)->filter(fn ($invoice) => $invoice->invoice_type === InvoiceType::INVENTORY_ADJUSTMENT)],
            'costs' => ['Ancillary costs', $entries->whereInstanceOf(AncillaryCost::class)],
            default => abort(404),
        };

        $paginated = $service->paginate($filtered->values());

        if ($type === 'transfers') {
            (new Collection($paginated->getCollection()))->load(['product', 'fromWarehouse', 'toWarehouse']);
        } elseif ($type === 'invoices' || $type === 'adjustments') {
            (new Collection($paginated->getCollection()))->load(['warehouse', 'inventoryAdjustment']);
        }

        return view('warehouses.transfer-conflicts-more', [
            'transfer' => $transfer,
            'type' => $type,
            'title' => $title,
            'entries' => $paginated,
        ]);
    }

    public function resolveTransfer(Request $request, WarehouseTransfer $transfer, TransferConflictService $service): RedirectResponse
    {
        $service->resolve($transfer, $this->warehouseService, $request->string('snapshot')->toString());

        return redirect()->route('warehouses.transfer-history')->with('success', __('Warehouse transfer deleted successfully.'));
    }

    public function deleteTransfer(WarehouseTransfer $transfer, TransferConflictService $service): RedirectResponse
    {
        if ($transfer->is_active && $service->direct($transfer)->isNotEmpty()) {
            return redirect()->route('warehouses.transfer-conflicts', $transfer);
        }

        $this->warehouseService->deleteTransfer($transfer);

        return back()->with('success', __('Warehouse transfer deleted successfully.'));
    }

    public function transfer(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('fiscal_year_id', getActiveFiscalYear())],
            'from_warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where('fiscal_year_id', getActiveFiscalYear())],
            'to_warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where('fiscal_year_id', getActiveFiscalYear())],
            'quantity' => ['required', 'numeric', 'gt:0'],
            'description' => ['nullable', 'string', 'max:500'],
            'date' => ['sometimes', 'required', 'string'],
            'submit_action' => ['nullable', Rule::in(['create_new'])],
        ]);
        $date = isset($data['date']) ? jalaliInputToGregorian($data['date']) : null;
        if ($date !== null) {
            [$start, $end] = FiscalYear::findOrFail(getActiveFiscalYear())->range();
            if ($date < $start->toDateString() || $date > $end->toDateString()) {
                throw ValidationException::withMessages(['date' => __('The :attribute must be within the selected fiscal year (:from to :to).', [
                    'attribute' => __('Transfer date'),
                    'from' => formatDate($start),
                    'to' => formatDate($end),
                ])]);
            }
        }

        $this->warehouseService->transfer(Product::findOrFail($data['product_id']), Warehouse::findOrFail($data['from_warehouse_id']), Warehouse::findOrFail($data['to_warehouse_id']), (float) $data['quantity'], $data['description'] ?? null, $date);

        if (($data['submit_action'] ?? null) === 'create_new') {
            return redirect()->route('warehouses.transfer')->with('success', __('Stock transferred successfully.'));
        }

        return redirect()->route('warehouses.show', $data['to_warehouse_id'])->with('success', __('Stock transferred successfully.'));
    }

    private function validateWarehouse(Request $request, ?Warehouse $warehouse = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('warehouses', 'name')->where('fiscal_year_id', getActiveFiscalYear())->ignore($warehouse)],
            'code' => ['nullable', 'string', 'max:30', Rule::unique('warehouses', 'code')->where('fiscal_year_id', getActiveFiscalYear())->ignore($warehouse)],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);
    }
}
