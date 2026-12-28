<?php

namespace Tests\Feature\Departments;

use App\Enums\RequestStatus;
use App\Models\Department;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * What MySQL itself refuses about departments, whatever the code does: 3819 is a CHECK, 1452 a missing
 * foreign key target, 1451 a row still referenced, 1062 a duplicate.
 */
class DepartmentBackstopTest extends TestCase
{
    use RefreshDatabase;

    /** MySQL error number of the refused statement. */
    private function refusal(callable $write): int
    {
        try {
            $write();
        } catch (QueryException $e) {
            return $e->errorInfo[1];
        }

        $this->fail('The database accepted the row.');
    }

    private function writeRequest(PurchaseRequest $request, ?int $department): void
    {
        DB::table('purchase_requests')->where('id', $request->id)->update(['department_id' => $department]);
    }

    private function writeUser(User $user, array $columns): void
    {
        DB::table('users')->where('id', $user->id)->update($columns);
    }

    public function test_an_employee_must_have_a_department_and_other_roles_need_none(): void
    {
        $employee = $this->employee();
        $this->assertSame(3819, $this->refusal(fn () => $this->writeUser($employee, ['department_id' => null])));

        foreach ([$this->procurement(), $this->manager()] as $staff) {
            $this->assertNull($staff->department_id);
            $this->assertSame(3819, $this->refusal(fn () => $this->writeUser($staff, ['role' => 'EMPLOYEE'])));
            $this->writeUser($staff, ['department_id' => $employee->department_id]); // allowed
        }
    }

    public function test_a_draft_has_no_department_and_a_submitted_request_has_one(): void
    {
        $department = Department::factory()->create();

        $this->assertSame(3819, $this->refusal(fn () => $this->writeRequest($this->requestIn(RequestStatus::Draft), $department->id)));
        $this->assertSame(3819, $this->refusal(fn () => $this->writeRequest($this->requestIn(RequestStatus::Submitted), null)));
    }

    public function test_a_later_request_may_have_a_department_or_none(): void
    {
        foreach ([RequestStatus::PendingApproval, RequestStatus::Approved, RequestStatus::Rejected] as $status) {
            $request = $this->requestIn($status);
            $department = DB::table('purchase_requests')->where('id', $request->id)->value('department_id');
            $this->assertNotNull($department);

            $this->writeRequest($request, null);
            $this->writeRequest($request, $department);
        }
    }

    public function test_the_department_must_exist(): void
    {
        $this->assertSame(1452, $this->refusal(fn () => $this->writeRequest($this->requestIn(RequestStatus::Submitted), 999999)));
        $this->assertSame(1452, $this->refusal(fn () => $this->writeUser($this->employee(), ['department_id' => 999999])));
    }

    public function test_a_department_in_use_cannot_be_deleted(): void
    {
        $delete = fn (int $id) => fn () => DB::table('departments')->where('id', $id)->delete();

        $employee = $this->employee();
        $this->assertSame(1451, $this->refusal($delete($employee->department_id)), 'used by a user');

        // The owner has moved on; only the request still refers to it.
        $request = $this->requestIn(RequestStatus::Submitted, $employee);
        $this->writeUser($employee, ['department_id' => Department::factory()->create()->id]);
        $this->assertSame(1451, $this->refusal($delete($request->department_id)), 'used by a request');
    }

    public function test_department_names_are_unique(): void
    {
        Department::factory()->create(['name' => 'Operations']);

        $this->assertSame(1062, $this->refusal(fn () => Department::factory()->create(['name' => 'Operations'])));
    }
}
