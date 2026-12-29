<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One line of an order: a frozen copy of a requested item. received_quantity is NULL until the order is closed. */
class PurchaseOrderItem extends Model
{
    public $timestamps = false;

    // Nothing is mass-assignable: the actions set every column explicitly.
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'received_quantity' => 'integer',
        ];
    }
}
