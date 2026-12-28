<?php

namespace Tests\Feature\Budgets;

use App\Enums\RequestStatus;
use App\Enums\Role;
use App\Models\Budget;
use App\Models\PurchaseRequest;
use App\Models\User;
use Database\Seeders\DevUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Who may use what: Finance only budgets and departments, every other role anything but those. */
class FinanceRoleTest extends TestCase
{
    use RefreshDatabase;

    /** What Finance may call; every other /api route must refuse it. */
    private const FINANCE_ROUTES = [
        'POST api/login', 'POST api/logout', 'GET api/me', 'GET api/currencies', 'GET api/testing/database',
        'GET api/departments', 'GET api/budgets', 'POST api/budgets', 'GET api/budgets/{budget}', 'PATCH api/budgets/{budget}',
    ];

    private const BUDGET_ENDPOINTS = [
        ['GET', '/api/departments'], ['GET', '/api/budgets'], ['POST', '/api/budgets'],
        ['GET', '/api/budgets/%s'], ['PATCH', '/api/budgets/%s'],
    ];

    public function test_only_finance_may_use_the_budget_endpoints(): void
    {
        $budget = Budget::factory()->create();
        $this->assertApiError($this->getJson('/api/budgets'), 401, 'UNAUTHENTICATED');

        foreach ([$this->employee(), $this->procurement(), $this->manager()] as $user) {
            foreach (self::BUDGET_ENDPOINTS as [$method, $path]) {
                // 403 even for ids that do not exist or are malformed: the role is decided first.
                foreach (str_contains($path, '%s') ? [$budget->id, 999999, 'abc'] : [''] as $id) {
                    $this->assertApiError($this->actingAs($user)->json($method, sprintf($path, $id)), 403, 'FORBIDDEN_ROLE');
                }
            }
        }

        $this->assertDatabaseCount('budgets', 1);
        $this->assertDatabaseCount('budget_changes', 0);
        $this->assertSame('50000.00', $budget->fresh()->amount);
    }

    public function test_finance_is_refused_on_every_other_endpoint(): void
    {
        $finance = $this->finance();
        $request = $this->requestIn(RequestStatus::Submitted);
        $refused = [];

        // From the route table, so an endpoint added without a role gate fails here.
        foreach (Route::getRoutes() as $route) {
            $method = $route->methods()[0];
            $name = $method.' '.$route->uri();
            if (! str_starts_with($route->uri(), 'api/') || in_array($name, self::FINANCE_ROUTES, true)) {
                continue;
            }

            foreach ([$request->id, 999999, 'abc'] as $id) {
                $this->assertApiError($this->actingAs($finance)->json($method, preg_replace('/\{\w+\}/', (string) $id, $route->uri())), 403, 'FORBIDDEN_ROLE');
            }
            $refused[] = $name;
        }

        $this->assertSame([], array_diff([
            'GET api/requests', 'GET api/requests/{purchaseRequest}', 'POST api/requests', 'PUT api/requests/{purchaseRequest}',
            'POST api/requests/{purchaseRequest}/submit', 'POST api/requests/{purchaseRequest}/quotations',
            'POST api/requests/{purchaseRequest}/forward', 'POST api/requests/{purchaseRequest}/assignment',
            'POST api/requests/{purchaseRequest}/approve', 'POST api/requests/{purchaseRequest}/reject',
            'GET api/overview', 'GET api/managers', 'GET api/suppliers', 'POST api/suppliers', 'PATCH api/suppliers/{supplier}',
        ], $refused));
    }

    public function test_finance_may_use_its_session_and_the_currency_list(): void
    {
        $finance = $this->finance();

        $this->actingAs($finance)->getJson('/api/me')->assertOk()->assertJsonPath('data.role', 'FINANCE');
        $this->actingAs($finance)->getJson('/api/currencies')->assertOk();
    }

    public function test_the_dev_finance_account_is_seeded_without_a_department(): void
    {
        $this->seed(DevUserSeeder::class);

        $user = User::query()->where('email', 'finance@procurement.test')->sole();
        $this->assertSame(['Dev Finance', Role::Finance, null], [$user->name, $user->role, $user->department_id]);
    }

    public function test_every_other_role_still_reads_requests(): void
    {
        $employee = $this->employee();
        $request = $this->requestIn(RequestStatus::Submitted, $employee);

        foreach ([$employee, $this->procurement(), $this->manager()] as $user) {
            $this->actingAs($user)->getJson('/api/requests')->assertOk()->assertJsonPath('meta.total', 1);
            $this->actingAs($user)->getJson("/api/requests/{$request->id}")->assertOk();
        }
    }

    public function test_finance_sees_no_request_even_without_the_route_gate(): void
    {
        // An Employee who became Finance: not even the requests they own.
        $user = $this->employee();
        foreach (RequestStatus::cases() as $status) {
            $this->requestIn($status, $user);
        }
        $this->assertSame(5, PurchaseRequest::query()->visibleTo($user)->count());

        DB::table('users')->where('id', $user->id)->update(['role' => 'FINANCE']);
        $finance = User::query()->findOrFail($user->id);

        $this->assertFalse($finance->role->isStaff());
        $this->assertSame(0, PurchaseRequest::query()->visibleTo($finance)->count());
    }

    public function test_staff_are_procurement_and_managers(): void
    {
        $this->assertSame([Role::Procurement, Role::Manager], array_values(array_filter(Role::cases(), fn (Role $role) => $role->isStaff())));
    }
}
