<?php

namespace App\Http\Controllers;

use App\Enums\InventoryAdjustment as AdjustmentOption;
use App\Enums\SubjectType;
use App\Models\FiscalYear;
use App\Models\InventoryAdjustment;
use App\Models\Product;
use App\Models\Subject;
use App\Models\Warehouse;
use App\Services\InventoryAdjustmentService;
use App\Services\SubjectService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class InventoryAdjustmentController extends Controller
{
    public function index(): View
    {
        return view('inventory-adjustments.index', [
            'adjustments' => InventoryAdjustment::query()->with(['invoice', 'product', 'warehouse'])->latest('id')->paginate(20),
            'fiscalYearClosed' => FiscalYear::findOrFail(getActiveFiscalYear())->isClosed(),
        ]);
    }

    public function create(Request $request, SubjectService $subjectService): View
    {
        return $this->form($request, $subjectService);
    }

    public function edit(Request $request, InventoryAdjustment $adjustment, SubjectService $subjectService): View
    {
        abort_if($adjustment->approved_at, 403);

        return $this->form($request, $subjectService, $adjustment);
    }

    private function form(Request $request, SubjectService $subjectService, ?InventoryAdjustment $adjustment = null): View
    {
        $selectedProduct = Product::with('productGroup')->find(old('product_id', $adjustment?->product_id ?? $request->input('product_id')));
        $products = Product::with('productGroup')->orderBy('name')->limit(30)->get();
        if ($selectedProduct && ! $products->contains('id', $selectedProduct->id)) {
            $products->prepend($selectedProduct);
        }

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
            'selectedProduct' => $selectedProduct,
            'warehouses' => Warehouse::query()->orderBy('name')->get(),
            'expenseSubjectTree' => $this->expenseSubjectTree($expenseSubjects, $subjectService),
            'selectedExpenseSubject' => $selectedExpenseSubject,
        ]);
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
        $year = getActiveFiscalYear();
        $data = $request->validate([
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('fiscal_year_id', $year)],
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where('fiscal_year_id', $year)],
            'reason' => ['required', Rule::enum(AdjustmentOption::class)->only(AdjustmentOption::reasons())],
            'destination' => ['required', Rule::enum(AdjustmentOption::class)->only(AdjustmentOption::destinations())],
            'quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999999999.99'],
            'expense_subject_id' => [
                'exclude_unless:destination,'.AdjustmentOption::LOSS->value, 'required', 'integer',
                Rule::exists('subjects', 'id')->where(fn ($query) => $query
                    ->where('fiscal_year_id', $year)
                    ->where('is_permanent', false)
                    ->whereIn('type', [SubjectType::DEBTOR->value, SubjectType::BOTH->value])),
            ],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:10240'],
        ]);

        if (isset($data['expense_subject_id']) && Subject::findOrFail($data['expense_subject_id'])->children()->exists()) {
            throw ValidationException::withMessages(['expense_subject_id' => __('Select a valid expense account for this loss.')]);
        }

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

        return redirect()->route('invoices.inventory-adjustments.show', $adjustment);
    }

    public function show(InventoryAdjustment $adjustment): View
    {
        return view('inventory-adjustments.show', [
            'adjustment' => $adjustment->load(['invoice', 'product', 'warehouse', 'expenseSubject', 'document', 'warehouseTransfer.toWarehouse', 'approver']),
            'fiscalYearClosed' => FiscalYear::findOrFail($adjustment->fiscal_year_id)->isClosed(),
        ]);
    }

    public function approve(Request $request, InventoryAdjustment $adjustment, InventoryAdjustmentService $service): RedirectResponse
    {
        $service->approve($adjustment, $request->user());

        return redirect()->route('invoices.inventory-adjustments.show', $adjustment);
    }

    public function unapprove(InventoryAdjustment $adjustment, InventoryAdjustmentService $service): RedirectResponse
    {
        $service->unapprove($adjustment);

        return redirect()->route('invoices.inventory-adjustments.show', $adjustment);
    }

    public function download(InventoryAdjustment $adjustment): StreamedResponse
    {
        $disk = Storage::disk('local');
        abort_unless($adjustment->attachment_path && $disk->exists($adjustment->attachment_path), 404);

        return $disk->download($adjustment->attachment_path, $adjustment->attachment_name);
    }
}
