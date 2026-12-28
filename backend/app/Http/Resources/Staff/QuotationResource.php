<?php

namespace App\Http\Resources\Staff;

use App\Http\Resources\Concerns\FormatsDates;
use App\Models\Quotation;
use App\Support\ApprovalPolicy;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A quotation inside the staff request detail. Staff-only (AC6.2).
 *
 * @mixin Quotation
 */
class QuotationResource extends JsonResource
{
    use FormatsDates;

    /** @param  bool  $selectable  the request is SUBMITTED: this quotation may still be selected */
    public function __construct(Quotation $quotation, private bool $selectable)
    {
        parent::__construct($quotation);
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'supplier_id' => $this->supplier_id,
            // The snapshot taken when the supplier was chosen, not the supplier's current name.
            'supplier_name' => $this->supplier_name,
            'total_amount' => $this->total_amount,
            'currency' => $this->currency,
            // What forwarding with this quotation would need now, so the UI compares no money.
            'approval_levels_if_selected' => $this->selectable ? ApprovalPolicy::levelsFor($this->total_amount, $this->currency) : null,
            'updated_at' => $this->iso($this->updated_at),
        ];
    }
}
