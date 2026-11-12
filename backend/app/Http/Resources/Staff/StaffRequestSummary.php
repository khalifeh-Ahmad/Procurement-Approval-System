<?php

namespace App\Http\Resources\Staff;

use App\Http\Resources\Concerns\FormatsDates;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Procurement/Manager list row (non-draft requests only). @mixin \App\Models\PurchaseRequest */
class StaffRequestSummary extends JsonResource
{
    use FormatsDates;

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'status' => $this->status->value,
            'currency' => $this->currency,
            'owner' => ['id' => $this->owner->id, 'name' => $this->owner->name],
            // The current responsible Manager; null before forwarding and on legacy requests.
            'assigned_manager' => $this->assignedManager === null ? null : ['id' => $this->assignedManager->id, 'name' => $this->assignedManager->name],
            'created_at' => $this->iso($this->created_at),
            'updated_at' => $this->iso($this->updated_at),
        ];
    }
}
