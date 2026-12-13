<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Department;
use App\Models\Program;
use App\Models\StudentProfile;
use App\Models\Unit;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class DepartmentService
{
    /**
     * List departments with optional search, status filtering, and bounded pagination.
     *
     * @param  array<string, mixed>  $filters
     * @return array{items: LengthAwarePaginator|Collection, stats: array<string, int>}
     */
    public function list(array $filters = []): array
    {
        $query = Department::query()->withCount(['programs', 'units', 'teachers']);

        $search = isset($filters['search']) ? trim((string) $filters['search']) : '';
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        $status = isset($filters['status']) ? strtolower(trim((string) $filters['status'])) : '';
        if ($status === 'active') {
            $query->where('is_active', true);
        } elseif ($status === 'inactive') {
            $query->where('is_active', false);
        } elseif (array_key_exists('is_active', $filters) && $filters['is_active'] !== null && $filters['is_active'] !== '') {
            $boolVal = filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($boolVal !== null) {
                $query->where('is_active', $boolVal);
            }
        }

        $returnAll = filter_var($filters['all'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($returnAll) {
            $items = $query->orderBy('name')->get();
        } else {
            $perPage = (int) ($filters['per_page'] ?? 15);
            $perPage = max(1, min(100, $perPage));
            $items = $query->latest('id')->paginate($perPage);
        }

        return [
            'items' => $items,
            'stats' => $this->getOverviewStats(),
        ];
    }

    /**
     * Return true database-wide department statistics (independent of current pagination slice).
     *
     * @return array<string, int>
     */
    public function getOverviewStats(): array
    {
        $totalDepartments = Department::count();
        $activeDepartments = Department::where('is_active', true)->count();

        return [
            'total_departments' => $totalDepartments,
            'active_departments' => $activeDepartments,
            'inactive_departments' => max(0, $totalDepartments - $activeDepartments),
            'total_programs' => Program::count(),
            'total_units' => Unit::count(),
        ];
    }

    /**
     * Load complete department details including associated programs, units, faculty & enrollment stats.
     */
    public function loadDetails(Department $department): Department
    {
        $department->load([
            'headOfDepartment:id,name,username,email',
            'programs' => fn ($q) => $q->withCount(['studentProfiles', 'classGroups', 'units'])->orderBy('name'),
            'units' => fn ($q) => $q->orderBy('code')->limit(50),
        ])->loadCount(['programs', 'units', 'teachers']);

        $programIds = $department->programs->pluck('id')->all();

        $department->setAttribute(
            'active_programs_count',
            $department->programs->where('is_active', true)->count()
        );
        $department->setAttribute(
            'students_count',
            empty($programIds)
                ? 0
                : StudentProfile::whereIn('program_id', $programIds)->count()
        );

        return $department;
    }

    /**
     * Create a new department inside a database transaction.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): Department
    {
        $department = DB::transaction(function () use ($data) {
            return Department::create($data);
        });

        return $department->loadCount(['programs', 'units', 'teachers']);
    }

    /**
     * Update an existing department inside a database transaction.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Department $department, array $data): Department
    {
        DB::transaction(function () use ($department, $data) {
            $department->update($data);
        });

        return $department->fresh()->loadCount(['programs', 'units', 'teachers']);
    }

    /**
     * Activate or deactivate a department inside a database transaction.
     */
    public function setActiveStatus(Department $department, bool $isActive): Department
    {
        DB::transaction(function () use ($department, $isActive) {
            $department->update(['is_active' => $isActive]);
        });

        return $department->fresh()->loadCount(['programs', 'units', 'teachers']);
    }

    /**
     * Inspect dependent academic records that prevent safe deletion.
     *
     * @return array{blocked: bool, reason: string|null, field_error: string|null}
     */
    public function checkDeletionDependencies(Department $department): array
    {
        if ($department->programs()->exists()) {
            return [
                'blocked' => true,
                'reason' => 'Cannot delete department: it has active programs associated with it. Please reassign or remove programs first.',
                'field_error' => 'Cannot delete department with associated programs.',
            ];
        }

        if ($department->units()->exists()) {
            return [
                'blocked' => true,
                'reason' => 'Cannot delete department: it has active units associated with it. Please reassign or remove units first.',
                'field_error' => 'Cannot delete department with associated units.',
            ];
        }

        if ($department->teachers()->exists()) {
            return [
                'blocked' => true,
                'reason' => 'Cannot delete department: it has faculty members assigned to it. Please reassign teachers first or deactivate the department instead.',
                'field_error' => 'Cannot delete department with assigned teachers.',
            ];
        }

        return [
            'blocked' => false,
            'reason' => null,
            'field_error' => null,
        ];
    }

    /**
     * Soft-delete an isolated department inside a database transaction.
     */
    public function delete(Department $department): void
    {
        DB::transaction(function () use ($department) {
            $department->delete();
        });
    }
}
