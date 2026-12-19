<?php

namespace App\Http\Requests;

class UpdateInventoryAdjustmentRequest extends StoreInventoryAdjustmentRequest
{
    public function authorize(): bool
    {
        return ! $this->route('adjustment')->approved_at;
    }
}
