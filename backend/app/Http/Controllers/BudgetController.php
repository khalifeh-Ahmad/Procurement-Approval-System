<?php

namespace App\Http\Controllers;

use App\Actions\ChangeBudgetAmount;
use App\Actions\CreateBudget;
use App\Http\Requests\ChangeBudgetAmountRequest;
use App\Http\Requests\CreateBudgetRequest;
use App\Http\Requests\ListBudgetsRequest;
use App\Http\Resources\BudgetResource;
use App\Models\Budget;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/** Finance-only budgets (role middleware -> 403). Only the amount can change; no endpoint deletes a budget. */
class BudgetController extends Controller
{
    /** Paginated, newest year first; page links keep `year`. */
    public function index(ListBudgetsRequest $request): AnonymousResourceCollection
    {
        return BudgetResource::collection(
            Budget::query()
                ->select('budgets.*')
                ->join('departments', 'departments.id', '=', 'budgets.department_id')
                ->with('department')
                ->when($request->validated('year'), fn ($query, $year) => $query->where('budget_year', (int) $year))
                ->orderByDesc('budget_year')
                ->orderBy('departments.name')
                ->orderBy('currency')
                ->paginate(config('procurement.limits.page_size'))
                ->withQueryString()
        );
    }

    public function show(Budget $budget): JsonResource
    {
        return BudgetResource::detail($budget);
    }

    public function store(CreateBudgetRequest $request, CreateBudget $action): JsonResponse
    {
        $budget = $action->handle($request->user(), $request->validated());

        return BudgetResource::detail($budget)
            ->response()
            ->setStatusCode(201)
            ->header('Location', url("/api/budgets/{$budget->id}"));
    }

    public function update(ChangeBudgetAmountRequest $request, Budget $budget, ChangeBudgetAmount $action): JsonResource
    {
        return BudgetResource::detail($action->handle($budget, $request->user(), $request->validated()));
    }
}
