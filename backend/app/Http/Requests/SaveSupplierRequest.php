<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RequiresOneFieldOnPatch;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST creates a supplier (name required). PATCH changes any subset of the fields, but at least one.
 * Whitespace-only names become null (TrimStrings + ConvertEmptyStringsToNull) and fail "required".
 */
class SaveSupplierRequest extends FormRequest
{
    use RequiresOneFieldOnPatch;

    protected const PATCHABLE = ['name', 'contact_details'];

    public function rules(): array
    {
        $limits = config('procurement.limits');
        $presence = $this->isMethod('PATCH') ? ['sometimes'] : [];

        return [
            'name' => [...$presence, 'required', 'string', 'max:'.$limits['supplier_name']],
            'contact_details' => ['sometimes', 'nullable', 'string', 'max:'.$limits['contact_details']],
        ];
    }
}
