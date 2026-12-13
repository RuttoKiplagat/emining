<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\StudentStatus;
use App\Models\AcademicYear;
use App\Models\ClassGroup;
use App\Models\Department;
use App\Models\Intake;
use App\Models\Permission;
use App\Models\Program;
use App\Models\Role;
use App\Models\Semester;
use App\Models\StudentProfile;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Stage35AcademicIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
    }

    protected function createUserWithRole(string $roleSlug, array $attributes = []): User
    {
        $user = User::factory()->create(array_merge([
            'is_active' => true,
            'password' => Hash::make('Password@123'),
        ], $attributes));

        $role = Role::where('slug', $roleSlug)->firstOrFail();
        $user->roles()->attach($role->id);

        return $user;
    }

    protected function seedCalendar(): array
    {
        $ay = AcademicYear::create([
            'code' => 'AY2026',
            'name' => 'Academic Year 2026/2027',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_current' => true,
            'is_active' => true,
        ]);
        $sem = Semester::create([
            'academic_year_id' => $ay->id,
            'code' => 'SEM1-26',
            'name' => 'Semester 1 2026',
            'start_date' => '2026-01-10',
            'end_date' => '2026-05-10',
            'is_current' => true,
            'is_active' => true,
        ]);
        $intake = Intake::create([
            'academic_year_id' => $ay->id,
            'name' => 'Jan 2026 Intake',
            'start_date' => '2026-01-05',
            'end_date' => '2026-01-31',
            'is_active' => true,
        ]);

        return compact('ay', 'sem', 'intake');
    }

    /**
     * Workflow A & Workflow B:
     * End-to-end Department -> Programs -> Shared Academic Units -> Class/Cohort -> Student
     * followed by editing Department and confirming downstream referential integrity.
     */
    public function test_workflow_a_and_b_full_academic_hierarchy_shared_units_and_department_edit_propagation(): void
    {
        $admin = $this->createUserWithRole('admin');
        $cal = $this->seedCalendar();

        // 1. Create Department
        $deptRes = $this->actingAs($admin)->postJson('/api/departments', [
            'code' => '  comp-sci ',
            'name' => 'School of Computing',
            'description' => 'Computing, software engineering & IT infrastructure',
            'is_active' => true,
        ])->assertStatus(201);
        $deptId = $deptRes->json('data.id');
        $this->assertEquals('COMP-SCI', $deptRes->json('data.code'));

        // 2. Create two Programs under that Department
        $prog1Res = $this->actingAs($admin)->postJson('/api/programs', [
            'department_id' => $deptId,
            'code' => 'dse-26',
            'name' => 'Diploma in Software Engineering',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ])->assertStatus(201);
        $prog1Id = $prog1Res->json('data.id');

        $prog2Res = $this->actingAs($admin)->postJson('/api/programs', [
            'department_id' => $deptId,
            'code' => 'cit-26',
            'name' => 'Certificate in Information Technology',
            'level' => 'Certificate',
            'duration_months' => 12,
            'is_active' => true,
        ])->assertStatus(201);
        $prog2Id = $prog2Res->json('data.id');

        // 3. Create a SHARED Academic Unit linked to BOTH programs with distinct placement/core flags
        $unitRes = $this->actingAs($admin)->postJson('/api/units', [
            'department_id' => $deptId,
            'code' => 'cs-101',
            'name' => 'Algorithms & Data Structures',
            'description' => 'Core computational problem solving',
            'credit_hours' => 4,
            'type' => 'Core',
            'is_active' => true,
            'program_assignments' => [
                ['program_id' => $prog1Id, 'academic_year_level' => 1, 'semester_number' => 1, 'is_core' => true],
                ['program_id' => $prog2Id, 'academic_year_level' => 1, 'semester_number' => 2, 'is_core' => false],
            ],
        ])->assertStatus(201);
        $unitId = $unitRes->json('data.id');
        $this->assertEquals(2, $unitRes->json('data.programs_count'));

        // 4. Create a Class/Cohort under Program 1 and enroll a compatible student
        $clsRes = $this->actingAs($admin)->postJson('/api/classes', [
            'code' => 'dse-26-a',
            'name' => 'DSE 2026 Cohort A',
            'description' => 'Full-time morning cohort',
            'program_id' => $prog1Id,
            'academic_year_id' => $cal['ay']->id,
            'semester_id' => $cal['sem']->id,
            'intake_id' => $cal['intake']->id,
            'capacity' => 30,
            'is_active' => true,
        ])->assertStatus(201);
        $classId = $clsRes->json('data.id');

        $student = StudentProfile::create([
            'user_id' => $this->createUserWithRole('student')->id,
            'admission_number' => 'EMI/35/001',
            'first_name' => 'Amina',
            'last_name' => 'Hassan',
            'program_id' => $prog1Id,
            'status' => StudentStatus::ACTIVE,
        ]);
        $this->actingAs($admin)->postJson("/api/classes/{$classId}/add-student", [
            'student_profile_id' => $student->id,
        ])->assertStatus(200)
            ->assertJsonPath('data.students_count', 1)
            ->assertJsonPath('data.remaining_capacity', 29);

        // 5. Inspect the complete interconnected academic structure across ALL 4 detail endpoints
        $this->actingAs($admin)->getJson("/api/departments/{$deptId}")
            ->assertStatus(200)
            ->assertJsonPath('data.programs_count', 2)
            ->assertJsonPath('data.units_count', 1)
            ->assertJsonPath('data.students_count', 1)
            ->assertJsonPath('data.programs.1.code', 'DSE-26')
            ->assertJsonPath('data.programs.1.units_count', 1)
            ->assertJsonPath('data.programs.1.classes_count', 1);

        $this->actingAs($admin)->getJson("/api/programs/{$prog1Id}")
            ->assertStatus(200)
            ->assertJsonPath('data.department.code', 'COMP-SCI')
            ->assertJsonPath('data.units_count', 1)
            ->assertJsonPath('data.units.0.code', 'CS-101')
            ->assertJsonPath('data.units.0.academic_year_level', 1)
            ->assertJsonPath('data.units.0.semester_number', 1)
            ->assertJsonPath('data.units.0.is_core', true)
            ->assertJsonPath('data.classes_count', 1)
            ->assertJsonPath('data.classes.0.code', 'DSE-26-A')
            ->assertJsonPath('data.classes.0.students_count', 1)
            ->assertJsonPath('data.classes.0.remaining_capacity', 29);

        $this->actingAs($admin)->getJson("/api/programs/{$prog2Id}")
            ->assertStatus(200)
            ->assertJsonPath('data.units_count', 1)
            ->assertJsonPath('data.units.0.code', 'CS-101')
            ->assertJsonPath('data.units.0.semester_number', 2)
            ->assertJsonPath('data.units.0.is_core', false);

        $this->actingAs($admin)->getJson("/api/units/{$unitId}")
            ->assertStatus(200)
            ->assertJsonPath('data.programs_count', 2)
            ->assertJsonPath('data.department.code', 'COMP-SCI');

        $this->actingAs($admin)->getJson("/api/classes/{$classId}")
            ->assertStatus(200)
            ->assertJsonPath('data.program.code', 'DSE-26')
            ->assertJsonPath('data.program.department.code', 'COMP-SCI')
            ->assertJsonPath('data.students_count', 1)
            ->assertJsonPath('data.students.0.admission_number', 'EMI/35/001');

        // Workflow B: Edit Department -> downstream programs, units, and classes remain valid & reflect updated metadata
        $this->actingAs($admin)->putJson("/api/departments/{$deptId}", [
            'code' => 'SCS',
            'name' => 'School of Computing & Software Systems',
            'description' => 'Updated faculty scope',
            'is_active' => true,
        ])->assertStatus(200)
            ->assertJsonPath('data.code', 'SCS');

        $this->actingAs($admin)->getJson("/api/programs/{$prog1Id}")
            ->assertStatus(200)
            ->assertJsonPath('data.department.code', 'SCS')
            ->assertJsonPath('data.department.name', 'School of Computing & Software Systems')
            ->assertJsonPath('data.units_count', 1)
            ->assertJsonPath('data.classes_count', 1);

        $this->actingAs($admin)->getJson("/api/units/{$unitId}")
            ->assertStatus(200)
            ->assertJsonPath('data.department.code', 'SCS')
            ->assertJsonPath('data.programs_count', 2);

        $this->actingAs($admin)->getJson("/api/classes/{$classId}")
            ->assertStatus(200)
            ->assertJsonPath('data.program.department.code', 'SCS')
            ->assertJsonPath('data.students_count', 1);
    }

    /**
     * Workflow C:
     * Deactivation restrictions & cross-module lifecycle protections when dependent records exist.
     */
    public function test_workflow_c_program_deactivation_restrictions_and_downstream_protections(): void
    {
        $admin = $this->createUserWithRole('admin');
        $cal = $this->seedCalendar();

        $dept = Department::create(['code' => 'ENG', 'name' => 'Engineering', 'is_active' => true]);
        $prog = Program::create([
            'department_id' => $dept->id,
            'code' => 'DENG',
            'name' => 'Diploma in Engineering',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);
        $unit = Unit::create([
            'department_id' => $dept->id,
            'code' => 'ENG101',
            'name' => 'Applied Mechanics',
            'credit_hours' => 3,
            'type' => 'Core',
            'is_active' => true,
        ]);
        $unit->programs()->attach($prog->id, ['academic_year_level' => 1, 'semester_number' => 1, 'is_core' => true]);

        $cls = ClassGroup::create([
            'code' => 'DENG-26A',
            'name' => 'DENG 2026 Cohort A',
            'program_id' => $prog->id,
            'academic_year_id' => $cal['ay']->id,
            'semester_id' => $cal['sem']->id,
            'capacity' => 30,
            'is_active' => true,
        ]);

        // 1. Attempting to deactivate a Program while an ACTIVE class is running is blocked (422) via both PATCH and PUT
        $this->actingAs($admin)->patchJson("/api/programs/{$prog->id}/status", ['is_active' => false])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['is_active']);
        $this->assertTrue($prog->fresh()->is_active);

        $this->actingAs($admin)->putJson("/api/programs/{$prog->id}", [
            'department_id' => $dept->id,
            'code' => 'DENG',
            'name' => 'Diploma in Engineering',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => false,
        ])->assertStatus(422)->assertJsonValidationErrors(['is_active']);

        // 2. Deleting a program that still has assigned units (program_unit) is blocked (422) even without classes
        $progWithUnitOnly = Program::create([
            'department_id' => $dept->id,
            'code' => 'CENG',
            'name' => 'Certificate in Engineering',
            'level' => 'Certificate',
            'duration_months' => 12,
            'is_active' => true,
        ]);
        $unit->programs()->attach($progWithUnitOnly->id, ['academic_year_level' => 1, 'semester_number' => 1, 'is_core' => true]);
        $this->actingAs($admin)->deleteJson("/api/programs/{$progWithUnitOnly->id}")
            ->assertStatus(422)
            ->assertJsonFragment(['Cannot delete program with assigned academic units.']);

        // 3. Deactivate the active class first -> now Program deactivation succeeds (200) preserving historical records
        $this->actingAs($admin)->patchJson("/api/classes/{$cls->id}/status", ['is_active' => false])
            ->assertStatus(200);
        $this->actingAs($admin)->patchJson("/api/programs/{$prog->id}/status", ['is_active' => false])
            ->assertStatus(200)
            ->assertJsonPath('data.is_active', false);

        // 4. While Program is inactive:
        //    (a) Cannot create a new class under it
        $this->actingAs($admin)->postJson('/api/classes', [
            'code' => 'DENG-26B',
            'name' => 'Blocked Class',
            'program_id' => $prog->id,
            'academic_year_id' => $cal['ay']->id,
            'semester_id' => $cal['sem']->id,
            'capacity' => 25,
        ])->assertStatus(422)->assertJsonValidationErrors(['program_id']);

        //    (b) Cannot re-activate an existing class under the inactive program
        $this->actingAs($admin)->patchJson("/api/classes/{$cls->id}/status", ['is_active' => true])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['is_active']);

        //    (c) Cannot assign a new unit to the inactive program
        $unit2 = Unit::create([
            'department_id' => $dept->id,
            'code' => 'ENG102',
            'name' => 'Thermodynamics',
            'credit_hours' => 3,
            'type' => 'Core',
            'is_active' => true,
        ]);
        $this->actingAs($admin)->putJson("/api/units/{$unit2->id}/programs", [
            'program_ids' => [$prog->id],
        ])->assertStatus(422)->assertJsonValidationErrors(['program_ids.0']);

        //    (d) Cannot enroll a student into a class whose program is inactive (even if forced active at DB level)
        $cls->update(['is_active' => true]);
        $stu = StudentProfile::create([
            'user_id' => $this->createUserWithRole('student')->id,
            'admission_number' => 'EMI/35/099',
            'first_name' => 'David',
            'last_name' => 'Ochieng',
            'program_id' => $prog->id,
            'status' => StudentStatus::ACTIVE,
        ]);
        $this->actingAs($admin)->postJson("/api/classes/{$cls->id}/add-student", [
            'student_profile_id' => $stu->id,
        ])->assertStatus(422)->assertJsonValidationErrors(['student_profile_id']);

        // 5. While Department is inactive, cannot activate a deactivated Program or Unit under it
        $dept->update(['is_active' => false]);
        $unit2->update(['is_active' => false]);
        $this->actingAs($admin)->patchJson("/api/programs/{$prog->id}/status", ['is_active' => true])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['is_active']);
        $this->actingAs($admin)->patchJson("/api/units/{$unit2->id}/status", ['is_active' => true])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['is_active']);
    }

    /**
     * Workflow D & Workflow E:
     * Duplicate codes across all 4 entities + invalid cross-entity associations rejected cleanly with 422.
     */
    public function test_workflow_d_and_e_duplicate_codes_and_invalid_associations_rejected_across_all_modules(): void
    {
        $admin = $this->createUserWithRole('admin');
        $cal = $this->seedCalendar();

        $dept = Department::create(['code' => 'BUS', 'name' => 'Business', 'is_active' => true]);
        $inactiveDept = Department::create(['code' => 'BUS-OLD', 'name' => 'Old Business', 'is_active' => false]);
        $prog = Program::create([
            'department_id' => $dept->id,
            'code' => 'DBM',
            'name' => 'Diploma in Business',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);
        $inactiveProg = Program::create([
            'department_id' => $dept->id,
            'code' => 'DBM-OLD',
            'name' => 'Old Business Prog',
            'level' => 'Certificate',
            'duration_months' => 12,
            'is_active' => false,
        ]);
        Unit::create([
            'department_id' => $dept->id,
            'code' => 'BUS101',
            'name' => 'Accounting I',
            'credit_hours' => 3,
            'type' => 'Core',
            'is_active' => true,
        ]);
        ClassGroup::create([
            'code' => 'DBM-26A',
            'name' => 'DBM 2026 A',
            'program_id' => $prog->id,
            'academic_year_id' => $cal['ay']->id,
            'semester_id' => $cal['sem']->id,
            'capacity' => 30,
            'is_active' => true,
        ]);

        // Workflow D: Duplicate codes (case-insensitive) rejected across ALL 4 modules
        $this->actingAs($admin)->postJson('/api/departments', [
            'code' => 'bus',
            'name' => 'Duplicate Business',
        ])->assertStatus(422)->assertJsonValidationErrors(['code']);

        $this->actingAs($admin)->postJson('/api/programs', [
            'department_id' => $dept->id,
            'code' => 'dbm',
            'name' => 'Duplicate DBM',
            'level' => 'Diploma',
            'duration_months' => 24,
        ])->assertStatus(422)->assertJsonValidationErrors(['code']);

        $this->actingAs($admin)->postJson('/api/units', [
            'department_id' => $dept->id,
            'code' => 'bus101',
            'name' => 'Duplicate Unit',
            'credit_hours' => 3,
            'type' => 'Core',
        ])->assertStatus(422)->assertJsonValidationErrors(['code']);

        $this->actingAs($admin)->postJson('/api/classes', [
            'code' => 'dbm-26a',
            'name' => 'Duplicate Class',
            'program_id' => $prog->id,
            'academic_year_id' => $cal['ay']->id,
            'semester_id' => $cal['sem']->id,
            'capacity' => 20,
        ])->assertStatus(422)->assertJsonValidationErrors(['code']);

        // Workflow E: Invalid & inactive parent associations rejected across ALL modules
        $this->actingAs($admin)->postJson('/api/programs', [
            'department_id' => $inactiveDept->id,
            'code' => 'NEWP1',
            'name' => 'Inactive Dept Program',
            'level' => 'Diploma',
            'duration_months' => 12,
        ])->assertStatus(422)->assertJsonValidationErrors(['department_id']);

        $this->actingAs($admin)->postJson('/api/programs', [
            'department_id' => 999999,
            'code' => 'NEWP2',
            'name' => 'Missing Dept Program',
            'level' => 'Diploma',
            'duration_months' => 12,
        ])->assertStatus(422)->assertJsonValidationErrors(['department_id']);

        $this->actingAs($admin)->postJson('/api/units', [
            'department_id' => $dept->id,
            'code' => 'BUS102',
            'name' => 'Invalid Program Unit',
            'credit_hours' => 3,
            'type' => 'Core',
            'program_ids' => [$inactiveProg->id],
        ])->assertStatus(422)->assertJsonValidationErrors(['program_ids.0']);

        $this->actingAs($admin)->postJson('/api/units', [
            'department_id' => $dept->id,
            'code' => 'BUS103',
            'name' => 'Duplicate Program Assignment Unit',
            'credit_hours' => 3,
            'type' => 'Core',
            'program_ids' => [$prog->id, $prog->id],
        ])->assertStatus(422)->assertJsonValidationErrors(['program_ids.0', 'program_ids.1']);

        $this->actingAs($admin)->postJson('/api/classes', [
            'code' => 'DBM-BAD1',
            'name' => 'Inactive Program Class',
            'program_id' => $inactiveProg->id,
            'academic_year_id' => $cal['ay']->id,
            'semester_id' => $cal['sem']->id,
            'capacity' => 20,
        ])->assertStatus(422)->assertJsonValidationErrors(['program_id']);

        $this->actingAs($admin)->postJson('/api/classes', [
            'code' => 'DBM-BAD2',
            'name' => 'Invalid Period Class',
            'program_id' => $prog->id,
            'academic_year_id' => 999999,
            'semester_id' => 999999,
            'capacity' => 20,
        ])->assertStatus(422)->assertJsonValidationErrors(['academic_year_id', 'semester_id']);
    }

    /**
     * Part 4: Complete 7-role RBAC permission matrix across ALL 4 Academic Administration modules.
     */
    public function test_complete_seven_role_rbac_matrix_across_all_four_academic_modules(): void
    {
        $cal = $this->seedCalendar();
        $dept = Department::create(['code' => 'MAT', 'name' => 'Matrix Dept', 'is_active' => true]);
        $prog = Program::create([
            'department_id' => $dept->id,
            'code' => 'MATP',
            'name' => 'Matrix Program',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);
        $unit = Unit::create([
            'department_id' => $dept->id,
            'code' => 'MAT101',
            'name' => 'Matrix Unit',
            'credit_hours' => 3,
            'type' => 'Core',
            'is_active' => true,
        ]);
        $cls = ClassGroup::create([
            'code' => 'MAT-26A',
            'name' => 'Matrix Class',
            'program_id' => $prog->id,
            'academic_year_id' => $cal['ay']->id,
            'semester_id' => $cal['sem']->id,
            'capacity' => 30,
            'is_active' => true,
        ]);

        // Expected access matrix: [role => [module => [view, manage]]]
        $matrix = [
            'super_admin' => ['departments' => [true, true],  'programs' => [true, true],  'units' => [true, true],  'classes' => [true, true]],
            'admin' => ['departments' => [true, true],  'programs' => [true, true],  'units' => [true, true],  'classes' => [true, true]],
            'registrar' => ['departments' => [true, false], 'programs' => [true, true],  'units' => [true, true],  'classes' => [true, true]],
            'admissions_officer' => ['departments' => [true, false], 'programs' => [true, false], 'units' => [false, false], 'classes' => [false, false]],
            'finance_officer' => ['departments' => [false, false], 'programs' => [false, false], 'units' => [false, false], 'classes' => [false, false]],
            'teacher' => ['departments' => [true, false], 'programs' => [true, false], 'units' => [true, false], 'classes' => [true, false]],
            'student' => ['departments' => [false, false], 'programs' => [true, false], 'units' => [true, false], 'classes' => [false, false]],
        ];

        $endpoints = [
            'departments' => ['/api/departments', "/api/departments/{$dept->id}", "/api/departments/{$dept->id}/status"],
            'programs' => ['/api/programs', "/api/programs/{$prog->id}", "/api/programs/{$prog->id}/status"],
            'units' => ['/api/units', "/api/units/{$unit->id}", "/api/units/{$unit->id}/status"],
            'classes' => ['/api/classes', "/api/classes/{$cls->id}", "/api/classes/{$cls->id}/status"],
        ];

        foreach ($matrix as $roleSlug => $modules) {
            $user = $this->createUserWithRole($roleSlug);
            foreach ($modules as $mod => [$canView, $canManage]) {
                [$listUrl, $showUrl, $statusUrl] = $endpoints[$mod];

                $this->actingAs($user)->getJson($listUrl)
                    ->assertStatus($canView ? 200 : 403);
                $this->actingAs($user)->getJson($showUrl)
                    ->assertStatus($canView ? 200 : 403);

                if (! $canManage) {
                    $this->actingAs($user)->patchJson($statusUrl, ['is_active' => false])
                        ->assertStatus(403);
                    $this->actingAs($user)->deleteJson($showUrl)
                        ->assertStatus(403);
                }
            }
        }

        // Verify defensive policy consistency: custom role with ONLY *.manage permission can also view
        $customRole = Role::create(['name' => 'Custom Academic Manager', 'slug' => 'custom_acad_mgr']);
        $managePermIds = Permission::whereIn('slug', [
            'departments.manage', 'programs.manage', 'units.manage', 'classes.manage',
        ])->pluck('id')->all();
        $customRole->permissions()->sync($managePermIds);
        $customUser = User::factory()->create(['is_active' => true]);
        $customUser->roles()->attach($customRole->id);

        $this->actingAs($customUser)->getJson('/api/departments')->assertStatus(200);
        $this->actingAs($customUser)->getJson('/api/programs')->assertStatus(200);
        $this->actingAs($customUser)->getJson('/api/units')->assertStatus(200);
        $this->actingAs($customUser)->getJson('/api/classes')->assertStatus(200);
    }

    /**
     * Part 6: Verify query efficiency & absence of N+1 queries across listing, details, and multi-program sync.
     */
    public function test_query_efficiency_and_no_n_plus_one_queries_across_academic_endpoints(): void
    {
        $admin = $this->createUserWithRole('admin');
        $cal = $this->seedCalendar();

        $dept = Department::create(['code' => 'PERF', 'name' => 'Performance Dept', 'is_active' => true]);
        $programs = [];
        for ($i = 1; $i <= 6; $i++) {
            $programs[] = Program::create([
                'department_id' => $dept->id,
                'code' => "PERF-P{$i}",
                'name' => "Program {$i}",
                'level' => 'Diploma',
                'duration_months' => 24,
                'is_active' => true,
            ]);
        }

        $unit = Unit::create([
            'department_id' => $dept->id,
            'code' => 'PERF101',
            'name' => 'Shared Performance Unit',
            'credit_hours' => 3,
            'type' => 'Core',
            'is_active' => true,
        ]);

        // Test 1: Syncing 6 programs in one call must NOT run 6 individual SELECT * FROM programs queries
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($admin)->putJson("/api/units/{$unit->id}/programs", [
            'program_assignments' => array_map(fn ($p) => [
                'program_id' => $p->id,
                'academic_year_level' => 1,
                'semester_number' => 1,
                'is_core' => true,
            ], $programs),
        ])->assertStatus(200)->assertJsonPath('data.programs_count', 6);
        $syncQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $programSelects = array_filter(
            $syncQueries,
            fn ($q) => str_contains(strtolower($q['query']), 'from "programs"') || str_contains(strtolower($q['query']), 'from `programs`')
        );
        // Should execute at most 3 small queries against programs (existing pluck, batch whereIn, detail reload) — NOT 6+ N+1 queries
        $this->assertLessThanOrEqual(4, count($programSelects), 'Detected N+1 program lookup queries during multi-program sync');

        // Seed 6 classes so listing endpoints have multiple rows to prove eager-loading bounds queries
        foreach ($programs as $idx => $p) {
            ClassGroup::create([
                'code' => "PERF-C{$idx}",
                'name' => "Perf Cohort {$idx}",
                'program_id' => $p->id,
                'academic_year_id' => $cal['ay']->id,
                'semester_id' => $cal['sem']->id,
                'capacity' => 30,
                'is_active' => true,
            ]);
        }

        // Test 2: Listing endpoints execute bounded constant query counts (no per-row N+1)
        foreach (['/api/departments', '/api/programs', '/api/units', '/api/classes'] as $url) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($admin)->getJson($url)->assertStatus(200);
            $queries = DB::getQueryLog();
            DB::disableQueryLog();

            $this->assertLessThanOrEqual(
                18,
                count($queries),
                "Endpoint {$url} executed ".count($queries).' queries (possible N+1 regression)'
            );
        }
    }
}
