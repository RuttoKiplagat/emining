<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\StudentStatus;
use App\Enums\TeacherStatus;
use App\Models\AcademicYear;
use App\Models\ClassGroup;
use App\Models\Department;
use App\Models\ExamPaper;
use App\Models\ExamPeriod;
use App\Models\Intake;
use App\Models\Program;
use App\Models\Role;
use App\Models\Semester;
use App\Models\StudentProfile;
use App\Models\StudentUnitResult;
use App\Models\TeacherAssignment;
use App\Models\TeacherProfile;
use App\Models\Unit;
use App\Models\UnitRegistration;
use App\Models\UnitRegistrationItem;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Stage33UnitsTest extends TestCase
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

    public function test_unauthenticated_requests_to_units_return_401(): void
    {
        $dept = Department::create(['code' => 'ICT', 'name' => 'Computing', 'is_active' => true]);
        $unit = Unit::create([
            'department_id' => $dept->id,
            'code' => 'ICT101',
            'name' => 'Programming',
            'credit_hours' => 3,
            'type' => 'Core',
            'is_active' => true,
        ]);

        $this->getJson('/api/units')->assertStatus(401);
        $this->getJson("/api/units/{$unit->id}")->assertStatus(401);
        $this->postJson('/api/units', [
            'department_id' => $dept->id,
            'code' => 'ICT102',
            'name' => 'Web Dev',
            'credit_hours' => 3,
            'type' => 'Core',
        ])->assertStatus(401);
        $this->putJson("/api/units/{$unit->id}", [
            'department_id' => $dept->id,
            'code' => 'ICT101',
            'name' => 'Updated',
            'credit_hours' => 4,
            'type' => 'Core',
        ])->assertStatus(401);
        $this->patchJson("/api/units/{$unit->id}/status", ['is_active' => false])->assertStatus(401);
        $this->putJson("/api/units/{$unit->id}/programs", ['program_ids' => []])->assertStatus(401);
        $this->deleteJson("/api/units/{$unit->id}")->assertStatus(401);
    }

    public function test_unit_listing_search_department_program_status_filters_pagination_and_overview_stats(): void
    {
        $admin = $this->createUserWithRole('admin');

        $ict = Department::create(['code' => 'ICT', 'name' => 'Computing & ICT', 'is_active' => true]);
        $bus = Department::create(['code' => 'BUS', 'name' => 'Business Studies', 'is_active' => true]);

        $dict = Program::create([
            'department_id' => $ict->id,
            'code' => 'DICT',
            'name' => 'Diploma in ICT',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);
        $dbm = Program::create([
            'department_id' => $bus->id,
            'code' => 'DBM',
            'name' => 'Diploma in Business',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);

        // Shared unit assigned to BOTH programs
        $u1 = Unit::create([
            'department_id' => $ict->id,
            'code' => 'COM101',
            'name' => 'Communication & Digital Skills',
            'description' => 'Foundational communication and office computing',
            'credit_hours' => 3,
            'type' => 'Core',
            'is_active' => true,
        ]);
        $u1->programs()->attach([
            $dict->id => ['academic_year_level' => 1, 'semester_number' => 1, 'is_core' => true],
            $dbm->id => ['academic_year_level' => 1, 'semester_number' => 2, 'is_core' => false],
        ]);

        $u2 = Unit::create([
            'department_id' => $bus->id,
            'code' => 'ACC201',
            'name' => 'Financial Accounting II',
            'description' => 'Corporate reporting standards',
            'credit_hours' => 4,
            'type' => 'Elective',
            'is_active' => true,
        ]);
        $u2->programs()->attach($dbm->id, ['academic_year_level' => 2, 'semester_number' => 1, 'is_core' => false]);

        $u3 = Unit::create([
            'department_id' => $ict->id,
            'code' => 'OLD100',
            'name' => 'Retired Legacy Unit',
            'description' => 'Archived curriculum',
            'credit_hours' => 2,
            'type' => 'Core',
            'is_active' => false,
        ]);

        // Paginated listing + DB-wide overview stats
        $listRes = $this->actingAs($admin)->getJson('/api/units?per_page=2&page=1');
        $listRes->assertStatus(200)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('stats.total_units', 3)
            ->assertJsonPath('stats.active_units', 2)
            ->assertJsonPath('stats.inactive_units', 1)
            ->assertJsonPath('stats.core_units', 2)
            ->assertJsonPath('stats.elective_units', 1)
            ->assertJsonPath('stats.units_assigned_to_programs', 2);

        // Search by code / description & verify programs_count=2 on shared unit
        $this->actingAs($admin)->getJson('/api/units?search=COM101')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'COM101')
            ->assertJsonPath('data.0.programs_count', 2);

        // Filter by program_id (shared unit appears under BOTH DICT and DBM)
        $this->actingAs($admin)->getJson("/api/units?program_id={$dict->id}")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'COM101');

        $this->actingAs($admin)->getJson("/api/units?program_id={$dbm->id}")
            ->assertStatus(200)
            ->assertJsonCount(2, 'data');

        // Filter by department_id
        $this->actingAs($admin)->getJson("/api/units?department_id={$bus->id}")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'ACC201');

        // Filter by status (active / inactive)
        $this->actingAs($admin)->getJson('/api/units?status=inactive')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'OLD100');

        $this->actingAs($admin)->getJson('/api/units?status=active')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data')
            ->assertJsonMissing(['code' => 'OLD100']);

        // Combined filters: department + status + program
        $this->actingAs($admin)->getJson("/api/units?department_id={$ict->id}&status=active&program_id={$dict->id}")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'COM101');

        // Invalid query filters rejected with 422
        $this->actingAs($admin)->getJson('/api/units?status=archived')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $this->actingAs($admin)->getJson('/api/units?per_page=500')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);

        // SQL injection string safely handled
        $this->actingAs($admin)->getJson("/api/units?search=' OR 1=1 --")
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
        $this->assertEquals(3, Unit::count());
    }

    public function test_unit_creation_with_shared_program_assignments_and_validation(): void
    {
        $registrar = $this->createUserWithRole('registrar');
        $activeDept = Department::create(['code' => 'ICT', 'name' => 'Computing', 'is_active' => true]);
        $inactiveDept = Department::create(['code' => 'OLD', 'name' => 'Inactive Dept', 'is_active' => false]);

        $p1 = Program::create([
            'department_id' => $activeDept->id,
            'code' => 'DICT',
            'name' => 'Diploma in ICT',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);
        $p2 = Program::create([
            'department_id' => $activeDept->id,
            'code' => 'CICT',
            'name' => 'Certificate in ICT',
            'level' => 'Certificate',
            'duration_months' => 12,
            'is_active' => true,
        ]);
        $pInactive = Program::create([
            'department_id' => $activeDept->id,
            'code' => 'POLD',
            'name' => 'Inactive Program',
            'level' => 'Certificate',
            'duration_months' => 12,
            'is_active' => false,
        ]);
        $pDeleted = Program::create([
            'department_id' => $activeDept->id,
            'code' => 'PDEL',
            'name' => 'Deleted Program',
            'level' => 'Certificate',
            'duration_months' => 12,
            'is_active' => true,
        ]);
        $pDeleted->delete();

        // Create unit shared across two active programs with distinct year/semester/is_core metadata
        $createRes = $this->actingAs($registrar)->postJson('/api/units', [
            'department_id' => $activeDept->id,
            'code' => '  ict-105 ',
            'name' => '  Database Systems  ',
            'description' => '  Relational database modeling & SQL  ',
            'credit_hours' => 4,
            'type' => 'core',
            'is_active' => true,
            'program_assignments' => [
                ['program_id' => $p1->id, 'academic_year_level' => 1, 'semester_number' => 2, 'is_core' => true],
                ['program_id' => $p2->id, 'academic_year_level' => 1, 'semester_number' => 1, 'is_core' => false],
            ],
        ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('data.code', 'ICT-105')
            ->assertJsonPath('data.name', 'Database Systems')
            ->assertJsonPath('data.type', 'Core')
            ->assertJsonPath('data.credit_hours', 4)
            ->assertJsonPath('data.programs_count', 2);

        // Verify bidirectional relationship on Program::units()
        $this->assertEquals(1, $p1->fresh()->units()->count());
        $this->assertEquals(1, $p2->fresh()->units()->count());

        // Duplicate code (different case) rejected with 422
        $this->actingAs($registrar)->postJson('/api/units', [
            'department_id' => $activeDept->id,
            'code' => 'ict-105',
            'name' => 'Duplicate Unit',
            'credit_hours' => 3,
            'type' => 'Core',
        ])->assertStatus(422)->assertJsonValidationErrors(['code']);

        // Soft-deleted code collision returns 422 instead of SQL 500
        $temp = Unit::create([
            'department_id' => $activeDept->id,
            'code' => 'TMP999',
            'name' => 'Temp Unit',
            'credit_hours' => 3,
            'type' => 'Core',
        ]);
        $temp->delete();

        $this->actingAs($registrar)->postJson('/api/units', [
            'department_id' => $activeDept->id,
            'code' => 'TMP999',
            'name' => 'Reused Deleted Code',
            'credit_hours' => 3,
            'type' => 'Core',
        ])->assertStatus(422)->assertJsonValidationErrors(['code']);

        // Reject inactive or invalid department
        foreach ([999999, $inactiveDept->id] as $badDeptId) {
            $this->actingAs($registrar)->postJson('/api/units', [
                'department_id' => $badDeptId,
                'code' => "BD{$badDeptId}",
                'name' => 'Bad Dept Unit',
                'credit_hours' => 3,
                'type' => 'Core',
            ])->assertStatus(422)->assertJsonValidationErrors(['department_id']);
        }

        // Reject nonexistent, inactive, or soft-deleted program associations
        foreach ([999999, $pInactive->id, $pDeleted->id] as $badProgId) {
            $this->actingAs($registrar)->postJson('/api/units', [
                'department_id' => $activeDept->id,
                'code' => "BP{$badProgId}",
                'name' => 'Bad Program Unit',
                'credit_hours' => 3,
                'type' => 'Core',
                'program_assignments' => [
                    ['program_id' => $badProgId, 'academic_year_level' => 1, 'semester_number' => 1, 'is_core' => true],
                ],
            ])->assertStatus(422)->assertJsonValidationErrors(['program_assignments.0.program_id']);
        }

        // Reject out-of-bounds credit hours and invalid code characters
        $this->actingAs($registrar)->postJson('/api/units', [
            'department_id' => $activeDept->id,
            'code' => 'BAD$UNIT!',
            'name' => 'A',
            'credit_hours' => 50,
            'type' => 'InvalidType',
        ])->assertStatus(422)->assertJsonValidationErrors(['code', 'name', 'credit_hours', 'type']);
    }

    public function test_unit_editing_program_sync_and_status_activation_deactivation(): void
    {
        $admin = $this->createUserWithRole('admin');
        $dept = Department::create(['code' => 'ENG', 'name' => 'Engineering', 'is_active' => true]);
        $p1 = Program::create([
            'department_id' => $dept->id,
            'code' => 'DENG',
            'name' => 'Diploma in Engineering',
            'level' => 'Diploma',
            'duration_months' => 36,
            'is_active' => true,
        ]);
        $p2 = Program::create([
            'department_id' => $dept->id,
            'code' => 'CENG',
            'name' => 'Certificate in Engineering',
            'level' => 'Certificate',
            'duration_months' => 18,
            'is_active' => true,
        ]);
        $pInactive = Program::create([
            'department_id' => $dept->id,
            'code' => 'IENG',
            'name' => 'Inactive Engineering',
            'level' => 'Certificate',
            'duration_months' => 12,
            'is_active' => false,
        ]);

        $unit = Unit::create([
            'department_id' => $dept->id,
            'code' => 'ENG101',
            'name' => 'Engineering Mathematics I',
            'credit_hours' => 3,
            'type' => 'Core',
            'is_active' => true,
        ]);

        // Dedicated program sync endpoint assigns both active programs
        $syncRes = $this->actingAs($admin)->putJson("/api/units/{$unit->id}/programs", [
            'program_assignments' => [
                ['program_id' => $p1->id, 'academic_year_level' => 1, 'semester_number' => 1, 'is_core' => true],
                ['program_id' => $p2->id, 'academic_year_level' => 1, 'semester_number' => 2, 'is_core' => false],
            ],
        ]);
        $syncRes->assertStatus(200)
            ->assertJsonPath('data.programs_count', 2)
            ->assertJsonCount(2, 'data.programs');

        // Reject newly adding an inactive program via sync endpoint
        $this->actingAs($admin)->putJson("/api/units/{$unit->id}/programs", [
            'program_assignments' => [
                ['program_id' => $pInactive->id, 'academic_year_level' => 1, 'semester_number' => 1, 'is_core' => true],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['program_assignments.0.program_id']);

        // Update unit metadata while keeping own code & updating program list
        $this->actingAs($admin)->putJson("/api/units/{$unit->id}", [
            'department_id' => $dept->id,
            'code' => 'eng101',
            'name' => 'Engineering Mathematics I (Revised)',
            'credit_hours' => 4,
            'type' => 'Core',
            'is_active' => true,
            'program_ids' => [$p1->id],
        ])->assertStatus(200)
            ->assertJsonPath('data.code', 'ENG101')
            ->assertJsonPath('data.credit_hours', 4)
            ->assertJsonPath('data.programs_count', 1);

        // Status toggle endpoint: deactivate & activate
        $this->actingAs($admin)->patchJson("/api/units/{$unit->id}/status", ['is_active' => false])
            ->assertStatus(200)
            ->assertJsonPath('data.is_active', false);
        $this->assertFalse($unit->fresh()->is_active);

        $this->actingAs($admin)->patchJson("/api/units/{$unit->id}/status", ['is_active' => true])
            ->assertStatus(200)
            ->assertJsonPath('data.is_active', true);
        $this->assertTrue($unit->fresh()->is_active);

        // Invalid boolean rejected
        $this->actingAs($admin)->patchJson("/api/units/{$unit->id}/status", ['is_active' => 'maybe'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['is_active']);
    }

    public function test_unit_details_and_comprehensive_deletion_safeguards(): void
    {
        $admin = $this->createUserWithRole('admin');
        $dept = Department::create(['code' => 'ICT', 'name' => 'Computing & ICT', 'is_active' => true]);
        $prog = Program::create([
            'department_id' => $dept->id,
            'code' => 'DICT',
            'name' => 'Diploma in ICT',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);
        $ay = AcademicYear::create([
            'code' => 'AY26',
            'name' => '2026/2027',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
        ]);
        $sem = Semester::create([
            'academic_year_id' => $ay->id,
            'code' => 'S1-26',
            'name' => 'Semester 1',
            'start_date' => '2026-01-10',
            'end_date' => '2026-05-10',
            'is_active' => true,
        ]);
        $intake = Intake::create([
            'academic_year_id' => $ay->id,
            'name' => 'Jan 2026',
            'start_date' => '2026-01-05',
            'end_date' => '2026-01-31',
            'is_active' => true,
        ]);

        $baseUnit = Unit::create([
            'department_id' => $dept->id,
            'code' => 'ICT101',
            'name' => 'Intro Programming',
            'credit_hours' => 3,
            'type' => 'Core',
            'is_active' => true,
        ]);
        $advUnit = Unit::create([
            'department_id' => $dept->id,
            'code' => 'ICT201',
            'name' => 'Data Structures',
            'credit_hours' => 4,
            'type' => 'Core',
            'is_active' => true,
        ]);
        $advUnit->prerequisites()->attach($baseUnit->id);
        $advUnit->programs()->attach($prog->id, ['academic_year_level' => 2, 'semester_number' => 1, 'is_core' => true]);

        // Details endpoint returns full academic graph safely
        $detailRes = $this->actingAs($admin)->getJson("/api/units/{$advUnit->id}");
        $detailRes->assertStatus(200)
            ->assertJsonPath('data.code', 'ICT201')
            ->assertJsonPath('data.department.code', 'ICT')
            ->assertJsonPath('data.programs_count', 1)
            ->assertJsonPath('data.programs.0.code', 'DICT')
            ->assertJsonPath('data.programs.0.academic_year_level', 2)
            ->assertJsonPath('data.programs.0.semester_number', 1)
            ->assertJsonPath('data.prerequisites_count', 1)
            ->assertJsonPath('data.prerequisites.0.code', 'ICT101');

        // Safeguard 1: Prerequisite dependency blocks deleting ICT101
        $this->actingAs($admin)->deleteJson("/api/units/{$baseUnit->id}")
            ->assertStatus(422)
            ->assertJsonFragment(['Cannot delete unit referenced as a prerequisite.']);

        // Safeguard 2: Program assignment blocks deleting ICT201
        $this->actingAs($admin)->deleteJson("/api/units/{$advUnit->id}")
            ->assertStatus(422)
            ->assertJsonFragment(['Cannot delete unit assigned to active programs.']);

        // Safeguard 3: ExamPaper blocks deletion
        $uExam = Unit::create([
            'department_id' => $dept->id,
            'code' => 'EXM101',
            'name' => 'Exam Linked Unit',
            'credit_hours' => 3,
            'type' => 'Core',
        ]);
        $period = ExamPeriod::create([
            'name' => 'May 2026 Exams',
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'start_date' => '2026-05-01',
            'end_date' => '2026-05-15',
            'status' => 'open',
        ]);
        ExamPaper::create([
            'exam_period_id' => $period->id,
            'unit_id' => $uExam->id,
            'max_score' => 100,
            'weight' => 70,
            'status' => 'draft',
        ]);
        $this->actingAs($admin)->deleteJson("/api/units/{$uExam->id}")
            ->assertStatus(422)
            ->assertJsonFragment(['Cannot delete unit with associated examination papers.']);

        // Safeguard 4: StudentUnitResult blocks deletion
        $uRes = Unit::create([
            'department_id' => $dept->id,
            'code' => 'RES101',
            'name' => 'Results Linked Unit',
            'credit_hours' => 3,
            'type' => 'Core',
        ]);
        $stuUser = $this->createUserWithRole('student');
        $stuProfile = StudentProfile::create([
            'user_id' => $stuUser->id,
            'admission_number' => 'EMI/33/001',
            'first_name' => 'Peter',
            'last_name' => 'Kamau',
            'program_id' => $prog->id,
            'intake_id' => $intake->id,
            'status' => StudentStatus::ACTIVE,
        ]);
        StudentUnitResult::create([
            'student_profile_id' => $stuProfile->id,
            'unit_id' => $uRes->id,
            'semester_id' => $sem->id,
            'coursework_score' => 25,
            'exam_score' => 55,
            'total_score' => 80,
            'grade' => 'A',
            'grade_point' => 4.0,
            'credit_hours' => 3,
            'credit_points' => 12,
            'result_status' => 'published',
            'is_published' => true,
        ]);
        $this->actingAs($admin)->deleteJson("/api/units/{$uRes->id}")
            ->assertStatus(422)
            ->assertJsonFragment(['Cannot delete unit with student academic results.']);

        // Safeguard 5: TeacherAssignment blocks deletion
        $uTch = Unit::create([
            'department_id' => $dept->id,
            'code' => 'TCH101',
            'name' => 'Teacher Linked Unit',
            'credit_hours' => 3,
            'type' => 'Core',
        ]);
        $tchUser = $this->createUserWithRole('teacher');
        $tchProfile = TeacherProfile::create([
            'user_id' => $tchUser->id,
            'employee_number' => 'STF/33/001',
            'first_name' => 'Grace',
            'last_name' => 'Mutua',
            'status' => TeacherStatus::ACTIVE,
        ]);
        $cls = ClassGroup::create([
            'name' => 'DICT-26-A',
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'program_id' => $prog->id,
            'intake_id' => $intake->id,
            'capacity' => 30,
        ]);
        TeacherAssignment::create([
            'teacher_profile_id' => $tchProfile->id,
            'class_group_id' => $cls->id,
            'unit_id' => $uTch->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
        ]);
        $this->actingAs($admin)->deleteJson("/api/units/{$uTch->id}")
            ->assertStatus(422)
            ->assertJsonFragment(['Cannot delete unit with teacher assignments.']);

        // Safeguard 6: UnitRegistrationItem blocks deletion
        $uReg = Unit::create([
            'department_id' => $dept->id,
            'code' => 'REG101',
            'name' => 'Registration Linked Unit',
            'credit_hours' => 3,
            'type' => 'Core',
        ]);
        $reg = UnitRegistration::create([
            'student_profile_id' => $stuProfile->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'status' => 'approved',
        ]);
        UnitRegistrationItem::create([
            'unit_registration_id' => $reg->id,
            'unit_id' => $uReg->id,
            'status' => 'enrolled',
        ]);
        $this->actingAs($admin)->deleteJson("/api/units/{$uReg->id}")
            ->assertStatus(422)
            ->assertJsonFragment(['Cannot delete unit with student registrations.']);

        // Unassigning program from advUnit allows clean soft-deletion
        $this->actingAs($admin)->putJson("/api/units/{$advUnit->id}/programs", ['program_ids' => []])
            ->assertStatus(200)
            ->assertJsonPath('data.programs_count', 0);

        $this->actingAs($admin)->deleteJson("/api/units/{$advUnit->id}")
            ->assertStatus(200)
            ->assertJsonPath('success', true);
        $this->assertSoftDeleted('units', ['id' => $advUnit->id]);
    }

    public function test_rbac_authorization_across_all_seven_roles(): void
    {
        $dept = Department::create(['code' => 'ICT', 'name' => 'ICT', 'is_active' => true]);
        $prog = Program::create([
            'department_id' => $dept->id,
            'code' => 'DICT',
            'name' => 'Diploma in ICT',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);
        $unit = Unit::create([
            'department_id' => $dept->id,
            'code' => 'RBAC-U',
            'name' => 'RBAC Unit',
            'credit_hours' => 3,
            'type' => 'Core',
            'is_active' => true,
        ]);

        // Roles with units.view + units.manage: super_admin, admin, registrar
        foreach (['super_admin', 'admin', 'registrar'] as $slug) {
            $user = $this->createUserWithRole($slug);
            $this->actingAs($user)->getJson('/api/units')->assertStatus(200);
            $this->actingAs($user)->getJson("/api/units/{$unit->id}")->assertStatus(200);
            $this->actingAs($user)->patchJson("/api/units/{$unit->id}/status", ['is_active' => false])->assertStatus(200);
            $this->actingAs($user)->patchJson("/api/units/{$unit->id}/status", ['is_active' => true])->assertStatus(200);
            $this->actingAs($user)->putJson("/api/units/{$unit->id}/programs", ['program_ids' => [$prog->id]])->assertStatus(200);
        }

        // Roles with units.view ONLY (no units.manage): teacher, student
        foreach (['teacher', 'student'] as $slug) {
            $user = $this->createUserWithRole($slug);
            $this->actingAs($user)->getJson('/api/units')->assertStatus(200);
            $this->actingAs($user)->getJson("/api/units/{$unit->id}")->assertStatus(200);
            $this->actingAs($user)->postJson('/api/units', [
                'department_id' => $dept->id,
                'code' => "NO{$slug}",
                'name' => 'Blocked',
                'credit_hours' => 3,
                'type' => 'Core',
            ])->assertStatus(403);
            $this->actingAs($user)->putJson("/api/units/{$unit->id}", [
                'department_id' => $dept->id,
                'code' => 'RBAC-U',
                'name' => 'Blocked',
                'credit_hours' => 3,
                'type' => 'Core',
            ])->assertStatus(403);
            $this->actingAs($user)->patchJson("/api/units/{$unit->id}/status", ['is_active' => false])->assertStatus(403);
            $this->actingAs($user)->putJson("/api/units/{$unit->id}/programs", ['program_ids' => []])->assertStatus(403);
            $this->actingAs($user)->deleteJson("/api/units/{$unit->id}")->assertStatus(403);
        }

        // Roles with NO units permissions: admissions_officer, finance_officer
        foreach (['admissions_officer', 'finance_officer'] as $slug) {
            $user = $this->createUserWithRole($slug);
            $this->actingAs($user)->getJson('/api/units')->assertStatus(403);
            $this->actingAs($user)->getJson("/api/units/{$unit->id}")->assertStatus(403);
            $this->actingAs($user)->postJson('/api/units', [
                'department_id' => $dept->id,
                'code' => "BLK{$slug}",
                'name' => 'Blocked',
                'credit_hours' => 3,
                'type' => 'Core',
            ])->assertStatus(403);
            $this->actingAs($user)->patchJson("/api/units/{$unit->id}/status", ['is_active' => false])->assertStatus(403);
            $this->actingAs($user)->putJson("/api/units/{$unit->id}/programs", ['program_ids' => []])->assertStatus(403);
            $this->actingAs($user)->deleteJson("/api/units/{$unit->id}")->assertStatus(403);
        }
    }
}
