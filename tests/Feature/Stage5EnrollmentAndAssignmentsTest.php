<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\StudentStatus;
use App\Enums\TeacherStatus;
use App\Models\AcademicYear;
use App\Models\AttendanceSession;
use App\Models\ClassGroup;
use App\Models\Department;
use App\Models\Intake;
use App\Models\Program;
use App\Models\Role;
use App\Models\Semester;
use App\Models\StudentProfile;
use App\Models\StudentUnitResult;
use App\Models\TeacherProfile;
use App\Models\Unit;
use App\Models\UnitRegistration;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Stage5EnrollmentAndAssignmentsTest extends TestCase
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
    private function createAcademicFixture(): array
    {
        $deptA = Department::factory()->create(['code' => 'DICT', 'name' => 'ICT Department', 'is_active' => true]);
        $deptB = Department::factory()->create(['code' => 'DBUS', 'name' => 'Business Department', 'is_active' => true]);

        $programA = Program::factory()->create(['department_id' => $deptA->id, 'code' => 'DIT', 'name' => 'Diploma in IT', 'is_active' => true]);
        $programB = Program::factory()->create(['department_id' => $deptB->id, 'code' => 'DBM', 'name' => 'Diploma in Business', 'is_active' => true]);

        $ay1 = AcademicYear::factory()->create(['code' => 'AY2026', 'name' => '2026/2027', 'is_active' => true, 'is_current' => true]);
        $ay2 = AcademicYear::factory()->create(['code' => 'AY2027', 'name' => '2027/2028', 'is_active' => true, 'is_current' => false]);

        $sem1 = Semester::factory()->create(['academic_year_id' => $ay1->id, 'code' => 'S1', 'name' => 'Semester 1', 'is_active' => true, 'is_current' => true]);
        $sem2 = Semester::factory()->create(['academic_year_id' => $ay2->id, 'code' => 'S1-27', 'name' => '2027 Semester 1', 'is_active' => true, 'is_current' => false]);

        $intake = Intake::create([
            'academic_year_id' => $ay1->id,
            'name' => 'Sept 2026',
            'start_date' => '2026-09-01',
            'end_date' => '2026-12-15',
            'is_active' => true,
        ]);

        $unit1 = Unit::factory()->create(['department_id' => $deptA->id, 'code' => 'ICT101', 'name' => 'Intro to Programming', 'credit_hours' => 3, 'is_active' => true]);
        $unit2 = Unit::factory()->create(['department_id' => $deptA->id, 'code' => 'ICT201', 'name' => 'Data Structures', 'credit_hours' => 4, 'is_active' => true]);
        $unitOther = Unit::factory()->create(['department_id' => $deptB->id, 'code' => 'BUS101', 'name' => 'Accounting Basics', 'credit_hours' => 3, 'is_active' => true]);

        $programA->units()->attach([$unit1->id => ['is_core' => true], $unit2->id => ['is_core' => true]]);
        $programB->units()->attach([$unitOther->id => ['is_core' => true]]);
        $unit2->prerequisites()->attach($unit1->id);

        $classA1 = ClassGroup::create([
            'code' => 'DIT-26A',
            'name' => 'DIT 2026 Cohort A',
            'program_id' => $programA->id,
            'academic_year_id' => $ay1->id,
            'semester_id' => $sem1->id,
            'intake_id' => $intake->id,
            'capacity' => 2,
            'is_active' => true,
        ]);

        $classA2 = ClassGroup::create([
            'code' => 'DIT-26B',
            'name' => 'DIT 2026 Cohort B',
            'program_id' => $programA->id,
            'academic_year_id' => $ay1->id,
            'semester_id' => $sem1->id,
            'intake_id' => $intake->id,
            'capacity' => 5,
            'is_active' => true,
        ]);

        $classB = ClassGroup::create([
            'code' => 'DBM-26A',
            'name' => 'DBM 2026 Cohort A',
            'program_id' => $programB->id,
            'academic_year_id' => $ay1->id,
            'semester_id' => $sem1->id,
            'intake_id' => $intake->id,
            'capacity' => 10,
            'is_active' => true,
        ]);

        return compact('deptA', 'deptB', 'programA', 'programB', 'ay1', 'ay2', 'sem1', 'sem2', 'intake', 'unit1', 'unit2', 'unitOther', 'classA1', 'classA2', 'classB');
    }

    public function test_registrar_can_enroll_eligible_student_and_sync_class_and_student_portal(): void
    {
        $fx = $this->createAcademicFixture();
        $registrar = $this->createUserWithRole('registrar');
        $studentUser = $this->createUserWithRole('student');
        $student = StudentProfile::factory()->create([
            'user_id' => $studentUser->id,
            'program_id' => $fx['programA']->id,
            'intake_id' => $fx['intake']->id,
            'status' => StudentStatus::ACTIVE,
        ]);

        // Eligible students endpoint returns active student
        $eligibleRes = $this->actingAs($registrar)->getJson('/api/enrollments/eligible-students?academic_year_id='.$fx['ay1']->id);
        $eligibleRes->assertOk()->assertJsonPath('success', true);
        $this->assertTrue(collect($eligibleRes->json('data'))->contains('id', $student->id));

        // Enroll student into program + class + academic period
        $createRes = $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $student->id,
            'program_id' => $fx['programA']->id,
            'class_group_id' => $fx['classA1']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'intake_id' => $fx['intake']->id,
            'status' => 'active',
            'remarks' => 'Initial cohort enrollment',
        ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.program.code', 'DIT')
            ->assertJsonPath('data.class_group.code', 'DIT-26A');

        $enrollmentId = $createRes->json('data.id');

        // Verify class_student pivot synced
        $this->assertDatabaseHas('class_student', [
            'class_group_id' => $fx['classA1']->id,
            'student_profile_id' => $student->id,
            'status' => 'active',
        ]);

        // Details endpoint returns full history
        $this->actingAs($registrar)->getJson("/api/enrollments/{$enrollmentId}")
            ->assertOk()
            ->assertJsonPath('data.id', $enrollmentId)
            ->assertJsonCount(1, 'data.enrollment_history')
            ->assertJsonCount(1, 'data.class_history');

        // Student Portal immediately reflects enrollment & assigned class
        $this->actingAs($studentUser)->getJson('/api/student/program')
            ->assertOk()
            ->assertJsonPath('data.program.code', 'DIT')
            ->assertJsonPath('data.active_class.code', 'DIT-26A')
            ->assertJsonPath('data.active_enrollment.id', $enrollmentId)
            ->assertJsonCount(1, 'data.enrollment_history');
    }

    public function test_student_enrollment_rejects_invalid_program_class_period_capacity_and_withdrawn_student(): void
    {
        $fx = $this->createAcademicFixture();
        $registrar = $this->createUserWithRole('registrar');

        $inactiveProgram = Program::factory()->create(['department_id' => $fx['deptA']->id, 'is_active' => false]);
        $inactiveAy = AcademicYear::factory()->create(['is_active' => false]);
        $inactiveClass = ClassGroup::create([
            'code' => 'DIT-OFF',
            'name' => 'Inactive Cohort',
            'program_id' => $fx['programA']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'capacity' => 20,
            'is_active' => false,
        ]);

        $student = StudentProfile::factory()->create(['program_id' => $fx['programA']->id, 'status' => StudentStatus::ACTIVE]);
        $withdrawnStudent = StudentProfile::factory()->create(['program_id' => $fx['programA']->id, 'status' => StudentStatus::WITHDRAWN]);

        // 1. Withdrawn student blocked
        $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $withdrawnStudent->id,
            'program_id' => $fx['programA']->id,
            'academic_year_id' => $fx['ay1']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('student_profile_id');

        // 2. Inactive program blocked
        $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $student->id,
            'program_id' => $inactiveProgram->id,
            'academic_year_id' => $fx['ay1']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('program_id');

        // 3. Inactive academic year blocked
        $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $student->id,
            'program_id' => $fx['programA']->id,
            'academic_year_id' => $inactiveAy->id,
        ])->assertStatus(422)->assertJsonValidationErrors('academic_year_id');

        // 4. Semester from another academic year blocked
        $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $student->id,
            'program_id' => $fx['programA']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem2']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('semester_id');

        // 5. Class belonging to another program blocked
        $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $student->id,
            'program_id' => $fx['programA']->id,
            'class_group_id' => $fx['classB']->id,
            'academic_year_id' => $fx['ay1']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('class_group_id');

        // 6. Inactive class blocked
        $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $student->id,
            'program_id' => $fx['programA']->id,
            'class_group_id' => $inactiveClass->id,
            'academic_year_id' => $fx['ay1']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('class_group_id');

        // 7. Class capacity enforced (capacity = 2)
        $s1 = StudentProfile::factory()->create(['program_id' => $fx['programA']->id, 'status' => StudentStatus::ACTIVE]);
        $s2 = StudentProfile::factory()->create(['program_id' => $fx['programA']->id, 'status' => StudentStatus::ACTIVE]);
        $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $s1->id,
            'program_id' => $fx['programA']->id,
            'class_group_id' => $fx['classA1']->id,
            'academic_year_id' => $fx['ay1']->id,
        ])->assertStatus(201);
        $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $s2->id,
            'program_id' => $fx['programA']->id,
            'class_group_id' => $fx['classA1']->id,
            'academic_year_id' => $fx['ay1']->id,
        ])->assertStatus(201);

        // Third student hits capacity limit
        $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $student->id,
            'program_id' => $fx['programA']->id,
            'class_group_id' => $fx['classA1']->id,
            'academic_year_id' => $fx['ay1']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('class_group_id');
    }

    public function test_student_enrollment_prevents_duplicates_and_tracks_lifecycle_status_and_class_transfer(): void
    {
        $fx = $this->createAcademicFixture();
        $registrar = $this->createUserWithRole('registrar');
        $student = StudentProfile::factory()->create(['program_id' => $fx['programA']->id, 'status' => StudentStatus::ACTIVE]);

        $res = $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $student->id,
            'program_id' => $fx['programA']->id,
            'class_group_id' => $fx['classA1']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
        ])->assertStatus(201);

        $enrollmentId = $res->json('data.id');

        // Duplicate same program + AY blocked
        $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $student->id,
            'program_id' => $fx['programA']->id,
            'academic_year_id' => $fx['ay1']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('student_profile_id');

        // Concurrent active enrollment in another program for same AY blocked
        $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $student->id,
            'program_id' => $fx['programB']->id,
            'academic_year_id' => $fx['ay1']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('program_id');

        // Transfer student to Cohort B -> Cohort A pivot becomes 'transferred'
        $this->actingAs($registrar)->putJson("/api/enrollments/{$enrollmentId}", [
            'class_group_id' => $fx['classA2']->id,
            'remarks' => 'Transferred to Cohort B',
        ])->assertOk()->assertJsonPath('data.class_group.code', 'DIT-26B');

        $this->assertDatabaseHas('class_student', [
            'class_group_id' => $fx['classA1']->id,
            'student_profile_id' => $student->id,
            'status' => 'transferred',
        ]);
        $this->assertDatabaseHas('class_student', [
            'class_group_id' => $fx['classA2']->id,
            'student_profile_id' => $student->id,
            'status' => 'active',
        ]);

        // ClassDetails API exposes historical_students for Cohort A
        $this->actingAs($registrar)->getJson('/api/classes/'.$fx['classA1']->id)
            ->assertOk()
            ->assertJsonPath('data.historical_students.0.enrollment_status', 'transferred');

        // Active enrollment cannot be deleted
        $this->actingAs($registrar)->deleteJson("/api/enrollments/{$enrollmentId}")
            ->assertStatus(422);

        // Defer enrollment -> drops class pivot, sets student profile status = deferred, logs StudentStatusHistory
        $this->actingAs($registrar)->patchJson("/api/enrollments/{$enrollmentId}/status", [
            'status' => 'deferred',
            'remarks' => 'Medical leave deferment',
        ])->assertOk()->assertJsonPath('data.status', 'deferred');

        $this->assertDatabaseHas('class_student', [
            'class_group_id' => $fx['classA2']->id,
            'student_profile_id' => $student->id,
            'status' => 'dropped',
        ]);
        $this->assertDatabaseHas('student_profiles', [
            'id' => $student->id,
            'status' => 'deferred',
        ]);
        $this->assertDatabaseHas('student_status_histories', [
            'student_profile_id' => $student->id,
            'old_status' => 'active',
            'new_status' => 'deferred',
        ]);

        // Isolated pending enrollment CAN be deleted cleanly
        $student2 = StudentProfile::factory()->create(['program_id' => $fx['programA']->id, 'status' => StudentStatus::ACTIVE]);
        $pendingId = $this->actingAs($registrar)->postJson('/api/enrollments', [
            'student_profile_id' => $student2->id,
            'program_id' => $fx['programA']->id,
            'academic_year_id' => $fx['ay1']->id,
            'status' => 'pending',
        ])->assertStatus(201)->json('data.id');

        $this->actingAs($registrar)->deleteJson("/api/enrollments/{$pendingId}")->assertOk();
        $this->assertSoftDeleted('student_enrollments', ['id' => $pendingId]);
    }

    public function test_unit_registration_eligible_units_validation_prerequisites_and_portal_sync(): void
    {
        $fx = $this->createAcademicFixture();
        $registrar = $this->createUserWithRole('registrar');
        $studentUser = $this->createUserWithRole('student');
        $student = StudentProfile::factory()->create([
            'user_id' => $studentUser->id,
            'program_id' => $fx['programA']->id,
            'status' => StudentStatus::ACTIVE,
        ]);

        // 1. Eligible units returns ONLY DIT program units (ICT101, ICT201), NOT BUS101
        $eligRes = $this->actingAs($studentUser)->getJson(
            "/api/unit-registrations/eligible-units?academic_year_id={$fx['ay1']->id}&semester_id={$fx['sem1']->id}"
        )->assertOk();
        $eligCodes = collect($eligRes->json('data.units'))->pluck('code')->all();
        $this->assertContains('ICT101', $eligCodes);
        $this->assertContains('ICT201', $eligCodes);
        $this->assertNotContains('BUS101', $eligCodes);

        // ICT201 prerequisite not yet met
        $ict201Meta = collect($eligRes->json('data.units'))->firstWhere('code', 'ICT201');
        $this->assertFalse($ict201Meta['prerequisite_met']);
        $this->assertFalse($ict201Meta['can_register']);

        // 2. Rejects unit outside student's program (BUS101)
        $this->actingAs($studentUser)->postJson('/api/unit-registrations', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'unit_ids' => [$fx['unitOther']->id],
        ])->assertStatus(422)->assertJsonValidationErrors('unit_ids');

        // 3. Rejects semester not belonging to AY
        $this->actingAs($studentUser)->postJson('/api/unit-registrations', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem2']->id,
            'unit_ids' => [$fx['unit1']->id],
        ])->assertStatus(422)->assertJsonValidationErrors('semester_id');

        // 4. Rejects duplicate unit IDs in same request
        $this->actingAs($studentUser)->postJson('/api/unit-registrations', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'unit_ids' => [$fx['unit1']->id, $fx['unit1']->id],
        ])->assertStatus(422)->assertJsonValidationErrors('unit_ids');

        // 5. Rejects ICT201 when prerequisite ICT101 not satisfied
        $this->actingAs($studentUser)->postJson('/api/unit-registrations', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'unit_ids' => [$fx['unit2']->id],
        ])->assertStatus(422)->assertJsonValidationErrors('unit_ids');

        // 6. Valid registration -> submit -> reject -> student revises -> resubmit -> registrar approves
        $regId = $this->actingAs($studentUser)->postJson('/api/unit-registrations', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'unit_ids' => [$fx['unit1']->id],
        ])->assertStatus(201)->json('data.id');

        $this->actingAs($studentUser)->postJson("/api/unit-registrations/{$regId}/submit")
            ->assertOk()->assertJsonPath('data.status', 'submitted');

        $this->actingAs($registrar)->postJson("/api/unit-registrations/{$regId}/reject", [
            'remarks' => 'Please verify schedule',
        ])->assertOk()->assertJsonPath('data.status', 'rejected');

        // Student revises rejected registration -> automatically reopens to draft
        $this->actingAs($studentUser)->putJson("/api/unit-registrations/{$regId}", [
            'unit_ids' => [$fx['unit1']->id],
        ])->assertOk()->assertJsonPath('data.status', 'draft');

        $this->actingAs($studentUser)->postJson("/api/unit-registrations/{$regId}/submit")->assertOk();
        $this->actingAs($registrar)->postJson("/api/unit-registrations/{$regId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.total_credits', 3);

        // Student Portal /api/student/units immediately reflects approved ICT101
        $this->actingAs($studentUser)->getJson('/api/student/units')
            ->assertOk()
            ->assertJsonPath('data.summary.enrolled_units', 1)
            ->assertJsonPath('data.units.0.unit_code', 'ICT101');

        // 7. Published passed result satisfies prerequisite for ICT201 AND prevents re-registering ICT101
        StudentUnitResult::create([
            'student_profile_id' => $student->id,
            'unit_id' => $fx['unit1']->id,
            'semester_id' => $fx['sem1']->id,
            'coursework_score' => 28,
            'exam_score' => 56,
            'total_score' => 84,
            'grade' => 'A',
            'grade_point' => 4.0,
            'credit_hours' => 3,
            'credit_points' => 12.0,
            'result_status' => 'pass',
            'is_published' => true,
        ]);

        // Re-registering already passed ICT101 in AY2 is blocked
        $this->actingAs($studentUser)->postJson('/api/unit-registrations', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fx['ay2']->id,
            'semester_id' => $fx['sem2']->id,
            'unit_ids' => [$fx['unit1']->id],
        ])->assertStatus(422)->assertJsonValidationErrors('unit_ids');

        // Registering ICT201 in AY2 now succeeds with Registrar auto_approve
        $reg2Id = $this->actingAs($registrar)->postJson('/api/unit-registrations', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fx['ay2']->id,
            'semester_id' => $fx['sem2']->id,
            'unit_ids' => [$fx['unit2']->id],
            'auto_approve' => true,
        ])->assertStatus(201)->assertJsonPath('data.status', 'approved')->json('data.id');

        // Updating approved registration to replace unit preserves dropped history
        $unit3 = Unit::factory()->create(['department_id' => $fx['deptA']->id, 'code' => 'ICT202', 'name' => 'Databases', 'credit_hours' => 3, 'is_active' => true]);
        $fx['programA']->units()->attach($unit3->id, ['is_core' => true]);

        $this->actingAs($registrar)->putJson("/api/unit-registrations/{$reg2Id}", [
            'unit_ids' => [$unit3->id],
        ])->assertOk();

        $this->assertDatabaseHas('unit_registration_items', [
            'unit_registration_id' => $reg2Id,
            'unit_id' => $fx['unit2']->id,
            'status' => 'dropped',
        ]);
        $this->assertDatabaseHas('unit_registration_items', [
            'unit_registration_id' => $reg2Id,
            'unit_id' => $unit3->id,
            'status' => 'enrolled',
        ]);
    }

    public function test_unit_registration_student_data_isolation_and_anti_idor(): void
    {
        $fx = $this->createAcademicFixture();
        $studentUserA = $this->createUserWithRole('student');
        $studentUserB = $this->createUserWithRole('student');

        $studentA = StudentProfile::factory()->create(['user_id' => $studentUserA->id, 'program_id' => $fx['programA']->id, 'status' => StudentStatus::ACTIVE]);
        $studentB = StudentProfile::factory()->create(['user_id' => $studentUserB->id, 'program_id' => $fx['programA']->id, 'status' => StudentStatus::ACTIVE]);

        // Student A cannot inspect Student B's eligible units
        $this->actingAs($studentUserA)->getJson(
            "/api/unit-registrations/eligible-units?student_profile_id={$studentB->id}&academic_year_id={$fx['ay1']->id}&semester_id={$fx['sem1']->id}"
        )->assertStatus(403);

        $regB = UnitRegistration::create([
            'student_profile_id' => $studentB->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => 'draft',
        ]);

        // Student A cannot view or update Student B's registration
        $this->actingAs($studentUserA)->getJson("/api/unit-registrations/{$regB->id}")->assertStatus(403);
        $this->actingAs($studentUserA)->putJson("/api/unit-registrations/{$regB->id}", ['unit_ids' => [$fx['unit1']->id]])->assertStatus(403);

        // Index returns only Student A's own registrations (0)
        $this->actingAs($studentUserA)->getJson('/api/unit-registrations')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_teacher_assignment_lifecycle_conflict_protection_and_portal_sync(): void
    {
        $fx = $this->createAcademicFixture();
        $registrar = $this->createUserWithRole('registrar');

        $teacherUser1 = $this->createUserWithRole('teacher');
        $teacher1 = TeacherProfile::factory()->create(['user_id' => $teacherUser1->id, 'status' => TeacherStatus::ACTIVE]);

        $teacherUser2 = $this->createUserWithRole('teacher');
        $teacher2 = TeacherProfile::factory()->create(['user_id' => $teacherUser2->id, 'status' => TeacherStatus::ACTIVE]);

        $inactiveTeacherUser = $this->createUserWithRole('teacher', ['is_active' => false]);
        $inactiveTeacher = TeacherProfile::factory()->create(['user_id' => $inactiveTeacherUser->id, 'status' => TeacherStatus::TERMINATED]);

        $studentUser = $this->createUserWithRole('student');
        $student = StudentProfile::factory()->create(['user_id' => $studentUser->id, 'program_id' => $fx['programA']->id, 'status' => StudentStatus::ACTIVE]);
        $fx['classA1']->students()->attach($student->id, ['status' => 'active']);

        // 1. Eligible teachers excludes terminated/inactive teachers
        $eligRes = $this->actingAs($registrar)->getJson('/api/teacher-assignments/eligible-teachers')->assertOk();
        $eligIds = collect($eligRes->json('data'))->pluck('id')->all();
        $this->assertContains($teacher1->id, $eligIds);
        $this->assertNotContains($inactiveTeacher->id, $eligIds);

        // 2. Rejects inactive teacher, wrong-program unit, mismatched semester
        $this->actingAs($registrar)->postJson('/api/teacher-assignments', [
            'teacher_profile_id' => $inactiveTeacher->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classA1']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('teacher_profile_id');

        $this->actingAs($registrar)->postJson('/api/teacher-assignments', [
            'teacher_profile_id' => $teacher1->id,
            'unit_id' => $fx['unitOther']->id,
            'class_group_id' => $fx['classA1']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('unit_id');

        $this->actingAs($registrar)->postJson('/api/teacher-assignments', [
            'teacher_profile_id' => $teacher1->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classA1']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem2']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('semester_id');

        // 3. Valid assignment succeeds & immediately reflects in Teacher Portal
        $assignId = $this->actingAs($registrar)->postJson('/api/teacher-assignments', [
            'teacher_profile_id' => $teacher1->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classA1']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'notes' => 'Primary lecturer',
        ])->assertStatus(201)->assertJsonPath('data.status', 'active')->json('data.id');

        $this->actingAs($teacherUser1)->getJson('/api/teacher/classes')
            ->assertOk()->assertJsonPath('data.summary.assigned_classes_count', 1);
        $this->actingAs($teacherUser1)->getJson('/api/teacher/units')
            ->assertOk()->assertJsonPath('data.summary.distinct_units_count', 1);
        $this->actingAs($teacherUser1)->getJson("/api/teacher/students/{$student->id}")
            ->assertOk();

        // 4. Duplicate active conflict on same slot blocked
        $this->actingAs($registrar)->postJson('/api/teacher-assignments', [
            'teacher_profile_id' => $teacher2->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classA1']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('unit_id');

        // 5. Once AttendanceSession exists, structural mutation and deletion are blocked to preserve history
        AttendanceSession::create([
            'teacher_assignment_id' => $assignId,
            'session_date' => now()->toDateString(),
            'start_time' => '08:00:00',
            'end_time' => '10:00:00',
            'topic' => 'Week 1 Lecture',
            'status' => 'completed',
        ]);

        $this->actingAs($registrar)->putJson("/api/teacher-assignments/{$assignId}", [
            'unit_id' => $fx['unit2']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('unit_id');

        $this->actingAs($registrar)->deleteJson("/api/teacher-assignments/{$assignId}")
            ->assertStatus(422)->assertJsonValidationErrors('assignment');

        // 6. Deactivate assignment -> preserves history, revokes Teacher 1 active access, frees slot for Teacher 2!
        $this->actingAs($registrar)->patchJson("/api/teacher-assignments/{$assignId}/status", [
            'status' => 'inactive',
            'notes' => 'Handover mid-semester',
        ])->assertOk()->assertJsonPath('data.status', 'inactive');

        // Teacher 1 immediately loses active portal access to the deactivated class & student
        $this->actingAs($teacherUser1)->getJson('/api/teacher/classes')
            ->assertOk()->assertJsonPath('data.summary.assigned_classes_count', 0);
        $this->actingAs($teacherUser1)->getJson("/api/teacher/students/{$student->id}")
            ->assertStatus(403);

        // Replacement Teacher 2 can now be assigned to the freed slot!
        $newAssignId = $this->actingAs($registrar)->postJson('/api/teacher-assignments', [
            'teacher_profile_id' => $teacher2->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classA1']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'notes' => 'Replacement lecturer',
        ])->assertStatus(201)->json('data.id');

        // Details shows BOTH historical and current teacher in slot_history
        $this->actingAs($registrar)->getJson("/api/teacher-assignments/{$newAssignId}")
            ->assertOk()
            ->assertJsonCount(2, 'data.slot_history');

        // Unused assignment with zero records can be safely removed
        $unusedId = $this->actingAs($registrar)->postJson('/api/teacher-assignments', [
            'teacher_profile_id' => $teacher2->id,
            'unit_id' => $fx['unit2']->id,
            'class_group_id' => $fx['classA1']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
        ])->assertStatus(201)->json('data.id');

        $this->actingAs($registrar)->deleteJson("/api/teacher-assignments/{$unusedId}")->assertOk();
        $this->assertSoftDeleted('teacher_assignments', ['id' => $unusedId]);
    }

    public function test_seven_role_rbac_matrix_across_enrollments_registrations_and_teacher_assignments(): void
    {
        $fx = $this->createAcademicFixture();

        $superAdmin = $this->createUserWithRole('super_admin');
        $admin = $this->createUserWithRole('admin');
        $registrar = $this->createUserWithRole('registrar');
        $admissions = $this->createUserWithRole('admissions_officer');
        $finance = $this->createUserWithRole('finance_officer');
        $teacherUser = $this->createUserWithRole('teacher');
        $studentUser = $this->createUserWithRole('student');

        $teacherProfile = TeacherProfile::factory()->create(['user_id' => $teacherUser->id, 'status' => TeacherStatus::ACTIVE]);
        $studentProfile = StudentProfile::factory()->create(['user_id' => $studentUser->id, 'program_id' => $fx['programA']->id, 'status' => StudentStatus::ACTIVE]);

        // 1. Enrollments GET access matrix
        $this->actingAs($superAdmin)->getJson('/api/enrollments')->assertOk();
        $this->actingAs($admin)->getJson('/api/enrollments')->assertOk();
        $this->actingAs($registrar)->getJson('/api/enrollments')->assertOk();
        $this->actingAs($admissions)->getJson('/api/enrollments')->assertOk();
        $this->actingAs($finance)->getJson('/api/enrollments')->assertOk();
        $this->actingAs($studentUser)->getJson('/api/enrollments')->assertOk(); // Self-scoped
        $this->actingAs($teacherUser)->getJson('/api/enrollments')->assertStatus(403);

        // 2. Enrollments POST (mutation) matrix — ONLY super_admin, admin, registrar
        $enrollPayload = [
            'student_profile_id' => $studentProfile->id,
            'program_id' => $fx['programA']->id,
            'academic_year_id' => $fx['ay1']->id,
        ];
        $this->actingAs($admissions)->postJson('/api/enrollments', $enrollPayload)->assertStatus(403);
        $this->actingAs($finance)->postJson('/api/enrollments', $enrollPayload)->assertStatus(403);
        $this->actingAs($teacherUser)->postJson('/api/enrollments', $enrollPayload)->assertStatus(403);
        $this->actingAs($studentUser)->postJson('/api/enrollments', $enrollPayload)->assertStatus(403);

        // 3. Teacher Assignments GET & POST matrix
        $this->actingAs($superAdmin)->getJson('/api/teacher-assignments')->assertOk();
        $this->actingAs($admin)->getJson('/api/teacher-assignments')->assertOk();
        $this->actingAs($registrar)->getJson('/api/teacher-assignments')->assertOk();
        $this->actingAs($teacherUser)->getJson('/api/teacher-assignments')->assertOk(); // Self-scoped
        $this->actingAs($admissions)->getJson('/api/teacher-assignments')->assertStatus(403);
        $this->actingAs($finance)->getJson('/api/teacher-assignments')->assertStatus(403);
        $this->actingAs($studentUser)->getJson('/api/teacher-assignments')->assertStatus(403);

        $taPayload = [
            'teacher_profile_id' => $teacherProfile->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classA1']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
        ];
        $this->actingAs($admissions)->postJson('/api/teacher-assignments', $taPayload)->assertStatus(403);
        $this->actingAs($finance)->postJson('/api/teacher-assignments', $taPayload)->assertStatus(403);
        $this->actingAs($teacherUser)->postJson('/api/teacher-assignments', $taPayload)->assertStatus(403);
        $this->actingAs($studentUser)->postJson('/api/teacher-assignments', $taPayload)->assertStatus(403);

        // 4. Unit Registrations approve/reject blocked for unauthorized roles
        $reg = UnitRegistration::create([
            'student_profile_id' => $studentProfile->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => 'submitted',
        ]);
        $this->actingAs($admissions)->postJson("/api/unit-registrations/{$reg->id}/approve")->assertStatus(403);
        $this->actingAs($finance)->postJson("/api/unit-registrations/{$reg->id}/approve")->assertStatus(403);
        $this->actingAs($teacherUser)->postJson("/api/unit-registrations/{$reg->id}/approve")->assertStatus(403);
        $this->actingAs($studentUser)->postJson("/api/unit-registrations/{$reg->id}/approve")->assertStatus(403);
    }
}
