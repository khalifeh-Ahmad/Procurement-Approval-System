<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RequiresOneFieldOnPatch;
use App\Support\Money;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Input shape only (-> 422 VALIDATION_FAILED). Whether the request is SUBMITTED (409) and whether
 * the currency matches the request's (422 CURRENCY_MISMATCH) are checked under the row lock.
 *
 * POST: every field required. PATCH: any subset, but at least one field.
 */
class SaveQuotationRequest extends FormRequest
{
    use RequiresOneFieldOnPatch;

    protected const PATCHABLE = ['supplier_id', 'total_amount', 'currency'];

    public function rules(): array
    {
        $presence = $this->isMethod('PATCH') ? ['sometimes'] : [];

        return [
            'supplier_id' => [...$presence, 'required', 'integer', Rule::exists('suppliers', 'id')],
            'total_amount' => [...$presence, 'required', ...Money::INPUT_RULES],
            'currency' => [...$presence, 'required', 'string', Rule::in(config('procurement.currencies'))],
        ];
    }

    public function messages(): array
    {
        return Money::inputMessages('total_amount', 'total amount');
    }
}
