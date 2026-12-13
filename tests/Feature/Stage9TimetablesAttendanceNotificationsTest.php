<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\EnrollmentStatus;
use App\Enums\StudentStatus;
use App\Enums\TeacherAssignmentStatus;
use App\Enums\TimetableStatus;
use App\Models\AcademicYear;
use App\Models\Announcement;
use App\Models\AuditLog;
use App\Models\ClassGroup;
use App\Models\Department;
use App\Models\NotificationDelivery;
use App\Models\NotificationTemplate;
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
use App\Services\NotificationDispatchService;
use Database\Seeders\NotificationTemplateSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class Stage9TimetablesAttendanceNotificationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
        $this->seed(SettingSeeder::class);
        $this->seed(NotificationTemplateSeeder::class);
    }

    protected function createRoleUser(string $roleSlug, string $username, array $overrides = []): User
    {
        $user = User::factory()->create(array_merge([
            'username' => $username,
            'email' => strtolower($username).'@stage9.test',
            'phone' => '+254711000'.random_int(100, 999),
            'password' => Hash::make('Password@123'),
            'is_active' => true,
        ], $overrides));

        $role = Role::where('slug', $roleSlug)->firstOrFail();
        $user->roles()->attach($role->id);

        return $user;
    }

    /**
     * Build a realistic institutional academic fixture shared across Stage 9 tests.
     *
     * @return array<string, mixed>
     */
    protected function createStage9Fixture(): array
    {
        $superAdmin = $this->createRoleUser('super_admin', 'S9_SUPER');
        $admin = $this->createRoleUser('admin', 'S9_ADMIN');
        $registrar = $this->createRoleUser('registrar', 'S9_REGISTRAR');
        $finance = $this->createRoleUser('finance_officer', 'S9_FINANCE');
        $admissions = $this->createRoleUser('admissions_officer', 'S9_ADMISSIONS');

        $dept = Department::factory()->create(['code' => 'S9-ICT', 'name' => 'School of Computing', 'is_active' => true]);
        $ay = AcademicYear::factory()->create([
            'code' => 'S9-2026',
            'name' => '2026/2027',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
            'is_current' => true,
        ]);
        $sem = Semester::factory()->create([
            'academic_year_id' => $ay->id,
            'code' => 'S9-SEM1',
            'name' => 'Semester 1',
            'start_date' => '2026-01-05',
            'end_date' => '2026-06-30',
            'is_active' => true,
            'is_current' => true,
        ]);
        $program = Program::factory()->create([
            'department_id' => $dept->id,
            'code' => 'S9-DIPICT',
            'name' => 'Diploma in ICT',
            'is_active' => true,
        ]);
        $unit1 = Unit::factory()->create(['department_id' => $dept->id, 'code' => 'ICT901', 'name' => 'Software Systems', 'is_active' => true]);
        $unit2 = Unit::factory()->create(['department_id' => $dept->id, 'code' => 'ICT902', 'name' => 'Computer Networks', 'is_active' => true]);

        $classA = ClassGroup::factory()->create([
            'program_id' => $program->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'code' => 'S9-CLS-A',
            'name' => 'ICT Cohort A',
            'capacity' => 30,
            'is_active' => true,
        ]);
        $classB = ClassGroup::factory()->create([
            'program_id' => $program->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'code' => 'S9-CLS-B',
            'name' => 'ICT Cohort B',
            'capacity' => 25,
            'is_active' => true,
        ]);

        $teacherUserA = $this->createRoleUser('teacher', 'S9_TEACHER_A');
        $teacherA = TeacherProfile::factory()->create([
            'user_id' => $teacherUserA->id,
            'employee_number' => 'EMP-S9-001',
            'first_name' => 'Grace',
            'last_name' => 'Kibet',
            'status' => 'active',
        ]);
        $teacherA->departments()->attach($dept->id);

        $teacherUserB = $this->createRoleUser('teacher', 'S9_TEACHER_B');
        $teacherB = TeacherProfile::factory()->create([
            'user_id' => $teacherUserB->id,
            'employee_number' => 'EMP-S9-002',
            'first_name' => 'Daniel',
            'last_name' => 'Ruto',
            'status' => 'active',
        ]);
        $teacherB->departments()->attach($dept->id);

        $assignmentA = TeacherAssignment::create([
            'teacher_profile_id' => $teacherA->id,
            'unit_id' => $unit1->id,
            'class_group_id' => $classA->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'status' => TeacherAssignmentStatus::ACTIVE->value,
        ]);

        $assignmentB = TeacherAssignment::create([
            'teacher_profile_id' => $teacherB->id,
            'unit_id' => $unit2->id,
            'class_group_id' => $classB->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'status' => TeacherAssignmentStatus::ACTIVE->value,
        ]);

        $studentUser1 = $this->createRoleUser('student', 'S9_STD_001');
        $student1 = StudentProfile::factory()->create([
            'user_id' => $studentUser1->id,
            'program_id' => $program->id,
            'admission_number' => 'EMI/S9/001',
            'first_name' => 'Amina',
            'last_name' => 'Cheruiyot',
            'status' => StudentStatus::ACTIVE->value,
        ]);

        $studentUser2 = $this->createRoleUser('student', 'S9_STD_002');
        $student2 = StudentProfile::factory()->create([
            'user_id' => $studentUser2->id,
            'program_id' => $program->id,
            'admission_number' => 'EMI/S9/002',
            'first_name' => '=CMD("calc")', // Deliberate formula-injection test name for CSV export!
            'last_name' => 'Mutai',
            'status' => StudentStatus::ACTIVE->value,
        ]);

        foreach ([$student1, $student2] as $stu) {
            StudentEnrollment::create([
                'student_profile_id' => $stu->id,
                'program_id' => $program->id,
                'academic_year_id' => $ay->id,
                'semester_id' => $sem->id,
                'class_group_id' => $classA->id,
                'status' => EnrollmentStatus::ACTIVE->value,
                'enrollment_date' => now()->toDateString(),
            ]);

            DB::table('class_student')->insert([
                'class_group_id' => $classA->id,
                'student_profile_id' => $stu->id,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $reg = UnitRegistration::create([
                'student_profile_id' => $stu->id,
                'academic_year_id' => $ay->id,
                'semester_id' => $sem->id,
                'status' => 'approved',
                'submitted_at' => now(),
                'approved_at' => now(),
            ]);

            UnitRegistrationItem::create([
                'unit_registration_id' => $reg->id,
                'unit_id' => $unit1->id,
                'status' => 'enrolled',
            ]);
        }

        return compact(
            'superAdmin', 'admin', 'registrar', 'finance', 'admissions',
            'dept', 'ay', 'sem', 'program', 'unit1', 'unit2',
            'classA', 'classB', 'teacherUserA', 'teacherA', 'teacherUserB', 'teacherB',
            'assignmentA', 'assignmentB', 'studentUser1', 'student1', 'studentUser2', 'student2'
        );
    }

    public function test_pillar_a_timetable_rooms_capacity_conflicts_unavailability_and_publication_lifecycle(): void
    {
        $f = $this->createStage9Fixture();

        // 1. Room RBAC: Finance and Admissions are strictly forbidden from viewing/managing rooms
        $this->actingAs($f['finance'])->getJson('/api/timetable/rooms')->assertStatus(403);
        $this->actingAs($f['admissions'])->postJson('/api/timetable/rooms', ['name' => 'Blocked', 'capacity' => 20, 'type' => 'classroom'])->assertStatus(403);

        // 2. Create rooms: tinyRoom (cap 1 < 2 enrolled), mediumRoom (cap 3 >= 2 enrolled, < class cap 30)
        $tinyRoomId = $this->actingAs($f['admin'])->postJson('/api/timetable/rooms', [
            'name' => 'Tiny Seminar Room',
            'code' => 'S9-TINY',
            'capacity' => 1,
            'type' => 'seminar',
            'building' => 'Block A',
            'is_active' => true,
        ])->assertStatus(201)->json('data.id');

        $mediumRoomId = $this->actingAs($f['admin'])->postJson('/api/timetable/rooms', [
            'name' => 'ICT Lab 2',
            'code' => 'S9-LAB2',
            'capacity' => 3,
            'type' => 'lab',
            'building' => 'ICT Block',
            'floor' => '1st Floor',
            'is_active' => true,
        ])->assertStatus(201)->json('data.id');

        $largeRoomId = $this->actingAs($f['admin'])->postJson('/api/timetable/rooms', [
            'name' => 'Main Lecture Hall',
            'code' => 'S9-HALL1',
            'capacity' => 60,
            'type' => 'lecture_hall',
            'building' => 'Main Block',
            'is_active' => true,
        ])->assertStatus(201)->json('data.id');

        // 3. Hard capacity block: tinyRoom (1 seat) < 2 active enrolled students
        $this->actingAs($f['admin'])->postJson('/api/timetable/check-conflicts', [
            'teacher_assignment_id' => $f['assignmentA']->id,
            'room_id' => $tinyRoomId,
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '10:00',
        ])->assertStatus(200)
            ->assertJsonPath('data.valid', false)
            ->assertJsonPath('data.conflicts.0.field', 'room_id');

        $this->actingAs($f['admin'])->postJson('/api/timetable/entries', [
            'teacher_assignment_id' => $f['assignmentA']->id,
            'room_id' => $tinyRoomId,
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '10:00',
            'type' => 'lecture',
            'status' => TimetableStatus::DRAFT->value,
        ])->assertStatus(422)->assertJsonValidationErrors(['room_id']);

        // 4. Soft capacity warning: mediumRoom (3 seats >= 2 enrolled, < class capacity 30) succeeds as DRAFT with warning
        $draftResp = $this->actingAs($f['admin'])->postJson('/api/timetable/entries', [
            'teacher_assignment_id' => $f['assignmentA']->id,
            'room_id' => $mediumRoomId,
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '10:00',
            'type' => 'lab',
            'status' => TimetableStatus::DRAFT->value,
        ])->assertStatus(201);

        $entryId = (int) $draftResp->json('data.id');
        $this->assertNotEmpty($draftResp->json('warnings'));
        $this->assertSame('draft', $draftResp->json('data.status'));

        // 5. Room deactivation, capacity shrink below enrolled (2), and deletion are blocked while referenced
        $this->actingAs($f['admin'])->putJson("/api/timetable/rooms/{$mediumRoomId}", [
            'is_active' => false,
        ])->assertStatus(422)->assertJsonValidationErrors(['is_active']);

        $this->actingAs($f['admin'])->putJson("/api/timetable/rooms/{$mediumRoomId}", [
            'capacity' => 1,
        ])->assertStatus(422)->assertJsonValidationErrors(['capacity']);

        $this->actingAs($f['admin'])->deleteJson("/api/timetable/rooms/{$mediumRoomId}")
            ->assertStatus(422);

        // 6. Draft visibility isolation: strictly hidden from student portal, teacher portal, AND /api/timetable/entries
        $this->actingAs($f['studentUser1'])->getJson('/api/student/my-timetable')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');

        $this->actingAs($f['studentUser1'])->getJson('/api/timetable/entries')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');

        $this->actingAs($f['teacherUserA'])->getJson('/api/teacher/my-timetable')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');

        // 7. Teacher unavailability window blocks overlapping schedule
        $this->actingAs($f['admin'])->postJson('/api/timetable/availabilities', [
            'teacher_profile_id' => $f['teacherA']->id,
            'day_of_week' => 2,
            'start_time' => '14:00',
            'end_time' => '16:00',
            'availability_type' => 'unavailable',
            'reason' => 'Departmental Senate Meeting',
        ])->assertStatus(201);

        $this->actingAs($f['admin'])->postJson('/api/timetable/entries', [
            'teacher_assignment_id' => $f['assignmentA']->id,
            'room_id' => $largeRoomId,
            'day_of_week' => 2,
            'start_time' => '14:30',
            'end_time' => '15:30',
            'type' => 'lecture',
            'status' => TimetableStatus::DRAFT->value,
        ])->assertStatus(422)->assertJsonValidationErrors(['teacher_assignment_id']);

        // 8. Cross-cohort student overlap detection: enroll student1 in classB as well
        DB::table('class_student')->insert([
            'class_group_id' => $f['classB']->id,
            'student_profile_id' => $f['student1']->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Class B with Teacher B in Large Hall on Monday 08:30-09:30 overlaps student1's Class A Monday 08:00-10:00!
        $this->actingAs($f['admin'])->postJson('/api/timetable/entries', [
            'teacher_assignment_id' => $f['assignmentB']->id,
            'room_id' => $largeRoomId,
            'day_of_week' => 1,
            'start_time' => '08:30',
            'end_time' => '09:30',
            'type' => 'lecture',
            'status' => TimetableStatus::DRAFT->value,
        ])->assertStatus(422)->assertJsonValidationErrors(['teacher_assignment_id']);

        // 9. Publication lifecycle: Publish -> visible to student & teacher + notifications + audit log
        $this->actingAs($f['registrar'])->postJson('/api/timetable/publish', [
            'entry_ids' => [$entryId],
        ])->assertStatus(200)
            ->assertJsonPath('data.published_count', 1);

        $this->actingAs($f['studentUser1'])->getJson('/api/student/my-timetable')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        $this->actingAs($f['teacherUserA'])->getJson('/api/teacher/my-timetable')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        $this->assertGreaterThanOrEqual(1, $f['studentUser1']->notifications()->count());
        $this->assertGreaterThanOrEqual(1, $f['teacherUserA']->notifications()->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'timetable_published']);

        // 10. Unpublish requires mandatory reason (min:5), hides from portals again
        $this->actingAs($f['registrar'])->postJson('/api/timetable/unpublish', [
            'entry_ids' => [$entryId],
            'reason' => 'No',
        ])->assertStatus(422)->assertJsonValidationErrors(['reason']);

        $this->actingAs($f['registrar'])->postJson('/api/timetable/unpublish', [
            'entry_ids' => [$entryId],
            'reason' => 'Laboratory equipment maintenance reallocation',
        ])->assertStatus(200)->assertJsonPath('data.unpublished_count', 1);

        $this->actingAs($f['studentUser1'])->getJson('/api/student/my-timetable')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');

        // 11. Archive hides cleanly and logs audit
        $this->actingAs($f['registrar'])->postJson('/api/timetable/archive', [
            'entry_ids' => [$entryId],
        ])->assertStatus(200)->assertJsonPath('data.archived_count', 1);

        $this->assertSame('archived', TimetableEntry::findOrFail($entryId)->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'timetable_archived']);
    }

    public function test_pillar_b_attendance_governance_write_guard_overlap_sync_lock_thresholds_and_csv_export(): void
    {
        $f = $this->createStage9Fixture();

        // 1. Configure dynamic institutional attendance minimum to 80%
        Setting::where('key', 'min_attendance_percentage')->update(['value' => '80']);

        // 2. Teacher A creates first session (today 08:00-10:00)
        $session1Id = $this->actingAs($f['teacherUserA'])->postJson('/api/attendance-sessions', [
            'teacher_assignment_id' => $f['assignmentA']->id,
            'session_date' => now()->toDateString(),
            'start_time' => '08:00',
            'end_time' => '10:00',
            'topic' => 'Lecture 1: Architecture',
        ])->assertStatus(201)->json('data.id');

        // 3. Overlapping window (09:00-11:00 on same date for same teacher) is blocked with 422
        $this->actingAs($f['teacherUserA'])->postJson('/api/attendance-sessions', [
            'teacher_assignment_id' => $f['assignmentA']->id,
            'session_date' => now()->toDateString(),
            'start_time' => '09:00',
            'end_time' => '11:00',
            'topic' => 'Overlapping Lecture',
        ])->assertStatus(422)->assertJsonValidationErrors(['session_date']);

        // 4. attendance.view_all write-bypass closed: Registrar can view sessions (200) but cannot mutate/lock/unlock (403)
        $this->actingAs($f['registrar'])->getJson('/api/attendance-sessions')->assertStatus(200);
        $this->actingAs($f['registrar'])->putJson("/api/attendance-sessions/{$session1Id}", [
            'topic' => 'Unauthorized Registrar Edit',
        ])->assertStatus(403);
        $this->actingAs($f['registrar'])->putJson("/api/attendance-sessions/{$session1Id}/records", [
            'records' => [['student_profile_id' => $f['student1']->id, 'status' => 'present']],
        ])->assertStatus(403);
        $this->actingAs($f['registrar'])->postJson("/api/attendance-sessions/{$session1Id}/lock")->assertStatus(403);

        // 5. Teacher A edits session metadata and marks student1 present, student2 absent
        $this->actingAs($f['teacherUserA'])->putJson("/api/attendance-sessions/{$session1Id}", [
            'topic' => 'Lecture 1: Architecture Updated',
        ])->assertStatus(200)->assertJsonPath('data.topic', 'Lecture 1: Architecture Updated');

        $this->actingAs($f['teacherUserA'])->putJson("/api/attendance-sessions/{$session1Id}/records", [
            'records' => [
                ['student_profile_id' => $f['student1']->id, 'status' => 'present', 'remarks' => 'On time'],
                ['student_profile_id' => $f['student2']->id, 'status' => 'absent', 'remarks' => 'Unexcused'],
            ],
        ])->assertStatus(200);

        // 6. Late-enrolled student 3 added to class & registered -> Sync Roster adds cleanly without overwriting
        $studentUser3 = $this->createRoleUser('student', 'S9_STD_003');
        $student3 = StudentProfile::factory()->create([
            'user_id' => $studentUser3->id,
            'program_id' => $f['program']->id,
            'admission_number' => 'EMI/S9/003',
            'first_name' => 'Late',
            'last_name' => 'Enrollee',
            'status' => StudentStatus::ACTIVE->value,
        ]);
        DB::table('class_student')->insert([
            'class_group_id' => $f['classA']->id,
            'student_profile_id' => $student3->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $reg3 = UnitRegistration::create([
            'student_profile_id' => $student3->id,
            'academic_year_id' => $f['ay']->id,
            'semester_id' => $f['sem']->id,
            'status' => 'approved',
        ]);
        UnitRegistrationItem::create([
            'unit_registration_id' => $reg3->id,
            'unit_id' => $f['unit1']->id,
            'status' => 'enrolled',
        ]);

        $this->actingAs($f['teacherUserA'])->postJson("/api/attendance-sessions/{$session1Id}/sync-roster")
            ->assertStatus(200)
            ->assertJsonPath('added_count', 1);

        $this->assertDatabaseHas('attendance_records', [
            'attendance_session_id' => $session1Id,
            'student_profile_id' => $student3->id,
            'status' => 'absent',
        ]);

        // 7. Manual Lock & Unlock with mandatory audit reason + override audit log
        $this->actingAs($f['admin'])->postJson("/api/attendance-sessions/{$session1Id}/lock")
            ->assertStatus(200)
            ->assertJsonPath('data.is_locked', true);

        // Teacher cannot edit locked session
        $this->actingAs($f['teacherUserA'])->putJson("/api/attendance-sessions/{$session1Id}/records", [
            'records' => [['student_profile_id' => $f['student1']->id, 'status' => 'late']],
        ])->assertStatus(422);

        // Admin override on locked session logs attendance_lock_overridden
        $this->actingAs($f['admin'])->putJson("/api/attendance-sessions/{$session1Id}/records", [
            'records' => [['student_profile_id' => $student3->id, 'status' => 'present', 'remarks' => 'Late arrival verified']],
            'override_reason' => 'Approved late arrival documentation',
        ])->assertStatus(200);
        $this->assertDatabaseHas('audit_logs', ['action' => 'attendance_lock_overridden']);

        // Unlock requires reason >= 5 chars
        $this->actingAs($f['admin'])->postJson("/api/attendance-sessions/{$session1Id}/unlock", ['reason' => 'abc'])
            ->assertStatus(422)->assertJsonValidationErrors(['reason']);

        $this->actingAs($f['admin'])->postJson("/api/attendance-sessions/{$session1Id}/unlock", [
            'reason' => 'Re-opened by Academic Registrar for verified roster correction',
        ])->assertStatus(200)->assertJsonPath('data.is_locked', false);
        $this->assertDatabaseHas('audit_logs', ['action' => 'attendance_session_unlocked']);

        // 8. Second session so student1 has 1/2 (50% < 80% threshold!) and student3 has 2/2 (100% eligible)
        $session2Id = $this->actingAs($f['teacherUserA'])->postJson('/api/attendance-sessions', [
            'teacher_assignment_id' => $f['assignmentA']->id,
            'session_date' => now()->toDateString(),
            'start_time' => '11:00',
            'end_time' => '13:00',
            'topic' => 'Lecture 2: Patterns',
        ])->assertStatus(201)->json('data.id');

        $this->actingAs($f['teacherUserA'])->putJson("/api/attendance-sessions/{$session2Id}/records", [
            'records' => [
                ['student_profile_id' => $f['student1']->id, 'status' => 'absent'],
                ['student_profile_id' => $f['student2']->id, 'status' => 'absent'],
                ['student_profile_id' => $student3->id, 'status' => 'present'],
            ],
        ])->assertStatus(200);

        // 9. Student portal respects dynamic 80% DB threshold
        $this->actingAs($f['studentUser1'])->getJson('/api/student/attendance')
            ->assertStatus(200)
            ->assertJsonPath('data.summary.min_attendance_percentage', 80)
            ->assertJsonPath('data.summary.attendance_rate', 50)
            ->assertJsonPath('data.summary.standing', 'ineligible')
            ->assertJsonPath('data.summary.below_threshold_units_count', 1);

        // 10. Teacher assignment summary returns standings & blocks unrelated Teacher B
        $this->actingAs($f['teacherUserB'])->getJson("/api/attendance-sessions/assignment-summary/{$f['assignmentA']->id}")
            ->assertStatus(403);

        $this->actingAs($f['teacherUserA'])->getJson("/api/attendance-sessions/assignment-summary/{$f['assignmentA']->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.min_attendance_percentage', 80)
            ->assertJsonPath('data.total_sessions', 2)
            ->assertJsonPath('data.below_threshold_count', 2);

        // 11. Fixed Attendance Deficit Report (per_unit + overall) & formula-safe CSV export
        $deficitResp = $this->actingAs($f['admin'])->getJson('/api/reports/academic/attendance-deficit?scope=per_unit')
            ->assertStatus(200)
            ->assertJsonPath('meta.threshold', 80)
            ->assertJsonPath('meta.scope', 'per_unit');

        $rows = collect($deficitResp->json('data'));
        $s1Row = $rows->firstWhere('admission_number', 'EMI/S9/001');
        $this->assertNotNull($s1Row);
        $this->assertSame(2, $s1Row['total_sessions']);
        $this->assertEquals(50.0, (float) $s1Row['attendance_rate']);
        $this->assertNull($rows->firstWhere('admission_number', 'EMI/S9/003')); // 100% eligible excluded

        // Export blocked for unauthorized roles
        $this->actingAs($f['studentUser1'])->get('/api/reports/academic/attendance-deficit/export')->assertStatus(403);
        $this->actingAs($f['finance'])->get('/api/reports/academic/attendance-deficit/export')->assertStatus(403);

        // Formula-injection neutralization check (=CMD("calc") must be prefixed with apostrophe in CSV)
        $csvResp = $this->actingAs($f['admin'])->get('/api/reports/academic/attendance-deficit/export?scope=per_unit');
        $csvResp->assertStatus(200);
        $csvContent = $csvResp->streamedContent();
        $this->assertStringContainsString('EMI/S9/001', $csvContent);
        $this->assertStringContainsString("'=CMD(", $csvContent);
        $this->assertStringNotContainsString(',=CMD(', $csvContent);
    }

    public function test_pillar_c_notifications_self_service_preferences_templates_announcements_delivery_and_security(): void
    {
        $f = $this->createStage9Fixture();
        $dispatcher = app(NotificationDispatchService::class);

        // 1. Self-service inbox: mark-as-unread, delete, clear-read & anti-IDOR
        $dispatcher->notifyUser($f['studentUser1'], 'Grade Notice', 'Your coursework score was recorded.', 'academic', '/academic-records', 'success');
        $dispatcher->notifyUser($f['studentUser1'], 'Fee Reminder', 'Please verify your statement.', 'finance', '/my-fees', 'warning');

        $notifList = $this->actingAs($f['studentUser1'])->getJson('/api/notifications?severity=warning&search=statement')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
        $notifId = (string) $notifList->json('data.0.id');

        // Anti-IDOR: student2 cannot mark-unread or delete student1's notification
        $this->actingAs($f['studentUser2'])->postJson("/api/notifications/{$notifId}/mark-as-unread")->assertStatus(403);
        $this->actingAs($f['studentUser2'])->deleteJson("/api/notifications/{$notifId}")->assertStatus(403);

        // Mark read -> mark unread -> mark read -> clear read
        $this->actingAs($f['studentUser1'])->postJson("/api/notifications/{$notifId}/mark-as-read")->assertStatus(200)->assertJsonPath('data.is_read', true);
        $this->actingAs($f['studentUser1'])->postJson("/api/notifications/{$notifId}/mark-as-unread")->assertStatus(200)->assertJsonPath('data.is_read', false);
        $this->actingAs($f['studentUser1'])->postJson("/api/notifications/{$notifId}/mark-as-read")->assertStatus(200);
        $this->actingAs($f['studentUser1'])->deleteJson('/api/notifications/clear-read')
            ->assertStatus(200)
            ->assertJsonPath('deleted_count', 1);

        // 2. Notification preferences: mandatory security in-app stays locked ON; academic opt-out suppresses academic in-app
        $this->actingAs($f['studentUser1'])->putJson('/api/notifications/preferences', [
            'preferences' => [
                ['category' => 'security', 'in_app_enabled' => false, 'email_enabled' => true, 'sms_enabled' => false],
                ['category' => 'academic', 'in_app_enabled' => false, 'email_enabled' => true, 'sms_enabled' => true],
            ],
        ])->assertStatus(200);

        $prefs = collect($this->actingAs($f['studentUser1'])->getJson('/api/notifications/preferences')->json('data.preferences'));
        $this->assertTrue((bool) $prefs->firstWhere('category', 'security')['in_app_enabled']);
        $this->assertFalse((bool) $prefs->firstWhere('category', 'academic')['in_app_enabled']);

        $beforeCount = $f['studentUser1']->notifications()->count();
        $dispatcher->notifyUser($f['studentUser1'], 'Suppressed Academic Alert', 'Should respect opt-out.', 'academic');
        $this->assertSame($beforeCount, $f['studentUser1']->notifications()->count());

        $dispatcher->notifyUser($f['studentUser1'], 'Mandatory Security Alert', 'Password login detected.', 'security');
        $this->assertSame($beforeCount + 1, $f['studentUser1']->notifications()->count());

        // Re-enable academic in-app for subsequent announcement assertions
        $this->actingAs($f['studentUser1'])->putJson('/api/notifications/preferences', [
            'preferences' => [
                ['category' => 'academic', 'in_app_enabled' => true, 'email_enabled' => true, 'sms_enabled' => true],
            ],
        ])->assertStatus(200);

        // 3. Notification Templates CRUD, safe allowlisted variable preview & RBAC
        $this->actingAs($f['registrar'])->postJson('/api/communications/templates', [
            'code' => 'unauth_tpl',
            'name' => 'Blocked',
            'category' => 'academic',
            'severity' => 'info',
            'title_template' => 'Test',
            'body_template' => 'Test',
        ])->assertStatus(403);

        $systemTpl = NotificationTemplate::where('code', 'timetable_published')->firstOrFail();
        $this->actingAs($f['admin'])->deleteJson("/api/communications/templates/{$systemTpl->id}")
            ->assertStatus(422);

        $tplResp = $this->actingAs($f['admin'])->postJson('/api/communications/templates', [
            'code' => 'stage9_custom_notice',
            'name' => 'Stage 9 Custom Notice',
            'category' => 'academic',
            'severity' => 'info',
            'title_template' => 'Hello {{student_name}} ({{blocked_var}})',
            'body_template' => 'Unit {{unit_code}} starts on {{day}}.',
            'allowed_variables' => ['student_name', 'unit_code', 'day'],
            'default_channels' => ['database'],
        ])->assertStatus(201);
        $tplId = (int) $tplResp->json('data.id');

        $preview = $this->actingAs($f['admin'])->postJson("/api/communications/templates/{$tplId}/preview", [
            'variables' => [
                'student_name' => "Amina\r\nBcc:evil@test.com",
                'unit_code' => 'ICT901',
                'day' => 'Monday',
                'blocked_var' => 'INJECTED_SECRET',
            ],
        ])->assertStatus(200);

        // CR/LF stripped AND non-allowlisted placeholder NOT interpolated!
        $this->assertStringNotContainsString("\r", (string) $preview->json('data.title'));
        $this->assertStringNotContainsString("\n", (string) $preview->json('data.title'));
        $this->assertStringNotContainsString('INJECTED_SECRET', (string) $preview->json('data.title'));
        $this->assertStringContainsString('ICT901', (string) $preview->json('data.body'));

        // 4. Targeted Announcements: preview -> draft -> publish -> active banner -> archive
        $this->actingAs($f['studentUser1'])->postJson('/api/communications/announcements', [
            'title' => 'Student Hack',
            'body' => 'Unauthorized',
            'target_scope' => 'all',
        ])->assertStatus(403);

        // Department-scoped recipient resolution covers both students in programs under the department AND teachers in department_teacher pivot
        $this->actingAs($f['registrar'])->postJson('/api/communications/announcements/preview-recipients', [
            'target_scope' => 'department',
            'target_ids' => [$f['dept']->id],
        ])->assertStatus(200)->assertJsonPath('data.recipients_count', 4); // 2 students + 2 teachers

        $this->actingAs($f['registrar'])->postJson('/api/communications/announcements/preview-recipients', [
            'target_scope' => 'class_group',
            'target_ids' => [$f['classA']->id],
        ])->assertStatus(200)->assertJsonPath('data.recipients_count', 3); // 2 active students + 1 active assigned teacherA

        $annId = (int) $this->actingAs($f['registrar'])->postJson('/api/communications/announcements', [
            'title' => 'ICT Cohort A Practical Briefing',
            'body' => 'Report to ICT Lab 2 at 08:00 AM.',
            'category' => 'academic',
            'severity' => 'warning',
            'target_scope' => 'class_group',
            'target_ids' => [$f['classA']->id],
            'channels' => ['database', 'mail', 'sms'],
            'is_pinned' => true,
            'publish_now' => true,
        ])->assertStatus(201)
            ->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.recipients_count', 3)
            ->json('data.id');

        // Student1 in Class A sees the active pinned announcement; Finance officer does NOT!
        $this->actingAs($f['studentUser1'])->getJson('/api/notifications/announcements/active')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'ICT Cohort A Practical Briefing');

        $this->actingAs($f['finance'])->getJson('/api/notifications/announcements/active')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');

        // With safe defaults (mail=false, sms=false), deliveries were logged as 'skipped' without external error
        $this->assertDatabaseHas('notification_deliveries', [
            'announcement_id' => $annId,
            'channel' => 'mail',
            'status' => 'skipped',
        ]);
        $this->assertDatabaseHas('notification_deliveries', [
            'announcement_id' => $annId,
            'channel' => 'sms',
            'status' => 'skipped',
        ]);

        // Archive removes announcement from active banner
        $this->actingAs($f['registrar'])->postJson("/api/communications/announcements/{$annId}/archive")
            ->assertStatus(200)->assertJsonPath('data.status', 'archived');
        $this->actingAs($f['studentUser1'])->getJson('/api/notifications/announcements/active')
            ->assertStatus(200)->assertJsonCount(0, 'data');

        // 5. Multi-channel delivery ON + Failure + Retry isolation
        Mail::fake();
        Setting::where('key', 'mail_notifications_enabled')->update(['value' => 'true']);
        Setting::where('key', 'sms_notifications_enabled')->update(['value' => 'true']);
        Setting::where('key', 'sms_driver')->update(['value' => 'webhook']);
        Config::set('services.sms.webhook_url', ''); // Deliberately unconfigured webhook -> fails cleanly

        $dispatcher->notifyUser(
            user: $f['studentUser1'],
            title: 'Multi-Channel Dispatch Check',
            message: 'Testing email + SMS delivery tracking.',
            category: 'academic',
            actionUrl: '/notifications',
            severity: 'info',
            meta: [],
            channels: ['database', 'mail', 'sms']
        );

        $this->assertDatabaseHas('notification_deliveries', [
            'user_id' => $f['studentUser1']->id,
            'channel' => 'mail',
            'status' => 'sent',
            'subject' => 'Multi-Channel Dispatch Check',
        ]);

        $failedSms = NotificationDelivery::where('user_id', $f['studentUser1']->id)
            ->where('channel', 'sms')
            ->where('status', 'failed')
            ->latest('id')
            ->firstOrFail();

        // Switch SMS driver back to 'log' and retry via admin communications endpoint -> transitions to 'sent'
        Setting::where('key', 'sms_driver')->update(['value' => 'log']);
        $this->actingAs($f['admin'])->postJson("/api/communications/deliveries/{$failedSms->id}/retry")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'sent');

        // 6. Settings boolean/driver validation & AuditLog sensitive key redaction
        $mailSetting = Setting::where('key', 'mail_notifications_enabled')->firstOrFail();
        $this->actingAs($f['superAdmin'])->postJson('/api/settings/bulk-update', [
            'settings' => [['id' => $mailSetting->id, 'value' => 'not-a-bool']],
        ])->assertStatus(422);

        $this->actingAs($f['superAdmin'])->postJson('/api/settings/bulk-update', [
            'settings' => [['id' => $mailSetting->id, 'value' => 'false']],
        ])->assertStatus(200);
        $this->assertSame('false', $mailSetting->fresh()->value);

        $audit = AuditLog::create([
            'user_id' => $f['admin']->id,
            'action' => 'stage9_secret_redaction_check',
            'new_values' => [
                'mail_password' => 'super-secret-smtp-pass',
                'sms_api_key' => 'sk_live_99999',
                'safe_field' => 'visible_value',
            ],
        ]);
        $this->assertSame('********', $audit->fresh()->new_values['mail_password']);
        $this->assertSame('********', $audit->fresh()->new_values['sms_api_key']);
        $this->assertSame('visible_value', $audit->fresh()->new_values['safe_field']);
    }
}
