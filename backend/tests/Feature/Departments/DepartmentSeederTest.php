<?php

namespace Tests\Feature\Departments;

use App\Enums\RequestStatus;
use App\Models\Department;
use App\Models\PurchaseRequest;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\DepartmentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class DepartmentSeederTest extends TestCase
{
    use RefreshDatabase;

    private const EMPLOYEE = 'employee@procurement.test';

    /** @return list<string> */
    private function names(): array
    {
        return Department::query()->orderBy('name')->pluck('name')->all();
    }

    /** @return array<string, ?string> department name by email */
    private function departments(): array
    {
        return User::query()->with('department')->orderBy('id')->get()
            ->mapWithKeys(fn (User $user) => [$user->email => $user->department?->name])->all();
    }

    public function test_the_default_seeder_fills_an_empty_database(): void
    {
        foreach (['once', 'twice'] as $run) {
            $this->seed(DatabaseSeeder::class);

            $this->assertSame(['IT', 'Marketing', 'Operations'], $this->names(), $run);
            $this->assertSame([
                self::EMPLOYEE => 'Operations',
                'procurement@procurement.test' => null,
                'manager@procurement.test' => null,
                'manager2@procurement.test' => null,
                'finance@procurement.test' => null,
            ], $this->departments(), $run);
        }
    }

    public function test_after_the_migration_it_moves_the_dev_employee_and_leaves_general_and_its_requests(): void
    {
        $general = Department::factory()->create(['name' => 'General']);
        $employee = User::factory()->employee()->create(['email' => self::EMPLOYEE, 'department_id' => $general->id]);
        $other = User::factory()->employee()->create(['department_id' => $general->id]);
        $request = $this->requestIn(RequestStatus::Submitted, $employee);

        $this->seed(DatabaseSeeder::class);

        $this->assertSame(['General', 'IT', 'Marketing', 'Operations'], $this->names());
        $this->assertSame('Operations', $employee->refresh()->department->name);
        $this->assertSame($general->id, $other->refresh()->department_id);
        $this->assertSame($general->id, $request->refresh()->department_id);
    }

    public function test_demo_requests_belong_to_the_dev_employees_department(): void
    {
        $this->seed([DatabaseSeeder::class, DemoDataSeeder::class]);

        $this->assertSame(
            [Department::query()->where('name', 'Operations')->sole()->id],
            PurchaseRequest::query()->distinct()->pluck('department_id')->all(),
        );
    }

    public function test_it_refuses_to_run_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->expectException(RuntimeException::class);
        $this->app->call([new DepartmentSeeder, 'run']);
    }
}
