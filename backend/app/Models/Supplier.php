<?php

namespace App\Models;

use Database\Factories\SupplierFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** A supplier record, maintained by Procurement. Not business-audited (API contract §7). */
class Supplier extends Model
{
    /** @use HasFactory<SupplierFactory> */
    use HasFactory;

    // Only the validated supplier fields; ids and timestamps are never taken from input.
    protected $fillable = ['name', 'contact_details'];

    /** Non-numeric ids are a 404 (MySQL would otherwise compare '5abc' as 5). */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        return ctype_digit((string) $value) ? static::query()->whereKey((int) $value)->first() : null;
    }
}
