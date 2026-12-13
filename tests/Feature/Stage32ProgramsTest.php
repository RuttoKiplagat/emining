<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\StudentStatus;
use App\Models\AcademicYear;
use App\Models\AdmissionApplication;
use App\Models\ClassGroup;
use App\Models\Department;
use App\Models\FeeStructure;
use App\Models\Intake;
use App\Models\Program;
use App\Models\Role;
use App\Models\Semester;
use App\Models\StudentProfile;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Stage32ProgramsTest extends TestCase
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

    public function test_unauthenticated_requests_to_programs_return_401(): void
    {
        $dept = Department::create(['code' => 'ICT', 'name' => 'Computing', 'is_active' => true]);
        $prog = Program::create([
            'department_id' => $dept->id,
            'code' => 'DICT',
            'name' => 'Diploma in ICT',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);

        $this->getJson('/api/programs')->assertStatus(401);
        $this->getJson("/api/programs/{$prog->id}")->assertStatus(401);
        $this->postJson('/api/programs', [
            'department_id' => $dept->id,
            'code' => 'NEWP',
            'name' => 'New Program',
            'level' => 'Certificate',
            'duration_months' => 12,
        ])->assertStatus(401);
        $this->putJson("/api/programs/{$prog->id}", [
            'department_id' => $dept->id,
            'code' => 'DICT',
            'name' => 'Updated',
            'level' => 'Diploma',
            'duration_months' => 24,
        ])->assertStatus(401);
        $this->patchJson("/api/programs/{$prog->id}/status", ['is_active' => false])->assertStatus(401);
        $this->deleteJson("/api/programs/{$prog->id}")->assertStatus(401);
    }

    public function test_program_listing_search_department_status_filters_pagination_and_overview_stats(): void
    {
        $admin = $this->createUserWithRole('admin');

        $ict = Department::create(['code' => 'ICT', 'name' => 'Computing & ICT', 'is_active' => true]);
        $bus = Department::create(['code' => 'BUS', 'name' => 'Business Administration', 'is_active' => true]);

        Unit::create([
            'department_id' => $ict->id,
            'code' => 'ICT101',
            'name' => 'Programming Fundamentals',
            'credit_hours' => 3,
            'type' => 'Core',
            'is_active' => true,
        ]);
        Unit::create([
            'department_id' => $ict->id,
            'code' => 'ICT102',
            'name' => 'Databases',
            'credit_hours' => 3,
            'type' => 'Core',
            'is_active' => true,
        ]);

        $p1 = Program::create([
            'department_id' => $ict->id,
            'code' => 'DICT',
            'name' => 'Diploma in ICT',
            'description' => 'Software engineering & networking',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);
        $p2 = Program::create([
            'department_id' => $bus->id,
            'code' => 'CBM',
            'name' => 'Certificate in Business Management',
            'description' => 'Entrepreneurship and accounting',
            'level' => 'Certificate',
            'duration_months' => 12,
            'is_active' => true,
        ]);
        $p3 = Program::create([
            'department_id' => $ict->id,
            'code' => 'OLD-IT',
            'name' => 'Legacy IT Curriculum',
            'description' => 'Retired syllabus',
            'level' => 'Certificate',
            'duration_months' => 6,
            'is_active' => false,
        ]);

        $studentUser = $this->createUserWithRole('student');
        StudentProfile::create([
            'user_id' => $studentUser->id,
            'admission_number' => 'EMI/32/001',
            'first_name' => 'Grace',
            'last_name' => 'Wanjiku',
            'program_id' => $p1->id,
            'status' => StudentStatus::ACTIVE,
        ]);

        // Paginated listing with true DB-wide stats independent of page size
        $listRes = $this->actingAs($admin)->getJson('/api/programs?per_page=2&page=1');
        $listRes->assertStatus(200)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('stats.total_programs', 3)
            ->assertJsonPath('stats.active_programs', 2)
            ->assertJsonPath('stats.inactive_programs', 1)
            ->assertJsonPath('stats.departments_with_programs', 2)
            ->assertJsonPath('stats.total_enrolled_students', 1)
            ->assertJsonPath('stats.total_department_units', 2);

        // Search by code / description + verify department_units_count
        $this->actingAs($admin)->getJson('/api/programs?search=networking')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'DICT')
            ->assertJsonPath('data.0.students_count', 1)
            ->assertJsonPath('data.0.department_units_count', 2);

        // Filter by department
        $this->actingAs($admin)->getJson("/api/programs?department_id={$bus->id}")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'CBM');

        // Filter by status: active only
        $this->actingAs($admin)->getJson('/api/programs?status=active')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data')
            ->assertJsonMissing(['code' => 'OLD-IT']);

        // Filter by status: inactive only
        $this->actingAs($admin)->getJson('/api/programs?status=inactive')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'OLD-IT');

        // Combined department + status filter
        $this->actingAs($admin)->getJson("/api/programs?department_id={$ict->id}&status=active")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'DICT');

        // Invalid query params rejected with 422
        $this->actingAs($admin)->getJson('/api/programs?status=archived')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $this->actingAs($admin)->getJson('/api/programs?per_page=500')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);

        // SQL injection string safely handled via parameterized binding
        $this->actingAs($admin)->getJson("/api/programs?search=' OR 1=1 --")
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
        $this->assertEquals(3, Program::count());
    }

    public function test_program_creation_normalization_duplicate_code_and_department_assignment_validation(): void
    {
        $registrar = $this->createUserWithRole('registrar');
        $activeDept = Department::create(['code' => 'ENG', 'name' => 'Engineering', 'is_active' => true]);
        $inactiveDept = Department::create(['code' => 'OLD', 'name' => 'Inactive Dept', 'is_active' => false]);
        $deletedDept = Department::create(['code' => 'DEL', 'name' => 'Deleted Dept', 'is_active' => true]);
        $deletedDept->delete();

        // Valid creation normalizes code to uppercase & trims whitespace
        $createRes = $this->actingAs($registrar)->postJson('/api/programs', [
            'department_id' => $activeDept->id,
            'code' => '  dip-eng-01 ',
            'name' => '  Diploma in Electrical Engineering  ',
            'description' => '  Power systems & automation  ',
            'duration_months' => 30,
            'level' => ' Diploma ',
            'is_active' => true,
        ]);
        $createRes->assertStatus(201)
            ->assertJsonPath('data.code', 'DIP-ENG-01')
            ->assertJsonPath('data.name', 'Diploma in Electrical Engineering')
            ->assertJsonPath('data.level', 'Diploma')
            ->assertJsonPath('data.duration_months', 30)
            ->assertJsonPath('data.department.code', 'ENG');

        // Duplicate code (different case) rejected with 422
        $this->actingAs($registrar)->postJson('/api/programs', [
            'department_id' => $activeDept->id,
            'code' => 'dip-eng-01',
            'name' => 'Duplicate Program',
            'duration_months' => 24,
            'level' => 'Diploma',
        ])->assertStatus(422)->assertJsonValidationErrors(['code']);

        // Soft-deleted program code collision returns clean 422 instead of 500 SQL error
        $temp = Program::create([
            'department_id' => $activeDept->id,
            'code' => 'TEMP-PROG',
            'name' => 'Temporary Program',
            'duration_months' => 12,
            'level' => 'Certificate',
        ]);
        $temp->delete();

        $this->actingAs($registrar)->postJson('/api/programs', [
            'department_id' => $activeDept->id,
            'code' => 'TEMP-PROG',
            'name' => 'Reused Code Program',
            'duration_months' => 12,
            'level' => 'Certificate',
        ])->assertStatus(422)->assertJsonValidationErrors(['code']);

        // Cannot assign to nonexistent, soft-deleted, or inactive department
        foreach ([999999, $deletedDept->id, $inactiveDept->id] as $badDeptId) {
            $this->actingAs($registrar)->postJson('/api/programs', [
                'department_id' => $badDeptId,
                'code' => "BAD-{$badDeptId}",
                'name' => 'Invalid Department Program',
                'duration_months' => 12,
                'level' => 'Certificate',
            ])->assertStatus(422)->assertJsonValidationErrors(['department_id']);
        }

        // Validation errors: invalid code chars, >50 chars, bad duration
        $this->actingAs($registrar)->postJson('/api/programs', [
            'department_id' => $activeDept->id,
            'code' => 'BAD$CODE!',
            'name' => 'A',
            'duration_months' => 0,
            'level' => 'Diploma',
        ])->assertStatus(422)->assertJsonValidationErrors(['code', 'name', 'duration_months']);

        $this->actingAs($registrar)->postJson('/api/programs', [
            'department_id' => $activeDept->id,
            'code' => str_repeat('P', 55),
            'name' => 'Too Long Code',
            'duration_months' => 150,
            'level' => 'Diploma',
        ])->assertStatus(422)->assertJsonValidationErrors(['code', 'duration_months']);
    }

    public function test_program_editing_department_reassignment_and_status_toggle(): void
    {
        $admin = $this->createUserWithRole('admin');
        $d1 = Department::create(['code' => 'ICT', 'name' => 'ICT', 'is_active' => true]);
        $d2 = Department::create(['code' => 'ENG', 'name' => 'Engineering', 'is_active' => true]);
        $dInactive = Department::create(['code' => 'ARC', 'name' => 'Archived', 'is_active' => false]);

        $p1 = Program::create([
            'department_id' => $d1->id,
            'code' => 'DICT',
            'name' => 'Diploma in ICT',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);
        $p2 = Program::create([
            'department_id' => $d2->id,
            'code' => 'DENG',
            'name' => 'Diploma in Engineering',
            'level' => 'Diploma',
            'duration_months' => 36,
            'is_active' => true,
        ]);

        // Reassign to valid active department & update metadata keeping own code
        $this->actingAs($admin)->putJson("/api/programs/{$p1->id}", [
            'department_id' => $d2->id,
            'code' => 'dict',
            'name' => 'Higher Diploma in ICT',
            'description' => 'Updated syllabus',
            'level' => 'Higher Diploma',
            'duration_months' => 36,
            'is_active' => true,
        ])->assertStatus(200)
            ->assertJsonPath('data.code', 'DICT')
            ->assertJsonPath('data.department_id', $d2->id)
            ->assertJsonPath('data.level', 'Higher Diploma')
            ->assertJsonPath('data.duration_months', 36);

        // Cannot collide with another program's code
        $this->actingAs($admin)->putJson("/api/programs/{$p1->id}", [
            'department_id' => $d2->id,
            'code' => 'DENG',
            'name' => 'Collision Test',
            'level' => 'Diploma',
            'duration_months' => 24,
        ])->assertStatus(422)->assertJsonValidationErrors(['code']);

        // Cannot reassign to inactive department
        $this->actingAs($admin)->putJson("/api/programs/{$p1->id}", [
            'department_id' => $dInactive->id,
            'code' => 'DICT',
            'name' => 'Reassign to Inactive',
            'level' => 'Diploma',
            'duration_months' => 24,
        ])->assertStatus(422)->assertJsonValidationErrors(['department_id']);

        // Dedicated status endpoint: deactivate & activate
        $this->actingAs($admin)->patchJson("/api/programs/{$p1->id}/status", [
            'is_active' => false,
        ])->assertStatus(200)->assertJsonPath('data.is_active', false);
        $this->assertFalse($p1->fresh()->is_active);

        $this->actingAs($admin)->patchJson("/api/programs/{$p1->id}/status", [
            'is_active' => true,
        ])->assertStatus(200)->assertJsonPath('data.is_active', true);
        $this->assertTrue($p1->fresh()->is_active);

        // Invalid status payload returns 422
        $this->actingAs($admin)->patchJson("/api/programs/{$p1->id}/status", [
            'is_active' => 'invalid-bool',
        ])->assertStatus(422)->assertJsonValidationErrors(['is_active']);

        // Editing an existing program whose owning department was later deactivated still succeeds when department_id is unchanged
        $d2->update(['is_active' => false]);
        $this->actingAs($admin)->putJson("/api/programs/{$p2->id}", [
            'department_id' => $d2->id,
            'code' => 'DENG',
            'name' => 'Diploma in Engineering (Revised)',
            'level' => 'Diploma',
            'duration_months' => 36,
            'is_active' => false,
        ])->assertStatus(200)->assertJsonPath('data.name', 'Diploma in Engineering (Revised)');
    }

    public function test_program_details_and_comprehensive_deletion_safeguards(): void
    {
        $admin = $this->createUserWithRole('admin');
        $dept = Department::create(['code' => 'ICT', 'name' => 'Computing & ICT', 'is_active' => true]);

        Unit::create([
            'department_id' => $dept->id,
            'code' => 'ICT201',
            'name' => 'Web Engineering',
            'credit_hours' => 4,
            'type' => 'Core',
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

        // Program with class group, fee structure, admission application, and student
        $prog = Program::create([
            'department_id' => $dept->id,
            'code' => 'DIT',
            'name' => 'Diploma in IT',
            'description' => 'Full stack IT training',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);

        ClassGroup::create([
            'name' => 'DIT-2026-A',
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'program_id' => $prog->id,
            'intake_id' => $intake->id,
            'capacity' => 40,
        ]);

        $detailsRes = $this->actingAs($admin)->getJson("/api/programs/{$prog->id}");
        $detailsRes->assertStatus(200)
            ->assertJsonPath('data.code', 'DIT')
            ->assertJsonPath('data.department.code', 'ICT')
            ->assertJsonPath('data.department_units_count', 1)
            ->assertJsonCount(1, 'data.department_units')
            ->assertJsonPath('data.department_units.0.code', 'ICT201')
            ->assertJsonPath('data.classes_count', 1)
            ->assertJsonPath('data.classes.0.name', 'DIT-2026-A');

        // Safeguard 1: ClassGroup blocks deletion
        $this->actingAs($admin)->deleteJson("/api/programs/{$prog->id}")
            ->assertStatus(422)
            ->assertJsonFragment(['Cannot delete program with associated class groups.']);

        // Safeguard 2: FeeStructure blocks deletion
        $progFee = Program::create([
            'department_id' => $dept->id,
            'code' => 'PFEE',
            'name' => 'Fee Linked Program',
            'level' => 'Certificate',
            'duration_months' => 12,
        ]);
        FeeStructure::create([
            'name' => 'Tuition Fee',
            'program_id' => $progFee->id,
            'academic_year_id' => $ay->id,
            'amount' => 25000,
            'type' => 'tuition',
            'is_active' => true,
        ]);
        $this->actingAs($admin)->deleteJson("/api/programs/{$progFee->id}")
            ->assertStatus(422)
            ->assertJsonFragment(['Cannot delete program with associated fee structures.']);

        // Safeguard 3: AdmissionApplication blocks deletion
        $progApp = Program::create([
            'department_id' => $dept->id,
            'code' => 'PAPP',
            'name' => 'Application Linked Program',
            'level' => 'Certificate',
            'duration_months' => 12,
        ]);
        AdmissionApplication::create([
            'first_name' => 'Alex',
            'last_name' => 'Kiprop',
            'email' => 'alex@test.local',
            'phone' => '0712345678',
            'dob' => '2004-05-10',
            'gender' => 'Male',
            'program_id' => $progApp->id,
            'intake_id' => $intake->id,
            'status' => 'pending',
        ]);
        $this->actingAs($admin)->deleteJson("/api/programs/{$progApp->id}")
            ->assertStatus(422)
            ->assertJsonFragment(['Cannot delete program with associated admission applications.']);

        // Safeguard 4: Isolated program deletes cleanly
        $isolated = Program::create([
            'department_id' => $dept->id,
            'code' => 'PISO',
            'name' => 'Isolated Program',
            'level' => 'Short Course',
            'duration_months' => 3,
        ]);
        $this->actingAs($admin)->deleteJson("/api/programs/{$isolated->id}")
            ->assertStatus(200)
            ->assertJsonPath('success', true);
        $this->assertSoftDeleted('programs', ['id' => $isolated->id]);
    }

    public function test_rbac_authorization_across_all_seven_roles(): void
    {
        $dept = Department::create(['code' => 'ICT', 'name' => 'ICT', 'is_active' => true]);
        $prog = Program::create([
            'department_id' => $dept->id,
            'code' => 'RBAC-P',
            'name' => 'RBAC Program',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);

        // Roles with programs.view + programs.manage: super_admin, admin, registrar
        foreach (['super_admin', 'admin', 'registrar'] as $slug) {
            $user = $this->createUserWithRole($slug);
            $this->actingAs($user)->getJson('/api/programs')->assertStatus(200);
            $this->actingAs($user)->getJson("/api/programs/{$prog->id}")->assertStatus(200);
            $this->actingAs($user)->patchJson("/api/programs/{$prog->id}/status", ['is_active' => false])->assertStatus(200);
            $this->actingAs($user)->patchJson("/api/programs/{$prog->id}/status", ['is_active' => true])->assertStatus(200);
        }

        // Roles with programs.view ONLY (no programs.manage): admissions_officer, teacher, student
        foreach (['admissions_officer', 'teacher', 'student'] as $slug) {
            $user = $this->createUserWithRole($slug);
            $this->actingAs($user)->getJson('/api/programs')->assertStatus(200);
            $this->actingAs($user)->getJson("/api/programs/{$prog->id}")->assertStatus(200);
            $this->actingAs($user)->postJson('/api/programs', [
                'department_id' => $dept->id,
                'code' => "NO{$slug}",
                'name' => 'Blocked',
                'level' => 'Diploma',
                'duration_months' => 12,
            ])->assertStatus(403);
            $this->actingAs($user)->putJson("/api/programs/{$prog->id}", [
                'department_id' => $dept->id,
                'code' => 'RBAC-P',
                'name' => 'Blocked',
                'level' => 'Diploma',
                'duration_months' => 24,
            ])->assertStatus(403);
            $this->actingAs($user)->patchJson("/api/programs/{$prog->id}/status", ['is_active' => false])->assertStatus(403);
            $this->actingAs($user)->deleteJson("/api/programs/{$prog->id}")->assertStatus(403);
        }

        // Role with NO programs permissions: finance_officer
        $finance = $this->createUserWithRole('finance_officer');
        $this->actingAs($finance)->getJson('/api/programs')->assertStatus(403);
        $this->actingAs($finance)->getJson("/api/programs/{$prog->id}")->assertStatus(403);
        $this->actingAs($finance)->postJson('/api/programs', [
            'department_id' => $dept->id,
            'code' => 'BLKFIN',
            'name' => 'Blocked Finance',
            'level' => 'Diploma',
            'duration_months' => 12,
        ])->assertStatus(403);
        $this->actingAs($finance)->patchJson("/api/programs/{$prog->id}/status", ['is_active' => false])->assertStatus(403);
        $this->actingAs($finance)->deleteJson("/api/programs/{$prog->id}")->assertStatus(403);
    }
}
