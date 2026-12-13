<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\StudentStatus;
use App\Enums\TeacherStatus;
use App\Models\AcademicYear;
use App\Models\ClassGroup;
use App\Models\Department;
use App\Models\Intake;
use App\Models\Program;
use App\Models\Role;
use App\Models\Semester;
use App\Models\StudentProfile;
use App\Models\TeacherAssignment;
use App\Models\TeacherProfile;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Stage34ClassesTest extends TestCase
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

    protected function seedAcademicFixtures(): array
    {
        $dept = Department::create(['code' => 'ICT', 'name' => 'Computing & ICT', 'is_active' => true]);
        $p1 = Program::create([
            'department_id' => $dept->id,
            'code' => 'DICT',
            'name' => 'Diploma in ICT',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);
        $p2 = Program::create([
            'department_id' => $dept->id,
            'code' => 'CICT',
            'name' => 'Certificate in ICT',
            'level' => 'Certificate',
            'duration_months' => 12,
            'is_active' => true,
        ]);
        $pInactive = Program::create([
            'department_id' => $dept->id,
            'code' => 'POLD',
            'name' => 'Inactive Program',
            'level' => 'Certificate',
            'duration_months' => 12,
            'is_active' => false,
        ]);
        $ay1 = AcademicYear::create([
            'code' => 'AY2026',
            'name' => '2026/2027',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_current' => true,
            'is_active' => true,
        ]);
        $ay2 = AcademicYear::create([
            'code' => 'AY2027',
            'name' => '2027/2028',
            'start_date' => '2027-01-01',
            'end_date' => '2027-12-31',
            'is_current' => false,
            'is_active' => true,
        ]);
        $sem1 = Semester::create([
            'academic_year_id' => $ay1->id,
            'code' => 'S1-26',
            'name' => 'Semester 1 2026',
            'start_date' => '2026-01-10',
            'end_date' => '2026-05-10',
            'is_current' => true,
            'is_active' => true,
        ]);
        $sem2 = Semester::create([
            'academic_year_id' => $ay2->id,
            'code' => 'S1-27',
            'name' => 'Semester 1 2027',
            'start_date' => '2027-01-10',
            'end_date' => '2027-05-10',
            'is_current' => false,
            'is_active' => true,
        ]);
        $intake = Intake::create([
            'academic_year_id' => $ay1->id,
            'name' => 'Jan 2026 Intake',
            'start_date' => '2026-01-05',
            'end_date' => '2026-01-31',
            'is_active' => true,
        ]);

        return compact('dept', 'p1', 'p2', 'pInactive', 'ay1', 'ay2', 'sem1', 'sem2', 'intake');
    }

    public function test_unauthenticated_requests_to_classes_return_401(): void
    {
        $f = $this->seedAcademicFixtures();
        $cls = ClassGroup::create([
            'code' => 'DICT-26A',
            'name' => 'DICT 2026 Group A',
            'academic_year_id' => $f['ay1']->id,
            'semester_id' => $f['sem1']->id,
            'program_id' => $f['p1']->id,
            'capacity' => 30,
            'is_active' => true,
        ]);

        $this->getJson('/api/classes')->assertStatus(401);
        $this->getJson("/api/classes/{$cls->id}")->assertStatus(401);
        $this->postJson('/api/classes', [
            'code' => 'NEW-1',
            'name' => 'New Class',
            'program_id' => $f['p1']->id,
            'academic_year_id' => $f['ay1']->id,
            'semester_id' => $f['sem1']->id,
            'capacity' => 30,
        ])->assertStatus(401);
        $this->putJson("/api/classes/{$cls->id}", [
            'code' => 'DICT-26A',
            'name' => 'Updated',
            'program_id' => $f['p1']->id,
            'academic_year_id' => $f['ay1']->id,
            'semester_id' => $f['sem1']->id,
            'capacity' => 30,
        ])->assertStatus(401);
        $this->patchJson("/api/classes/{$cls->id}/status", ['is_active' => false])->assertStatus(401);
        $this->deleteJson("/api/classes/{$cls->id}")->assertStatus(401);
    }

    public function test_class_listing_search_filters_pagination_and_overview_stats(): void
    {
        $admin = $this->createUserWithRole('admin');
        $f = $this->seedAcademicFixtures();

        $c1 = ClassGroup::create([
            'code' => 'DICT-26A',
            'name' => 'Diploma ICT 2026 Cohort A',
            'description' => 'Morning stream cohort',
            'academic_year_id' => $f['ay1']->id,
            'semester_id' => $f['sem1']->id,
            'program_id' => $f['p1']->id,
            'intake_id' => $f['intake']->id,
            'capacity' => 30,
            'is_active' => true,
        ]);
        $c2 = ClassGroup::create([
            'code' => 'CICT-27A',
            'name' => 'Certificate ICT 2027 Cohort A',
            'description' => 'Evening stream cohort',
            'academic_year_id' => $f['ay2']->id,
            'semester_id' => $f['sem2']->id,
            'program_id' => $f['p2']->id,
            'capacity' => 25,
            'is_active' => true,
        ]);
        $c3 = ClassGroup::create([
            'code' => 'DICT-OLD',
            'name' => 'Archived DICT Cohort',
            'academic_year_id' => $f['ay1']->id,
            'semester_id' => $f['sem1']->id,
            'program_id' => $f['p1']->id,
            'capacity' => 20,
            'is_active' => false,
        ]);

        // Enroll 1 active student & 1 dropped student into c1 -> students_count must count ONLY active (1)
        $s1 = StudentProfile::create([
            'user_id' => $this->createUserWithRole('student')->id,
            'admission_number' => 'EMI/34/001',
            'first_name' => 'Alice',
            'last_name' => 'Mutiso',
            'program_id' => $f['p1']->id,
            'status' => StudentStatus::ACTIVE,
        ]);
        $s2 = StudentProfile::create([
            'user_id' => $this->createUserWithRole('student')->id,
            'admission_number' => 'EMI/34/002',
            'first_name' => 'Bob',
            'last_name' => 'Njoroge',
            'program_id' => $f['p1']->id,
            'status' => StudentStatus::ACTIVE,
        ]);
        $c1->students()->attach($s1->id, ['status' => 'active']);
        $c1->students()->attach($s2->id, ['status' => 'dropped']);

        // Paginated listing + DB-wide overview stats
        $listRes = $this->actingAs($admin)->getJson('/api/classes?per_page=2&page=1');
        $listRes->assertStatus(200)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('stats.total_classes', 3)
            ->assertJsonPath('stats.active_classes', 2)
            ->assertJsonPath('stats.inactive_classes', 1)
            ->assertJsonPath('stats.total_enrolled_students', 1)
            ->assertJsonPath('stats.total_capacity', 55)
            ->assertJsonPath('stats.classes_with_students', 1);

        // Search by code & verify active student count & remaining capacity (30 - 1 = 29)
        $this->actingAs($admin)->getJson('/api/classes?search=DICT-26A')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'DICT-26A')
            ->assertJsonPath('data.0.students_count', 1)
            ->assertJsonPath('data.0.remaining_capacity', 29);

        // Filter by program
        $this->actingAs($admin)->getJson("/api/classes?program_id={$f['p2']->id}")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'CICT-27A');

        // Filter by academic year
        $this->actingAs($admin)->getJson("/api/classes?academic_year_id={$f['ay2']->id}")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'CICT-27A');

        // Filter by status: inactive & active
        $this->actingAs($admin)->getJson('/api/classes?status=inactive')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'DICT-OLD');

        $this->actingAs($admin)->getJson('/api/classes?status=active')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data')
            ->assertJsonMissing(['code' => 'DICT-OLD']);

        // Invalid filters rejected with 422
        $this->actingAs($admin)->getJson('/api/classes?status=deleted')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $this->actingAs($admin)->getJson('/api/classes?per_page=500')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);

        // SQL injection string safely handled
        $this->actingAs($admin)->getJson("/api/classes?search=' OR 1=1 --")
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
        $this->assertEquals(3, ClassGroup::count());
    }

    public function test_class_creation_normalization_duplicate_code_and_validation(): void
    {
        $registrar = $this->createUserWithRole('registrar');
        $f = $this->seedAcademicFixtures();

        // Valid creation normalizes code to uppercase & links program/year/semester/intake
        $createRes = $this->actingAs($registrar)->postJson('/api/classes', [
            'code' => '  dict-2026/b ',
            'name' => '  Diploma ICT 2026 Cohort B  ',
            'description' => '  Afternoon laboratory cohort  ',
            'program_id' => $f['p1']->id,
            'academic_year_id' => $f['ay1']->id,
            'semester_id' => $f['sem1']->id,
            'intake_id' => $f['intake']->id,
            'capacity' => 35,
            'is_active' => true,
        ]);
        $createRes->assertStatus(201)
            ->assertJsonPath('data.code', 'DICT-2026/B')
            ->assertJsonPath('data.name', 'Diploma ICT 2026 Cohort B')
            ->assertJsonPath('data.capacity', 35)
            ->assertJsonPath('data.remaining_capacity', 35)
            ->assertJsonPath('data.program.code', 'DICT')
            ->assertJsonPath('data.academic_year.code', 'AY2026');

        // Duplicate code (different case) rejected with 422
        $this->actingAs($registrar)->postJson('/api/classes', [
            'code' => 'dict-2026/b',
            'name' => 'Duplicate Code Class',
            'program_id' => $f['p1']->id,
            'academic_year_id' => $f['ay1']->id,
            'semester_id' => $f['sem1']->id,
            'capacity' => 20,
        ])->assertStatus(422)->assertJsonValidationErrors(['code']);

        // Soft-deleted code collision returns 422 instead of SQL 500
        $tmp = ClassGroup::create([
            'code' => 'TMP-CLS-1',
            'name' => 'Temporary Class',
            'program_id' => $f['p1']->id,
            'academic_year_id' => $f['ay1']->id,
            'semester_id' => $f['sem1']->id,
            'capacity' => 10,
        ]);
        $tmp->delete();

        $this->actingAs($registrar)->postJson('/api/classes', [
            'code' => 'TMP-CLS-1',
            'name' => 'Reusing Deleted Code',
            'program_id' => $f['p1']->id,
            'academic_year_id' => $f['ay1']->id,
            'semester_id' => $f['sem1']->id,
            'capacity' => 10,
        ])->assertStatus(422)->assertJsonValidationErrors(['code']);

        // Invalid or inactive program assignment rejected with 422
        foreach ([999999, $f['pInactive']->id] as $badProgId) {
            $this->actingAs($registrar)->postJson('/api/classes', [
                'code' => "BAD-P{$badProgId}",
                'name' => 'Invalid Program Class',
                'program_id' => $badProgId,
                'academic_year_id' => $f['ay1']->id,
                'semester_id' => $f['sem1']->id,
                'capacity' => 20,
            ])->assertStatus(422)->assertJsonValidationErrors(['program_id']);
        }

        // Negative capacity / invalid code chars rejected
        $this->actingAs($registrar)->postJson('/api/classes', [
            'code' => 'BAD$CODE!',
            'name' => 'A',
            'program_id' => $f['p1']->id,
            'academic_year_id' => $f['ay1']->id,
            'semester_id' => $f['sem1']->id,
            'capacity' => -5,
        ])->assertStatus(422)->assertJsonValidationErrors(['code', 'name', 'capacity']);
    }

    public function test_class_editing_capacity_and_program_protections_and_status_toggle(): void
    {
        $admin = $this->createUserWithRole('admin');
        $f = $this->seedAcademicFixtures();

        $cls = ClassGroup::create([
            'code' => 'DICT-26C',
            'name' => 'DICT 2026 C',
            'program_id' => $f['p1']->id,
            'academic_year_id' => $f['ay1']->id,
            'semester_id' => $f['sem1']->id,
            'capacity' => 2,
            'is_active' => true,
        ]);

        // Add 2 compatible students
        $s1 = StudentProfile::create([
            'user_id' => $this->createUserWithRole('student')->id,
            'admission_number' => 'EMI/34/101',
            'first_name' => 'Faith',
            'last_name' => 'Chebet',
            'program_id' => $f['p1']->id,
            'status' => StudentStatus::ACTIVE,
        ]);
        $s2 = StudentProfile::create([
            'user_id' => $this->createUserWithRole('student')->id,
            'admission_number' => 'EMI/34/102',
            'first_name' => 'Daniel',
            'last_name' => 'Otieno',
            'program_id' => $f['p1']->id,
            'status' => StudentStatus::ACTIVE,
        ]);
        $wrongProgStudent = StudentProfile::create([
            'user_id' => $this->createUserWithRole('student')->id,
            'admission_number' => 'EMI/34/103',
            'first_name' => 'Kevin',
            'last_name' => 'Mwangi',
            'program_id' => $f['p2']->id,
            'status' => StudentStatus::ACTIVE,
        ]);

        // Incompatible program student is strictly rejected
        $this->actingAs($admin)->postJson("/api/classes/{$cls->id}/add-student", ['student_profile_id' => $wrongProgStudent->id])
            ->assertStatus(422);

        // Enroll 2 compatible students -> fills capacity (2/2)
        $this->actingAs($admin)->postJson("/api/classes/{$cls->id}/add-student", ['student_profile_id' => $s1->id])->assertStatus(200);
        // Duplicate active enrollment rejected
        $this->actingAs($admin)->postJson("/api/classes/{$cls->id}/add-student", ['student_profile_id' => $s1->id])->assertStatus(422);
        $this->actingAs($admin)->postJson("/api/classes/{$cls->id}/add-student", ['student_profile_id' => $s2->id])->assertStatus(200);

        // Cannot reduce capacity below current active count (2)
        $this->actingAs($admin)->putJson("/api/classes/{$cls->id}", [
            'code' => 'DICT-26C',
            'name' => 'DICT 2026 C',
            'program_id' => $f['p1']->id,
            'academic_year_id' => $f['ay1']->id,
            'semester_id' => $f['sem1']->id,
            'capacity' => 1,
        ])->assertStatus(422)->assertJsonValidationErrors(['capacity']);

        // Cannot change program while active students are enrolled
        $this->actingAs($admin)->putJson("/api/classes/{$cls->id}", [
            'code' => 'DICT-26C',
            'name' => 'DICT 2026 C',
            'program_id' => $f['p2']->id,
            'academic_year_id' => $f['ay1']->id,
            'semester_id' => $f['sem1']->id,
            'capacity' => 25,
        ])->assertStatus(422)->assertJsonValidationErrors(['program_id']);

        // Increasing capacity & updating description succeeds
        $this->actingAs($admin)->putJson("/api/classes/{$cls->id}", [
            'code' => 'dict-26c',
            'name' => 'DICT 2026 Cohort C Expanded',
            'description' => 'Expanded room allocation',
            'program_id' => $f['p1']->id,
            'academic_year_id' => $f['ay1']->id,
            'semester_id' => $f['sem1']->id,
            'capacity' => 40,
            'is_active' => true,
        ])->assertStatus(200)
            ->assertJsonPath('data.code', 'DICT-26C')
            ->assertJsonPath('data.capacity', 40)
            ->assertJsonPath('data.remaining_capacity', 38);

        // Deactivate via PATCH /status -> blocks enrolling a 3rd student while inactive
        $this->actingAs($admin)->patchJson("/api/classes/{$cls->id}/status", ['is_active' => false])
            ->assertStatus(200)
            ->assertJsonPath('data.is_active', false);

        $s3 = StudentProfile::create([
            'user_id' => $this->createUserWithRole('student')->id,
            'admission_number' => 'EMI/34/104',
            'first_name' => 'Lydia',
            'last_name' => 'Achieng',
            'program_id' => $f['p1']->id,
            'status' => StudentStatus::ACTIVE,
        ]);
        $this->actingAs($admin)->postJson("/api/classes/{$cls->id}/add-student", ['student_profile_id' => $s3->id])
            ->assertStatus(422);

        // Reactivate -> enrolling s3 now succeeds
        $this->actingAs($admin)->patchJson("/api/classes/{$cls->id}/status", ['is_active' => true])
            ->assertStatus(200)
            ->assertJsonPath('data.is_active', true);

        $this->actingAs($admin)->postJson("/api/classes/{$cls->id}/add-student", ['student_profile_id' => $s3->id])
            ->assertStatus(200)
            ->assertJsonPath('data.students_count', 3)
            ->assertJsonPath('data.remaining_capacity', 37);
    }

    public function test_class_details_and_deletion_safeguards(): void
    {
        $admin = $this->createUserWithRole('admin');
        $f = $this->seedAcademicFixtures();

        $cls = ClassGroup::create([
            'code' => 'DICT-26D',
            'name' => 'DICT 2026 Cohort D',
            'description' => 'Details & safeguards test',
            'program_id' => $f['p1']->id,
            'academic_year_id' => $f['ay1']->id,
            'semester_id' => $f['sem1']->id,
            'intake_id' => $f['intake']->id,
            'capacity' => 20,
            'is_active' => true,
        ]);

        $student = StudentProfile::create([
            'user_id' => $this->createUserWithRole('student')->id,
            'admission_number' => 'EMI/34/201',
            'first_name' => 'Samuel',
            'last_name' => 'Kariuki',
            'program_id' => $f['p1']->id,
            'status' => StudentStatus::ACTIVE,
        ]);
        $cls->students()->attach($student->id, ['status' => 'active']);

        $unit = Unit::create([
            'department_id' => $f['dept']->id,
            'code' => 'ICT340',
            'name' => 'Systems Design',
            'credit_hours' => 3,
            'type' => 'Core',
            'is_active' => true,
        ]);
        $tchProfile = TeacherProfile::create([
            'user_id' => $this->createUserWithRole('teacher')->id,
            'employee_number' => 'STF/34/001',
            'first_name' => 'Miriam',
            'last_name' => 'Koech',
            'status' => TeacherStatus::ACTIVE,
        ]);
        TeacherAssignment::create([
            'teacher_profile_id' => $tchProfile->id,
            'class_group_id' => $cls->id,
            'unit_id' => $unit->id,
            'academic_year_id' => $f['ay1']->id,
            'semester_id' => $f['sem1']->id,
        ]);

        // Details endpoint returns complete sanitized class, active roster & teacher assignments
        $showRes = $this->actingAs($admin)->getJson("/api/classes/{$cls->id}");
        $showRes->assertStatus(200)
            ->assertJsonPath('data.code', 'DICT-26D')
            ->assertJsonPath('data.program.code', 'DICT')
            ->assertJsonPath('data.academic_year.code', 'AY2026')
            ->assertJsonPath('data.semester.code', 'S1-26')
            ->assertJsonPath('data.students_count', 1)
            ->assertJsonPath('data.remaining_capacity', 19)
            ->assertJsonPath('data.students.0.admission_number', 'EMI/34/201')
            ->assertJsonPath('data.teacher_assignments_count', 1)
            ->assertJsonPath('data.teacher_assignments.0.unit_code', 'ICT340');

        // Safeguard 1: Active students block deletion
        $this->actingAs($admin)->deleteJson("/api/classes/{$cls->id}")
            ->assertStatus(422)
            ->assertJsonFragment(['Cannot delete class with active enrolled students.']);

        // Safeguard 2: Teacher assignments block deletion (separate class with no students)
        $clsTch = ClassGroup::create([
            'code' => 'TCH-CLS-1',
            'name' => 'Teacher Linked Class',
            'program_id' => $f['p1']->id,
            'academic_year_id' => $f['ay1']->id,
            'semester_id' => $f['sem1']->id,
            'capacity' => 20,
        ]);
        TeacherAssignment::create([
            'teacher_profile_id' => $tchProfile->id,
            'class_group_id' => $clsTch->id,
            'unit_id' => $unit->id,
            'academic_year_id' => $f['ay1']->id,
            'semester_id' => $f['sem1']->id,
        ]);
        $this->actingAs($admin)->deleteJson("/api/classes/{$clsTch->id}")
            ->assertStatus(422)
            ->assertJsonFragment(['Cannot delete class with associated teacher assignments.']);

        // Safeguard 3: Isolated empty class soft-deletes cleanly
        $isolated = ClassGroup::create([
            'code' => 'ISO-CLS-1',
            'name' => 'Isolated Empty Class',
            'program_id' => $f['p1']->id,
            'academic_year_id' => $f['ay1']->id,
            'semester_id' => $f['sem1']->id,
            'capacity' => 15,
        ]);
        $this->actingAs($admin)->deleteJson("/api/classes/{$isolated->id}")
            ->assertStatus(200)
            ->assertJsonPath('success', true);
        $this->assertSoftDeleted('classes', ['id' => $isolated->id]);
    }

    public function test_rbac_authorization_across_all_seven_roles(): void
    {
        $f = $this->seedAcademicFixtures();
        $cls = ClassGroup::create([
            'code' => 'RBAC-CLS',
            'name' => 'RBAC Class',
            'program_id' => $f['p1']->id,
            'academic_year_id' => $f['ay1']->id,
            'semester_id' => $f['sem1']->id,
            'capacity' => 30,
            'is_active' => true,
        ]);

        // Roles with classes.view + classes.manage: super_admin, admin, registrar
        foreach (['super_admin', 'admin', 'registrar'] as $slug) {
            $user = $this->createUserWithRole($slug);
            $this->actingAs($user)->getJson('/api/classes')->assertStatus(200);
            $this->actingAs($user)->getJson("/api/classes/{$cls->id}")->assertStatus(200);
            $this->actingAs($user)->patchJson("/api/classes/{$cls->id}/status", ['is_active' => false])->assertStatus(200);
            $this->actingAs($user)->patchJson("/api/classes/{$cls->id}/status", ['is_active' => true])->assertStatus(200);
        }

        // Role with classes.view ONLY: teacher
        $teacher = $this->createUserWithRole('teacher');
        $this->actingAs($teacher)->getJson('/api/classes')->assertStatus(200);
        $this->actingAs($teacher)->getJson("/api/classes/{$cls->id}")->assertStatus(200);
        $this->actingAs($teacher)->postJson('/api/classes', [
            'code' => 'NOTCH',
            'name' => 'Blocked Teacher Class',
            'program_id' => $f['p1']->id,
            'academic_year_id' => $f['ay1']->id,
            'semester_id' => $f['sem1']->id,
            'capacity' => 20,
        ])->assertStatus(403);
        $this->actingAs($teacher)->putJson("/api/classes/{$cls->id}", [
            'code' => 'RBAC-CLS',
            'name' => 'Blocked Update',
            'program_id' => $f['p1']->id,
            'academic_year_id' => $f['ay1']->id,
            'semester_id' => $f['sem1']->id,
            'capacity' => 30,
        ])->assertStatus(403);
        $this->actingAs($teacher)->patchJson("/api/classes/{$cls->id}/status", ['is_active' => false])->assertStatus(403);
        $this->actingAs($teacher)->deleteJson("/api/classes/{$cls->id}")->assertStatus(403);

        // Roles with NO classes permissions: admissions_officer, finance_officer, student
        foreach (['admissions_officer', 'finance_officer', 'student'] as $slug) {
            $user = $this->createUserWithRole($slug);
            $this->actingAs($user)->getJson('/api/classes')->assertStatus(403);
            $this->actingAs($user)->getJson("/api/classes/{$cls->id}")->assertStatus(403);
            $this->actingAs($user)->postJson('/api/classes', [
                'code' => "BLK{$slug}",
                'name' => 'Blocked',
                'program_id' => $f['p1']->id,
                'academic_year_id' => $f['ay1']->id,
                'semester_id' => $f['sem1']->id,
                'capacity' => 20,
            ])->assertStatus(403);
            $this->actingAs($user)->patchJson("/api/classes/{$cls->id}/status", ['is_active' => false])->assertStatus(403);
            $this->actingAs($user)->deleteJson("/api/classes/{$cls->id}")->assertStatus(403);
        }
    }
}
