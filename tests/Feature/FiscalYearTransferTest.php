<?php

namespace Tests\Feature;

use App\Enums\AncillaryCostType;
use App\Enums\ChequeType;
use App\Enums\CustomerType;
use App\Enums\InvoicePaymentStatus;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\PaymentStatus;
use App\Enums\SubjectType;
use App\Models\AncillaryCost;
use App\Models\AncillaryCostItem;
use App\Models\Cheque;
use App\Models\Config;
use App\Models\Customer;
use App\Models\Document;
use App\Models\DocumentFile;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\MoadianHistory;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Service;
use App\Models\Subject;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseProductStock;
use App\Services\FiscalYearTransferService;
use App\Services\InvoiceService;
use App\Services\MoadianService;
use App\Services\PaymentService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Jooyeshgar\Moadian\Invoice as MoadianInvoice;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class FiscalYearTransferTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private FiscalYear $source;

    private FiscalYear $target;

    private int $sequence = 1000;

    private function nextNumber(): int
    {
        return ++$this->sequence;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->source = FiscalYear::factory()->create(['year' => 1402]);
        $this->target = FiscalYear::factory()->create(['year' => 1403]);
        $this->source->users()->syncWithoutDetaching($this->user);
        $this->target->users()->syncWithoutDetaching($this->user);

        $this->actingAs($this->user);
        $this->activate($this->source);

        $this->user->givePermissionTo(
            Permission::firstOrCreate(['name' => 'documents.transfer']),
            Permission::firstOrCreate(['name' => 'invoices.transfer'])
        );
    }

    private function activate(FiscalYear $fiscalYear): void
    {
        config(['active-fiscal-year-id' => $fiscalYear->id]);
    }

    private function makeSubject(FiscalYear $fiscalYear, string $code, string $name, ?Subject $parent = null): Subject
    {
        return Subject::create([
            'code' => $code,
            'name' => $name,
            'type' => SubjectType::BOTH,
            'fiscal_year_id' => $fiscalYear->id,
            'parent_id' => $parent?->id,
        ]);
    }

    private function makeCustomer(FiscalYear $fiscalYear, string $name): Customer
    {
        return Customer::create(['name' => $name, 'fiscal_year_id' => $fiscalYear->id, 'type' => CustomerType::INDIVIDUAL]);
    }

    private function makeProduct(FiscalYear $fiscalYear, string $name, string $code): Product
    {
        return Product::create([
            'code' => $code,
            'name' => $name,
            'quantity' => 0,
            'selling_price' => 0,
            'vat' => 0,
            'average_cost' => 0,
            'fiscal_year_id' => $fiscalYear->id,
        ]);
    }

    private function makeService(FiscalYear $fiscalYear, string $name, string $code): Service
    {
        return Service::create([
            'code' => $code,
            'name' => $name,
            'selling_price' => 0,
            'vat' => 0,
            'fiscal_year_id' => $fiscalYear->id,
        ]);
    }

    private function makeInvoice(FiscalYear $fiscalYear, array $attributes = []): Invoice
    {
        $invoice = new Invoice;
        $invoice->forceFill(array_merge([
            'number' => $this->nextNumber(),
            'date' => '2023-06-01',
            'invoice_type' => InvoiceType::BUY,
            'subtraction' => 0,
            'vat' => 0,
            'amount' => 0,
            'status' => InvoiceStatus::APPROVED,
            'title' => 'Invoice',
            'creator_id' => $this->user->id,
            'fiscal_year_id' => $fiscalYear->id,
        ], $attributes));

        $previous = config('active-fiscal-year-id');
        config(['active-fiscal-year-id' => $fiscalYear->id]);
        try {
            $invoice->save();
        } finally {
            config(['active-fiscal-year-id' => $previous]);
        }

        return $invoice;
    }

    private function addProductItem(Invoice $invoice, Product $product, float $qty = 2, float $unit = 50): InvoiceItem
    {
        return InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'itemable_type' => Product::class,
            'itemable_id' => $product->id,
            'quantity' => $qty,
            'unit_price' => $unit,
            'discount' => 0,
            'vat' => 0,
            'amount' => $qty * $unit,
        ]);
    }

    private function addServiceItem(Invoice $invoice, Service $service, float $unit = 100): InvoiceItem
    {
        return InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'itemable_type' => Service::class,
            'itemable_id' => $service->id,
            'quantity' => 1,
            'unit_price' => $unit,
            'discount' => 0,
            'vat' => 0,
            'amount' => $unit,
        ]);
    }

    private function makeDocument(FiscalYear $fiscalYear, array $lines, ?int $number = null, $documentable = null): Document
    {
        $document = Document::create([
            'number' => $number ?? (Document::withoutGlobalScopes()->max('number') ?? 0) + 1,
            'date' => '2023-06-01',
            'title' => 'Document',
            'creator_id' => $this->user->id,
            'fiscal_year_id' => $fiscalYear->id,
            'documentable_id' => $documentable?->id,
            'documentable_type' => $documentable ? $documentable::class : null,
        ]);

        foreach ($lines as [$subject, $value]) {
            Transaction::create([
                'document_id' => $document->id,
                'subject_id' => $subject->id,
                'user_id' => $this->user->id,
                'value' => $value,
                'desc' => 'line',
            ]);
        }

        return $document;
    }

    private function makeAncillaryCost(FiscalYear $fiscalYear, Invoice $invoice, Product $product, array $attributes = []): AncillaryCost
    {
        $ac = AncillaryCost::create(array_merge([
            'number' => $this->nextNumber(),
            'type' => AncillaryCostType::Shipping,
            'amount' => 500,
            'vat' => 0,
            'date' => '2023-06-01',
            'invoice_id' => $invoice->id,
            'customer_id' => $invoice->customer_id,
            'status' => InvoiceStatus::APPROVED,
            'fiscal_year_id' => $fiscalYear->id,
        ], $attributes));

        AncillaryCostItem::create([
            'ancillary_cost_id' => $ac->id,
            'product_id' => $product->id,
            'type' => AncillaryCostType::Shipping,
            'amount' => 500,
        ]);

        return $ac;
    }

    private function targetInvoices(): Collection
    {
        return Invoice::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->get();
    }

    private function targetAncillaryCosts(): Collection
    {
        return AncillaryCost::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->get();
    }

    public function test_transfers_a_plain_document_with_its_transactions_and_creates_subjects_in_target(): void
    {
        $cash = $this->makeSubject($this->source, '101', 'Cash');
        $bank = $this->makeSubject($this->source, '102', 'Bank');
        $document = $this->makeDocument($this->source, [[$cash, 1000], [$bank, -1000]]);
        $this->makeDocument($this->target, [], 24);

        $result = FiscalYearTransferService::transferDocument($document, $this->target->id, $this->user);

        $this->assertTrue($result['success']);

        $newDoc = Document::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->where('number', 25)->first();

        $this->assertNotNull($newDoc);
        $this->assertNotEquals($document->number, $newDoc->number);
        $this->assertNull($newDoc->documentable_type);
        $this->assertSame('Document', $newDoc->title);
        $this->assertSame($this->user->id, $newDoc->creator_id);

        $transactions = Transaction::where('document_id', $newDoc->id)->get();
        $this->assertCount(2, $transactions);
        $this->assertEqualsCanonicalizing([1000.0, -1000.0], $transactions->pluck('value')->map(fn ($v) => (float) $v)->all());

        foreach (['101', '102'] as $code) {
            $this->assertDatabaseHas('subjects', ['fiscal_year_id' => $this->target->id, 'code' => $code]);
        }

        $this->assertDatabaseHas('documents', ['id' => $document->id, 'fiscal_year_id' => $this->source->id]);
    }

    public function test_selected_unbalanced_entries_are_copied_unapproved_without_changing_source(): void
    {
        $cash = $this->makeSubject($this->source, '101', 'Cash');
        $bank = $this->makeSubject($this->source, '102', 'Bank');
        $document = $this->makeDocument($this->source, [[$cash, 100], [$bank, -100]]);
        $document->update(['approved_at' => now(), 'approver_id' => $this->user->id]);
        $original = $document->fresh()->getAttributes();
        $selected = $document->transactions()->first();

        $result = FiscalYearTransferService::transferDocument($document, $this->target->id, $this->user, [$selected->id]);

        $this->assertTrue($result['success']);
        $this->assertNull($result['document']->approved_at);
        $this->assertNull($result['document']->approver_id);
        $this->assertSame([100.0], $result['document']->transactions()->pluck('value')->map(fn ($value) => (float) $value)->all());
        $this->assertSame($original, $document->fresh()->getAttributes());
        $this->assertSame(2, $document->transactions()->count());
        $this->assertDatabaseMissing('subjects', ['fiscal_year_id' => $this->target->id, 'code' => '102']);
    }

    public function test_removing_selected_entries_revokes_approval_only_when_remaining_entries_are_unbalanced(): void
    {
        $cash = $this->makeSubject($this->source, '101', 'Cash');
        foreach ([false, true] as $balancedRemainder) {
            $document = $this->makeDocument($this->source, [[$cash, 100], [$cash, -100], [$cash, 50], [$cash, -50]]);
            $document->update(['approved_at' => now(), 'approver_id' => $this->user->id]);
            $ids = $document->transactions()->orderBy('id')->pluck('id');
            $selected = $ids->take($balancedRemainder ? 2 : 1)->all();

            $result = FiscalYearTransferService::transferDocument($document, $this->target->id, $this->user, $selected, true);

            $this->assertTrue($result['success']);
            $this->assertFalse($result['source_deleted']);
            $this->assertSame($ids->diff($selected)->values()->all(), $document->transactions()->orderBy('id')->pluck('id')->all());
            $this->assertSame($balancedRemainder, $document->fresh()->approved_at !== null);
            $this->assertNull($result['document']->approved_at);
        }
    }

    public function test_attachments_are_optional_independent_copies_and_all_entry_removal_deletes_source(): void
    {
        Storage::fake('public');
        $cash = $this->makeSubject($this->source, '101', 'Cash');
        foreach ([false, true] as $copyAttachments) {
            $document = $this->makeDocument($this->source, [[$cash, 100], [$cash, -100]]);
            $path = 'documents/'.$document->id.'/receipt.pdf';
            Storage::disk('public')->put($path, 'receipt contents');
            $file = DocumentFile::create(['document_id' => $document->id, 'user_id' => $this->user->id, 'title' => 'Receipt', 'name' => 'receipt.pdf', 'path' => 'storage/'.$path]);

            $result = FiscalYearTransferService::transferDocument($document, $this->target->id, $this->user, $document->transactions()->pluck('id')->all(), true, $copyAttachments);

            $this->assertTrue($result['source_deleted']);
            $this->assertDatabaseMissing('documents', ['id' => $document->id]);
            $this->assertDatabaseMissing('transactions', ['document_id' => $document->id]);
            $this->assertDatabaseMissing('document_files', ['id' => $file->id]);
            Storage::disk('public')->assertMissing($path);
            $copies = $result['document']->documentFiles;
            $this->assertCount($copyAttachments ? 1 : 0, $copies);
            if ($copyAttachments) {
                $this->assertNotSame($path, $copies->first()->path);
                $this->assertSame('Receipt', $copies->first()->title);
                $this->assertSame('receipt.pdf', $copies->first()->name);
                $this->assertSame('receipt contents', Storage::disk('public')->get($copies->first()->path));
            }
        }
    }

    public function test_attachment_copy_keeps_source_files_and_rolls_back_on_copy_failure(): void
    {
        Storage::fake('public');
        $cash = $this->makeSubject($this->source, '101', 'Cash');
        $document = $this->makeDocument($this->source, [[$cash, 100]]);
        $path = 'documents/'.$document->id.'/receipt.pdf';
        Storage::disk('public')->put($path, 'receipt contents');
        DocumentFile::create(['document_id' => $document->id, 'title' => 'Receipt', 'name' => 'receipt.pdf', 'path' => $path]);
        $ids = $document->transactions()->pluck('id')->all();
        $result = FiscalYearTransferService::transferDocument($document, $this->target->id, $this->user, $ids, transferAttachments: true);
        Storage::disk('public')->assertExists($path);
        $this->assertSame(1, $document->documentFiles()->count());
        $this->assertSame(1, $result['document']->documentFiles()->count());

        DocumentFile::create(['document_id' => $document->id, 'title' => 'Missing', 'name' => 'missing.pdf', 'path' => 'missing.pdf']);
        $filesBefore = Storage::disk('public')->allFiles();
        try {
            FiscalYearTransferService::transferDocument($document, $this->target->id, $this->user, $ids, true, true);
            $this->fail('Missing attachments must fail the transfer.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('transfer_attachments', $exception->errors());
        }
        $this->assertEqualsCanonicalizing($filesBefore, Storage::disk('public')->allFiles());
        $this->assertSame(1, Document::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->count());
        $this->assertDatabaseHas('documents', ['id' => $document->id]);
        $this->assertSame(1, $document->transactions()->count());
    }

    public function test_endpoint_transfers_all_entries_when_selection_is_absent_or_empty(): void
    {
        $cash = $this->makeSubject($this->source, '101', 'Cash');
        foreach ([[], ['transaction_ids' => []], ['transaction_ids' => null]] as $selection) {
            $document = $this->makeDocument($this->source, [[$cash, 100], [$cash, -100]]);
            $this->post(route('documents.transfer', $document), ['target_fiscal_year_id' => $this->target->id] + $selection)
                ->assertRedirect(route('documents.show', $document))->assertSessionHas('success');
            $transferred = Document::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->latest('id')->firstOrFail();
            $this->assertEqualsCanonicalizing([100, -100], $transferred->transactions()->pluck('value')->all());
            $this->assertNull($transferred->approved_at);
            $this->assertSame(2, $document->transactions()->count());
        }
    }

    public function test_endpoint_transfers_only_selected_entries_and_rejects_foreign_entries(): void
    {
        $cash = $this->makeSubject($this->source, '101', 'Cash');
        $document = $this->makeDocument($this->source, [[$cash, 100], [$cash, -100]]);
        $other = $this->makeDocument($this->source, [[$cash, 50]]);
        $base = ['target_fiscal_year_id' => $this->target->id];
        $this->post(route('documents.transfer', $document), $base + ['transaction_ids' => $other->transactions()->pluck('id')->all()])
            ->assertSessionHasErrors('transaction_ids.0');
        $this->assertSame(0, Document::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->count());
        $this->post(route('documents.transfer', $document), $base + ['transaction_ids' => [$document->transactions()->first()->id]])
            ->assertSessionHas('success');
        $transferred = Document::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->firstOrFail();
        $this->assertEquals([100], $transferred->transactions()->pluck('value')->all());
    }

    public function test_endpoint_redirects_to_list_after_removing_all_source_entries(): void
    {
        $cash = $this->makeSubject($this->source, '101', 'Cash');
        $document = $this->makeDocument($this->source, [[$cash, 100]]);
        $this->post(route('documents.transfer', $document), [
            'target_fiscal_year_id' => $this->target->id,
            'remove_from_source' => '1',
        ])->assertRedirect(route('documents.index'))->assertSessionHas('success');
        $this->assertDatabaseMissing('documents', ['id' => $document->id]);
    }

    public function test_document_page_shows_row_selection_options_and_financial_warning(): void
    {
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'documents.show']));
        $cash = $this->makeSubject($this->source, '101', 'Cash');
        $document = $this->makeDocument($this->source, [[$cash, 100]]);
        $description = str_repeat('Long entry description ', 10);
        $document->transactions()->first()->update(['desc' => $description]);
        $response = $this->get(route('documents.show', $document))->assertOk()
            ->assertSee('name="transaction_ids[]"', false)
            ->assertSee('name="remove_from_source"', false)
            ->assertSee('name="transfer_attachments"', false)
            ->assertDontSee('select-all-transactions', false)
            ->assertDontSee('name="confirmed"', false)
            ->assertSee(__('You can transfer selected transactions instead of the whole document.'))
            ->assertSee(__('Transferring entries can affect financial reports. Confirm that you reviewed the selected entries before continuing.'));

        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $xpath = new \DOMXPath($dom);
        $descriptionCell = $xpath->query('//td[@title]')->item(0);
        $this->assertSame($description, $descriptionCell->getAttribute('title'));
        $this->assertSame(Str::limit($description, 50), $descriptionCell->textContent);
        $heading = $xpath->query('//h2[a[@data-user-guide-link]]')->item(0);
        $this->assertStringStartsWith(__('Document').' #', trim($heading->textContent));
        $this->assertSame('a', $heading->lastElementChild->tagName);
        foreach ($xpath->query('//div[contains(@class, "card-header")]//span[contains(@class, "badge")]') as $badge) {
            $this->assertStringContainsString('badge-sm md:badge-md lg:badge-lg', $badge->getAttribute('class'));
        }
    }

    public function test_endpoint_rejects_duplicate_entries_without_writing(): void
    {
        $cash = $this->makeSubject($this->source, '101', 'Cash');
        $document = $this->makeDocument($this->source, [[$cash, 100]]);
        $id = $document->transactions()->first()->id;
        $this->post(route('documents.transfer', $document), [
            'target_fiscal_year_id' => $this->target->id, 'transaction_ids' => [$id, $id],
        ])->assertSessionHasErrors('transaction_ids.0');
        $this->assertSame(0, Document::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->count());
    }

    public function test_endpoint_keeps_open_year_and_permission_requirements_for_selected_entry_transfer(): void
    {
        $cash = $this->makeSubject($this->source, '101', 'Cash');
        $document = $this->makeDocument($this->source, [[$cash, 100]]);
        $payload = ['target_fiscal_year_id' => $this->target->id, 'transaction_ids' => $document->transactions()->pluck('id')->all()];
        foreach ([$this->source, $this->target] as $year) {
            $year->update(['closed_at' => now()]);
            $this->post(route('documents.transfer', $document), $payload)->assertSessionHasErrors('fiscal_year');
            $year->update(['closed_at' => null]);
        }
        $this->user->revokePermissionTo('documents.transfer');
        $this->post(route('documents.transfer', $document), $payload)->assertForbidden();
        $this->assertSame(0, Document::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->count());
        $this->assertSame(1, $document->transactions()->count());
    }

    public function test_service_rejects_empty_or_foreign_entry_selections(): void
    {
        $cash = $this->makeSubject($this->source, '101', 'Cash');
        $document = $this->makeDocument($this->source, [[$cash, 100]]);
        $other = $this->makeDocument($this->source, [[$cash, -100]]);
        foreach ([[], $other->transactions()->pluck('id')->all()] as $selection) {
            try {
                FiscalYearTransferService::transferDocument($document, $this->target->id, $this->user, $selection, true);
                $this->fail('Invalid selection must be rejected.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('transaction_ids', $exception->errors());
            }
        }
        $this->assertSame(0, Document::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->count());
        $this->assertSame(1, $document->transactions()->count());
    }

    public function test_document_transfer_recreates_the_full_subject_ancestor_chain(): void
    {
        $root = $this->makeSubject($this->source, '1', 'Assets');
        $mid = $this->makeSubject($this->source, '101', 'Current assets', $root);
        $leaf = $this->makeSubject($this->source, '101001', 'Cash', $mid);
        $document = $this->makeDocument($this->source, [[$leaf, 250]]);

        $result = FiscalYearTransferService::transferDocument($document, $this->target->id, $this->user);
        $this->assertTrue($result['success']);

        $targetRoot = Subject::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->where('code', '1')->first();
        $targetMid = Subject::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->where('code', '101')->first();
        $targetLeaf = Subject::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->where('code', '101001')->first();

        $this->assertNotNull($targetRoot);
        $this->assertNotNull($targetMid);
        $this->assertNotNull($targetLeaf);
        $this->assertNull($targetRoot->parent_id);
        $this->assertSame($targetRoot->id, $targetMid->parent_id);
        $this->assertSame($targetMid->id, $targetLeaf->parent_id);
    }

    public function test_document_transfer_reuses_existing_subjects_in_target_by_code(): void
    {
        $cash = $this->makeSubject($this->source, '101', 'Cash');
        $document = $this->makeDocument($this->source, [[$cash, 500]]);

        $existing = $this->makeSubject($this->target, '101', 'Existing cash');

        $result = FiscalYearTransferService::transferDocument($document, $this->target->id, $this->user);
        $this->assertTrue($result['success']);

        $matches = Subject::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->where('code', '101')->get();
        $this->assertCount(1, $matches, 'existing target subject should be reused, not duplicated');

        $newDoc = Document::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->first();
        $this->assertSame($existing->id, Transaction::where('document_id', $newDoc->id)->first()->subject_id);
    }

    public function test_transfers_an_invoice_with_items_and_document_into_target_year(): void
    {
        $customer = $this->makeCustomer($this->source, 'ACME');
        $customer->update([
            'personal_code' => 'source-personal',
            'ecnmcs_code' => 'source-economic',
            'postal_code' => 'source-postal',
        ]);
        $product = $this->makeProduct($this->source, 'Widget', 'P1');
        $subject = $this->makeSubject($this->source, '201', 'Purchases');
        [$sourceWarehouse, $targetWarehouse] = $this->makeTransferWarehouses();

        $invoice = $this->makeInvoice($this->source, ['customer_id' => $customer->id, 'warehouse_id' => $sourceWarehouse->id, 'amount' => 100]);
        $this->addProductItem($invoice, $product);
        $document = $this->makeDocument($this->source, [[$subject, 100]], documentable: $invoice);
        $invoice->document_id = $document->id;
        $invoice->save();

        $targetCustomer = $this->makeCustomer($this->target, 'ACME');
        $targetCustomer->update([
            'personal_code' => 'target-personal',
            'ecnmcs_code' => 'target-economic',
            'postal_code' => 'target-postal',
        ]);
        $this->setTransferCustomerSubject($targetCustomer);
        $targetProduct = $this->makeProduct($this->target, 'Widget', 'P1');
        $inventorySubject = $this->makeSubject($this->target, 'target-inventory', 'Target inventory');
        $targetProduct->update(['inventory_subject_id' => $inventorySubject->id]);

        $result = FiscalYearTransferService::transferInvoice($invoice, $this->target->id, $this->user);

        $this->assertTrue($result['success'], json_encode($result));

        $targetInvoices = $this->targetInvoices();
        $this->assertCount(1, $targetInvoices);

        $newInvoice = $targetInvoices->first();
        $this->assertSame($this->target->id, (int) $newInvoice->fiscal_year_id);
        $this->assertSame(1, (int) $newInvoice->number);
        $this->assertNotEquals($invoice->number, $newInvoice->number);
        $this->assertSame(InvoiceType::BUY, $newInvoice->invoice_type);
        $this->assertSame($targetCustomer->id, $newInvoice->customer_id);
        $this->assertSame('target-personal', $targetCustomer->fresh()->personal_code);
        $this->assertSame('target-economic', $targetCustomer->fresh()->ecnmcs_code);
        $this->assertSame('target-postal', $targetCustomer->fresh()->postal_code);

        $newItem = InvoiceItem::where('invoice_id', $newInvoice->id)->first();
        $this->assertNotNull($newItem);
        $this->assertSame($targetProduct->id, $newItem->itemable_id);
        $this->assertSame(Product::class, $newItem->itemable_type);

        $newDoc = Document::withoutGlobalScopes()->find($newInvoice->document_id);
        $this->assertNotNull($newDoc);
        $this->assertSame($this->target->id, (int) $newDoc->fiscal_year_id);
        $this->assertSame(Invoice::class, $newDoc->documentable_type);
        $this->assertSame($newInvoice->id, $newDoc->documentable_id);
        $this->assertSame(InvoiceStatus::APPROVED, $newInvoice->status);
        $this->assertEquals(-100, $newDoc->transactions()->where('subject_id', $inventorySubject->id)->sole()->value);
        $this->assertEquals(0, $newDoc->transactions()->sum('value'));
        $this->assertEquals(2, $targetProduct->warehouseStocks()->where('warehouse_id', $targetWarehouse->id)->sole()->quantity);

        $this->assertSame($this->source->id, (int) $invoice->fresh()->fiscal_year_id);
    }

    public function test_transferred_invoice_serializes_existing_customer_empty_strings(): void
    {
        $this->assertTransferredCustomerIdentifiers(true, ['', '', ''], [null, null, null], 2);
    }

    public function test_transferred_invoice_serializes_existing_customer_null_identifiers(): void
    {
        $this->assertTransferredCustomerIdentifiers(true, [null, null, null], [null, null, null], 2);
    }

    public function test_transferred_invoice_serializes_existing_customer_whitespace_identifiers(): void
    {
        $this->assertTransferredCustomerIdentifiers(true, [" \t", '  ', "\n"], [null, null, null], 2);
    }

    public function test_transferred_invoice_serializes_existing_customer_leading_zeros(): void
    {
        $this->assertTransferredCustomerIdentifiers(true, ['0012345678', '00123456789012', '0012345678'], ['0012345678', '00123456789012', '0012345678'], 1);
    }

    public function test_transferred_invoice_serializes_existing_customer_mixed_identifiers(): void
    {
        $this->assertTransferredCustomerIdentifiers(true, ['0012345678', '', '0012345678'], ['0012345678', null, '0012345678'], 2);
    }

    public function test_transferred_invoice_serializes_created_customer_empty_strings(): void
    {
        $this->assertTransferredCustomerIdentifiers(false, ['', '', ''], [null, null, null], 2);
    }

    public function test_transferred_invoice_serializes_created_customer_null_identifiers(): void
    {
        $this->assertTransferredCustomerIdentifiers(false, [null, null, null], [null, null, null], 2);
    }

    public function test_transferred_invoice_serializes_created_customer_whitespace_identifiers(): void
    {
        $this->assertTransferredCustomerIdentifiers(false, [" \t", '  ', "\n"], [null, null, null], 2);
    }

    public function test_transferred_invoice_serializes_created_customer_leading_zeros(): void
    {
        $this->assertTransferredCustomerIdentifiers(false, ['0012345678', '00123456789012', '0012345678'], ['0012345678', '00123456789012', '0012345678'], 1);
    }

    public function test_transferred_invoice_serializes_created_customer_mixed_identifiers(): void
    {
        $this->assertTransferredCustomerIdentifiers(false, ['0012345678', '', '0012345678'], ['0012345678', null, '0012345678'], 2);
    }

    private function assertTransferredCustomerIdentifiers(
        bool $existingCustomer,
        array $identifiers,
        array $expected,
        int $invoiceType,
    ): void {
        $fields = ['personal_code', 'ecnmcs_code', 'postal_code'];
        $customer = $this->makeCustomer($this->source, 'ACME');
        $customer->update(array_combine($fields, $existingCustomer ? ['source-id', 'source-economic', 'source-postal'] : $identifiers) + ['type' => CustomerType::INDIVIDUAL]);
        $invoice = $this->makeInvoice($this->source, ['customer_id' => $customer->id, 'invoice_type' => InvoiceType::SELL]);

        if ($existingCustomer) {
            $targetCustomer = $this->makeCustomer($this->target, 'ACME');
            $targetCustomer->update(array_combine($fields, $identifiers) + ['type' => CustomerType::INDIVIDUAL]);
        }

        $result = FiscalYearTransferService::transferInvoice($invoice, $this->target->id, $this->user, ! $existingCustomer);
        $this->assertTrue($result['success'], json_encode($result));
        $this->activate($this->target);
        $transferred = $this->targetInvoices()->sole();
        $this->assertNotEquals($customer->id, $transferred->customer_id);
        if ($existingCustomer) {
            $this->assertSame($targetCustomer->id, $transferred->customer_id);
        }
        foreach ($fields as $index => $field) {
            $this->assertSame($identifiers[$index], $transferred->customer->$field);
        }

        $payload = $this->buildMoadianPayload($transferred);
        $header = json_decode(json_encode($payload->toArray(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR)['header'];
        $this->assertSame($expected, [$header['bid'], $header['tinb'], $header['bpc']]);
        $this->assertSame($invoiceType, $header['inty']);

        foreach ($fields as $index => $field) {
            $this->assertSame($identifiers[$index], $transferred->customer->fresh()->$field);
        }
    }

    private function buildMoadianPayload(Invoice $invoice): MoadianInvoice
    {
        $service = app(MoadianService::class);
        $reflection = new \ReflectionClass($service);
        $username = $reflection->getProperty('moadian_username');
        $username->setValue($service, 'ABC123');
        $taxId = $reflection->getProperty('taxID');
        $taxId->setValue($service, '12345678901234');
        $method = $reflection->getMethod('moadianData');
        $method->invoke($service, $invoice);

        return $service->moadianInvoice;
    }

    public function test_legal_entity_still_requires_an_economic_code_before_moadian_submission(): void
    {
        $customer = $this->makeCustomer($this->source, 'ACME');
        $customer->update(['type' => CustomerType::LEGAL_ENTITY, 'ecnmcs_code' => '  ']);
        $invoice = $this->makeInvoice($this->source, ['customer_id' => $customer->id, 'invoice_type' => InvoiceType::SELL]);

        try {
            app(MoadianService::class)->validateSendMoadian($invoice);
            $this->fail('Legal entities must supply an economic code.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('ecnmcs_code', $exception->errors());
        }
    }

    public function test_invoice_transfer_uses_the_next_target_number_for_the_same_invoice_type(): void
    {
        $customer = $this->makeCustomer($this->source, 'ACME');
        $product = $this->makeProduct($this->source, 'Widget', 'P1');
        $invoice = $this->makeInvoice($this->source, ['customer_id' => $customer->id, 'invoice_type' => InvoiceType::BUY, 'amount' => 100]);
        $this->addProductItem($invoice, $product);

        $targetCustomer = $this->makeCustomer($this->target, 'ACME');
        $this->makeProduct($this->target, 'Widget', 'P1');
        $this->makeInvoice($this->target, ['customer_id' => $targetCustomer->id, 'invoice_type' => InvoiceType::BUY, 'number' => 37]);
        $this->makeInvoice($this->target, ['customer_id' => $targetCustomer->id, 'invoice_type' => InvoiceType::SELL, 'number' => 99]);

        $result = FiscalYearTransferService::transferInvoice($invoice, $this->target->id, $this->user);

        $this->assertTrue($result['success'], json_encode($result));

        $newInvoice = Invoice::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->where('invoice_type', InvoiceType::BUY)->where('number', 38)->first();

        $this->assertNotNull($newInvoice);
        $this->assertNotEquals($invoice->number, $newInvoice->number);
    }

    public function test_invoice_transfer_remaps_service_items(): void
    {
        $customer = $this->makeCustomer($this->source, 'ACME');
        $service = $this->makeService($this->source, 'Consulting', 'S1');
        $invoice = $this->makeInvoice($this->source, ['customer_id' => $customer->id, 'invoice_type' => InvoiceType::SELL, 'amount' => 100]);
        $this->addServiceItem($invoice, $service);

        $this->makeCustomer($this->target, 'ACME');
        $targetService = $this->makeService($this->target, 'Consulting', 'S9');

        $result = FiscalYearTransferService::transferInvoice($invoice, $this->target->id, $this->user);
        $this->assertTrue($result['success'], json_encode($result));

        $newInvoice = $this->targetInvoices()->first();
        $newItem = InvoiceItem::where('invoice_id', $newInvoice->id)->first();
        $this->assertSame(Service::class, $newItem->itemable_type);
        $this->assertSame($targetService->id, $newItem->itemable_id);
    }

    #[DataProvider('settlementPayments')]
    public function test_invoice_transfer_posts_payments_and_derives_destination_status(int $amount, InvoicePaymentStatus $status): void
    {
        [$invoice] = $this->makeSaleForTransfer();
        $this->recordTransferPayment($invoice, $amount, fee: 2);
        Payment::create([
            'invoice_id' => $invoice->id, 'date' => $invoice->date,
            'amount' => 10, 'creator_id' => $this->user->id,
        ]);

        $result = FiscalYearTransferService::transferInvoice($invoice->fresh(), $this->target->id, $this->user);

        $this->assertTrue($result['success'], json_encode($result));
        $this->assertEmpty($result['warnings']);
        $this->activate($this->target);
        $copy = Invoice::sole();
        $this->assertSame(InvoiceStatus::APPROVED, $copy->fresh()->status);
        $this->assertSame($status, app(PaymentService::class)->settlementStatus($copy));
        $this->assertEquals($amount, app(PaymentService::class)->paidAmount($copy));
        $this->assertEquals(10, $copy->payments()->whereNull('document_id')->sole()->amount);
        $payment = $copy->payments()->whereNotNull('document_id')->sole();
        $this->assertEquals(2, $payment->bank_service_fee);
        $this->assertNotNull($payment->document->approved_at);
        $this->assertEquals(0, $payment->document->transactions()->sum('value'));
        $this->assertEquals(1, $payment->document->transactions()->where('subject_id', $copy->customer->subject->id)->count());
        $this->assertSame('Cash account', $payment->settlementSubject()->name);
        $targetConfig = Config::where('key', 'bank_service_fee')->sole();
        $this->assertSame('Bank fees', Subject::findOrFail($targetConfig->value)->name);
    }

    public function test_invoice_transfer_posts_each_installment_of_an_approved_overpaid_invoice(): void
    {
        [$invoice] = $this->makeSaleForTransfer();
        $this->recordTransferPayment($invoice, 60);
        $paymentService = app(PaymentService::class);
        $firstPayment = $invoice->payments()->sole();
        $decision = $paymentService->createPayment($this->user, $invoice, [
            'amount' => 40,
            'subject_id' => $firstPayment->settlement_subject_id,
            'date' => $firstPayment->date->toDateString(),
        ]);
        $this->assertFalse($decision->hasErrors(), $decision->toText());
        $secondPayment = $invoice->payments()->latest('id')->firstOrFail();
        $decision = $paymentService->approvePayment($this->user, $secondPayment);
        $this->assertFalse($decision->hasErrors(), $decision->toText());
        $sourceDocumentIds = $invoice->payments()->orderBy('id')->pluck('document_id')->all();

        $invoice->update(['amount' => 50]);
        $invoice->items()->update(['unit_price' => 25, 'amount' => 50]);

        $result = FiscalYearTransferService::transferInvoice($invoice->fresh(), $this->target->id, $this->user);

        $this->assertTrue($result['success'], json_encode($result));
        $this->assertSame([], $result['warnings']);
        $this->assertSame($sourceDocumentIds, $invoice->payments()->orderBy('id')->pluck('document_id')->all());

        $this->activate($this->target);
        $copy = Invoice::sole();
        $this->assertSame(InvoiceStatus::APPROVED, $copy->status);
        $this->assertEquals(50, $copy->amount);
        $this->assertSame(100.0, $paymentService->paidAmount($copy));
        $this->assertSame(InvoicePaymentStatus::OVERPAID, $paymentService->settlementStatus($copy));

        $payments = $copy->payments()->with('document')->orderBy('id')->get();
        $this->assertSame([60.0, 40.0], $payments->map(fn (Payment $payment) => (float) $payment->amount)->all());
        $this->assertCount(2, $payments->pluck('document_id')->unique());
        foreach ($payments as $payment) {
            $this->assertSame(PaymentStatus::APPROVED, $payment->status);
            $this->assertNotContains($payment->document_id, $sourceDocumentIds);
            $this->assertNotNull($payment->document?->approved_at);
            $this->assertEquals(0, $payment->document->transactions()->sum('value'));
        }
    }

    public function test_invoice_transfer_warns_when_an_unapproved_invoice_has_a_posted_payment(): void
    {
        [$invoice] = $this->makeSaleForTransfer();
        $this->recordTransferPayment($invoice, 60);
        app(InvoiceService::class)->changeInvoiceStatus($invoice, 'unapproved');
        $payment = $invoice->payments()->sole();
        $this->assertSame(InvoiceStatus::UNAPPROVED, $invoice->fresh()->status);
        $this->assertNotNull($payment->document_id);

        $result = FiscalYearTransferService::transferInvoice($invoice->fresh(), $this->target->id, $this->user);

        $this->assertTrue($result['success'], json_encode($result));
        $this->assertSame([__('Payment #:number was transferred without an accounting document. :reason', [
            'number' => $payment->id,
            'reason' => __('The invoice must be approved before recording a payment.'),
        ])], $result['warnings']);
        $this->assertSame(PaymentStatus::APPROVED, $payment->fresh()->status);
        $this->assertSame($payment->document_id, $payment->fresh()->document_id);

        $this->activate($this->target);
        $copy = Invoice::sole();
        $this->assertSame(InvoiceStatus::UNAPPROVED, $copy->status);
        $copiedPayment = $copy->payments()->sole();
        $this->assertEquals($payment->amount, $copiedPayment->amount);
        $this->assertSame(PaymentStatus::UNAPPROVED, $copiedPayment->status);
        $this->assertNull($copiedPayment->document_id);
    }

    public function test_invoice_transfer_rejects_a_duplicate_without_creating_more_invoices_payments_or_documents(): void
    {
        [$invoice] = $this->makeSaleForTransfer();
        $this->recordTransferPayment($invoice, 40);

        $firstResult = FiscalYearTransferService::transferInvoice($invoice->fresh(), $this->target->id, $this->user);

        $this->assertTrue($firstResult['success'], json_encode($firstResult));
        $targetInvoice = Invoice::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->sole();
        $targetPayment = Payment::withoutGlobalScopes()->where('invoice_id', $targetInvoice->id)->sole();
        $this->assertNotNull($targetPayment->document_id);

        $sourceNumber = $invoice->fresh()->number;
        $invoiceCount = Invoice::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->count();
        $paymentCount = Payment::withoutGlobalScopes()->where('invoice_id', $targetInvoice->id)->count();
        $documentCount = Document::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->count();

        $duplicateResult = FiscalYearTransferService::transferInvoice($invoice->fresh(), $this->target->id, $this->user);

        $this->assertFalse($duplicateResult['success']);
        $this->assertContains(__('Invoice #:number has already been transferred to the target fiscal year.', ['number' => $sourceNumber]), $duplicateResult['errors']);
        $this->assertSame($invoiceCount, Invoice::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->count());
        $this->assertSame($paymentCount, Payment::withoutGlobalScopes()->where('invoice_id', $targetInvoice->id)->count());
        $this->assertSame($documentCount, Document::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->count());
    }

    public function test_invoice_transfer_blocks_retry_of_a_renumbered_legacy_copy_with_a_payment(): void
    {
        [$invoice] = $this->makeSaleForTransfer();
        $this->recordTransferPayment($invoice, 40);
        $firstResult = FiscalYearTransferService::transferInvoice($invoice->fresh(), $this->target->id, $this->user);
        $this->assertTrue($firstResult['success'], json_encode($firstResult));

        $targetInvoice = Invoice::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->sole();
        $this->assertNotEquals($invoice->number, $targetInvoice->number);
        $targetInvoice->forceFill(['transferred_from_invoice_id' => null])->saveQuietly();
        $payment = Payment::withoutGlobalScopes()->where('invoice_id', $targetInvoice->id)->sole();
        $this->assertNotNull($payment->document_id);
        $documentCount = Document::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->count();

        $response = $this->post(route('invoices.transfer', $invoice), ['target_fiscal_year_id' => $this->target->id]);

        $expectedError = __('Invoice #:source may already exist as invoice #:target in the target fiscal year. Compare the invoices and their payments before retrying.', [
            'source' => $invoice->fresh()->number,
            'target' => $targetInvoice->number,
        ]);
        $response->assertRedirect(route('invoices.show', $invoice))
            ->assertSessionHas('errors', fn ($errors) => $errors->all() === [$expectedError]);
        $this->assertSame(1, Invoice::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->count());
        $this->assertSame($payment->id, Payment::withoutGlobalScopes()->where('invoice_id', $targetInvoice->id)->sole()->id);
        $this->assertSame($documentCount, Document::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->count());
    }

    public function test_invoice_transfer_allows_a_same_number_invoice_with_different_amount_in_target(): void
    {
        [$invoice] = $this->makeSaleForTransfer();
        $targetCustomer = Customer::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->sole();
        $this->makeInvoice($this->target, [
            'number' => $invoice->number,
            'date' => $invoice->date,
            'invoice_type' => $invoice->invoice_type,
            'customer_id' => $targetCustomer->id,
            'amount' => 999,
        ]);

        $result = FiscalYearTransferService::transferInvoice($invoice, $this->target->id, $this->user);

        $this->assertTrue($result['success'], json_encode($result));
        $this->assertSame(2, Invoice::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->count());
    }

    public function test_sent_invoice_transfer_recognizes_a_legacy_copy_by_tax_id(): void
    {
        [$invoice] = $this->makeSentSaleForTransfer();
        $existing = $this->makeInvoice($this->target, [
            'number' => $invoice->number,
            'invoice_type' => $invoice->invoice_type,
            'taxID' => $invoice->taxID,
        ]);

        $result = FiscalYearTransferService::transferInvoice($invoice, $this->target->id, $this->user);

        $this->assertFalse($result['success']);
        $this->assertSame([__('Invoice #:number has already been transferred to the target fiscal year.', ['number' => $invoice->number])], $result['errors']);
        $this->assertSame([$existing->id], $this->targetInvoices()->modelKeys());
    }

    public function test_sent_invoice_transfer_allows_a_matching_invoice_with_a_different_tax_id(): void
    {
        [$invoice] = $this->makeSentSaleForTransfer();
        $targetCustomer = Customer::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->sole();
        $this->makeInvoice($this->target, [
            'number' => 1,
            'date' => $invoice->date,
            'invoice_type' => $invoice->invoice_type,
            'customer_id' => $targetCustomer->id,
            'amount' => $invoice->amount,
            'taxID' => 'different-tax-id',
        ]);

        $result = FiscalYearTransferService::transferInvoice($invoice, $this->target->id, $this->user);

        $this->assertTrue($result['success'], json_encode($result));
        $this->assertCount(2, $this->targetInvoices());
    }

    public function test_return_transfer_does_not_create_another_copy_of_a_renumbered_legacy_original(): void
    {
        [$original] = $this->makeSaleForTransfer();
        $result = FiscalYearTransferService::transferInvoice($original, $this->target->id, $this->user);
        $this->assertTrue($result['success'], json_encode($result));
        $targetOriginal = $this->targetInvoices()->sole();
        $this->assertNotEquals($original->number, $targetOriginal->number);
        $targetOriginal->forceFill(['transferred_from_invoice_id' => null])->saveQuietly();
        $return = $this->makeReturnForTransfer($original, '2023-06-02');

        $result = FiscalYearTransferService::transferInvoice($return, $this->target->id, $this->user);

        $this->assertFalse($result['success']);
        $this->assertSame([__('Invoice #:source may already exist as invoice #:target in the target fiscal year. Compare the invoices and their payments before retrying.', [
            'source' => $original->fresh()->number,
            'target' => $targetOriginal->number,
        ])], $result['errors']);
        $this->assertSame([$targetOriginal->id], $this->targetInvoices()->modelKeys());
    }

    private function recordTransferPayment(Invoice $invoice, int $amount, int $fee = 0): void
    {
        $this->setTransferCustomerSubject($invoice->customer);
        $cashRoot = $this->makeSubject($this->source, '100', 'Cash');
        $cash = $this->makeSubject($this->source, '100001', 'Cash account', $cashRoot);
        if ($fee) {
            $feeSubject = $this->makeSubject($this->source, '600001', 'Bank fees');
            Config::create(['key' => 'bank_service_fee', 'value' => (string) $feeSubject->id, 'fiscal_year_id' => $this->source->id, 'type' => 3, 'category' => 1]);
            config(['amir.bank_service_fee' => $feeSubject->id]);
        }

        $decision = app(PaymentService::class)->createPayment($this->user, $invoice, [
            'amount' => $amount, 'subject_id' => $cash->id, 'bank_service_fee' => $fee,
        ]);
        $this->assertFalse($decision->hasErrors(), $decision->toText());
        $this->assertFalse(app(PaymentService::class)->approvePayment($this->user, $invoice->payments()->latest('id')->firstOrFail())->hasErrors());
    }

    public function test_invoice_transfer_can_create_missing_dependencies_and_recreate_their_subject_trees(): void
    {
        $root = $this->makeSubject($this->source, '700', 'Source root');
        $customerSubject = $this->makeSubject($this->source, '700001', 'ACME', $root);
        $customer = $this->makeCustomer($this->source, 'ACME');
        $customer->update(['type' => CustomerType::INDIVIDUAL]);
        $customer->update([
            'personal_code' => 'source-personal',
            'ecnmcs_code' => 'source-economic',
            'postal_code' => 'source-postal',
        ]);
        $customer->subject_id = $customerSubject->id;
        $customer->saveQuietly();
        $customerSubject->subjectable()->associate($customer);
        $customerSubject->save();

        $product = $this->makeProduct($this->source, 'Widget', 'P1');
        $productSubject = $this->makeSubject($this->source, '800001', 'Widget');
        $product->inventory_subject_id = $productSubject->id;
        $product->save();
        $productSubject->subjectable()->associate($product);
        $productSubject->save();

        $service = $this->makeService($this->source, 'Consulting', 'S1');
        $serviceSubject = $this->makeSubject($this->source, '900001', 'Consulting');
        $service->subject_id = $serviceSubject->id;
        $service->save();
        $serviceSubject->subjectable()->associate($service);
        $serviceSubject->save();

        $invoice = $this->makeInvoice($this->source, ['customer_id' => $customer->id, 'amount' => 100]);
        $this->addProductItem($invoice, $product);
        $this->addServiceItem($invoice, $service);

        $result = FiscalYearTransferService::transferInvoice($invoice, $this->target->id, $this->user, true);

        $this->assertTrue($result['success'], json_encode($result));
        $targetCustomer = Customer::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->where('name', 'ACME')->first();
        $targetProduct = Product::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->where('name', 'Widget')->first();
        $targetService = Service::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->where('name', 'Consulting')->first();
        $this->assertNotNull($targetCustomer);
        $this->assertSame('source-personal', $targetCustomer->personal_code);
        $this->assertSame('source-economic', $targetCustomer->ecnmcs_code);
        $this->assertSame('source-postal', $targetCustomer->postal_code);
        $this->assertNotNull($targetProduct);
        $this->assertNotNull($targetService);
        $this->assertNotNull($targetCustomer->subject_id);
        $this->assertNotNull($targetProduct->inventory_subject_id);
        $this->assertNotNull($targetService->subject_id);

        $this->assertDatabaseHas('subjects', ['fiscal_year_id' => $this->target->id, 'code' => '700', 'name' => 'Source root']);
        $targetCustomerSubject = Subject::withoutGlobalScopes()->find($targetCustomer->subject_id);
        $this->assertSame('700001', $targetCustomerSubject->code);
        $this->assertSame($targetCustomer->id, (int) $targetCustomerSubject->subjectable_id);
        $this->assertDatabaseHas('subjects', ['fiscal_year_id' => $this->target->id, 'code' => '800001', 'name' => 'Widget']);
        $this->assertDatabaseHas('subjects', ['fiscal_year_id' => $this->target->id, 'code' => '900001', 'name' => 'Consulting']);
    }

    public function test_invoice_transfer_attaches_source_subject_to_existing_target_customer_when_dependencies_are_enabled(): void
    {
        $sourceCustomer = $this->makeCustomer($this->source, 'ACME');
        $sourceRoot = $this->makeSubject($this->source, '700', 'Customers');
        $sourceSubject = $this->makeSubject($this->source, '700001', 'ACME', $sourceRoot);
        $sourceSubject->subjectable()->associate($sourceCustomer);
        $sourceSubject->save();
        $sourceCustomer->updateQuietly(['subject_id' => $sourceSubject->id]);

        $sourceService = $this->makeService($this->source, 'Consulting', 'S1');
        $sourceService->update(['subject_id' => $this->makeSubject($this->source, '800001', 'Consulting revenue')->id]);

        $targetCustomer = $this->makeCustomer($this->target, 'ACME');
        $targetService = $this->makeService($this->target, 'Consulting', 'S2');
        $targetRevenueSubject = $this->makeSubject($this->target, '800001', 'Consulting revenue');
        $targetService->update(['subject_id' => $targetRevenueSubject->id]);
        $this->assertSame($targetRevenueSubject->id, (int) Service::withoutGlobalScopes()->findOrFail($targetService->id)->subject_id);
        $invoice = $this->makeInvoice($this->source, [
            'customer_id' => $sourceCustomer->id,
            'invoice_type' => InvoiceType::SELL,
            'amount' => 100,
        ]);
        $this->addServiceItem($invoice, $sourceService);

        $result = FiscalYearTransferService::transferInvoice($invoice, $this->target->id, $this->user, true);

        $this->assertTrue($result['success'], json_encode($result));
        $this->assertEmpty($result['warnings'], json_encode($result));
        $this->activate($this->target);
        $targetCustomer = Customer::findOrFail($targetCustomer->id);
        $targetSubject = $targetCustomer->subject;
        $this->assertNotNull($targetSubject);
        $this->assertSame($sourceSubject->code, $targetSubject->code);
        $this->assertSame($targetCustomer->id, (int) $targetSubject->subjectable_id);
        $this->assertSame($targetCustomer->subject_id, $targetSubject->id);
        $targetRoot = Subject::where('code', $sourceRoot->code)->sole();
        $this->assertSame((int) $targetRoot->id, (int) $targetSubject->parent_id);
        $transferredInvoice = Invoice::sole();
        $this->assertSame($targetCustomer->id, (int) $transferredInvoice->customer_id);
        $this->assertSame(InvoiceStatus::APPROVED, $transferredInvoice->status);
        $this->assertNotNull($transferredInvoice->document->approved_at);
        $this->assertEquals(0, $transferredInvoice->document->transactions()->sum('value'));
        $this->assertDatabaseHas('transactions', [
            'document_id' => $transferredInvoice->document_id,
            'subject_id' => $targetSubject->id,
            'value' => -100,
        ]);
        $this->assertDatabaseHas('transactions', [
            'document_id' => $transferredInvoice->document_id,
            'subject_id' => $targetRevenueSubject->id,
            'value' => 100,
        ]);
    }

    #[DataProvider('customerSubjectCollisionCases')]
    public function test_invoice_transfer_rejects_a_customer_subject_code_already_in_use(bool $hasTargetCustomer, bool $hasMorphOwner): void
    {
        $sourceCustomer = $this->makeCustomer($this->source, 'ACME');
        $invoice = $this->makeInvoice($this->source, [
            'customer_id' => $sourceCustomer->id,
            'invoice_type' => InvoiceType::SELL,
            'amount' => 100,
        ]);
        $this->recordTransferPayment($invoice, 40);
        $sourceSubject = $sourceCustomer->subject()->sole();

        if ($hasTargetCustomer) {
            $this->makeCustomer($this->target, $sourceCustomer->name);
        }
        $otherCustomer = $this->makeCustomer($this->target, 'Other customer');
        $occupiedSubject = $this->makeSubject($this->target, $sourceSubject->code, $otherCustomer->name);
        if ($hasMorphOwner) {
            $otherCustomer->subject()->save($occupiedSubject);
        }
        $otherCustomer->updateQuietly(['subject_id' => $occupiedSubject->id]);

        $response = $this->post(route('invoices.transfer', $invoice), [
            'target_fiscal_year_id' => $this->target->id,
            'transfer_dependencies' => true,
        ]);

        $expectedError = __('Subject code :code already exists in the target fiscal year. Assign the customer a suitable accounting subject before retrying.', [
            'code' => $occupiedSubject->formattedCode(),
        ]);
        $response->assertRedirect(route('invoices.show', $invoice))
            ->assertSessionHas('errors', fn ($errors) => $errors->all() === [$expectedError]);
        $this->activate($this->target);
        $this->assertSame($occupiedSubject->id, (int) $otherCustomer->fresh()->subject_id);
        $this->assertSame($hasMorphOwner ? $otherCustomer->getMorphClass() : null, $occupiedSubject->fresh()->subjectable_type);
        $this->assertEquals($hasMorphOwner ? $otherCustomer->id : null, $occupiedSubject->fresh()->subjectable_id);
        $this->assertSame(1, Subject::count());
        $this->assertSame(0, Customer::where('name', $sourceCustomer->name)->whereNotNull('subject_id')->count());
        $this->assertSame($hasTargetCustomer ? 2 : 1, Customer::count());
        $this->assertSame(0, Invoice::count());
        $this->assertSame(1, Payment::count());
        $this->assertSame(0, Document::count());
    }

    public static function customerSubjectCollisionCases(): array
    {
        return [
            'existing customer and occupied subject' => [true, true],
            'legacy subject link' => [true, false],
            'new customer and occupied subject' => [false, true],
        ];
    }

    public function test_invoice_transfer_keeps_service_revenue_subject_separate_from_customer(): void
    {
        $sourceCustomer = $this->makeCustomer($this->source, 'ACME');
        $sourceSubject = $this->makeSubject($this->source, '700001', 'ACME');
        $sourceCustomer->subject()->save($sourceSubject);
        $targetCustomer = $this->makeCustomer($this->target, 'ACME');
        $targetRevenueSubject = $this->makeSubject($this->target, $sourceSubject->code, 'Consulting revenue');
        $sourceService = $this->makeService($this->source, 'Consulting', 'S1');
        $targetService = $this->makeService($this->target, 'Consulting', 'S1');
        $targetService->update(['subject_id' => $targetRevenueSubject->id]);
        $invoice = $this->makeInvoice($this->source, [
            'customer_id' => $sourceCustomer->id,
            'invoice_type' => InvoiceType::SELL,
            'amount' => 100,
        ]);
        $this->addServiceItem($invoice, $sourceService);

        $response = $this->post(route('invoices.transfer', $invoice), [
            'target_fiscal_year_id' => $this->target->id,
            'transfer_dependencies' => true,
        ]);

        $expectedError = __('Subject code :code already exists in the target fiscal year. Assign the customer a suitable accounting subject before retrying.', [
            'code' => $targetRevenueSubject->formattedCode(),
        ]);
        $response->assertRedirect(route('invoices.show', $invoice))
            ->assertSessionHas('errors', fn ($errors) => $errors->all() === [$expectedError]);
        $this->activate($this->target);
        $this->assertNull($targetCustomer->fresh()->subject_id);
        $this->assertNull($targetRevenueSubject->fresh()->subjectable_type);
        $this->assertSame($targetRevenueSubject->id, (int) $targetService->fresh()->subject_id);
        $this->assertSame(0, Invoice::count());
        $this->assertSame(0, Document::count());

        $targetCustomerSubject = $this->makeSubject($this->target, '700002', 'ACME');
        $targetCustomer->subject()->save($targetCustomerSubject);
        $this->activate($this->source);
        $result = FiscalYearTransferService::transferInvoice($invoice, $this->target->id, $this->user, true);

        $this->assertTrue($result['success'], json_encode($result));
        $this->activate($this->target);
        $targetInvoice = Invoice::sole();
        $this->assertSame(InvoiceStatus::APPROVED, $targetInvoice->status);
        $this->assertEquals(100, $targetInvoice->document->transactions()->where('subject_id', $targetRevenueSubject->id)->sole()->value);
        $this->assertEquals(-100, $targetInvoice->document->transactions()->where('subject_id', $targetCustomerSubject->id)->sole()->value);
    }

    public function test_invoice_transfer_repairs_a_legacy_customer_link_to_a_service_revenue_subject(): void
    {
        $sourceCustomer = $this->makeCustomer($this->source, 'ACME');
        $sourceCustomerSubject = $this->makeSubject($this->source, '700001', 'ACME');
        $sourceCustomer->subject()->save($sourceCustomerSubject);
        $sourceCustomer->updateQuietly(['subject_id' => $sourceCustomerSubject->id]);

        $sourceService = $this->makeService($this->source, 'Consulting', 'S1');
        $sourceServiceSubject = $this->makeSubject($this->source, '800001', 'Consulting revenue');
        $sourceService->update(['subject_id' => $sourceServiceSubject->id]);

        $targetCustomer = $this->makeCustomer($this->target, 'ACME');
        $targetService = $this->makeService($this->target, 'Consulting', 'S1');
        $targetRevenueSubject = $this->makeSubject($this->target, '800001', 'Consulting revenue');
        $targetService->update(['subject_id' => $targetRevenueSubject->id]);
        $targetCustomer->updateQuietly(['subject_id' => $targetRevenueSubject->id]);

        $invoice = $this->makeInvoice($this->source, [
            'customer_id' => $sourceCustomer->id,
            'invoice_type' => InvoiceType::SELL,
            'amount' => 100,
        ]);
        $this->addServiceItem($invoice, $sourceService);

        $result = FiscalYearTransferService::transferInvoice($invoice, $this->target->id, $this->user, true);

        $this->assertTrue($result['success'], json_encode($result));
        $this->activate($this->target);

        $transferredCustomer = Customer::findOrFail($targetCustomer->id);
        $customerSubject = $transferredCustomer->subject;
        $this->assertNotNull($customerSubject);
        $this->assertSame($sourceCustomerSubject->code, $customerSubject->code);
        $this->assertNotSame($targetRevenueSubject->id, $customerSubject->id);
        $this->assertSame($customerSubject->id, $transferredCustomer->subject_id);
        $this->assertSame($targetRevenueSubject->id, $targetService->fresh()->subject_id);

        $transferredInvoice = Invoice::sole();
        $this->assertSame(InvoiceStatus::APPROVED, $transferredInvoice->status);
        $this->assertEquals(0, $transferredInvoice->document->transactions()->sum('value'));
        $this->assertEquals(100, $transferredInvoice->document->transactions()->where('subject_id', $targetRevenueSubject->id)->sole()->value);
        $this->assertEquals(-100, $transferredInvoice->document->transactions()->where('subject_id', $customerSubject->id)->sole()->value);
    }

    public function test_invoice_transfer_without_dependencies_keeps_missing_customer_subject_and_warns(): void
    {
        $sourceCustomer = $this->makeCustomer($this->source, 'ACME');
        $sourceSubject = $this->makeSubject($this->source, '700001', 'ACME');
        $sourceSubject->subjectable()->associate($sourceCustomer);
        $sourceSubject->save();
        $sourceCustomer->updateQuietly(['subject_id' => $sourceSubject->id]);

        $targetCustomer = $this->makeCustomer($this->target, 'ACME');
        $invoice = $this->makeInvoice($this->source, [
            'customer_id' => $sourceCustomer->id,
            'amount' => 100,
        ]);
        $sourceNumber = $invoice->fresh()->number;
        $expectedWarning = __('Invoice #:number was transferred as unapproved. :reason', [
            'number' => $sourceNumber,
            'reason' => __('The account side has no accounting subject.'),
        ]);

        $response = $this->post(route('invoices.transfer', $invoice), ['target_fiscal_year_id' => $this->target->id]);

        $response->assertSessionHas('success')->assertSessionHas('warning', [$expectedWarning]);
        $this->activate($this->target);
        $targetInvoice = Invoice::sole();
        $this->assertSame(InvoiceStatus::UNAPPROVED, $targetInvoice->status);
        $this->assertNull($targetInvoice->document_id);
        $this->assertNull(Customer::findOrFail($targetCustomer->id)->subject_id);
        $this->assertSame(0, Subject::count());
        $this->assertSame(0, Document::count());
    }

    public function test_invoice_transfer_reuses_target_product_with_same_external_sku(): void
    {
        $customer = $this->makeCustomer($this->source, 'ACME');
        $this->makeCustomer($this->target, 'ACME');
        $product = $this->makeProduct($this->source, 'Widget', 'P1');
        $product->update(['external_sku' => 'FNIRSI-W']);
        $targetProduct = $this->makeProduct($this->target, 'Renamed', 'P9');
        $targetProduct->update(['external_sku' => 'FNIRSI-W']);

        $invoice = $this->makeInvoice($this->source, ['customer_id' => $customer->id, 'amount' => 100]);
        $this->addProductItem($invoice, $product);

        $result = FiscalYearTransferService::transferInvoice($invoice, $this->target->id, $this->user, true);

        $this->assertTrue($result['success'], json_encode($result));
        $this->assertSame(1, Product::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->where('external_sku', 'FNIRSI-W')->count());
        $newInvoice = $this->targetInvoices()->first();
        $this->assertSame($targetProduct->id, InvoiceItem::where('invoice_id', $newInvoice->id)->first()->itemable_id);
    }

    public function test_invoice_transfer_fails_when_customer_missing_in_target_and_rolls_back(): void
    {
        $customer = $this->makeCustomer($this->source, 'ACME');
        $product = $this->makeProduct($this->source, 'Widget', 'P1');
        $invoice = $this->makeInvoice($this->source, ['customer_id' => $customer->id]);
        $this->addProductItem($invoice, $product);

        $this->makeProduct($this->target, 'Widget', 'P1');

        $result = FiscalYearTransferService::transferInvoice($invoice, $this->target->id, $this->user);

        $this->assertFalse($result['success']);
        $this->assertNotEmpty($result['errors']);
        $this->assertStringContainsString('ACME', implode(' ', $result['errors']));

        $this->assertCount(0, $this->targetInvoices(), 'nothing should be written when validation fails');
    }

    public function test_invoice_transfer_fails_when_product_missing_in_target(): void
    {
        $customer = $this->makeCustomer($this->source, 'ACME');
        $product = $this->makeProduct($this->source, 'Widget', 'P1');
        $invoice = $this->makeInvoice($this->source, ['customer_id' => $customer->id]);
        $this->addProductItem($invoice, $product);

        $this->makeCustomer($this->target, 'ACME');

        $result = FiscalYearTransferService::transferInvoice($invoice, $this->target->id, $this->user);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Widget', implode(' ', $result['errors']));
        $this->assertCount(0, $this->targetInvoices());
    }

    public function test_invoice_transfer_posts_ancillary_costs_against_destination_inventory(): void
    {
        $customer = $this->makeCustomer($this->source, 'ACME');
        $product = $this->makeProduct($this->source, 'Widget', 'P1');
        [$sourceWarehouse, $targetWarehouse] = $this->makeTransferWarehouses();
        $invoice = $this->makeInvoice($this->source, ['customer_id' => $customer->id, 'warehouse_id' => $sourceWarehouse->id, 'amount' => 100]);
        $this->addProductItem($invoice, $product);
        $cost = $this->makeAncillaryCost($this->source, $invoice, $product);

        $targetCustomer = $this->makeCustomer($this->target, 'ACME');
        $this->setTransferCustomerSubject($targetCustomer);
        $targetProduct = $this->makeProduct($this->target, 'Widget', 'P1');
        $inventory = $this->makeSubject($this->target, 'target-inventory', 'Target inventory');
        $targetProduct->update(['inventory_subject_id' => $inventory->id]);

        $result = FiscalYearTransferService::transferInvoice($invoice, $this->target->id, $this->user);
        $this->assertTrue($result['success'], json_encode($result));
        $this->assertEmpty($result['warnings']);

        $this->activate($this->target);
        $copy = Invoice::sole();
        $newCost = $copy->ancillaryCosts()->sole();
        $this->assertSame(InvoiceStatus::APPROVED, $newCost->status);
        $this->assertEquals($cost->number, $newCost->number);
        $this->assertSame($targetProduct->id, $newCost->items()->sole()->product_id);
        $this->assertNotNull($newCost->document->approved_at);
        $this->assertSame($newCost->id, $newCost->document->documentable_id);
        $this->assertEquals(-500, $newCost->document->transactions()->where('subject_id', $inventory->id)->sole()->value);
        $this->assertEquals(0, $newCost->document->transactions()->sum('value'));
        $this->assertEquals(300, $targetProduct->fresh()->average_cost);
        $this->assertEquals(300, $copy->items()->sole()->cog_after);
        $this->assertEquals(300, $targetProduct->warehouseStocks()->where('warehouse_id', $targetWarehouse->id)->sole()->average_cost);
    }

    public function test_invoice_transfer_creates_missing_warehouse_and_starts_new_product_at_zero_stock_and_cost(): void
    {
        $warehouse = Warehouse::create(['fiscal_year_id' => $this->source->id, 'name' => 'Purchasing', 'code' => 'BUY', 'description' => 'Purchase warehouse']);
        $customer = $this->makeCustomer($this->source, 'Supplier');
        $this->setTransferCustomerSubject($customer);
        $product = $this->makeProduct($this->source, 'Widget', 'P1');
        $product->update([
            'quantity' => 40, 'average_cost' => 150,
            'inventory_subject_id' => $this->makeSubject($this->source, 'inventory', 'Inventory')->id,
        ]);
        $invoice = $this->makeInvoice($this->source, ['customer_id' => $customer->id, 'warehouse_id' => $warehouse->id, 'amount' => 100]);
        $this->addProductItem($invoice, $product);

        $result = FiscalYearTransferService::transferInvoice($invoice, $this->target->id, $this->user, true);
        $this->assertTrue($result['success'], json_encode($result));
        $this->assertEmpty($result['warnings']);

        $this->activate($this->target);
        $targetWarehouse = Warehouse::sole();
        $this->assertSame($warehouse->only(['name', 'code', 'description']), $targetWarehouse->only(['name', 'code', 'description']));
        $copy = Invoice::sole();
        $this->assertSame(InvoiceStatus::APPROVED, $copy->status);
        $this->assertSame($targetWarehouse->id, $copy->warehouse_id);
        $stock = $targetWarehouse->stocks()->sole();
        $this->assertEquals(2, $stock->quantity);
        $this->assertEquals(50, $stock->average_cost);
        $this->assertEquals(2, $stock->product->quantity);
        $this->assertEquals(50, $stock->product->average_cost);
        $this->assertEquals(40, $product->quantity);
    }

    public function test_invoice_transfer_does_not_create_a_missing_warehouse_without_dependencies_enabled(): void
    {
        [$invoice, $product, $warehouse] = $this->makeSaleForTransfer();
        $warehouse->update(['name' => 'Unmatched warehouse', 'code' => 'OTHER']);

        $result = FiscalYearTransferService::transferInvoice($invoice, $this->target->id, $this->user);

        $this->assertTrue($result['success'], json_encode($result));
        $this->assertStringContainsString(__('Warehouse for invoice :number does not exist in the target fiscal year. Enable Create missing dependencies or create it first.', [
            'number' => $invoice->number,
        ]), implode(' ', $result['warnings']));
        $copy = $this->targetInvoices()->sole();
        $this->assertSame(InvoiceStatus::UNAPPROVED, $copy->status);
        $this->assertNull($copy->warehouse_id);
        $this->assertNull($copy->document_id);
        $this->assertEquals(10, $warehouse->stocks()->sole()->quantity);
        $this->assertEquals(30, $product->fresh()->quantity);
        $this->activate($this->target);
        $this->assertEquals(2, Warehouse::count());
    }

    public function test_invoice_transfer_copies_posted_cheque_payment_vouchers_without_the_cheque(): void
    {
        [$invoice] = $this->makeSaleForTransfer();
        $this->recordTransferPayment($invoice, 40);
        $cheque = Cheque::create([
            'fiscal_year_id' => $this->source->id, 'sayad_number' => '1234567890123456', 'customer_id' => $invoice->customer_id, 'amount' => 40, 'write_date' => $invoice->date, 'due_date' => $invoice->date,
            'direction' => ChequeType::RECEIVABLE, 'purpose' => ChequeType::RECEIVABLE, 'status' => ChequeType::CLEARED,
        ]);
        $invoice->payments()->sole()->update(['cheque_id' => $cheque->id]);

        $result = FiscalYearTransferService::transferInvoice($invoice->fresh(), $this->target->id, $this->user);

        $this->assertTrue($result['success'], json_encode($result));
        $this->assertEmpty($result['warnings']);
        $this->activate($this->target);
        $copy = Invoice::sole();
        $payment = $copy->payments()->sole();
        $this->assertNull($payment->cheque_id);
        $this->assertNotNull($payment->document->approved_at);
        $this->assertEquals(0, $payment->document->transactions()->sum('value'));
        $this->assertSame(InvoicePaymentStatus::PARTIALLY_PAID, app(PaymentService::class)->settlementStatus($copy));
        $this->assertSame(0, Cheque::count());
    }

    public function test_sale_transfer_posts_using_destination_cost_and_stock(): void
    {
        [$invoice, $product, $warehouse, $otherStock] = $this->makeSaleForTransfer();
        $sourceProduct = $invoice->items()->sole()->itemable;
        $sourceProduct->update(['average_cost' => 100, 'quantity' => 10]);
        $product->update(['average_cost' => 130]);
        $product->warehouseStocks()->update(['average_cost' => 130]);
        $sourceDocument = $this->makeDocument($this->source, [
            [$this->makeSubject($this->source, 'source-cogs', 'Source cost'), -200],
            [$this->makeSubject($this->source, 'source-stock', 'Source inventory'), 200],
        ], documentable: $invoice);
        $invoice->update(['document_id' => $sourceDocument->id]);

        $result = FiscalYearTransferService::transferInvoice($invoice, $this->target->id, $this->user);
        $this->assertTrue($result['success'], json_encode($result));
        $this->assertEmpty($result['warnings']);
        $this->assertSame($this->source->id, getActiveFiscalYear());

        $this->activate($this->target);
        $copy = Invoice::sole();
        $this->assertSame(InvoiceStatus::APPROVED, $copy->status);
        $this->assertSame($warehouse->id, $copy->warehouse_id);
        $this->assertNotNull($copy->document->approved_at);
        $this->assertEquals(-260, $copy->document->transactions()->where('subject_id', $product->cogs_subject_id)->sole()->value);
        $this->assertEquals(0, $copy->document->transactions()->sum('value'));
        $this->assertEquals(8, $warehouse->stocks()->sole()->quantity);
        $this->assertEquals(28, $product->fresh()->quantity);
        $this->assertEquals(20, $otherStock->fresh()->quantity);
        $this->assertEquals(130, $copy->items()->sole()->cog_after);
        $this->assertEquals(10, $sourceProduct->quantity);
    }

    public function test_sale_transfer_shows_stock_failure_and_keeps_invoice_and_related_records_unposted(): void
    {
        [$invoice, $product, $warehouse] = $this->makeSaleForTransfer();
        $this->recordTransferPayment($invoice, 60);
        $sourceProduct = $invoice->items()->sole()->itemable;
        $cost = $this->makeAncillaryCost($this->source, $invoice, $sourceProduct);
        $sourceDocument = $this->makeDocument($this->source, [[$this->makeSubject($this->source, 'source-cost', 'Source cost'), 500]], documentable: $cost);
        $cost->update(['document_id' => $sourceDocument->id]);
        $warehouse->stocks()->update(['quantity' => 1]);

        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'invoices.show']));
        $invoice->refresh();
        $warning = __('Invoice #:number was transferred as unapproved. :reason', [
            'number' => $invoice->number, 'reason' => __('insufficient_quantity_for_product'),
        ]);
        $response = $this->post(route('invoices.transfer', $invoice), ['target_fiscal_year_id' => $this->target->id]);
        $paymentWarning = __('Payment #:number was transferred without an accounting document. :reason', [
            'number' => $invoice->payments()->sole()->id,
            'reason' => __('The invoice must be approved before recording a payment.'),
        ]);
        $response->assertSessionHas('success')->assertSessionHas('warning', [$warning, $paymentWarning]);
        $this->get(route('invoices.show', $invoice))->assertOk()->assertSeeText($warning)->assertSeeText($paymentWarning);

        $this->activate($this->target);
        $copy = Invoice::sole();
        $this->assertSame(InvoiceStatus::UNAPPROVED, $copy->status);
        $this->assertNull($copy->document_id);
        $this->assertEquals(0, Document::count());
        $this->assertEquals(30, $product->fresh()->quantity);
        $this->assertEquals(1, $warehouse->stocks()->sole()->quantity);
        $this->assertEquals(35, $warehouse->stocks()->sole()->average_cost);
        $this->assertEquals(35, $product->fresh()->average_cost);
        $this->assertEquals(0, $copy->items()->sole()->cog_after);
        $this->assertEquals(0, app(PaymentService::class)->paidAmount($copy));
        $this->assertEquals(60, $copy->payments()->sole()->amount);
        $this->assertNull($copy->payments()->sole()->document_id);
        $this->assertSame(InvoiceStatus::UNAPPROVED, $copy->ancillaryCosts()->sole()->status);
        $this->assertNull($copy->ancillaryCosts()->sole()->document_id);
    }

    private function makeTransferWarehouses(): array
    {
        return [
            Warehouse::create(['fiscal_year_id' => $this->source->id, 'name' => 'Source warehouse', 'code' => 'MAIN']),
            Warehouse::create(['fiscal_year_id' => $this->target->id, 'name' => 'Target warehouse', 'code' => 'MAIN']),
        ];
    }

    private function setTransferCustomerSubject(Customer $customer): void
    {
        $subject = $this->makeSubject(FiscalYear::findOrFail($customer->fiscal_year_id), 'customer-'.$customer->id, 'Customer account');
        $customer->subject()->save($subject);
        $customer->updateQuietly(['subject_id' => $subject->id]);
    }

    public function test_sent_sale_keeps_its_number_and_history_and_posts_using_destination_inventory(): void
    {
        [$invoice, $product, $warehouse, $otherStock] = $this->makeSentSaleForTransfer();

        $result = FiscalYearTransferService::transferInvoice($invoice, $this->target->id, $this->user);

        $this->assertTrue($result['success'], json_encode($result));
        $this->assertSame($this->source->id, getActiveFiscalYear());
        $this->assertSame(InvoiceStatus::PENDING, $invoice->fresh()->status);
        $this->assertNull($invoice->fresh()->document_id);
        $this->assertCount(2, $invoice->moadianHistories);
        $this->activate($this->target);
        $copy = Invoice::query()->sole();
        $this->assertEquals(12.5, $copy->number);
        $this->assertSame(InvoiceStatus::APPROVED, $copy->status);
        $this->assertSame($warehouse->id, $copy->warehouse_id);
        $this->assertSame($invoice->taxID, $copy->taxID);
        $this->assertSame('moadian-ref', $copy->moadianReferenceNumber());
        $this->assertSame($invoice->moadianHistories->pluck('data')->all(), $copy->moadianHistories->pluck('data')->all());
        $this->assertNotNull($copy->document->approved_at);
        $this->assertEquals(0, $copy->document->transactions()->sum('value'));
        $this->assertEquals(-70, $copy->document->transactions()->where('subject_id', $product->cogs_subject_id)->sole()->value);
        $this->assertEquals(8, $product->warehouseStocks()->where('warehouse_id', $warehouse->id)->sole()->quantity);
        $this->assertEquals(20, $otherStock->fresh()->quantity);
        $this->assertContains(__('This invoice has already been sent to Moadian and cannot be sent again.'), app(MoadianService::class)->validateSendMoadian($copy)->messages->pluck('text')->all());
    }

    public function test_sent_prior_year_sales_return_posts_without_a_linked_original(): void
    {
        [$invoice, $product, $warehouse, $otherStock] = $this->makeSentSaleForTransfer();
        $invoice->update(['invoice_type' => InvoiceType::RETURN_SELL, 'returned_invoice_id' => null]);

        $result = FiscalYearTransferService::transferInvoice($invoice, $this->target->id, $this->user);

        $this->assertTrue($result['success'], json_encode($result));
        $this->assertSame(InvoiceStatus::PENDING, $invoice->fresh()->status);
        $this->assertNull($invoice->fresh()->document_id);
        $this->activate($this->target);
        $copy = Invoice::query()->sole();
        $this->assertSame(InvoiceType::RETURN_SELL, $copy->invoice_type);
        $this->assertSame(InvoiceStatus::APPROVED, $copy->status);
        $this->assertNull($copy->returned_invoice_id);
        $this->assertEquals($invoice->number, $copy->number);
        $this->assertSame('moadian-ref', $copy->moadianReferenceNumber());
        $this->assertSame($warehouse->id, $copy->warehouse_id);
        $this->assertNotNull($copy->document->approved_at);
        $this->assertEquals(0, $copy->document->transactions()->sum('value'));
        $this->assertEquals(70, $copy->document->transactions()->where('subject_id', $product->cogs_subject_id)->sole()->value);
        $this->assertEquals(12, $product->warehouseStocks()->where('warehouse_id', $warehouse->id)->sole()->quantity);
        $this->assertEquals(20, $otherStock->fresh()->quantity);
    }

    public function test_sent_void_cannot_transfer_without_a_linked_original(): void
    {
        [$invoice, $product, $warehouse] = $this->makeSentSaleForTransfer();
        $invoice->update(['invoice_type' => InvoiceType::VOID, 'returned_invoice_id' => null]);

        $result = FiscalYearTransferService::transferInvoice($invoice, $this->target->id, $this->user);

        $this->assertFalse($result['success']);
        $this->assertContains(__('The original invoice must be approved in the target fiscal year.'), $result['errors']);
        $this->assertCount(0, $this->targetInvoices());
        $this->assertFalse(Document::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->exists());
        $this->assertEquals(10, $product->warehouseStocks()->where('warehouse_id', $warehouse->id)->sole()->quantity);
    }

    #[DataProvider('settlementPayments')]
    public function test_sent_sale_transfer_syncs_status_from_copied_payments(int $amount, InvoicePaymentStatus $status): void
    {
        [$invoice] = $this->makeSentSaleForTransfer();
        $invoice->update(['status' => InvoiceStatus::APPROVED]);
        $receivable = $this->makeSubject($this->source, 'source-client', 'Customer account');
        $invoice->customer->subject()->save($receivable);
        $cashRoot = $this->makeSubject($this->source, '100', 'Cash');
        $cash = $this->makeSubject($this->source, '100001', 'Cash account', $cashRoot);
        $paymentService = app(PaymentService::class);
        $paymentService->createPayment($this->user, $invoice, ['amount' => $amount, 'subject_id' => $cash->id]);
        $this->assertFalse(app(PaymentService::class)->approvePayment($this->user, $invoice->payments()->latest('id')->firstOrFail())->hasErrors());
        $this->assertSame(InvoiceStatus::APPROVED, $invoice->fresh()->status);
        $this->assertSame($status, app(PaymentService::class)->settlementStatus($invoice));

        $result = FiscalYearTransferService::transferInvoice($invoice, $this->target->id, $this->user);

        $this->assertTrue($result['success'], json_encode($result));
        $this->assertSame(InvoiceStatus::APPROVED, $invoice->fresh()->status);
        $this->assertSame($status, app(PaymentService::class)->settlementStatus($invoice));
        $this->activate($this->target);
        $copy = Invoice::query()->sole();
        $this->assertNotNull($copy->document->approved_at);
        $this->assertNotNull($copy->payments()->sole()->document);
        $this->assertEquals($amount, $paymentService->paidAmount($copy));
        $this->assertEquals(100 - $amount, $paymentService->remainingAmount($copy));
        $this->assertSame(InvoiceStatus::APPROVED, $copy->fresh()->status);
        $this->assertSame($status, app(PaymentService::class)->settlementStatus($copy));
    }

    public static function settlementPayments(): array
    {
        return [
            'partially paid' => [60, InvoicePaymentStatus::PARTIALLY_PAID],
            'paid' => [100, InvoicePaymentStatus::PAID],
        ];
    }

    #[DataProvider('sentAdjustmentTypes')]
    public function test_sent_adjustment_is_posted_against_the_destination_original(InvoiceType $type): void
    {
        [$original, $product, $warehouse] = $this->makeSentSaleForTransfer(number: 12.5);
        $invoice = $this->makeInvoice($this->source, [
            'number' => $original->number + 1,
            'date' => '2023-06-02',
            'invoice_type' => $type,
            'customer_id' => $original->customer_id,
            'warehouse_id' => $original->warehouse_id,
            'returned_invoice_id' => $original->id,
            'status' => InvoiceStatus::PENDING,
        ]);
        $this->addProductItem($invoice, $original->items->sole()->itemable);
        $invoice->moadianHistories()->create(['data' => ['status' => 'SUCCESS', 'referenceNumber' => 'ref-'.$type->valueName()]]);

        $result = FiscalYearTransferService::transferInvoice($invoice, $this->target->id, $this->user);
        $this->assertTrue($result['success'], json_encode($result));
        $this->assertSame(InvoiceStatus::PENDING, $invoice->fresh()->status);
        $this->activate($this->target);
        $copy = Invoice::where('invoice_type', $type)->sole();
        $this->assertEquals($invoice->number, $copy->number);
        $this->assertSame(InvoiceStatus::APPROVED, $copy->status);
        $this->assertSame(InvoiceStatus::APPROVED, $copy->returnedInvoice->status);
        $this->assertNotNull($copy->document->approved_at);
        $this->assertEquals(0, $copy->document->transactions()->sum('value'));
        $this->assertEquals(70, $copy->document->transactions()->where('subject_id', $product->cogs_subject_id)->sole()->value);
        $this->assertEquals(10, $product->warehouseStocks()->where('warehouse_id', $warehouse->id)->sole()->quantity);
    }

    public function test_sent_void_restores_stock_to_the_destination_originals_warehouse(): void
    {
        [$original, $product, $warehouse, $otherStock] = $this->makeSentSaleForTransfer(number: 14.5);
        $this->assertTrue(FiscalYearTransferService::transferInvoice($original, $this->target->id, $this->user)['success']);
        $this->activate($this->target);
        $destinationSale = Invoice::query()->sole();
        $destinationSale->update(['warehouse_id' => $otherStock->warehouse_id]);
        $this->activate($this->source);

        $void = $this->makeInvoice($this->source, [
            'number' => $original->number + 1,
            'date' => '2023-06-02',
            'invoice_type' => InvoiceType::VOID,
            'customer_id' => $original->customer_id,
            'warehouse_id' => $original->warehouse_id,
            'returned_invoice_id' => $original->id,
            'status' => InvoiceStatus::PENDING,
        ]);
        $this->addProductItem($void, $original->items->sole()->itemable);
        $void->moadianHistories()->create(['data' => ['status' => 'SUCCESS', 'referenceNumber' => 'ref-void']]);
        $mainBefore = (float) $product->warehouseStocks()->where('warehouse_id', $warehouse->id)->sole()->quantity;
        $otherBefore = (float) $otherStock->fresh()->quantity;

        $result = FiscalYearTransferService::transferInvoice($void, $this->target->id, $this->user);
        $this->assertTrue($result['success'], json_encode($result));
        $this->activate($this->target);

        $copy = Invoice::where('invoice_type', InvoiceType::VOID)->sole();
        $this->assertSame($otherStock->warehouse_id, $copy->warehouse_id);
        $this->assertEquals($mainBefore, (float) $product->warehouseStocks()->where('warehouse_id', $warehouse->id)->sole()->quantity);
        $this->assertGreaterThan($otherBefore, (float) $otherStock->fresh()->quantity);
    }

    public static function sentAdjustmentTypes(): array
    {
        return [
            'return' => [InvoiceType::RETURN_SELL],
            'void' => [InvoiceType::VOID],
        ];
    }

    public function test_sent_return_number_collision_rolls_back_a_posted_destination_original(): void
    {
        [$original, $product, $warehouse] = $this->makeSentSaleForTransfer();
        $return = $this->makeInvoice($this->source, [
            'number' => 14,
            'date' => '2023-06-02',
            'invoice_type' => InvoiceType::RETURN_SELL,
            'customer_id' => $original->customer_id,
            'warehouse_id' => $original->warehouse_id,
            'returned_invoice_id' => $original->id,
            'status' => InvoiceStatus::PENDING,
        ]);
        $this->addProductItem($return, $original->items->sole()->itemable, qty: 1);
        $return->moadianHistories()->create(['data' => ['status' => 'SUCCESS', 'referenceNumber' => 'return-ref']]);
        $collision = $this->makeInvoice($this->target, ['invoice_type' => InvoiceType::SELL, 'number' => 14, 'date' => '2023-06-02']);

        $result = FiscalYearTransferService::transferInvoice($return, $this->target->id, $this->user);

        $this->assertFalse($result['success']);
        $this->assertContains(__('Invoice number :number is already in use in the target fiscal year.', ['number' => 14]), $result['errors']);
        $this->assertSame([$collision->id], $this->targetInvoices()->modelKeys());
        $this->assertFalse(Document::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->exists());
        $this->assertEquals(10, $product->warehouseStocks()->where('warehouse_id', $warehouse->id)->sole()->quantity);
        $this->assertEquals(30, $product->fresh()->quantity);
        $this->assertEquals(3, MoadianHistory::count());
    }

    public function test_sent_invoice_transfer_rolls_back_when_destination_checks_fail(): void
    {
        foreach (['number', 'date', 'warehouse', 'stock', 'posting'] as $index => $failure) {
            [$invoice, $product, $warehouse] = $this->makeSentSaleForTransfer(number: 25 + $index, suffix: $failure);
            $documentsBefore = Document::withoutGlobalScopes()->count();
            if ($failure === 'number') {
                $this->makeInvoice($this->target, ['invoice_type' => InvoiceType::RETURN_SELL, 'number' => $invoice->number]);
            } elseif ($failure === 'date') {
                $this->makeInvoice($this->target, ['invoice_type' => InvoiceType::SELL, 'number' => 1, 'date' => '2023-06-02']);
            } elseif ($failure === 'warehouse') {
                $warehouse->update(['code' => 'renamed', 'name' => 'unmatched']);
            } elseif ($failure === 'stock') {
                $product->warehouseStocks()->where('warehouse_id', $warehouse->id)->update(['quantity' => 1]);
            } else {
                $product->update(['cogs_subject_id' => null]);
            }

            $invoiceCount = $this->targetInvoices()->count();
            $historyCount = MoadianHistory::count();
            $result = FiscalYearTransferService::transferInvoice($invoice, $this->target->id, $this->user);
            $this->assertFalse($result['success'], $failure);
            $this->assertNotEmpty($result['errors']);
            $this->assertCount($invoiceCount, $this->targetInvoices());
            $this->assertEquals($historyCount, MoadianHistory::count());
            $this->assertEquals($documentsBefore, Document::withoutGlobalScopes()->count());
            $this->assertSame($this->source->id, getActiveFiscalYear());

            Invoice::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->delete();
        }
    }

    public function test_sent_adjustment_approval_is_rejected_when_destination_original_is_already_voided_or_fully_returned(): void
    {
        [$original] = $this->makeSentSaleForTransfer();
        $this->assertTrue(FiscalYearTransferService::transferInvoice($original, $this->target->id, $this->user)['success']);
        $this->activate($this->target);
        $sale = Invoice::query()->sole();
        $product = $sale->items->sole()->itemable;
        $quantity = $sale->items->sole()->quantity;

        $make = function (InvoiceType $type, InvoiceStatus $status, float $number, float $qty, bool $sent) use ($sale, $product) {
            $invoice = $this->makeInvoice($this->target, [
                'number' => $number, 'date' => '2023-06-03', 'invoice_type' => $type, 'customer_id' => $sale->customer_id,
                'warehouse_id' => $sale->warehouse_id, 'returned_invoice_id' => $sale->id, 'status' => $status,
            ]);
            $this->addProductItem($invoice, $product, qty: $qty);
            if ($sent) {
                $invoice->moadianHistories()->create(['data' => ['status' => 'SUCCESS', 'referenceNumber' => 'r'.$number]]);
            }

            return $invoice;
        };

        $make(InvoiceType::RETURN_SELL, InvoiceStatus::APPROVED, 90, $quantity, false);
        $excess = $make(InvoiceType::RETURN_SELL, InvoiceStatus::PENDING, 91, 1, true);
        $this->assertTrue(InvoiceService::getChangeStatusDecision($excess, InvoiceStatus::APPROVED)->hasErrors());

        $make(InvoiceType::VOID, InvoiceStatus::APPROVED, 92, $quantity, false);
        $secondVoid = $make(InvoiceType::VOID, InvoiceStatus::PENDING, 93, $quantity, true);
        $this->assertTrue(InvoiceService::getChangeStatusDecision($secondVoid, InvoiceStatus::APPROVED)->hasErrors());
    }

    #[DataProvider('settlementPayments')]
    public function test_sent_return_transfer_rejects_excess_quantity_after_a_prior_return_is_settled(int $amount, InvoicePaymentStatus $status): void
    {
        [$sale, $product, $warehouse] = $this->makeSentSaleForTransfer();
        $saleItem = $sale->items->sole();
        $returns = [];
        foreach ([21, 22] as $number) {
            $return = $this->makeInvoice($this->source, [
                'number' => $number,
                'date' => '2023-06-02',
                'invoice_type' => InvoiceType::RETURN_SELL,
                'customer_id' => $sale->customer_id,
                'warehouse_id' => $sale->warehouse_id,
                'returned_invoice_id' => $sale->id,
                'status' => InvoiceStatus::PENDING,
                'amount' => 100,
            ]);
            $this->addProductItem($return, $saleItem->itemable, qty: $saleItem->quantity);
            $return->moadianHistories()->create(['data' => ['status' => 'SUCCESS', 'referenceNumber' => 'return-'.$number]]);
            $returns[] = $return;
        }
        [$firstReturn, $excessReturn] = $returns;

        $firstTransfer = FiscalYearTransferService::transferInvoice($firstReturn, $this->target->id, $this->user);
        $this->assertTrue($firstTransfer['success'], json_encode($firstTransfer));

        $this->activate($this->target);
        $postedReturn = Invoice::where('invoice_type', InvoiceType::RETURN_SELL)->sole();
        $cashRoot = $this->makeSubject($this->target, '100', 'Cash');
        $cash = $this->makeSubject($this->target, '100001', 'Cash account', $cashRoot);
        $payment = app(PaymentService::class)->createPayment($this->user, $postedReturn, [
            'amount' => $amount,
            'subject_id' => $cash->id,
            'date' => '2023-06-03',
        ]);
        $this->assertFalse($payment->hasErrors(), $payment->toText());
        $this->assertFalse(app(PaymentService::class)->approvePayment($this->user, $postedReturn->payments()->latest('id')->firstOrFail())->hasErrors());
        $this->assertSame(InvoiceStatus::APPROVED, $postedReturn->fresh()->status);
        $this->assertSame($status, app(PaymentService::class)->settlementStatus($postedReturn));

        $stock = $product->warehouseStocks()->where('warehouse_id', $warehouse->id)->sole();
        $this->assertEquals(10, $stock->quantity);
        $invoiceIds = $this->targetInvoices()->modelKeys();
        $documentCount = Document::count();
        $historyCount = MoadianHistory::count();
        $this->activate($this->source);

        $result = FiscalYearTransferService::transferInvoice($excessReturn, $this->target->id, $this->user);

        $this->assertFalse($result['success'], json_encode($result));
        $this->assertContains(__('The addition quantity for this item and its last returned invoice items cannot exceed the original invoice quantity of :quantity.', ['quantity' => $saleItem->quantity]), $result['errors']);
        $this->assertSame(InvoiceStatus::PENDING, $excessReturn->fresh()->status);
        $this->assertEquals($stock->quantity, $stock->fresh()->quantity);
        $this->assertSame($invoiceIds, $this->targetInvoices()->modelKeys());
        $this->activate($this->target);
        $this->assertSame($documentCount, Document::count());
        $this->assertSame($historyCount, MoadianHistory::count());
    }

    private function makeSentSaleForTransfer(float $number = 12.5, string $suffix = ''): array
    {
        $sale = $this->makeSaleForTransfer($number, $suffix);
        $invoice = $sale[0];
        $invoice->update(['status' => InvoiceStatus::PENDING, 'taxID' => 'tax-id-'.($suffix ?: (string) $number)]);
        $invoice->moadianHistories()->create(['data' => ['status' => 'UNKNOWN', 'referenceNumber' => 'moadian-ref']]);
        $invoice->moadianHistories()->create(['data' => ['status' => 'FAILED']]);

        return $sale;
    }

    private function makeSaleForTransfer(float $number = 12.5, string $suffix = ''): array
    {
        $suffix = $suffix ?: (string) $number;
        $sourceWarehouse = Warehouse::create(['fiscal_year_id' => $this->source->id, 'code' => 'MAIN-'.$suffix, 'name' => 'Source '.$suffix]);
        $warehouse = Warehouse::create(['fiscal_year_id' => $this->target->id, 'code' => 'MAIN-'.$suffix, 'name' => 'Target '.$suffix]);
        $otherWarehouse = Warehouse::create(['fiscal_year_id' => $this->target->id, 'code' => 'OTHER-'.$suffix, 'name' => 'Other '.$suffix]);
        $sourceProduct = $this->makeProduct($this->source, 'Widget '.$suffix, 'P-'.$suffix);
        $product = $this->makeProduct($this->target, 'Widget '.$suffix, 'P-'.$suffix);
        $customer = $this->makeCustomer($this->source, 'ACME '.$suffix);
        $targetCustomer = $this->makeCustomer($this->target, 'ACME '.$suffix);

        $targetCustomer->subject()->save($this->makeSubject($this->target, 'customer-'.$suffix, 'Customer '.$suffix));
        $product->update([
            'income_subject_id' => $this->makeSubject($this->target, 'sales-'.$suffix, 'Sales '.$suffix)->id,
            'cogs_subject_id' => $this->makeSubject($this->target, 'cost-'.$suffix, 'Cost '.$suffix)->id,
            'inventory_subject_id' => $this->makeSubject($this->target, 'inventory-'.$suffix, 'Inventory '.$suffix)->id,
            'sales_returns_subject_id' => $this->makeSubject($this->target, 'returns-'.$suffix, 'Returns '.$suffix)->id,
            'average_cost' => 35,
            'quantity' => 30,
        ]);

        WarehouseProductStock::create(['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'quantity' => 10, 'average_cost' => 35]);
        $otherStock = WarehouseProductStock::create(['product_id' => $product->id, 'warehouse_id' => $otherWarehouse->id, 'quantity' => 20, 'average_cost' => 35]);

        $invoice = $this->makeInvoice($this->source, [
            'number' => $number,
            'invoice_type' => InvoiceType::SELL,
            'customer_id' => $customer->id,
            'warehouse_id' => $sourceWarehouse->id,
            'amount' => 100,
        ]);
        $this->addProductItem($invoice, $sourceProduct);

        return [$invoice, $product, $warehouse, $otherStock];
    }

    public function test_return_posts_the_missing_original_first_and_reuses_it_after_renumbering(): void
    {
        [$source, $product, $warehouse] = $this->makeSaleForTransfer();
        $firstReturn = $this->makeReturnForTransfer($source, '2023-06-02');

        $firstResult = FiscalYearTransferService::transferInvoice($firstReturn, $this->target->id, $this->user);
        $this->assertTrue($firstResult['success'], json_encode($firstResult));
        $original = $this->targetInvoices()->firstWhere('invoice_type', InvoiceType::SELL);
        $this->assertNotEquals($source->number, $original->number);
        $this->assertSame(InvoiceStatus::APPROVED, $original->status);
        $first = $this->targetInvoices()->firstWhere('invoice_type', InvoiceType::RETURN_SELL);
        $this->assertSame($original->id, $first->returned_invoice_id);
        $this->assertSame(InvoiceStatus::APPROVED, $first->status);
        $this->assertEquals(9, $warehouse->stocks()->sole()->quantity);

        $secondReturn = $this->makeReturnForTransfer($source, '2023-06-03');
        $result = FiscalYearTransferService::transferInvoice($secondReturn, $this->target->id, $this->user);
        $this->assertTrue($result['success'], json_encode($result));
        $this->assertEmpty($result['warnings']);

        $this->activate($this->target);
        $this->assertSame(1, Invoice::where('invoice_type', InvoiceType::SELL)->count());
        $this->assertSame(2, Invoice::where('returned_invoice_id', $original->id)->whereNotNull('document_id')->count());
        $this->assertEquals(10, $warehouse->stocks()->sole()->quantity);
        $this->assertEquals(30, $product->fresh()->quantity);
    }

    public function test_return_and_new_original_are_unapproved_when_original_posting_is_blocked(): void
    {
        [$source, $product, $warehouse] = $this->makeSaleForTransfer();
        $warehouse->stocks()->update(['quantity' => 1]);
        $return = $this->makeReturnForTransfer($source, '2023-06-02');

        $result = FiscalYearTransferService::transferInvoice($return, $this->target->id, $this->user);

        $this->assertTrue($result['success'], json_encode($result));
        $this->assertStringContainsString(__('insufficient_quantity_for_product'), implode(' ', $result['warnings']));
        $this->assertStringContainsString(__('The original invoice must be approved in the target fiscal year.'), implode(' ', $result['warnings']));
        $this->activate($this->target);
        $original = Invoice::where('invoice_type', InvoiceType::SELL)->sole();
        $copy = Invoice::where('invoice_type', InvoiceType::RETURN_SELL)->sole();
        $this->assertSame($original->id, $copy->returned_invoice_id);
        $this->assertSame(InvoiceStatus::UNAPPROVED, $original->status);
        $this->assertSame(InvoiceStatus::UNAPPROVED, $copy->status);
        $this->assertTrue(InvoiceService::getChangeStatusDecision($copy, InvoiceStatus::APPROVED)->hasErrors());
        $this->assertEquals(0, Document::count());
        $this->assertEquals(30, $product->fresh()->quantity);
        $this->assertEquals(1, $warehouse->stocks()->sole()->quantity);
    }

    private function makeReturnForTransfer(Invoice $original, string $date): Invoice
    {
        $return = $this->makeInvoice($this->source, [
            'date' => $date, 'invoice_type' => InvoiceType::RETURN_SELL, 'amount' => 50,
            'customer_id' => $original->customer_id, 'warehouse_id' => $original->warehouse_id,
            'returned_invoice_id' => $original->id,
        ]);
        $this->addProductItem($return, $original->items()->sole()->itemable, qty: 1);

        return $return;
    }

    public function test_return_chain_transfer_numbers_both_invoices_in_date_order(): void
    {
        $customer = $this->makeCustomer($this->source, 'ACME');
        $product = $this->makeProduct($this->source, 'Widget', 'P1');
        $original = $this->makeInvoice($this->source, ['customer_id' => $customer->id, 'invoice_type' => InvoiceType::SELL, 'amount' => 100]);
        $this->addProductItem($original, $product);
        $return = $this->makeInvoice($this->source, ['customer_id' => $customer->id, 'invoice_type' => InvoiceType::RETURN_SELL, 'amount' => 100, 'date' => '2023-06-02', 'returned_invoice_id' => $original->id]);
        $this->addProductItem($return, $product);

        $targetCustomer = $this->makeCustomer($this->target, 'ACME');
        $this->makeProduct($this->target, 'Widget', 'P1');
        $this->makeInvoice($this->target, ['customer_id' => $targetCustomer->id, 'invoice_type' => InvoiceType::SELL, 'number' => 5, 'date' => '2023-06-01']);

        $result = FiscalYearTransferService::transferInvoice($return, $this->target->id, $this->user);
        $this->assertTrue($result['success'], json_encode($result));

        $targetInvoices = $this->targetInvoices();
        $this->assertSame([5.0, 6.0], $targetInvoices->where('invoice_type', InvoiceType::SELL)->pluck('number')->map(fn ($n) => (float) $n)->sort()->values()->all());
        $this->assertSame(7.0, (float) $targetInvoices->firstWhere('invoice_type', InvoiceType::RETURN_SELL)->number);
    }

    public function test_invoice_transfer_is_rejected_when_its_number_would_break_the_target_date_order(): void
    {
        app()->setLocale('fa');
        $customer = $this->makeCustomer($this->source, 'ACME');
        $product = $this->makeProduct($this->source, 'Widget', 'P1');
        $invoice = $this->makeInvoice($this->source, ['customer_id' => $customer->id, 'invoice_type' => InvoiceType::SELL, 'amount' => 100, 'date' => '2023-06-01']);
        $this->addProductItem($invoice, $product);

        $targetCustomer = $this->makeCustomer($this->target, 'ACME');
        $this->makeProduct($this->target, 'Widget', 'P1');
        $this->makeInvoice($this->target, ['customer_id' => $targetCustomer->id, 'invoice_type' => InvoiceType::SELL, 'number' => 5, 'date' => '2023-07-01']);

        $result = FiscalYearTransferService::transferInvoice($invoice, $this->target->id, $this->user);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('تداخل دارد', implode(' ', $result['errors']));
        $this->assertCount(1, $this->targetInvoices());
    }

    public function test_return_invoice_transfer_creates_the_source_invoice_in_target_with_a_warning(): void
    {
        $customer = $this->makeCustomer($this->source, 'ACME');
        $product = $this->makeProduct($this->source, 'Widget', 'P1');

        $original = $this->makeInvoice($this->source, ['customer_id' => $customer->id, 'invoice_type' => InvoiceType::SELL, 'amount' => 100]);
        $this->addProductItem($original, $product);

        $returnInvoice = $this->makeInvoice($this->source, ['customer_id' => $customer->id, 'invoice_type' => InvoiceType::RETURN_SELL, 'amount' => 100, 'returned_invoice_id' => $original->id]);
        $this->addProductItem($returnInvoice, $product);

        $this->makeCustomer($this->target, 'ACME');
        $this->makeProduct($this->target, 'Widget', 'P1');

        $result = FiscalYearTransferService::transferInvoice($returnInvoice, $this->target->id, $this->user);
        $this->assertTrue($result['success'], json_encode($result));

        $targetInvoices = $this->targetInvoices();
        $this->assertCount(2, $targetInvoices);

        $newReturn = $targetInvoices->firstWhere('invoice_type', InvoiceType::RETURN_SELL);
        $newOriginal = $targetInvoices->firstWhere('invoice_type', InvoiceType::SELL);
        $this->assertNotNull($newOriginal);
        $this->assertSame($newOriginal->id, $newReturn->returned_invoice_id);

        $this->assertNotEmpty($result['warnings']);
        $this->assertStringContainsString((string) $original->number, implode(' ', $result['warnings']));
    }

    public function test_return_invoice_transfer_reuses_existing_source_invoice_in_target(): void
    {
        $customer = $this->makeCustomer($this->source, 'ACME');
        $product = $this->makeProduct($this->source, 'Widget', 'P1');

        $original = $this->makeInvoice($this->source, ['customer_id' => $customer->id, 'invoice_type' => InvoiceType::SELL, 'number' => 7000, 'amount' => 100]);
        $this->addProductItem($original, $product);

        $returnInvoice = $this->makeInvoice($this->source, ['customer_id' => $customer->id, 'invoice_type' => InvoiceType::RETURN_SELL, 'status' => InvoiceStatus::UNAPPROVED, 'amount' => 100, 'returned_invoice_id' => $original->id]);
        $this->addProductItem($returnInvoice, $product);

        $this->makeCustomer($this->target, 'ACME');
        $this->makeProduct($this->target, 'Widget', 'P1');

        $existingOriginal = $this->makeInvoice($this->target, [
            'customer_id' => Customer::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->first()->id,
            'invoice_type' => InvoiceType::SELL,
            'number' => 7000,
            'amount' => 100,
        ]);

        $result = FiscalYearTransferService::transferInvoice($returnInvoice, $this->target->id, $this->user);
        $this->assertTrue($result['success'], json_encode($result));

        $sellInvoices = Invoice::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->where('invoice_type', InvoiceType::SELL)->get();
        $this->assertCount(1, $sellInvoices, 'existing original must be reused, not duplicated');

        $newReturn = Invoice::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->where('invoice_type', InvoiceType::RETURN_SELL)->first();
        $this->assertSame($existingOriginal->id, $newReturn->returned_invoice_id);
        $this->assertEmpty($result['warnings'] ?? []);
    }

    public function test_transfer_document_rejects_a_document_linked_to_an_invoice(): void
    {
        $customer = $this->makeCustomer($this->source, 'ACME');
        $product = $this->makeProduct($this->source, 'Widget', 'P1');
        $subject = $this->makeSubject($this->source, '201', 'Purchases');

        $invoice = $this->makeInvoice($this->source, ['customer_id' => $customer->id, 'amount' => 100]);
        $this->addProductItem($invoice, $product);
        $document = $this->makeDocument($this->source, [[$subject, 100]], documentable: $invoice);
        $invoice->document_id = $document->id;
        $invoice->save();

        $this->makeCustomer($this->target, 'ACME');
        $this->makeProduct($this->target, 'Widget', 'P1');

        $result = FiscalYearTransferService::transferDocument($document, $this->target->id, $this->user);

        $this->assertFalse($result['success']);
        $this->assertNotEmpty($result['errors']);
        $this->assertCount(0, $this->targetInvoices());
        $this->assertSame(0, Document::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->count());
    }

    public function test_transfer_document_rejects_a_document_linked_to_an_ancillary_cost(): void
    {
        $customer = $this->makeCustomer($this->source, 'ACME');
        $product = $this->makeProduct($this->source, 'Widget', 'P1');
        $invoice = $this->makeInvoice($this->source, ['customer_id' => $customer->id, 'amount' => 100]);
        $this->addProductItem($invoice, $product);
        $ac = $this->makeAncillaryCost($this->source, $invoice, $product);
        $acDocument = $this->makeDocument($this->source, [], documentable: $ac);
        $ac->document_id = $acDocument->id;
        $ac->save();

        $this->makeCustomer($this->target, 'ACME');
        $this->makeProduct($this->target, 'Widget', 'P1');

        $result = FiscalYearTransferService::transferDocument($acDocument, $this->target->id, $this->user);

        $this->assertFalse($result['success']);
        $this->assertNotEmpty($result['errors']);
        $this->assertCount(0, $this->targetAncillaryCosts());
        $this->assertSame(0, Document::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->count());
    }

    public function test_document_transfer_endpoint_rejects_same_fiscal_year(): void
    {
        $cash = $this->makeSubject($this->source, '101', 'Cash');
        $document = $this->makeDocument($this->source, [[$cash, 100]]);

        $response = $this->post(route('documents.transfer', $document), ['target_fiscal_year_id' => $this->source->id, 'transaction_ids' => $document->transactions()->pluck('id')->all()]);

        $response->assertSessionHas('error');
        $this->assertSame(0, Document::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->count());
    }

    public function test_document_transfer_endpoint_succeeds_and_flashes_success(): void
    {
        $cash = $this->makeSubject($this->source, '101', 'Cash');
        $document = $this->makeDocument($this->source, [[$cash, 100]]);

        $response = $this->post(route('documents.transfer', $document), ['target_fiscal_year_id' => $this->target->id, 'transaction_ids' => $document->transactions()->pluck('id')->all()]);

        $response->assertSessionHas('success');
        $this->assertSame(1, Document::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->count());
    }

    public function test_invoice_transfer_endpoint_flashes_errors_on_missing_dependency(): void
    {
        $customer = $this->makeCustomer($this->source, 'ACME');
        $product = $this->makeProduct($this->source, 'Widget', 'P1');
        $invoice = $this->makeInvoice($this->source, ['customer_id' => $customer->id, 'amount' => 100]);
        $this->addProductItem($invoice, $product);

        $response = $this->post(route('invoices.transfer', $invoice), ['target_fiscal_year_id' => $this->target->id]);

        $response->assertSessionHasErrors();
        $this->assertCount(0, $this->targetInvoices());
    }

    public function test_invoice_transfer_endpoint_succeeds(): void
    {
        $customer = $this->makeCustomer($this->source, 'ACME');
        $product = $this->makeProduct($this->source, 'Widget', 'P1');
        $invoice = $this->makeInvoice($this->source, ['customer_id' => $customer->id, 'amount' => 100]);
        $this->addProductItem($invoice, $product);

        $this->makeCustomer($this->target, 'ACME');
        $this->makeProduct($this->target, 'Widget', 'P1');

        $response = $this->post(route('invoices.transfer', $invoice), ['target_fiscal_year_id' => $this->target->id]);

        $response->assertSessionHas('success');
        $this->assertCount(1, $this->targetInvoices());
    }

    public function test_document_transfer_endpoint_rejects_a_linked_document(): void
    {
        $customer = $this->makeCustomer($this->source, 'ACME');
        $product = $this->makeProduct($this->source, 'Widget', 'P1');
        $subject = $this->makeSubject($this->source, '201', 'Purchases');
        $invoice = $this->makeInvoice($this->source, ['customer_id' => $customer->id, 'amount' => 100]);
        $this->addProductItem($invoice, $product);
        $document = $this->makeDocument($this->source, [[$subject, 100]], documentable: $invoice);

        $this->makeCustomer($this->target, 'ACME');
        $this->makeProduct($this->target, 'Widget', 'P1');

        $response = $this->post(route('documents.transfer', $document), ['target_fiscal_year_id' => $this->target->id, 'transaction_ids' => $document->transactions()->pluck('id')->all()]);

        $response->assertSessionHasErrors();
        $this->assertSame(0, Document::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->count());
    }

    public function test_document_transfer_endpoint_forbids_a_target_fiscal_year_the_user_cannot_access(): void
    {
        $foreign = FiscalYear::factory()->create(['year' => 1404]);
        $foreign->users()->detach($this->user);
        $cash = $this->makeSubject($this->source, '101', 'Cash');
        $document = $this->makeDocument($this->source, [[$cash, 100]]);

        $response = $this->post(route('documents.transfer', $document), ['target_fiscal_year_id' => $foreign->id, 'transaction_ids' => $document->transactions()->pluck('id')->all()]);

        $response->assertForbidden();
        $this->assertSame(0, Document::withoutGlobalScopes()->where('fiscal_year_id', $foreign->id)->count());
    }

    public function test_invoice_transfer_endpoint_forbids_a_target_fiscal_year_the_user_cannot_access(): void
    {
        $foreign = FiscalYear::factory()->create(['year' => 1404]);
        $foreign->users()->detach($this->user);
        $customer = $this->makeCustomer($this->source, 'ACME');
        $product = $this->makeProduct($this->source, 'Widget', 'P1');
        $invoice = $this->makeInvoice($this->source, ['customer_id' => $customer->id, 'amount' => 100]);
        $this->addProductItem($invoice, $product);

        $response = $this->post(route('invoices.transfer', $invoice), ['target_fiscal_year_id' => $foreign->id]);

        $response->assertForbidden();
        $this->assertCount(0, Invoice::withoutGlobalScopes()->where('fiscal_year_id', $foreign->id)->get());
    }

    public function test_transfer_rejects_a_closed_source_or_target_year_without_writing(): void
    {
        $cash = $this->makeSubject($this->source, '101', 'Cash');
        $document = $this->makeDocument($this->source, [[$cash, 100]]);

        $this->source->update(['closed_at' => now()]);
        $result = FiscalYearTransferService::transferDocument($document, $this->target->id, $this->user);

        $this->assertFalse($result['success']);
        $this->assertContains(__('This fiscal year is already closed.'), $result['errors']);
        $this->assertSame(0, Document::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->count());

        $this->source->update(['closed_at' => null]);
        $this->target->update(['closed_at' => now()]);
        $result = FiscalYearTransferService::transferDocument($document, $this->target->id, $this->user);

        $this->assertFalse($result['success']);
        $this->assertContains(__('This fiscal year is already closed.'), $result['errors']);
        $this->assertSame(0, Document::withoutGlobalScopes()->where('fiscal_year_id', $this->target->id)->count());
    }
}
