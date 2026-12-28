<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** `GET /api/budgets?year=&page=`: without a year, the budgets of every year. */
class ListBudgetsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'year' => ['bail', 'sometimes', 'string', 'digits:4'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
        ];
    }
}
