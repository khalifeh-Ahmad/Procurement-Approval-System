<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RequiresOneFieldOnPatch;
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

    /**
     * Money is a decimal string (API contract §1, "2950.00"); JSON numbers are refused so no
     * float ever carries an amount. At most 10 integer digits and 2 decimals, so it fits
     * DECIMAL(12,2); no signs, exponents or thousands separators. `numeric` makes `gt:0`
     * compare the value, not the string length.
     */
    private const AMOUNT = '/^\d{1,10}(\.\d{1,2})?$/';

    public function rules(): array
    {
        $presence = $this->isMethod('PATCH') ? ['sometimes'] : [];

        return [
            'supplier_id' => [...$presence, 'required', 'integer', Rule::exists('suppliers', 'id')],
            'total_amount' => [...$presence, 'required', 'string', 'numeric', 'regex:'.self::AMOUNT, 'gt:0'],
            'currency' => [...$presence, 'required', 'string', Rule::in(config('procurement.currencies'))],
        ];
    }

    public function messages(): array
    {
        return [
            'total_amount.string' => 'The total amount must be a decimal string, for example "2950.00".',
            'total_amount.regex' => 'The total amount must be a positive decimal with at most 2 decimal places.',
            'total_amount.gt' => 'The total amount must be greater than zero.',
        ];
    }
}
