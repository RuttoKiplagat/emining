<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\StudentStatus;
use App\Enums\TeacherStatus;
use App\Models\AcademicYear;
use App\Models\ClassGroup;
use App\Models\Department;
use App\Models\FeeStructure;
use App\Models\Intake;
use App\Models\Program;
use App\Models\Role;
use App\Models\Semester;
use App\Models\StudentProfile;
use App\Models\TeacherProfile;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\AmsDatabaseNotification;
use App\Services\AdmissionsService;
use App\Services\StudentLedgerService;
use App\Services\TeacherAssignmentService;
use App\Services\UnitRegistrationService;
use Database\Seeders\NotificationSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Stage22ProfileNotificationsTest extends TestCase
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

    public function test_unauthenticated_requests_to_profile_and_notifications_are_rejected(): void
    {
        $this->getJson('/api/profile')->assertStatus(401);
        $this->putJson('/api/profile', ['name' => 'Hacker'])->assertStatus(401);
        $this->getJson('/api/notifications')->assertStatus(401);
        $this->getJson('/api/notifications/unread-count')->assertStatus(401);
        $this->postJson('/api/notifications/mark-all-as-read')->assertStatus(401);
        $this->postJson('/api/notifications/fake-id/mark-as-read')->assertStatus(401);
    }

    public function test_profile_loads_accurately_for_all_seven_roles_without_exposing_secrets(): void
    {
        $roles = [
            'super_admin',
            'admin',
            'registrar',
            'admissions_officer',
            'finance_officer',
            'teacher',
            'student',
        ];

        foreach ($roles as $slug) {
            $user = $this->createUserWithRole($slug, [
                'name' => "User {$slug}",
                'email' => "{$slug}@emining.test",
            ]);

            $response = $this->actingAs($user)->getJson('/api/profile');
            $response->assertStatus(200)
                ->assertJsonPath('success', true)
                ->assertJsonPath('data.user.username', $user->username)
                ->assertJsonPath('data.user.name', "User {$slug}")
                ->assertJsonPath('data.user.email', "{$slug}@emining.test")
                ->assertJsonPath('data.roles.0.slug', $slug)
                ->assertJsonPath('data.supports_photo', false);

            $userPayload = $response->json('data.user');
            $this->assertArrayNotHasKey('password', $userPayload);
            $this->assertArrayNotHasKey('remember_token', $userPayload);
            $this->assertArrayNotHasKey('failed_login_attempts', $userPayload);
        }
    }

    public function test_student_and_teacher_profiles_include_role_specific_records_and_persist_permitted_updates(): void
    {
        $dept = Department::create(['code' => 'ICT', 'name' => 'ICT Department', 'is_active' => true]);
        $program = Program::create([
            'department_id' => $dept->id,
            'code' => 'DICT',
            'name' => 'Diploma in ICT',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);
        $ay = AcademicYear::create([
            'code' => 'AY2026',
            'name' => '2026/2027',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
        ]);
        $intake = Intake::create([
            'academic_year_id' => $ay->id,
            'name' => 'January 2026',
            'start_date' => '2026-01-15',
            'end_date' => '2026-05-15',
            'is_active' => true,
        ]);

        // Student with StudentProfile
        $studentUser = $this->createUserWithRole('student', ['username' => 'EMI/2026/099', 'name' => 'Old Student']);
        $studentProfile = StudentProfile::create([
            'user_id' => $studentUser->id,
            'admission_number' => 'EMI/2026/099',
            'first_name' => 'Old',
            'last_name' => 'Student',
            'phone' => '+254700000001',
            'address' => 'Old Address',
            'program_id' => $program->id,
            'intake_id' => $intake->id,
            'status' => StudentStatus::ACTIVE,
        ]);

        $this->actingAs($studentUser)->getJson('/api/profile')
            ->assertStatus(200)
            ->assertJsonPath('data.student_profile.admission_number', 'EMI/2026/099')
            ->assertJsonPath('data.student_profile.program.code', 'DICT')
            ->assertJsonPath('data.student_profile.intake.name', 'January 2026');

        $updateStudent = $this->actingAs($studentUser)->putJson('/api/profile', [
            'name' => 'Updated Student Name',
            'email' => 'updated.student@emining.test',
            'phone' => '+254711223344',
            'alternative_phone' => '+254722334455',
            'address' => 'P.O. Box 456, Eldama Ravine',
        ]);
        $updateStudent->assertStatus(200)
            ->assertJsonPath('data.user.name', 'Updated Student Name')
            ->assertJsonPath('data.user.email', 'updated.student@emining.test')
            ->assertJsonPath('data.student_profile.phone', '+254711223344')
            ->assertJsonPath('data.student_profile.alternative_phone', '+254722334455')
            ->assertJsonPath('data.student_profile.address', 'P.O. Box 456, Eldama Ravine');

        $this->assertDatabaseHas('users', ['id' => $studentUser->id, 'name' => 'Updated Student Name', 'email' => 'updated.student@emining.test']);
        $this->assertDatabaseHas('student_profiles', ['id' => $studentProfile->id, 'phone' => '+254711223344', 'alternative_phone' => '+254722334455']);
        $this->assertDatabaseHas('audit_logs', ['user_id' => $studentUser->id, 'action' => 'profile_updated']);

        // Teacher with TeacherProfile
        $teacherUser = $this->createUserWithRole('teacher', ['username' => 'STF/2026/099', 'name' => 'Old Teacher']);
        $teacherProfile = TeacherProfile::create([
            'user_id' => $teacherUser->id,
            'employee_number' => 'STF/2026/099',
            'first_name' => 'Old',
            'last_name' => 'Teacher',
            'phone' => '+254700000002',
            'address' => 'Old Staff Box',
            'status' => TeacherStatus::ACTIVE,
        ]);
        $teacherProfile->departments()->attach($dept->id);

        $this->actingAs($teacherUser)->putJson('/api/profile', [
            'name' => 'Dr. Updated Teacher',
            'email' => 'updated.teacher@emining.test',
            'phone' => '+254733445566',
            'address' => 'Faculty Block B',
        ])->assertStatus(200)
            ->assertJsonPath('data.user.name', 'Dr. Updated Teacher')
            ->assertJsonPath('data.teacher_profile.employee_number', 'STF/2026/099')
            ->assertJsonPath('data.teacher_profile.phone', '+254733445566')
            ->assertJsonPath('data.teacher_profile.departments.0.code', 'ICT');
    }

    public function test_invalid_profile_updates_and_restricted_field_tampering_are_rejected(): void
    {
        $existingOther = $this->createUserWithRole('admin', ['email' => 'taken@emining.test']);
        $studentUser = $this->createUserWithRole('student', ['username' => 'EMI/2026/050', 'email' => 'safe@emining.test']);
        $superAdminRole = Role::where('slug', 'super_admin')->firstOrFail();

        // Invalid email and short name
        $this->actingAs($studentUser)->putJson('/api/profile', [
            'name' => 'A',
            'email' => 'not-an-email',
        ])->assertStatus(422)->assertJsonValidationErrors(['name', 'email']);

        // Duplicate email belonging to another user
        $this->actingAs($studentUser)->putJson('/api/profile', [
            'name' => 'Valid Name',
            'email' => $existingOther->email,
        ])->assertStatus(422)->assertJsonValidationErrors(['email']);

        // Attempt to tamper with restricted account fields, roles, permissions, username, status
        $this->actingAs($studentUser)->putJson('/api/profile', [
            'name' => 'Tamper Attempt',
            'email' => 'safe@emining.test',
            'username' => 'superadmin_hijack',
            'roles' => [$superAdminRole->id],
            'permissions' => ['users.delete'],
            'is_active' => false,
            'status' => 'graduated',
        ])->assertStatus(422)->assertJsonValidationErrors(['username', 'roles', 'permissions', 'is_active', 'status']);

        $studentUser->refresh();
        $this->assertEquals('EMI/2026/050', $studentUser->username);
        $this->assertFalse($studentUser->hasRole('super_admin'));
        $this->assertTrue($studentUser->is_active);
    }

    public function test_password_change_validates_updates_and_creates_security_notification(): void
    {
        $user = $this->createUserWithRole('registrar', [
            'password' => Hash::make('OldPass@123'),
            'must_change_password' => true,
        ]);

        // Wrong current password rejected
        $this->actingAs($user)->putJson('/api/auth/change-password', [
            'current_password' => 'WrongPass@123',
            'password' => 'NewPass@456',
            'password_confirmation' => 'NewPass@456',
        ])->assertStatus(400);

        // Short/mismatched password rejected
        $this->actingAs($user)->putJson('/api/auth/change-password', [
            'current_password' => 'OldPass@123',
            'password' => 'short',
            'password_confirmation' => 'mismatch',
        ])->assertStatus(422)->assertJsonValidationErrors(['password']);

        // Valid change persists, resets must_change_password, and emits security notification
        $this->actingAs($user)->putJson('/api/auth/change-password', [
            'current_password' => 'OldPass@123',
            'password' => 'NewPass@456',
            'password_confirmation' => 'NewPass@456',
        ])->assertStatus(200);

        $user->refresh();
        $this->assertTrue(Hash::check('NewPass@456', $user->password));
        $this->assertFalse($user->must_change_password);
        $this->assertNotNull($user->password_changed_at);
        $this->assertEquals(1, $user->unreadNotifications()->count());
        $this->assertEquals('security', $user->notifications()->first()->data['category']);
    }

    public function test_notifications_pagination_filtering_mark_read_and_cross_user_isolation(): void
    {
        $userA = $this->createUserWithRole('student');
        $userB = $this->createUserWithRole('finance_officer');

        for ($i = 1; $i <= 4; $i++) {
            $userA->notify(new AmsDatabaseNotification(
                title: "Student Notice {$i}",
                message: "Body {$i}",
                category: $i <= 2 ? 'academic' : 'finance',
                actionUrl: '/my-fees'
            ));
        }

        $userB->notify(new AmsDatabaseNotification(
            title: 'Finance Private Notice',
            message: 'Confidential finance message',
            category: 'finance',
            actionUrl: '/finance'
        ));

        // Accurate unread count
        $this->actingAs($userA)->getJson('/api/notifications/unread-count')
            ->assertStatus(200)
            ->assertJson(['count' => 4]);

        // Paginated listing + unread_count + isolation (never includes userB's notification)
        $listRes = $this->actingAs($userA)->getJson('/api/notifications?per_page=2&page=1');
        $listRes->assertStatus(200)
            ->assertJsonPath('total', 4)
            ->assertJsonPath('per_page', 2)
            ->assertJsonPath('last_page', 2)
            ->assertJsonPath('unread_count', 4);
        $this->assertCount(2, $listRes->json('data'));

        // Category filter
        $catRes = $this->actingAs($userA)->getJson('/api/notifications?category=finance');
        $catRes->assertStatus(200)->assertJsonPath('total', 2);

        // Mark single notification as read & verify persistence
        $firstId = $listRes->json('data.0.id');
        $this->actingAs($userA)->postJson("/api/notifications/{$firstId}/mark-as-read")
            ->assertStatus(200)
            ->assertJsonPath('unread_count', 3)
            ->assertJsonPath('data.is_read', true);

        // Status filter: unread=3, read=1
        $this->actingAs($userA)->getJson('/api/notifications?status=unread')
            ->assertStatus(200)
            ->assertJsonPath('total', 3);
        $this->actingAs($userA)->getJson('/api/notifications?status=read')
            ->assertStatus(200)
            ->assertJsonPath('total', 1);

        // Cross-user access strictly rejected with 403 Forbidden (both view and mark-as-read)
        $userBNotification = $userB->notifications()->firstOrFail();
        $this->actingAs($userA)->getJson("/api/notifications/{$userBNotification->id}")
            ->assertStatus(403);
        $this->actingAs($userA)->postJson("/api/notifications/{$userBNotification->id}/mark-as-read")
            ->assertStatus(403);
        $this->assertNull($userBNotification->fresh()->read_at);

        // Non-existent notification returns 404
        $this->actingAs($userA)->postJson('/api/notifications/00000000-0000-0000-0000-000000000000/mark-as-read')
            ->assertStatus(404);

        // Mark all as read persists and zeroes unread_count (without affecting userB)
        $this->actingAs($userA)->postJson('/api/notifications/mark-all-as-read')
            ->assertStatus(200)
            ->assertJsonPath('unread_count', 0);

        $this->actingAs($userA)->getJson('/api/notifications/unread-count')
            ->assertStatus(200)
            ->assertJson(['count' => 0]);
        $this->assertEquals(1, $userB->unreadNotifications()->count());
    }

    public function test_role_based_notifications_deliver_to_appropriate_roles_only(): void
    {
        $admissions = $this->createUserWithRole('admissions_officer');
        $registrar = $this->createUserWithRole('registrar');
        $finance = $this->createUserWithRole('finance_officer');
        $teacherUser = $this->createUserWithRole('teacher');
        $studentUser = $this->createUserWithRole('student');

        $dept = Department::create(['code' => 'ENG', 'name' => 'Engineering', 'is_active' => true]);
        $program = Program::create([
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
            'name' => 'Intro Engineering',
            'credit_hours' => 3,
            'type' => 'Core',
            'is_active' => true,
        ]);
        $ay = AcademicYear::create([
            'code' => 'AY2026B',
            'name' => '2026/2027',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
        ]);
        $semester = Semester::create([
            'academic_year_id' => $ay->id,
            'code' => 'SEM1',
            'name' => 'Semester 1',
            'start_date' => '2026-01-10',
            'end_date' => '2026-05-10',
            'is_active' => true,
        ]);
        $intake = Intake::create([
            'academic_year_id' => $ay->id,
            'name' => 'Jan 2026',
            'start_date' => '2026-01-10',
            'end_date' => '2026-05-10',
            'is_active' => true,
        ]);
        $classGroup = ClassGroup::create([
            'name' => 'DENG-2026A',
            'program_id' => $program->id,
            'intake_id' => $intake->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $semester->id,
            'capacity' => 40,
            'status' => 'active',
        ]);
        $studentProfile = StudentProfile::create([
            'user_id' => $studentUser->id,
            'admission_number' => 'EMI/2026/301',
            'first_name' => 'Role',
            'last_name' => 'Student',
            'program_id' => $program->id,
            'intake_id' => $intake->id,
            'status' => StudentStatus::ACTIVE,
        ]);
        $teacherProfile = TeacherProfile::create([
            'user_id' => $teacherUser->id,
            'employee_number' => 'STF/2026/301',
            'first_name' => 'Role',
            'last_name' => 'Teacher',
            'status' => TeacherStatus::ACTIVE,
        ]);

        // 1. Admission application -> notifies admissions_officer (NOT finance, NOT student, NOT teacher)
        app(AdmissionsService::class)->submitApplication([
            'first_name' => 'New',
            'last_name' => 'Applicant',
            'email' => 'applicant@emining.test',
            'phone' => '+254700112233',
            'dob' => '2004-05-10',
            'gender' => 'Female',
            'program_id' => $program->id,
            'intake_id' => $intake->id,
        ]);
        $this->assertEquals(1, $admissions->unreadNotifications()->count());
        $this->assertEquals(0, $finance->unreadNotifications()->count());
        $this->assertEquals(0, $studentUser->unreadNotifications()->count());

        // 2. Unit registration submitted -> notifies registrar; approved -> notifies student
        $regService = app(UnitRegistrationService::class);
        $reg = $regService->createRegistration($studentProfile, [
            'academic_year_id' => $ay->id,
            'semester_id' => $semester->id,
            'unit_ids' => [$unit->id],
        ]);
        $regService->submitRegistration($reg);
        $this->assertEquals(1, $registrar->unreadNotifications()->count());
        $this->assertEquals('registration', $registrar->notifications()->first()->data['category']);

        $regService->approveRegistration($reg->fresh(), $registrar->id);
        $this->assertEquals(1, $studentUser->unreadNotifications()->count());
        $this->assertEquals('academic', $studentUser->notifications()->first()->data['category']);

        // 3. Fee invoice & payment -> notifies student & finance_officer (NOT admissions_officer)
        $fee = FeeStructure::create([
            'program_id' => $program->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $semester->id,
            'name' => 'Tuition Fee',
            'amount' => 25000,
            'is_active' => true,
        ]);
        $ledger = app(StudentLedgerService::class);
        $invoice = $ledger->createInvoice([
            'student_profile_id' => $studentProfile->id,
            'fee_structure_id' => $fee->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $semester->id,
            'description' => 'Sem 1 Tuition',
            'amount' => 25000,
        ]);
        $ledger->recordPayment([
            'student_profile_id' => $studentProfile->id,
            'invoice_id' => $invoice->id,
            'amount' => 15000,
            'payment_method' => 'm-pesa',
            'reference_number' => 'MPESA-S22-001',
            'payment_date' => now()->toDateString(),
            'status' => 'completed',
        ]);
        $this->assertEquals(3, $studentUser->unreadNotifications()->count()); // approval + invoice + payment
        $this->assertEquals(1, $finance->unreadNotifications()->count());
        $this->assertEquals('finance', $finance->notifications()->first()->data['category']);

        // 4. Teacher assignment -> notifies assigned teacher only
        app(TeacherAssignmentService::class)->assignTeacher([
            'teacher_profile_id' => $teacherProfile->id,
            'class_group_id' => $classGroup->id,
            'unit_id' => $unit->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $semester->id,
        ]);
        $this->assertEquals(1, $teacherUser->unreadNotifications()->count());
        $this->assertEquals('teaching', $teacherUser->notifications()->first()->data['category']);
    }

    public function test_notification_seeder_is_idempotent_and_seeds_distinct_role_notifications(): void
    {
        $student = $this->createUserWithRole('student');
        $finance = $this->createUserWithRole('finance_officer');
        $superAdmin = $this->createUserWithRole('super_admin');

        $this->seed(NotificationSeeder::class);
        $studentCount1 = $student->notifications()->count();
        $financeCount1 = $finance->notifications()->count();
        $superCount1 = $superAdmin->notifications()->count();

        $this->assertGreaterThanOrEqual(3, $studentCount1);
        $this->assertGreaterThanOrEqual(3, $financeCount1);
        $this->assertGreaterThanOrEqual(3, $superCount1);

        // Re-running seeder must not duplicate records
        $this->seed(NotificationSeeder::class);
        $this->assertEquals($studentCount1, $student->notifications()->count());
        $this->assertEquals($financeCount1, $finance->notifications()->count());
        $this->assertEquals($superCount1, $superAdmin->notifications()->count());

        // Categories differ by role
        $financeCategories = $finance->notifications()->get()->pluck('data.category')->unique()->values()->all();
        $this->assertEquals(['finance'], $financeCategories);
    }
}
