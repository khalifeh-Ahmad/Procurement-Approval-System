<?php

namespace App\Actions\Concerns;

use App\Models\PurchaseRequest;

/** Shared by CreateDraft and ReplaceDraft: writes draft fields and replaces the item list. */
trait WritesDraftContent
{
    /** @param  array<string, mixed>  $data  validated input; only keys present are applied */
    private function applyFields(PurchaseRequest $request, array $data): void
    {
        foreach (['title', 'justification', 'currency'] as $field) {
            if (array_key_exists($field, $data)) {
                $request->{$field} = $data[$field];
            }
        }
    }

    /** @param  array<int, array{description?: ?string, quantity?: ?int}>  $items */
    private function replaceItems(PurchaseRequest $request, array $items): void
    {
        $request->items()->delete();

        $request->items()->createMany(array_map(fn (array $item) => [
            'description' => $item['description'] ?? null,
            'quantity' => $item['quantity'] ?? null,
        ], $items));
    }
}
