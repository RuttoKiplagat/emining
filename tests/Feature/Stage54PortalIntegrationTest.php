<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\EnrollmentStatus;
use App\Enums\StudentStatus;
use App\Enums\TeacherAssignmentStatus;
use App\Enums\TeacherStatus;
use App\Models\AcademicYear;
use App\Models\Assessment;
use App\Models\AssessmentType;
use App\Models\ClassGroup;
use App\Models\Department;
use App\Models\Intake;
use App\Models\Program;
use App\Models\Role;
use App\Models\Room;
use App\Models\Semester;
use App\Models\Setting;
use App\Models\StudentEnrollment;
use App\Models\StudentProfile;
use App\Models\TeacherAssignment;
use App\Models\TeacherProfile;
use App\Models\TimetableEntry;
use App\Models\Unit;
use App\Models\UnitRegistration;
use App\Models\UnitRegistrationItem;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\Phase6PermissionsSeeder;
use Database\Seeders\Phase7PermissionsSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Stage54PortalIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
        $this->seed(Phase6PermissionsSeeder::class);
        $this->seed(Phase7PermissionsSeeder::class);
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
    private function createStage54Fixture(): array
    {
        $dept = Department::factory()->create(['code' => 'S54-ICT', 'name' => 'Computing & ICT', 'is_active' => true]);
        $program = Program::factory()->create([
            'department_id' => $dept->id,
            'code' => 'S54-DIT',
            'name' => 'Diploma in ICT',
            'is_active' => true,
        ]);

        $ay1 = AcademicYear::factory()->create([
            'code' => 'S54-AY26',
            'name' => '2026/2027',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
            'is_current' => true,
        ]);
        $ay2 = AcademicYear::factory()->create([
            'code' => 'S54-AY27',
            'name' => '2027/2028',
            'start_date' => '2027-01-01',
            'end_date' => '2027-12-31',
            'is_active' => true,
            'is_current' => false,
        ]);

        $sem1 = Semester::factory()->create([
            'academic_year_id' => $ay1->id,
            'code' => 'S54-26S1',
            'name' => 'Semester 1 (2026)',
            'start_date' => '2026-01-10',
            'end_date' => '2026-04-30',
            'is_active' => true,
            'is_current' => false,
        ]);
        $semWrongAy = Semester::factory()->create([
            'academic_year_id' => $ay2->id,
            'code' => 'S54-27S1',
            'name' => 'Semester 1 (2027)',
            'start_date' => '2027-01-10',
            'end_date' => '2027-04-30',
            'is_active' => true,
            'is_current' => true, // intentionally marks current in AY2 to test AY/Sem consistency
        ]);

        $intake = Intake::create([
            'academic_year_id' => $ay1->id,
            'name' => 'Jan 2026 Intake',
            'start_date' => '2026-01-10',
            'end_date' => '2026-04-30',
            'is_active' => true,
        ]);

        $class1 = ClassGroup::create([
            'code' => 'S54-CLS-A',
            'name' => 'DIT 2026 Cohort A',
            'program_id' => $program->id,
            'academic_year_id' => $ay1->id,
            'semester_id' => $sem1->id,
            'intake_id' => $intake->id,
            'capacity' => 40,
            'is_active' => true,
        ]);

        $unit1 = Unit::factory()->create(['department_id' => $dept->id, 'code' => 'ICT541', 'name' => 'Software Design', 'credit_hours' => 3, 'is_active' => true]);
        $unit2 = Unit::factory()->create(['department_id' => $dept->id, 'code' => 'ICT542', 'name' => 'Cloud Systems', 'credit_hours' => 4, 'is_active' => true]);

        $program->units()->attach([
            $unit1->id => ['academic_year_level' => 1, 'semester_number' => 1, 'is_core' => true],
            $unit2->id => ['academic_year_level' => 1, 'semester_number' => 1, 'is_core' => true],
        ]);

        $registrar = $this->createUserWithRole('registrar', ['name' => 'Registrar Stage54']);
        $studentUser = $this->createUserWithRole('student', ['name' => 'Student Stage54']);
        $student = StudentProfile::factory()->create([
            'user_id' => $studentUser->id,
            'program_id' => $program->id,
            'intake_id' => $intake->id,
            'status' => StudentStatus::ACTIVE,
        ]);

        StudentEnrollment::create([
            'student_profile_id' => $student->id,
            'program_id' => $program->id,
            'class_group_id' => $class1->id,
            'academic_year_id' => $ay1->id,
            'semester_id' => $sem1->id,
            'intake_id' => $intake->id,
            'status' => EnrollmentStatus::ACTIVE->value,
            'enrolled_by' => $registrar->id,
            'updated_by' => $registrar->id,
        ]);

        $student->classes()->attach($class1->id, ['status' => 'active']);

        $teacherUser = $this->createUserWithRole('teacher', ['name' => 'Lecturer Stage54']);
        $teacher = TeacherProfile::factory()->create([
            'user_id' => $teacherUser->id,
            'employee_number' => 'EMP-S54-001',
            'first_name' => 'Grace',
            'last_name' => 'Wanjiku',
            'status' => TeacherStatus::ACTIVE,
        ]);
        $teacher->departments()->attach($dept->id);

        $room = Room::create([
            'name' => 'ICT Lab 54',
            'type' => 'lab',
            'capacity' => 40,
            'is_active' => true,
        ]);

        $assessmentType = AssessmentType::create([
            'name' => 'CAT Assessment',
            'code' => 'CAT-S54',
            'default_weight' => 15,
            'is_active' => true,
        ]);

        return compact(
            'dept',
            'program',
            'ay1',
            'ay2',
            'sem1',
            'semWrongAy',
            'intake',
            'class1',
            'unit1',
            'unit2',
            'registrar',
            'studentUser',
            'student',
            'teacherUser',
            'teacher',
            'room',
            'assessmentType'
        );
    }

    public function test_student_portal_and_dashboard_exclude_dropped_units_align_periods_and_read_currency(): void
    {
        $fx = $this->createStage54Fixture();
        Setting::create([
            'group' => 'general',
            'key' => 'currency',
            'value' => 'USD',
            'type' => 'string',
            'is_public' => true,
        ]);

        $reg = UnitRegistration::create([
            'student_profile_id' => $fx['student']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => 'draft',
            'submitted_by' => $fx['studentUser']->id,
        ]);

        UnitRegistrationItem::create([
            'unit_registration_id' => $reg->id,
            'unit_id' => $fx['unit1']->id,
            'status' => 'enrolled',
        ]);
        UnitRegistrationItem::create([
            'unit_registration_id' => $reg->id,
            'unit_id' => $fx['unit2']->id,
            'status' => 'dropped',
        ]);

        // 1. Program endpoint aligns current semester within active/current AY (AY1 -> sem1, not ay2's semWrongAy)
        $programRes = $this->actingAs($fx['studentUser'])->getJson('/api/student/program')->assertOk();
        $programRes->assertJsonPath('data.current_period.academic_year.id', $fx['ay1']->id);
        $programRes->assertJsonPath('data.current_period.semester.id', $fx['sem1']->id);

        // 2. Units endpoint excludes dropped unit2 cleanly
        $unitsRes = $this->actingAs($fx['studentUser'])->getJson('/api/student/units')->assertOk();
        $unitsRes->assertJsonPath('data.summary.total_registered_units', 1);
        $codes = collect($unitsRes->json('data.units'))->pluck('unit_code')->all();
        $this->assertSame(['ICT541'], $codes);

        // 3. Fees endpoint uses configured institutional currency
        $feesRes = $this->actingAs($fx['studentUser'])->getJson('/api/student/fees')->assertOk();
        $feesRes->assertJsonPath('data.currency', 'USD');

        // 4. Dashboard reflects class_group, enrollment_status, registration_semester, excludes dropped, and includes registration_status
        $dashRes = $this->actingAs($fx['studentUser'])->getJson('/api/dashboard')->assertOk();
        $dashRes->assertJsonPath('data.profile.class_group', 'S54-CLS-A — DIT 2026 Cohort A');
        $dashRes->assertJsonPath('data.profile.enrollment_status', 'active');
        $dashRes->assertJsonPath('data.summary.registered_units_count', 1);
        $dashRes->assertJsonPath('data.summary.registration_semester', 'Semester 1 (2026)');
        $dashUnits = collect($dashRes->json('data.lists.registered_units'));
        $this->assertCount(1, $dashUnits);
        $this->assertSame('draft', $dashUnits->first()['registration_status']);
    }

    public function test_rejected_registration_clears_stale_remarks_on_resubmit_and_approval(): void
    {
        $fx = $this->createStage54Fixture();

        $reg = UnitRegistration::create([
            'student_profile_id' => $fx['student']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => 'rejected',
            'remarks' => 'Please remove ICT542 before resubmitting.',
            'submitted_by' => $fx['studentUser']->id,
        ]);
        UnitRegistrationItem::create([
            'unit_registration_id' => $reg->id,
            'unit_id' => $fx['unit1']->id,
            'status' => 'enrolled',
        ]);

        // Student edits rejected registration back to draft -> stale rejection remarks cleared
        $updateRes = $this->actingAs($fx['studentUser'])->putJson("/api/unit-registrations/{$reg->id}", [
            'unit_ids' => [$fx['unit1']->id],
        ])->assertOk();
        $updateRes->assertJsonPath('data.status', 'draft');
        $this->assertNull($updateRes->json('data.remarks'));

        // Simulate rejected registration submitted and approved directly with cleared remarks
        $reg->update(['status' => 'submitted', 'remarks' => 'Previous rejection note']);
        $approveRes = $this->actingAs($fx['registrar'])->postJson("/api/unit-registrations/{$reg->id}/approve")->assertOk();
        $approveRes->assertJsonPath('data.status', 'approved');
        $this->assertNull($approveRes->json('data.remarks'));
    }

    public function test_teacher_responsibilities_filtering_and_profile_scope_active_only(): void
    {
        $fx = $this->createStage54Fixture();

        $activeAssignAy1 = TeacherAssignment::create([
            'teacher_profile_id' => $fx['teacher']->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['class1']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => TeacherAssignmentStatus::ACTIVE->value,
            'assigned_by' => $fx['registrar']->id,
            'updated_by' => $fx['registrar']->id,
        ]);

        $activeAssignAy2 = TeacherAssignment::create([
            'teacher_profile_id' => $fx['teacher']->id,
            'unit_id' => $fx['unit2']->id,
            'class_group_id' => $fx['class1']->id,
            'academic_year_id' => $fx['ay2']->id,
            'semester_id' => $fx['semWrongAy']->id,
            'status' => TeacherAssignmentStatus::ACTIVE->value,
            'assigned_by' => $fx['registrar']->id,
            'updated_by' => $fx['registrar']->id,
        ]);

        // Inactive/cancelled assignment should never leak into active profile summary
        TeacherAssignment::create([
            'teacher_profile_id' => $fx['teacher']->id,
            'unit_id' => $fx['unit2']->id,
            'class_group_id' => $fx['class1']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => TeacherAssignmentStatus::CANCELLED->value,
            'assigned_by' => $fx['registrar']->id,
            'updated_by' => $fx['registrar']->id,
        ]);

        TimetableEntry::create([
            'teacher_assignment_id' => $activeAssignAy1->id,
            'room_id' => $fx['room']->id,
            'day_of_week' => 1,
            'start_time' => '08:00:00',
            'end_time' => '10:00:00',
            'type' => 'lecture',
        ]);
        TimetableEntry::create([
            'teacher_assignment_id' => $activeAssignAy2->id,
            'room_id' => $fx['room']->id,
            'day_of_week' => 2,
            'start_time' => '10:00:00',
            'end_time' => '12:00:00',
            'type' => 'lab',
        ]);

        // 1. /api/profile only summarizes active assignments (2, not 3)
        $profileRes = $this->actingAs($fx['teacherUser'])->getJson('/api/profile')->assertOk();
        $profileRes->assertJsonPath('data.teacher_profile.responsibilities_summary.total_assignments', 2);

        // 2. Filtering /api/teacher/responsibilities by ay1 narrows BOTH summary & schedule while keeping filter options
        $filtered = $this->actingAs($fx['teacherUser'])->getJson("/api/teacher/responsibilities?academic_year_id={$fx['ay1']->id}")->assertOk();
        $filtered->assertJsonPath('data.summary.total_assignments', 1);
        $filtered->assertJsonPath('data.summary.scheduled_sessions_count', 1);
        $this->assertCount(1, $filtered->json('data.schedule'));
        $this->assertSame('ICT541', $filtered->json('data.schedule.0.unit_code'));
        $this->assertCount(2, $filtered->json('data.filters.academic_years'));
    }

    public function test_attendance_and_assessments_respect_active_assignment_lifecycle_and_historical_reads(): void
    {
        $fx = $this->createStage54Fixture();

        // Approve student in unit1 so attendance & assessment score eligibility match
        $reg = UnitRegistration::create([
            'student_profile_id' => $fx['student']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => 'approved',
            'submitted_by' => $fx['studentUser']->id,
            'approved_by' => $fx['registrar']->id,
            'approved_at' => now(),
        ]);
        UnitRegistrationItem::create([
            'unit_registration_id' => $reg->id,
            'unit_id' => $fx['unit1']->id,
            'status' => 'enrolled',
        ]);

        $assignment = TeacherAssignment::create([
            'teacher_profile_id' => $fx['teacher']->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['class1']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => TeacherAssignmentStatus::ACTIVE->value,
            'assigned_by' => $fx['registrar']->id,
            'updated_by' => $fx['registrar']->id,
        ]);

        // Create attendance sessions -> returned resource has assignment.unit & classGroup loaded immediately
        $session1Res = $this->actingAs($fx['teacherUser'])->postJson('/api/attendance-sessions', [
            'teacher_assignment_id' => $assignment->id,
            'session_date' => now()->subDay()->toDateString(),
            'start_time' => '08:00',
            'end_time' => '10:00',
            'topic' => 'Older Lecture',
        ])->assertCreated();
        $session1Id = $session1Res->json('data.id');
        $session1Res->assertJsonPath('data.assignment.unit.code', 'ICT541');
        $session1Res->assertJsonPath('data.assignment.class_group.id', $fx['class1']->id);

        $session2Res = $this->actingAs($fx['teacherUser'])->postJson('/api/attendance-sessions', [
            'teacher_assignment_id' => $assignment->id,
            'session_date' => now()->toDateString(),
            'start_time' => '10:00',
            'end_time' => '12:00',
            'topic' => 'Newest Lecture',
        ])->assertCreated();
        $session2Id = $session2Res->json('data.id');

        // index() is newest-first
        $listSessions = $this->actingAs($fx['teacherUser'])->getJson('/api/attendance-sessions')->assertOk();
        $this->assertSame($session2Id, $listSessions->json('data.0.id'));

        // Create assessment + enter scores while active
        $assessRes = $this->actingAs($fx['teacherUser'])->postJson('/api/assessments', [
            'teacher_assignment_id' => $assignment->id,
            'assessment_type_id' => $fx['assessmentType']->id,
            'title' => 'CAT 1 Active',
            'max_score' => 30,
            'weight' => 15,
        ])->assertCreated();
        $assessId = $assessRes->json('data.id');

        $this->actingAs($fx['teacherUser'])->getJson("/api/assessments/{$assessId}")
            ->assertOk()
            ->assertJsonPath('data.is_editable', true);

        $this->actingAs($fx['teacherUser'])->putJson("/api/assessments/{$assessId}/scores", [
            'scores' => [
                ['student_profile_id' => $fx['student']->id, 'score' => 26, 'remarks' => 'Strong work'],
            ],
        ])->assertOk();

        // Deactivate assignment -> historical reads stay intact, is_editable flips false, writes are blocked
        $this->actingAs($fx['registrar'])->patchJson("/api/teacher-assignments/{$assignment->id}/status", [
            'status' => TeacherAssignmentStatus::INACTIVE->value,
            'notes' => 'Mid-term handover',
        ])->assertOk();

        $afterInactiveShow = $this->actingAs($fx['teacherUser'])->getJson("/api/assessments/{$assessId}")->assertOk();
        $afterInactiveShow->assertJsonPath('data.is_editable', false);
        $this->assertCount(1, $afterInactiveShow->json('data.assessment.scores'));

        $this->actingAs($fx['teacherUser'])->putJson("/api/assessments/{$assessId}", [
            'title' => 'Should Be Blocked',
        ])->assertForbidden();

        $this->actingAs($fx['teacherUser'])->putJson("/api/assessments/{$assessId}/scores", [
            'scores' => [
                ['student_profile_id' => $fx['student']->id, 'score' => 29],
            ],
        ])->assertForbidden();

        $this->actingAs($fx['teacherUser'])->postJson('/api/assessments', [
            'teacher_assignment_id' => $assignment->id,
            'assessment_type_id' => $fx['assessmentType']->id,
            'title' => 'New On Inactive Blocked',
            'max_score' => 20,
            'weight' => 10,
        ])->assertForbidden();

        // Historical attendance session still readable while update fails
        $this->actingAs($fx['teacherUser'])->getJson("/api/attendance-sessions/{$session1Id}")->assertOk();
        $this->actingAs($fx['teacherUser'])->putJson("/api/attendance-sessions/{$session2Id}/records", [
            'records' => [
                ['student_profile_id' => $fx['student']->id, 'status' => 'present'],
            ],
        ])->assertStatus(403);
    }

    public function test_rbac_enforcement_across_all_seven_roles_on_integrated_endpoints(): void
    {
        $fx = $this->createStage54Fixture();
        $superAdmin = $this->createUserWithRole('super_admin');
        $admin = $this->createUserWithRole('admin');
        $finance = $this->createUserWithRole('finance_officer');
        $admissions = $this->createUserWithRole('admissions_officer');

        $validEnrollmentPayload = [
            'student_profile_id' => $fx['student']->id,
            'program_id' => $fx['program']->id,
            'academic_year_id' => $fx['ay2']->id,
        ];

        // Student isolation (own enrollment list is self-scoped; mutations & staff routes forbidden)
        $this->actingAs($fx['studentUser'])->getJson('/api/enrollments')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($fx['studentUser'])->postJson('/api/enrollments', $validEnrollmentPayload)->assertForbidden();
        $this->actingAs($fx['studentUser'])->getJson('/api/teacher-assignments')->assertForbidden();
        $this->actingAs($fx['studentUser'])->getJson('/api/teacher/responsibilities')->assertForbidden();
        $this->actingAs($fx['studentUser'])->postJson('/api/assessments', [])->assertForbidden();
        $this->actingAs($fx['studentUser'])->getJson('/api/student/units')->assertOk();

        // Teacher isolation
        $this->actingAs($fx['teacherUser'])->getJson('/api/enrollments')->assertForbidden();
        $this->actingAs($fx['teacherUser'])->postJson('/api/enrollments', $validEnrollmentPayload)->assertForbidden();
        $this->actingAs($fx['teacherUser'])->getJson('/api/student/units')->assertForbidden();
        $this->actingAs($fx['teacherUser'])->getJson('/api/teacher/responsibilities')->assertOk();

        // Finance & Admissions isolation on academic assignment & registration approvals
        foreach ([$finance, $admissions] as $roleUser) {
            $this->actingAs($roleUser)->getJson('/api/student/program')->assertForbidden();
            $this->actingAs($roleUser)->getJson('/api/teacher/classes')->assertForbidden();
            $this->actingAs($roleUser)->postJson('/api/teacher-assignments', [])->assertForbidden();
            $this->actingAs($roleUser)->postJson('/api/enrollments', $validEnrollmentPayload)->assertForbidden();
        }

        // Super Admin / Admin / Registrar permitted on academic overview endpoints
        foreach ([$superAdmin, $admin, $fx['registrar']] as $staffUser) {
            $this->actingAs($staffUser)->getJson('/api/enrollments')->assertOk();
            $this->actingAs($staffUser)->getJson('/api/teacher-assignments')->assertOk();
            $this->actingAs($staffUser)->getJson('/api/unit-registrations')->assertOk();
        }
    }
}
