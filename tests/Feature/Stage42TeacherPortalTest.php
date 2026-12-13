<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\StudentStatus;
use App\Enums\TeacherStatus;
use App\Models\AcademicYear;
use App\Models\Assessment;
use App\Models\AssessmentScore;
use App\Models\AssessmentType;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\ClassGroup;
use App\Models\Department;
use App\Models\Intake;
use App\Models\Program;
use App\Models\Role;
use App\Models\Room;
use App\Models\Semester;
use App\Models\StudentProfile;
use App\Models\StudentUnitResult;
use App\Models\TeacherAssignment;
use App\Models\TeacherProfile;
use App\Models\TimetableEntry;
use App\Models\Unit;
use App\Models\UnitRegistration;
use App\Models\UnitRegistrationItem;
use App\Models\User;
use App\Notifications\AmsDatabaseNotification;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Stage42TeacherPortalTest extends TestCase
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

    /**
     * Seed two teachers in the SAME department with strictly separate classes, units, students,
     * assessments, attendance sessions, published & unpublished results, and schedules.
     *
     * @return array<string, mixed>
     */
    protected function seedTwoTeachersEcosystem(): array
    {
        $dept = Department::create([
            'code' => 'ENG',
            'name' => 'Engineering & Applied Sciences',
            'description' => 'Civil, electrical, and mechanical engineering',
            'is_active' => true,
        ]);

        $program = Program::create([
            'department_id' => $dept->id,
            'code' => 'DEE',
            'name' => 'Diploma in Electrical Engineering',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);

        $ay = AcademicYear::create([
            'code' => 'AY2026',
            'name' => 'Academic Year 2026/2027',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_current' => true,
            'is_active' => true,
        ]);

        $sem1 = Semester::create([
            'academic_year_id' => $ay->id,
            'code' => 'S1-26',
            'name' => 'Semester 1 2026',
            'start_date' => '2026-01-10',
            'end_date' => '2026-05-15',
            'is_current' => true,
            'is_active' => true,
        ]);

        $intake = Intake::create([
            'academic_year_id' => $ay->id,
            'name' => 'Jan 2026 Intake',
            'start_date' => '2026-01-05',
            'end_date' => '2026-01-31',
            'is_active' => true,
        ]);

        // Two distinct units in the SAME department
        $unitA = Unit::create([
            'department_id' => $dept->id,
            'code' => 'EE101',
            'name' => 'Circuit Analysis I',
            'credit_hours' => 4,
            'type' => 'Core',
            'is_active' => true,
        ]);
        $unitB = Unit::create([
            'department_id' => $dept->id,
            'code' => 'EE202',
            'name' => 'Power Systems Protection',
            'credit_hours' => 3,
            'type' => 'Core',
            'is_active' => true,
        ]);
        $program->units()->attach([$unitA->id, $unitB->id]);

        // Two distinct classes in the SAME department/program (Teacher A MUST NOT see Class B!)
        $classA = ClassGroup::create([
            'code' => 'DEE-26A',
            'name' => 'DEE 2026 Cohort A',
            'program_id' => $program->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem1->id,
            'intake_id' => $intake->id,
            'capacity' => 30,
            'is_active' => true,
        ]);
        $classB = ClassGroup::create([
            'code' => 'DEE-26B',
            'name' => 'DEE 2026 Cohort B',
            'program_id' => $program->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem1->id,
            'intake_id' => $intake->id,
            'capacity' => 30,
            'is_active' => true,
        ]);

        // Teacher A & Teacher B (both in the same department)
        $userTeacherA = $this->createUserWithRole('teacher', [
            'username' => 'STF/42/A01',
            'name' => 'Dr. Grace Ochieng',
            'email' => 'grace.teacher@emining.test',
        ]);
        $teacherA = TeacherProfile::create([
            'user_id' => $userTeacherA->id,
            'employee_number' => 'STF/42/A01',
            'first_name' => 'Grace',
            'last_name' => 'Ochieng',
            'phone' => '+254711420001',
            'address' => 'Eldoret Faculty Wing',
            'hire_date' => '2023-02-01',
            'qualifications' => ['MSc Electrical Engineering', 'BEd Technology'],
            'status' => TeacherStatus::ACTIVE,
        ]);
        $teacherA->departments()->attach($dept->id);

        $userTeacherB = $this->createUserWithRole('teacher', [
            'username' => 'STF/42/B02',
            'name' => 'Mr. Samuel Njoroge',
            'email' => 'samuel.teacher@emining.test',
        ]);
        $teacherB = TeacherProfile::create([
            'user_id' => $userTeacherB->id,
            'employee_number' => 'STF/42/B02',
            'first_name' => 'Samuel',
            'last_name' => 'Njoroge',
            'phone' => '+254722420002',
            'hire_date' => '2024-01-15',
            'status' => TeacherStatus::ACTIVE,
        ]);
        $teacherB->departments()->attach($dept->id);

        // Assignments: Teacher A -> Class A + Unit A; Teacher B -> Class B + Unit B
        $taA = TeacherAssignment::create([
            'teacher_profile_id' => $teacherA->id,
            'class_group_id' => $classA->id,
            'unit_id' => $unitA->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem1->id,
        ]);
        $taB = TeacherAssignment::create([
            'teacher_profile_id' => $teacherB->id,
            'class_group_id' => $classB->id,
            'unit_id' => $unitB->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem1->id,
        ]);

        // Students: Student A in Class A; Student B in Class B
        $userStudentA = $this->createUserWithRole('student', ['username' => 'EMI/42/A01', 'name' => 'Faith Assigned', 'email' => 'faith.a@emining.test']);
        $studentA = StudentProfile::create([
            'user_id' => $userStudentA->id,
            'admission_number' => 'EMI/42/A01',
            'first_name' => 'Faith',
            'last_name' => 'Assigned',
            'gender' => 'Female',
            'program_id' => $program->id,
            'intake_id' => $intake->id,
            'status' => StudentStatus::ACTIVE,
        ]);
        $classA->students()->attach($studentA->id, ['status' => 'active']);

        $userStudentB = $this->createUserWithRole('student', ['username' => 'EMI/42/B02', 'name' => 'Kevin Unassigned', 'email' => 'kevin.b@emining.test']);
        $studentB = StudentProfile::create([
            'user_id' => $userStudentB->id,
            'admission_number' => 'EMI/42/B02',
            'first_name' => 'Kevin',
            'last_name' => 'Unassigned',
            'gender' => 'Male',
            'program_id' => $program->id,
            'intake_id' => $intake->id,
            'status' => StudentStatus::ACTIVE,
        ]);
        $classB->students()->attach($studentB->id, ['status' => 'active']);

        $regA = UnitRegistration::create([
            'student_profile_id' => $studentA->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem1->id,
            'status' => 'approved',
        ]);
        UnitRegistrationItem::create(['unit_registration_id' => $regA->id, 'unit_id' => $unitA->id, 'status' => 'enrolled']);

        // Attendance session for Teacher A
        $sessA = AttendanceSession::create([
            'teacher_assignment_id' => $taA->id,
            'session_date' => '2026-02-10',
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
            'topic' => 'Ohm Law & Series Circuits',
        ]);
        AttendanceRecord::create(['attendance_session_id' => $sessA->id, 'student_profile_id' => $studentA->id, 'status' => 'present']);

        // Timetable entry for Teacher A
        $room = Room::create(['name' => 'Lab E1', 'capacity' => 40, 'type' => 'laboratory']);
        TimetableEntry::create([
            'teacher_assignment_id' => $taA->id,
            'room_id' => $room->id,
            'day_of_week' => 1,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
            'type' => 'lecture',
        ]);

        // Assessments: Teacher A vs Teacher B
        $catType = AssessmentType::create(['name' => 'CAT 1', 'code' => 'T42CAT', 'default_weight' => 30, 'is_active' => true]);
        $assA = Assessment::create([
            'teacher_assignment_id' => $taA->id,
            'assessment_type_id' => $catType->id,
            'title' => 'EE101 Circuit Lab CAT',
            'max_score' => 30,
            'weight' => 30,
            'status' => 'published',
            'due_date' => '2026-03-05',
        ]);
        $assB = Assessment::create([
            'teacher_assignment_id' => $taB->id,
            'assessment_type_id' => $catType->id,
            'title' => 'EE202 Secret Teacher B Exam',
            'max_score' => 30,
            'weight' => 30,
            'status' => 'published',
            'due_date' => '2026-03-06',
        ]);
        AssessmentScore::create(['assessment_id' => $assA->id, 'student_profile_id' => $studentA->id, 'score' => 24]);
        AssessmentScore::create(['assessment_id' => $assB->id, 'student_profile_id' => $studentB->id, 'score' => 28]);

        // Results: 1 published for Student A (EE101), 1 UNPUBLISHED for Student A (EE101 in sem2/hidden), 1 published for Student B (EE202)
        StudentUnitResult::create([
            'student_profile_id' => $studentA->id,
            'unit_id' => $unitA->id,
            'semester_id' => $sem1->id,
            'coursework_score' => 24,
            'exam_score' => 56,
            'total_score' => 80,
            'grade' => 'A',
            'grade_point' => 4.0,
            'credit_hours' => 4,
            'credit_points' => 16,
            'result_status' => 'pass',
            'is_published' => true,
        ]);
        StudentUnitResult::create([
            'student_profile_id' => $studentA->id,
            'unit_id' => $unitB->id,
            'semester_id' => $sem1->id,
            'coursework_score' => 10,
            'exam_score' => 15,
            'total_score' => 25,
            'grade' => 'F',
            'grade_point' => 0.0,
            'credit_hours' => 3,
            'credit_points' => 0,
            'result_status' => 'fail',
            'is_published' => false,
        ]);
        StudentUnitResult::create([
            'student_profile_id' => $studentB->id,
            'unit_id' => $unitB->id,
            'semester_id' => $sem1->id,
            'coursework_score' => 28,
            'exam_score' => 52,
            'total_score' => 80,
            'grade' => 'A',
            'grade_point' => 4.0,
            'credit_hours' => 3,
            'credit_points' => 12,
            'result_status' => 'pass',
            'is_published' => true,
        ]);

        // Notifications
        $userTeacherA->notify(new AmsDatabaseNotification(
            title: 'Teaching Assignment Confirmed',
            message: 'You are assigned EE101 for DEE-26A.',
            category: 'teaching',
            actionUrl: '/teacher/responsibilities'
        ));
        $userTeacherB->notify(new AmsDatabaseNotification(
            title: 'PRIVATE TEACHER B NOTICE',
            message: 'Strictly private for Teacher B.',
            category: 'teaching'
        ));

        return compact(
            'dept', 'program', 'ay', 'sem1', 'intake',
            'unitA', 'unitB', 'classA', 'classB',
            'userTeacherA', 'teacherA', 'userTeacherB', 'teacherB',
            'taA', 'taB', 'userStudentA', 'studentA', 'userStudentB', 'studentB'
        );
    }

    public function test_unauthenticated_and_non_teacher_roles_are_strictly_blocked_from_teacher_portal(): void
    {
        $f = $this->seedTwoTeachersEcosystem();

        $endpoints = [
            '/api/teacher/classes',
            '/api/teacher/units',
            '/api/teacher/students',
            "/api/teacher/students/{$f['studentA']->id}",
            '/api/teacher/responsibilities',
            '/api/teacher/academic-records',
        ];

        // 1. Unauthenticated -> 401
        foreach ($endpoints as $url) {
            $this->getJson($url)->assertStatus(401);
        }

        // 2. All 6 non-teacher roles -> 403 Forbidden
        foreach (['super_admin', 'admin', 'registrar', 'admissions_officer', 'finance_officer', 'student'] as $roleSlug) {
            $other = $this->createUserWithRole($roleSlug);
            foreach ($endpoints as $url) {
                $this->actingAs($other)->getJson($url)->assertStatus(403);
            }
        }
    }

    public function test_teacher_portal_returns_strictly_assigned_classes_units_students_responsibilities_and_records(): void
    {
        $f = $this->seedTwoTeachersEcosystem();
        $userA = $f['userTeacherA'];

        // 1. Profile includes departments, qualifications & responsibilities_summary
        $this->actingAs($userA)->getJson('/api/profile')
            ->assertStatus(200)
            ->assertJsonPath('data.teacher_profile.employee_number', 'STF/42/A01')
            ->assertJsonPath('data.teacher_profile.departments.0.code', 'ENG')
            ->assertJsonPath('data.teacher_profile.responsibilities_summary.total_assignments', 1)
            ->assertJsonPath('data.teacher_profile.responsibilities_summary.distinct_classes', 1)
            ->assertJsonPath('data.teacher_profile.responsibilities_summary.distinct_units', 1);

        // 2. My Classes — ONLY DEE-26A (NEVER DEE-26B in the same department!)
        $clsRes = $this->actingAs($userA)->getJson('/api/teacher/classes')
            ->assertStatus(200)
            ->assertJsonPath('data.has_profile', true)
            ->assertJsonPath('data.summary.assigned_classes_count', 1)
            ->assertJsonPath('data.summary.total_students', 1)
            ->assertJsonCount(1, 'data.classes')
            ->assertJsonPath('data.classes.0.code', 'DEE-26A')
            ->assertJsonPath('data.classes.0.department.code', 'ENG');
        $this->assertStringNotContainsString('DEE-26B', (string) json_encode($clsRes->json()));

        // 3. My Units — ONLY EE101 (NEVER EE202!)
        $unitRes = $this->actingAs($userA)->getJson('/api/teacher/units')
            ->assertStatus(200)
            ->assertJsonPath('data.summary.distinct_units_count', 1)
            ->assertJsonPath('data.summary.total_credit_hours', 4)
            ->assertJsonCount(1, 'data.units')
            ->assertJsonPath('data.units.0.unit_code', 'EE101')
            ->assertJsonPath('data.units.0.class_group.code', 'DEE-26A');
        $this->assertStringNotContainsString('EE202', (string) json_encode($unitRes->json()));

        // 4. My Students — ONLY Faith (Class A), NEVER Kevin (Class B)
        $stuRes = $this->actingAs($userA)->getJson('/api/teacher/students')
            ->assertStatus(200)
            ->assertJsonPath('data.summary.total_students', 1)
            ->assertJsonCount(1, 'data.students')
            ->assertJsonPath('data.students.0.admission_number', 'EMI/42/A01')
            ->assertJsonPath('data.pagination.total', 1);
        $this->assertStringNotContainsString('EMI/42/B02', (string) json_encode($stuRes->json()));
        $this->assertStringNotContainsString('Kevin', (string) json_encode($stuRes->json()));

        // Authorized student detail succeeds (200)
        $this->actingAs($userA)->getJson("/api/teacher/students/{$f['studentA']->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.admission_number', 'EMI/42/A01')
            ->assertJsonPath('data.attendance_summary.attendance_rate', 100)
            ->assertJsonCount(1, 'data.coursework')
            ->assertJsonCount(1, 'data.published_results');

        // 5. Teaching Responsibilities — factual DB counts & schedule
        $respRes = $this->actingAs($userA)->getJson('/api/teacher/responsibilities')
            ->assertStatus(200)
            ->assertJsonPath('data.summary.total_assignments', 1)
            ->assertJsonPath('data.summary.scheduled_sessions_count', 1)
            ->assertJsonCount(1, 'data.responsibilities')
            ->assertJsonPath('data.responsibilities.0.attendance_sessions_count', 1)
            ->assertJsonPath('data.responsibilities.0.assessments_count', 1)
            ->assertJsonCount(1, 'data.schedule')
            ->assertJsonPath('data.schedule.0.day_of_week', 'Monday');
        $this->assertStringNotContainsString('EE202', (string) json_encode($respRes->json()));

        // 6. Academic Records — Teacher A's coursework, published results ONLY, student progress
        $recRes = $this->actingAs($userA)->getJson('/api/teacher/academic-records')
            ->assertStatus(200)
            ->assertJsonPath('data.summary.assessments_count', 1)
            ->assertJsonPath('data.summary.published_results_count', 1)
            ->assertJsonCount(1, 'data.coursework')
            ->assertJsonPath('data.coursework.0.title', 'EE101 Circuit Lab CAT')
            ->assertJsonCount(1, 'data.published_results')
            ->assertJsonPath('data.published_results.0.unit_code', 'EE101')
            ->assertJsonCount(1, 'data.student_progress')
            ->assertJsonPath('data.student_progress.0.admission_number', 'EMI/42/A01');

        $recJson = (string) json_encode($recRes->json());
        $this->assertStringNotContainsString('EE202', $recJson);
        $this->assertStringNotContainsString('Secret Teacher B Exam', $recJson);
        $this->assertStringNotContainsString('EMI/42/B02', $recJson);
    }

    public function test_teacher_data_isolation_tampering_blocks_and_cross_role_enforcement(): void
    {
        $f = $this->seedTwoTeachersEcosystem();
        $userA = $f['userTeacherA'];
        $studentA = $f['studentA'];
        $studentB = $f['studentB'];

        // 1. URL / query param tampering to access Class B or Unit B returns empty (never leaks Student B)
        $this->actingAs($userA)->getJson("/api/teacher/students?class_group_id={$f['classB']->id}")
            ->assertStatus(200)
            ->assertJsonCount(0, 'data.students');
        $this->actingAs($userA)->getJson("/api/teacher/students?unit_id={$f['unitB']->id}")
            ->assertStatus(200)
            ->assertJsonCount(0, 'data.students');

        // 2. Direct IDOR to Student B via BOTH /api/teacher/students/{B} AND /api/students/{B} returns 403!
        $this->actingAs($userA)->getJson("/api/teacher/students/{$studentB->id}")->assertStatus(403);
        $this->actingAs($userA)->getJson("/api/students/{$studentB->id}")->assertStatus(403);

        // Hardened /api/students index for teacher ONLY returns Student A (never Student B!)
        $legacyStudents = $this->actingAs($userA)->getJson('/api/students')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.admission_number', 'EMI/42/A01');
        $this->assertStringNotContainsString('EMI/42/B02', (string) json_encode($legacyStudents->json(), JSON_UNESCAPED_SLASHES));

        // Assigned student view via /api/students/{A} works (200)
        $this->actingAs($userA)->getJson("/api/students/{$studentA->id}")->assertStatus(200);

        // 3. Cross-teacher isolation: Teacher A cannot view or modify Teacher B's profile
        $this->actingAs($userA)->getJson("/api/teachers/{$f['teacherB']->id}")->assertStatus(403);
        $this->actingAs($userA)->putJson("/api/teachers/{$f['teacherB']->id}", ['phone' => '0700000000'])->assertStatus(403);

        // 4. Permitted profile updates persist; restricted institutional fields rejected with 422
        $this->actingAs($userA)->putJson('/api/profile', [
            'name' => 'Dr. Grace M. Ochieng',
            'email' => 'grace.updated@emining.test',
            'phone' => '+254799420099',
            'address' => 'Engineering Block B',
        ])->assertStatus(200)
            ->assertJsonPath('data.user.name', 'Dr. Grace M. Ochieng')
            ->assertJsonPath('data.teacher_profile.phone', '+254799420099');

        foreach ([
            ['name' => 'Grace', 'employee_number' => 'STF/HACK/999'],
            ['name' => 'Grace', 'status' => 'inactive'],
            ['name' => 'Grace', 'hire_date' => '2020-01-01'],
            ['name' => 'Grace', 'department_ids' => [$f['dept']->id]],
            ['name' => 'Grace', 'roles' => ['super_admin']],
        ] as $tamperPayload) {
            $this->actingAs($userA)->putJson('/api/profile', $tamperPayload)->assertStatus(422);
        }

        // 5. Teacher blocked from admin endpoints & student-only endpoints (403)
        $this->actingAs($userA)->getJson('/api/users')->assertStatus(403);
        $this->actingAs($userA)->getJson('/api/roles')->assertStatus(403);
        $this->actingAs($userA)->getJson('/api/audit-logs')->assertStatus(403);
        $this->actingAs($userA)->getJson('/api/finance/fee-structures')->assertStatus(403);
        $this->actingAs($userA)->getJson('/api/student/program')->assertStatus(403);
        $this->actingAs($userA)->getJson('/api/student/fees')->assertStatus(403);

        // 6. Hardened /api/assessments strictly isolates Teacher A from Teacher B AND blocks students (403)
        $assRes = $this->actingAs($userA)->getJson('/api/assessments')->assertStatus(200);
        $this->assertStringContainsString('EE101 Circuit Lab CAT', (string) json_encode($assRes->json()));
        $this->assertStringNotContainsString('EE202 Secret Teacher B Exam', (string) json_encode($assRes->json()));
        $this->actingAs($f['userStudentA'])->getJson('/api/assessments')->assertStatus(403);

        // 7. Teacher notifications strictly isolated
        $notifRes = $this->actingAs($userA)->getJson('/api/notifications')->assertStatus(200);
        $this->assertStringContainsString('Teaching Assignment Confirmed', (string) json_encode($notifRes->json()));
        $this->assertStringNotContainsString('PRIVATE TEACHER B NOTICE', (string) json_encode($notifRes->json()));
    }

    public function test_unlinked_teacher_receives_graceful_empty_states_across_all_portal_endpoints(): void
    {
        $f = $this->seedTwoTeachersEcosystem();
        $unlinkedTeacher = $this->createUserWithRole('teacher', ['username' => 'STF/PENDING/001', 'name' => 'Pending Lecturer']);

        $this->actingAs($unlinkedTeacher)->getJson('/api/teacher/classes')
            ->assertStatus(200)
            ->assertJsonPath('data.has_profile', false)
            ->assertJsonCount(0, 'data.classes');

        $this->actingAs($unlinkedTeacher)->getJson('/api/teacher/units')
            ->assertStatus(200)
            ->assertJsonPath('data.has_profile', false)
            ->assertJsonCount(0, 'data.units');

        $this->actingAs($unlinkedTeacher)->getJson('/api/teacher/students')
            ->assertStatus(200)
            ->assertJsonPath('data.has_profile', false)
            ->assertJsonCount(0, 'data.students');

        $this->actingAs($unlinkedTeacher)->getJson("/api/teacher/students/{$f['studentA']->id}")
            ->assertStatus(403);

        $this->actingAs($unlinkedTeacher)->getJson('/api/teacher/responsibilities')
            ->assertStatus(200)
            ->assertJsonPath('data.has_profile', false)
            ->assertJsonCount(0, 'data.responsibilities');

        $this->actingAs($unlinkedTeacher)->getJson('/api/teacher/academic-records')
            ->assertStatus(200)
            ->assertJsonPath('data.has_profile', false)
            ->assertJsonCount(0, 'data.coursework');
    }
}
