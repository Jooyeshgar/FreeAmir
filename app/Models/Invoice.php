<?php

namespace App\Models;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\MoadianStatus;
use App\Models\Scopes\FiscalYearScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Invoice extends Model
{
    use HasFactory;

    public $timestamps = true;

    protected $fillable = [
        'number',
        'external_reference_id',
        'date',
        'document_id',
        'customer_id',
        'creator_id',
        'subtraction',
        'tax',
        'ship_date',
        'ship_via',
        'description',
        'invoice_type',
        'status',
        'active',
        'vat',
        'amount',
        'title',
        'returned_invoice_id',
        'fiscal_year_id',
        'warehouse_id',
        'taxID',
    ];

    protected $casts = [
        'invoice_type' => InvoiceType::class,
        'status' => InvoiceStatus::class,
        'date' => 'date',
        'ship_date' => 'date',
        'active' => 'boolean',
        'is_bookmarked' => 'boolean',
    ];

    public static function booted(): void
    {
        static::addGlobalScope(new FiscalYearScope);
        static::creating(function ($model) {
            $model->fiscal_year_id = getActiveFiscalYear();
        });
    }

    public function document()
    {
        return $this->belongsTo(Document::class, 'document_id');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function fiscalYear()
    {
        return $this->belongsTo(FiscalYear::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function items()
    {
        return $this->hasMany(InvoiceItem::class, 'invoice_id');
    }

    public function scopeNormalInventoryMovements(Builder $query): void
    {
        $query->where('invoice_type', '!=', InvoiceType::BEGINNING_INVENTORY)
            ->whereHas('items', fn ($items) => $items->where('itemable_type', Product::class));
    }

    public function ancillaryCosts()
    {
        return $this->hasMany(AncillaryCost::class, 'invoice_id');
    }

    public function moadianReferenceNumber(): ?string
    {
        foreach ($this->moadianHistories()->orderByDesc('id')->get() as $history) {
            $referenceNumber = $history->data['referenceNumber'] ?? null;
            if (is_string($referenceNumber) && trim($referenceNumber) !== '') {
                return $referenceNumber;
            }
        }

        return null;
    }

    /**
     * Whether Moadian holds (SUCCESS) or may hold (UNKNOWN) this invoice's data.
     * Such invoices must not be edited, deleted or reversed in accounting.
     */
    public function isSentToMoadian(): bool
    {
        return $this->hasMoadianHistoryWithStatus(static fn (?MoadianStatus $status) => $status?->isSent() === true);
    }

    /** Resending to Moadian is only refused once a SUCCESS history exists. */
    public function hasMoadianSuccess(): bool
    {
        return $this->hasMoadianHistoryWithStatus(static fn (?MoadianStatus $status) => $status?->isSuccess() === true);
    }

    private function hasMoadianHistoryWithStatus(callable $matches): bool
    {
        $histories = $this->relationLoaded('moadianHistories') ? $this->moadianHistories : $this->moadianHistories()->get();

        return $histories->contains(fn ($history) => $matches(MoadianStatus::fromHistory($history->data ?? [])));
    }

    /** Read current history after acquiring the invoice row lock in the same transaction. */
    public function loadLockedMoadianHistories(): self
    {
        return $this->load(['moadianHistories' => fn ($query) => $query->lockForUpdate()]);
    }

    public function moadianHistories()
    {
        return $this->hasMany(MoadianHistory::class, 'invoice_id');
    }

    public function payments()
    {
        return $this->hasMany(Payment::class, 'invoice_id');
    }

    public function latestMoadianHistory()
    {
        return $this->hasOne(MoadianHistory::class, 'invoice_id')->latestOfMany();
    }

    public function returnedInvoice()
    {
        return $this->belongsTo(Invoice::class, 'returned_invoice_id');
    }

    /**
     * Return invoice for the current returned invoice (If it is returned). e.g. sell -> return sell
     */
    public function getReturnInvoice()
    {
        return Invoice::where('returned_invoice_id', $this->id)->whereNot('invoice_type', InvoiceType::VOID)->get();
    }

    /**
     *  Returned invoice for the current return invoice. e.g. return sell -> sell
     */
    public function getReturnedInvoice()
    {
        return Invoice::whereNot('invoice_type', InvoiceType::VOID)->find($this->returned_invoice_id);
    }

    /**
     * Void invoice for the current voided invoice (If it is voided). e.g. sell -> void
     */
    public function voidInvoice()
    {
        return $this->hasOne(Invoice::class, 'returned_invoice_id')->where('invoice_type', InvoiceType::VOID);
    }

    /**
     *  The original invoice that was voided by this void invoice (if any). Example: void -> sell
     */
    public function voidedInvoice()
    {
        return $this->belongsTo(Invoice::class, 'returned_invoice_id')->where('invoice_type', '!=', InvoiceType::VOID);
    }
}
