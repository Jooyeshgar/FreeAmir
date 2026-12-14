<?php

namespace App\Http\Controllers;

use App\Enums\InventoryAdjustment as AdjustmentOption;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\SubjectType;
use App\Models\FiscalYear;
use App\Models\InventoryAdjustment;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Subject;
use App\Models\Warehouse;
use App\Services\InventoryAdjustmentService;
use App\Services\InvoiceService;
use App\Services\SubjectService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as RequestValidator;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class InventoryAdjustmentController extends Controller
{
    public function index(Request $request): View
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
            ->with(['items.itemable', 'warehouse', 'inventoryAdjustment', 'document'])
            ->when($startDate, fn ($query) => $query->whereDate('date', '>=', $startDate))
            ->when($endDate, fn ($query) => $query->whereDate('date', '<=', $endDate));
        $statusFilter = $request->query('status');
        $status = is_string($statusFilter) ? InvoiceStatus::tryFromName($statusFilter) : null;
        $query->when($status, fn ($query) => $query->where('status', $status));
        $fiscalYearClosed = FiscalYear::findOrFail(getActiveFiscalYear())->isClosed();
        $invoices = $query->orderByDesc('date')->orderByDesc('number')->paginate(20)->withQueryString();

        if (! $fiscalYearClosed) {
            foreach ($invoices as $invoice) {
                $invoice->changeStatusValidation = InvoiceService::getChangeStatusValidation($invoice);
            }
        }

        return view('inventory-adjustments.index', [
            'invoices' => $invoices,
            'status' => $status,
            'fiscalYearClosed' => $fiscalYearClosed,
        ]);
    }

    public function create(Request $request, SubjectService $subjectService): View
    {
        return $this->form($request, $subjectService);
    }

    public function edit(Request $request, InventoryAdjustment $adjustment, SubjectService $subjectService): View
    {
        $adjustment = $adjustment->invoice->inventoryAdjustment;
        abort_if($adjustment->invoice->status->isApprovedOrSettled(), 403);

        return $this->form($request, $subjectService, $adjustment);
    }

    private function form(Request $request, SubjectService $subjectService, ?InventoryAdjustment $adjustment = null): View
    {
        $invoice = $adjustment?->invoice;
        [$start, $end] = FiscalYear::findOrFail(getActiveFiscalYear())->range();
        $savedRows = $invoice?->items()->orderBy('id')->get()->map(fn ($item) => [
            'product_id' => $item->itemable_id,
            'quantity' => $item->quantity,
            'desc' => $item->description,
        ])->all();
        $rows = old('transactions', $savedRows ?: [[
            'product_id' => $request->input('product_id'), 'quantity' => 1, 'desc' => '',
        ]]);
        $rows = array_values(array_filter(is_array($rows) ? $rows : [], 'is_array'));
        $selectedIds = array_filter(array_column($rows, 'product_id'), fn ($id) => filter_var($id, FILTER_VALIDATE_INT));
        $products = $this->products()->limit(30)->get()->merge($this->products()->whereKey($selectedIds)->get());

        $expenseSubjects = $this->expenseSubjects()->limit(15)->get();
        $selectedExpenseId = filter_var(old('expense_subject_id', $adjustment?->expense_subject_id), FILTER_VALIDATE_INT);
        $selectedExpenseSubject = $selectedExpenseId
            ? $expenseSubjects->find($selectedExpenseId) ?? $this->expenseSubjects()->find($selectedExpenseId)
            : null;
        if ($selectedExpenseSubject && ! $expenseSubjects->contains($selectedExpenseSubject)) {
            $expenseSubjects->push($selectedExpenseSubject);
        }

        return view('inventory-adjustments.form', [
            'adjustment' => $adjustment,
            'products' => $products,
            'invoice' => $invoice,
            'date' => $invoice?->date ?? today()->max($start)->min($end),
            'rows' => $rows,
            'prices' => $products->mapWithKeys(fn (Product $product) => [$product->id => $this->productPrices($product)]),
            'warehouses' => Warehouse::query()->orderBy('name')->get(),
            'expenseSubjectTree' => $this->expenseSubjectTree($expenseSubjects, $subjectService),
            'selectedExpenseSubject' => $selectedExpenseSubject,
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
        return Product::query()->with(['productGroup', 'warehouseStocks'])->orderBy('name');
    }

    private function productPrices(Product $product): array
    {
        return [
            'average' => (float) $product->average_cost,
            'warehouses' => $product->warehouseStocks->mapWithKeys(fn ($stock) => [
                $stock->warehouse_id => (float) $stock->average_cost,
            ])->all(),
        ];
    }

    public function searchExpenseSubjects(Request $request, SubjectService $subjectService): JsonResponse
    {
        $validated = $request->validate(['q' => 'required|string|min:2|max:100']);
        $subjects = $this->expenseSubjects()
            ->where('name', 'like', '%'.$validated['q'].'%')
            ->limit(25)
            ->get();

        return response()->json($this->expenseSubjectTree($subjects, $subjectService));
    }

    private function expenseSubjects(): Builder
    {
        return Subject::query()
            ->select(['id', 'name', 'code', 'parent_id'])
            ->whereIn('type', [SubjectType::DEBTOR->value, SubjectType::BOTH->value])
            ->where('is_permanent', false)
            ->whereDoesntHave('children')
            ->orderBy('code');
    }

    private function expenseSubjectTree(Collection $subjects, SubjectService $subjectService): array
    {
        $treeSubjects = $subjects->keyBy('id');
        $parentIds = $subjects->pluck('parent_id')->filter()->unique();

        while ($parentIds->isNotEmpty()) {
            $parents = Subject::query()->whereKey($parentIds->all())->get(['id', 'name', 'code', 'parent_id']);
            foreach ($parents as $parent) {
                $treeSubjects->put($parent->id, $parent);
            }

            $parentIds = $parents->pluck('parent_id')->filter()
                ->reject(fn ($id) => $treeSubjects->has($id))->unique();
        }

        return $subjectService->buildSubjectTreeFromCollection($treeSubjects->sortBy('code', SORT_STRING));
    }

    public function store(Request $request, InventoryAdjustmentService $service): RedirectResponse
    {
        return $this->save($request, $service);
    }

    public function update(Request $request, InventoryAdjustment $adjustment, InventoryAdjustmentService $service): RedirectResponse
    {
        abort_if($adjustment->approved_at, 403);

        return $this->save($request, $service, $adjustment);
    }

    private function save(Request $request, InventoryAdjustmentService $service, ?InventoryAdjustment $adjustment = null): RedirectResponse
    {
        $data = $this->validateDraft($request);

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

        return redirect()->route('inventory-adjustments.show', $adjustment);
    }

    private function validateDraft(Request $request): array
    {
        $rows = $request->input('transactions');
        if (! $request->has('transactions') && $request->has('product_id')) {
            $rows = [$request->only(['product_id', 'quantity'])];
        }
        if (is_array($rows)) {
            foreach ($rows as $index => $row) {
                if (is_array($row) && is_string($row['quantity'] ?? null)) {
                    $rows[$index]['quantity'] = toEnglish($row['quantity']);
                }
            }
        }

        $year = getActiveFiscalYear();
        $validator = Validator::make(array_replace($request->all(), ['transactions' => $rows]), [
            'date' => ['required', 'string'],
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where('fiscal_year_id', $year)],
            'reason' => ['required', Rule::enum(AdjustmentOption::class)->only(AdjustmentOption::reasons())],
            'destination' => ['required', Rule::enum(AdjustmentOption::class)->only(AdjustmentOption::destinations())],
            'description' => ['nullable', 'string', 'max:2000'],
            'transactions' => ['required', 'array', 'min:1', 'max:100'],
            'transactions.*' => ['required', 'array:product_id,quantity,desc'],
            'transactions.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')->where('fiscal_year_id', $year)],
            'transactions.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:99999999.99'],
            'transactions.*.desc' => ['nullable', 'string', 'max:2000'],
            'expense_subject_id' => [
                'exclude_unless:destination,'.AdjustmentOption::LOSS->value, 'required', 'integer',
                Rule::exists('subjects', 'id')->where(fn ($query) => $query
                    ->where('fiscal_year_id', $year)
                    ->where('is_permanent', false)
                    ->whereIn('type', [SubjectType::DEBTOR->value, SubjectType::BOTH->value])),
            ],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:10240'],
        ]);
        $validator->after(function (RequestValidator $validator) use ($request): void {
            $id = $request->input('expense_subject_id');
            if ($id && (int) $request->input('destination') === AdjustmentOption::LOSS->value
                && ! $validator->errors()->has('expense_subject_id') && Subject::find($id)?->children()->exists()) {
                $validator->errors()->add('expense_subject_id', __('Select a valid expense account for this loss.'));
            }
        });

        $data = $validator->validate();
        $data['date'] = jalaliInputToGregorian($data['date']);

        return $data;
    }

    public function show(InventoryAdjustment $adjustment): View
    {
        $invoice = $adjustment->invoice->load(['items.itemable', 'inventoryAdjustments.warehouseTransfer.toWarehouse', 'document', 'warehouse']);
        $adjustment = $invoice->inventoryAdjustment->load(['expenseSubject', 'approver']);

        return view('inventory-adjustments.show', [
            'adjustment' => $adjustment,
            'invoice' => $invoice,
            'changeStatusValidation' => InvoiceService::getChangeStatusValidation($invoice),
            'fiscalYearClosed' => FiscalYear::findOrFail($adjustment->fiscal_year_id)->isClosed(),
            'hasOtherFiscalYears' => auth()->user()->canAny(['invoices.transfer', 'invoices.*'])
                && auth()->user()->fiscalYears()->where('fiscal_years.id', '!=', $adjustment->fiscal_year_id)->exists(),
        ]);
    }

    public function approve(Request $request, InventoryAdjustment $adjustment, InventoryAdjustmentService $service): RedirectResponse
    {
        if (! $request->boolean('confirm') && ! $adjustment->invoice->status->isApprovedOrSettled()
            && InvoiceService::getChangeStatusValidation($adjustment->invoice)->hasWarning()) {
            return redirect()->route('inventory-adjustments.show', $adjustment);
        }

        $service->changeStatus($adjustment->invoice, InvoiceStatus::APPROVED, $request->user());

        return redirect()->route('inventory-adjustments.show', $adjustment);
    }

    public function unapprove(InventoryAdjustment $adjustment, InventoryAdjustmentService $service): RedirectResponse
    {
        $service->changeStatus($adjustment->invoice, InvoiceStatus::UNAPPROVED, null);

        return redirect()->route('inventory-adjustments.show', $adjustment);
    }

    public function destroy(InventoryAdjustment $adjustment, InventoryAdjustmentService $service): RedirectResponse
    {
        Storage::disk('local')->delete($service->deleteDraft($adjustment));

        return redirect()->route('inventory-adjustments.index')->with('info', __('Invoice deleted successfully.'));
    }

    public function download(InventoryAdjustment $adjustment): StreamedResponse
    {
        $disk = Storage::disk('local');
        abort_unless($adjustment->attachment_path && $disk->exists($adjustment->attachment_path), 404);

        return $disk->download($adjustment->attachment_path, $adjustment->attachment_name);
    }
}
