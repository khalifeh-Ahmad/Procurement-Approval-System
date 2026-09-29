<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A supplier's quotation for a SUBMITTED request. Created, edited and deleted only through the
 * quotation actions, which lock the parent request and bump its quotation_revision.
 */
class Quotation extends Model
{
    // Nothing is mass-assignable: the actions set every column explicitly.
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            // Money is a decimal string ("2950.00"), never a float.
            'total_amount' => 'decimal:2',
        ];
    }

    public function purchaseRequest(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequest::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}
