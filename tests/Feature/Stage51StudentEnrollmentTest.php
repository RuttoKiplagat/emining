<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\StudentStatus;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\ClassGroup;
use App\Models\Department;
use App\Models\Intake;
use App\Models\Program;
use App\Models\Role;
use App\Models\Semester;
use App\Models\StudentEnrollment;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\NotificationDispatchService;
use App\Services\StudentEnrollmentService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class Stage51StudentEnrollmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
    }

    private function createUserWithRole(string $roleSlug, array $attributes = []): User
    {
        $user = User::factory()->create(array_merge(['is_active' => true], $attributes));
        $role = Role::where('slug', $roleSlug)->firstOrFail();
        $user->roles()->attach($role->id);

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function createFixture(): array
    {
        $deptA = Department::factory()->create(['code' => 'S51-ICT', 'name' => 'Computing & ICT', 'is_active' => true]);
        $deptB = Department::factory()->create(['code' => 'S51-BUS', 'name' => 'Business Studies', 'is_active' => true]);

        $programA = Program::factory()->create(['department_id' => $deptA->id, 'code' => 'S51-DIT', 'name' => 'Diploma in IT', 'is_active' => true]);
        $programB = Program::factory()->create(['department_id' => $deptB->id, 'code' => 'S51-DBM', 'name' => 'Diploma in Business', 'is_active' => true]);
        $inactiveProgram = Program::factory()->create(['department_id' => $deptA->id, 'code' => 'S51-OLD', 'name' => 'Retired Program', 'is_active' => false]);

        $ay1 = AcademicYear::factory()->create(['code' => 'S51-2026', 'name' => '2026/2027', 'is_active' => true, 'is_current' => true]);
        $ay2 = AcademicYear::factory()->create(['code' => 'S51-2027', 'name' => '2027/2028', 'is_active' => true, 'is_current' => false]);
        $inactiveAy = AcademicYear::factory()->create(['code' => 'S51-2020', 'name' => '2020/2021', 'is_active' => false, 'is_current' => false]);

        $sem1 = Semester::factory()->create(['academic_year_id' => $ay1->id, 'code' => 'S51-S1', 'name' => '2026 Sem 1', 'is_active' => true, 'is_current' => true]);
        $sem1Inactive = Semester::factory()->create(['academic_year_id' => $ay1->id, 'code' => 'S51-S2X', 'name' => '2026 Closed Sem', 'is_active' => false, 'is_current' => false]);
        $sem2 = Semester::factory()->create(['academic_year_id' => $ay2->id, 'code' => 'S51-27S1', 'name' => '2027 Sem 1', 'is_active' => true, 'is_current' => false]);

        $intake = Intake::create([
            'academic_year_id' => $ay1->id,
            'name' => 'Sept 2026 Intake',
            'start_date' => '2026-09-01',
            'end_date' => '2026-12-20',
            'is_active' => true,
        ]);

        $classA1 = ClassGroup::create([
            'code' => 'S51-CA1',
            'name' => 'DIT 2026 Cohort A',
            'program_id' => $programA->id,
            'academic_year_id' => $ay1->id,
            'semester_id' => $sem1->id,
            'intake_id' => $intake->id,
            'capacity' => 1,
            'is_active' => true,
        ]);

        $classA2 = ClassGroup::create([
            'code' => 'S51-CA2',
            'name' => 'DIT 2026 Cohort B',
            'program_id' => $programA->id,
            'academic_year_id' => $ay1->id,
            'semester_id' => $sem1->id,
            'intake_id' => $intake->id,
            'capacity' => 10,
            'is_active' => true,
        ]);

        $classB = ClassGroup::create([
            'code' => 'S51-CB1',
            'name' => 'DBM 2026 Cohort A',
            'program_id' => $programB->id,
            'academic_year_id' => $ay1->id,
            'semester_id' => $sem1->id,
            'intake_id' => $intake->id,
            'capacity' => 10,
            'is_active' => true,
        ]);

        $inactiveClass = ClassGroup::create([
            'code' => 'S51-COFF',
            'name' => 'Inactive Cohort',
            'program_id' => $programA->id,
            'academic_year_id' => $ay1->id,
            'semester_id' => $sem1->id,
            'intake_id' => $intake->id,
            'capacity' => 10,
            'is_active' => false,
        ]);

        return compact(
            'deptA', 'deptB', 'programA', 'programB', 'inactiveProgram',
            'ay1', 'ay2', 'inactiveAy', 'sem1', 'sem1Inactive', 'sem2', 'intake',
            'classA1', 'classA2', 'classB', 'inactiveClass'
        );
    }

    public function test_successful_student_enrollment_filtering_pagination_and_profile_preservation(): void
    {
        $fx = $this->createFixture();
        $registrar = $this->createUserWithRole('registrar');
        $studentUser = $this->createUserWithRole('student');
        $student = StudentProfile::factory()->create([
            'user_id' => $studentUser->id,
            'program_id' => $fx['programA']->id,
            'intake_id' => $fx['intake']->id,
            'phone' => '+254712345678',
            'address' => 'Eldoret Campus Rd',
            'status' => StudentStatus::ACTIVE,
        ]);

        $res = $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $student->id,
            'program_id' => $fx['programA']->id,
            'class_group_id' => $fx['classA2']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'intake_id' => $fx['intake']->id,
            'enrollment_date' => '2026-09-05',
            'status' => 'active',
            'remarks' => 'Verified original admission docs',
        ]);

        $res->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.is_terminal', false)
            ->assertJsonPath('data.program.code', 'S51-DIT')
            ->assertJsonPath('data.class_group.code', 'S51-CA2')
            ->assertJsonPath('data.enrolled_by_user.id', $registrar->id);

        // Preserve unrelated student profile fields and avoid duplicate profiles
        $this->assertSame(1, StudentProfile::where('user_id', $studentUser->id)->count());
        $student->refresh();
        $this->assertSame('+254712345678', $student->phone);
        $this->assertSame('Eldoret Campus Rd', $student->address);

        // Filter by program, academic year, semester, status, and search
        $listRes = $this->actingAs($registrar)->getJson(
            "/api/enrollments?program_id={$fx['programA']->id}&academic_year_id={$fx['ay1']->id}&semester_id={$fx['sem1']->id}&status=active&search={$student->admission_number}"
        );
        $listRes->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('stats.total', 1)
            ->assertJsonPath('stats.active', 1);
    }

    public function test_missing_required_fields_and_invalid_program_period_and_class_are_rejected(): void
    {
        $fx = $this->createFixture();
        $registrar = $this->createUserWithRole('registrar');
        $student1 = StudentProfile::factory()->create(['program_id' => $fx['programA']->id, 'status' => StudentStatus::ACTIVE]);
        $student2 = StudentProfile::factory()->create(['program_id' => $fx['programA']->id, 'status' => StudentStatus::ACTIVE]);

        // Missing required fields
        $this->actingAs($registrar)->postJson('/api/enrollments', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['student_profile_id', 'program_id', 'academic_year_id']);

        // Non-existent program
        $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $student1->id,
            'program_id' => 999999,
            'academic_year_id' => $fx['ay1']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('program_id');

        // Inactive program
        $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $student1->id,
            'program_id' => $fx['inactiveProgram']->id,
            'academic_year_id' => $fx['ay1']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('program_id');

        // Inactive academic year
        $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $student1->id,
            'program_id' => $fx['programA']->id,
            'academic_year_id' => $fx['inactiveAy']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('academic_year_id');

        // Inactive semester
        $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $student1->id,
            'program_id' => $fx['programA']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1Inactive']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('semester_id');

        // Semester belonging to another academic year
        $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $student1->id,
            'program_id' => $fx['programA']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem2']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('semester_id');

        // Wrong-program class
        $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $student1->id,
            'program_id' => $fx['programA']->id,
            'class_group_id' => $fx['classB']->id,
            'academic_year_id' => $fx['ay1']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('class_group_id');

        // Inactive class
        $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $student1->id,
            'program_id' => $fx['programA']->id,
            'class_group_id' => $fx['inactiveClass']->id,
            'academic_year_id' => $fx['ay1']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('class_group_id');

        // Class capacity enforcement (capacity = 1)
        $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $student1->id,
            'program_id' => $fx['programA']->id,
            'class_group_id' => $fx['classA1']->id,
            'academic_year_id' => $fx['ay1']->id,
        ])->assertStatus(201);

        $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $student2->id,
            'program_id' => $fx['programA']->id,
            'class_group_id' => $fx['classA1']->id,
            'academic_year_id' => $fx['ay1']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('class_group_id');
    }

    public function test_duplicate_active_enrollment_prevented_at_service_and_database_layers(): void
    {
        $fx = $this->createFixture();
        $registrar = $this->createUserWithRole('registrar');
        $student = StudentProfile::factory()->create(['program_id' => $fx['programA']->id, 'status' => StudentStatus::ACTIVE]);

        $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $student->id,
            'program_id' => $fx['programA']->id,
            'academic_year_id' => $fx['ay1']->id,
            'status' => 'active',
        ])->assertStatus(201);

        // Application-level duplicate rejection (same program + AY)
        $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $student->id,
            'program_id' => $fx['programA']->id,
            'academic_year_id' => $fx['ay1']->id,
            'status' => 'active',
        ])->assertStatus(422)->assertJsonValidationErrors('student_profile_id');

        // Application-level cross-program concurrent active rejection for same AY
        $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $student->id,
            'program_id' => $fx['programB']->id,
            'academic_year_id' => $fx['ay1']->id,
            'status' => 'active',
        ])->assertStatus(422)->assertJsonValidationErrors('program_id');

        // Direct database-level unique index enforcement (concurrent insert safety)
        $this->expectException(UniqueConstraintViolationException::class);
        StudentEnrollment::create([
            'student_profile_id' => $student->id,
            'program_id' => $fx['programA']->id,
            'academic_year_id' => $fx['ay1']->id,
            'status' => 'active',
        ]);
    }

    public function test_valid_and_invalid_enrollment_status_transitions_are_strictly_enforced(): void
    {
        $fx = $this->createFixture();
        $registrar = $this->createUserWithRole('registrar');
        $student = StudentProfile::factory()->create(['program_id' => $fx['programA']->id, 'status' => StudentStatus::ACTIVE]);

        // Start as pending
        $enrollmentId = $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $student->id,
            'program_id' => $fx['programA']->id,
            'class_group_id' => $fx['classA2']->id,
            'academic_year_id' => $fx['ay1']->id,
            'status' => 'pending',
        ])->assertStatus(201)->json('data.id');

        // Invalid transitions from pending -> completed, pending -> suspended, pending -> pending
        $this->actingAs($registrar)->patchJson("/api/enrollments/{$enrollmentId}/status", ['status' => 'completed'])
            ->assertStatus(422)->assertJsonValidationErrors('status');
        $this->actingAs($registrar)->patchJson("/api/enrollments/{$enrollmentId}/status", ['status' => 'suspended'])
            ->assertStatus(422)->assertJsonValidationErrors('status');
        $this->actingAs($registrar)->patchJson("/api/enrollments/{$enrollmentId}/status", ['status' => 'pending'])
            ->assertStatus(422)->assertJsonValidationErrors('status');

        // Valid: pending -> active
        $this->actingAs($registrar)->patchJson("/api/enrollments/{$enrollmentId}/status", [
            'status' => 'active',
            'remarks' => 'Cleared orientation',
        ])->assertOk()->assertJsonPath('data.status', 'active');

        // Invalid: active -> pending
        $this->actingAs($registrar)->patchJson("/api/enrollments/{$enrollmentId}/status", ['status' => 'pending'])
            ->assertStatus(422)->assertJsonValidationErrors('status');

        // Valid: active -> deferred -> active -> suspended -> active -> completed
        $this->actingAs($registrar)->patchJson("/api/enrollments/{$enrollmentId}/status", [
            'status' => 'deferred',
            'remarks' => 'Medical deferment',
        ])->assertOk()->assertJsonPath('data.status', 'deferred');

        // Invalid: deferred -> completed
        $this->actingAs($registrar)->patchJson("/api/enrollments/{$enrollmentId}/status", ['status' => 'completed'])
            ->assertStatus(422)->assertJsonValidationErrors('status');

        $this->actingAs($registrar)->patchJson("/api/enrollments/{$enrollmentId}/status", [
            'status' => 'active',
            'remarks' => 'Resumed studies',
        ])->assertOk()->assertJsonPath('data.status', 'active');

        $this->actingAs($registrar)->patchJson("/api/enrollments/{$enrollmentId}/status", [
            'status' => 'suspended',
            'remarks' => 'Disciplinary suspension',
        ])->assertOk()->assertJsonPath('data.status', 'suspended');

        // Invalid: suspended -> completed
        $this->actingAs($registrar)->patchJson("/api/enrollments/{$enrollmentId}/status", ['status' => 'completed'])
            ->assertStatus(422)->assertJsonValidationErrors('status');

        $this->actingAs($registrar)->patchJson("/api/enrollments/{$enrollmentId}/status", [
            'status' => 'active',
            'remarks' => 'Reinstated',
        ])->assertOk()->assertJsonPath('data.status', 'active');

        $this->actingAs($registrar)->patchJson("/api/enrollments/{$enrollmentId}/status", [
            'status' => 'completed',
            'remarks' => 'Finished academic year',
        ])->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.is_terminal', true)
            ->assertJsonCount(0, 'data.allowed_transitions');

        // Terminal state: completed -> active and PUT edit MUST fail 422
        $this->actingAs($registrar)->patchJson("/api/enrollments/{$enrollmentId}/status", ['status' => 'active'])
            ->assertStatus(422)->assertJsonValidationErrors('status');
        $this->actingAs($registrar)->putJson("/api/enrollments/{$enrollmentId}", ['remarks' => 'Tamper attempt'])
            ->assertStatus(422)->assertJsonValidationErrors('status');

        // Verify withdrawn is also terminal
        $student2 = StudentProfile::factory()->create(['program_id' => $fx['programA']->id, 'status' => StudentStatus::ACTIVE]);
        $enr2Id = $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $student2->id,
            'program_id' => $fx['programA']->id,
            'academic_year_id' => $fx['ay1']->id,
            'status' => 'active',
        ])->assertStatus(201)->json('data.id');

        $this->actingAs($registrar)->patchJson("/api/enrollments/{$enr2Id}/status", [
            'status' => 'withdrawn',
            'remarks' => 'Voluntary withdrawal',
        ])->assertOk()->assertJsonPath('data.is_terminal', true);

        $this->actingAs($registrar)->patchJson("/api/enrollments/{$enr2Id}/status", ['status' => 'active'])
            ->assertStatus(422)->assertJsonValidationErrors('status');
    }

    public function test_student_own_access_idor_protection_and_staff_rbac(): void
    {
        $fx = $this->createFixture();
        $registrar = $this->createUserWithRole('registrar');
        $admissions = $this->createUserWithRole('admissions_officer');
        $finance = $this->createUserWithRole('finance_officer');
        $teacher = $this->createUserWithRole('teacher');
        $studentUserA = $this->createUserWithRole('student');
        $studentUserB = $this->createUserWithRole('student');

        $studentA = StudentProfile::factory()->create(['user_id' => $studentUserA->id, 'program_id' => $fx['programA']->id, 'status' => StudentStatus::ACTIVE]);
        $studentB = StudentProfile::factory()->create(['user_id' => $studentUserB->id, 'program_id' => $fx['programA']->id, 'status' => StudentStatus::ACTIVE]);

        // Unauthenticated -> 401 (tested prior to actingAs)
        $this->getJson('/api/enrollments')->assertStatus(401);

        $enrAId = $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $studentA->id,
            'program_id' => $fx['programA']->id,
            'academic_year_id' => $fx['ay1']->id,
        ])->assertStatus(201)->json('data.id');

        $enrBId = $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $studentB->id,
            'program_id' => $fx['programA']->id,
            'academic_year_id' => $fx['ay1']->id,
        ])->assertStatus(201)->json('data.id');

        // Student A accesses ONLY own enrollment & history
        $this->actingAs($studentUserA)->getJson('/api/enrollments')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $enrAId);
        $this->actingAs($studentUserA)->getJson("/api/enrollments/{$enrAId}")->assertOk();
        $this->actingAs($studentUserA)->getJson("/api/enrollments/{$enrAId}/history")->assertOk();
        $this->actingAs($studentUserA)->getJson("/api/students/{$studentA->id}/enrollments")->assertOk();

        // Student A blocked from Student B's enrollment & history (IDOR protection)
        $this->actingAs($studentUserA)->getJson("/api/enrollments/{$enrBId}")->assertStatus(403);
        $this->actingAs($studentUserA)->getJson("/api/enrollments/{$enrBId}/history")->assertStatus(403);
        $this->actingAs($studentUserA)->getJson("/api/students/{$studentB->id}/enrollments")->assertStatus(403);
        $this->actingAs($studentUserA)->patchJson("/api/enrollments/{$enrAId}/status", ['status' => 'deferred'])->assertStatus(403);
        $this->actingAs($studentUserA)->postJson('/api/enrollments', [
            'student_profile_id' => $studentA->id,
            'program_id' => $fx['programA']->id,
            'academic_year_id' => $fx['ay2']->id,
        ])->assertStatus(403);

        // Teacher has no enrollment permissions -> 403 on all endpoints
        $this->actingAs($teacher)->getJson('/api/enrollments')->assertStatus(403);
        $this->actingAs($teacher)->getJson("/api/enrollments/{$enrAId}")->assertStatus(403);
        $this->actingAs($teacher)->getJson("/api/enrollments/{$enrAId}/history")->assertStatus(403);

        // Admissions & Finance have read-only enrollments.view -> 200 read, 403 write
        foreach ([$admissions, $finance] as $staff) {
            $this->actingAs($staff)->getJson('/api/enrollments')->assertOk();
            $this->actingAs($staff)->getJson("/api/enrollments/{$enrAId}")->assertOk();
            $this->actingAs($staff)->getJson("/api/enrollments/{$enrAId}/history")->assertOk();
            $this->actingAs($staff)->getJson('/api/enrollments/eligible-students')->assertStatus(403);
            $this->actingAs($staff)->postJson('/api/enrollments', [
                'student_profile_id' => $studentA->id,
                'program_id' => $fx['programA']->id,
                'academic_year_id' => $fx['ay2']->id,
            ])->assertStatus(403);
            $this->actingAs($staff)->patchJson("/api/enrollments/{$enrAId}/status", ['status' => 'deferred'])->assertStatus(403);
            $this->actingAs($staff)->deleteJson("/api/enrollments/{$enrAId}")->assertStatus(403);
        }
    }

    public function test_enrollment_history_and_audit_logging_are_recorded(): void
    {
        $fx = $this->createFixture();
        $registrar = $this->createUserWithRole('registrar');
        $student = StudentProfile::factory()->create(['program_id' => $fx['programA']->id, 'status' => StudentStatus::ACTIVE]);

        $enrId = $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $student->id,
            'program_id' => $fx['programA']->id,
            'class_group_id' => $fx['classA2']->id,
            'academic_year_id' => $fx['ay1']->id,
            'remarks' => 'Initial enrollment',
        ])->assertStatus(201)->json('data.id');

        $this->actingAs($registrar)->patchJson("/api/enrollments/{$enrId}/status", [
            'status' => 'deferred',
            'remarks' => 'Family relocation',
        ])->assertOk();

        // Audit logs recorded created + updated, excluding internal active_enrollment_key
        $logs = AuditLog::where('auditable_type', StudentEnrollment::class)
            ->where('auditable_id', $enrId)
            ->orderBy('id')
            ->get();

        $this->assertGreaterThanOrEqual(2, $logs->count());
        $this->assertSame('created', $logs->first()->action);
        $this->assertSame('updated', $logs->last()->action);
        $this->assertArrayNotHasKey('active_enrollment_key', $logs->first()->new_values ?? []);

        // Dedicated history endpoints return enrollment_history, status_history, class_history & audit_logs
        $this->actingAs($registrar)->getJson("/api/enrollments/{$enrId}/history")
            ->assertOk()
            ->assertJsonPath('data.enrollment_id', $enrId)
            ->assertJsonCount(1, 'data.enrollment_history')
            ->assertJsonCount(1, 'data.status_history')
            ->assertJsonCount(1, 'data.class_history')
            ->assertJsonStructure(['data' => ['audit_logs' => [['id', 'action', 'performed_by', 'created_at']]]]);

        $this->actingAs($registrar)->getJson("/api/students/{$student->id}/enrollments")
            ->assertOk()
            ->assertJsonCount(1, 'data.enrollments')
            ->assertJsonCount(1, 'data.status_history');
    }

    public function test_database_transaction_rolls_back_atomically_when_enrollment_operation_fails(): void
    {
        $fx = $this->createFixture();
        $registrar = $this->createUserWithRole('registrar');
        $studentUser = $this->createUserWithRole('student');
        $student = StudentProfile::factory()->create([
            'user_id' => $studentUser->id,
            'program_id' => $fx['programB']->id,
            'status' => StudentStatus::DEFERRED,
        ]);

        // Force a mid-transaction exception right after enrollment, profile sync, status history, and class attach execute
        $mockNotifier = Mockery::mock(NotificationDispatchService::class);
        $mockNotifier->shouldReceive('notifyUser')
            ->once()
            ->andThrow(new \RuntimeException('Simulated notification subsystem failure'));
        $this->app->instance(NotificationDispatchService::class, $mockNotifier);

        $service = app(StudentEnrollmentService::class);

        $threw = false;
        try {
            $service->enrollStudent([
                'student_profile_id' => $student->id,
                'program_id' => $fx['programA']->id,
                'class_group_id' => $fx['classA2']->id,
                'academic_year_id' => $fx['ay1']->id,
                'semester_id' => $fx['sem1']->id,
                'status' => 'active',
                'remarks' => 'Should roll back completely',
            ], $registrar);
        } catch (\RuntimeException $e) {
            $threw = true;
            $this->assertSame('Simulated notification subsystem failure', $e->getMessage());
        }

        $this->assertTrue($threw, 'Expected mid-transaction RuntimeException to be thrown');

        // Verify ALL tables rolled back completely with zero partial state
        $this->assertDatabaseCount('student_enrollments', 0);
        $this->assertDatabaseCount('class_student', 0);
        $this->assertDatabaseCount('student_status_histories', 0);

        $student->refresh();
        $this->assertSame($fx['programB']->id, $student->program_id);
        $this->assertSame(StudentStatus::DEFERRED, $student->status);
    }
}
