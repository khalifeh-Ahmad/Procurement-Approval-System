<?php

namespace App\Http\Controllers;

use App\Http\Requests\ListSuppliersRequest;
use App\Http\Requests\SaveSupplierRequest;
use App\Http\Resources\SupplierResource;
use App\Models\Supplier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Procurement-only supplier records (role middleware -> 403). Not business-audited, and editing
 * a supplier never touches existing quotations: they keep their supplier_name snapshot.
 */
class SupplierController extends Controller
{
    /** Paginated, ordered by name; `search` narrows it to names containing the text, so a picker can find any supplier. */
    public function index(ListSuppliersRequest $request): AnonymousResourceCollection
    {
        $search = trim((string) $request->validated('search'));

        return SupplierResource::collection(
            Supplier::query()
                // Escape LIKE wildcards so "%" or "_" match themselves, not everything.
                ->when($search !== '', fn ($query) => $query->where('name', 'like', '%'.addcslashes($search, '%_\\').'%'))
                ->orderBy('name')
                ->orderBy('id')
                ->paginate(config('procurement.limits.page_size'))
                ->withQueryString()
        );
    }

    public function store(SaveSupplierRequest $request): JsonResponse
    {
        $supplier = Supplier::query()->create($request->validated());

        return (new SupplierResource($supplier))->response()->setStatusCode(201);
    }

    public function update(SaveSupplierRequest $request, Supplier $supplier): JsonResource
    {
        $supplier->update($request->validated());

        return new SupplierResource($supplier);
    }
}
