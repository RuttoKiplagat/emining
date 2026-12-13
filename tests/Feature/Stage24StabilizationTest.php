<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\StudentStatus;
use App\Enums\TeacherStatus;
use App\Models\AcademicYear;
use App\Models\AdmissionApplication;
use App\Models\ClassGroup;
use App\Models\Department;
use App\Models\Intake;
use App\Models\Program;
use App\Models\Role;
use App\Models\Semester;
use App\Models\StudentProfile;
use App\Models\StudentSemesterSummary;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Stage24StabilizationTest extends TestCase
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

    public function test_logout_revokes_bearer_token_and_blocks_subsequent_stage2_requests(): void
    {
        $user = $this->createUserWithRole('registrar', [
            'username' => 'REG_LOGOUT_TEST',
            'password' => Hash::make('Password@123'),
        ]);

        // Obtain real Sanctum personal access token via login
        $loginRes = $this->postJson('/api/auth/login', [
            'username' => 'REG_LOGOUT_TEST',
            'password' => 'Password@123',
        ]);
        $loginRes->assertStatus(200);
        $token = $loginRes->json('data.token');
        $this->assertNotEmpty($token);

        // Token works before logout
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/dashboard')
            ->assertStatus(200)
            ->assertJsonPath('data.dashboard_type', 'registrar');

        // Logout revokes token
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/auth/logout')
            ->assertStatus(200);

        $this->assertDatabaseCount('personal_access_tokens', 0);

        // Reset auth guard cache between requests in same PHPUnit process
        app('auth')->forgetGuards();

        // Revoked token is rejected on dashboard, profile, and notifications
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/dashboard')
            ->assertStatus(401);
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/profile')
            ->assertStatus(401);
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/notifications')
            ->assertStatus(401);
    }

    public function test_logout_handles_transient_token_safely_without_500(): void
    {
        $user = $this->createUserWithRole('student');
        $this->actingAs($user)
            ->postJson('/api/auth/logout')
            ->assertStatus(200)
            ->assertJsonPath('success', true);
    }

    public function test_non_super_admin_cannot_modify_super_admin_even_when_roles_omitted_and_user_show_works(): void
    {
        $superAdmin = $this->createUserWithRole('super_admin', [
            'username' => 'root_sa',
            'name' => 'Root Super Admin',
            'password' => Hash::make('Original@123'),
        ]);
        $admin = $this->createUserWithRole('admin', ['username' => 'regular_admin']);

        // UserController@show must return 200 without RelationNotFoundException or secrets
        $showRes = $this->actingAs($superAdmin)->getJson("/api/users/{$admin->id}");
        $showRes->assertStatus(200)
            ->assertJsonPath('data.username', 'regular_admin');
        $this->assertArrayNotHasKey('password', $showRes->json('data'));
        $this->assertArrayNotHasKey('remember_token', $showRes->json('data'));

        // Admin omitting `roles` MUST still be blocked from modifying Super Admin password/status/name
        $this->actingAs($admin)->putJson("/api/users/{$superAdmin->id}", [
            'name' => 'Hijacked Admin',
            'username' => 'root_sa',
            'password' => 'Hijacked@999',
            'is_active' => false,
        ])->assertStatus(403);

        $superAdmin->refresh();
        $this->assertEquals('Root Super Admin', $superAdmin->name);
        $this->assertTrue($superAdmin->is_active);
        $this->assertTrue(Hash::check('Original@123', $superAdmin->password));
    }

    public function test_updating_user_roles_immediately_invalidates_permission_cache(): void
    {
        $superAdmin = $this->createUserWithRole('super_admin');
        $target = $this->createUserWithRole('student', ['username' => 'PROMOTE_ME']);
        $financeRole = Role::where('slug', 'finance_officer')->firstOrFail();

        // Warm permission cache as student (denied on finance)
        $this->actingAs($target)->getJson('/api/finance/fee-structures')->assertStatus(403);

        // Super admin reassigns role to finance_officer
        $this->actingAs($superAdmin)->putJson("/api/users/{$target->id}", [
            'name' => $target->name,
            'username' => $target->username,
            'roles' => [$financeRole->id],
        ])->assertStatus(200);

        // Permission cache must be invalidated immediately
        $freshTarget = User::findOrFail($target->id);
        $this->assertTrue($freshTarget->hasPermission('finance.view_all'));
        $this->actingAs($freshTarget)->getJson('/api/finance/fee-structures')->assertStatus(200);
    }

    public function test_cross_role_unauthorized_api_endpoints_return_403(): void
    {
        $student = $this->createUserWithRole('student');
        $teacher = $this->createUserWithRole('teacher');
        $finance = $this->createUserWithRole('finance_officer');
        $admissions = $this->createUserWithRole('admissions_officer');
        $registrar = $this->createUserWithRole('registrar');

        // Student blocked from admin/staff/finance/admissions endpoints
        foreach (['/api/users', '/api/roles', '/api/settings', '/api/audit-logs', '/api/admissions/applications', '/api/finance/fee-structures'] as $uri) {
            $this->actingAs($student)->getJson($uri)->assertStatus(403);
        }

        // Teacher blocked from admin/audit/admissions/finance endpoints
        foreach (['/api/users', '/api/roles', '/api/audit-logs', '/api/admissions/applications', '/api/finance/fee-structures'] as $uri) {
            $this->actingAs($teacher)->getJson($uri)->assertStatus(403);
        }

        // Finance officer blocked from admin/audit/admissions endpoints
        foreach (['/api/users', '/api/roles', '/api/audit-logs', '/api/admissions/applications'] as $uri) {
            $this->actingAs($finance)->getJson($uri)->assertStatus(403);
        }

        // Admissions officer blocked from admin/audit/finance endpoints
        foreach (['/api/users', '/api/roles', '/api/audit-logs', '/api/finance/fee-structures', '/api/reports/finance/collection'] as $uri) {
            $this->actingAs($admissions)->getJson($uri)->assertStatus(403);
        }

        // Registrar blocked from user/role/audit/finance endpoints
        foreach (['/api/users', '/api/roles', '/api/audit-logs', '/api/finance/fee-structures'] as $uri) {
            $this->actingAs($registrar)->getJson($uri)->assertStatus(403);
        }
    }

    public function test_password_change_rejects_same_password_and_rate_limiting_protects_forgot_password(): void
    {
        $user = $this->createUserWithRole('teacher', [
            'password' => Hash::make('SamePass@123'),
        ]);

        // Reusing identical password rejected with 422
        $this->actingAs($user)->putJson('/api/auth/change-password', [
            'current_password' => 'SamePass@123',
            'password' => 'SamePass@123',
            'password_confirmation' => 'SamePass@123',
        ])->assertStatus(422)->assertJsonValidationErrors(['password']);

        // Rate limiter triggers 429 on 6th attempt within 1 minute on forgot-password
        for ($i = 1; $i <= 5; $i++) {
            $this->postJson('/api/auth/forgot-password', ['email' => "nobody{$i}@emining.test"]);
        }
        $this->postJson('/api/auth/forgot-password', ['email' => 'nobody6@emining.test'])
            ->assertStatus(429);
    }

    public function test_admissions_dashboard_batches_program_lookups_without_n_plus_one_queries(): void
    {
        $admissions = $this->createUserWithRole('admissions_officer');
        $dept = Department::create(['code' => 'D1', 'name' => 'Dept 1', 'is_active' => true]);
        $ay = AcademicYear::create([
            'code' => 'AY26',
            'name' => '2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
        ]);
        $intake = Intake::create([
            'academic_year_id' => $ay->id,
            'name' => 'Jan 2026',
            'start_date' => '2026-01-10',
            'end_date' => '2026-05-10',
            'is_active' => true,
        ]);

        for ($i = 1; $i <= 6; $i++) {
            $prog = Program::create([
                'department_id' => $dept->id,
                'code' => "PR{$i}",
                'name' => "Program {$i}",
                'level' => 'Diploma',
                'duration_months' => 24,
                'is_active' => true,
            ]);
            AdmissionApplication::create([
                'first_name' => "App{$i}",
                'last_name' => 'User',
                'email' => "app{$i}@test.ke",
                'phone' => "+25470000000{$i}",
                'dob' => '2004-01-01',
                'gender' => 'Female',
                'program_id' => $prog->id,
                'intake_id' => $intake->id,
                'status' => 'pending',
                'application_date' => now(),
            ]);
        }

        // Warm user permissions before counting queries
        $admissions->getAllPermissions();

        $programQueries = 0;
        DB::listen(function ($query) use (&$programQueries) {
            if (str_contains(strtolower($query->sql), 'from "programs"') || str_contains(strtolower($query->sql), 'from `programs`')) {
                $programQueries++;
            }
        });

        $res = $this->actingAs($admissions)->getJson('/api/dashboard');
        $res->assertStatus(200)
            ->assertJsonPath('data.dashboard_type', 'admissions_officer')
            ->assertJsonCount(6, 'data.charts.applications_by_program');

        // At most 3 queries against programs (active_programs count + batched whereIn for chart + eager load for recent_applications)
        $this->assertLessThanOrEqual(3, $programQueries, "Expected batched program queries (<=3), got {$programQueries}");
    }

    public function test_teacher_dashboard_counts_only_active_class_students_and_student_dashboard_hides_unpublished_gpa_and_dropped_units(): void
    {
        $dept = Department::create(['code' => 'SCI', 'name' => 'Science', 'is_active' => true]);
        $prog = Program::create([
            'department_id' => $dept->id,
            'code' => 'DSCI',
            'name' => 'Diploma in Science',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);
        $u1 = Unit::create(['department_id' => $dept->id, 'code' => 'SCI101', 'name' => 'Physics', 'credit_hours' => 3, 'type' => 'Core', 'is_active' => true]);
        $u2 = Unit::create(['department_id' => $dept->id, 'code' => 'SCI102', 'name' => 'Chemistry', 'credit_hours' => 3, 'type' => 'Core', 'is_active' => true]);
        $ay = AcademicYear::create(['code' => 'AY26S', 'name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true]);
        $sem = Semester::create(['academic_year_id' => $ay->id, 'code' => 'S1', 'name' => 'Sem 1', 'start_date' => '2026-01-10', 'end_date' => '2026-05-10', 'is_active' => true]);
        $intake = Intake::create(['academic_year_id' => $ay->id, 'name' => 'Jan 2026', 'start_date' => '2026-01-10', 'end_date' => '2026-05-10', 'is_active' => true]);

        $teacherUser = $this->createUserWithRole('teacher');
        $teacher = TeacherProfile::create([
            'user_id' => $teacherUser->id,
            'employee_number' => 'STF/24/01',
            'first_name' => 'Prof',
            'last_name' => 'Active',
            'status' => TeacherStatus::ACTIVE,
        ]);

        $classGroup = ClassGroup::create([
            'name' => 'DSCI-2026',
            'program_id' => $prog->id,
            'intake_id' => $intake->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'capacity' => 30,
        ]);

        TeacherAssignment::create([
            'teacher_profile_id' => $teacher->id,
            'class_group_id' => $classGroup->id,
            'unit_id' => $u1->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
        ]);

        // 3 students in class pivot: 1 active, 1 dropped, 1 transferred
        $activeStuUser = $this->createUserWithRole('student');
        $activeStu = StudentProfile::create([
            'user_id' => $activeStuUser->id,
            'admission_number' => 'EMI/24/01',
            'first_name' => 'Active',
            'last_name' => 'Student',
            'program_id' => $prog->id,
            'intake_id' => $intake->id,
            'status' => StudentStatus::ACTIVE,
        ]);
        $droppedStu = StudentProfile::create([
            'user_id' => $this->createUserWithRole('student')->id,
            'admission_number' => 'EMI/24/02',
            'first_name' => 'Dropped',
            'last_name' => 'Student',
            'program_id' => $prog->id,
            'intake_id' => $intake->id,
            'status' => StudentStatus::ACTIVE,
        ]);
        $transferredStu = StudentProfile::create([
            'user_id' => $this->createUserWithRole('student')->id,
            'admission_number' => 'EMI/24/03',
            'first_name' => 'Transferred',
            'last_name' => 'Student',
            'program_id' => $prog->id,
            'intake_id' => $intake->id,
            'status' => StudentStatus::ACTIVE,
        ]);

        $classGroup->students()->attach($activeStu->id, ['status' => 'active']);
        $classGroup->students()->attach($droppedStu->id, ['status' => 'dropped']);
        $classGroup->students()->attach($transferredStu->id, ['status' => 'transferred']);

        // Teacher must see ONLY 1 active student
        $this->actingAs($teacherUser)->getJson('/api/dashboard')
            ->assertStatus(200)
            ->assertJsonPath('data.summary.total_students', 1)
            ->assertJsonPath('data.lists.assigned_classes.0.students_count', 1);

        // Student has 1 enrolled unit + 1 dropped unit -> registered_units_count must be 1
        $reg = UnitRegistration::create([
            'student_profile_id' => $activeStu->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'status' => 'approved',
        ]);
        UnitRegistrationItem::create(['unit_registration_id' => $reg->id, 'unit_id' => $u1->id, 'status' => 'enrolled']);
        UnitRegistrationItem::create(['unit_registration_id' => $reg->id, 'unit_id' => $u2->id, 'status' => 'dropped']);

        // Student has consolidated summary ONLY for an unpublished result -> GPA/standing MUST remain null!
        StudentUnitResult::create([
            'student_profile_id' => $activeStu->id,
            'unit_id' => $u1->id,
            'semester_id' => $sem->id,
            'coursework_score' => 25,
            'exam_score' => 55,
            'total_score' => 80,
            'grade' => 'A',
            'grade_point' => 4.0,
            'credit_hours' => 3,
            'credit_points' => 12,
            'result_status' => 'pass',
            'is_published' => false,
        ]);
        StudentSemesterSummary::create([
            'student_profile_id' => $activeStu->id,
            'semester_id' => $sem->id,
            'credits_attempted' => 3,
            'credits_earned' => 3,
            'quality_points' => 12,
            'semester_gpa' => 4.0,
            'cumulative_credits_attempted' => 3,
            'cumulative_credits_earned' => 3,
            'cumulative_quality_points' => 12,
            'cumulative_gpa' => 4.0,
            'academic_standing' => 'good_standing',
        ]);

        $this->actingAs($activeStuUser)->getJson('/api/dashboard')
            ->assertStatus(200)
            ->assertJsonPath('data.summary.registered_units_count', 1)
            ->assertJsonPath('data.summary.published_results_count', 0)
            ->assertJsonPath('data.summary.cumulative_gpa', null)
            ->assertJsonPath('data.summary.academic_standing', null)
            ->assertJsonCount(0, 'data.lists.recent_results');
    }
}
