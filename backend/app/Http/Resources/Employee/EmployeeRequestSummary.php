<?php

namespace App\Http\Resources\Employee;

use App\Http\Resources\Concerns\FormatsDates;
use App\Models\PurchaseRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Employee list row. Explicit allow-list: add a field here only if an Employee may see it
 * (AC6.2, D11). Never quotation, supplier, amount, selection or recommendation data.
 *
 * @mixin PurchaseRequest
 */
class EmployeeRequestSummary extends JsonResource
{
    use FormatsDates;

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'status' => $this->status->value,
            'currency' => $this->currency,
            'created_at' => $this->iso($this->created_at),
            'updated_at' => $this->iso($this->updated_at),
        ];
    }
}
