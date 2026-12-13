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
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Program;
use App\Models\Role;
use App\Models\Semester;
use App\Models\StudentAccount;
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
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Stage41StudentPortalTest extends TestCase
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
     * Seed two isolated students (Student A and Student B) with real institutional records.
     *
     * @return array<string, mixed>
     */
    protected function seedTwoStudentsEcosystem(): array
    {
        $dept = Department::create([
            'code' => 'ICT',
            'name' => 'Computing & Information Technology',
            'description' => 'Software engineering & systems',
            'is_active' => true,
        ]);

        $program = Program::create([
            'department_id' => $dept->id,
            'code' => 'DSE',
            'name' => 'Diploma in Software Engineering',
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
            'end_date' => '2026-05-10',
            'is_current' => true,
            'is_active' => true,
        ]);

        $sem2 = Semester::create([
            'academic_year_id' => $ay->id,
            'code' => 'S2-26',
            'name' => 'Semester 2 2026',
            'start_date' => '2026-06-01',
            'end_date' => '2026-10-10',
            'is_current' => false,
            'is_active' => true,
        ]);

        $intake = Intake::create([
            'academic_year_id' => $ay->id,
            'name' => 'Jan 2026 Intake',
            'start_date' => '2026-01-05',
            'end_date' => '2026-01-31',
            'is_active' => true,
        ]);

        // 3 program units: Student A registers ONLY u1 and u2 (NOT u3!)
        $u1 = Unit::create([
            'department_id' => $dept->id,
            'code' => 'SE101',
            'name' => 'Programming Fundamentals',
            'credit_hours' => 4,
            'type' => 'Core',
            'is_active' => true,
        ]);
        $u2 = Unit::create([
            'department_id' => $dept->id,
            'code' => 'SE102',
            'name' => 'Database Design',
            'credit_hours' => 3,
            'type' => 'Core',
            'is_active' => true,
        ]);
        $u3Unregistered = Unit::create([
            'department_id' => $dept->id,
            'code' => 'SE299',
            'name' => 'Unregistered Elective Unit',
            'credit_hours' => 3,
            'type' => 'Elective',
            'is_active' => true,
        ]);
        $program->units()->attach([$u1->id, $u2->id, $u3Unregistered->id]);

        $class = ClassGroup::create([
            'code' => 'DSE-26A',
            'name' => 'DSE 2026 Cohort A',
            'program_id' => $program->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem1->id,
            'intake_id' => $intake->id,
            'capacity' => 35,
            'is_active' => true,
        ]);

        $userA = $this->createUserWithRole('student', ['username' => 'EMI/2026/A01', 'name' => 'Alice Student', 'email' => 'alice@emining.test']);
        $studentA = StudentProfile::create([
            'user_id' => $userA->id,
            'admission_number' => 'EMI/2026/A01',
            'first_name' => 'Alice',
            'last_name' => 'Student',
            'phone' => '+254711000111',
            'address' => 'Eldoret Campus',
            'program_id' => $program->id,
            'intake_id' => $intake->id,
            'status' => StudentStatus::ACTIVE,
        ]);
        $class->students()->attach($studentA->id, ['status' => 'active']);

        $userB = $this->createUserWithRole('student', ['username' => 'EMI/2026/B02', 'name' => 'Bob Private', 'email' => 'bob@emining.test']);
        $studentB = StudentProfile::create([
            'user_id' => $userB->id,
            'admission_number' => 'EMI/2026/B02',
            'first_name' => 'Bob',
            'last_name' => 'Private',
            'phone' => '+254722999888',
            'program_id' => $program->id,
            'intake_id' => $intake->id,
            'status' => StudentStatus::ACTIVE,
        ]);
        $class->students()->attach($studentB->id, ['status' => 'active']);

        // Registrations: Student A -> u1 & u2 (approved); Student B -> u3Unregistered (approved)
        $regA = UnitRegistration::create([
            'student_profile_id' => $studentA->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem1->id,
            'status' => 'approved',
            'submitted_at' => now()->subDays(5),
            'approved_at' => now()->subDays(4),
        ]);
        UnitRegistrationItem::create(['unit_registration_id' => $regA->id, 'unit_id' => $u1->id, 'status' => 'enrolled']);
        UnitRegistrationItem::create(['unit_registration_id' => $regA->id, 'unit_id' => $u2->id, 'status' => 'enrolled']);

        $regB = UnitRegistration::create([
            'student_profile_id' => $studentB->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem1->id,
            'status' => 'approved',
        ]);
        UnitRegistrationItem::create(['unit_registration_id' => $regB->id, 'unit_id' => $u3Unregistered->id, 'status' => 'enrolled']);

        // Teacher + Teaching Assignment for coursework & attendance
        $teacherUser = $this->createUserWithRole('teacher');
        $teacher = TeacherProfile::create([
            'user_id' => $teacherUser->id,
            'employee_number' => 'STF/41/001',
            'first_name' => 'Grace',
            'last_name' => 'Lecturer',
            'status' => TeacherStatus::ACTIVE,
        ]);
        $ta = TeacherAssignment::create([
            'teacher_profile_id' => $teacher->id,
            'class_group_id' => $class->id,
            'unit_id' => $u1->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem1->id,
        ]);

        // Coursework: 1 published CAT + 1 unpublished DRAFT CAT (must be hidden!)
        $catType = AssessmentType::create([
            'name' => 'CAT 1',
            'code' => 'CAT1',
            'default_weight' => 30,
            'is_active' => true,
        ]);
        $publishedCat = Assessment::create([
            'teacher_assignment_id' => $ta->id,
            'assessment_type_id' => $catType->id,
            'title' => 'CAT 1 - Loops & Logic',
            'max_score' => 30,
            'weight' => 30,
            'status' => 'published',
            'due_date' => '2026-03-01',
        ]);
        $draftCat = Assessment::create([
            'teacher_assignment_id' => $ta->id,
            'assessment_type_id' => $catType->id,
            'title' => 'Secret Draft Quiz',
            'max_score' => 20,
            'weight' => 10,
            'status' => 'draft',
            'due_date' => '2026-03-15',
        ]);
        AssessmentScore::create(['assessment_id' => $publishedCat->id, 'student_profile_id' => $studentA->id, 'score' => 26]);
        AssessmentScore::create(['assessment_id' => $draftCat->id, 'student_profile_id' => $studentA->id, 'score' => 18]);
        AssessmentScore::create(['assessment_id' => $publishedCat->id, 'student_profile_id' => $studentB->id, 'score' => 12]);

        // Exam Results: sem1 PUBLISHED for A, sem2 UNPUBLISHED for A (must be hidden including its GPA summary!), sem1 PUBLISHED for B
        StudentUnitResult::create([
            'student_profile_id' => $studentA->id,
            'unit_id' => $u1->id,
            'semester_id' => $sem1->id,
            'coursework_score' => 26,
            'exam_score' => 58,
            'total_score' => 84,
            'grade' => 'A',
            'grade_point' => 4.0,
            'credit_hours' => 4,
            'credit_points' => 16,
            'result_status' => 'pass',
            'is_published' => true,
            'approved_at' => now()->subDay(),
        ]);
        StudentUnitResult::create([
            'student_profile_id' => $studentA->id,
            'unit_id' => $u2->id,
            'semester_id' => $sem2->id,
            'coursework_score' => 15,
            'exam_score' => 20,
            'total_score' => 35,
            'grade' => 'F',
            'grade_point' => 0.0,
            'credit_hours' => 3,
            'credit_points' => 0,
            'result_status' => 'fail',
            'is_published' => false,
        ]);
        StudentUnitResult::create([
            'student_profile_id' => $studentB->id,
            'unit_id' => $u3Unregistered->id,
            'semester_id' => $sem1->id,
            'coursework_score' => 20,
            'exam_score' => 40,
            'total_score' => 60,
            'grade' => 'B',
            'grade_point' => 3.0,
            'credit_hours' => 3,
            'credit_points' => 9,
            'result_status' => 'pass',
            'is_published' => true,
        ]);

        StudentSemesterSummary::create([
            'student_profile_id' => $studentA->id,
            'semester_id' => $sem1->id,
            'credits_attempted' => 4,
            'credits_earned' => 4,
            'quality_points' => 16,
            'semester_gpa' => 4.00,
            'cumulative_credits_attempted' => 4,
            'cumulative_credits_earned' => 4,
            'cumulative_quality_points' => 16,
            'cumulative_gpa' => 4.00,
            'academic_standing' => 'Good Standing',
            'is_frozen_transcript' => true,
        ]);
        // Unpublished semester summary MUST NOT leak!
        StudentSemesterSummary::create([
            'student_profile_id' => $studentA->id,
            'semester_id' => $sem2->id,
            'credits_attempted' => 3,
            'credits_earned' => 0,
            'quality_points' => 0,
            'semester_gpa' => 0.00,
            'cumulative_credits_attempted' => 7,
            'cumulative_credits_earned' => 4,
            'cumulative_quality_points' => 16,
            'cumulative_gpa' => 2.29,
            'academic_standing' => 'Probation',
            'is_frozen_transcript' => false,
        ]);

        // Finance: Invoices & Payments for A and B
        $feeStruct = FeeStructure::create([
            'name' => 'Semester 1 Tuition',
            'program_id' => $program->id,
            'academic_year_id' => $ay->id,
            'amount' => 45000,
            'type' => 'tuition',
            'is_active' => true,
        ]);
        StudentAccount::create([
            'student_profile_id' => $studentA->id,
            'total_billed' => 45000,
            'total_paid' => 30000,
            'balance' => 15000,
        ]);
        $invA = Invoice::create([
            'student_profile_id' => $studentA->id,
            'fee_structure_id' => $feeStruct->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem1->id,
            'description' => 'Tuition Fee - Sem 1 2026',
            'amount' => 45000,
            'amount_paid' => 30000,
            'due_date' => '2026-02-28',
            'status' => 'partial',
        ]);
        Payment::create([
            'student_profile_id' => $studentA->id,
            'invoice_id' => $invA->id,
            'amount' => 30000,
            'payment_method' => 'm-pesa',
            'reference_number' => 'MPESA-ALICE-001',
            'payment_date' => now()->subDays(2),
            'status' => 'completed',
        ]);

        StudentAccount::create([
            'student_profile_id' => $studentB->id,
            'total_billed' => 45000,
            'total_paid' => 5000,
            'balance' => 40000,
        ]);
        $invB = Invoice::create([
            'student_profile_id' => $studentB->id,
            'fee_structure_id' => $feeStruct->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem1->id,
            'description' => 'Bob Secret Invoice',
            'amount' => 45000,
            'amount_paid' => 5000,
            'due_date' => '2026-02-28',
            'status' => 'partial',
        ]);
        Payment::create([
            'student_profile_id' => $studentB->id,
            'invoice_id' => $invB->id,
            'amount' => 5000,
            'payment_method' => 'bank',
            'reference_number' => 'BANK-BOB-SECRET',
            'payment_date' => now()->subDay(),
            'status' => 'completed',
        ]);

        // Attendance: 2 sessions for A (1 present, 1 absent = 50%), 1 session for B
        $sess1 = AttendanceSession::create([
            'teacher_assignment_id' => $ta->id,
            'session_date' => '2026-02-01',
            'start_time' => '08:00:00',
            'end_time' => '10:00:00',
            'topic' => 'Introduction to Algorithms',
        ]);
        $sess2 = AttendanceSession::create([
            'teacher_assignment_id' => $ta->id,
            'session_date' => '2026-02-08',
            'start_time' => '08:00:00',
            'end_time' => '10:00:00',
            'topic' => 'Control Structures',
        ]);
        AttendanceRecord::create(['attendance_session_id' => $sess1->id, 'student_profile_id' => $studentA->id, 'status' => 'present']);
        AttendanceRecord::create(['attendance_session_id' => $sess2->id, 'student_profile_id' => $studentA->id, 'status' => 'absent']);
        AttendanceRecord::create(['attendance_session_id' => $sess1->id, 'student_profile_id' => $studentB->id, 'status' => 'late']);

        return compact(
            'dept', 'program', 'ay', 'sem1', 'sem2', 'intake',
            'u1', 'u2', 'u3Unregistered', 'class',
            'userA', 'studentA', 'userB', 'studentB', 'ta', 'sess1'
        );
    }

    public function test_unauthenticated_and_non_student_requests_to_student_portal_are_strictly_blocked(): void
    {
        $endpoints = [
            '/api/student/program',
            '/api/student/units',
            '/api/student/academic-records',
            '/api/student/fees',
            '/api/student/attendance',
            '/api/student/my-results',
            '/api/my-attendance',
            '/api/my-assessments',
        ];

        // 1. Unauthenticated -> 401 across every endpoint
        foreach ($endpoints as $url) {
            $this->getJson($url)->assertStatus(401);
        }

        // 2. All 6 non-student roles -> 403 Forbidden across all Student Portal endpoints
        foreach (['super_admin', 'admin', 'registrar', 'admissions_officer', 'finance_officer', 'teacher'] as $roleSlug) {
            $staff = $this->createUserWithRole($roleSlug);
            foreach (['/api/student/program', '/api/student/units', '/api/student/academic-records', '/api/student/fees', '/api/student/attendance'] as $url) {
                $this->actingAs($staff)->getJson($url)->assertStatus(403);
            }
        }
    }

    public function test_student_portal_returns_accurate_self_scoped_program_units_records_fees_and_attendance(): void
    {
        $f = $this->seedTwoStudentsEcosystem();
        $userA = $f['userA'];

        // 1. Profile includes Department, Program, Active Class/Cohort & Admission Date
        $this->actingAs($userA)->getJson('/api/profile')
            ->assertStatus(200)
            ->assertJsonPath('data.student_profile.admission_number', 'EMI/2026/A01')
            ->assertJsonPath('data.student_profile.department.code', 'ICT')
            ->assertJsonPath('data.student_profile.program.code', 'DSE')
            ->assertJsonPath('data.student_profile.active_class.code', 'DSE-26A');

        // 2. My Program
        $this->actingAs($userA)->getJson('/api/student/program')
            ->assertStatus(200)
            ->assertJsonPath('data.has_profile', true)
            ->assertJsonPath('data.department.code', 'ICT')
            ->assertJsonPath('data.program.code', 'DSE')
            ->assertJsonPath('data.active_class.code', 'DSE-26A')
            ->assertJsonPath('data.current_period.academic_year.code', 'AY2026')
            ->assertJsonPath('data.current_period.semester.code', 'S1-26');

        // 3. My Units — MUST show ONLY registered units (SE101, SE102) and NEVER unregistered SE299 or Bob's units
        $unitsRes = $this->actingAs($userA)->getJson('/api/student/units')
            ->assertStatus(200)
            ->assertJsonPath('data.summary.total_registered_units', 2)
            ->assertJsonPath('data.summary.enrolled_units', 2)
            ->assertJsonPath('data.summary.total_credits', 7)
            ->assertJsonCount(2, 'data.units');
        $returnedCodes = collect($unitsRes->json('data.units'))->pluck('unit_code')->all();
        $this->assertContains('SE101', $returnedCodes);
        $this->assertContains('SE102', $returnedCodes);
        $this->assertNotContains('SE299', $returnedCodes);

        // 4. Academic Records — MUST hide unpublished result (SE102/F), unpublished sem2 GPA/Probation, draft quiz, AND Bob's records!
        $recRes = $this->actingAs($userA)->getJson('/api/student/academic-records')
            ->assertStatus(200)
            ->assertJsonPath('data.summary.cumulative_gpa', 4)
            ->assertJsonPath('data.summary.academic_standing', 'Good Standing')
            ->assertJsonPath('data.summary.published_results_count', 1)
            ->assertJsonPath('data.summary.coursework_count', 1)
            ->assertJsonCount(1, 'data.semester_summaries')
            ->assertJsonCount(1, 'data.results')
            ->assertJsonPath('data.results.0.unit_code', 'SE101')
            ->assertJsonPath('data.results.0.grade', 'A')
            ->assertJsonCount(1, 'data.coursework')
            ->assertJsonPath('data.coursework.0.title', 'CAT 1 - Loops & Logic');

        $recJson = json_encode($recRes->json());
        $this->assertStringNotContainsString('Secret Draft Quiz', (string) $recJson);
        $this->assertStringNotContainsString('Probation', (string) $recJson);
        $this->assertStringNotContainsString('SE299', (string) $recJson);

        // Verify legacy /api/student/my-results ALSO protects unpublished semester summaries!
        $legacyRes = $this->actingAs($userA)->getJson('/api/student/my-results')
            ->assertStatus(200)
            ->assertJsonCount(1, 'summaries')
            ->assertJsonCount(1, 'results');
        $this->assertStringNotContainsString('Probation', (string) json_encode($legacyRes->json()));

        // 5. Fees — Strictly Alice's invoices & payments (never Bob's!)
        $feesRes = $this->actingAs($userA)->getJson('/api/student/fees')
            ->assertStatus(200)
            ->assertJsonPath('data.summary.total_billed', 45000)
            ->assertJsonPath('data.summary.total_paid', 30000)
            ->assertJsonPath('data.summary.outstanding_balance', 15000)
            ->assertJsonCount(1, 'data.invoices')
            ->assertJsonCount(1, 'data.payments')
            ->assertJsonPath('data.payments.0.reference_number', 'MPESA-ALICE-001');
        $this->assertStringNotContainsString('BANK-BOB-SECRET', (string) json_encode($feesRes->json()));
        $this->assertStringNotContainsString('Bob Secret Invoice', (string) json_encode($feesRes->json()));

        // 6. Attendance — Strictly Alice's 2 records (50% rate), never Bob's late record
        $attRes = $this->actingAs($userA)->getJson('/api/student/attendance')
            ->assertStatus(200)
            ->assertJsonPath('data.summary.total_sessions', 2)
            ->assertJsonPath('data.summary.present', 1)
            ->assertJsonPath('data.summary.absent', 1)
            ->assertJsonPath('data.summary.late', 0)
            ->assertJsonPath('data.summary.attendance_rate', 50)
            ->assertJsonCount(2, 'data.records')
            ->assertJsonCount(1, 'data.by_unit')
            ->assertJsonPath('data.records.0.class_code', 'DSE-26A');
        $this->assertEquals(1, count($this->actingAs($userA)->getJson('/api/student/attendance?status=present')->json('data.records')));
    }

    public function test_student_data_isolation_tampering_prevention_and_admin_endpoint_blocks(): void
    {
        $f = $this->seedTwoStudentsEcosystem();
        $userA = $f['userA'];
        $studentA = $f['studentA'];
        $studentB = $f['studentB'];

        // 1. Cross-student IDOR blocked on finance & student profile endpoints
        $this->actingAs($userA)->getJson("/api/finance/student-account/{$studentB->id}")->assertStatus(403);
        $this->actingAs($userA)->getJson("/api/students/{$studentB->id}")->assertStatus(403);
        $this->actingAs($userA)->putJson("/api/students/{$studentB->id}", ['phone' => '0700000000'])->assertStatus(403);

        // 2. Permitted personal update via /api/profile works; restricted institutional fields rejected with 422
        $this->actingAs($userA)->putJson('/api/profile', [
            'name' => 'Alice M. Student',
            'email' => 'alice.updated@emining.test',
            'phone' => '+254799111222',
            'address' => 'Nairobi West',
        ])->assertStatus(200)
            ->assertJsonPath('data.user.name', 'Alice M. Student')
            ->assertJsonPath('data.student_profile.phone', '+254799111222');

        foreach ([
            ['name' => 'Alice', 'admission_number' => 'HACKED/001'],
            ['name' => 'Alice', 'program_id' => $f['program']->id],
            ['name' => 'Alice', 'class_group_id' => $f['class']->id],
            ['name' => 'Alice', 'status' => 'graduated'],
            ['name' => 'Alice', 'department_id' => $f['dept']->id],
        ] as $tamperPayload) {
            $this->actingAs($userA)->putJson('/api/profile', $tamperPayload)->assertStatus(422);
        }

        // Direct PUT /api/students/{own} MUST NOT allow modifying institutional fields (defense-in-depth in StudentService)
        $otherDept = Department::create(['code' => 'TMP', 'name' => 'Temp Dept', 'is_active' => true]);
        $otherProgram = Program::create([
            'department_id' => $otherDept->id,
            'code' => 'TMP-P',
            'name' => 'Temp Program',
            'level' => 'Certificate',
            'duration_months' => 12,
            'is_active' => true,
        ]);
        $this->actingAs($userA)->putJson("/api/students/{$studentA->id}", [
            'admission_number' => 'HACKED/999',
            'program_id' => $otherProgram->id,
            'status' => 'graduated',
            'phone' => '+254799111223',
        ])->assertStatus(200);
        $freshA = $studentA->fresh();
        $this->assertEquals('EMI/2026/A01', $freshA->admission_number);
        $this->assertEquals($f['program']->id, $freshA->program_id);
        $this->assertEquals(StudentStatus::ACTIVE, $freshA->status);

        // 3. Students cannot modify attendance, create invoices/payments, or access admin/teacher endpoints
        $this->actingAs($userA)->putJson("/api/attendance-sessions/{$f['sess1']->id}/records", [
            'records' => [['student_profile_id' => $studentA->id, 'status' => 'present']],
        ])->assertStatus(403);
        $this->actingAs($userA)->postJson('/api/attendance-sessions', [
            'teacher_assignment_id' => $f['ta']->id,
            'session_date' => '2026-02-15',
            'start_time' => '08:00',
            'end_time' => '10:00',
        ])->assertStatus(403);
        $this->actingAs($userA)->getJson('/api/users')->assertStatus(403);
        $this->actingAs($userA)->getJson('/api/departments')->assertStatus(403);
        $this->actingAs($userA)->getJson('/api/classes')->assertStatus(403);
        $this->actingAs($userA)->getJson('/api/teacher/my-timetable')->assertStatus(403);
    }

    public function test_unlinked_student_account_receives_graceful_empty_states_across_all_portal_endpoints(): void
    {
        $unlinkedStudent = $this->createUserWithRole('student', ['username' => 'EMI/PENDING/001', 'name' => 'Pending Learner']);

        $this->actingAs($unlinkedStudent)->getJson('/api/student/program')
            ->assertStatus(200)
            ->assertJsonPath('data.has_profile', false)
            ->assertJsonPath('data.program', null);

        $this->actingAs($unlinkedStudent)->getJson('/api/student/units')
            ->assertStatus(200)
            ->assertJsonPath('data.has_profile', false)
            ->assertJsonCount(0, 'data.units');

        $this->actingAs($unlinkedStudent)->getJson('/api/student/academic-records')
            ->assertStatus(200)
            ->assertJsonPath('data.has_profile', false)
            ->assertJsonCount(0, 'data.results');

        $this->actingAs($unlinkedStudent)->getJson('/api/student/fees')
            ->assertStatus(200)
            ->assertJsonPath('data.has_profile', false)
            ->assertJsonPath('data.summary.outstanding_balance', 0);

        $this->actingAs($unlinkedStudent)->getJson('/api/student/attendance')
            ->assertStatus(200)
            ->assertJsonPath('data.has_profile', false)
            ->assertJsonPath('data.summary.total_sessions', 0);
    }
}
