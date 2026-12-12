<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;

class CorrectReceiptRequest extends InventoryRequest
{
    /**
     * Validate receipt inputs; the service calculates and snapshots conversion factors.
     */
    public function rules(): array
    {
        $today = CarbonImmutable::now('Asia/Manila')->toDateString();

        return [
            'request_key' => ['required', 'uuid'],
            'flower_id' => ['prohibited'],
            'quantity' => ['required', 'integer', 'min:1', 'max:4294967295'],
            'unit' => ['required', Rule::in(['Stem', 'Bunch', 'Bundle', 'Box', 'Bouquet'])],
            'stems_per_bouquet' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'received' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'remarks' => ['required', 'string', 'max:5000'],
            'factor' => ['prohibited'],
        ];
    }
}
