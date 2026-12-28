<?php

namespace App\Http\Controllers;

use App\Models\Department;
use Illuminate\Http\JsonResponse;

/** Finance's choice of department when creating a budget: every department, id and name only. */
class DepartmentController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $departments = Department::query()->orderBy('name')->get(['id', 'name']);

        return new JsonResponse(['data' => $departments->map(fn (Department $department) => ['id' => $department->id, 'name' => $department->name])->all()]);
    }
}
