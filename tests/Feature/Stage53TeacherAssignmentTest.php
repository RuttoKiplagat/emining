<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\StudentStatus;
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
use App\Models\StudentProfile;
use App\Models\TeacherAssignment;
use App\Models\TeacherProfile;
use App\Models\TimetableEntry;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\Phase6PermissionsSeeder;
use Database\Seeders\Phase7PermissionsSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Stage53TeacherAssignmentTest extends TestCase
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
    private function createStage53Fixture(): array
    {
        $deptIct = Department::factory()->create(['code' => 'S53-ICT', 'name' => 'Computing & ICT', 'is_active' => true]);
        $deptBus = Department::factory()->create(['code' => 'S53-BUS', 'name' => 'Business Department', 'is_active' => true]);

        $programDIT = Program::factory()->create([
            'department_id' => $deptIct->id,
            'code' => 'S53-DIT',
            'name' => 'Diploma in Information Technology',
            'is_active' => true,
        ]);
        $programDBM = Program::factory()->create([
            'department_id' => $deptBus->id,
            'code' => 'S53-DBM',
            'name' => 'Diploma in Business Management',
            'is_active' => true,
        ]);

        $ayActive = AcademicYear::factory()->create(['code' => 'AY2026-53', 'name' => '2026/2027', 'is_active' => true, 'is_current' => true]);
        $ayInactive = AcademicYear::factory()->create(['code' => 'AY2024-53', 'name' => '2024/2025', 'is_active' => false, 'is_current' => false]);

        $sem1 = Semester::factory()->create(['academic_year_id' => $ayActive->id, 'code' => 'S53-1', 'name' => 'Semester 1', 'is_active' => true, 'is_current' => true]);
        $semInactive = Semester::factory()->create(['academic_year_id' => $ayActive->id, 'code' => 'S53-2', 'name' => 'Semester 2 (Closed)', 'is_active' => false, 'is_current' => false]);
        $semOtherAy = Semester::factory()->create(['academic_year_id' => $ayInactive->id, 'code' => 'S53-OLD', 'name' => 'Old Semester', 'is_active' => false, 'is_current' => false]);

        $intake = Intake::create([
            'academic_year_id' => $ayActive->id,
            'name' => 'Sept 2026 Intake',
            'start_date' => '2026-09-01',
            'end_date' => '2026-12-15',
            'is_active' => true,
        ]);

        $unit1 = Unit::factory()->create(['department_id' => $deptIct->id, 'code' => 'ICT531', 'name' => 'Operating Systems', 'credit_hours' => 3, 'is_active' => true]);
        $unit2 = Unit::factory()->create(['department_id' => $deptIct->id, 'code' => 'ICT532', 'name' => 'Computer Networks', 'credit_hours' => 4, 'is_active' => true]);
        $unitInactive = Unit::factory()->create(['department_id' => $deptIct->id, 'code' => 'ICT539', 'name' => 'Legacy Systems', 'credit_hours' => 3, 'is_active' => false]);
        $unitOther = Unit::factory()->create(['department_id' => $deptBus->id, 'code' => 'BUS531', 'name' => 'Financial Accounting', 'credit_hours' => 3, 'is_active' => true]);

        $programDIT->units()->attach([
            $unit1->id => ['is_core' => true],
            $unit2->id => ['is_core' => true],
            $unitInactive->id => ['is_core' => true],
        ]);
        $programDBM->units()->attach([$unitOther->id => ['is_core' => true]]);

        $classDIT = ClassGroup::create([
            'code' => 'DIT-53A',
            'name' => 'DIT 2026 Class A',
            'program_id' => $programDIT->id,
            'academic_year_id' => $ayActive->id,
            'semester_id' => $sem1->id,
            'intake_id' => $intake->id,
            'capacity' => 30,
            'is_active' => true,
        ]);
        $classDBM = ClassGroup::create([
            'code' => 'DBM-53A',
            'name' => 'DBM 2026 Class A',
            'program_id' => $programDBM->id,
            'academic_year_id' => $ayActive->id,
            'semester_id' => $sem1->id,
            'intake_id' => $intake->id,
            'capacity' => 30,
            'is_active' => true,
        ]);
        $classInactive = ClassGroup::create([
            'code' => 'DIT-53Z',
            'name' => 'DIT Archived Class',
            'program_id' => $programDIT->id,
            'academic_year_id' => $ayActive->id,
            'semester_id' => $sem1->id,
            'intake_id' => $intake->id,
            'capacity' => 20,
            'is_active' => false,
        ]);

        $admin = $this->createUserWithRole('admin', ['name' => 'Admin Officer']);
        $registrar = $this->createUserWithRole('registrar', ['name' => 'Registrar Officer']);

        $teacherUserA = $this->createUserWithRole('teacher', ['name' => 'Dr. Alice Kamau']);
        $teacherA = TeacherProfile::factory()->create([
            'user_id' => $teacherUserA->id,
            'employee_number' => 'EMP-S53-001',
            'first_name' => 'Alice',
            'last_name' => 'Kamau',
            'status' => TeacherStatus::ACTIVE,
        ]);
        $teacherA->departments()->attach($deptIct->id);

        $teacherUserB = $this->createUserWithRole('teacher', ['name' => 'Mr. Brian Otieno']);
        $teacherB = TeacherProfile::factory()->create([
            'user_id' => $teacherUserB->id,
            'employee_number' => 'EMP-S53-002',
            'first_name' => 'Brian',
            'last_name' => 'Otieno',
            'status' => TeacherStatus::ACTIVE,
        ]);
        $teacherB->departments()->attach([$deptIct->id, $deptBus->id]);

        $studentUser = $this->createUserWithRole('student', ['name' => 'Faith Wanjiku']);
        $student = StudentProfile::factory()->create([
            'user_id' => $studentUser->id,
            'program_id' => $programDIT->id,
            'status' => StudentStatus::ACTIVE,
        ]);
        $classDIT->students()->attach($student->id, ['status' => 'active']);

        return compact(
            'deptIct', 'deptBus', 'programDIT', 'programDBM',
            'ayActive', 'ayInactive', 'sem1', 'semInactive', 'semOtherAy',
            'unit1', 'unit2', 'unitInactive', 'unitOther',
            'classDIT', 'classDBM', 'classInactive',
            'admin', 'registrar', 'teacherUserA', 'teacherA',
            'teacherUserB', 'teacherB', 'studentUser', 'student'
        );
    }

    public function test_creation_validation_blocks_inactive_entities_wrong_program_and_terminal_initial_status(): void
    {
        $fx = $this->createStage53Fixture();

        // Inactive / On-leave TeacherProfile rejected
        $onLeaveUser = $this->createUserWithRole('teacher');
        $onLeaveTeacher = TeacherProfile::factory()->create([
            'user_id' => $onLeaveUser->id,
            'status' => TeacherStatus::ON_LEAVE,
        ]);
        $this->actingAs($fx['registrar'])->postJson('/api/teacher-assignments', [
            'teacher_profile_id' => $onLeaveTeacher->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classDIT']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('teacher_profile_id');

        // Inactive linked User rejected
        $disabledUser = $this->createUserWithRole('teacher', ['is_active' => false]);
        $disabledTeacher = TeacherProfile::factory()->create([
            'user_id' => $disabledUser->id,
            'status' => TeacherStatus::ACTIVE,
        ]);
        $this->actingAs($fx['registrar'])->postJson('/api/teacher-assignments', [
            'teacher_profile_id' => $disabledTeacher->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classDIT']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('teacher_profile_id');

        // Inactive Unit, ClassGroup, AcademicYear, Semester rejected
        $this->actingAs($fx['registrar'])->postJson('/api/teacher-assignments', [
            'teacher_profile_id' => $fx['teacherA']->id,
            'unit_id' => $fx['unitInactive']->id,
            'class_group_id' => $fx['classDIT']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('unit_id');

        $this->actingAs($fx['registrar'])->postJson('/api/teacher-assignments', [
            'teacher_profile_id' => $fx['teacherA']->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classInactive']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('class_group_id');

        $this->actingAs($fx['registrar'])->postJson('/api/teacher-assignments', [
            'teacher_profile_id' => $fx['teacherA']->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classDIT']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['semInactive']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('semester_id');

        $this->actingAs($fx['registrar'])->postJson('/api/teacher-assignments', [
            'teacher_profile_id' => $fx['teacherA']->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classDIT']->id,
            'academic_year_id' => $fx['ayInactive']->id,
            'semester_id' => $fx['semOtherAy']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('academic_year_id');

        // Wrong-program unit rejected
        $this->actingAs($fx['registrar'])->postJson('/api/teacher-assignments', [
            'teacher_profile_id' => $fx['teacherA']->id,
            'unit_id' => $fx['unitOther']->id,
            'class_group_id' => $fx['classDIT']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('unit_id');

        // Direct terminal creation rejected
        $this->actingAs($fx['registrar'])->postJson('/api/teacher-assignments', [
            'teacher_profile_id' => $fx['teacherA']->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classDIT']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => 'cancelled',
        ])->assertStatus(422)->assertJsonValidationErrors('status');
    }

    public function test_lifecycle_transitions_terminal_guards_audit_attribution_and_history_endpoint(): void
    {
        $fx = $this->createStage53Fixture();

        $createRes = $this->actingAs($fx['admin'])->postJson('/api/teacher-assignments', [
            'teacher_profile_id' => $fx['teacherA']->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classDIT']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'notes' => 'Initial active assignment',
        ])->assertStatus(201);

        $assignId = (int) $createRes->json('data.id');
        $createRes->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.status_label', 'Active')
            ->assertJsonPath('data.is_terminal', false)
            ->assertJsonPath('data.assigned_by', $fx['admin']->id)
            ->assertJsonPath('data.updated_by', $fx['admin']->id);

        // 1. Deactivate (active -> inactive) clears active_slot_key and records updated_by
        $this->actingAs($fx['registrar'])->patchJson("/api/teacher-assignments/{$assignId}/status", [
            'status' => 'inactive',
            'notes' => 'Temporary study leave',
        ])->assertOk()
            ->assertJsonPath('data.status', 'inactive')
            ->assertJsonPath('data.updated_by', $fx['registrar']->id);

        $deactivated = TeacherAssignment::findOrFail($assignId);
        $this->assertNull($deactivated->active_slot_key);
        $this->assertNotNull($deactivated->deactivated_at);

        // 2. Reactivate (inactive -> active) succeeds when slot is uncontested
        $this->actingAs($fx['admin'])->patchJson("/api/teacher-assignments/{$assignId}/status", [
            'status' => 'active',
            'notes' => 'Resumed teaching',
        ])->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.updated_by', $fx['admin']->id);

        $reactivated = TeacherAssignment::findOrFail($assignId);
        $this->assertNotNull($reactivated->active_slot_key);
        $this->assertNull($reactivated->deactivated_at);

        // 3. Cancel (active -> cancelled) is terminal
        $this->actingAs($fx['registrar'])->patchJson("/api/teacher-assignments/{$assignId}/status", [
            'status' => 'cancelled',
            'notes' => 'Cancelled prior to delivery',
        ])->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.is_terminal', true)
            ->assertJsonPath('data.allowed_transitions', []);

        // Terminal assignment cannot revert to active, inactive, or completed
        foreach (['active', 'inactive', 'completed'] as $invalidTarget) {
            $this->actingAs($fx['admin'])->patchJson("/api/teacher-assignments/{$assignId}/status", [
                'status' => $invalidTarget,
            ])->assertStatus(422)->assertJsonValidationErrors('status');
        }

        // Terminal assignment also rejects structural/teacher edits via PUT
        $this->actingAs($fx['admin'])->putJson("/api/teacher-assignments/{$assignId}", [
            'teacher_profile_id' => $fx['teacherB']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('status');

        // 4. Create second assignment for same slot -> succeeds now that cancelled released slot -> mark completed
        $secondId = $this->actingAs($fx['admin'])->postJson('/api/teacher-assignments', [
            'teacher_profile_id' => $fx['teacherB']->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classDIT']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
        ])->assertStatus(201)->json('data.id');

        $this->actingAs($fx['admin'])->patchJson("/api/teacher-assignments/{$secondId}/status", [
            'status' => 'completed',
            'notes' => 'End of semester closeout',
        ])->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.is_terminal', true);

        // Completed cannot transition back to active or cancelled
        $this->actingAs($fx['admin'])->patchJson("/api/teacher-assignments/{$secondId}/status", [
            'status' => 'active',
        ])->assertStatus(422)->assertJsonValidationErrors('status');

        // 5. History endpoint returns full slot history & audit trail without leaking active_slot_key
        $historyRes = $this->actingAs($fx['registrar'])
            ->getJson("/api/teacher-assignments/{$secondId}/history")
            ->assertOk()
            ->assertJsonCount(2, 'data.slot_history');

        $auditLogs = $historyRes->json('data.audit_logs');
        $this->assertNotEmpty($auditLogs);
        $this->assertArrayNotHasKey('active_slot_key', $auditLogs[0]['new_values'] ?? []);
    }

    public function test_reactivation_and_reassignment_timetable_conflict_detection_and_db_uniqueness(): void
    {
        $fx = $this->createStage53Fixture();
        $room1 = Room::create(['name' => 'Room S53-A', 'capacity' => 40, 'type' => 'lecture_hall', 'is_active' => true]);
        $room2 = Room::create(['name' => 'Room S53-B', 'capacity' => 40, 'type' => 'lecture_hall', 'is_active' => true]);

        // Active Assignment 1: Teacher A teaches ICT531 on class DIT Mon 08:00-10:00 in Room A
        $assign1Id = (int) $this->actingAs($fx['admin'])->postJson('/api/teacher-assignments', [
            'teacher_profile_id' => $fx['teacherA']->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classDIT']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
        ])->assertStatus(201)->json('data.id');

        $this->actingAs($fx['admin'])->postJson('/api/timetable/entries', [
            'teacher_assignment_id' => $assign1Id,
            'room_id' => $room1->id,
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '10:00',
            'type' => 'lecture',
        ])->assertStatus(201);

        // Active Assignment 2: Teacher B teaches BUS531 on class DBM Mon 09:00-11:00 (overlaps Mon 08:00-10:00!)
        $assign2Id = (int) $this->actingAs($fx['admin'])->postJson('/api/teacher-assignments', [
            'teacher_profile_id' => $fx['teacherB']->id,
            'unit_id' => $fx['unitOther']->id,
            'class_group_id' => $fx['classDBM']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
        ])->assertStatus(201)->json('data.id');

        $this->actingAs($fx['admin'])->postJson('/api/timetable/entries', [
            'teacher_assignment_id' => $assign2Id,
            'room_id' => $room2->id,
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'type' => 'lecture',
        ])->assertStatus(201);

        // Reassigning Assignment 1 to Teacher B while both have overlapping Mon slots is blocked (422)
        $this->actingAs($fx['admin'])->putJson("/api/teacher-assignments/{$assign1Id}", [
            'teacher_profile_id' => $fx['teacherB']->id,
        ])->assertStatus(422)->assertJsonValidationErrors('teacher_profile_id');

        // Deactivate Assignment 1 -> frees slot AND frees Room A in active timetable conflict checks!
        $this->actingAs($fx['admin'])->patchJson("/api/teacher-assignments/{$assign1Id}/status", [
            'status' => 'inactive',
        ])->assertOk();

        // Scheduling TimetableEntry directly against inactive assignment is blocked (422)
        $this->actingAs($fx['admin'])->postJson('/api/timetable/entries', [
            'teacher_assignment_id' => $assign1Id,
            'room_id' => $room2->id,
            'day_of_week' => 3,
            'start_time' => '10:00',
            'end_time' => '12:00',
            'type' => 'lecture',
        ])->assertStatus(422);

        // Active Assignment 3 can take Room A Mon 08:00-10:00 while Assignment 1 is inactive
        $assign3Id = (int) $this->actingAs($fx['admin'])->postJson('/api/teacher-assignments', [
            'teacher_profile_id' => $fx['teacherA']->id,
            'unit_id' => $fx['unit2']->id,
            'class_group_id' => $fx['classDIT']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
        ])->assertStatus(201)->json('data.id');

        $this->actingAs($fx['admin'])->postJson('/api/timetable/entries', [
            'teacher_assignment_id' => $assign3Id,
            'room_id' => $room1->id,
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '10:00',
            'type' => 'lecture',
        ])->assertStatus(201);

        // Attempting to reactivate Assignment 1 now hits active timetable conflict!
        $this->actingAs($fx['admin'])->patchJson("/api/teacher-assignments/{$assign1Id}/status", [
            'status' => 'active',
        ])->assertStatus(422);

        // Direct model DB-level duplicate active_slot_key uniqueness check still enforced
        $this->expectException(UniqueConstraintViolationException::class);
        TeacherAssignment::create([
            'teacher_profile_id' => $fx['teacherB']->id,
            'unit_id' => $fx['unit2']->id,
            'class_group_id' => $fx['classDIT']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => 'active',
        ]);
    }

    public function test_cancellation_and_deactivation_immediately_revoke_portal_attendance_assessment_and_student_timetable_access(): void
    {
        $fx = $this->createStage53Fixture();
        $assessType = AssessmentType::create(['name' => 'CAT', 'code' => 'CAT53', 'default_weight' => 30, 'is_active' => true]);
        $room = Room::create(['name' => 'Lab S53', 'capacity' => 35, 'type' => 'lab', 'is_active' => true]);

        $assignId = (int) $this->actingAs($fx['admin'])->postJson('/api/teacher-assignments', [
            'teacher_profile_id' => $fx['teacherA']->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classDIT']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
        ])->assertStatus(201)->json('data.id');

        $this->actingAs($fx['admin'])->postJson('/api/timetable/entries', [
            'teacher_assignment_id' => $assignId,
            'room_id' => $room->id,
            'day_of_week' => 2,
            'start_time' => '10:00',
            'end_time' => '12:00',
            'type' => 'lab',
        ])->assertStatus(201);

        // Active teacher creates 1 attendance session + 1 assessment, student sees timetable entry
        $sessionId = (int) $this->actingAs($fx['teacherUserA'])->postJson('/api/attendance-sessions', [
            'teacher_assignment_id' => $assignId,
            'session_date' => now()->toDateString(),
            'start_time' => '08:00',
            'end_time' => '10:00',
            'topic' => 'Week 1 Processes',
        ])->assertStatus(201)->json('data.id');

        $assessmentId = (int) $this->actingAs($fx['teacherUserA'])->postJson('/api/assessments', [
            'teacher_assignment_id' => $assignId,
            'assessment_type_id' => $assessType->id,
            'title' => 'CAT 1',
            'max_score' => 30,
            'weight' => 15,
        ])->assertStatus(201)->json('data.id');

        $this->actingAs($fx['studentUser'])->getJson('/api/student/my-timetable')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        // Cancel assignment -> immediate revocation of all active write/portal scope while preserving history
        $this->actingAs($fx['admin'])->patchJson("/api/teacher-assignments/{$assignId}/status", [
            'status' => 'cancelled',
            'notes' => 'Revoked for timetable reorganization',
        ])->assertOk();

        // Teacher Portal reflects 0 classes, 0 units, 0 students, 0 timetable, and 403 on student profile
        $this->actingAs($fx['teacherUserA'])->getJson('/api/teacher/classes')
            ->assertOk()->assertJsonPath('data.summary.assigned_classes_count', 0);
        $this->actingAs($fx['teacherUserA'])->getJson('/api/teacher/units')
            ->assertOk()->assertJsonPath('data.summary.distinct_units_count', 0);
        $this->actingAs($fx['teacherUserA'])->getJson('/api/teacher/students')
            ->assertOk()->assertJsonCount(0, 'data.students');
        $this->actingAs($fx['teacherUserA'])->getJson("/api/teacher/students/{$fx['student']->id}")
            ->assertStatus(403);
        $this->actingAs($fx['teacherUserA'])->getJson('/api/teacher/my-timetable')
            ->assertOk()->assertJsonCount(0, 'data');

        // Student timetable immediately hides cancelled assignment's slot
        $this->actingAs($fx['studentUser'])->getJson('/api/student/my-timetable')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // Teacher CANNOT create new attendance sessions or modify/score existing attendance/assessments
        $this->actingAs($fx['teacherUserA'])->postJson('/api/attendance-sessions', [
            'teacher_assignment_id' => $assignId,
            'session_date' => now()->toDateString(),
            'start_time' => '11:00',
            'end_time' => '12:00',
            'topic' => 'Unauthorized Session',
        ])->assertStatus(422)->assertJsonValidationErrors('teacher_assignment_id');

        $this->actingAs($fx['teacherUserA'])->putJson("/api/attendance-sessions/{$sessionId}/records", [
            'records' => [['student_profile_id' => $fx['student']->id, 'status' => 'present']],
        ])->assertStatus(403);

        $this->actingAs($fx['teacherUserA'])->postJson('/api/assessments', [
            'teacher_assignment_id' => $assignId,
            'assessment_type_id' => $assessType->id,
            'title' => 'Unauthorized CAT',
            'max_score' => 20,
            'weight' => 10,
        ])->assertStatus(403);

        $this->actingAs($fx['teacherUserA'])->putJson("/api/assessments/{$assessmentId}", [
            'title' => 'Tampered CAT',
        ])->assertStatus(403);

        $this->actingAs($fx['teacherUserA'])->putJson("/api/assessments/{$assessmentId}/scores", [
            'scores' => [['student_profile_id' => $fx['student']->id, 'score' => 25]],
        ])->assertStatus(403);

        // Historical read records are preserved & readable
        $this->actingAs($fx['teacherUserA'])->getJson("/api/attendance-sessions/{$sessionId}")->assertOk();
        $this->actingAs($fx['teacherUserA'])->getJson("/api/assessments/{$assessmentId}")->assertOk();

        // Hard delete remains blocked when attendance/assessment/timetable dependents exist
        $this->actingAs($fx['admin'])->deleteJson("/api/teacher-assignments/{$assignId}")
            ->assertStatus(422)->assertJsonValidationErrors('assignment');
        $this->assertDatabaseHas('attendance_sessions', ['id' => $sessionId]);
        $this->assertDatabaseHas('assessments', ['id' => $assessmentId]);
    }

    public function test_filters_and_seven_role_rbac_enforcement_for_stage53_endpoints(): void
    {
        $fx = $this->createStage53Fixture();

        $assign1Id = (int) $this->actingAs($fx['admin'])->postJson('/api/teacher-assignments', [
            'teacher_profile_id' => $fx['teacherA']->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classDIT']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
        ])->assertStatus(201)->json('data.id');

        $assign2Id = (int) $this->actingAs($fx['admin'])->postJson('/api/teacher-assignments', [
            'teacher_profile_id' => $fx['teacherB']->id,
            'unit_id' => $fx['unitOther']->id,
            'class_group_id' => $fx['classDBM']->id,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['sem1']->id,
        ])->assertStatus(201)->json('data.id');

        $this->actingAs($fx['admin'])->patchJson("/api/teacher-assignments/{$assign2Id}/status", [
            'status' => 'cancelled',
        ])->assertOk();

        // Filters: program_id, staff_id, status=cancelled
        $this->actingAs($fx['registrar'])
            ->getJson("/api/teacher-assignments?program_id={$fx['programDIT']->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $assign1Id);

        $this->actingAs($fx['registrar'])
            ->getJson('/api/teacher-assignments?staff_id=EMP-S53-002')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $assign2Id);

        $this->actingAs($fx['registrar'])
            ->getJson('/api/teacher-assignments?status=cancelled')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('stats.cancelled', 1);

        // Teacher self-scoped history/show vs cross-teacher 403
        $this->actingAs($fx['teacherUserA'])->getJson("/api/teacher-assignments/{$assign1Id}/history")->assertOk();
        $this->actingAs($fx['teacherUserA'])->getJson("/api/teacher-assignments/{$assign2Id}/history")->assertStatus(403);
        $this->actingAs($fx['teacherUserA'])->getJson("/api/teacher-assignments/{$assign2Id}")->assertStatus(403);
        $this->actingAs($fx['teacherUserA'])->patchJson("/api/teacher-assignments/{$assign1Id}/status", ['status' => 'inactive'])->assertStatus(403);

        // Admissions, Finance, Student denied all teacher assignment endpoints
        $admissions = $this->createUserWithRole('admissions_officer');
        $finance = $this->createUserWithRole('finance_officer');
        foreach ([$admissions, $finance, $fx['studentUser']] as $deniedUser) {
            $this->actingAs($deniedUser)->getJson('/api/teacher-assignments')->assertStatus(403);
            $this->actingAs($deniedUser)->getJson("/api/teacher-assignments/{$assign1Id}/history")->assertStatus(403);
            $this->actingAs($deniedUser)->postJson('/api/teacher-assignments', [])->assertStatus(403);
        }
    }
}
