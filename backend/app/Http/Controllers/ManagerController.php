<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Http\JsonResponse;

/** Procurement's choice of Manager when forwarding or reassigning: every MANAGER user, id and name only. */
class ManagerController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $managers = User::query()->where('role', Role::Manager->value)->orderBy('name')->orderBy('id')->get(['id', 'name']);

        return new JsonResponse(['data' => $managers->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name])->all()]);
    }
}
