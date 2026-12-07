<?php

namespace App\Services\Attendance;

use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Employee selection and department grouping shared by the attendance reports.
 *
 * The department is the position's department (same as the schedules grid).
 */
class EmployeeRoster
{
    /**
     * Employees with a position, ordered by employee number.
     *
     * `$allowedDepartmentIds` limits the result by the employee's own department (empty = no limit).
     *
     * @param  array<int, int>  $allowedDepartmentIds
     * @return Collection<int, Employee>
     */
    public function employees(?int $departmentId, array $allowedDepartmentIds = []): Collection
    {
        return Employee::query()
            ->join('positions', 'positions.id', '=', 'employees.position_id')
            // Two columns on purpose: the selected department matches the position's department (how the reports
            // group rows), while access is restricted by the employee's own department, the same rule as
            // GET /api/employees, so attendance never exposes more employees than the rest of MeruLink
            ->when($departmentId !== null, fn ($query) => $query->where('positions.department_id', $departmentId))
            ->when($allowedDepartmentIds !== [], fn ($query) => $query->whereIn('employees.department_id', $allowedDepartmentIds))
            ->orderBy('employees.num_employee')
            ->orderBy('employees.id')
            ->get([
                'employees.id',
                'employees.ci',
                'employees.num_employee',
                'employees.first_name',
                'employees.second_name',
                'employees.last_name',
                'employees.second_last_name',
                'positions.department_id as grid_department_id',
            ]);
    }

    /**
     * Departments the user may list, with the same rule as GET /api/employees:
     * the role snapshot departments, or the user's own department when that list is empty.
     * An empty result means no limit.
     *
     * @return array<int, int>
     */
    public function allowedDepartmentIds(?User $user): array
    {
        $allowed = $user?->employee?->roleSnapshot?->departments ?? [];
        if (empty($allowed) && $user?->employee?->department_id) {
            $allowed = [$user->employee->department_id];
        }

        return array_map('intval', $allowed);
    }

    /**
     * Flat employee list ordered by department code (natural), then employee number and id.
     * Retired employees are included and flagged (latest period retired on or before `$today`).
     *
     * @param  array<int, int>  $allowedDepartmentIds
     * @return array<int, array{id: int, num_employee: string, ci: string, full_name: string, department_id: int, department_name: string, retired: bool}>
     */
    public function flatList(?int $departmentId, array $allowedDepartmentIds, string $today): array
    {
        $employees = $this->employees($departmentId, $allowedDepartmentIds)->load('latestEmployeePeriod');

        $employeesByDepartment = [];
        foreach ($employees as $employee) {
            $employeesByDepartment[$employee->grid_department_id][] = $employee;
        }

        $rows = [];
        foreach ($this->groupByDepartment($employeesByDepartment) as $department) {
            foreach ($department['employees'] as $employee) {
                $retireDate = $employee->latestEmployeePeriod?->retire_date;

                $rows[] = [
                    'id' => $employee->id,
                    'num_employee' => $employee->num_employee,
                    'ci' => $employee->ci,
                    'full_name' => $this->fullName($employee),
                    'department_id' => $department['id'],
                    'department_name' => $department['name'],
                    'retired' => $retireDate !== null && Carbon::parse($retireDate)->toDateString() <= $today,
                ];
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, DayResult>  $days
     */
    public function isRetiredAllRange(array $days): bool
    {
        // No results is no evidence of retirement: show the employee instead of silently dropping it
        if ($days === []) {
            return false;
        }

        foreach ($days as $day) {
            if ($day->status !== DayResult::RETIRED) {
                return false;
            }
        }

        return true;
    }

    /**
     * Wraps rows grouped by department id into department entries ordered by code.
     *
     * Natural order in PHP: numeric like the rest of the system, without failing on non-numeric codes
     * (a SQL CAST breaks on PostgreSQL).
     *
     * @param  array<int, array<int, array>>  $rowsByDepartment
     * @return array<int, array{id: int, code: string, name: string, employees: array}>
     */
    public function groupByDepartment(array $rowsByDepartment): array
    {
        return Department::query()
            ->whereIn('id', array_keys($rowsByDepartment))
            ->get(['id', 'code', 'name'])
            ->sortBy('code', SORT_NATURAL)
            ->values()
            ->map(fn (Department $department) => [
                'id' => $department->id,
                'code' => $department->code,
                'name' => $department->name,
                'employees' => $rowsByDepartment[$department->id],
            ])
            ->all();
    }

    public function fullName(Employee $employee): string
    {
        $parts = [$employee->first_name, $employee->second_name, $employee->last_name, $employee->second_last_name];

        return implode(' ', array_filter($parts, fn (?string $part) => $part !== null && trim($part) !== ''));
    }
}
