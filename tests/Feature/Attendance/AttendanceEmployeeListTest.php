<?php

namespace Tests\Feature\Attendance;

use App\Models\Employee;
use App\Models\RoleSnapshot;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Light employee list for the Modificar screen. Reference "now": 2026-11-21 12:00.
 */
class AttendanceEmployeeListTest extends TestCase
{
    use BuildsAttendanceData;
    use RefreshDatabase;

    private const URL = '/api/attendance/employees';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-21 12:00:00'));
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
    }

    public function test_it_requires_the_edit_attendances_permission(): void
    {
        $this->createEmployee();
        $this->actingAsUserWith(['view-attendances']);

        $this->getJson(self::URL)->assertForbidden();
    }

    public function test_it_returns_the_light_shape(): void
    {
        $employee = $this->createEmployee();
        $employee->update(['second_name' => 'Maria']);
        $this->actingAsUserWith(['edit-attendances']);

        $response = $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('code', 'listed_attendance_employees')
            ->assertJsonPath('message', 'Empleados obtenidos correctamente')
            ->assertJsonCount(1, 'data');

        $this->assertSame([
            'id' => $employee->id,
            'num_employee' => 'E-0001',
            'ci' => 'V-10000001',
            'full_name' => 'Empleado Maria Prueba 1',
            'department_id' => $employee->position->department_id,
            'department_name' => 'Recursos Humanos',
            'retired' => false,
        ], $response->json('data.0'));
    }

    public function test_it_filters_by_department(): void
    {
        $this->createEmployee();
        $kitchenId = $this->useNewDepartment('2', 'Cocina');
        $cook = $this->createEmployee();
        $this->actingAsUserWith(['edit-attendances']);

        $response = $this->getJson(self::URL."?department_id={$kitchenId}")->assertOk();

        $this->assertSame([$cook->id], array_column($response->json('data'), 'id'));
        $this->assertSame('Cocina', $response->json('data.0.department_name'));
    }

    public function test_it_orders_by_department_code_then_employee_number(): void
    {
        $this->createEmployee(); // department "1"
        $this->useNewDepartment('10', 'Cocina');
        $cookB = $this->createEmployee();
        $cookA = $this->createEmployee();
        $cookB->update(['num_employee' => 'E-0900']);
        $cookA->update(['num_employee' => 'E-0100']);
        $this->useNewDepartment('2', 'Bar');
        $this->createEmployee();
        $this->actingAsUserWith(['edit-attendances']);

        $response = $this->getJson(self::URL)->assertOk();

        // Natural order: "1", "2", "10" (not "1", "10", "2")
        $this->assertSame(
            ['Recursos Humanos', 'Bar', 'Cocina', 'Cocina'],
            array_column($response->json('data'), 'department_name')
        );
        $this->assertSame(['E-0100', 'E-0900'], array_column(array_slice($response->json('data'), 2), 'num_employee'));
    }

    public function test_it_includes_retired_employees_with_the_flag(): void
    {
        $active = $this->createEmployee();
        $this->createEmployeePeriod($active, '2025-01-01');
        $retired = $this->createEmployee();
        $this->createEmployeePeriod($retired, '2025-01-01', '2026-11-10');
        $retiresToday = $this->createEmployee();
        $this->createEmployeePeriod($retiresToday, '2025-01-01', '2026-11-21');
        $retiresLater = $this->createEmployee();
        $this->createEmployeePeriod($retiresLater, '2025-01-01', '2026-12-15');
        $withoutPeriod = $this->createEmployee();
        $this->actingAsUserWith(['edit-attendances']);

        $response = $this->getJson(self::URL)->assertOk();

        $flags = array_column($response->json('data'), 'retired', 'id');
        $this->assertSame([
            $active->id => false,
            $retired->id => true,
            $retiresToday->id => true,
            $retiresLater->id => false,
            $withoutPeriod->id => false,
        ], $flags);
    }

    public function test_it_is_limited_to_the_user_allowed_departments(): void
    {
        $this->createEmployee();
        $kitchenId = $this->useNewDepartment('2', 'Cocina');
        $cook = $this->createEmployee();
        $user = $this->actingAsUserWith(['edit-attendances']);

        // Same mechanism as GET /api/employees: the role snapshot departments of the user's employee
        $supervisor = $this->createEmployee();
        $supervisor->forceFill(['user_id' => $user->id])->save();
        RoleSnapshot::create([
            'role_id' => Role::findOrCreate('supervisor', 'sanctum')->id,
            'employee_id' => $supervisor->id,
            'role_name' => 'supervisor',
            'permissions' => [],
            'departments' => [$kitchenId],
        ]);

        $response = $this->getJson(self::URL)->assertOk();

        $this->assertSame([$cook->id, $supervisor->id], array_column($response->json('data'), 'id'));
    }

    public function test_access_uses_the_own_department_while_rows_use_the_position_department(): void
    {
        $hr = $this->createEmployee();
        $hrId = $hr->department_id;
        $kitchenId = $this->useNewDepartment('2', 'Cocina');
        $cook = $this->createEmployee();
        // Kitchen position, but the employee's own department is Recursos Humanos
        $mixed = $this->createEmployee();
        $mixed->update(['department_id' => $hrId]);

        // Snapshot [Cocina] wins over the user's own department (Recursos Humanos); the mixed employee is not visible
        $kitchenUser = $this->actingAsUserWith(['edit-attendances']);
        $kitchenSupervisor = $this->linkEmployee($kitchenUser, $hrId, [$kitchenId]);

        $response = $this->getJson(self::URL)->assertOk();

        $this->assertSame([$cook->id], array_column($response->json('data'), 'id'));

        // Snapshot [Recursos Humanos]: the mixed employees (including the first supervisor) are visible,
        // listed under their position's department
        $hrUser = $this->actingAsUserWith(['edit-attendances'], 'otro');
        $this->linkEmployee($hrUser, $kitchenId, [$hrId]);

        $response = $this->getJson(self::URL)->assertOk();

        $this->assertSame([$hr->id, $mixed->id, $kitchenSupervisor->id], array_column($response->json('data'), 'id'));
        $this->assertSame($kitchenId, $response->json('data.1.department_id'));
        $this->assertSame('Cocina', $response->json('data.1.department_name'));
    }

    public function test_empty_snapshot_departments_fall_back_to_the_user_own_department(): void
    {
        $this->createEmployee(); // Recursos Humanos
        $kitchenId = $this->useNewDepartment('2', 'Cocina');
        $cook = $this->createEmployee();
        $user = $this->actingAsUserWith(['edit-attendances']);
        $supervisor = $this->linkEmployee($user, $kitchenId, []);

        $response = $this->getJson(self::URL)->assertOk();

        $this->assertSame([$cook->id, $supervisor->id], array_column($response->json('data'), 'id'));
    }

    public function test_a_user_without_employee_is_not_limited(): void
    {
        $hr = $this->createEmployee();
        $this->useNewDepartment('2', 'Cocina');
        $cook = $this->createEmployee();
        $this->actingAsUserWith(['edit-attendances']);

        $response = $this->getJson(self::URL)->assertOk();

        $this->assertSame([$hr->id, $cook->id], array_column($response->json('data'), 'id'));
    }

    public function test_it_rejects_an_invalid_department(): void
    {
        $this->actingAsUserWith(['edit-attendances']);

        $this->getJson(self::URL.'?department_id=abc')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['department_id' => 'El departamento no es válido.']);

        $this->getJson(self::URL.'?department_id=999999')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['department_id' => 'El departamento seleccionado no existe.']);
    }

    private function actingAsUserWith(array $permissions, string $username = 'rrhh'): User
    {
        $user = User::create([
            'username' => $username,
            'password' => Hash::make('secret-password'),
        ]);

        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        $user->givePermissionTo($permissions);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Sanctum::actingAs($user);

        return $user;
    }

    /**
     * Links a new employee to the user, with its own department and role snapshot departments.
     *
     * @param  array<int, int>  $snapshotDepartments
     */
    private function linkEmployee(User $user, int $ownDepartmentId, array $snapshotDepartments): Employee
    {
        $employee = $this->createEmployee();
        $employee->forceFill(['user_id' => $user->id, 'department_id' => $ownDepartmentId])->save();
        RoleSnapshot::create([
            'role_id' => Role::findOrCreate('supervisor', 'sanctum')->id,
            'employee_id' => $employee->id,
            'role_name' => 'supervisor',
            'permissions' => [],
            'departments' => $snapshotDepartments,
        ]);

        return $employee;
    }
}
