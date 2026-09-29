<?php

namespace App\Http\Requests\Concerns;

use Illuminate\Validation\Validator;

/**
 * A PATCH must name at least one field. Reported on every field, like required_without_all,
 * but independent of values, so a PATCH may still set a nullable field to null.
 */
trait RequiresOneFieldOnPatch
{
    /** @return array<int, callable> */
    public function after(): array
    {
        return [function (Validator $validator) {
            if (! $this->isMethod('PATCH') || array_intersect(static::PATCHABLE, array_keys($this->all())) !== []) {
                return;
            }

            foreach (static::PATCHABLE as $field) {
                $validator->errors()->add($field, 'Provide at least one field to change.');
            }
        }];
    }
}
