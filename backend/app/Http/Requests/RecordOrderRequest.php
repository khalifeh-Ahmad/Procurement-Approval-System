<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Input shape only (-> 422 VALIDATION_FAILED). Whether an order can be recorded, whether previous_order_id is still
 * the newest record confirmed as an error (409), and whether placed_on is before the day of the final approval
 * (422) are checked under the row lock in RecordOrder.
 *
 * previous_order_id must be sent, as null when the caller saw no record confirmed as an error. Dates are UTC days.
 */
class RecordOrderRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'placed_on' => ['bail', 'required', 'string', 'date_format:Y-m-d', 'before_or_equal:'.now()->utc()->toDateString()],
            'previous_order_id' => ['present', 'nullable', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'placed_on.date_format' => 'The date must be a calendar date in the form YYYY-MM-DD.',
            'placed_on.before_or_equal' => 'The date must not be after today (UTC).',
        ];
    }
}
