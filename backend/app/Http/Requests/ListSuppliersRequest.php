<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** `GET /api/suppliers?search=&page=`: the search matches any part of the name. */
class ListSuppliersRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:'.config('procurement.limits.supplier_name')],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
