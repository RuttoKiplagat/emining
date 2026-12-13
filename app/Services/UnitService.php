<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Department;
use App\Models\Unit;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UnitService
{
    /**
     * List academic units with search, department/program/status/type filtering, and bounded pagination.
     *
     * @param  array<string, mixed>  $filters
     * @return array{items: LengthAwarePaginator|Collection, stats: array<string, int>}
     */
    public function list(array $filters = []): array
    {
        $query = Unit::query()
            ->with([
                'department:id,code,name,is_active',
                'programs' => fn ($q) => $q
                    ->select('programs.id', 'programs.department_id', 'programs.code', 'programs.name', 'programs.level', 'programs.is_active')
                    ->orderBy('programs.code'),
            ])
            ->withCount([
                'programs',
                'prerequisites',
                'teacherAssignments',
                'registrationItems',
            ]);

        if (! empty($filters['search'])) {
            $query->search((string) $filters['search']);
        }

        if (isset($filters['department_id']) && $filters['department_id'] !== '' && $filters['department_id'] !== null) {
            $query->forDepartment((int) $filters['department_id']);
        }

        if (isset($filters['program_id']) && $filters['program_id'] !== '' && $filters['program_id'] !== null) {
            $query->forProgram((int) $filters['program_id']);
        }

        if (! empty($filters['type'])) {
            $query->where('units.type', trim((string) $filters['type']));
        }

        $status = isset($filters['status']) ? strtolower(trim((string) $filters['status'])) : '';
        if ($status === 'active' || $status === 'inactive') {
            $query->status($status);
        } elseif (array_key_exists('is_active', $filters) && $filters['is_active'] !== null && $filters['is_active'] !== '') {
            $boolVal = filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($boolVal !== null) {
                $query->where('units.is_active', $boolVal);
            }
        }

        $returnAll = filter_var($filters['all'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($returnAll) {
            $items = $query->orderBy('units.name')->get();
        } else {
            $perPage = (int) ($filters['per_page'] ?? 15);
            $perPage = max(1, min(100, $perPage));
            $items = $query->latest('units.id')->paginate($perPage);
        }

        return [
            'items' => $items,
            'stats' => $this->getOverviewStats(),
        ];
    }

    /**
     * Return true database-wide unit statistics (independent of current pagination slice).
     *
     * @return array<string, int>
     */
    public function getOverviewStats(): array
    {
        $totalUnits = Unit::count();
        $activeUnits = Unit::active()->count();

        return [
            'total_units' => $totalUnits,
            'active_units' => $activeUnits,
            'inactive_units' => max(0, $totalUnits - $activeUnits),
            'core_units' => Unit::where('type', 'Core')->count(),
            'elective_units' => Unit::where('type', 'Elective')->count(),
            'units_assigned_to_programs' => Unit::has('programs')->count(),
        ];
    }

    /**
     * Load complete academic unit details including owning department, assigned programs with
     * offering placement metadata, prerequisites, dependent units, and operational counts.
     */
    public function loadDetails(Unit $unit): Unit
    {
        $unit->load([
            'department:id,code,name,is_active',
            'programs' => fn ($q) => $q
                ->with('department:id,code,name')
                ->orderBy('programs.code'),
            'prerequisites:id,code,name,credit_hours,type,is_active',
            'dependentUnits:id,code,name,credit_hours,type,is_active',
        ])->loadCount([
            'programs',
            'prerequisites',
            'dependentUnits',
            'teacherAssignments',
            'registrationItems',
            'examPapers',
            'studentUnitResults',
            'supplementarySpecialExams',
        ]);

        return $unit;
    }

    /**
     * Create a new academic unit and optionally attach program assignments inside a transaction.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): Unit
    {
        $unitFields = $this->extractUnitFields($data);
        $syncPayload = $this->extractProgramSyncPayload($data, $unitFields['type'] ?? 'Core');

        $unit = DB::transaction(function () use ($unitFields, $syncPayload) {
            $created = Unit::create($unitFields);
            if ($syncPayload !== null) {
                $created->programs()->sync($syncPayload);
            }

            return $created;
        });

        return $this->loadSummaryRelations($unit);
    }

    /**
     * Update an existing academic unit and optionally sync program assignments inside a transaction.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Unit $unit, array $data): Unit
    {
        $unitFields = $this->extractUnitFields($data);
        $syncPayload = $this->extractProgramSyncPayload($data, $unitFields['type'] ?? $unit->type ?? 'Core');

        DB::transaction(function () use ($unit, $unitFields, $syncPayload) {
            $unit->update($unitFields);
            if ($syncPayload !== null) {
                $unit->programs()->sync($syncPayload);
            }
        });

        return $this->loadSummaryRelations($unit->fresh());
    }

    /**
     * Activate or deactivate an academic unit inside a database transaction.
     */
    public function setActiveStatus(Unit $unit, bool $isActive): Unit
    {
        DB::transaction(function () use ($unit, $isActive) {
            if ($isActive) {
                $department = Department::whereNull('deleted_at')->find($unit->department_id);
                if (! $department || ! $department->is_active) {
                    throw ValidationException::withMessages([
                        'is_active' => 'Cannot activate academic unit while its owning department is inactive.',
                    ]);
                }
            }
            $unit->update(['is_active' => $isActive]);
        });

        return $this->loadSummaryRelations($unit->fresh());
    }

    /**
     * Synchronize program associations (with optional year level, semester number, and core/elective flag).
     *
     * @param  array<string, mixed>  $data
     */
    public function syncPrograms(Unit $unit, array $data): Unit
    {
        $syncPayload = $this->extractProgramSyncPayload($data, $unit->type ?? 'Core') ?? [];

        DB::transaction(function () use ($unit, $syncPayload) {
            $unit->programs()->sync($syncPayload);
        });

        return $this->loadDetails($unit->fresh());
    }

    /**
     * Inspect all dependent curriculum and operational records that prevent safe deletion.
     *
     * @return array{blocked: bool, reason: string|null, field_error: string|null}
     */
    public function checkDeletionDependencies(Unit $unit): array
    {
        if ($unit->registrationItems()->exists()) {
            return [
                'blocked' => true,
                'reason' => 'Cannot delete unit: student registrations exist for this unit. Please deactivate the unit instead to preserve registration records.',
                'field_error' => 'Cannot delete unit with student registrations.',
            ];
        }

        if ($unit->teacherAssignments()->exists()) {
            return [
                'blocked' => true,
                'reason' => 'Cannot delete unit: teachers are assigned to teach this unit. Please remove teacher assignments first or deactivate the unit instead.',
                'field_error' => 'Cannot delete unit with teacher assignments.',
            ];
        }

        if ($unit->examPapers()->exists()) {
            return [
                'blocked' => true,
                'reason' => 'Cannot delete unit: examination papers are linked to this unit. Please deactivate the unit instead to protect exam history.',
                'field_error' => 'Cannot delete unit with associated examination papers.',
            ];
        }

        if ($unit->studentUnitResults()->exists()) {
            return [
                'blocked' => true,
                'reason' => 'Cannot delete unit: student academic results exist for this unit. Please deactivate the unit instead to preserve transcripts.',
                'field_error' => 'Cannot delete unit with student academic results.',
            ];
        }

        if ($unit->supplementarySpecialExams()->exists()) {
            return [
                'blocked' => true,
                'reason' => 'Cannot delete unit: supplementary or special exam records exist for this unit. Please deactivate the unit instead.',
                'field_error' => 'Cannot delete unit with supplementary or special exams.',
            ];
        }

        if ($unit->dependentUnits()->exists()) {
            return [
                'blocked' => true,
                'reason' => 'Cannot delete unit: other academic units require this unit as a prerequisite. Please update prerequisites first.',
                'field_error' => 'Cannot delete unit referenced as a prerequisite.',
            ];
        }

        if ($unit->programs()->exists()) {
            return [
                'blocked' => true,
                'reason' => 'Cannot delete unit: it is currently assigned to one or more academic programs. Please unassign programs first or deactivate the unit instead.',
                'field_error' => 'Cannot delete unit assigned to active programs.',
            ];
        }

        return [
            'blocked' => false,
            'reason' => null,
            'field_error' => null,
        ];
    }

    /**
     * Soft-delete an isolated academic unit inside a database transaction.
     */
    public function delete(Unit $unit): void
    {
        DB::transaction(function () use ($unit) {
            $unit->delete();
        });
    }

    protected function loadSummaryRelations(Unit $unit): Unit
    {
        return $unit->load([
            'department:id,code,name,is_active',
            'programs' => fn ($q) => $q
                ->select('programs.id', 'programs.department_id', 'programs.code', 'programs.name', 'programs.level', 'programs.is_active')
                ->orderBy('programs.code'),
        ])->loadCount([
            'programs',
            'prerequisites',
            'teacherAssignments',
            'registrationItems',
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function extractUnitFields(array $data): array
    {
        return array_intersect_key($data, array_flip([
            'department_id',
            'code',
            'name',
            'description',
            'credit_hours',
            'type',
            'is_active',
        ]));
    }

    /**
     * Build a BelongsToMany::sync() array from either `program_assignments` or `program_ids`.
     * Returns null when neither key is present in the request payload (leaving existing links untouched).
     *
     * @param  array<string, mixed>  $data
     * @return array<int, array<string, mixed>>|null
     */
    protected function extractProgramSyncPayload(array $data, string $defaultUnitType = 'Core'): ?array
    {
        $defaultIsCore = strtolower($defaultUnitType) !== 'elective';

        if (array_key_exists('program_assignments', $data) && is_array($data['program_assignments'])) {
            $sync = [];
            foreach ($data['program_assignments'] as $entry) {
                $programId = (int) $entry['program_id'];
                $sync[$programId] = [
                    'academic_year_level' => isset($entry['academic_year_level']) && $entry['academic_year_level'] !== ''
                        ? (int) $entry['academic_year_level']
                        : null,
                    'semester_number' => isset($entry['semester_number']) && $entry['semester_number'] !== ''
                        ? (int) $entry['semester_number']
                        : null,
                    'is_core' => array_key_exists('is_core', $entry)
                        ? (bool) $entry['is_core']
                        : $defaultIsCore,
                ];
            }

            return $sync;
        }

        if (array_key_exists('program_ids', $data) && is_array($data['program_ids'])) {
            $sync = [];
            foreach ($data['program_ids'] as $programId) {
                $sync[(int) $programId] = [
                    'academic_year_level' => null,
                    'semester_number' => null,
                    'is_core' => $defaultIsCore,
                ];
            }

            return $sync;
        }

        return null;
    }
}
