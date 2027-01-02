<?php

namespace App\Models;

use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An order Procurement has placed with the supplier, as they recorded it: a frozen copy of the selected quotation.
 * Staff-only. Created only by RecordOrder, never deleted; only its status changes afterwards. Who recorded it,
 * and who asked for or answered a correction or cancellation, is in the audit log.
 */
class PurchaseOrder extends Model
{
    public $timestamps = false;

    // Nothing is mass-assignable: the actions set every column explicitly.
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            // Money is a decimal string ("2950.00"), never a float.
            'total_amount' => 'decimal:2',
            'status' => OrderStatus::class,
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class)->orderBy('id');
    }
}
