<?php

namespace App\Http\Resources\Staff;

use App\Http\Resources\Concerns\FormatsDates;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A quotation inside the staff request detail. Staff-only (AC6.2). @mixin \App\Models\Quotation */
class QuotationResource extends JsonResource
{
    use FormatsDates;

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'supplier_id' => $this->supplier_id,
            // The snapshot taken when the supplier was chosen, not the supplier's current name.
            'supplier_name' => $this->supplier_name,
            'total_amount' => $this->total_amount,
            'currency' => $this->currency,
            'updated_at' => $this->iso($this->updated_at),
        ];
    }
}
