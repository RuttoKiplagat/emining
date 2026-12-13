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
use Illuminate\Validation\ValidationException;

class ProgramService
{
    /**
     * List programs with optional search, department/status/level filtering, and bounded pagination.
     *
     * @param  array<string, mixed>  $filters
     * @return array{items: LengthAwarePaginator|Collection, stats: array<string, int>}
     */
    public function list(array $filters = []): array
    {
        $query = Program::query()
            ->with([
                'department' => fn ($q) => $q->withCount('units'),
            ])
            ->withCount([
                'studentProfiles',
                'classGroups',
                'units',
                'feeStructures',
                'admissionApplications',
            ]);

        $search = isset($filters['search']) ? trim((string) $filters['search']) : '';
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")
                    ->orWhere('level', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhereHas('department', function ($dq) use ($search) {
                        $dq->where('name', 'like', "%{$search}%")
                            ->orWhere('code', 'like', "%{$search}%");
                    });
            });
        }

        if (isset($filters['department_id']) && $filters['department_id'] !== '' && $filters['department_id'] !== null) {
            $query->where('department_id', (int) $filters['department_id']);
        }

        $level = isset($filters['level']) ? trim((string) $filters['level']) : '';
        if ($level !== '') {
            $query->where('level', $level);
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
     * Return true database-wide program overview statistics (independent of pagination slice).
     *
     * @return array<string, int>
     */
    public function getOverviewStats(): array
    {
        $totalPrograms = Program::count();
        $activePrograms = Program::where('is_active', true)->count();

        return [
            'total_programs' => $totalPrograms,
            'active_programs' => $activePrograms,
            'inactive_programs' => max(0, $totalPrograms - $activePrograms),
            'departments_with_programs' => Program::distinct('department_id')->count('department_id'),
            'total_enrolled_students' => StudentProfile::whereNotNull('program_id')->count(),
            'total_department_units' => Unit::count(),
        ];
    }

    /**
     * Load complete program details including owning department, available department units,
     * linked class groups, and dependent record counts.
     */
    public function loadDetails(Program $program): Program
    {
        $program->load([
            'department' => fn ($q) => $q
                ->withCount(['programs', 'units'])
                ->with([
                    'units' => fn ($uq) => $uq->orderBy('code')->limit(50),
                ]),
            'units' => fn ($q) => $q
                ->with('department:id,code,name')
                ->orderBy('units.code'),
            'classGroups' => fn ($q) => $q
                ->with(['academicYear:id,code,name', 'semester:id,code,name'])
                ->withCount('activeStudents')
                ->latest('id')
                ->limit(25),
        ])->loadCount([
            'studentProfiles',
            'classGroups',
            'units',
            'feeStructures',
            'admissionApplications',
        ]);

        return $program;
    }

    /**
     * Create a new program inside a database transaction.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): Program
    {
        $program = DB::transaction(function () use ($data) {
            return Program::create($data);
        });

        return $program
            ->load(['department' => fn ($q) => $q->withCount('units')])
            ->loadCount(['studentProfiles', 'classGroups', 'units', 'feeStructures', 'admissionApplications']);
    }

    /**
     * Update an existing program inside a database transaction.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Program $program, array $data): Program
    {
        DB::transaction(function () use ($program, $data) {
            if (array_key_exists('is_active', $data)) {
                $targetActive = (bool) $data['is_active'];
                if ($targetActive === false && $program->is_active) {
                    $this->assertCanDeactivate($program);
                } elseif ($targetActive === true && ! $program->is_active) {
                    $departmentId = (int) ($data['department_id'] ?? $program->department_id);
                    $this->assertDepartmentIsActiveForActivation($departmentId);
                }
            }
            $program->update($data);
        });

        return $program->fresh()
            ->load(['department' => fn ($q) => $q->withCount('units')])
            ->loadCount(['studentProfiles', 'classGroups', 'units', 'feeStructures', 'admissionApplications']);
    }

    /**
     * Activate or deactivate a program inside a database transaction with lifecycle safeguards.
     */
    public function setActiveStatus(Program $program, bool $isActive): Program
    {
        DB::transaction(function () use ($program, $isActive) {
            if (! $isActive) {
                $this->assertCanDeactivate($program);
            } else {
                $this->assertDepartmentIsActiveForActivation((int) $program->department_id);
            }

            $program->update(['is_active' => $isActive]);
        });

        return $program->fresh()
            ->load(['department' => fn ($q) => $q->withCount('units')])
            ->loadCount(['studentProfiles', 'classGroups', 'units', 'feeStructures', 'admissionApplications']);
    }

    protected function assertCanDeactivate(Program $program): void
    {
        $activeClassesCount = $program->classGroups()->where('is_active', true)->count();
        if ($activeClassesCount > 0) {
            throw ValidationException::withMessages([
                'is_active' => "Cannot deactivate program: {$activeClassesCount} active class(es) are currently running under this program. Please deactivate active classes first.",
            ]);
        }
    }

    protected function assertDepartmentIsActiveForActivation(int $departmentId): void
    {
        $department = Department::whereNull('deleted_at')->find($departmentId);
        if (! $department || ! $department->is_active) {
            throw ValidationException::withMessages([
                'is_active' => 'Cannot activate program while its owning department is inactive.',
            ]);
        }
    }

    /**
     * Inspect dependent academic, financial, and admissions records that prevent safe deletion.
     *
     * @return array{blocked: bool, reason: string|null, field_error: string|null}
     */
    public function checkDeletionDependencies(Program $program): array
    {
        if ($program->studentProfiles()->exists()) {
            return [
                'blocked' => true,
                'reason' => 'Cannot delete program: active students are enrolled in this program. Please reassign students first or deactivate the program instead.',
                'field_error' => 'Cannot delete program with enrolled students.',
            ];
        }

        if ($program->classGroups()->exists()) {
            return [
                'blocked' => true,
                'reason' => 'Cannot delete program: class groups are linked to this program. Please remove or reassign class groups first.',
                'field_error' => 'Cannot delete program with associated class groups.',
            ];
        }

        if ($program->units()->exists()) {
            return [
                'blocked' => true,
                'reason' => 'Cannot delete program: academic units are assigned to this program curriculum. Please unassign units first or deactivate the program instead.',
                'field_error' => 'Cannot delete program with assigned academic units.',
            ];
        }

        if ($program->feeStructures()->exists()) {
            return [
                'blocked' => true,
                'reason' => 'Cannot delete program: fee structures are configured for this program. Please remove or archive fee structures first.',
                'field_error' => 'Cannot delete program with associated fee structures.',
            ];
        }

        if ($program->admissionApplications()->exists()) {
            return [
                'blocked' => true,
                'reason' => 'Cannot delete program: admission applications reference this program. Please deactivate the program instead to preserve admissions history.',
                'field_error' => 'Cannot delete program with associated admission applications.',
            ];
        }

        return [
            'blocked' => false,
            'reason' => null,
            'field_error' => null,
        ];
    }

    /**
     * Soft-delete an isolated program inside a database transaction.
     */
    public function delete(Program $program): void
    {
        DB::transaction(function () use ($program) {
            $program->delete();
        });
    }
}
