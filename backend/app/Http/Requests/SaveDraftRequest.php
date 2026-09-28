<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates the *shape* of draft content only. A DRAFT may be empty or incomplete,
 * so every value is nullable; completeness is a submit-time rule (SubmitRequest).
 *
 * PUT (replace): every key must be present, and items fully replaces the list.
 * POST (create): the body is optional; any key given uses the same rules.
 */
class SaveDraftRequest extends FormRequest
{
    public function rules(): array
    {
        $presence = $this->isMethod('PUT') ? 'present' : 'sometimes';
        $limits = config('procurement.limits');

        return [
            'title' => [$presence, 'nullable', 'string', 'max:'.$limits['title']],
            'justification' => [$presence, 'nullable', 'string', 'max:'.$limits['justification']],
            'currency' => [$presence, 'nullable', 'string', Rule::in(config('procurement.currencies'))],
            'items' => [$presence, 'array', 'list', 'max:'.$limits['items']],
            'items.*' => ['array'],
            'items.*.description' => ['present', 'nullable', 'string', 'max:'.$limits['item_description']],
            'items.*.quantity' => ['present', 'nullable', 'integer', 'min:1', 'max:2147483647'],
        ];
    }
}
