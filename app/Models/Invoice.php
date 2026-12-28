<?php

namespace App\Models;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\MoadianStatus;
use App\Enums\PaymentStatus;
use App\Models\Scopes\FiscalYearScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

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

    protected $hidden = ['transferred_from_invoice_id'];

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

    public function showRouteParameters(): array
    {
        return ['invoice_type' => $this->invoice_type->valueName(), 'invoice' => $this];
    }

    public function document()
    {
        return $this->belongsTo(Document::class, 'document_id');
    }

    public function inventoryAdjustment(): HasOne
    {
        return $this->hasOne(InventoryAdjustment::class)->oldestOfMany();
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

    public function inventoryAdjustments(): HasMany
    {
        return $this->hasMany(InventoryAdjustment::class)->orderBy('id');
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

    public function hasPendingMoadianSubmission(): bool
    {
        return $this->pendingMoadianHistory() !== null;
    }

    public function pendingMoadianHistory(): ?MoadianHistory
    {
        return $this->moadianHistories()->where('data->submissionPending', true)->where('data->status', MoadianStatus::UNKNOWN->value)->latest('id')->first();
    }

    public function moadianHistories()
    {
        return $this->hasMany(MoadianHistory::class, 'invoice_id');
    }

    public function isSentToMoadian(): bool
    {
        return $this->moadianHistories->contains(function ($history) {
            $status = MoadianStatus::fromData($history->data['status'] ?? null);

            return $status === MoadianStatus::SUCCESS || $status === MoadianStatus::UNKNOWN;
        });
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'invoice_id');
    }

    public function postedPayments(): HasMany
    {
        return $this->payments()->whereNotNull('document_id')->where(fn ($query) => $query->where('status', PaymentStatus::APPROVED)->orWhereNotNull('cheque_id'));
    }

    public function approvedAncillaryCosts(): HasMany
    {
        return $this->ancillaryCosts()->where('status', InvoiceStatus::APPROVED);
    }

    /** The Moadian tax number to print, or null when the latest submission failed and the number was never accepted. */
    public function issuedTaxId(): ?string
    {
        $status = MoadianStatus::fromData($this->latestMoadianHistory?->data['status'] ?? null);

        return $status === MoadianStatus::FAILED ? null : ($this->taxID ?: null);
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
