<?php

namespace App\Http\Controllers;

use App\Enums\ChequeType;
use App\Enums\InvoicePaymentStatus;
use App\Enums\InvoicePrintFormat;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Extensions\InvoiceExtensionRegistry;
use App\Http\Requests\StoreInvoiceRequest;
use App\Models\Bank;
use App\Models\BankAccount;
use App\Models\Chequebook;
use App\Models\Customer;
use App\Models\Document;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Service;
use App\Models\ServiceGroup;
use App\Models\Subject;
use App\Models\Warehouse;
use App\Services\AncillaryCostService;
use App\Services\ChequeService;
use App\Services\CustomerService;
use App\Services\FiscalYearMutationGuard;
use App\Services\FiscalYearTransferService;
use App\Services\GroupActionService;
use App\Services\InventoryAdjustmentService;
use App\Services\InvoiceNumberService;
use App\Services\InvoiceService;
use App\Services\MoadianService;
use App\Services\OnboardingService;
use App\Services\PaymentService;
use App\Services\ReportExportService;
use App\Services\WarehouseService;
use Closure;
use DB;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InvoiceController extends Controller
{
    public function __construct(
        private readonly InvoiceService $invoiceService,
        private readonly AncillaryCostService $ancillaryCostService,
        private readonly GroupActionService $groupActionService
    ) {}

    /**
     * Display a listing of the resource.
     *
     * @return View|Factory
     */
    public function index(Request $request)
    {
        if (InvoiceType::tryFromName($request->invoice_type) === InvoiceType::INVENTORY_ADJUSTMENT) {
            return redirect()->route('inventory_adjustment.index', $request->only(['status', 'start_date', 'end_date']));
        }

        $invoiceType = InvoiceType::tryFromName($request->invoice_type);
        $status = InvoiceStatus::tryFromName($request->status);

        $builder = Invoice::with(['customer', 'document', 'voidInvoice', 'fiscalYear', 'moadianHistories'])
            ->withExists('payments')
            ->withSum('postedPayments', 'amount')
            ->withSum('approvedAncillaryCosts', 'amount')
            ->orderByDesc('date')
            ->orderByDesc('number');

        if ($invoiceType === InvoiceType::BEGINNING_INVENTORY) {
            $builder->with(['warehouse', 'items']);
        }

        $builder->when(in_array($invoiceType, [InvoiceType::SELL, InvoiceType::VOID], true),
            fn ($q) => $q->with('latestMoadianHistory')
        );

        app(InvoiceExtensionRegistry::class)->extendQuery($builder, $request);

        $isServiceBuy = $this->isServiceBuyFilterActive($request, $invoiceType);
        $this->applyInvoiceFilters($builder, $request, $invoiceType, $isServiceBuy);

        $statsBuilder = $builder->clone();

        $builder->when($status !== null, fn ($invoice) => $invoice->where('status', $status));

        $invoices = $builder->paginate(25);

        $statusCounts = $statsBuilder->reorder()->toBase()->select('status', DB::raw('count(*) as total'))->groupBy('status')->pluck('total', 'status');

        $invoices->transform(function ($invoice) {
            $invoice->changeStatusValidation = InvoiceService::getChangeStatusValidation($invoice);

            return $invoice;
        });

        $totalsBuilder = $statsBuilder->clone();
        $invoices->totalAmount = $totalsBuilder->toBase()->sum('amount');

        $itemTotals = DB::table('invoice_items')->whereIn('invoice_id', $statsBuilder->clone()->toBase()->select('id'))
            ->selectRaw('itemable_type, SUM(quantity) as total_quantity')->groupBy('itemable_type')->pluck('total_quantity', 'itemable_type');

        $invoices->totalProductsQuantity = $itemTotals[Product::class] ?? 0;
        $invoices->totalServicesQuantity = $itemTotals[Service::class] ?? 0;

        $canCreateBeginningInventory = $invoiceType === InvoiceType::BEGINNING_INVENTORY
            && Warehouse::whereNotIn('id', Invoice::where('invoice_type', InvoiceType::BEGINNING_INVENTORY)->whereNotNull('warehouse_id')->select('warehouse_id'))->exists();

        return view('invoices.index', ['invoices' => $invoices, 'statusCounts' => $statusCounts, 'service_buy' => $isServiceBuy, 'canCreateBeginningInventory' => $canCreateBeginningInventory]);
    }

    /**
     * List every invoice type together, ordered newest first by date then number, so numbering order problems are easy to spot.
     */
    public function all(Request $request)
    {
        $invoiceType = InvoiceType::tryFromName($request->invoice_type);

        $direction = $request->input('direction') === 'asc' ? 'asc' : 'desc';
        $builder = Invoice::with(['customer', 'document', 'fiscalYear'])
            ->withSum('postedPayments', 'amount')
            ->withSum('approvedAncillaryCosts', 'amount')
            ->orderBy('date', $direction)
            ->orderBy('number', $direction)
            ->orderBy('id', $direction);

        $this->applyInvoiceFilters($builder, $request, $invoiceType, false, false);

        if ($request->boolean('without_warehouse')) {
            $builder->whereNull('warehouse_id');
        }

        $invoices = $builder->paginate(50);

        return view('invoices.all', ['invoices' => $invoices]);
    }

    public function export(Request $request, ReportExportService $reportExportService): StreamedResponse
    {
        return $reportExportService->downloadResponse('invoices_csv', $request->all());
    }

    private function isServiceBuyFilterActive(Request $request, ?InvoiceType $invoiceType): bool
    {
        return in_array($invoiceType, [InvoiceType::BUY, InvoiceType::RETURN_BUY], true) && $request->boolean('service_buy');
    }

    private function applyInvoiceFilters(Builder $builder, Request $request, ?InvoiceType $invoiceType, bool $isServiceBuy, bool $splitBuyByItemType = true): void
    {
        $builder->when($request->boolean('bookmarked'), fn ($q) => $q->where('is_bookmarked', true));

        if ($invoiceType !== null) {
            $builder->where('invoice_type', $invoiceType);
        }

        $builder->when($request->filled('number'),
            fn ($q) => $q->where('number', $request->number)
        );

        $builder->when($request->filled('start_date'),
            fn ($q) => $q->where('date', '>=', convertToGregorian($request->start_date))
        );

        $builder->when($request->filled('end_date'),
            fn ($q) => $q->where('date', '<=', convertToGregorian($request->end_date))
        );

        $builder->when($request->filled('text'),
            fn ($q) => $q->where(function ($invoice) use ($request) {
                $invoice->whereHas('items', function ($items) use ($request) {
                    $items->where('description', 'like', "%{$request->text}%");
                })->orWhereHas('customer', function ($customer) use ($request) {
                    $customer->where('name', 'like', "%{$request->text}%");
                });
            })
        );

        $builder->when($isServiceBuy, fn ($q) => $q->whereHas('items', function ($item) {
            $item->where('itemable_type', Service::class);
        }));

        $builder->when($splitBuyByItemType && ! $isServiceBuy && in_array($invoiceType, [InvoiceType::BUY, InvoiceType::RETURN_BUY], true), fn ($q) => $q->whereHas('items', function ($item) {
            $item->where('itemable_type', Product::class);
        }));

        $builder->when($invoiceType === InvoiceType::SELL && $request->boolean('voided'), fn ($q) => $q->whereHas('voidInvoice'));

        $builder->when($request->filled('moadian_status') && in_array($invoiceType, [InvoiceType::SELL, InvoiceType::VOID, InvoiceType::RETURN_SELL], true),
            function ($q) use ($request) {
                if ($request->moadian_status === 'not_sent') {
                    $q->whereDoesntHave('moadianHistories');
                } else {
                    $q->whereHas('latestMoadianHistory', fn ($h) => $h->where('data->status', $request->moadian_status));
                }
            }
        );
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return View|Factory|RedirectResponse
     */
    public function create(Request $request)
    {
        if (InvoiceType::tryFromName($request->invoice_type) === InvoiceType::INVENTORY_ADJUSTMENT) {
            return redirect()->route('inventory_adjustment.create', $request->only(['product_id', 'warehouse_id']));
        }

        $isBeginningInventory = $request->invoice_type === 'beginning_inventory';

        if (! $isBeginningInventory && empty(config('amir.inventory'))) {
            return redirect()->route('configs.index')->with('error', __('Inventory Subject is not configured. Please set it in configurations.'));
        }

        if (! $isBeginningInventory && empty(config('amir.cust_subject'))) {
            return redirect()->route('configs.index')->with('error', __('Customer Subject is not configured. Please set it in configurations.'));
        }

        $returnInvoices = collect();
        $products = collect();
        $services = collect();
        $customers = collect();

        $returnInvoiceTypeMap = [
            'return_buy' => InvoiceType::BUY,
            'return_sell' => InvoiceType::SELL,
        ];

        if (isset($returnInvoiceTypeMap[$request->invoice_type])) {
            // If it's return invoice, we need to load the returned Invoices items (products/services) and customers to form
            $returnInvoiceType = $returnInvoiceTypeMap[$request->invoice_type];

            $returnInvoices = Invoice::where('invoice_type', $returnInvoiceType)->where('status', InvoiceStatus::APPROVED)->with(['customer', 'items'])->get();

            if ($request->filled('service_buy')) {
                $returnInvoices = $returnInvoices->filter(function ($invoice) {
                    return $invoice->items->where('itemable_type', Product::class)->isEmpty();
                });
            }

            if (! $request->filled('service_buy') && $returnInvoiceType === InvoiceType::BUY) {
                $returnInvoices = $returnInvoices->filter(function ($invoice) {
                    return $invoice->items->where('itemable_type', Service::class)->isEmpty();
                });
            }

            if ($returnInvoices->isNotEmpty()) {
                $productIds = $returnInvoices->flatMap(function ($invoice) {
                    return $invoice->items->where('itemable_type', Product::class)->pluck('itemable_id');
                })->unique();
                $products = Product::with('inventorySubject', 'productGroup')->whereIn('id', $productIds)->get();

                $serviceIds = $returnInvoices->flatMap(function ($invoice) {
                    return $invoice->items->where('itemable_type', Service::class)->pluck('itemable_id');
                })->unique();
                $services = Service::with('subject', 'serviceGroup')->whereIn('id', $serviceIds)->get();

                $customerIds = $returnInvoices->pluck('customer.id')->unique();
                $customers = Customer::with('group')->whereIn('id', $customerIds)->get();
            }

            // Last-years returns have no linked invoice in the active fiscal year, so their customer and items must be selected manually.
            $products = $products->merge(Product::with('inventorySubject', 'productGroup')->orderBy('name')->limit(20)->get())->unique('id')->values();
            $services = $services->merge(Service::with('subject', 'serviceGroup')->orderBy('name')->limit(20)->get())->unique('id')->values();
            $customers = $customers->merge(Customer::with('group')->orderBy('name')->limit(20)->get())->unique('id')->values();
        } else {
            $products = Product::with('inventorySubject', 'productGroup')->orderBy('name')->limit(20)->get();
            $services = Service::with('subject', 'serviceGroup')->orderBy('name')->limit(20)->get();
            $customers = Customer::with('group')->orderBy('name')->limit(20)->get();
        }

        $returnInvoices = $returnInvoices->map(function ($invoice) { // Format invoices for select box
            return [
                'id' => $invoice->id,
                'groupId' => 0,
                'groupName' => 'General',
                'text' => trim(($invoice->title ?? '').' - '.$invoice->number, ' -'),
                'type' => 'invoice',
                'customer_id' => $invoice->customer_id,
            ];
        })->values()->all();

        $previousDocumentNumber = floor(Document::max('number') ?? 0);

        $transactions = InvoiceService::prepareTransactions();

        $isServiceBuy = $request->invoice_type === 'buy' && $request->service_buy == '1';
        $isReturnServiceBuy = $request->invoice_type === 'return_buy' && $request->service_buy == '1';

        $total = count($transactions);

        $invoice_type = in_array($request->invoice_type, ['buy', 'sell', 'return_buy', 'return_sell', 'beginning_inventory']) ? $request->invoice_type : 'sell';
        $isReturnInvoice = in_array($invoice_type, ['return_buy', 'return_sell'], true);
        $prefilledReturnedInvoiceId = null;
        $lockReturnedInvoiceSelection = false;

        if ($isReturnInvoice && $request->filled('returned_invoice_id')) {
            $requestedReturnedInvoiceId = (int) $request->returned_invoice_id;
            $isValidReturnInvoice = collect($returnInvoices)->contains(fn ($returnInvoice) => (int) ($returnInvoice['id'] ?? 0) === $requestedReturnedInvoiceId);

            if ($isValidReturnInvoice) {
                $prefilledReturnedInvoiceId = $requestedReturnedInvoiceId;
                $lockReturnedInvoiceSelection = true;
            }
        }

        $numberType = InvoiceType::fromName($invoice_type);
        $previousInvoiceNumber = app(InvoiceNumberService::class)->nextNumber($numberType, null, now()->format('Y-m-d')) - 1;

        $warehouses = Warehouse::get();

        return view('invoices.create', compact('returnInvoices', 'products', 'services', 'customers', 'warehouses', 'transactions', 'total', 'previousInvoiceNumber', 'previousDocumentNumber', 'invoice_type', 'isServiceBuy', 'isReturnServiceBuy', 'isReturnInvoice', 'isBeginningInventory', 'prefilledReturnedInvoiceId', 'lockReturnedInvoiceSelection'));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @return RedirectResponse
     */
    public function store(StoreInvoiceRequest $request)
    {
        $validated = $request->validated();
        $extensionPayloads = $this->validatedExtensionPayloads($request);
        $invoiceData = InvoiceService::extractInvoiceData($validated);
        $items = InvoiceService::mapTransactionsToItems($validated['transactions']);

        $approved = false;
        if ($request->has('approve')) {
            $approved = true;
            auth()->user()->can('invoices.approve');
        }

        $result = $this->invoiceService->createInvoice(auth()->user(), $invoiceData, $items, $approved, $this->extensionPersister($extensionPayloads));

        [$msgType, $msg] = $this->invoiceMessage($result, 'created', $approved);

        $isServiceBuy = in_array($result['invoice']->invoice_type, [InvoiceType::BUY, InvoiceType::RETURN_BUY]) && $result['invoice']->items->where('itemable_type', Product::class)->isEmpty();

        $redirect = $result['invoice']->invoice_type->isBeginningInventory()
            ? redirect()->route('invoices.index', ['invoice_type' => 'beginning_inventory'])
            : redirect()->route('invoices.index', ['invoice_type' => $result['invoice']->invoice_type->valueName(), 'service_buy' => $isServiceBuy ? '1' : null]);

        if ($returnTo = OnboardingService::safeReturnUrl($request->input('return_to'))) {
            return redirect($returnTo)->with($msgType, $msg);
        }

        return $redirect->with($msgType, $msg);
    }

    public function show(Invoice $invoice, PaymentService $paymentService, ChequeService $chequeService)
    {
        if ($invoice->invoice_type === InvoiceType::INVENTORY_ADJUSTMENT) {
            return redirect()->route('inventory_adjustment.show', $invoice->inventoryAdjustment()->firstOrFail());
        }

        if ($invoice->invoice_type->isBeginningInventory()) {
            $invoice->load(['warehouse', 'items.itemable']);
            $changeStatusValidation = InvoiceService::getChangeStatusValidation($invoice);

            return view('invoices.show.beginning_inventory', compact('invoice', 'changeStatusValidation'));
        }

        $changeStatusValidation = InvoiceService::getChangeStatusValidation($invoice);

        $isServiceBuy = $invoice->invoice_type === InvoiceType::BUY && $invoice->items->where('itemable_type', Product::class)->isEmpty();
        $isReturnServiceBuy = $invoice->invoice_type === InvoiceType::RETURN_BUY && $invoice->items->where('itemable_type', Product::class)->isEmpty();
        $isMoadianSendable = in_array($invoice->invoice_type, [InvoiceType::SELL, InvoiceType::RETURN_SELL, InvoiceType::VOID]);

        $invoice->load([
            'customer',
            'warehouse',
            'document',
            'document.transactions',
            'items.itemable',
            'fiscalYear.company',
            'voidInvoice',
            'voidedInvoice.moadianHistories',
            'ancillaryCosts',
            'ancillaryCosts.customer',
            'ancillaryCosts.document',
            'ancillaryCosts.items',
            'moadianHistories',
            'payments.document.transactions.subject',
            'payments.payer.subject',
            'payments.creator',
            'payments.cheque',
            'payments.cheque.histories',
        ]);

        $paymentDecision = $paymentService->validateInvoicePayment($invoice);
        $settlementSubjects = $paymentService->settlementSubjects();
        $paymentModalSubject = old('subject_id') ? Subject::find(old('subject_id')) : null;
        $paidAmount = $paymentService->paidAmount($invoice);
        $payableAmount = $paymentService->payableAmount($invoice);
        $remainingAmount = max($payableAmount - $paidAmount, 0.0);
        $paymentStatus = InvoicePaymentStatus::fromAmounts($paidAmount, $payableAmount);
        $chequeDirection = $chequeService->directionForInvoice($invoice);
        $chequeBanks = $chequeDirection && $chequeDirection !== ChequeType::PAYABLE ? Bank::orderBy('name')->get() : collect();
        $chequeBankAccounts = $chequeDirection ? BankAccount::with('bank')->orderBy('name')->get() : collect();
        $chequebooks = $chequeDirection === ChequeType::PAYABLE ? Chequebook::with('bankAccount.bank')->orderBy('serial_prefix')->get() : collect();

        $restoreChequeModal = in_array(old('cheque_payment_mode'), ['create', 'edit'], true);
        $editingChequePayment = old('cheque_payment_mode') === 'edit' ? $invoice->payments->firstWhere('id', old('cheque_payment_id')) : null;
        $editingCheque = $editingChequePayment?->cheque;
        $initialChequeHistory = $editingCheque?->histories->firstWhere('from_status', null);
        $chequeInput = fn (string $key, mixed $default = '') => $restoreChequeModal ? old($key, $default) : $default;
        $chequePaymentModalState = [
            'editing' => $editingCheque !== null,
            'paymentId' => $editingChequePayment?->id ?? '',
            'title' => $chequeInput('title', $editingCheque?->title ?? ''),
            'amount' => $chequeInput('amount', (string) ($editingCheque?->amount ?? $remainingAmount)),
            'availableAmount' => (string) ($remainingAmount + (float) ($editingChequePayment?->amount ?? 0)),
            'bankServiceFee' => $chequeInput('bank_service_fee', (string) ((float) $initialChequeHistory?->bank_service_fee ?: (float) ($editingChequePayment?->bank_service_fee ?? 0))),
            'issueDate' => $chequeInput('issue_date', convertToJalali($editingCheque?->write_date ?? now(), true)),
            'dueDate' => $chequeInput('due_date', $editingCheque?->due_date ? convertToJalali($editingCheque->due_date, true) : ''),
            'sayadNumber' => $chequeInput('sayad_number', $editingCheque?->sayad_number ?? ''),
            'chequeNumber' => $chequeInput('cheque_number', $editingCheque?->cheque_number ?? ''),
            'serial' => $chequeInput('serial', $editingCheque?->serial ?? ''),
            'bankId' => $chequeInput('bank_id'),
            'bankAccountId' => $chequeInput('bank_account_id', (string) ($editingCheque?->bank_account_id ?? '')),
            'chequebookId' => $chequeInput('chequebook_id', (string) ($editingCheque?->chequebook_id ?? '')),
            'description' => $chequeInput('description', $editingCheque?->desc ?? ''),
            'restore' => $restoreChequeModal,
            'closed' => $invoice->fiscalYear?->isClosed() ?? false,
            'canCreate' => auth()->user()->can('payments.store') && auth()->user()->can('payments.store-cheque'),
            'canEdit' => auth()->user()->can('payments.update'),
        ];

        $ancillaryCostProductIds = $invoice->items->where('itemable_type', Product::class)->pluck('itemable_id')->unique()->values()->all();
        $canCreateAncillaryCost = $invoice->invoice_type === InvoiceType::BUY && ! $isServiceBuy && empty(InvoiceService::notAllowedInvoiceForAncillaryCosts($invoice, $ancillaryCostProductIds));

        $fiscalYears = auth()->user()->fiscalYears()->with('company')->where('fiscal_years.id', '!=', getActiveFiscalYear())->orderByDesc('year')->get();

        return view('invoices.show', compact('invoice', 'changeStatusValidation', 'isServiceBuy', 'isReturnServiceBuy', 'isMoadianSendable', 'paymentDecision', 'settlementSubjects', 'paymentModalSubject', 'paidAmount', 'payableAmount', 'remainingAmount', 'paymentStatus', 'chequeDirection', 'chequeBanks', 'chequeBankAccounts', 'chequebooks', 'chequePaymentModalState', 'fiscalYears', 'canCreateAncillaryCost'));
    }

    public function updateBookmark(Request $request, Invoice $invoice): RedirectResponse
    {
        abort_unless(
            $request->user()->can('invoices.bookmark')
                && (int) $invoice->fiscal_year_id === getActiveFiscalYear()
                && $request->user()->fiscalYears()->whereKey($invoice->fiscal_year_id)->exists(),
            403
        );

        $validated = $request->validate([
            'is_bookmarked' => ['required', 'boolean'],
        ]);

        $invoice->is_bookmarked = $validated['is_bookmarked'];
        $invoice->save();

        return back();
    }

    public function print(Request $request, Invoice $invoice, ReportExportService $reportExportService): View|Response
    {
        abort_if($invoice->invoice_type === InvoiceType::INVENTORY_ADJUSTMENT, 404);

        $formats = InvoicePrintFormat::resolve($invoice, $request->query('formats'));

        // Pages of different orientations cannot share one HTML print view, so several formats are printed from one PDF.
        if (count($formats) > 1) {
            return $reportExportService->inlineResponse('invoice_pdf', ['invoice_id' => $invoice->id, 'formats' => array_column($formats, 'value')]);
        }

        $invoice->load('fiscalYear.company', 'customer', 'items.itemable');

        return view($formats[0]->printView(), compact('invoice'));
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @return View|Factory|RedirectResponse
     */
    public function edit(Invoice $invoice)
    {
        if ($invoice->invoice_type === InvoiceType::INVENTORY_ADJUSTMENT) {
            return redirect()->route('inventory_adjustment.edit', $invoice->inventoryAdjustment()->firstOrFail());
        }

        if ($invoice->isSentToMoadian() && ! InvoiceService::canEditSentToMoadian($invoice, auth()->user())) {
            return redirect()->back()->with('error', __('Editing is not allowed for invoices sent to Moadian.'));
        }

        if ($invoice->invoice_type->isVoid()) {
            $warehouses = Warehouse::get();

            return view('invoices.edit-void', compact('invoice', 'warehouses'));
        }

        $invoice->load('customer', 'document.transactions', 'items'); // Eager load relationships

        $returnInvoices = [];
        if (in_array($invoice->invoice_type, [InvoiceType::RETURN_BUY, InvoiceType::RETURN_SELL]) && $invoice->returned_invoice_id) {
            $returnedInvoice = $invoice->returnedInvoice()->with('customer')->first();

            if ($returnedInvoice) {
                $returnInvoices = [[
                    'id' => $returnedInvoice->id,
                    'groupId' => 0,
                    'groupName' => 'General',
                    'text' => trim(($returnedInvoice->title ?? '').' - '.$returnedInvoice->number, ' -'),
                    'type' => 'invoice',
                    'customer_id' => $returnedInvoice->customer_id,
                ]];
            }
        }

        $customerIdsForSelect = Customer::orderBy('name')->limit(20)->pluck('id');
        $productIdsForSelect = Product::orderBy('name')->limit(20)->pluck('id');
        $serviceIdsForSelect = Service::orderBy('name')->limit(20)->pluck('id');
        $previousDocumentNumber = floor(Document::max('number') ?? 0);

        $transactions = InvoiceService::prepareTransactions($invoice, 'edit');
        $selectedProductIds = $transactions->pluck('product_id')->filter();

        $selectedServiceIds = $transactions->pluck('service_id')->filter();

        $products = Product::with(['inventorySubject', 'productGroup'])->whereIn('id', $productIdsForSelect->merge($selectedProductIds)->unique())
            ->orderBy('name')->get();

        $services = Service::with(['subject', 'serviceGroup'])->whereIn('id', $serviceIdsForSelect->merge($selectedServiceIds)->unique())
            ->orderBy('name')->get();

        $customers = Customer::with('group')->whereIn('id', $customerIdsForSelect->push($invoice->customer_id)->unique())
            ->orderBy('name')->get();
        $warehouses = Warehouse::get();

        $total = $transactions->count();

        $invoice_type = $invoice->invoice_type;
        $isBeginningInventory = $invoice->invoice_type->isBeginningInventory();
        $isReturnInvoice = in_array($invoice_type, [InvoiceType::RETURN_BUY, InvoiceType::RETURN_SELL], true);

        $isServiceBuy = $invoice->invoice_type === InvoiceType::BUY && $invoice->items->where('itemable_type', Product::class)->isEmpty();
        $isReturnServiceBuy = $invoice->invoice_type === InvoiceType::RETURN_BUY && $invoice->items->where('itemable_type', Product::class)->isEmpty();

        return view('invoices.edit', compact(
            'invoice',
            'returnInvoices', // for return invoice select box
            'customers',
            'total',
            'products',
            'services',
            'transactions',
            'invoice_type',
            'previousDocumentNumber',
            'isServiceBuy',
            'isReturnServiceBuy',
            'isReturnInvoice',
            'isBeginningInventory',
            'warehouses'
        ));
    }

    /**
     * Update the specified resource in storage.
     *
     * @return RedirectResponse
     */
    public function update(Request $request, Invoice $invoice)
    {
        abort_if($invoice->invoice_type === InvoiceType::INVENTORY_ADJUSTMENT, 404);

        if ($invoice->invoice_type->isVoid()) {
            abort_if($invoice->isSentToMoadian() && ! InvoiceService::canEditSentToMoadian($invoice, $request->user()), 403);
            $request->mergeIfMissing(['warehouse_id' => $invoice->warehouse_id]);

            if (is_scalar($request->input('invoice_number'))) {
                $request->merge([
                    'invoice_number' => str_replace(['/', '٫'], '.', toEnglish((string) $request->input('invoice_number'))),
                ]);
            }

            $validated = $request->validate([
                'date' => ['required', 'string'],
                'invoice_number' => ['required', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D', 'numeric', 'gt:0'],
                'title' => ['nullable', 'string', 'max:255'],
                'warehouse_id' => [
                    'required',
                    'integer',
                    Rule::exists('warehouses', 'id')->where('fiscal_year_id', getActiveFiscalYear()),
                ],
            ]);

            $date = jalaliInputToGregorian($validated['date']);
            $number = InvoiceNumberService::decimalNumber($validated['invoice_number']);
            $token = app(InvoiceNumberService::class)->confirmationToken(InvoiceType::VOID->valueName(), $number, $date, $invoice->id);
            $confirmation = $request->input('confirm_number_order');
            $confirmed = ! $request->expectsJson() && is_string($confirmation) && hash_equals($token, $confirmation);
            $approved = $request->has('approve') && $request->user()->can('invoices.approve') && $invoice->status->isUnapproved();

            $warning = $this->invoiceService->updateVoidMetadata(
                $invoice,
                $date,
                $number,
                $validated['title'] ?? null,
                $confirmed,
                (int) $validated['warehouse_id'],
                $request->validate(['edit_version' => ['required', 'string', 'size:64']])['edit_version'],
            );

            if ($warning !== null) {
                if ($request->expectsJson()) {
                    throw ValidationException::withMessages(['invoice_number' => $warning]);
                }

                return redirect()->route('invoices.edit', $invoice)
                    ->withInput($request->only(['date', 'invoice_number', 'title', 'warehouse_id', 'edit_version']))
                    ->with('number_order_warning', $warning)
                    ->with('number_order_token', $token)
                    ->with('number_order_approve', $approved);
            }

            $invoice->refresh();

            if ($approved) {
                return $this->applyInvoiceStatusChange($invoice, 'approved', route('invoices.show', $invoice));
            }

            return redirect()->route('invoices.show', $invoice)->with('success', __('Invoice updated successfully.'));
        }

        $request = app(StoreInvoiceRequest::class);
        $validated = $request->validated();
        $extensionPayloads = $this->validatedExtensionPayloads($request, $invoice);
        $invoiceData = InvoiceService::extractInvoiceData($validated);
        $items = InvoiceService::mapTransactionsToItems($validated['transactions'], true);

        $approved = $request->has('approve') && auth()->user()->can('invoices.approve');
        $canEditSentToMoadian = InvoiceService::canEditSentToMoadian($invoice, auth()->user());
        $approvedUpdate = $approved || ($canEditSentToMoadian && $invoice->status->isApproved());

        $editVersion = $request->validate(['edit_version' => ['required', 'string', 'size:64']])['edit_version'];
        $result = $this->invoiceService->updateInvoice($invoice->id, $invoiceData, $items, $approvedUpdate, $this->extensionPersister($extensionPayloads), $canEditSentToMoadian, $editVersion, $request->user()->can('invoices.approve') || $canEditSentToMoadian);

        [$msgType, $msg] = $this->invoiceMessage($result, 'updated', $approved);

        if ($canEditSentToMoadian && ! $request->user()->canAny(['invoices.index', 'invoices.*'])) {
            return redirect()->route('invoices.edit', $result['invoice'])->with($msgType, $msg);
        }

        $isServiceBuy = in_array($result['invoice']->invoice_type, [InvoiceType::BUY, InvoiceType::RETURN_BUY]) && $result['invoice']->items->where('itemable_type', Product::class)->isEmpty();

        $redirect = $result['invoice']->invoice_type->isBeginningInventory()
            ? redirect()->route('invoices.index', ['invoice_type' => 'beginning_inventory'])
            : redirect()->route('invoices.index', ['invoice_type' => $result['invoice']->invoice_type->valueName(), 'service_buy' => $isServiceBuy ? '1' : null]);

        if ($returnTo = OnboardingService::safeReturnUrl($request->input('return_to'))) {
            return redirect($returnTo)->with($msgType, $msg);
        }

        return $redirect->with($msgType, $msg);
    }

    /**
     * Validate submitted extension payloads before any invoice write so a
     * validation failure leaves the database untouched.
     *
     * @return array<string, array<string, mixed>>
     */
    private function validatedExtensionPayloads(Request $request, ?Invoice $invoice = null): array
    {
        if (! $request->has('extensions')) {
            return [];
        }

        return app(InvoiceExtensionRegistry::class)->validateRequest($request, $invoice);
    }

    /**
     * Build the callback handed to the invoice service; it runs inside the
     * invoice's own database transaction.
     *
     * @param  array<string, array<string, mixed>>  $payloads
     * @return Closure(Invoice): void|null
     */
    private function extensionPersister(array $payloads): ?Closure
    {
        if ($payloads === []) {
            return null;
        }

        return static function (Invoice $invoice) use ($payloads): void {
            app(InvoiceExtensionRegistry::class)->persist($invoice, $payloads);
        };
    }

    public function destroy(Request $request, Invoice $invoice)
    {
        abort_if($invoice->invoice_type === InvoiceType::INVENTORY_ADJUSTMENT, 404);

        if ($invoice->isSentToMoadian()) {
            return redirect()->back()->with('error', __('Deleting is not allowed for invoices sent to Moadian.'));
        }

        $isBeginningInventory = $invoice->invoice_type->isBeginningInventory();
        $indexType = $invoice->invoice_type->valueName();

        if ($isBeginningInventory && $invoice->status->isApproved()) {
            return redirect()->route('invoices.index', ['invoice_type' => $indexType])->with('error', __('Only unapproved and unpaided invoices can be deleted.'));
        }

        if (! $isBeginningInventory && $invoice->ancillaryCosts()->exists() && $invoice->ancillaryCosts->every(fn ($ac) => $ac->status->isApproved())) {
            return redirect()->route('invoices.index', ['invoice_type' => $indexType])->with('error', __('Invoice has associated approved ancillary costs and cannot be deleted.'));
        }

        if (! InvoiceService::deleteInvoice($invoice->id, $request->boolean('confirm'))) {
            return redirect()->back()->with('warning', __('Deleting this invoice also deletes its payments and accounting documents. Confirm to proceed.'));
        }

        $redirect = $isBeginningInventory
            ? redirect()->route('invoices.index', ['invoice_type' => $indexType])
            : redirect()->route('invoices.index', ['invoice_type' => $indexType]);

        return $redirect->with('info', __('Invoice deleted successfully.'));
    }

    private function invoiceMessage(array $result, string $action = 'created', bool $approved = false)
    {
        if (isset($result['warning'])) {
            return ['warning', __("Invoice {$action} successfully.").' '.$result['warning']];
        }

        if (! $approved) {
            return [
                'success',
                __("Invoice {$action} successfully."),
            ];
        }

        $documentMissing = empty($result['document']) && ! $result['invoice']->invoice_type->isBeginningInventory();

        return [
            $documentMissing ? 'warning' : 'success',
            __("Invoice {$action} successfully.")
                .($documentMissing
                    ? ' '.__('but it could not be approved due to validation constraints.')
                    : ''
                ),
        ];
    }

    public function search(Request $request, string $invoice_type)
    {
        $validated = $request->validate([
            'q' => 'required|string|max:100',
        ]);

        $invoice_type = InvoiceType::fromName($invoice_type);

        if (in_array($invoice_type, [InvoiceType::RETURN_BUY, InvoiceType::RETURN_SELL])) {
            $baseType = str_replace('return_', '', $invoice_type->valueName());
            $invoice_type = InvoiceType::fromName($baseType);
        }

        $q = $validated['q'];

        $invoices = Invoice::where('status', InvoiceStatus::APPROVED)->where('invoice_type', $invoice_type)
            ->where(function ($query) use ($q) {
                $query->where('number', 'like', "%{$q}%")
                    ->orWhere('title', 'like', "%{$q}%");
            })->select('id', 'number', 'date', 'title', 'customer_id')->limit(20)->get();

        if ($invoices->isEmpty()) {
            return response()->json([]);
        }

        $options = (object) [
            0 => $invoices->map(fn ($invoice) => [
                'id' => $invoice->id,
                'groupId' => 0,
                'groupName' => 'General',
                'text' => trim(($invoice->title ?? '').' - '.$invoice->number, ' -'),
                'title' => $invoice->title,
                'number' => $invoice->number,
                'customer_id' => $invoice->customer_id,
                'type' => 'invoice',
            ])->all(),
        ];

        return response()->json([
            [
                'id' => 'group_invoices',
                'headerGroup' => 'invoice',
                'options' => $options,
            ],
        ]);
    }

    /**
     * Get invoice items for a given invoice. Used when an invoice is selected in return sell or return buy.
     */
    public function getItems(Invoice $invoice)
    {
        abort_if($invoice->invoice_type === InvoiceType::INVENTORY_ADJUSTMENT, 404);

        $items = $invoice->items()->with('itemable')->get()->map(function ($item) {
            return [
                'id' => $item->id,
                'name' => $item->itemable->name,
                'subject' => $item->itemable_type === Product::class ? $item->itemable->inventorySubject->name : ($item->itemable_type === Service::class ? $item->itemable->subject->name : ''),
                'service_id' => $item->itemable_type === Service::class ? $item->itemable_id : null,
                'product_id' => $item->itemable_type === Product::class ? $item->itemable_id : null,
                'inventory_subject_id' => $item->itemable_type === Product::class ? $item->itemable->inventory_subject_id : null,
                'vat' => $item->vat,
                'quantity' => $item->quantity,
                'unit' => $item->unit_price,
                'off' => $item->discount,
                'total' => $item->amount,
                'desc' => $item->description,
                'warehouse_id' => $item->invoice->warehouse_id,
            ];
        });

        return response()->json($items);
    }

    public function searchCustomer(Request $request)
    {
        $validated = $request->validate([
            'q' => 'required|string|max:100',
        ]);

        return response()->json(CustomerService::searchSelectOptions($validated['q'], 50));
    }

    public function searchProductService(Request $request)
    {
        $validated = $request->validate([
            'q' => 'required|string|max:100',
        ]);

        $q = $validated['q'];
        $results = [];

        $searches = [
            ['group' => ProductGroup::class, 'model' => Product::class, 'relation' => 'productGroup', 'id' => 'group_products', 'header' => 'product'],
            ['group' => ServiceGroup::class, 'model' => Service::class, 'relation' => 'serviceGroup', 'id' => 'group_services', 'header' => 'service'],
        ];

        foreach ($searches as $search) {
            $items = $this->searchWithGroup($q, $search['group'], $search['model'], $search['relation']);

            if ($items->isNotEmpty()) {
                $results[] = [
                    'id' => $search['id'],
                    'headerGroup' => $search['header'],
                    'options' => $this->groupItems($items, $search['relation']),
                ];
            }
        }

        return response()->json($results);
    }

    private function searchWithGroup(string $q, string $groupModel, string $itemModel, string $relation)
    {
        $fields = ['id', 'name', 'group'];

        $groupMatches = $groupModel::where('name', 'like', "%{$q}%")->pluck('id');

        $fromGroups = $groupMatches->isNotEmpty()
            ? $itemModel::with($relation)->whereIn('group', $groupMatches)->limit(30)->get($fields)
            : collect();

        $fromName = $itemModel::with($relation)->where('name', 'like', "%{$q}%")->limit(30)->get($fields);

        return $fromName->merge($fromGroups)->unique('id');
    }

    private function groupItems($items, $relationName)
    {
        $grouped = [];

        foreach ($items as $item) {
            // Get group or default
            $group = $item->$relationName ?? (object) ['id' => 0, 'name' => 'General'];
            $groupId = $group->id;

            if (! isset($grouped[$groupId])) {
                $grouped[$groupId] = [];
            }

            $grouped[$groupId][] = [
                'id' => $item->id,
                'groupId' => $groupId,
                'groupName' => $group->name,
                'text' => $item->name,
                'type' => $relationName === 'productGroup' ? 'product' : 'service',
                'raw_data' => $item->toArray(),
            ];
        }

        // Return as object so JSON encodes it as a Map/Object
        return (object) $grouped;
    }

    public function changeStatus(Invoice $invoice, string $status)
    {
        $sellAllowedStatuses = ['approved', 'unapproved', 'ready_to_approve', 'rejected'];
        $defaultAllowedStatuses = ['approved', 'unapproved'];
        $allowedStatuses = $invoice->invoice_type === InvoiceType::SELL ? $sellAllowedStatuses : $defaultAllowedStatuses;

        if (! in_array($status, $allowedStatuses)) {
            return redirect()->route('invoices.index', ['invoice_type' => $invoice->invoice_type->valueName()])
                ->with('error', __('Invalid status action.'));
        }

        return $this->applyInvoiceStatusChange($invoice, $status);
    }

    private function applyInvoiceStatusChange(Invoice $invoice, string $status, ?string $redirectTo = null): RedirectResponse
    {
        if ($invoice->invoice_type === InvoiceType::INVENTORY_ADJUSTMENT) {
            InventoryAdjustmentService::authorizeStatusChange(InvoiceStatus::fromName($status));
        }
        $redirect = fn () => $redirectTo === null ? redirect()->back() : redirect()->to($redirectTo);
        // Approval decisions must use the freshly locked invoice.
        if ($status !== 'approved') {
            $decision = $this->invoiceService->getChangeStatusDecision($invoice, $status);
            if ($decision->hasErrors()) {
                $error = $decision->messages->first(fn ($m) => $m->type === 'error');

                return $redirect()->with('error', $error?->text ?? __('Invalid invoice status.'));
            }

            if ($decision->needsConfirmation && ! request()->boolean('confirm')) {
                $warning = $decision->messages->first(fn ($m) => $m->type === 'warning');

                return $redirect()->with('warning', $warning?->text ?? __('Please confirm your action.'))->with('confirm_invoice_status_change', true)->with('conflicting_invoices', $decision->conflicts->map(fn ($i) => ['id' => $i->id, 'number' => $i->number, 'type' => $i->invoice_type?->valueName()])->values()->all());
            }
        }

        $reactivating = $status === 'approved' && $invoice->status->isApprovedInactive();
        try {
            $confirmation = $this->invoiceService->changeInvoiceStatus($invoice, $status, confirmed: request()->boolean('confirm'));
        } catch (ValidationException $exception) {
            if (request()->expectsJson()) {
                throw $exception;
            }

            return $redirect()->withErrors($exception->errors())->with('error', $exception->validator->errors()->first());
        }
        if ($confirmation !== null) {
            $warning = $confirmation->messages->first(fn ($m) => $m->type === 'warning');

            return $redirect()->with('warning', $warning?->text ?? __('Please confirm your action.'))->with('confirm_invoice_status_change', true)->with('conflicting_invoices', $confirmation->conflicts->map(fn ($i) => ['id' => $i->id, 'number' => $i->number, 'type' => $i->invoice_type?->valueName()])->values()->all());
        }

        $message = match (true) {
            $reactivating => __('Invoice activated successfully.'),
            $status === 'approved' => __('Invoice approved successfully.'),
            $status === 'approved_inactive' => __('Invoice deactivated successfully.'),
            default => __('Invoice unapproved successfully.'),
        };

        return $redirect()->with('success', $message);
    }

    public function approveInactive(Invoice $invoice): RedirectResponse
    {
        if (! $invoice->status->isApproved()) {
            return redirect()->back()->with('error', __('Invalid status action.'));
        }

        return $this->applyInvoiceStatusChange($invoice, 'approved_inactive');
    }

    public function inactiveInvoices()
    {
        $invoices = Invoice::where('status', InvoiceStatus::APPROVED_INACTIVE)
            ->with(['ancillaryCosts' => function ($query) {
                $query->where('status', InvoiceStatus::APPROVED_INACTIVE);
            }])
            ->orderBy('date')
            ->orderBy('id')
            ->paginate(30);

        $this->validateInvoicesAncillaryCosts($invoices->getCollection());

        $transfers = auth()->user()?->canAny(['warehouses.transfer-activate', 'warehouses.*'])
            ? WarehouseService::transfersAwaitingActivation()->with(['product', 'fromWarehouse', 'toWarehouse'])->get() : collect();

        return view('invoices.inactive', compact('invoices', 'transfers'));
    }

    public function approveInactiveInvoices(Request $request)
    {
        try {
            $remainingTransfers = $this->groupActionService->approveInactiveInvoices(
                $request->boolean('confirm_inventory_adjustments'),
                (string) $request->string('transfer_ids')
            );
        } catch (ValidationException $exception) {
            $warning = $exception->errors()['inventory_adjustment_confirmation'][0] ?? null;
            if ($warning === null) {
                throw $exception;
            }

            return redirect()->route('invoices.inactive')->with('warning', $warning)->with('confirm_inventory_adjustments', true);
        }

        if ($remainingTransfers->isNotEmpty()) {
            return redirect()->route('invoices.inactive')->with('warning', __('Some warehouse transfers could not be activated due to insufficient stock on their movement dates. Review or delete them in transfer history.'));
        }

        return redirect()->route('invoices.index', ['invoice_type' => InvoiceType::BUY->valueName()])->with('success', __('Inactive invoices approved successfully.'));
    }

    public function conflicts(Invoice $invoice)
    {
        $entries = $this->groupActionService->invoiceTransferConflicts($invoice);
        [$invoicesConflicts, $ancillaryConflicts, $productsConflicts, $transferConflicts] = $this->groupActionService->findAllConflictsRecursively($invoice, true, $entries);
        $conflicts = [
            'invoices' => $invoicesConflicts,
            'ancillaryCosts' => $ancillaryConflicts,
            'products' => $productsConflicts,
            'transfers' => $transferConflicts,
        ];

        $sentToMoadian = $invoice->isSentToMoadian();
        $sentDependents = $this->groupActionService->sentDependentInvoices($invoice, $entries);
        $canDeactivateTransfers = $conflicts['transfers']->total() === 0 || (auth()->user()?->canAny(['warehouses.transfer-activate', 'warehouses.*']) ?? false);
        $allowedToResolve = ! $sentToMoadian && $canDeactivateTransfers && $conflicts['products']->every(fn ($product) => $product->oversell === 1);

        return view('invoices.conflicts.group', compact('invoice', 'conflicts', 'allowedToResolve', 'canDeactivateTransfers', 'sentToMoadian', 'sentDependents'));
    }

    public function showMoreConflictsByType(Invoice $invoice, string $type)
    {
        [$invoicesConflicts, $ancillaryConflicts, $productsConflicts, $transferConflicts] = $this->groupActionService->findAllConflictsRecursively($invoice, true);

        $conflicts = match ($type) {
            'invoices' => $invoicesConflicts,
            'ancillary' => $ancillaryConflicts,
            'products' => $productsConflicts,
            'transfers' => $transferConflicts,
            default => abort(404),
        };

        return view('invoices.conflicts.more', compact('invoice', 'conflicts', 'type'));
    }

    public function groupAction(Invoice $invoice)
    {
        if ($invoice->isSentToMoadian()) {
            return redirect()->route('invoices.conflicts', $invoice)
                ->with('error', __('The status of invoices sent to Moadian cannot be changed here.'));
        }

        $this->groupActionService->inactivateDependentInvoices($invoice);

        return redirect()->route('invoices.show', $invoice);
    }

    private function validateInvoicesAncillaryCosts($invoices)
    {
        $allAncillaryCosts = $invoices->pluck('ancillaryCosts')->flatten();
        $blockedMap = $this->getBlockedAncillaryCostsMap($allAncillaryCosts);

        $invoices->transform(function ($invoice) use ($blockedMap) {
            $blockedReasons = $invoice->ancillaryCosts
                ->filter(fn ($ac) => isset($blockedMap[$ac->id]))
                ->map(fn ($ac) => $blockedMap[$ac->id])
                ->unique();

            $invoice->allowedAncillaryCostsToResolve = $blockedReasons->isEmpty();
            $invoice->allowedAncillaryCostsToResolveReason = $blockedReasons->implode("\n") ?: null;

            return $invoice;
        });
    }

    private function getBlockedAncillaryCostsMap($ancillaryCosts): array
    {
        $map = [];
        foreach ($ancillaryCosts as $ancillaryCost) {
            $validation = AncillaryCostService::getChangeStatusValidation($ancillaryCost);
            if (! ($validation['allowed'] ?? false)) {
                $map[$ancillaryCost->id] = $validation['message'] ?? $validation['reason'] ?? __('Not allowed to resolve this ancillary cost.');
            }
        }

        return $map;
    }

    public function transfer(Request $request, Invoice $invoice): RedirectResponse
    {
        abort_if($invoice->invoice_type === InvoiceType::INVENTORY_ADJUSTMENT, 404);

        $request->validate([
            'target_fiscal_year_id' => 'required|integer|exists:fiscal_years,id',
            'transfer_dependencies' => ['nullable', 'boolean'],
        ]);

        if (! Auth::user()->fiscalYears->contains((int) $request->target_fiscal_year_id)) {
            abort(403);
        }

        if ((int) $request->target_fiscal_year_id === getActiveFiscalYear()) {
            return redirect()->route('invoices.show', $invoice)->with('error', __('Cannot transfer to the same fiscal year.'));
        }

        $result = FiscalYearTransferService::transferInvoice($invoice, $request->target_fiscal_year_id, $request->user(), $request->boolean('transfer_dependencies'));

        if (! $result['success']) {
            return redirect()->route('invoices.show', $invoice)->withErrors($result['errors']);
        }

        $redirect = redirect()->route('invoices.show', $invoice)
            ->with('success', __('Invoice transferred successfully to the target fiscal year.'));

        if (! empty($result['warnings'])) {
            $redirect = $redirect->with('warning', $result['warnings']);
        }

        return $redirect;
    }

    public function sendMoadian(Invoice $invoice, MoadianService $moadianService)
    {
        abort_if($invoice->invoice_type === InvoiceType::INVENTORY_ADJUSTMENT, 404);

        $decision = $moadianService->validateSendMoadian($invoice);

        if ($decision->hasErrors()) {
            return redirect()->route('invoices.show', $invoice)->withErrors($decision->messages->pluck('text')->all());
        }

        $success = $moadianService->sendInvoice($invoice);

        if ($success) {
            return redirect()->route('invoices.show', $invoice)->with('success', __('Invoice sent to Moadian successfully.'));
        }

        return redirect()->route('invoices.show', $invoice)->with('error', __('Failed to send invoice to Moadian. Please try again.'));
    }

    public function showVoidForm(Invoice $invoice)
    {
        abort_if($invoice->invoice_type === InvoiceType::INVENTORY_ADJUSTMENT, 404);

        $voidInvoiceDecision = $this->invoiceService->validateVoidingInvoice($invoice);
        $previousInvoiceNumber = app(InvoiceNumberService::class)->nextNumber(InvoiceType::VOID, null, now()->format('Y-m-d'), $invoice->id) - 1;

        if ($voidInvoiceDecision->hasErrors()) {
            return redirect()->route('invoices.show', $invoice)->with('error', $voidInvoiceDecision->messages->pluck('text')->all());
        }

        $warehouses = Warehouse::get();

        return view('invoices.forms.void', compact('invoice', 'previousInvoiceNumber', 'warehouses'));
    }

    public function voidInvoice(Request $request, Invoice $invoice)
    {
        abort_if($invoice->invoice_type === InvoiceType::INVENTORY_ADJUSTMENT, 404);

        $request->mergeIfMissing(['warehouse_id' => $invoice->warehouse_id]);

        $validated = $request->validate([
            'date' => ['required', 'string'],
            'invoice_number' => ['required'],
            'warehouse_id' => [
                'required',
                'integer',
                Rule::exists('warehouses', 'id')->where('fiscal_year_id', getActiveFiscalYear()),
            ],
        ]);

        $number = convertToInt($validated['invoice_number']);
        if (! is_numeric($number) || $number < 1) {
            return back()->with('error', __('Invoice Number is invalid.'));
        }

        $date = jalaliInputToGregorian($validated['date']);

        $voidInvoiceDecision = $this->invoiceService->validateVoidingInvoice($invoice, $date);

        if ($voidInvoiceDecision->hasErrors()) {
            return redirect()->back()->with('error', $voidInvoiceDecision->messages->pluck('text')->all());
        }

        $orderError = app(InvoiceNumberService::class)->orderViolation(InvoiceType::VOID, $number, $date, (int) $invoice->fiscal_year_id, null, $invoice->id);
        if ($orderError) {
            return back()->withInput()->with('error', $orderError);
        }

        $voidInvoice = $this->invoiceService->voidInvoice($invoice, auth()->user(), $date, $number, (int) $validated['warehouse_id']);

        [$msgType, $msg] = $this->invoiceMessage($voidInvoice, 'voided', true);

        return redirect()->route('invoices.show', $invoice)->with($msgType, $msg);
    }

    public function previewSortNumbers(Request $request, InvoiceNumberService $invoiceNumberService): JsonResponse
    {
        if ($request->query('fiscal_year_id') !== (string) getActiveFiscalYear()) {
            throw ValidationException::withMessages([
                'fiscal_year' => __('The active fiscal year has changed. Reload the page before sorting invoice numbers.'),
            ]);
        }

        app(FiscalYearMutationGuard::class)->ensureOpen();
        $labels = [
            'sales' => __('Sell, Return sell and void'),
            'purchases' => __('Buy, Service buy, Return buy and Return service buy'),
            'beginning_inventory' => __('Beginning Inventory'),
            'inventory_adjustments' => __('Inventory Adjustment'),
        ];
        $preview = $invoiceNumberService->preview();

        return response()->json([
            'groups' => collect($labels)->map(function (string $label, string $key) use ($preview): array {
                $range = $preview[$key];

                return [
                    'key' => $key,
                    'label' => $label,
                    ...$range,
                    'from_formatted' => $range['from'] !== null ? formatDocumentNumber($range['from']) : '-',
                    'to_formatted' => $range['to'] !== null ? formatDocumentNumber($range['to']) : '-',
                ];
            })->values()->all(),
        ]);
    }

    public function sortNumbers(Request $request, InvoiceNumberService $invoiceNumberService): RedirectResponse
    {
        app(FiscalYearMutationGuard::class)->ensureOpen();
        $validated = $request->validate([
            'groups' => ['required', 'array', 'list', 'min:1'],
            'groups.*' => ['required', 'string', 'distinct', Rule::in(InvoiceNumberService::GROUPS)],
            'preview_tokens' => ['required', 'array'],
            'preview_tokens.*' => ['required', 'string'],
        ], [
            'preview_tokens.required' => __('The invoice numbering preview is out of date. Preview the numbers again before confirming.'),
        ]);
        $invoiceNumberService->sort($validated['groups'], $validated['preview_tokens']);

        return redirect()->back()->with('success', __('Invoice numbers sorted successfully.'));
    }
}
