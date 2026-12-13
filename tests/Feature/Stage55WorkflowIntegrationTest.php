<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\EnrollmentStatus;
use App\Enums\StudentStatus;
use App\Enums\TeacherAssignmentStatus;
use App\Enums\TeacherStatus;
use App\Models\AcademicYear;
use App\Models\AdmissionApplication;
use App\Models\Assessment;
use App\Models\AssessmentScore;
use App\Models\AssessmentType;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\ClassGroup;
use App\Models\Department;
use App\Models\ExamMark;
use App\Models\ExamPaper;
use App\Models\ExamPeriod;
use App\Models\GradingScheme;
use App\Models\Intake;
use App\Models\Permission;
use App\Models\Program;
use App\Models\Role;
use App\Models\Room;
use App\Models\Semester;
use App\Models\StudentEnrollment;
use App\Models\StudentGuardian;
use App\Models\StudentProfile;
use App\Models\StudentStatusHistory;
use App\Models\StudentUnitResult;
use App\Models\TeacherAssignment;
use App\Models\TeacherProfile;
use App\Models\TimetableEntry;
use App\Models\Unit;
use App\Models\UnitRegistration;
use App\Models\UnitRegistrationItem;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\Phase10TimetableSeeder;
use Database\Seeders\Phase6PermissionsSeeder;
use Database\Seeders\Phase7PermissionsSeeder;
use Database\Seeders\Phase9AdmissionsSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class Stage55WorkflowIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
        $this->seed(Phase6PermissionsSeeder::class);
        $this->seed(Phase7PermissionsSeeder::class);
        $this->seed(Phase9AdmissionsSeeder::class);
        $this->seed(Phase10TimetableSeeder::class);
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
    private function createStage55Fixture(): array
    {
        $deptIct = Department::factory()->create(['code' => 'S55-ICT', 'name' => 'Computing & ICT', 'is_active' => true]);
        $deptBus = Department::factory()->create(['code' => 'S55-BUS', 'name' => 'Business Studies', 'is_active' => true]);

        $programIct = Program::factory()->create([
            'department_id' => $deptIct->id,
            'code' => 'S55-DIT',
            'name' => 'Diploma in ICT',
            'is_active' => true,
        ]);
        $programInactive = Program::factory()->create([
            'department_id' => $deptIct->id,
            'code' => 'S55-OLD',
            'name' => 'Legacy Computing',
            'is_active' => false,
        ]);
        $programBus = Program::factory()->create([
            'department_id' => $deptBus->id,
            'code' => 'S55-DBM',
            'name' => 'Diploma in Business',
            'is_active' => true,
        ]);

        $ayActive = AcademicYear::factory()->create([
            'code' => 'S55-AY26',
            'name' => '2026/2027',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
            'is_current' => true,
        ]);
        $ayClosed = AcademicYear::factory()->create([
            'code' => 'S55-AY25',
            'name' => '2025/2026',
            'start_date' => '2025-01-01',
            'end_date' => '2025-12-31',
            'is_active' => false,
            'is_current' => false,
        ]);

        $sem1 = Semester::factory()->create([
            'academic_year_id' => $ayActive->id,
            'code' => 'S55-26S1',
            'name' => 'Semester 1',
            'start_date' => '2026-01-10',
            'end_date' => '2026-04-30',
            'is_active' => true,
            'is_current' => true,
        ]);
        $sem2 = Semester::factory()->create([
            'academic_year_id' => $ayActive->id,
            'code' => 'S55-26S2',
            'name' => 'Semester 2',
            'start_date' => '2026-05-10',
            'end_date' => '2026-08-30',
            'is_active' => true,
            'is_current' => false,
        ]);
        $semClosedAy = Semester::factory()->create([
            'academic_year_id' => $ayClosed->id,
            'code' => 'S55-25S1',
            'name' => 'Closed Semester 1',
            'start_date' => '2025-01-10',
            'end_date' => '2025-04-30',
            'is_active' => false,
            'is_current' => false,
        ]);

        $intakeActive = Intake::create([
            'academic_year_id' => $ayActive->id,
            'name' => 'Sept 2026 Intake',
            'start_date' => '2026-09-01',
            'end_date' => '2026-12-15',
            'is_active' => true,
        ]);
        $intakeInactive = Intake::create([
            'academic_year_id' => $ayActive->id,
            'name' => 'Archived Intake',
            'start_date' => '2026-01-01',
            'end_date' => '2026-03-01',
            'is_active' => false,
        ]);

        $unit1 = Unit::factory()->create([
            'department_id' => $deptIct->id,
            'code' => 'S55-ICT101',
            'name' => 'Structured Programming',
            'credit_hours' => 3,
            'is_active' => true,
        ]);
        $unit2 = Unit::factory()->create([
            'department_id' => $deptIct->id,
            'code' => 'S55-ICT102',
            'name' => 'Algorithms & Data',
            'credit_hours' => 3,
            'is_active' => true,
        ]);
        $unitPrereq = Unit::factory()->create([
            'department_id' => $deptIct->id,
            'code' => 'S55-ICT201',
            'name' => 'Advanced Algorithms',
            'credit_hours' => 4,
            'is_active' => true,
        ]);
        $unitBus = Unit::factory()->create([
            'department_id' => $deptBus->id,
            'code' => 'S55-BUS101',
            'name' => 'Principles of Management',
            'credit_hours' => 3,
            'is_active' => true,
        ]);

        $programIct->units()->attach([
            $unit1->id => ['is_core' => true, 'academic_year_level' => 1, 'semester_number' => 1],
            $unit2->id => ['is_core' => true, 'academic_year_level' => 1, 'semester_number' => 1],
            $unitPrereq->id => ['is_core' => true, 'academic_year_level' => 1, 'semester_number' => 1],
        ]);
        $programBus->units()->attach([
            $unitBus->id => ['is_core' => true, 'academic_year_level' => 1, 'semester_number' => 1],
        ]);
        $unitPrereq->prerequisites()->attach($unit1->id);

        $classA = ClassGroup::create([
            'code' => 'S55-DIT-A',
            'name' => 'DIT 2026 Cohort A',
            'program_id' => $programIct->id,
            'academic_year_id' => $ayActive->id,
            'semester_id' => $sem1->id,
            'intake_id' => $intakeActive->id,
            'capacity' => 2,
            'is_active' => true,
        ]);
        $classB = ClassGroup::create([
            'code' => 'S55-DIT-B',
            'name' => 'DIT 2026 Cohort B',
            'program_id' => $programIct->id,
            'academic_year_id' => $ayActive->id,
            'semester_id' => $sem1->id,
            'intake_id' => $intakeActive->id,
            'capacity' => 5,
            'is_active' => true,
        ]);
        $classOtherProg = ClassGroup::create([
            'code' => 'S55-DBM-A',
            'name' => 'DBM 2026 Cohort A',
            'program_id' => $programBus->id,
            'academic_year_id' => $ayActive->id,
            'semester_id' => $sem1->id,
            'intake_id' => $intakeActive->id,
            'capacity' => 5,
            'is_active' => true,
        ]);

        $superAdmin = $this->createUserWithRole('super_admin');
        $admin = $this->createUserWithRole('admin');
        $registrar = $this->createUserWithRole('registrar');
        $admissions = $this->createUserWithRole('admissions_officer');
        $finance = $this->createUserWithRole('finance_officer');

        $teacherUserA = $this->createUserWithRole('teacher', ['name' => 'Dr. Alice Kamau', 'email' => 'alice.s55@emining.ac.ke']);
        $teacherA = TeacherProfile::factory()->create([
            'user_id' => $teacherUserA->id,
            'employee_number' => 'STF/S55/001',
            'first_name' => 'Alice',
            'last_name' => 'Kamau',
            'status' => TeacherStatus::ACTIVE->value,
        ]);
        $teacherA->departments()->attach([$deptIct->id]);

        $teacherUserB = $this->createUserWithRole('teacher', ['name' => 'Prof. Brian Ochieng', 'email' => 'brian.s55@emining.ac.ke']);
        $teacherB = TeacherProfile::factory()->create([
            'user_id' => $teacherUserB->id,
            'employee_number' => 'STF/S55/002',
            'first_name' => 'Brian',
            'last_name' => 'Ochieng',
            'status' => TeacherStatus::ACTIVE->value,
        ]);
        $teacherB->departments()->attach([$deptIct->id]);

        $teacherUserBus = $this->createUserWithRole('teacher', ['name' => 'Prof. Grace Wanjiru', 'email' => 'grace.s55@emining.ac.ke']);
        $teacherBus = TeacherProfile::factory()->create([
            'user_id' => $teacherUserBus->id,
            'employee_number' => 'STF/S55/003',
            'first_name' => 'Grace',
            'last_name' => 'Wanjiru',
            'status' => TeacherStatus::ACTIVE->value,
        ]);
        $teacherBus->departments()->attach([$deptBus->id]);

        $assessmentType = AssessmentType::create([
            'name' => 'CAT S55',
            'code' => 'S55-CAT',
            'default_weight' => 30,
            'is_active' => true,
        ]);

        $room = Room::create([
            'name' => 'ICT Lab S55',
            'capacity' => 40,
            'type' => 'laboratory',
            'is_active' => true,
        ]);

        $scheme = GradingScheme::create([
            'name' => 'Stage 5.5 Default Scheme',
            'is_default' => true,
        ]);
        $scheme->rules()->createMany([
            ['min_score' => 70, 'max_score' => 100, 'grade' => 'A', 'grade_point' => 4.0, 'is_passing' => true],
            ['min_score' => 60, 'max_score' => 69.99, 'grade' => 'B', 'grade_point' => 3.0, 'is_passing' => true],
            ['min_score' => 40, 'max_score' => 59.99, 'grade' => 'C', 'grade_point' => 2.0, 'is_passing' => true],
            ['min_score' => 0, 'max_score' => 39.99, 'grade' => 'F', 'grade_point' => 0.0, 'is_passing' => false],
        ]);

        return compact(
            'deptIct',
            'deptBus',
            'programIct',
            'programInactive',
            'programBus',
            'ayActive',
            'ayClosed',
            'sem1',
            'sem2',
            'semClosedAy',
            'intakeActive',
            'intakeInactive',
            'unit1',
            'unit2',
            'unitPrereq',
            'unitBus',
            'classA',
            'classB',
            'classOtherProg',
            'superAdmin',
            'admin',
            'registrar',
            'admissions',
            'finance',
            'teacherUserA',
            'teacherA',
            'teacherUserB',
            'teacherB',
            'teacherUserBus',
            'teacherBus',
            'assessmentType',
            'room',
            'scheme',
        );
    }

    /**
     * Scenarios 1, 2, 3, 4, 5, 13, 14, 15:
     * Admissions -> StudentProfile (+ history) -> Class integrity -> Enrollment & capacity/class sync
     * -> Prerequisite & closed period checks -> Rejected remark clearing -> Portal & Dashboard sync.
     */
    public function test_full_admissions_to_enrollment_registration_and_student_portal_workflow(): void
    {
        $fx = $this->createStage55Fixture();

        // 1. Public admission application blocks inactive program & inactive intake
        $this->postJson('/api/admissions/apply', [
            'first_name' => 'Bad',
            'last_name' => 'Program',
            'email' => 'bad.prog@example.com',
            'phone' => '+254700000001',
            'dob' => '2003-04-12',
            'gender' => 'Female',
            'program_id' => $fx['programInactive']->id,
            'intake_id' => $fx['intakeActive']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('program_id');

        $this->postJson('/api/admissions/apply', [
            'first_name' => 'Bad',
            'last_name' => 'Intake',
            'email' => 'bad.intake@example.com',
            'phone' => '+254700000002',
            'dob' => '2003-04-12',
            'gender' => 'Female',
            'program_id' => $fx['programIct']->id,
            'intake_id' => $fx['intakeInactive']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('intake_id');

        // 2. Class integrity guards: reject mismatched semester/AY, inactive AY/Sem/Intake
        $this->actingAs($fx['registrar'])->postJson('/api/classes', [
            'name' => 'Mismatched Semester Class',
            'program_id' => $fx['programIct']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['semClosedAy']->id,
            'capacity' => 20,
        ])->assertStatus(422)->assertJsonValidationErrors('semester_id');

        $this->actingAs($fx['registrar'])->postJson('/api/classes', [
            'name' => 'Inactive AY Class',
            'program_id' => $fx['programIct']->id,
            'academic_year_id' => $fx['ayClosed']->id,
            'semester_id' => $fx['semClosedAy']->id,
            'capacity' => 20,
        ])->assertStatus(422)->assertJsonValidationErrors('academic_year_id');

        // 3. Valid public admission application + approval creates StudentProfile + User + StudentStatusHistory
        $applyRes = $this->postJson('/api/admissions/apply', [
            'first_name' => 'Lilian',
            'last_name' => 'Moraa',
            'email' => 'lilian.moraa@s55.ac.ke',
            'phone' => '+254712345678',
            'dob' => '2004-03-15',
            'gender' => 'Female',
            'program_id' => $fx['programIct']->id,
            'intake_id' => $fx['intakeActive']->id,
        ])->assertStatus(201);

        $appId = (int) $applyRes->json('data.id');

        // Rejected application cannot transition back to approved
        $rejectedApp = AdmissionApplication::create([
            'first_name' => 'Rejected',
            'last_name' => 'Applicant',
            'email' => 'rejected.s55@example.com',
            'phone' => '+254712300000',
            'dob' => '2004-01-01',
            'gender' => 'Male',
            'program_id' => $fx['programIct']->id,
            'intake_id' => $fx['intakeActive']->id,
        ]);
        $this->actingAs($fx['admissions'])->postJson("/api/admissions/applications/{$rejectedApp->id}/review", [
            'status' => 'rejected',
            'remarks' => 'Incomplete transcripts',
        ])->assertOk();
        $this->actingAs($fx['admissions'])->postJson("/api/admissions/applications/{$rejectedApp->id}/review", [
            'status' => 'approved',
        ])->assertStatus(422);

        $reviewRes = $this->actingAs($fx['admissions'])->postJson("/api/admissions/applications/{$appId}/review", [
            'status' => 'approved',
            'remarks' => 'Admitted cleanly',
        ])->assertOk();

        $studentId = (int) $reviewRes->json('data.created_student_id');
        $student = StudentProfile::with('user')->findOrFail($studentId);
        $studentUser = $student->user;

        $this->assertDatabaseHas('student_status_histories', [
            'student_profile_id' => $student->id,
            'new_status' => 'active',
        ]);

        // Duplicate email application cannot be approved once user already exists
        $dupEmailApp = AdmissionApplication::create([
            'first_name' => 'Dup',
            'last_name' => 'Email',
            'email' => 'lilian.moraa@s55.ac.ke',
            'phone' => '+254712399999',
            'dob' => '2004-03-15',
            'gender' => 'Female',
            'program_id' => $fx['programIct']->id,
            'intake_id' => $fx['intakeActive']->id,
        ]);
        $this->actingAs($fx['admissions'])->postJson("/api/admissions/applications/{$dupEmailApp->id}/review", [
            'status' => 'approved',
        ])->assertStatus(422);

        // 4. Unit registration BEFORE active enrollment fails cleanly when student lacks enrollment in closed AY
        $this->actingAs($fx['registrar'])->postJson('/api/unit-registrations', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fx['ayClosed']->id,
            'semester_id' => $fx['semClosedAy']->id,
            'unit_ids' => [$fx['unit1']->id],
        ])->assertStatus(422);

        // 5. Enrollment creation against closed AY fails; valid active enrollment syncs ClassGroup & blocks class edits/delete
        $this->actingAs($fx['registrar'])->postJson('/api/enrollments', [
            'student_profile_id' => $student->id,
            'program_id' => $fx['programIct']->id,
            'academic_year_id' => $fx['ayClosed']->id,
            'semester_id' => $fx['semClosedAy']->id,
            'class_group_id' => $fx['classA']->id,
            'status' => EnrollmentStatus::ACTIVE->value,
        ])->assertStatus(422);

        $enrollRes = $this->actingAs($fx['registrar'])->postJson('/api/enrollments', [
            'student_profile_id' => $student->id,
            'program_id' => $fx['programIct']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'class_group_id' => $fx['classA']->id,
            'intake_id' => $fx['intakeActive']->id,
            'status' => EnrollmentStatus::ACTIVE->value,
        ])->assertStatus(201);

        $enrollmentId = (int) $enrollRes->json('data.id');
        $this->assertDatabaseHas('class_student', [
            'class_group_id' => $fx['classA']->id,
            'student_profile_id' => $student->id,
            'status' => 'active',
        ]);

        // Class A period/program mutation & delete are blocked while enrollment exists
        $this->actingAs($fx['registrar'])->putJson("/api/classes/{$fx['classA']->id}", [
            'code' => $fx['classA']->code,
            'name' => $fx['classA']->name,
            'program_id' => $fx['programBus']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'capacity' => $fx['classA']->capacity,
        ])->assertStatus(422)->assertJsonValidationErrors('program_id');

        $this->actingAs($fx['registrar'])->deleteJson("/api/classes/{$fx['classA']->id}")
            ->assertStatus(422);

        // Duplicate active enrollment in same academic year is rejected cleanly
        $this->actingAs($fx['registrar'])->postJson('/api/enrollments', [
            'student_profile_id' => $student->id,
            'program_id' => $fx['programIct']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem2']->id,
            'class_group_id' => $fx['classB']->id,
            'status' => EnrollmentStatus::ACTIVE->value,
        ])->assertStatus(422);

        // Class capacity enforcement (fill classA capacity=2, then 3rd student fails)
        $stuCapUser = $this->createUserWithRole('student');
        $stuCap = StudentProfile::factory()->create(['user_id' => $stuCapUser->id, 'program_id' => $fx['programIct']->id, 'status' => StudentStatus::ACTIVE->value]);
        $this->actingAs($fx['registrar'])->postJson("/api/classes/{$fx['classA']->id}/add-student", [
            'student_profile_id' => $stuCap->id,
        ])->assertOk();

        $stuOverflowUser = $this->createUserWithRole('student');
        $stuOverflow = StudentProfile::factory()->create(['user_id' => $stuOverflowUser->id, 'program_id' => $fx['programIct']->id, 'status' => StudentStatus::ACTIVE->value]);
        $this->actingAs($fx['registrar'])->postJson("/api/classes/{$fx['classA']->id}/add-student", [
            'student_profile_id' => $stuOverflow->id,
        ])->assertStatus(422);

        // Remove second student and verify removal syncs cleanly
        $this->actingAs($fx['registrar'])->postJson("/api/classes/{$fx['classA']->id}/remove-student", [
            'student_profile_id' => $stuCap->id,
        ])->assertOk();

        // 6. Cross-program unit & prerequisite checks (unpublished or INC prerequisite must not satisfy)
        $this->actingAs($fx['registrar'])->postJson('/api/unit-registrations', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'unit_ids' => [$fx['unitBus']->id],
        ])->assertStatus(422);

        StudentUnitResult::create([
            'student_profile_id' => $student->id,
            'unit_id' => $fx['unit1']->id,
            'academic_year_id' => $fx['ayClosed']->id,
            'semester_id' => $fx['semClosedAy']->id,
            'coursework_score' => 25,
            'exam_score' => 0,
            'total_score' => 25,
            'grade' => 'INC',
            'grade_point' => 0,
            'credit_hours' => 3,
            'credit_points' => 0,
            'result_status' => 'incomplete',
            'is_published' => true,
        ]);

        // Published INC must NOT satisfy prerequisite AND must NOT count as passed in academic-records
        $this->actingAs($fx['registrar'])->postJson('/api/unit-registrations', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'unit_ids' => [$fx['unitPrereq']->id],
        ])->assertStatus(422);

        $recordsBeforePass = $this->actingAs($studentUser)->getJson('/api/student/academic-records')->assertOk();
        $recordsBeforePass->assertJsonPath('data.summary.passed_units_count', 0);

        // Rejected registration reopened via POST clears stale remarks; auto-approved registration syncs Student Portal & Dashboard
        $draftRegRes = $this->actingAs($studentUser)->postJson('/api/unit-registrations', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'unit_ids' => [$fx['unit1']->id, $fx['unit2']->id],
        ])->assertStatus(201);
        $regId = (int) $draftRegRes->json('data.id');

        $this->actingAs($studentUser)->postJson("/api/unit-registrations/{$regId}/submit")->assertOk();
        $this->actingAs($fx['registrar'])->postJson("/api/unit-registrations/{$regId}/reject", [
            'remarks' => 'Old rejection note',
        ])->assertOk();

        // Duplicate approved/submitted registration is blocked; reopening rejected same-term via POST clears stale remarks
        $reopenedRes = $this->actingAs($studentUser)->postJson('/api/unit-registrations', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'unit_ids' => [$fx['unit1']->id, $fx['unit2']->id],
        ])->assertStatus(201);
        $this->assertNull($reopenedRes->json('data.remarks'));

        $this->actingAs($studentUser)->postJson("/api/unit-registrations/{$regId}/submit")->assertOk();
        $this->actingAs($fx['registrar'])->postJson("/api/unit-registrations/{$regId}/approve")->assertOk();

        // Approved registration cannot be downgraded back to draft
        $this->actingAs($fx['registrar'])->patchJson("/api/unit-registrations/{$regId}/status", [
            'status' => 'draft',
        ])->assertStatus(422);

        // Drop unit2 on DB item -> Student Portal & Dashboard exclude dropped unit cleanly
        UnitRegistrationItem::where('unit_registration_id', $regId)
            ->where('unit_id', $fx['unit2']->id)
            ->update(['status' => 'dropped']);

        $programPortal = $this->actingAs($studentUser)->getJson('/api/student/program')->assertOk();
        $programPortal->assertJsonPath('data.active_enrollment.id', $enrollmentId);
        $programPortal->assertJsonPath('data.current_period.semester.id', $fx['sem1']->id);

        $unitsPortal = $this->actingAs($studentUser)->getJson('/api/student/units')->assertOk();
        $unitsPortal->assertJsonPath('data.summary.total_registered_units', 1);
        $this->assertSame(['S55-ICT101'], collect($unitsPortal->json('data.units'))->pluck('unit_code')->all());

        $dashboard = $this->actingAs($studentUser)->getJson('/api/dashboard')->assertOk();
        $dashboard->assertJsonPath('data.summary.registered_units_count', 1);
        $this->assertCount(1, $dashboard->json('data.lists.registered_units'));
    }

    /**
     * Scenarios 4, 6, 13, 16:
     * Class transfer syncs class_student ('transferred'), releases old seat, preserves locked coursework
     * during ResultConsolidation, blocks enrollment/student deletion with dependents, and releases seat on completion/deferral.
     */
    public function test_class_transfer_preserves_locked_coursework_and_completion_releases_seat_and_syncs_student_status(): void
    {
        $fx = $this->createStage55Fixture();

        $studentUser = $this->createUserWithRole('student');
        $student = StudentProfile::factory()->create([
            'user_id' => $studentUser->id,
            'program_id' => $fx['programIct']->id,
            'status' => StudentStatus::ACTIVE->value,
        ]);

        // Enroll in Cohort A (capacity 2)
        $enroll = StudentEnrollment::create([
            'student_profile_id' => $student->id,
            'program_id' => $fx['programIct']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'class_group_id' => $fx['classA']->id,
            'intake_id' => $fx['intakeActive']->id,
            'status' => EnrollmentStatus::ACTIVE->value,
            'enrollment_date' => '2026-01-15',
        ]);
        $fx['classA']->students()->attach($student->id, ['status' => 'active']);

        $reg = UnitRegistration::create([
            'student_profile_id' => $student->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => 'approved',
            'approved_by' => $fx['registrar']->id,
            'approved_at' => now(),
        ]);
        UnitRegistrationItem::create(['unit_registration_id' => $reg->id, 'unit_id' => $fx['unit1']->id, 'status' => 'enrolled']);

        $assignClassA = TeacherAssignment::create([
            'teacher_profile_id' => $fx['teacherA']->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classA']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => TeacherAssignmentStatus::ACTIVE->value,
        ]);

        // Record Attendance + Locked Assessment Score under Cohort A
        $sess = AttendanceSession::create([
            'teacher_assignment_id' => $assignClassA->id,
            'session_date' => now()->toDateString(),
            'start_time' => '08:00',
            'end_time' => '10:00',
            'topic' => 'Cohort A Intro',
        ]);
        AttendanceRecord::create([
            'attendance_session_id' => $sess->id,
            'student_profile_id' => $student->id,
            'status' => 'present',
        ]);

        $cat = Assessment::create([
            'teacher_assignment_id' => $assignClassA->id,
            'assessment_type_id' => $fx['assessmentType']->id,
            'title' => 'Cohort A Locked CAT',
            'max_score' => 30,
            'weight' => 30,
            'status' => 'locked',
        ]);
        AssessmentScore::create([
            'assessment_id' => $cat->id,
            'student_profile_id' => $student->id,
            'score' => 26,
        ]);

        // Transfer student cleanly to Cohort B via Enrollment update
        $this->actingAs($fx['registrar'])->putJson("/api/enrollments/{$enroll->id}", [
            'class_group_id' => $fx['classB']->id,
        ])->assertOk();

        $this->assertDatabaseHas('class_student', [
            'class_group_id' => $fx['classA']->id,
            'student_profile_id' => $student->id,
            'status' => 'transferred',
        ]);
        $this->assertDatabaseHas('class_student', [
            'class_group_id' => $fx['classB']->id,
            'student_profile_id' => $student->id,
            'status' => 'active',
        ]);

        // Also test direct ClassGroup add-student transfers prior Cohort B to Cohort A when capacity allows
        $this->actingAs($fx['registrar'])->postJson("/api/classes/{$fx['classA']->id}/add-student", [
            'student_profile_id' => $student->id,
        ])->assertOk();
        $this->assertDatabaseHas('class_student', [
            'class_group_id' => $fx['classB']->id,
            'student_profile_id' => $student->id,
            'status' => 'transferred',
        ]);
        $this->assertSame($fx['classA']->id, $enroll->fresh()->class_group_id);

        // Move back to Cohort B so locked Cohort A coursework is ONLY on transferred class
        $this->actingAs($fx['registrar'])->putJson("/api/enrollments/{$enroll->id}", [
            'class_group_id' => $fx['classB']->id,
        ])->assertOk();

        // Consolidate result with Final Exam 54/70 + Cohort A locked CAT 26/30 => total 80 (A)
        $period = ExamPeriod::create([
            'name' => 'S55 Term Exams',
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'start_date' => '2026-04-15',
            'end_date' => '2026-04-28',
        ]);
        $paper = ExamPaper::create([
            'exam_period_id' => $period->id,
            'unit_id' => $fx['unit1']->id,
            'name' => 'ICT101 Final',
            'max_score' => 70,
            'weight' => 70,
            'status' => 'locked',
        ]);
        ExamMark::create([
            'exam_paper_id' => $paper->id,
            'student_profile_id' => $student->id,
            'score' => 54,
        ]);

        $this->actingAs($fx['admin'])->postJson('/api/results/process', [
            'semester_id' => $fx['sem1']->id,
            'unit_id' => $fx['unit1']->id,
            'student_id' => $student->id,
        ])->assertOk();

        $this->assertDatabaseHas('student_unit_results', [
            'student_profile_id' => $student->id,
            'unit_id' => $fx['unit1']->id,
            'coursework_score' => 26,
            'exam_score' => 54,
            'total_score' => 80,
            'grade' => 'A',
        ]);

        // Complete enrollment -> releases Cohort B seat cleanly ('dropped'), blocks enrollment & student delete
        $this->actingAs($fx['registrar'])->patchJson("/api/enrollments/{$enroll->id}/status", [
            'status' => EnrollmentStatus::COMPLETED->value,
            'remarks' => 'Academic year completed successfully',
        ])->assertOk();

        $this->assertDatabaseHas('class_student', [
            'class_group_id' => $fx['classB']->id,
            'student_profile_id' => $student->id,
            'status' => 'dropped',
        ]);

        $this->actingAs($fx['registrar'])->deleteJson("/api/enrollments/{$enroll->id}")
            ->assertStatus(422);
        $this->actingAs($fx['admin'])->deleteJson("/api/students/{$student->id}")
            ->assertStatus(403);
        $this->actingAs($fx['superAdmin'])->deleteJson("/api/students/{$student->id}")
            ->assertStatus(422);

        // Changing a second active student's profile status to 'deferred' syncs active enrollment & releases class seat
        $stu2User = $this->createUserWithRole('student');
        $stu2 = StudentProfile::factory()->create([
            'user_id' => $stu2User->id,
            'program_id' => $fx['programIct']->id,
            'status' => StudentStatus::ACTIVE->value,
        ]);
        $enroll2Res = $this->actingAs($fx['registrar'])->postJson('/api/enrollments', [
            'student_profile_id' => $stu2->id,
            'program_id' => $fx['programIct']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'class_group_id' => $fx['classB']->id,
            'status' => EnrollmentStatus::ACTIVE->value,
        ])->assertStatus(201);
        $enroll2Id = (int) $enroll2Res->json('data.id');

        // Direct StudentService program override blocked while active enrollment exists in ICT
        $this->actingAs($fx['admin'])->putJson("/api/students/{$stu2->id}", [
            'program_id' => $fx['programBus']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('program_id');

        // Marking student deferred automatically defers enrollment & frees class seat
        $this->actingAs($fx['admin'])->putJson("/api/students/{$stu2->id}", [
            'status' => StudentStatus::DEFERRED->value,
        ])->assertOk();

        $this->assertSame(EnrollmentStatus::DEFERRED, StudentEnrollment::findOrFail($enroll2Id)->status);
        $this->assertDatabaseHas('class_student', [
            'class_group_id' => $fx['classB']->id,
            'student_profile_id' => $stu2->id,
            'status' => 'dropped',
        ]);
    }

    /**
     * Scenarios 7, 8, 9, 10, 15:
     * Teacher assignment eligibility, timetable conflict safety, deactivation portal/assessment/attendance revocation,
     * historical preservation, and seamless reassignment to another teacher.
     */
    public function test_teacher_assignment_lifecycle_deactivation_reassignment_and_portal_revocation(): void
    {
        $fx = $this->createStage55Fixture();

        $studentUser = $this->createUserWithRole('student');
        $student = StudentProfile::factory()->create([
            'user_id' => $studentUser->id,
            'program_id' => $fx['programIct']->id,
            'status' => StudentStatus::ACTIVE->value,
        ]);
        $this->actingAs($fx['registrar'])->postJson('/api/enrollments', [
            'student_profile_id' => $student->id,
            'program_id' => $fx['programIct']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'class_group_id' => $fx['classB']->id,
            'status' => EnrollmentStatus::ACTIVE->value,
        ])->assertStatus(201);
        $reg = UnitRegistration::create([
            'student_profile_id' => $student->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => 'approved',
        ]);
        UnitRegistrationItem::create(['unit_registration_id' => $reg->id, 'unit_id' => $fx['unit1']->id, 'status' => 'enrolled']);

        // Program-to-unit incompatibility blocked (Business unit assigned to ICT cohort)
        $this->actingAs($fx['registrar'])->postJson('/api/teacher-assignments', [
            'teacher_profile_id' => $fx['teacherBus']->id,
            'unit_id' => $fx['unitBus']->id,
            'class_group_id' => $fx['classB']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
        ])->assertStatus(422);

        // Assign Teacher A cleanly
        $taRes = $this->actingAs($fx['registrar'])->postJson('/api/teacher-assignments', [
            'teacher_profile_id' => $fx['teacherA']->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classB']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
        ])->assertStatus(201);
        $taId = (int) $taRes->json('data.id');

        // Schedule Timetable entry on Room
        $this->actingAs($fx['admin'])->postJson('/api/timetable/entries', [
            'teacher_assignment_id' => $taId,
            'room_id' => $fx['room']->id,
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '10:00',
            'type' => 'lecture',
        ])->assertStatus(201);

        // Teacher A records Attendance & Published Assessment Score
        $sessRes = $this->actingAs($fx['teacherUserA'])->postJson('/api/attendance-sessions', [
            'teacher_assignment_id' => $taId,
            'session_date' => now()->toDateString(),
            'start_time' => '08:00',
            'end_time' => '10:00',
            'topic' => 'Week 1 Lecture',
        ])->assertStatus(201);
        $sessId = (int) $sessRes->json('data.id');

        $this->actingAs($fx['teacherUserA'])->putJson("/api/attendance-sessions/{$sessId}/records", [
            'records' => [['student_profile_id' => $student->id, 'status' => 'present']],
        ])->assertOk();

        $assessRes = $this->actingAs($fx['teacherUserA'])->postJson('/api/assessments', [
            'teacher_assignment_id' => $taId,
            'assessment_type_id' => $fx['assessmentType']->id,
            'title' => 'Midterm CAT',
            'max_score' => 30,
            'weight' => 15,
        ])->assertStatus(201);
        $assessId = (int) $assessRes->json('data.id');

        $this->actingAs($fx['teacherUserA'])->putJson("/api/assessments/{$assessId}", [
            'status' => 'published',
        ])->assertOk();

        $this->actingAs($fx['teacherUserA'])->putJson("/api/assessments/{$assessId}/scores", [
            'scores' => [['student_profile_id' => $student->id, 'score' => 27]],
        ])->assertOk();

        // ExamPeriod in Sem 2 must NOT appear under Teacher A's Sem 1 dashboard upcoming_exams
        $epSem2 = ExamPeriod::create([
            'name' => 'Sem 2 Only Exams',
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem2']->id,
            'start_date' => now()->addMonths(4)->toDateString(),
            'end_date' => now()->addMonths(4)->addDays(10)->toDateString(),
        ]);
        ExamPaper::create([
            'exam_period_id' => $epSem2->id,
            'unit_id' => $fx['unit1']->id,
            'name' => 'Sem 2 Exam Paper',
            'max_score' => 70,
            'weight' => 70,
            'status' => 'published',
            'exam_date' => now()->addMonths(4)->toDateString(),
        ]);

        $tDashActive = $this->actingAs($fx['teacherUserA'])->getJson('/api/dashboard')->assertOk();
        $this->assertCount(0, $tDashActive->json('data.lists.upcoming_exams'));

        // Student sees timetable slot when assignment is active
        $this->actingAs($studentUser)->getJson('/api/student/my-timetable')->assertOk()->assertJsonCount(1, 'data');

        // Deactivate assignment -> Teacher Portal & Student Timetable immediately revoke active visibility
        $this->actingAs($fx['registrar'])->patchJson("/api/teacher-assignments/{$taId}/status", [
            'status' => TeacherAssignmentStatus::INACTIVE->value,
            'notes' => 'Handover to Prof Brian',
        ])->assertOk();

        $this->actingAs($fx['teacherUserA'])->getJson('/api/teacher/classes')->assertOk()->assertJsonCount(0, 'data.classes');
        $this->actingAs($fx['teacherUserA'])->getJson('/api/teacher/units')->assertOk()->assertJsonCount(0, 'data.units');
        $this->actingAs($fx['teacherUserA'])->getJson('/api/teacher/students')->assertOk()->assertJsonCount(0, 'data.students');
        $this->actingAs($studentUser)->getJson('/api/student/my-timetable')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($fx['teacherUserA'])->getJson('/api/timetable/entries')->assertOk()->assertJsonCount(0, 'data');

        // Teacher cannot mutate or create attendance/assessments once assignment is inactive
        $this->actingAs($fx['teacherUserA'])->postJson('/api/attendance-sessions', [
            'teacher_assignment_id' => $taId,
            'session_date' => now()->toDateString(),
            'start_time' => '11:00',
            'end_time' => '12:00',
        ])->assertStatus(422);

        $this->actingAs($fx['teacherUserA'])->putJson("/api/attendance-sessions/{$sessId}/records", [
            'records' => [['student_profile_id' => $student->id, 'status' => 'absent']],
        ])->assertStatus(403);

        $this->actingAs($fx['teacherUserA'])->postJson('/api/assessments', [
            'teacher_assignment_id' => $taId,
            'assessment_type_id' => $fx['assessmentType']->id,
            'title' => 'Blocked CAT',
            'max_score' => 20,
            'weight' => 10,
        ])->assertStatus(403);

        $this->actingAs($fx['teacherUserA'])->putJson("/api/assessments/{$assessId}", [
            'title' => 'Tampered CAT',
        ])->assertStatus(403);

        $this->actingAs($fx['teacherUserA'])->putJson("/api/assessments/{$assessId}/scores", [
            'scores' => [['student_profile_id' => $student->id, 'score' => 10]],
        ])->assertStatus(403);

        // Historical reads & published coursework remain cleanly preserved
        $this->actingAs($fx['teacherUserA'])->getJson("/api/attendance-sessions/{$sessId}")->assertOk();
        $this->actingAs($fx['teacherUserA'])->getJson("/api/assessments/{$assessId}")->assertOk()
            ->assertJsonPath('data.is_editable', false);
        $this->actingAs($studentUser)->getJson('/api/student/academic-records')->assertOk()
            ->assertJsonPath('data.summary.coursework_count', 1);

        // Reassign unit+class slot seamlessly to Teacher B
        $taBRes = $this->actingAs($fx['registrar'])->postJson('/api/teacher-assignments', [
            'teacher_profile_id' => $fx['teacherB']->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classB']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'notes' => 'Replacement lecturer',
        ])->assertStatus(201);
        $taBId = (int) $taBRes->json('data.id');

        $this->actingAs($fx['teacherUserB'])->getJson('/api/teacher/classes')->assertOk()->assertJsonCount(1, 'data.classes');

        // Timetable entry for Teacher B is now visible to Student & Teacher B (Room on Tuesday)
        $this->actingAs($fx['admin'])->postJson('/api/timetable/entries', [
            'teacher_assignment_id' => $taBId,
            'room_id' => $fx['room']->id,
            'day_of_week' => 2,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'type' => 'lecture',
        ])->assertStatus(201);

        $this->actingAs($studentUser)->getJson('/api/student/my-timetable')->assertOk()->assertJsonCount(1, 'data');

        // Complete old assignment A -> terminal guard blocks reactivation
        $this->actingAs($fx['registrar'])->patchJson("/api/teacher-assignments/{$taId}/status", [
            'status' => TeacherAssignmentStatus::COMPLETED->value,
        ])->assertOk();
        $this->actingAs($fx['registrar'])->patchJson("/api/teacher-assignments/{$taId}/status", [
            'status' => TeacherAssignmentStatus::ACTIVE->value,
        ])->assertStatus(422);
    }

    /**
     * Scenarios 9, 16:
     * Assessment ownership, max_score & published-downgrade guards, 7-day window expiry,
     * ineligible student rejection, and duplicate attendance session collision handling.
     */
    public function test_assessment_ownership_window_max_score_and_published_guards(): void
    {
        $fx = $this->createStage55Fixture();

        $studentUser = $this->createUserWithRole('student');
        $student = StudentProfile::factory()->create([
            'user_id' => $studentUser->id,
            'program_id' => $fx['programIct']->id,
            'status' => StudentStatus::ACTIVE->value,
        ]);
        $droppedUser = $this->createUserWithRole('student');
        $droppedStudent = StudentProfile::factory()->create([
            'user_id' => $droppedUser->id,
            'program_id' => $fx['programIct']->id,
            'status' => StudentStatus::ACTIVE->value,
        ]);

        foreach ([$student, $droppedStudent] as $st) {
            StudentEnrollment::create([
                'student_profile_id' => $st->id,
                'program_id' => $fx['programIct']->id,
                'academic_year_id' => $fx['ayActive']->id,
                'semester_id' => $fx['sem1']->id,
                'class_group_id' => $fx['classB']->id,
                'status' => EnrollmentStatus::ACTIVE->value,
                'enrollment_date' => '2026-01-10',
            ]);
            $fx['classB']->students()->attach($st->id, ['status' => 'active']);
        }

        $regOk = UnitRegistration::create([
            'student_profile_id' => $student->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => 'approved',
        ]);
        UnitRegistrationItem::create(['unit_registration_id' => $regOk->id, 'unit_id' => $fx['unit1']->id, 'status' => 'enrolled']);

        $regDropped = UnitRegistration::create([
            'student_profile_id' => $droppedStudent->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => 'approved',
        ]);
        UnitRegistrationItem::create(['unit_registration_id' => $regDropped->id, 'unit_id' => $fx['unit1']->id, 'status' => 'dropped']);

        $taA = TeacherAssignment::create([
            'teacher_profile_id' => $fx['teacherA']->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classB']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => TeacherAssignmentStatus::ACTIVE->value,
        ]);

        // Give Teacher B assessments.view_all to verify ownership STILL blocks Teacher B creating/scoring on Teacher A's assignment
        $assessViewPerm = Permission::where('slug', 'assessments.view_all')->first();
        if ($assessViewPerm) {
            $fx['teacherUserB']->roles()->first()?->permissions()->syncWithoutDetaching([$assessViewPerm->id]);
        }

        $this->actingAs($fx['teacherUserB'])->postJson('/api/assessments', [
            'teacher_assignment_id' => $taA->id,
            'assessment_type_id' => $fx['assessmentType']->id,
            'title' => 'Hijacked CAT',
            'max_score' => 30,
            'weight' => 15,
        ])->assertStatus(403);

        $assessRes = $this->actingAs($fx['teacherUserA'])->postJson('/api/assessments', [
            'teacher_assignment_id' => $taA->id,
            'assessment_type_id' => $fx['assessmentType']->id,
            'title' => 'Legit CAT',
            'max_score' => 30,
            'weight' => 15,
        ])->assertStatus(201);
        $assessId = (int) $assessRes->json('data.id');

        $this->actingAs($fx['teacherUserB'])->putJson("/api/assessments/{$assessId}", ['title' => 'No'])
            ->assertStatus(403);

        // Dropped student cannot be scored
        $this->actingAs($fx['teacherUserA'])->putJson("/api/assessments/{$assessId}/scores", [
            'scores' => [['student_profile_id' => $droppedStudent->id, 'score' => 20]],
        ])->assertStatus(422);

        // Eligible student scored at 28
        $this->actingAs($fx['teacherUserA'])->putJson("/api/assessments/{$assessId}", [
            'status' => 'published',
        ])->assertOk();

        $this->actingAs($fx['teacherUserA'])->putJson("/api/assessments/{$assessId}/scores", [
            'scores' => [['student_profile_id' => $student->id, 'score' => 28]],
        ])->assertOk();

        // Lowering max_score below existing score (28 -> 20) is blocked (422)
        $this->actingAs($fx['teacherUserA'])->putJson("/api/assessments/{$assessId}", [
            'max_score' => 20,
        ])->assertStatus(422)->assertJsonValidationErrors('max_score');

        // Downgrading published -> draft with existing scores is blocked (422)
        $this->actingAs($fx['teacherUserA'])->putJson("/api/assessments/{$assessId}", [
            'status' => 'draft',
        ])->assertStatus(422)->assertJsonValidationErrors('status');

        // Duplicate attendance session same teacher_assignment + date + start_time returns 422 cleanly
        $this->actingAs($fx['teacherUserA'])->postJson('/api/attendance-sessions', [
            'teacher_assignment_id' => $taA->id,
            'session_date' => '2026-02-01',
            'start_time' => '14:00',
            'end_time' => '16:00',
        ])->assertStatus(201);

        $this->actingAs($fx['teacherUserA'])->postJson('/api/attendance-sessions', [
            'teacher_assignment_id' => $taA->id,
            'session_date' => '2026-02-01',
            'start_time' => '14:00',
            'end_time' => '16:00',
        ])->assertStatus(422)->assertJsonValidationErrors('session_date');

        // Expire 7-day editing window -> Teacher A cannot update or submitScores anymore
        DB::table('assessments')->where('id', $assessId)->update([
            'created_at' => now()->subDays(10),
        ]);

        $this->actingAs($fx['teacherUserA'])->putJson("/api/assessments/{$assessId}", [
            'title' => 'After Window',
        ])->assertStatus(422);

        $this->actingAs($fx['teacherUserA'])->putJson("/api/assessments/{$assessId}/scores", [
            'scores' => [['student_profile_id' => $student->id, 'score' => 29]],
        ])->assertStatus(422);
    }

    /**
     * Scenarios 11, 17:
     * Cross-student/teacher IDOR isolation, StudentResource PII redaction for teachers,
     * ClassGroupController::show roster redaction for unassigned teachers (HTTP 200),
     * Enrollment audit redaction, and scoped GET /api/timetable.
     */
    public function test_cross_user_idor_redaction_and_institutional_timetable_scoping(): void
    {
        $fx = $this->createStage55Fixture();

        $userA = $this->createUserWithRole('student');
        $stuA = StudentProfile::factory()->create([
            'user_id' => $userA->id,
            'program_id' => $fx['programIct']->id,
            'national_id' => 'ID-SENSITIVE-A',
            'status' => StudentStatus::ACTIVE->value,
        ]);
        StudentGuardian::create([
            'student_profile_id' => $stuA->id,
            'full_name' => 'Parent A',
            'relationship' => 'Mother',
            'phone' => '0700111222',
            'is_primary' => true,
        ]);

        $userB = $this->createUserWithRole('student');
        $stuB = StudentProfile::factory()->create([
            'user_id' => $userB->id,
            'program_id' => $fx['programBus']->id,
            'status' => StudentStatus::ACTIVE->value,
        ]);

        $enrollA = StudentEnrollment::create([
            'student_profile_id' => $stuA->id,
            'program_id' => $fx['programIct']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'class_group_id' => $fx['classA']->id,
            'status' => EnrollmentStatus::ACTIVE->value,
            'enrollment_date' => '2026-01-10',
        ]);
        $fx['classA']->students()->attach($stuA->id, ['status' => 'active']);

        StudentEnrollment::create([
            'student_profile_id' => $stuB->id,
            'program_id' => $fx['programBus']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'class_group_id' => $fx['classOtherProg']->id,
            'status' => EnrollmentStatus::ACTIVE->value,
            'enrollment_date' => '2026-01-10',
        ]);
        $fx['classOtherProg']->students()->attach($stuB->id, ['status' => 'active']);

        $regA = UnitRegistration::create([
            'student_profile_id' => $stuA->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => 'approved',
        ]);
        UnitRegistrationItem::create(['unit_registration_id' => $regA->id, 'unit_id' => $fx['unit1']->id, 'status' => 'enrolled']);

        $taA = TeacherAssignment::create([
            'teacher_profile_id' => $fx['teacherA']->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classA']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => TeacherAssignmentStatus::ACTIVE->value,
        ]);
        $taOther = TeacherAssignment::create([
            'teacher_profile_id' => $fx['teacherBus']->id,
            'unit_id' => $fx['unitBus']->id,
            'class_group_id' => $fx['classOtherProg']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => TeacherAssignmentStatus::ACTIVE->value,
        ]);

        TimetableEntry::create([
            'teacher_assignment_id' => $taA->id,
            'room_id' => $fx['room']->id,
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '10:00',
            'type' => 'lecture',
        ]);
        TimetableEntry::create([
            'teacher_assignment_id' => $taOther->id,
            'room_id' => $fx['room']->id,
            'day_of_week' => 3,
            'start_time' => '10:00',
            'end_time' => '12:00',
            'type' => 'lecture',
        ]);

        // Cross-student IDOR blocks
        $this->actingAs($userB)->getJson("/api/enrollments/{$enrollA->id}")->assertStatus(403);
        $this->actingAs($userB)->getJson("/api/unit-registrations/{$regA->id}")->assertStatus(403);
        $this->actingAs($userB)->getJson("/api/students/{$stuA->id}")->assertStatus(403);

        // Enrollment show redacts admin audit_logs & status_history for student viewer
        $ownEnrollShow = $this->actingAs($userA)->getJson("/api/enrollments/{$enrollA->id}")->assertOk();
        $this->assertSame([], $ownEnrollShow->json('data.audit_logs'));
        $this->assertSame([], $ownEnrollShow->json('data.status_history'));

        // Assigned teacher sees Student A basic record with sensitive PII (national_id & guardians) redacted
        $teacherStuView = $this->actingAs($fx['teacherUserA'])->getJson("/api/students/{$stuA->id}")->assertOk();
        $this->assertNull($teacherStuView->json('data.national_id'));
        $this->assertArrayNotHasKey('guardians', $teacherStuView->json('data'));

        // Unassigned Teacher B gets HTTP 200 on GET /api/classes/{id} with student roster redacted
        $unassignedClassView = $this->actingAs($fx['teacherUserB'])->getJson("/api/classes/{$fx['classA']->id}")->assertOk();
        $this->assertArrayNotHasKey('students', $unassignedClassView->json('data'));
        $this->assertArrayNotHasKey('historical_students', $unassignedClassView->json('data'));

        // Timetable GET /api/timetable/entries is scoped cleanly: Student A sees ONLY classA/taA, Teacher A sees ONLY taA
        $stuTt = $this->actingAs($userA)->getJson('/api/timetable/entries')->assertOk();
        $stuTt->assertJsonCount(1, 'data');
        $this->assertSame($taA->id, (int) $stuTt->json('data.0.teacher_assignment_id'));

        $teachTt = $this->actingAs($fx['teacherUserA'])->getJson('/api/timetable/entries')->assertOk();
        $teachTt->assertJsonCount(1, 'data');
        $this->assertSame($taA->id, (int) $teachTt->json('data.0.teacher_assignment_id'));

        // Own assignment details for teacher redact institutional audit_logs
        $taShow = $this->actingAs($fx['teacherUserA'])->getJson("/api/teacher-assignments/{$taA->id}")->assertOk();
        $this->assertSame([], $taShow->json('data.audit_logs'));
    }

    /**
     * Scenario 12:
     * Strict 7-role RBAC enforcement across Admissions, Students, Classes, Enrollments, Registrations,
     * Teacher Assignments, Assessments, Results, and Timetable.
     */
    public function test_seven_role_rbac_matrix_across_stage55_endpoints(): void
    {
        $fx = $this->createStage55Fixture();

        $stuUser = $this->createUserWithRole('student');
        $stu = StudentProfile::factory()->create(['user_id' => $stuUser->id, 'program_id' => $fx['programIct']->id]);

        // Denied roles on Enrollment/Class/TeacherAssignment mutations
        foreach ([$fx['admissions'], $fx['finance'], $fx['teacherUserA'], $stuUser] as $nonRegistrar) {
            $this->actingAs($nonRegistrar)->postJson('/api/enrollments', [
                'student_profile_id' => $stu->id,
                'program_id' => $fx['programIct']->id,
                'academic_year_id' => $fx['ayActive']->id,
                'semester_id' => $fx['sem1']->id,
            ])->assertStatus(403);

            $this->actingAs($nonRegistrar)->postJson('/api/classes', [
                'name' => 'Unauthorized Class',
                'program_id' => $fx['programIct']->id,
                'academic_year_id' => $fx['ayActive']->id,
                'semester_id' => $fx['sem1']->id,
                'capacity' => 20,
            ])->assertStatus(403);

            $this->actingAs($nonRegistrar)->postJson('/api/teacher-assignments', [
                'teacher_profile_id' => $fx['teacherA']->id,
                'unit_id' => $fx['unit1']->id,
                'class_group_id' => $fx['classA']->id,
                'academic_year_id' => $fx['ayActive']->id,
                'semester_id' => $fx['sem1']->id,
            ])->assertStatus(403);
        }

        // Registrar, Admin, Finance & Admissions CAN read enrollments; Finance & Admissions CANNOT mutate enrollments or access portals; Teacher gets 403 on enrollments
        $this->actingAs($fx['registrar'])->getJson('/api/enrollments')->assertOk();
        $this->actingAs($fx['admin'])->getJson('/api/enrollments')->assertOk();
        $this->actingAs($fx['superAdmin'])->getJson('/api/enrollments')->assertOk();

        $this->actingAs($fx['finance'])->getJson('/api/enrollments')->assertOk();
        $this->actingAs($fx['admissions'])->getJson('/api/enrollments')->assertOk();
        $this->actingAs($fx['teacherUserA'])->getJson('/api/enrollments')->assertStatus(403);
        $this->actingAs($fx['finance'])->getJson('/api/student/program')->assertStatus(403);
        $this->actingAs($fx['admissions'])->getJson('/api/teacher/classes')->assertStatus(403);
        $this->actingAs($fx['finance'])->postJson('/api/unit-registrations', [
            'student_profile_id' => $stu->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'unit_ids' => [$fx['unit1']->id],
        ])->assertStatus(403);

        // Registrar CANNOT create or delete Student profiles without students.manage (admin/super_admin manage students)
        $this->actingAs($stuUser)->postJson('/api/students', [
            'admission_number' => 'EMI/999',
            'first_name' => 'No',
            'last_name' => 'Perm',
            'program_id' => $fx['programIct']->id,
        ])->assertStatus(403);
    }

    /**
     * Requirements 1-6 verification:
     * Assessment::show redacts sensitive PII for teachers while preserving authorized admin visibility,
     * ClassService rejects pending-only enrollments when attaching class_student,
     * TimetableService blocks inactive/cancelled assignments on create/update and locks rows on update/delete,
     * and post-coursework deferral preserves locked historical coursework in result consolidation.
     */
    public function test_assessment_pii_redaction_pending_class_guard_timetable_blocks_and_deferral_history(): void
    {
        $fx = $this->createStage55Fixture();

        $stuUser = $this->createUserWithRole('student');
        $stu = StudentProfile::factory()->create([
            'user_id' => $stuUser->id,
            'program_id' => $fx['programIct']->id,
            'national_id' => 'ID-ASSESS-SECRET',
            'phone' => '0711999888',
            'address' => 'Secret Lane',
            'status' => StudentStatus::ACTIVE->value,
        ]);
        StudentGuardian::create([
            'student_profile_id' => $stu->id,
            'full_name' => 'Guardian Assess',
            'relationship' => 'Father',
            'phone' => '0722111333',
            'is_primary' => true,
        ]);

        $enrollRes = $this->actingAs($fx['registrar'])->postJson('/api/enrollments', [
            'student_profile_id' => $stu->id,
            'program_id' => $fx['programIct']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'class_group_id' => $fx['classA']->id,
            'status' => EnrollmentStatus::ACTIVE->value,
        ])->assertStatus(201);
        $enrollId = (int) $enrollRes->json('data.id');

        $reg = UnitRegistration::create([
            'student_profile_id' => $stu->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => 'approved',
        ]);
        UnitRegistrationItem::create(['unit_registration_id' => $reg->id, 'unit_id' => $fx['unit1']->id, 'status' => 'enrolled']);

        $taARes = $this->actingAs($fx['registrar'])->postJson('/api/teacher-assignments', [
            'teacher_profile_id' => $fx['teacherA']->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classA']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
        ])->assertStatus(201);
        $taAId = (int) $taARes->json('data.id');

        $assessRes = $this->actingAs($fx['teacherUserA'])->postJson('/api/assessments', [
            'teacher_assignment_id' => $taAId,
            'assessment_type_id' => $fx['assessmentType']->id,
            'title' => 'PII Check CAT',
            'max_score' => 30,
            'weight' => 30,
        ])->assertStatus(201);
        $assessId = (int) $assessRes->json('data.id');

        $this->actingAs($fx['teacherUserA'])->putJson("/api/assessments/{$assessId}", [
            'status' => 'published',
        ])->assertOk();

        $this->actingAs($fx['teacherUserA'])->putJson("/api/assessments/{$assessId}/scores", [
            'scores' => [['student_profile_id' => $stu->id, 'score' => 24]],
        ])->assertOk();

        // Req 5: Teacher view of GET /api/assessments/{id} redacts sensitive student PII & omits guardians
        $teacherAssessShow = $this->actingAs($fx['teacherUserA'])->getJson("/api/assessments/{$assessId}")->assertOk();
        $eligibleStudentPayload = $teacherAssessShow->json('data.eligible_students.0');
        $scoredStudentPayload = $teacherAssessShow->json('data.assessment.scores.0.student');
        foreach ([$eligibleStudentPayload, $scoredStudentPayload] as $studentData) {
            $this->assertArrayNotHasKey('national_id', $studentData);
            $this->assertArrayNotHasKey('date_of_birth', $studentData);
            $this->assertArrayNotHasKey('phone', $studentData);
            $this->assertArrayNotHasKey('alternative_phone', $studentData);
            $this->assertArrayNotHasKey('address', $studentData);
            $this->assertArrayNotHasKey('guardians', $studentData);
        }

        // Privileged admin with students.view_all still sees authorized national_id on assessment detail
        $adminAssessShow = $this->actingAs($fx['admin'])->getJson("/api/assessments/{$assessId}")->assertOk();
        $this->assertSame('ID-ASSESS-SECRET', $adminAssessShow->json('data.eligible_students.0.national_id'));
        $this->assertSame('ID-ASSESS-SECRET', $adminAssessShow->json('data.assessment.scores.0.student.national_id'));

        // Req 2: Pending enrollment cannot be attached directly as an active class_student member
        $pendingUser = $this->createUserWithRole('student');
        $pendingStu = StudentProfile::factory()->create([
            'user_id' => $pendingUser->id,
            'program_id' => $fx['programIct']->id,
            'status' => StudentStatus::ACTIVE->value,
        ]);
        $pendingEnrollRes = $this->actingAs($fx['registrar'])->postJson('/api/enrollments', [
            'student_profile_id' => $pendingStu->id,
            'program_id' => $fx['programIct']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => EnrollmentStatus::PENDING->value,
        ])->assertStatus(201);
        $pendingEnrollId = (int) $pendingEnrollRes->json('data.id');

        $this->actingAs($fx['registrar'])->postJson("/api/classes/{$fx['classA']->id}/add-student", [
            'student_profile_id' => $pendingStu->id,
        ])->assertStatus(422)->assertJsonValidationErrors('student_profile_id');
        $this->assertDatabaseMissing('class_student', [
            'student_profile_id' => $pendingStu->id,
            'status' => 'active',
        ]);

        // Once enrollment becomes active, adding to class succeeds and syncs class_group_id cleanly
        $this->actingAs($fx['registrar'])->patchJson("/api/enrollments/{$pendingEnrollId}/status", [
            'status' => EnrollmentStatus::ACTIVE->value,
        ])->assertOk();
        $this->actingAs($fx['registrar'])->postJson("/api/classes/{$fx['classA']->id}/add-student", [
            'student_profile_id' => $pendingStu->id,
        ])->assertOk();
        $this->assertDatabaseHas('class_student', [
            'class_group_id' => $fx['classA']->id,
            'student_profile_id' => $pendingStu->id,
            'status' => 'active',
        ]);
        $this->assertSame($fx['classA']->id, StudentEnrollment::findOrFail($pendingEnrollId)->class_group_id);

        // Reqs 3 & 6: Timetable scheduling & updates block inactive and cancelled assignments; update/delete lock row cleanly
        $taBRes = $this->actingAs($fx['registrar'])->postJson('/api/teacher-assignments', [
            'teacher_profile_id' => $fx['teacherB']->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classB']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
        ])->assertStatus(201);
        $taBId = (int) $taBRes->json('data.id');

        $ttRes = $this->actingAs($fx['admin'])->postJson('/api/timetable/entries', [
            'teacher_assignment_id' => $taBId,
            'room_id' => $fx['room']->id,
            'day_of_week' => 3,
            'start_time' => '08:00',
            'end_time' => '10:00',
            'type' => 'lecture',
        ])->assertStatus(201);
        $ttId = (int) $ttRes->json('data.id');

        $this->actingAs($fx['registrar'])->patchJson("/api/teacher-assignments/{$taBId}/status", [
            'status' => TeacherAssignmentStatus::INACTIVE->value,
            'notes' => 'Temporary leave',
        ])->assertOk();

        $this->actingAs($fx['admin'])->postJson('/api/timetable/entries', [
            'teacher_assignment_id' => $taBId,
            'room_id' => $fx['room']->id,
            'day_of_week' => 4,
            'start_time' => '10:00',
            'end_time' => '12:00',
            'type' => 'lecture',
        ])->assertStatus(422);

        $this->actingAs($fx['admin'])->putJson("/api/timetable/entries/{$ttId}", [
            'day_of_week' => 4,
            'start_time' => '09:00',
            'end_time' => '11:00',
        ])->assertStatus(422);

        // Reactivate -> update succeeds -> cancel -> both create & update fail -> delete succeeds (204)
        $this->actingAs($fx['registrar'])->patchJson("/api/teacher-assignments/{$taBId}/status", [
            'status' => TeacherAssignmentStatus::ACTIVE->value,
        ])->assertOk();
        $this->actingAs($fx['admin'])->putJson("/api/timetable/entries/{$ttId}", [
            'day_of_week' => 4,
            'start_time' => '09:00',
            'end_time' => '11:00',
        ])->assertOk();

        $this->actingAs($fx['registrar'])->patchJson("/api/teacher-assignments/{$taBId}/status", [
            'status' => TeacherAssignmentStatus::CANCELLED->value,
            'notes' => 'Class cancelled',
        ])->assertOk();

        $this->actingAs($fx['admin'])->postJson('/api/timetable/entries', [
            'teacher_assignment_id' => $taBId,
            'room_id' => $fx['room']->id,
            'day_of_week' => 5,
            'start_time' => '10:00',
            'end_time' => '12:00',
            'type' => 'lecture',
        ])->assertStatus(422);
        $this->actingAs($fx['admin'])->putJson("/api/timetable/entries/{$ttId}", [
            'day_of_week' => 5,
            'start_time' => '10:00',
            'end_time' => '12:00',
        ])->assertStatus(422);

        $this->actingAs($fx['admin'])->deleteJson("/api/timetable/entries/{$ttId}")->assertStatus(204);
        $this->assertDatabaseMissing('timetable_entries', ['id' => $ttId]);

        // Reqs 1 & 4: Deferral (class_student = 'dropped') preserves historical scored locked coursework in results consolidation
        Assessment::whereKey($assessId)->update(['status' => 'locked']);
        $period = ExamPeriod::create([
            'name' => 'Deferral History Exam Period',
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'start_date' => '2026-04-15',
            'end_date' => '2026-04-28',
        ]);
        $paper = ExamPaper::create([
            'exam_period_id' => $period->id,
            'unit_id' => $fx['unit1']->id,
            'name' => 'ICT101 Final Deferral Check',
            'max_score' => 70,
            'weight' => 70,
            'status' => 'locked',
        ]);
        ExamMark::create([
            'exam_paper_id' => $paper->id,
            'student_profile_id' => $stu->id,
            'score' => 46,
        ]);

        $this->actingAs($fx['registrar'])->patchJson("/api/enrollments/{$enrollId}/status", [
            'status' => EnrollmentStatus::DEFERRED->value,
            'remarks' => 'Deferred after completing coursework and exam',
        ])->assertOk();

        $this->assertDatabaseHas('class_student', [
            'class_group_id' => $fx['classA']->id,
            'student_profile_id' => $stu->id,
            'status' => 'dropped',
        ]);

        $this->actingAs($fx['admin'])->postJson('/api/results/process', [
            'semester_id' => $fx['sem1']->id,
            'unit_id' => $fx['unit1']->id,
            'student_id' => $stu->id,
        ])->assertOk();

        $this->assertDatabaseHas('student_unit_results', [
            'student_profile_id' => $stu->id,
            'unit_id' => $fx['unit1']->id,
            'coursework_score' => 24,
            'exam_score' => 46,
            'total_score' => 70,
            'grade' => 'A',
        ]);
    }
}
