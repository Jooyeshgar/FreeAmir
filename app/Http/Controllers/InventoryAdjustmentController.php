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
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
            'adjustments' => InventoryAdjustment::query()->with(['product', 'warehouse'])->latest('id')->paginate(20),
            'fiscalYearClosed' => FiscalYear::findOrFail(getActiveFiscalYear())->isClosed(),
        ]);
    }

    public function create(Request $request): View
    {
        $selectedProduct = Product::with('productGroup')->find(old('product_id', $request->input('product_id')));
        $products = Product::with('productGroup')->orderBy('name')->limit(30)->get();
        if ($selectedProduct && ! $products->contains('id', $selectedProduct->id)) {
            $products->prepend($selectedProduct);
        }

        return view('inventory-adjustments.create', [
            'products' => $products,
            'selectedProduct' => $selectedProduct,
            'warehouses' => Warehouse::query()->orderBy('name')->get(),
            'subjects' => Subject::query()->whereIn('type', [SubjectType::DEBTOR->value, SubjectType::BOTH->value])->where('is_permanent', false)->whereDoesntHave('children')->orderBy('code')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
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
        $adjustment = new InventoryAdjustment($data);
        $adjustment->fiscal_year_id = $year;
        $adjustment->creator_id = $request->user()->id;

        if ($file = $request->file('attachment')) {
            $path = $file->store('inventory-adjustment-attachments', 'local');
            if ($path === false) {
                throw ValidationException::withMessages(['attachment' => __('The attachment could not be saved.')]);
            }

            $adjustment->attachment_path = $path;
            $adjustment->attachment_name = mb_substr($file->getClientOriginalName(), 0, 255);
        }

        try {
            $adjustment->save();
        } catch (Throwable $exception) {
            if ($adjustment->attachment_path) {
                Storage::disk('local')->delete($adjustment->attachment_path);
            }

            throw $exception;
        }

        return redirect()->route('warehouses.adjustments-show', $adjustment);
    }

    public function show(InventoryAdjustment $adjustment): View
    {
        return view('inventory-adjustments.show', [
            'adjustment' => $adjustment->load(['product', 'warehouse', 'expenseSubject', 'document', 'warehouseTransfer.toWarehouse', 'approver']),
            'fiscalYearClosed' => FiscalYear::findOrFail($adjustment->fiscal_year_id)->isClosed(),
        ]);
    }

    public function approve(Request $request, InventoryAdjustment $adjustment, InventoryAdjustmentService $service): RedirectResponse
    {
        $service->approve($adjustment, $request->user());

        return redirect()->route('warehouses.adjustments-show', $adjustment);
    }

    public function download(InventoryAdjustment $adjustment): StreamedResponse
    {
        $disk = Storage::disk('local');
        abort_unless($adjustment->attachment_path && $disk->exists($adjustment->attachment_path), 404);

        return $disk->download($adjustment->attachment_path, $adjustment->attachment_name);
    }
}
