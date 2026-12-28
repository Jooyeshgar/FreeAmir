<?php

namespace App\Http\Controllers;

use App\Enums\ChequeType;
use App\Enums\InvoiceType;
use App\Enums\PaymentStatus;
use App\Models\Cheque;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Payment;
use App\Services\ChequeService;
use App\Services\PaymentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class PaymentController extends Controller
{
    public function __construct(private readonly PaymentService $paymentService, private readonly ChequeService $chequeService) {}

    public function index()
    {
        $invoicePayments = DB::table('payments')
            ->join('invoices', 'invoices.id', '=', 'payments.invoice_id')
            ->where('invoices.fiscal_year_id', getActiveFiscalYear())
            ->selectRaw("'payment' as item_type, payments.id as item_id, payments.date as item_date");

        $independentCheques = DB::table('cheques')
            ->where('cheques.fiscal_year_id', getActiveFiscalYear())
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('payments')
                ->whereColumn('payments.cheque_id', 'cheques.id')->whereNotNull('payments.invoice_id'))
            ->selectRaw("'cheque' as item_type, cheques.id as item_id, cheques.write_date as item_date");

        $entries = DB::query()->fromSub($invoicePayments->unionAll($independentCheques), 'payment_items')
            ->orderByDesc('item_date')->orderByDesc('item_id')->paginate(20)->withQueryString();
        $items = $entries->getCollection();
        $paymentIds = $items->where('item_type', 'payment')->pluck('item_id');
        $chequeIds = $items->where('item_type', 'cheque')->pluck('item_id');
        $payments = Payment::with(['invoice.customer', 'payer', 'settlementSubjectRelation', 'document', 'cheque'])
            ->whereKey($paymentIds)->get()->keyBy('id');
        $cheques = Cheque::with(['customer', 'bankAccount.bank'])->whereKey($chequeIds)->get()->keyBy('id');

        $entries->setCollection($items->map(fn ($entry) => [
            'type' => $entry->item_type,
            'item' => $entry->item_type === 'payment'
                ? $payments->get($entry->item_id)
                : $cheques->get($entry->item_id),
        ])->filter(fn (array $entry) => $entry['item'] !== null)->values());

        return view('payments.index', [
            'entries' => $entries,
            'fiscalYearClosed' => FiscalYear::find(getActiveFiscalYear())?->isClosed() ?? false,
        ]);
    }

    public function searchSubjects(Request $request, Invoice $invoice)
    {
        $validated = $request->validate(['q' => ['nullable', 'string', 'max:100']]);

        $groups = $this->paymentService->settlementSubjects(trim($validated['q'] ?? ''))
            ->groupBy(fn ($subject) => $subject->parent?->name ?? __('Other'))
            ->map(fn ($subjects, $label) => [
                'label' => (string) $label,
                'options' => $subjects->map(fn ($subject) => [
                    'id' => $subject->id,
                    'name' => $subject->name,
                    'code' => $subject->formattedCode(),
                ])->values(),
            ])->values();

        return response()->json($groups);
    }

    public function store(Request $request, Invoice $invoice)
    {
        $request->merge([
            'amount' => convertToFloat($request->input('amount', 0)),
            'bank_service_fee' => $this->normalizeBankServiceFee($request),
            'date' => $request->input('date') ? convertToGregorian($request->input('date')) : null,
        ]);

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'bank_service_fee' => ['required', 'numeric', 'min:0'],
            'subject_id' => ['required', 'integer', 'exists:subjects,id'],
            'date' => ['nullable', 'date'],
            'description' => ['nullable', 'string', 'max:1000'],
            'reference_number' => ['nullable', 'string', 'max:20'],
        ]);

        $decision = $this->paymentService->createPayment($request->user(), $invoice, $validated);
        if ($decision->hasErrors()) {
            return redirect()->back()->with('error', $decision->messages->pluck('text')->all());
        }

        return redirect()->route('invoices.show', [$invoice->invoice_type->valueName(), $invoice])->with('success', __('Payment recorded successfully; it is awaiting approval.'));
    }

    public function update(Request $request, Invoice $invoice, Payment $payment)
    {
        abort_unless($payment->invoice_id === $invoice->id, 404);

        if ($payment->cheque_id) {
            $cheque = Cheque::query()->findOrFail($payment->cheque_id);
            $data = $this->chequeService->validateInvoiceCheque($request->all(), $invoice, $cheque);
            $this->chequeService->update($cheque, $request->user(), $data);

            return redirect()->route('invoices.show', [$invoice->invoice_type->valueName(), $invoice])->with('success', __('Invoice payment cheque updated successfully.'));
        }

        $normalized = array_replace($request->all(), [
            'amount' => convertToFloat($request->input('amount', 0)),
            'bank_service_fee' => $this->normalizeBankServiceFee($request),
            'date' => $request->input('date') ? jalaliInputToGregorian($request->input('date'), 'date') : null,
        ]);
        $validated = Validator::make($normalized, [
            'amount' => ['required', 'numeric', 'gt:0'],
            'bank_service_fee' => ['required', 'numeric', 'min:0'],
            'subject_id' => ['required', 'integer', Rule::exists('subjects', 'id')->where('fiscal_year_id', getActiveFiscalYear())],
            'date' => ['nullable', 'date'],
            'description' => ['nullable', 'string', 'max:1000'],
            'reference_number' => ['nullable', 'string', 'max:20'],
        ])->validate();

        $decision = $this->paymentService->updatePayment($request->user(), $payment, $validated);
        if ($decision->hasErrors()) {
            return back()->withInput()->with('error', $decision->messages->pluck('text')->all());
        }

        return redirect()->route('invoices.show', [$invoice->invoice_type->valueName(), $invoice])->with('success', __('Payment updated successfully.'));
    }

    public function storeCheque(Request $request, Invoice $invoice)
    {
        if ($invoice->invoice_type === InvoiceType::INVENTORY_ADJUSTMENT) {
            $decision = $this->paymentService->validateInvoicePayment($invoice);

            return back()->with('error', $decision->messages->pluck('text')->all());
        }

        if ($request->has('bank_service_fee')) {
            $request->merge(['bank_service_fee' => $this->normalizeBankServiceFee($request)]);
        }

        $request->validate([
            'bank_service_fee' => ['sometimes', 'required', 'numeric', 'min:0', 'lt:10000000000000000'],
        ]);

        $direction = $this->chequeService->directionForInvoice($invoice);
        abort_unless($direction, 422, __('This invoice type cannot be settled by cheque.'));

        $normalized = [
            'title' => filled($request->input('title')) ? trim((string) $request->input('title')) : null,
            'amount' => convertToFloat($request->input('amount', 0)),
            'bank_service_fee' => $this->normalizeBankServiceFee($request),
            'sayad_number' => preg_replace('/\D/', '', toEnglish((string) $request->input('sayad_number'))),
            'serial' => trim(toEnglish((string) $request->input('serial'))),
            'cheque_number' => trim(toEnglish((string) $request->input('cheque_number'))),
        ];

        foreach (['issue_date', 'due_date'] as $field) {
            if ($request->filled($field)) {
                $normalized[$field] = jalaliInputToGregorian($request->input($field), $field);
            }
        }

        $validated = Validator::make(array_replace($request->all(), $normalized), [
            'title' => ['nullable', 'string', 'min:2', 'max:255'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'bank_service_fee' => ['required', 'numeric', 'min:0'],
            'issue_date' => ['required', 'date'],
            'due_date' => ['required', 'date', 'after_or_equal:issue_date'],
            'serial' => ['nullable', 'string', 'max:50'],
            'cheque_number' => ['nullable', 'string', 'max:50'],
            'sayad_number' => [
                'required',
                'regex:/^\d{16}$/',
                Rule::unique('cheques', 'sayad_number')->where('fiscal_year_id', getActiveFiscalYear()),
            ],
            'bank_account_id' => [
                Rule::requiredIf($direction === ChequeType::PAYABLE),
                'nullable',
                Rule::exists('bank_accounts', 'id')->where('fiscal_year_id', getActiveFiscalYear()),
            ],
            'chequebook_id' => $direction === ChequeType::PAYABLE ? ['nullable', Rule::exists('chequebooks', 'id')->where('fiscal_year_id', getActiveFiscalYear())] : ['exclude'],
            'description' => ['nullable', 'string', 'max:1000'],
        ])->validate();

        $this->chequeService->register($request->user(), [
            ...$validated,
            'invoice_id' => $invoice->id,
            'direction' => $direction->value,
            'purpose' => ChequeType::SETTLEMENT->value,
            'customer_id' => $invoice->customer_id,
        ]);

        return redirect()->route('invoices.show', [$invoice->invoice_type->valueName(), $invoice])->with('success', __('Invoice payment cheque registered successfully.'));
    }

    private function normalizeBankServiceFee(Request $request): mixed
    {
        $fee = $request->input('bank_service_fee') ?? 0;
        if (is_string($fee)) {
            $fee = str_replace([',', '٬', '٫'], ['', '', '.'], trim(toEnglish($fee)));
            $fee = $fee === '' ? 0 : $fee;
        }

        return $fee;
    }

    public function destroy(Invoice $invoice, Payment $payment)
    {
        abort_unless($payment->invoice_id === $invoice->id, 404);

        $this->paymentService->deletePayment($payment);

        return redirect()->route('invoices.show', [$invoice->invoice_type->valueName(), $invoice])->with('success', __('Payment removed successfully.'));
    }

    public function changeStatus(Request $request, Payment $payment, string $action)
    {
        $invoice = $payment->invoice;
        abort_unless($invoice, 404);
        $redirect = fn () => $request->input('return_to') === 'payments'
            ? redirect()->route('payments.index')
            : redirect()->route('invoices.show', [$invoice->invoice_type->valueName(), $invoice]);

        if ($payment->cheque_id) {
            return $redirect()->with('error', __('A cheque payment document is managed through the cheque lifecycle.'));
        }

        if ($action === 'approve') {
            $decision = $this->paymentService->approvePayment($request->user(), $payment);
            if ($decision->hasErrors()) {
                return $redirect()->with('error', $decision->messages->pluck('text')->all());
            }

            return $redirect()->with('success', __('Payment approved successfully.'));
        }

        abort_unless(in_array($action, ['reject', 'unapprove'], true), 404);
        $this->paymentService->unapprovePayment($payment, expectedStatus: $action === 'reject'
            ? PaymentStatus::PENDING
            : PaymentStatus::APPROVED);

        return $redirect()->with('success', $action === 'reject'
            ? __('Payment rejected successfully.')
            : __('Payment approval cancelled successfully.'));
    }
}
