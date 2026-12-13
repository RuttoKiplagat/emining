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
use App\Models\FeeStructure;
use App\Models\Intake;
use App\Models\Program;
use App\Models\Role;
use App\Models\Room;
use App\Models\Semester;
use App\Models\Setting;
use App\Models\StudentProfile;
use App\Models\StudentSemesterSummary;
use App\Models\StudentUnitResult;
use App\Models\TeacherAssignment;
use App\Models\TeacherProfile;
use App\Models\TimetableEntry;
use App\Models\Unit;
use App\Models\UnitRegistration;
use App\Models\User;
use App\Services\ClassService;
use App\Services\StudentLedgerService;
use App\Services\TeacherAssignmentService;
use App\Services\UnitRegistrationService;
use Database\Seeders\NotificationSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\Phase12ReportsSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Stage43PortalIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
        $this->seed(Phase12ReportsSeeder::class);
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
     * Build a complete multi-department, multi-teacher, multi-student institutional dataset.
     *
     * @return array<string, mixed>
     */
    protected function buildIntegratedDataset(): array
    {
        Setting::updateOrCreate(['key' => 'currency'], ['value' => 'KES', 'group' => 'general']);

        $superAdmin = $this->createUserWithRole('super_admin', ['username' => 's43_superadmin', 'name' => 'Super Admin']);
        $admin = $this->createUserWithRole('admin', ['username' => 's43_admin', 'name' => 'Institute Admin']);
        $registrar = $this->createUserWithRole('registrar', ['username' => 's43_registrar', 'name' => 'Academic Registrar']);
        $admissions = $this->createUserWithRole('admissions_officer', ['username' => 's43_admissions', 'name' => 'Admissions Officer']);
        $finance = $this->createUserWithRole('finance_officer', ['username' => 's43_finance', 'name' => 'Finance Officer']);

        $deptA = Department::create(['code' => 'ICT43', 'name' => 'Computing & ICT', 'is_active' => true]);
        $deptB = Department::create(['code' => 'BUS43', 'name' => 'Business & Commerce', 'is_active' => true]);

        $programA = Program::create([
            'department_id' => $deptA->id,
            'code' => 'DICT43',
            'name' => 'Diploma in ICT',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);
        $programB = Program::create([
            'department_id' => $deptB->id,
            'code' => 'DBA43',
            'name' => 'Diploma in Business',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);

        $unit1 = Unit::create([
            'department_id' => $deptA->id,
            'code' => 'ICT431',
            'name' => 'Systems Integration',
            'credit_hours' => 3,
            'type' => 'Core',
            'is_active' => true,
        ]);
        $unit2 = Unit::create([
            'department_id' => $deptA->id,
            'code' => 'ICT432',
            'name' => 'Enterprise Databases',
            'credit_hours' => 4,
            'type' => 'Core',
            'is_active' => true,
        ]);
        $unitOther = Unit::create([
            'department_id' => $deptB->id,
            'code' => 'BUS431',
            'name' => 'Financial Accounting',
            'credit_hours' => 3,
            'type' => 'Core',
            'is_active' => true,
        ]);

        $programA->units()->attach([$unit1->id, $unit2->id]);
        $programB->units()->attach([$unitOther->id]);

        $ay = AcademicYear::create([
            'code' => 'AY2026-S43',
            'name' => '2026/2027',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
        ]);
        $sem1 = Semester::create([
            'academic_year_id' => $ay->id,
            'code' => 'S43-SEM1',
            'name' => 'Semester 1 2026',
            'start_date' => '2026-01-10',
            'end_date' => '2026-05-10',
            'is_active' => true,
        ]);
        $sem2 = Semester::create([
            'academic_year_id' => $ay->id,
            'code' => 'S43-SEM2',
            'name' => 'Semester 2 2026',
            'start_date' => '2026-06-01',
            'end_date' => '2026-10-10',
            'is_active' => false,
        ]);
        $intake = Intake::create([
            'academic_year_id' => $ay->id,
            'name' => 'January 2026',
            'start_date' => '2026-01-10',
            'end_date' => '2026-05-10',
            'is_active' => true,
        ]);

        $classA = ClassGroup::create([
            'code' => 'DICT43-A',
            'name' => 'DICT 2026 Cohort A',
            'program_id' => $programA->id,
            'intake_id' => $intake->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem1->id,
            'capacity' => 40,
            'status' => 'active',
            'is_active' => true,
        ]);
        $classB = ClassGroup::create([
            'code' => 'DBA43-B',
            'name' => 'DBA 2026 Cohort B',
            'program_id' => $programB->id,
            'intake_id' => $intake->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem1->id,
            'capacity' => 40,
            'status' => 'active',
            'is_active' => true,
        ]);

        $teacherUserA = $this->createUserWithRole('teacher', ['username' => 'STF/43/001', 'name' => 'Dr. Alice Kamau']);
        $teacherA = TeacherProfile::create([
            'user_id' => $teacherUserA->id,
            'employee_number' => 'STF/43/001',
            'first_name' => 'Alice',
            'last_name' => 'Kamau',
            'status' => TeacherStatus::ACTIVE,
        ]);
        $teacherA->departments()->attach($deptA->id);

        $teacherUserB = $this->createUserWithRole('teacher', ['username' => 'STF/43/002', 'name' => 'Mr. Peter Ochieng']);
        $teacherB = TeacherProfile::create([
            'user_id' => $teacherUserB->id,
            'employee_number' => 'STF/43/002',
            'first_name' => 'Peter',
            'last_name' => 'Ochieng',
            'status' => TeacherStatus::ACTIVE,
        ]);
        $teacherB->departments()->attach($deptB->id);

        $unlinkedTeacher = $this->createUserWithRole('teacher', ['username' => 'STF/43/UNLINKED', 'name' => 'Unlinked Teacher']);

        $studentUserA = $this->createUserWithRole('student', ['username' => 'EMI/43/001', 'name' => 'Grace Wanjiku']);
        $studentA = StudentProfile::create([
            'user_id' => $studentUserA->id,
            'admission_number' => 'EMI/43/001',
            'first_name' => 'Grace',
            'last_name' => 'Wanjiku',
            'program_id' => $programA->id,
            'intake_id' => $intake->id,
            'status' => StudentStatus::ACTIVE,
        ]);

        $studentUserB = $this->createUserWithRole('student', ['username' => 'EMI/43/002', 'name' => 'Brian Kiprop']);
        $studentB = StudentProfile::create([
            'user_id' => $studentUserB->id,
            'admission_number' => 'EMI/43/002',
            'first_name' => 'Brian',
            'last_name' => 'Kiprop',
            'program_id' => $programB->id,
            'intake_id' => $intake->id,
            'status' => StudentStatus::ACTIVE,
        ]);

        $unlinkedStudent = $this->createUserWithRole('student', ['username' => 'EMI/43/UNLINKED', 'name' => 'Unlinked Student']);

        return compact(
            'superAdmin',
            'admin',
            'registrar',
            'admissions',
            'finance',
            'deptA',
            'deptB',
            'programA',
            'programB',
            'unit1',
            'unit2',
            'unitOther',
            'ay',
            'sem1',
            'sem2',
            'intake',
            'classA',
            'classB',
            'teacherUserA',
            'teacherA',
            'teacherUserB',
            'teacherB',
            'unlinkedTeacher',
            'studentUserA',
            'studentA',
            'studentUserB',
            'studentB',
            'unlinkedStudent'
        );
    }

    public function test_end_to_end_academic_propagation_and_cross_portal_consistency(): void
    {
        $fx = $this->buildIntegratedDataset();

        // 1. Assign Teacher A to Class A + Unit 1 & Teacher B to Class B + Unit Other via Service (verifies canonical notification URL)
        $assignA = app(TeacherAssignmentService::class)->assignTeacher([
            'teacher_profile_id' => $fx['teacherA']->id,
            'class_group_id' => $fx['classA']->id,
            'unit_id' => $fx['unit1']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
        ]);
        $assignB = app(TeacherAssignmentService::class)->assignTeacher([
            'teacher_profile_id' => $fx['teacherB']->id,
            'class_group_id' => $fx['classB']->id,
            'unit_id' => $fx['unitOther']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
        ]);

        // Verify teacher assignment notification points to canonical /teacher/responsibilities
        $teacherNotice = $fx['teacherUserA']->notifications()->first();
        $this->assertNotNull($teacherNotice);
        $this->assertSame('/teacher/responsibilities', $teacherNotice->data['action_url']);

        // 2. Enroll Student A into Class A & Student B into Class B via ClassService
        $classService = app(ClassService::class);
        $classService->addStudentToClass($fx['classA'], $fx['studentA']);
        $classService->addStudentToClass($fx['classB'], $fx['studentB']);

        // 3. Student A unit registration submitted -> approved by Registrar (verifies canonical /my-units action_url)
        $regService = app(UnitRegistrationService::class);
        $regA = $regService->createRegistration($fx['studentA'], [
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
            'unit_ids' => [$fx['unit1']->id, $fx['unit2']->id],
        ]);
        $regService->submitRegistration($regA);
        $regService->approveRegistration($regA->fresh(), $fx['registrar']->id);

        $studentRegNotice = $fx['studentUserA']->notifications()->where('data->title', 'Unit Registration Approved')->first();
        $this->assertNotNull($studentRegNotice);
        $this->assertSame('/my-units', $studentRegNotice->data['action_url']);

        // 4. Fee structure, invoice & partial payment via StudentLedgerService
        $fee = FeeStructure::create([
            'program_id' => $fx['programA']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
            'name' => 'DICT Tuition Sem 1',
            'amount' => 30000,
            'is_active' => true,
        ]);
        $ledger = app(StudentLedgerService::class);
        $invoice = $ledger->createInvoice([
            'student_profile_id' => $fx['studentA']->id,
            'fee_structure_id' => $fee->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
            'description' => 'Tuition Sem 1',
            'amount' => 30000,
        ]);
        $ledger->recordPayment([
            'student_profile_id' => $fx['studentA']->id,
            'invoice_id' => $invoice->id,
            'amount' => 18000,
            'payment_method' => 'm-pesa',
            'reference_number' => 'MPESA-S43-001',
            'payment_date' => now()->toDateString(),
            'status' => 'completed',
        ]);

        // 5. Attendance sessions WITH present + excused + absent (excused-neutral formula MUST produce exact 50.0% everywhere!)
        foreach ([
            ['day' => 0, 'status' => 'present'],
            ['day' => 1, 'status' => 'excused'],
            ['day' => 2, 'status' => 'absent'],
        ] as $idx => $entry) {
            $session = AttendanceSession::create([
                'teacher_assignment_id' => $assignA->id,
                'session_date' => now()->subDays($entry['day'])->toDateString(),
                'start_time' => '08:00:00',
                'end_time' => '10:00:00',
                'topic' => 'Integration Session '.($idx + 1),
            ]);
            AttendanceRecord::create([
                'attendance_session_id' => $session->id,
                'student_profile_id' => $fx['studentA']->id,
                'status' => $entry['status'],
            ]);
        }

        // 6. Timetable entry with numeric day_of_week = 1 (Monday)
        $room = Room::create(['name' => 'Lab 43', 'capacity' => 45, 'type' => 'Lab', 'is_active' => true]);
        TimetableEntry::create([
            'teacher_assignment_id' => $assignA->id,
            'room_id' => $room->id,
            'day_of_week' => 1,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
            'type' => 'Lecture',
        ]);

        // 7. Published + Draft Coursework & Published + Unpublished Exam Results + Unpublished Sem 2 Summary
        $catType = AssessmentType::create(['name' => 'CAT', 'code' => 'CAT43', 'default_weight' => 30, 'is_active' => true]);
        $pubAss = Assessment::create([
            'teacher_assignment_id' => $assignA->id,
            'assessment_type_id' => $catType->id,
            'title' => 'Published Integration CAT',
            'max_score' => 30,
            'weight' => 30,
            'due_date' => now()->addDays(3)->toDateString(),
            'status' => 'published',
        ]);
        $draftAss = Assessment::create([
            'teacher_assignment_id' => $assignA->id,
            'assessment_type_id' => $catType->id,
            'title' => 'Hidden Draft Quiz',
            'max_score' => 20,
            'weight' => 20,
            'due_date' => now()->addDays(5)->toDateString(),
            'status' => 'draft',
        ]);
        AssessmentScore::create(['assessment_id' => $pubAss->id, 'student_profile_id' => $fx['studentA']->id, 'score' => 24]);
        AssessmentScore::create(['assessment_id' => $draftAss->id, 'student_profile_id' => $fx['studentA']->id, 'score' => 10]);

        StudentUnitResult::create([
            'student_profile_id' => $fx['studentA']->id,
            'unit_id' => $fx['unit1']->id,
            'semester_id' => $fx['sem1']->id,
            'coursework_score' => 24,
            'exam_score' => 56,
            'total_score' => 80,
            'grade' => 'A',
            'grade_point' => 4.0,
            'credit_hours' => 3,
            'credit_points' => 12,
            'result_status' => 'published',
            'is_published' => true,
        ]);
        StudentUnitResult::create([
            'student_profile_id' => $fx['studentA']->id,
            'unit_id' => $fx['unit2']->id,
            'semester_id' => $fx['sem2']->id,
            'coursework_score' => 10,
            'exam_score' => 20,
            'total_score' => 30,
            'grade' => 'F',
            'grade_point' => 0.0,
            'credit_hours' => 4,
            'credit_points' => 0,
            'result_status' => 'draft',
            'is_published' => false,
        ]);

        StudentSemesterSummary::create([
            'student_profile_id' => $fx['studentA']->id,
            'semester_id' => $fx['sem1']->id,
            'credits_attempted' => 3,
            'credits_earned' => 3,
            'quality_points' => 12,
            'semester_gpa' => 4.00,
            'cumulative_credits_attempted' => 3,
            'cumulative_credits_earned' => 3,
            'cumulative_quality_points' => 12,
            'cumulative_gpa' => 4.00,
            'academic_standing' => 'good_standing',
        ]);
        // Unpublished Semester 2 summary (MUST NOT leak to Student Portal or Transcript!)
        StudentSemesterSummary::create([
            'student_profile_id' => $fx['studentA']->id,
            'semester_id' => $fx['sem2']->id,
            'credits_attempted' => 4,
            'credits_earned' => 0,
            'quality_points' => 0,
            'semester_gpa' => 0.00,
            'cumulative_credits_attempted' => 7,
            'cumulative_credits_earned' => 3,
            'cumulative_quality_points' => 12,
            'cumulative_gpa' => 1.71,
            'academic_standing' => 'probation',
        ]);

        // === VERIFY CROSS-PORTAL METRIC CONSISTENCY ===

        // A. Attendance Rate MUST equal 50.0% identically across all 5 endpoints (1 present / (1 present + 1 absent), excused neutral)
        $studentDash = $this->actingAs($fx['studentUserA'])->getJson('/api/dashboard')->assertStatus(200);
        $studentAtt = $this->actingAs($fx['studentUserA'])->getJson('/api/student/attendance')->assertStatus(200);
        $teacherDash = $this->actingAs($fx['teacherUserA'])->getJson('/api/dashboard')->assertStatus(200);
        $teacherStudentDetail = $this->actingAs($fx['teacherUserA'])->getJson("/api/teacher/students/{$fx['studentA']->id}")->assertStatus(200);
        $teacherRecords = $this->actingAs($fx['teacherUserA'])->getJson('/api/teacher/academic-records')->assertStatus(200);

        $this->assertEquals(50.0, (float) $studentDash->json('data.summary.attendance_rate'));
        $this->assertEquals(50.0, (float) $studentAtt->json('data.summary.attendance_rate'));
        $this->assertEquals(50.0, (float) $teacherDash->json('data.summary.average_attendance_rate'));
        $this->assertEquals(50.0, (float) $teacherStudentDetail->json('data.attendance_summary.attendance_rate'));
        $this->assertEquals(50.0, (float) $teacherRecords->json('data.student_progress.0.attendance_rate'));

        // B. Teacher Dashboard schedule day_of_week MUST map numeric 1 -> 'Monday', matching Teacher Responsibilities
        $this->assertSame('Monday', $teacherDash->json('data.lists.upcoming_schedule.0.day_of_week'));
        $teacherResp = $this->actingAs($fx['teacherUserA'])->getJson('/api/teacher/responsibilities')->assertStatus(200);
        $this->assertSame('Monday', $teacherResp->json('data.schedule.0.day_of_week'));

        // C. Fees MUST match across Student Dashboard, Student Portal Fees, and Finance Officer Dashboard
        $studentFees = $this->actingAs($fx['studentUserA'])->getJson('/api/student/fees')->assertStatus(200);
        $financeDash = $this->actingAs($fx['finance'])->getJson('/api/dashboard')->assertStatus(200);

        $this->assertEquals(30000.0, (float) $studentDash->json('data.summary.fee_billed'));
        $this->assertEquals(18000.0, (float) $studentDash->json('data.summary.fee_paid'));
        $this->assertEquals(12000.0, (float) $studentDash->json('data.summary.fee_balance'));
        $this->assertEquals(30000.0, (float) $studentFees->json('data.summary.total_billed'));
        $this->assertEquals(18000.0, (float) $studentFees->json('data.summary.total_paid'));
        $this->assertEquals(12000.0, (float) $studentFees->json('data.summary.outstanding_balance'));
        $this->assertEquals(30000.0, (float) $financeDash->json('data.summary.total_billed'));
        $this->assertEquals(18000.0, (float) $financeDash->json('data.summary.total_collected'));
        $this->assertEquals(12000.0, (float) $financeDash->json('data.summary.outstanding_balance'));

        // D. Academic Records + Transcript MUST expose ONLY published results & published semester GPA (never leak Sem 2 probation/unpublished!)
        $studentRecords = $this->actingAs($fx['studentUserA'])->getJson('/api/student/academic-records')->assertStatus(200);
        $transcriptRes = $this->actingAs($fx['studentUserA'])->getJson("/api/reports/academic/students/{$fx['studentA']->id}/transcript")->assertStatus(200);

        $this->assertEquals(4.0, (float) $studentDash->json('data.summary.cumulative_gpa'));
        $this->assertEquals(1, $studentDash->json('data.summary.published_results_count'));
        $this->assertEquals(1, $studentRecords->json('data.summary.published_results_count'));
        $this->assertCount(1, $transcriptRes->json('data.transcript'));
        $this->assertEquals(4.0, (float) $transcriptRes->json('data.transcript.0.summary.semester_gpa'));
        $this->assertCount(1, $transcriptRes->json('data.transcript.0.results'));
        $this->assertSame('ICT431', $transcriptRes->json('data.transcript.0.results.0.unit.code'));

        $studentSerialized = json_encode([$studentDash->json(), $studentRecords->json(), $transcriptRes->json()]);
        $this->assertStringNotContainsString('Hidden Draft Quiz', $studentSerialized);
        $this->assertStringNotContainsString('probation', $studentSerialized);
        $this->assertStringNotContainsString('ICT432', json_encode($transcriptRes->json('data.transcript')));
        $this->assertStringNotContainsString('BUS431', $studentSerialized);

        // E. Registrar & Admin Dashboards reflect the exact live propagated counts
        $registrarDash = $this->actingAs($fx['registrar'])->getJson('/api/dashboard')->assertStatus(200);
        $this->assertSame(2, $registrarDash->json('data.summary.total_registered_students'));
        $this->assertSame(1, $registrarDash->json('data.summary.approved_registrations'));

        // F. NotificationSeeder uses canonical Stage 4.1 & Stage 4.2 URLs (zero broken /students for teachers)
        $this->seed(NotificationSeeder::class);
        $seededTeacherUrls = $fx['teacherUserA']->notifications()->get()->pluck('data.action_url')->all();
        $this->assertContains('/teacher/responsibilities', $seededTeacherUrls);
        $this->assertContains('/teacher/academic-records', $seededTeacherUrls);
        $this->assertContains('/teacher/students', $seededTeacherUrls);
        $this->assertNotContains('/students', $seededTeacherUrls);

        $seededStudentUrls = $fx['studentUserA']->notifications()->get()->pluck('data.action_url')->all();
        $this->assertContains('/my-units', $seededStudentUrls);
        $this->assertContains('/academic-records', $seededStudentUrls);
        $this->assertContains('/my-fees', $seededStudentUrls);
    }

    public function test_dropping_student_from_class_immediately_revokes_teacher_portal_and_api_access(): void
    {
        $fx = $this->buildIntegratedDataset();

        app(TeacherAssignmentService::class)->assignTeacher([
            'teacher_profile_id' => $fx['teacherA']->id,
            'class_group_id' => $fx['classA']->id,
            'unit_id' => $fx['unit1']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
        ]);

        // Enroll Student A in Class A
        app(ClassService::class)->addStudentToClass($fx['classA'], $fx['studentA']);

        StudentUnitResult::create([
            'student_profile_id' => $fx['studentA']->id,
            'unit_id' => $fx['unit1']->id,
            'semester_id' => $fx['sem1']->id,
            'coursework_score' => 25,
            'exam_score' => 55,
            'total_score' => 80,
            'grade' => 'A',
            'grade_point' => 4.0,
            'credit_hours' => 3,
            'credit_points' => 12,
            'result_status' => 'published',
            'is_published' => true,
        ]);

        // BEFORE removal: Teacher A sees Student A across every teacher & student endpoint
        $this->actingAs($fx['teacherUserA'])->getJson('/api/dashboard')
            ->assertStatus(200)
            ->assertJsonPath('data.summary.total_students', 1);
        $this->actingAs($fx['teacherUserA'])->getJson('/api/teacher/classes')
            ->assertStatus(200)
            ->assertJsonPath('data.summary.total_students', 1);
        $this->actingAs($fx['teacherUserA'])->getJson('/api/teacher/students')
            ->assertStatus(200)
            ->assertJsonPath('data.summary.total_students', 1)
            ->assertJsonCount(1, 'data.students');
        $this->actingAs($fx['teacherUserA'])->getJson("/api/teacher/students/{$fx['studentA']->id}")
            ->assertStatus(200);
        $this->actingAs($fx['teacherUserA'])->getJson('/api/teacher/academic-records')
            ->assertStatus(200)
            ->assertJsonPath('data.summary.students_covered_count', 1)
            ->assertJsonCount(1, 'data.student_progress')
            ->assertJsonCount(1, 'data.published_results');
        $this->actingAs($fx['teacherUserA'])->getJson('/api/students')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
        $this->actingAs($fx['teacherUserA'])->getJson("/api/students/{$fx['studentA']->id}")
            ->assertStatus(200);

        // Registrar drops Student A from Class A via API (preserves pivot history with status='dropped')
        $this->actingAs($fx['registrar'])->postJson("/api/classes/{$fx['classA']->id}/remove-student", [
            'student_profile_id' => $fx['studentA']->id,
        ])->assertStatus(200);

        $this->assertDatabaseHas('class_student', [
            'class_group_id' => $fx['classA']->id,
            'student_profile_id' => $fx['studentA']->id,
            'status' => 'dropped',
        ]);

        // IMMEDIATELY AFTER removal: Teacher A loses all access to dropped Student A across EVERY endpoint!
        $this->actingAs($fx['teacherUserA'])->getJson('/api/dashboard')
            ->assertStatus(200)
            ->assertJsonPath('data.summary.total_students', 0);
        $this->actingAs($fx['teacherUserA'])->getJson('/api/teacher/classes')
            ->assertStatus(200)
            ->assertJsonPath('data.summary.total_students', 0)
            ->assertJsonPath('data.classes.0.students_count', 0);
        $this->actingAs($fx['teacherUserA'])->getJson('/api/teacher/students')
            ->assertStatus(200)
            ->assertJsonPath('data.summary.total_students', 0)
            ->assertJsonCount(0, 'data.students');
        $this->actingAs($fx['teacherUserA'])->getJson("/api/teacher/students/{$fx['studentA']->id}")
            ->assertStatus(403);
        $this->actingAs($fx['teacherUserA'])->getJson('/api/teacher/academic-records')
            ->assertStatus(200)
            ->assertJsonPath('data.summary.students_covered_count', 0)
            ->assertJsonCount(0, 'data.student_progress')
            ->assertJsonCount(0, 'data.published_results');
        $this->actingAs($fx['teacherUserA'])->getJson('/api/students')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
        $this->actingAs($fx['teacherUserA'])->getJson("/api/students/{$fx['studentA']->id}")
            ->assertStatus(403);

        // Student A's own program page reflects no active class
        $this->actingAs($fx['studentUserA'])->getJson('/api/student/program')
            ->assertStatus(200)
            ->assertJsonPath('data.active_class', null);
    }

    public function test_complete_seven_role_authorization_and_cross_portal_isolation_matrix(): void
    {
        $fx = $this->buildIntegratedDataset();

        $allSeven = [
            'super_admin' => $fx['superAdmin'],
            'admin' => $fx['admin'],
            'registrar' => $fx['registrar'],
            'admissions_officer' => $fx['admissions'],
            'finance_officer' => $fx['finance'],
            'teacher' => $fx['teacherUserA'],
            'student' => $fx['studentUserA'],
        ];

        $studentEndpoints = [
            '/api/student/program',
            '/api/student/units',
            '/api/student/academic-records',
            '/api/student/fees',
            '/api/student/attendance',
            '/api/student/my-timetable',
        ];

        $teacherEndpoints = [
            '/api/teacher/classes',
            '/api/teacher/units',
            '/api/teacher/students',
            '/api/teacher/responsibilities',
            '/api/teacher/academic-records',
            '/api/teacher/my-timetable',
        ];

        // 1. Every one of the 7 roles receives its exact dashboard_type and shared Profile/Notifications access
        foreach ($allSeven as $slug => $user) {
            $this->actingAs($user)->getJson('/api/dashboard')
                ->assertStatus(200)
                ->assertJsonPath('data.dashboard_type', $slug);
            $this->actingAs($user)->getJson('/api/profile')->assertStatus(200);
            $this->actingAs($user)->getJson('/api/notifications')->assertStatus(200);
        }

        // 2. Student Portal endpoints: 200 ONLY for student; 403 for all other 6 roles
        foreach ($allSeven as $slug => $user) {
            foreach ($studentEndpoints as $endpoint) {
                $expected = $slug === 'student' ? 200 : 403;
                $this->actingAs($user)->getJson($endpoint)
                    ->assertStatus($expected);
            }
        }

        // 3. Teacher Portal endpoints: 200 ONLY for teacher; 403 for all other 6 roles
        foreach ($allSeven as $slug => $user) {
            foreach ($teacherEndpoints as $endpoint) {
                $expected = $slug === 'teacher' ? 200 : 403;
                $this->actingAs($user)->getJson($endpoint)
                    ->assertStatus($expected);
            }
        }

        // 4. Restricted administrative / finance / admissions APIs strictly enforce RBAC
        foreach ([$fx['studentUserA'], $fx['teacherUserA']] as $portalUser) {
            $this->actingAs($portalUser)->getJson('/api/users')->assertStatus(403);
            $this->actingAs($portalUser)->getJson('/api/roles')->assertStatus(403);
            $this->actingAs($portalUser)->getJson('/api/audit-logs')->assertStatus(403);
            $this->actingAs($portalUser)->getJson('/api/settings')->assertStatus(403);
            $this->actingAs($portalUser)->getJson('/api/admissions/applications')->assertStatus(403);
            $this->actingAs($portalUser)->getJson('/api/finance/fee-structures')->assertStatus(403);
            $this->actingAs($portalUser)->getJson('/api/reports/finance/defaulters')->assertStatus(403);
            $this->actingAs($portalUser)->getJson('/api/reports/admissions/funnel')->assertStatus(403);
        }

        // Cross-department staff boundaries
        $this->actingAs($fx['admissions'])->getJson('/api/reports/finance/defaulters')->assertStatus(403);
        $this->actingAs($fx['admissions'])->getJson('/api/users')->assertStatus(403);
        $this->actingAs($fx['finance'])->getJson('/api/reports/admissions/funnel')->assertStatus(403);
        $this->actingAs($fx['finance'])->getJson('/api/users')->assertStatus(403);
    }

    public function test_security_anti_idor_unlinked_student_and_teacher_attendance_policy_enforcement(): void
    {
        $fx = $this->buildIntegratedDataset();

        $assignA = TeacherAssignment::create([
            'teacher_profile_id' => $fx['teacherA']->id,
            'class_group_id' => $fx['classA']->id,
            'unit_id' => $fx['unit1']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
        ]);
        $assignB = TeacherAssignment::create([
            'teacher_profile_id' => $fx['teacherB']->id,
            'class_group_id' => $fx['classB']->id,
            'unit_id' => $fx['unitOther']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
        ]);

        // Seed Student A registration so we can verify unlinked student cannot see or overwrite it
        UnitRegistration::create([
            'student_profile_id' => $fx['studentA']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => 'draft',
        ]);

        // 1. Unlinked student IDOR attempt on POST /api/unit-registrations targeting Student A MUST be 403
        $this->actingAs($fx['unlinkedStudent'])->postJson('/api/unit-registrations', [
            'student_profile_id' => $fx['studentA']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
            'unit_ids' => [$fx['unit1']->id],
        ])->assertStatus(403);

        // Unlinked student GET /api/unit-registrations returns empty (never leaks Student A)
        $this->actingAs($fx['unlinkedStudent'])->getJson('/api/unit-registrations')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');

        // Unlinked student GET /api/student/my-timetable returns graceful 200 has_profile=false
        $this->actingAs($fx['unlinkedStudent'])->getJson('/api/student/my-timetable')
            ->assertStatus(200)
            ->assertJsonPath('has_profile', false)
            ->assertJsonCount(0, 'data');

        // 2. Linked Student B cross-student IDOR attempts MUST all return 403
        $this->actingAs($fx['studentUserB'])->postJson('/api/unit-registrations', [
            'student_profile_id' => $fx['studentA']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
            'unit_ids' => [$fx['unit1']->id],
        ])->assertStatus(403);
        $this->actingAs($fx['studentUserB'])->getJson("/api/students/{$fx['studentA']->id}")->assertStatus(403);
        $this->actingAs($fx['studentUserB'])->getJson("/api/reports/academic/students/{$fx['studentA']->id}/transcript")->assertStatus(403);
        $this->actingAs($fx['studentUserB'])->getJson("/api/finance/student-account/{$fx['studentA']->id}")->assertStatus(403);

        // 3. Seeded Teacher with PermissionSeeder's `attendance.record` CAN manage own attendance sessions,
        //    is strictly blocked (403) from Teacher B's session, and unlinked teacher gets empty list!
        $sessionB = AttendanceSession::create([
            'teacher_assignment_id' => $assignB->id,
            'session_date' => now()->toDateString(),
            'start_time' => '14:00:00',
            'end_time' => '16:00:00',
            'topic' => 'Teacher B Private Session',
        ]);

        $createRes = $this->actingAs($fx['teacherUserA'])->postJson('/api/attendance-sessions', [
            'teacher_assignment_id' => $assignA->id,
            'session_date' => now()->toDateString(),
            'start_time' => '09:00',
            'end_time' => '11:00',
            'topic' => 'Teacher A Live Session',
        ]);
        $createRes->assertStatus(201);
        $sessionAId = $createRes->json('data.id');

        $this->actingAs($fx['teacherUserA'])->getJson('/api/attendance-sessions')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $sessionAId);

        $this->actingAs($fx['teacherUserA'])->getJson("/api/attendance-sessions/{$sessionB->id}")
            ->assertStatus(403);

        $this->actingAs($fx['teacherUserA'])->putJson("/api/attendance-sessions/{$sessionB->id}/records", [
            'records' => [
                ['student_profile_id' => $fx['studentB']->id, 'status' => 'present'],
            ],
        ])->assertStatus(403);

        // Unlinked teacher MUST receive 0 sessions (never leak Teacher A or B's sessions!)
        $this->actingAs($fx['unlinkedTeacher'])->getJson('/api/attendance-sessions')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');

        // 4. Secret/Credential Hygiene across portal responses
        foreach ([
            $this->actingAs($fx['studentUserA'])->getJson('/api/profile')->json(),
            $this->actingAs($fx['teacherUserA'])->getJson('/api/profile')->json(),
            $this->actingAs($fx['studentUserA'])->getJson('/api/dashboard')->json(),
            $this->actingAs($fx['teacherUserA'])->getJson('/api/dashboard')->json(),
        ] as $payload) {
            $encoded = json_encode($payload);
            $this->assertStringNotContainsString('"password":', $encoded);
            $this->assertStringNotContainsString('"remember_token":', $encoded);
            $this->assertStringNotContainsString('"failed_login_attempts":', $encoded);
        }
    }
}
