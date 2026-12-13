<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\StudentStatus;
use App\Enums\TeacherStatus;
use App\Models\AcademicYear;
use App\Models\Department;
use App\Models\Intake;
use App\Models\Program;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\TeacherProfile;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Stage31DepartmentsTest extends TestCase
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

    public function test_unauthenticated_requests_to_departments_return_401(): void
    {
        $dept = Department::create(['code' => 'AUTH1', 'name' => 'Auth Test Dept', 'is_active' => true]);

        $this->getJson('/api/departments')->assertStatus(401);
        $this->getJson("/api/departments/{$dept->id}")->assertStatus(401);
        $this->postJson('/api/departments', ['code' => 'NEW', 'name' => 'New'])->assertStatus(401);
        $this->putJson("/api/departments/{$dept->id}", ['code' => 'AUTH1', 'name' => 'Upd'])->assertStatus(401);
        $this->patchJson("/api/departments/{$dept->id}/status", ['is_active' => false])->assertStatus(401);
        $this->deleteJson("/api/departments/{$dept->id}")->assertStatus(401);
    }

    public function test_department_listing_search_status_filter_pagination_and_overview_stats(): void
    {
        $admin = $this->createUserWithRole('admin');

        $d1 = Department::create(['code' => 'ICT', 'name' => 'Computing & ICT', 'description' => 'Software systems', 'is_active' => true]);
        $d2 = Department::create(['code' => 'BUS', 'name' => 'Business Administration', 'description' => 'Finance and trade', 'is_active' => true]);
        $d3 = Department::create(['code' => 'ARC', 'name' => 'Archived Studies', 'description' => 'Legacy courses', 'is_active' => false]);

        Program::create([
            'department_id' => $d1->id,
            'code' => 'DICT',
            'name' => 'Diploma in ICT',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);
        Unit::create([
            'department_id' => $d1->id,
            'code' => 'ICT101',
            'name' => 'Programming',
            'credit_hours' => 3,
            'type' => 'Core',
            'is_active' => true,
        ]);

        // Paginated listing with overview stats independent of page size
        $listRes = $this->actingAs($admin)->getJson('/api/departments?per_page=2&page=1');
        $listRes->assertStatus(200)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('stats.total_departments', 3)
            ->assertJsonPath('stats.active_departments', 2)
            ->assertJsonPath('stats.inactive_departments', 1)
            ->assertJsonPath('stats.total_programs', 1)
            ->assertJsonPath('stats.total_units', 1);

        // Search by code & name
        $this->actingAs($admin)->getJson('/api/departments?search=ICT')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'ICT')
            ->assertJsonPath('data.0.programs_count', 1)
            ->assertJsonPath('data.0.units_count', 1);

        // Status filter: active only
        $this->actingAs($admin)->getJson('/api/departments?status=active')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data')
            ->assertJsonMissing(['code' => 'ARC']);

        // Status filter: inactive only
        $this->actingAs($admin)->getJson('/api/departments?status=inactive')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'ARC');

        // Invalid status filter & oversized per_page rejected with 422
        $this->actingAs($admin)->getJson('/api/departments?status=deleted')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $this->actingAs($admin)->getJson('/api/departments?per_page=500')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);

        // SQL injection string safely handled via parameterized binding
        $this->actingAs($admin)->getJson("/api/departments?search=' OR 1=1 --")
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
        $this->assertEquals(3, Department::count());
    }

    public function test_department_creation_normalization_duplicate_code_rejection_and_validation(): void
    {
        $superAdmin = $this->createUserWithRole('super_admin');

        // Valid creation normalizes lowercase/trimmed code to uppercase
        $createRes = $this->actingAs($superAdmin)->postJson('/api/departments', [
            'code' => '  eng-01 ',
            'name' => '  Engineering Technology  ',
            'description' => '  Applied engineering programs  ',
            'is_active' => true,
        ]);
        $createRes->assertStatus(201)
            ->assertJsonPath('data.code', 'ENG-01')
            ->assertJsonPath('data.name', 'Engineering Technology')
            ->assertJsonPath('data.is_active', true);

        // Duplicate code (different case/whitespace) strictly rejected with 422
        $this->actingAs($superAdmin)->postJson('/api/departments', [
            'code' => 'eng-01',
            'name' => 'Duplicate Engineering',
        ])->assertStatus(422)->assertJsonValidationErrors(['code']);

        // Validation errors: short/empty fields, oversized code (>50 chars), invalid symbols
        $this->actingAs($superAdmin)->postJson('/api/departments', [
            'code' => '',
            'name' => 'A',
        ])->assertStatus(422)->assertJsonValidationErrors(['code', 'name']);

        $this->actingAs($superAdmin)->postJson('/api/departments', [
            'code' => str_repeat('X', 55),
            'name' => 'Oversized Code Dept',
        ])->assertStatus(422)->assertJsonValidationErrors(['code']);

        $this->actingAs($superAdmin)->postJson('/api/departments', [
            'code' => 'BAD$CODE!',
            'name' => 'Invalid Chars Dept',
        ])->assertStatus(422)->assertJsonValidationErrors(['code']);

        // Soft-deleted department code collision returns clean 422 instead of 500 SQL error
        $dept = Department::create(['code' => 'TEMP-DEL', 'name' => 'Temp Dept']);
        $dept->delete();

        $this->actingAs($superAdmin)->postJson('/api/departments', [
            'code' => 'TEMP-DEL',
            'name' => 'Reusing Deleted Code',
        ])->assertStatus(422)->assertJsonValidationErrors(['code']);
    }

    public function test_department_editing_and_status_activation_deactivation(): void
    {
        $admin = $this->createUserWithRole('admin');
        $d1 = Department::create(['code' => 'CS', 'name' => 'Computer Science', 'is_active' => true]);
        $d2 = Department::create(['code' => 'MATH', 'name' => 'Mathematics', 'is_active' => true]);

        // Can update own name/description while keeping same code
        $this->actingAs($admin)->putJson("/api/departments/{$d1->id}", [
            'code' => 'cs',
            'name' => 'Computer Science & AI',
            'description' => 'Updated scope',
            'is_active' => true,
        ])->assertStatus(200)
            ->assertJsonPath('data.code', 'CS')
            ->assertJsonPath('data.name', 'Computer Science & AI');

        // Cannot update code to collide with another existing department
        $this->actingAs($admin)->putJson("/api/departments/{$d1->id}", [
            'code' => 'MATH',
            'name' => 'Computer Science & AI',
        ])->assertStatus(422)->assertJsonValidationErrors(['code']);

        // Dedicated status endpoint: deactivate
        $this->actingAs($admin)->patchJson("/api/departments/{$d1->id}/status", [
            'is_active' => false,
        ])->assertStatus(200)
            ->assertJsonPath('data.is_active', false);
        $this->assertFalse($d1->fresh()->is_active);

        // Dedicated status endpoint: activate
        $this->actingAs($admin)->patchJson("/api/departments/{$d1->id}/status", [
            'is_active' => true,
        ])->assertStatus(200)
            ->assertJsonPath('data.is_active', true);
        $this->assertTrue($d1->fresh()->is_active);

        // Invalid status payload rejected with 422
        $this->actingAs($admin)->patchJson("/api/departments/{$d1->id}/status", [
            'is_active' => 'not-a-boolean',
        ])->assertStatus(422)->assertJsonValidationErrors(['is_active']);
    }

    public function test_department_details_includes_associated_programs_units_faculty_and_student_stats_without_secrets(): void
    {
        $admin = $this->createUserWithRole('admin');
        $hod = $this->createUserWithRole('teacher', ['name' => 'Dr. Department Chair', 'email' => 'hod@emining.test']);

        $dept = Department::create([
            'code' => 'IT',
            'name' => 'Information Technology',
            'description' => 'Core IT curriculum',
            'head_of_department_id' => $hod->id,
            'is_active' => true,
        ]);

        $progActive = Program::create([
            'department_id' => $dept->id,
            'code' => 'DIT',
            'name' => 'Diploma in IT',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);
        $progInactive = Program::create([
            'department_id' => $dept->id,
            'code' => 'CIT',
            'name' => 'Certificate in IT',
            'level' => 'Certificate',
            'duration_months' => 12,
            'is_active' => false,
        ]);

        Unit::create([
            'department_id' => $dept->id,
            'code' => 'IT101',
            'name' => 'Networking Basics',
            'credit_hours' => 3,
            'type' => 'Core',
            'is_active' => true,
        ]);

        $ay = AcademicYear::create(['code' => 'AY26', 'name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true]);
        $intake = Intake::create(['academic_year_id' => $ay->id, 'name' => 'Jan 2026', 'start_date' => '2026-01-10', 'end_date' => '2026-05-10', 'is_active' => true]);

        $studentUser = $this->createUserWithRole('student');
        StudentProfile::create([
            'user_id' => $studentUser->id,
            'admission_number' => 'EMI/31/01',
            'first_name' => 'Jane',
            'last_name' => 'Learner',
            'program_id' => $progActive->id,
            'intake_id' => $intake->id,
            'status' => StudentStatus::ACTIVE,
        ]);

        $teacherProfile = TeacherProfile::create([
            'user_id' => $hod->id,
            'employee_number' => 'STF/31/01',
            'first_name' => 'Chair',
            'last_name' => 'Teacher',
            'status' => TeacherStatus::ACTIVE,
        ]);
        $dept->teachers()->attach($teacherProfile->id);

        $res = $this->actingAs($admin)->getJson("/api/departments/{$dept->id}");
        $res->assertStatus(200)
            ->assertJsonPath('data.code', 'IT')
            ->assertJsonPath('data.programs_count', 2)
            ->assertJsonPath('data.active_programs_count', 1)
            ->assertJsonPath('data.units_count', 1)
            ->assertJsonPath('data.teachers_count', 1)
            ->assertJsonPath('data.students_count', 1)
            ->assertJsonPath('data.head_of_department.name', 'Dr. Department Chair')
            ->assertJsonCount(2, 'data.programs')
            ->assertJsonCount(1, 'data.units');

        // Ensure head_of_department never leaks password/remember_token
        $hodData = $res->json('data.head_of_department');
        $this->assertArrayNotHasKey('password', $hodData);
        $this->assertArrayNotHasKey('remember_token', $hodData);

        // Deletion must be blocked because programs, units, and teachers exist
        $this->actingAs($admin)->deleteJson("/api/departments/{$dept->id}")
            ->assertStatus(422);

        // Test teacher-only deletion safeguard on a separate department
        $teacherOnlyDept = Department::create(['code' => 'FAC1', 'name' => 'Faculty Linked Dept']);
        $teacherOnlyDept->teachers()->attach($teacherProfile->id);
        $this->actingAs($admin)->deleteJson("/api/departments/{$teacherOnlyDept->id}")
            ->assertStatus(422)
            ->assertJsonFragment(['Cannot delete department with assigned teachers.']);

        // Detaching teacher allows clean soft-deletion
        $teacherOnlyDept->teachers()->detach($teacherProfile->id);
        $this->actingAs($admin)->deleteJson("/api/departments/{$teacherOnlyDept->id}")
            ->assertStatus(200);
        $this->assertSoftDeleted('departments', ['id' => $teacherOnlyDept->id]);
    }

    public function test_rbac_authorization_across_all_seven_roles(): void
    {
        $dept = Department::create(['code' => 'RBAC1', 'name' => 'RBAC Department', 'is_active' => true]);

        // Roles with departments.view + departments.manage: super_admin, admin
        foreach (['super_admin', 'admin'] as $slug) {
            $user = $this->createUserWithRole($slug);
            $this->actingAs($user)->getJson('/api/departments')->assertStatus(200);
            $this->actingAs($user)->getJson("/api/departments/{$dept->id}")->assertStatus(200);
            $this->actingAs($user)->patchJson("/api/departments/{$dept->id}/status", ['is_active' => false])->assertStatus(200);
            $this->actingAs($user)->patchJson("/api/departments/{$dept->id}/status", ['is_active' => true])->assertStatus(200);
        }

        // Roles with departments.view ONLY (no departments.manage): registrar, admissions_officer, teacher
        foreach (['registrar', 'admissions_officer', 'teacher'] as $slug) {
            $user = $this->createUserWithRole($slug);
            $this->actingAs($user)->getJson('/api/departments')->assertStatus(200);
            $this->actingAs($user)->getJson("/api/departments/{$dept->id}")->assertStatus(200);
            $this->actingAs($user)->postJson('/api/departments', ['code' => "NO{$slug}", 'name' => 'Blocked'])->assertStatus(403);
            $this->actingAs($user)->putJson("/api/departments/{$dept->id}", ['code' => 'RBAC1', 'name' => 'Blocked'])->assertStatus(403);
            $this->actingAs($user)->patchJson("/api/departments/{$dept->id}/status", ['is_active' => false])->assertStatus(403);
            $this->actingAs($user)->deleteJson("/api/departments/{$dept->id}")->assertStatus(403);
        }

        // Roles with NO departments permissions: finance_officer, student
        foreach (['finance_officer', 'student'] as $slug) {
            $user = $this->createUserWithRole($slug);
            $this->actingAs($user)->getJson('/api/departments')->assertStatus(403);
            $this->actingAs($user)->getJson("/api/departments/{$dept->id}")->assertStatus(403);
            $this->actingAs($user)->postJson('/api/departments', ['code' => "BLK{$slug}", 'name' => 'Blocked'])->assertStatus(403);
            $this->actingAs($user)->patchJson("/api/departments/{$dept->id}/status", ['is_active' => false])->assertStatus(403);
            $this->actingAs($user)->deleteJson("/api/departments/{$dept->id}")->assertStatus(403);
        }
    }
}
