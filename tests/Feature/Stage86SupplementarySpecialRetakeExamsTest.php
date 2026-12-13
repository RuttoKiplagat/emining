<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\EnrollmentStatus;
use App\Enums\ExamPaperStatus;
use App\Enums\ExamPeriodStatus;
use App\Enums\ExamType;
use App\Enums\FeeType;
use App\Enums\StudentStatus;
use App\Enums\TeacherAssignmentStatus;
use App\Models\AcademicYear;
use App\Models\Assessment;
use App\Models\AssessmentScore;
use App\Models\AssessmentType;
use App\Models\AuditLog;
use App\Models\ClassGroup;
use App\Models\Department;
use App\Models\ExamMark;
use App\Models\ExamPaper;
use App\Models\ExamPeriod;
use App\Models\FeeStructure;
use App\Models\Invoice;
use App\Models\Program;
use App\Models\Role;
use App\Models\Room;
use App\Models\Semester;
use App\Models\Setting;
use App\Models\StudentEnrollment;
use App\Models\StudentProfile;
use App\Models\StudentUnitResult;
use App\Models\SupplementarySpecialExam;
use App\Models\TeacherAssignment;
use App\Models\TeacherProfile;
use App\Models\Unit;
use App\Models\UnitRegistration;
use App\Models\UnitRegistrationItem;
use App\Models\User;
use Database\Seeders\GradingSchemeSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Stage86SupplementarySpecialRetakeExamsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
        $this->seed(GradingSchemeSeeder::class);
        $this->seed(SettingSeeder::class);
    }

    protected function createRoleUser(string $roleSlug, string $username): User
    {
        $user = User::factory()->create([
            'username' => $username,
            'email' => strtolower($username).'@stage86.test',
            'password' => Hash::make('Password@123'),
            'is_active' => true,
        ]);
        $role = Role::where('slug', $roleSlug)->firstOrFail();
        $user->roles()->attach($role->id);

        return $user;
    }

    /**
     * Build a complete published primary-sitting fixture with:
     * - studentPass (passed unit1: 78% A)
     * - studentFail (failed unit1: CW 25/30 + Exam 14/70 = 39% F)
     * - studentAbsent (absent in unit1: CW 26/30 + Exam Absent = 26% F / absent)
     * - studentWithheld (irregularity withheld in unit1)
     * - studentRetake (failed unit1: CW 20/30 + Exam 15/70 = 35% F)
     *
     * @return array<string, mixed>
     */
    protected function createStage86Fixture(): array
    {
        $superAdmin = $this->createRoleUser('super_admin', 'S86_SUPER');
        $admin = $this->createRoleUser('admin', 'S86_ADMIN');
        $registrar = $this->createRoleUser('registrar', 'S86_REGISTRAR');
        $finance = $this->createRoleUser('finance_officer', 'S86_FINANCE');
        $admissions = $this->createRoleUser('admissions_officer', 'S86_ADMISSIONS');

        $dept = Department::factory()->create([
            'code' => 'S86-DEPT',
            'name' => 'Department of ICT & Engineering',
            'is_active' => true,
        ]);

        $ay = AcademicYear::factory()->create([
            'code' => 'S86-2026',
            'name' => '2026/2027',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
            'is_current' => true,
        ]);

        $sem = Semester::factory()->create([
            'academic_year_id' => $ay->id,
            'code' => 'S86-SEM1',
            'name' => 'Semester 1',
            'start_date' => '2026-01-05',
            'end_date' => '2026-05-30',
            'is_active' => true,
            'is_current' => true,
        ]);

        $program = Program::factory()->create([
            'department_id' => $dept->id,
            'code' => 'S86-DIP-ICT',
            'name' => 'Diploma in ICT',
            'is_active' => true,
        ]);

        $unit1 = Unit::factory()->create([
            'department_id' => $dept->id,
            'code' => 'S86-ICT101',
            'name' => 'Database Systems',
            'credit_hours' => 3,
            'is_active' => true,
        ]);

        $unit2 = Unit::factory()->create([
            'department_id' => $dept->id,
            'code' => 'S86-ICT102',
            'name' => 'Operating Systems',
            'credit_hours' => 3,
            'is_active' => true,
        ]);

        $program->units()->attach($unit1->id, ['academic_year_level' => 1, 'semester_number' => 1, 'is_core' => true]);
        $program->units()->attach($unit2->id, ['academic_year_level' => 1, 'semester_number' => 1, 'is_core' => true]);

        $classGroup = ClassGroup::factory()->create([
            'program_id' => $program->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'name' => 'DICT-S86-A',
            'code' => 'DICT-S86-A',
            'is_active' => true,
        ]);

        $room1 = Room::create(['name' => 'S86 Hall A', 'capacity' => 80, 'type' => 'exam_hall', 'is_active' => true]);
        $room2 = Room::create(['name' => 'S86 Hall B', 'capacity' => 60, 'type' => 'lecture_room', 'is_active' => true]);

        $teacherUser1 = $this->createRoleUser('teacher', 'S86_TEACHER1');
        $teacherProfile1 = TeacherProfile::factory()->create([
            'user_id' => $teacherUser1->id,
            'employee_number' => 'EMP-S86-01',
            'first_name' => 'Grace',
            'last_name' => 'Wanjiku',
            'status' => 'active',
        ]);

        $teacherUser2 = $this->createRoleUser('teacher', 'S86_TEACHER2');
        $teacherProfile2 = TeacherProfile::factory()->create([
            'user_id' => $teacherUser2->id,
            'employee_number' => 'EMP-S86-02',
            'first_name' => 'Peter',
            'last_name' => 'Kamau',
            'status' => 'active',
        ]);

        $assign1 = TeacherAssignment::create([
            'teacher_profile_id' => $teacherProfile1->id,
            'unit_id' => $unit1->id,
            'class_group_id' => $classGroup->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'status' => TeacherAssignmentStatus::ACTIVE->value,
        ]);

        TeacherAssignment::create([
            'teacher_profile_id' => $teacherProfile2->id,
            'unit_id' => $unit2->id,
            'class_group_id' => $classGroup->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'status' => TeacherAssignmentStatus::ACTIVE->value,
        ]);

        $catType = AssessmentType::firstOrCreate(
            ['code' => 'CAT_S86'],
            ['name' => 'Continuous Assessment Test S86', 'default_weight' => 30, 'is_active' => true]
        );

        $makeStudent = function (string $code, string $first, string $last) use ($program, $ay, $sem, $classGroup, $unit1): array {
            $u = $this->createRoleUser('student', $code);
            $sp = StudentProfile::factory()->create([
                'user_id' => $u->id,
                'program_id' => $program->id,
                'admission_number' => $code,
                'first_name' => $first,
                'last_name' => $last,
                'status' => StudentStatus::ACTIVE->value,
            ]);

            StudentEnrollment::create([
                'student_profile_id' => $sp->id,
                'program_id' => $program->id,
                'academic_year_id' => $ay->id,
                'semester_id' => $sem->id,
                'class_group_id' => $classGroup->id,
                'status' => EnrollmentStatus::ACTIVE->value,
                'enrollment_date' => now()->toDateString(),
            ]);

            $classGroup->students()->attach($sp->id, ['status' => 'active']);

            $reg = UnitRegistration::create([
                'student_profile_id' => $sp->id,
                'academic_year_id' => $ay->id,
                'semester_id' => $sem->id,
                'status' => 'approved',
            ]);

            UnitRegistrationItem::create([
                'unit_registration_id' => $reg->id,
                'unit_id' => $unit1->id,
                'status' => 'enrolled',
            ]);

            return ['user' => $u, 'profile' => $sp];
        };

        $sPass = $makeStudent('ETI-S86-001', 'Alice', 'Pass');
        $sFail = $makeStudent('ETI-S86-002', 'Brian', 'Fail');
        $sAbsent = $makeStudent('ETI-S86-003', 'Clara', 'Absent');
        $sWithheld = $makeStudent('ETI-S86-004', 'David', 'Withheld');
        $sRetake = $makeStudent('ETI-S86-005', 'Evelyn', 'Retake');

        // Locked CAT assessment for Unit 1 (weight 30)
        $cat = Assessment::create([
            'teacher_assignment_id' => $assign1->id,
            'assessment_type_id' => $catType->id,
            'title' => 'Unit 1 CAT',
            'max_score' => 30,
            'weight' => 30,
            'status' => 'locked',
        ]);

        foreach ([
            [$sPass['profile'], 24],
            [$sFail['profile'], 25],
            [$sAbsent['profile'], 26],
            [$sWithheld['profile'], 22],
            [$sRetake['profile'], 20],
        ] as [$sp, $cwScore]) {
            AssessmentScore::create([
                'assessment_id' => $cat->id,
                'student_profile_id' => $sp->id,
                'score' => $cwScore,
            ]);
        }

        // Primary Main Exam Period & Paper for Unit 1 (weight 70, max 70)
        $mainPeriod = ExamPeriod::create([
            'name' => 'May 2026 Main Examinations',
            'code' => 'EP-S86-MAIN',
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'start_date' => '2026-05-01',
            'end_date' => '2026-05-20',
            'status' => ExamPeriodStatus::ACTIVE->value,
            'is_active' => true,
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);

        $suppPeriod = ExamPeriod::create([
            'name' => 'July 2026 Supplementary & Special Examinations',
            'code' => 'EP-S86-SUPP',
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'start_date' => '2026-07-01',
            'end_date' => '2026-07-20',
            'status' => ExamPeriodStatus::ACTIVE->value,
            'is_active' => true,
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);

        $mainPaper = ExamPaper::create([
            'reference_number' => 'EXM-S86-MAIN-101',
            'title' => 'Database Systems End-of-Semester Exam',
            'exam_period_id' => $mainPeriod->id,
            'unit_id' => $unit1->id,
            'program_id' => $program->id,
            'class_group_id' => $classGroup->id,
            'exam_type' => ExamType::END_OF_SEMESTER->value,
            'exam_date' => '2026-05-10',
            'start_time' => '09:00',
            'end_time' => '12:00',
            'duration_minutes' => 180,
            'room_id' => $room1->id,
            'venue' => $room1->name,
            'max_score' => 70,
            'weight' => 70,
            'status' => ExamPaperStatus::APPROVED->value,
            'created_by' => $admin->id,
            'approved_by' => $admin->id,
            'approved_at' => now(),
        ]);

        $this->actingAs($teacherUser1)->putJson("/api/teacher/examinations/{$mainPaper->id}/marks", [
            'mode' => 'submitted',
            'marks' => [
                ['student_profile_id' => $sPass['profile']->id, 'score' => 54, 'is_absent' => false],
                ['student_profile_id' => $sFail['profile']->id, 'score' => 14, 'is_absent' => false],
                ['student_profile_id' => $sAbsent['profile']->id, 'score' => null, 'is_absent' => true],
                ['student_profile_id' => $sWithheld['profile']->id, 'score' => 45, 'is_absent' => false, 'irregularity_reported' => true, 'irregularity_notes' => 'Unauthorized notes under desk'],
                ['student_profile_id' => $sRetake['profile']->id, 'score' => 15, 'is_absent' => false],
            ],
        ])->assertOk();

        $this->actingAs($admin)->postJson("/api/exam-papers/{$mainPaper->id}/marks/lock")->assertOk();

        // Calculate, approve & publish primary results (withheld stays unpublished)
        $this->actingAs($admin)->postJson('/api/results/calculate-batch', [
            'unit_id' => $unit1->id,
            'semester_id' => $sem->id,
            'class_group_id' => $classGroup->id,
        ])->assertOk();

        $this->actingAs($admin)->postJson('/api/results/approve', [
            'unit_id' => $unit1->id,
            'semester_id' => $sem->id,
            'class_group_id' => $classGroup->id,
        ])->assertOk();

        $this->actingAs($admin)->postJson('/api/results/publish', [
            'unit_id' => $unit1->id,
            'semester_id' => $sem->id,
            'class_group_id' => $classGroup->id,
        ])->assertOk();

        return compact(
            'superAdmin',
            'admin',
            'registrar',
            'finance',
            'admissions',
            'teacherUser1',
            'teacherProfile1',
            'teacherUser2',
            'teacherProfile2',
            'dept',
            'ay',
            'sem',
            'program',
            'unit1',
            'unit2',
            'classGroup',
            'room1',
            'room2',
            'mainPeriod',
            'suppPeriod',
            'mainPaper',
            'sPass',
            'sFail',
            'sAbsent',
            'sWithheld',
            'sRetake'
        );
    }

    public function test_supplementary_eligibility_classification_registration_and_restrictions(): void
    {
        $f = $this->createStage86Fixture();

        // Also create an unapproved draft StudentUnitResult on unit2 to verify draft results are excluded/rejected
        $draftResult = StudentUnitResult::create([
            'student_profile_id' => $f['sFail']['profile']->id,
            'unit_id' => $f['unit2']->id,
            'semester_id' => $f['sem']->id,
            'coursework_score' => 15,
            'exam_score' => 10,
            'total_score' => 25,
            'grade' => 'F',
            'grade_point' => 0,
            'credit_hours' => 3,
            'credit_points' => 0,
            'result_status' => 'fail',
            'approval_status' => 'draft',
            'is_published' => false,
        ]);

        // Unauthorized roles cannot access staff supplementary management endpoints
        foreach ([$f['sFail']['user'], $f['teacherUser1'], $f['finance'], $f['admissions']] as $unauthUser) {
            $this->actingAs($unauthUser)->getJson('/api/supplementary-exams/eligibility')->assertForbidden();
            $this->actingAs($unauthUser)->getJson('/api/supplementary-exams')->assertForbidden();
        }

        // Registrar queries eligibility list
        $eligRes = $this->actingAs($f['registrar'])
            ->getJson("/api/supplementary-exams/eligibility?semester_id={$f['sem']->id}&category=any")
            ->assertOk();

        $stats = $eligRes->json('data.stats');
        $this->assertSame(2, $stats['supplementary_eligible']); // sFail + sRetake
        $this->assertSame(1, $stats['special_eligible']);       // sAbsent
        $this->assertSame(1, $stats['ineligible_withheld']);    // sWithheld
        $this->assertSame(1, $stats['ineligible_passed']);      // sPass

        $itemsByStudent = collect($eligRes->json('data.items'))->keyBy('student_profile_id');
        $this->assertSame('supplementary_eligible', $itemsByStudent[$f['sFail']['profile']->id]['eligibility']['category']);
        $this->assertSame('special_eligible', $itemsByStudent[$f['sAbsent']['profile']->id]['eligibility']['category']);
        $this->assertSame('ineligible_withheld', $itemsByStudent[$f['sWithheld']['profile']->id]['eligibility']['category']);
        $this->assertSame('ineligible_passed', $itemsByStudent[$f['sPass']['profile']->id]['eligibility']['category']);

        // Cannot register passed, withheld, absent (wrong type), or unapproved draft results for Supplementary
        $passResultId = StudentUnitResult::where('student_profile_id', $f['sPass']['profile']->id)->where('unit_id', $f['unit1']->id)->value('id');
        $withheldResultId = StudentUnitResult::where('student_profile_id', $f['sWithheld']['profile']->id)->where('unit_id', $f['unit1']->id)->value('id');
        $absentResultId = StudentUnitResult::where('student_profile_id', $f['sAbsent']['profile']->id)->where('unit_id', $f['unit1']->id)->value('id');
        $failResultId = StudentUnitResult::where('student_profile_id', $f['sFail']['profile']->id)->where('unit_id', $f['unit1']->id)->value('id');

        foreach ([$passResultId, $withheldResultId, $absentResultId, $draftResult->id] as $ineligibleId) {
            $this->actingAs($f['registrar'])->postJson('/api/supplementary-exams/register', [
                'student_unit_result_ids' => [$ineligibleId],
                'exam_type' => 'supplementary',
            ])->assertStatus(422);
        }

        // Valid Supplementary registration for failed student
        $regRes = $this->actingAs($f['registrar'])->postJson('/api/supplementary-exams/register', [
            'student_unit_result_ids' => [$failResultId],
            'exam_type' => 'supplementary',
            'exam_period_id' => $f['suppPeriod']->id,
            'auto_approve' => true,
            'notes' => 'Approved first supplementary sitting',
        ])->assertCreated();

        $this->assertSame(1, $regRes->json('data.registered_count'));
        $attempt = $regRes->json('data.records.0');
        $this->assertSame('supplementary', $attempt['exam_type']);
        $this->assertSame(1, $attempt['attempt_number']);
        $this->assertSame('C', $attempt['capped_grade']);
        $this->assertSame('approved', $attempt['approval_status']);
        $this->assertSame('pending_sitting', $attempt['revision_status']);
        $this->assertSame('39.00', $attempt['previous_snapshot']['total_score']);
        $this->assertSame('25.00', $attempt['previous_snapshot']['coursework_score']);
        $this->assertSame('14.00', $attempt['previous_snapshot']['exam_score']);
        $this->assertSame('F', $attempt['previous_snapshot']['grade']);

        // Duplicate active Supplementary registration is rejected
        $this->actingAs($f['registrar'])->postJson('/api/supplementary-exams/register', [
            'student_unit_result_ids' => [$failResultId],
            'exam_type' => 'supplementary',
        ])->assertStatus(422);

        $this->assertTrue(AuditLog::where('action', 'supplementary_exam_registered')->exists());
    }

    public function test_special_exam_request_student_self_service_approval_rejection_and_idor(): void
    {
        $f = $this->createStage86Fixture();

        $absentResultId = StudentUnitResult::where('student_profile_id', $f['sAbsent']['profile']->id)->where('unit_id', $f['unit1']->id)->value('id');
        $failResultId = StudentUnitResult::where('student_profile_id', $f['sFail']['profile']->id)->where('unit_id', $f['unit1']->id)->value('id');
        $passResultId = StudentUnitResult::where('student_profile_id', $f['sPass']['profile']->id)->where('unit_id', $f['unit1']->id)->value('id');

        // Student self-service lookup shows the published absent unit as eligible
        $studentInit = $this->actingAs($f['sAbsent']['user'])
            ->getJson('/api/student/special-exams')
            ->assertOk();
        $this->assertCount(1, $studentInit->json('data.eligible_for_special_request'));
        $this->assertSame($absentResultId, $studentInit->json('data.eligible_for_special_request.0.student_unit_result_id'));

        // Anti-IDOR: sFail cannot request a Special Exam on sAbsent's unit result (403)
        $this->actingAs($f['sFail']['user'])->postJson('/api/student/special-exams', [
            'student_unit_result_id' => $absentResultId,
            'reason' => 'Attempting to request on another student profile',
        ])->assertForbidden();

        // Student cannot request Special Exam on a failed or passed result (422)
        $this->actingAs($f['sFail']['user'])->postJson('/api/student/special-exams', [
            'student_unit_result_id' => $failResultId,
            'reason' => 'Failed sitting is supplementary, not special',
        ])->assertStatus(422);

        $this->actingAs($f['sPass']['user'])->postJson('/api/student/special-exams', [
            'student_unit_result_id' => $passResultId,
            'reason' => 'Already passed this unit',
        ])->assertStatus(422);

        // Mandatory reason min:5 enforced
        $this->actingAs($f['sAbsent']['user'])->postJson('/api/student/special-exams', [
            'student_unit_result_id' => $absentResultId,
            'reason' => 'Sick',
        ])->assertStatus(422);

        // Valid self-service Special Exam request
        $reqRes = $this->actingAs($f['sAbsent']['user'])->postJson('/api/student/special-exams', [
            'student_unit_result_id' => $absentResultId,
            'reason' => 'Hospitalized with acute malaria on 10 May 2026 (medical discharge summary attached at clinic).',
        ])->assertCreated();

        $specialId = $reqRes->json('data.id');
        $this->assertSame('special', $reqRes->json('data.exam_type'));
        $this->assertNull($reqRes->json('data.capped_grade'));
        $this->assertSame('pending', $reqRes->json('data.approval_status'));
        $this->assertTrue(AuditLog::where('action', 'special_exam_requested')->exists());

        // Duplicate pending Special Exam request is blocked
        $this->actingAs($f['sAbsent']['user'])->postJson('/api/student/special-exams', [
            'student_unit_result_id' => $absentResultId,
            'reason' => 'Duplicate request while first is pending',
        ])->assertStatus(422);

        // Unauthorized roles cannot approve/reject
        foreach ([$f['sAbsent']['user'], $f['teacherUser1'], $f['finance'], $f['admissions']] as $unauthUser) {
            $this->actingAs($unauthUser)->postJson("/api/supplementary-exams/{$specialId}/decide", [
                'decision' => 'approved',
            ])->assertForbidden();
        }

        // Rejection requires mandatory reason >= 5 chars
        $this->actingAs($f['registrar'])->postJson("/api/supplementary-exams/{$specialId}/decide", [
            'decision' => 'rejected',
            'reason' => 'No',
        ])->assertStatus(422);

        // Reject first request cleanly
        $rejRes = $this->actingAs($f['registrar'])->postJson("/api/supplementary-exams/{$specialId}/decide", [
            'decision' => 'rejected',
            'reason' => 'Medical certificate date was illegible; please resubmit verified copy.',
        ])->assertOk();

        $this->assertSame('rejected', $rejRes->json('data.approval_status'));
        $this->assertTrue(AuditLog::where('action', 'supplementary_special_rejected')->exists());

        // Staff submits verified Special Exam request and Registrar approves it
        $staffReq = $this->actingAs($f['registrar'])->postJson('/api/supplementary-exams/special-requests', [
            'student_unit_result_id' => $absentResultId,
            'exam_period_id' => $f['suppPeriod']->id,
            'reason' => 'Verified original hospital discharge letter presented to Registrar office.',
        ])->assertCreated();

        $secondSpecialId = $staffReq->json('data.id');

        $appRes = $this->actingAs($f['admin'])->postJson("/api/supplementary-exams/{$secondSpecialId}/decide", [
            'decision' => 'approved',
            'notes' => 'Approved for July 2026 Special Examination sitting.',
        ])->assertOk();

        $this->assertSame('approved', $appRes->json('data.approval_status'));
        $this->assertTrue(AuditLog::where('action', 'supplementary_special_approved')->exists());
    }

    public function test_scheduling_conflict_prevention_candidate_scoping_and_teacher_marks_entry(): void
    {
        $f = $this->createStage86Fixture();

        $failResultId = StudentUnitResult::where('student_profile_id', $f['sFail']['profile']->id)->where('unit_id', $f['unit1']->id)->value('id');
        $absentResultId = StudentUnitResult::where('student_profile_id', $f['sAbsent']['profile']->id)->where('unit_id', $f['unit1']->id)->value('id');

        $suppAttemptId = $this->actingAs($f['registrar'])->postJson('/api/supplementary-exams/register', [
            'student_unit_result_ids' => [$failResultId],
            'exam_type' => 'supplementary',
            'exam_period_id' => $f['suppPeriod']->id,
            'auto_approve' => true,
        ])->assertCreated()->json('data.records.0.id');

        $specialAttemptId = $this->actingAs($f['registrar'])->postJson('/api/supplementary-exams/special-requests', [
            'student_unit_result_id' => $absentResultId,
            'exam_period_id' => $f['suppPeriod']->id,
            'reason' => 'Approved compassionate absence for primary sitting.',
        ])->assertCreated()->json('data.id');

        $this->actingAs($f['admin'])->postJson("/api/supplementary-exams/{$specialAttemptId}/decide", [
            'decision' => 'approved',
        ])->assertOk();

        // Schedule Supplementary ExamPaper in Room 1 with Teacher 1 as invigilator
        $schedSupp = $this->actingAs($f['admin'])->postJson('/api/supplementary-exams/schedule', [
            'attempt_ids' => [$suppAttemptId],
            'exam_period_id' => $f['suppPeriod']->id,
            'exam_date' => '2026-07-10',
            'start_time' => '09:00',
            'end_time' => '12:00',
            'room_id' => $f['room1']->id,
            'invigilator_id' => $f['teacherProfile1']->id,
            'max_score' => 70,
            'weight' => 70,
            'status' => 'approved',
        ])->assertOk();

        $suppPaperId = $schedSupp->json('data.exam_paper.id');
        $this->assertSame(1, $schedSupp->json('data.linked_count'));

        // Room clash guard: scheduling Special ExamPaper in same Room 1 at overlapping time fails (422)
        $this->actingAs($f['admin'])->postJson('/api/supplementary-exams/schedule', [
            'attempt_ids' => [$specialAttemptId],
            'exam_period_id' => $f['suppPeriod']->id,
            'exam_date' => '2026-07-10',
            'start_time' => '10:00',
            'end_time' => '13:00',
            'room_id' => $f['room1']->id,
            'max_score' => 70,
            'weight' => 70,
        ])->assertStatus(422);

        // Invigilator clash guard: different room (Room 2) but same invigilator at overlapping time fails (422)
        $this->actingAs($f['admin'])->postJson('/api/supplementary-exams/schedule', [
            'attempt_ids' => [$specialAttemptId],
            'exam_period_id' => $f['suppPeriod']->id,
            'exam_date' => '2026-07-10',
            'start_time' => '10:00',
            'end_time' => '13:00',
            'room_id' => $f['room2']->id,
            'invigilator_id' => $f['teacherProfile1']->id,
            'max_score' => 70,
            'weight' => 70,
        ])->assertStatus(422);

        // Schedule Special ExamPaper cleanly in Room 2 in afternoon slot
        $schedSpecial = $this->actingAs($f['admin'])->postJson('/api/supplementary-exams/schedule', [
            'attempt_ids' => [$specialAttemptId],
            'exam_period_id' => $f['suppPeriod']->id,
            'exam_date' => '2026-07-10',
            'start_time' => '14:00',
            'end_time' => '17:00',
            'room_id' => $f['room2']->id,
            'invigilator_id' => $f['teacherProfile1']->id,
            'max_score' => 70,
            'weight' => 70,
            'status' => 'approved',
        ])->assertOk();

        $specialPaperId = $schedSpecial->json('data.exam_paper.id');

        // Candidate roster scoping: Supplementary paper has ONLY sFail (NOT sPass, sAbsent, sWithheld, or sRetake!)
        $suppCandidates = $this->actingAs($f['teacherUser1'])
            ->getJson("/api/teacher/examinations/{$suppPaperId}/candidates")
            ->assertOk()
            ->json('data.candidates');

        $this->assertCount(1, $suppCandidates);
        $this->assertSame($f['sFail']['profile']->id, $suppCandidates[0]['student_profile_id']);

        // Special paper has ONLY sAbsent
        $specialCandidates = $this->actingAs($f['teacherUser1'])
            ->getJson("/api/teacher/examinations/{$specialPaperId}/candidates")
            ->assertOk()
            ->json('data.candidates');

        $this->assertCount(1, $specialCandidates);
        $this->assertSame($f['sAbsent']['profile']->id, $specialCandidates[0]['student_profile_id']);

        // Student exam schedule scoping: passed student does NOT see supplementary or special papers!
        $passScheduleIds = collect(
            $this->actingAs($f['sPass']['user'])->getJson('/api/student/examinations')->assertOk()->json('data.examinations')
        )->pluck('id')->all();
        $this->assertContains($f['mainPaper']->id, $passScheduleIds);
        $this->assertNotContains($suppPaperId, $passScheduleIds);
        $this->assertNotContains($specialPaperId, $passScheduleIds);

        // Approved supplementary candidate sees supplementary paper (and NOT special paper)
        $failScheduleIds = collect(
            $this->actingAs($f['sFail']['user'])->getJson('/api/student/examinations')->assertOk()->json('data.examinations')
        )->pluck('id')->all();
        $this->assertContains($suppPaperId, $failScheduleIds);
        $this->assertNotContains($specialPaperId, $failScheduleIds);

        // Unassigned teacher (teacherUser2 teaches unit2, not unit1) gets 403 on unit1 supplementary marks
        $this->actingAs($f['teacherUser2'])->getJson("/api/teacher/examinations/{$suppPaperId}/candidates")->assertForbidden();
        $this->actingAs($f['teacherUser2'])->putJson("/api/teacher/examinations/{$suppPaperId}/marks", [
            'mode' => 'submitted',
            'marks' => [['student_profile_id' => $f['sFail']['profile']->id, 'score' => 50, 'is_absent' => false]],
        ])->assertForbidden();

        // Assigned teacher (teacherUser1) enters and submits supplementary marks; primary sitting mark stays untouched!
        $this->actingAs($f['teacherUser1'])->putJson("/api/teacher/examinations/{$suppPaperId}/marks", [
            'mode' => 'submitted',
            'marks' => [['student_profile_id' => $f['sFail']['profile']->id, 'score' => 56, 'is_absent' => false]],
        ])->assertOk();

        $primaryMark = ExamMark::where('exam_paper_id', $f['mainPaper']->id)
            ->where('student_profile_id', $f['sFail']['profile']->id)
            ->firstOrFail();
        $this->assertSame('14.00', (string) $primaryMark->score);
    }

    public function test_staged_grading_grade_cap_frozen_transcript_guard_publication_and_retake_lifecycle(): void
    {
        $f = $this->createStage86Fixture();

        $failResultId = StudentUnitResult::where('student_profile_id', $f['sFail']['profile']->id)->where('unit_id', $f['unit1']->id)->value('id');
        $absentResultId = StudentUnitResult::where('student_profile_id', $f['sAbsent']['profile']->id)->where('unit_id', $f['unit1']->id)->value('id');
        $retakeSeedResultId = StudentUnitResult::where('student_profile_id', $f['sRetake']['profile']->id)->where('unit_id', $f['unit1']->id)->value('id');

        // Register sFail + sRetake for Supplementary Attempt #1, and sAbsent for Special Attempt #1
        $regSupp = $this->actingAs($f['registrar'])->postJson('/api/supplementary-exams/register', [
            'student_unit_result_ids' => [$failResultId, $retakeSeedResultId],
            'exam_type' => 'supplementary',
            'exam_period_id' => $f['suppPeriod']->id,
            'auto_approve' => true,
        ])->assertCreated()->json('data.records');

        $suppByStudent = collect($regSupp)->keyBy('student_profile_id');
        $failSuppId = $suppByStudent[$f['sFail']['profile']->id]['id'];
        $retakeSuppId = $suppByStudent[$f['sRetake']['profile']->id]['id'];

        $specialId = $this->actingAs($f['registrar'])->postJson('/api/supplementary-exams/special-requests', [
            'student_unit_result_id' => $absentResultId,
            'exam_period_id' => $f['suppPeriod']->id,
            'reason' => 'Verified medical absence during May 2026 examination period.',
        ])->assertCreated()->json('data.id');

        $this->actingAs($f['admin'])->postJson("/api/supplementary-exams/{$specialId}/decide", [
            'decision' => 'approved',
        ])->assertOk();

        // Schedule both papers
        $suppPaperId = $this->actingAs($f['admin'])->postJson('/api/supplementary-exams/schedule', [
            'attempt_ids' => [$failSuppId, $retakeSuppId],
            'exam_period_id' => $f['suppPeriod']->id,
            'exam_date' => '2026-07-12',
            'start_time' => '09:00',
            'end_time' => '12:00',
            'room_id' => $f['room1']->id,
            'max_score' => 70,
            'weight' => 70,
            'status' => 'approved',
        ])->assertOk()->json('data.exam_paper.id');

        $specialPaperId = $this->actingAs($f['admin'])->postJson('/api/supplementary-exams/schedule', [
            'attempt_ids' => [$specialId],
            'exam_period_id' => $f['suppPeriod']->id,
            'exam_date' => '2026-07-12',
            'start_time' => '14:00',
            'end_time' => '17:00',
            'room_id' => $f['room2']->id,
            'max_score' => 70,
            'weight' => 70,
            'status' => 'approved',
        ])->assertOk()->json('data.exam_paper.id');

        // Enter marks:
        // - sFail scores 56/70 (80% exam) + CW 25 = 81.00% raw -> capped at 'C' (2.00 GP)!
        // - sRetake scores 18/70 (25.71% exam < 40% hurdle!) + CW 20 = 38.00% -> fails Supplementary Attempt #1 ('F', 0.00 GP)!
        // - sAbsent scores 52.5/70 (75% exam) + CW 26 = 78.50% -> Special exam is UNCAPPED -> 'A' (4.00 GP)!
        $this->actingAs($f['teacherUser1'])->putJson("/api/teacher/examinations/{$suppPaperId}/marks", [
            'mode' => 'submitted',
            'marks' => [
                ['student_profile_id' => $f['sFail']['profile']->id, 'score' => 56, 'is_absent' => false],
                ['student_profile_id' => $f['sRetake']['profile']->id, 'score' => 18, 'is_absent' => false],
            ],
        ])->assertOk();

        // Calculation MUST be blocked while paper is still unlocked!
        $this->actingAs($f['admin'])->postJson("/api/supplementary-exams/{$failSuppId}/calculate-revision")
            ->assertStatus(422);

        $this->actingAs($f['admin'])->postJson("/api/exam-papers/{$suppPaperId}/marks/lock")->assertOk();

        $this->actingAs($f['teacherUser1'])->putJson("/api/teacher/examinations/{$specialPaperId}/marks", [
            'mode' => 'submitted',
            'marks' => [
                ['student_profile_id' => $f['sAbsent']['profile']->id, 'score' => 52.5, 'is_absent' => false],
            ],
        ])->assertOk();

        $this->actingAs($f['admin'])->postJson("/api/exam-papers/{$specialPaperId}/marks/lock")->assertOk();

        // Calculate staged revisions
        $calcSuppBatch = $this->actingAs($f['admin'])
            ->postJson("/api/supplementary-exams/papers/{$suppPaperId}/calculate-revisions")
            ->assertOk();
        $this->assertSame(2, $calcSuppBatch->json('data.calculated_count'));

        $failCalc = SupplementarySpecialExam::findOrFail($failSuppId);
        $this->assertSame('draft_calculated', $failCalc->revision_status);
        $this->assertSame('81.00', (string) $failCalc->raw_total_score);
        $this->assertSame('81.00', (string) $failCalc->new_score);
        $this->assertSame('C', $failCalc->new_grade);
        $this->assertSame('2.00', (string) $failCalc->new_grade_point);
        $this->assertSame('pass', $failCalc->new_result_status);

        $retakeFailCalc = SupplementarySpecialExam::findOrFail($retakeSuppId);
        $this->assertSame('F', $retakeFailCalc->new_grade);
        $this->assertSame('fail', $retakeFailCalc->new_result_status);

        $specialCalcRes = $this->actingAs($f['admin'])
            ->postJson("/api/supplementary-exams/{$specialId}/calculate-revision")
            ->assertOk()
            ->json('data');
        $this->assertSame('78.50', $specialCalcRes['revised_outcome']['total_score']);
        $this->assertSame('A', $specialCalcRes['revised_outcome']['grade']);
        $this->assertSame('4.00', $specialCalcRes['revised_outcome']['grade_point']);
        $this->assertSame('pass', $specialCalcRes['revised_outcome']['result_status']);

        // Approve staged revisions
        $this->actingAs($f['admin'])->postJson("/api/supplementary-exams/{$failSuppId}/approve-revision", [
            'notes' => 'Verified coursework carry-over and C grade cap.',
        ])->assertOk();
        $this->actingAs($f['admin'])->postJson("/api/supplementary-exams/{$retakeSuppId}/approve-revision")->assertOk();
        $this->actingAs($f['admin'])->postJson("/api/supplementary-exams/{$specialId}/approve-revision")->assertOk();

        // CRITICAL PRIVACY INVARIANT: Before publication, student portals MUST NOT leak revised scores/grades!
        $prePubRecords = $this->actingAs($f['sFail']['user'])->getJson('/api/student/academic-records')->assertOk();
        $this->assertSame('F', $prePubRecords->json('data.results.0.grade'));
        $this->assertEquals(39.0, (float) $prePubRecords->json('data.results.0.total_score'));

        $prePubTranscript = $this->actingAs($f['sFail']['user'])->getJson('/api/student/transcript')->assertOk();
        $this->assertSame('F', $prePubTranscript->json('data.transcript.0.results.0.grade'));

        $prePubSpecialList = $this->actingAs($f['sFail']['user'])->getJson('/api/student/special-exams')->assertOk();
        $this->assertNull($prePubSpecialList->json('data.items.0.revised_outcome'));
        $this->assertSame('under_review', $prePubSpecialList->json('data.items.0.revision_status'));
        $this->assertArrayNotHasKey('draft_calculated', $prePubSpecialList->json('data.stats'));
        $this->assertArrayNotHasKey('revision_approved', $prePubSpecialList->json('data.stats'));

        // Reopening & editing remedial marks invalidates unpublished approved revision back to pending_sitting!
        $this->actingAs($f['admin'])->postJson("/api/exam-papers/{$specialPaperId}/marks/reopen", [
            'reason' => 'Recheck script page 4 addition before publication',
        ])->assertOk();
        $this->assertSame('pending_sitting', SupplementarySpecialExam::findOrFail($specialId)->revision_status);

        // Re-lock, recalculate & re-approve special revision
        $this->actingAs($f['admin'])->postJson("/api/exam-papers/{$specialPaperId}/marks/lock")->assertOk();
        $this->actingAs($f['admin'])->postJson("/api/supplementary-exams/{$specialId}/calculate-revision")->assertOk();
        $this->actingAs($f['admin'])->postJson("/api/supplementary-exams/{$specialId}/approve-revision")->assertOk();

        // FROZEN TRANSCRIPT PROTECTION: Freeze sFail's semester transcript and verify publish is blocked with 422 frozen_transcript!
        $this->actingAs($f['admin'])->postJson('/api/results/freeze', [
            'semester_id' => $f['sem']->id,
            'student_ids' => [$f['sFail']['profile']->id],
            'notes' => 'Official semester transcript issued',
        ])->assertOk();

        $this->actingAs($f['admin'])->postJson("/api/supplementary-exams/{$failSuppId}/publish-revision")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['frozen_transcript']);

        // Confirm StudentUnitResult stayed untouched during blocked publish
        $this->assertSame('F', StudentUnitResult::findOrFail($failResultId)->grade);

        // Authorized unfreeze with mandatory justification, then publish succeeds!
        $this->actingAs($f['admin'])->postJson('/api/results/unfreeze', [
            'semester_id' => $f['sem']->id,
            'student_ids' => [$f['sFail']['profile']->id],
            'reason' => 'Authorized unfreeze to publish approved July 2026 Supplementary Examination revision.',
        ])->assertOk();

        $this->actingAs($f['admin'])->postJson("/api/supplementary-exams/{$failSuppId}/publish-revision")->assertOk();
        $this->actingAs($f['admin'])->postJson("/api/supplementary-exams/{$specialId}/publish-revision")->assertOk();
        $this->actingAs($f['admin'])->postJson("/api/supplementary-exams/{$retakeSuppId}/publish-revision")->assertOk();

        // Duplicate re-publication or recalculation of published revision is rejected (422)
        $this->actingAs($f['admin'])->postJson("/api/supplementary-exams/{$failSuppId}/publish-revision")->assertStatus(422);
        $this->actingAs($f['admin'])->postJson("/api/supplementary-exams/{$failSuppId}/calculate-revision")->assertStatus(422);

        // Verify sFail now sees capped 'C' (2.00 GP) in student academic records & transcript, with original F archived in attempt_history!
        $updatedFailResult = StudentUnitResult::findOrFail($failResultId);
        $this->assertSame('C', $updatedFailResult->grade);
        $this->assertSame('2.00', (string) $updatedFailResult->grade_point);
        $this->assertSame('6.00', (string) $updatedFailResult->credit_points);
        $this->assertSame('pass', $updatedFailResult->result_status);
        $this->assertCount(1, $updatedFailResult->calculation_metadata['attempt_history'] ?? []);
        $this->assertSame('F', $updatedFailResult->calculation_metadata['attempt_history'][0]['grade']);
        $this->assertSame('39.00', $updatedFailResult->calculation_metadata['attempt_history'][0]['total_score']);

        $postPubTranscript = $this->actingAs($f['sFail']['user'])->getJson('/api/student/transcript')->assertOk();
        $this->assertSame('C', $postPubTranscript->json('data.transcript.0.results.0.grade'));
        $this->assertEquals(2.0, (float) $postPubTranscript->json('data.overall_summary.cumulative_gpa'));

        // Verify sAbsent now sees uncapped 'A' (4.00 GP)
        $postPubSpecial = $this->actingAs($f['sAbsent']['user'])->getJson('/api/student/transcript')->assertOk();
        $this->assertSame('A', $postPubSpecial->json('data.transcript.0.results.0.grade'));
        $this->assertEquals(4.0, (float) $postPubSpecial->json('data.overall_summary.cumulative_gpa'));

        // RETAKE LIFECYCLE: sRetake failed published Supplementary Attempt #1 -> now classified as retake_eligible!
        $eligAfterSuppFail = $this->actingAs($f['registrar'])
            ->getJson("/api/supplementary-exams/eligibility?semester_id={$f['sem']->id}&category=retake_eligible")
            ->assertOk();
        $this->assertCount(1, $eligAfterSuppFail->json('data.items'));
        $this->assertSame($f['sRetake']['profile']->id, $eligAfterSuppFail->json('data.items.0.student_profile_id'));

        // Registering a 2nd 'supplementary' is blocked (must be 'retake')
        $this->actingAs($f['registrar'])->postJson('/api/supplementary-exams/register', [
            'student_unit_result_ids' => [$retakeSeedResultId],
            'exam_type' => 'supplementary',
        ])->assertStatus(422);

        // Register 'retake' (Attempt #2, uncapped grade by default)
        $retakeReg = $this->actingAs($f['registrar'])->postJson('/api/supplementary-exams/register', [
            'student_unit_result_ids' => [$retakeSeedResultId],
            'exam_type' => 'retake',
            'exam_period_id' => $f['suppPeriod']->id,
            'auto_approve' => true,
        ])->assertCreated()->json('data.records.0');

        $this->assertSame('retake', $retakeReg['exam_type']);
        $this->assertSame(2, $retakeReg['attempt_number']);
        $this->assertNull($retakeReg['capped_grade']);

        // Schedule, score 56/70 + CW 20 = 76.00% ('A' uncapped!), calculate, approve, and publish Retake Attempt #2
        $retakePaperId = $this->actingAs($f['admin'])->postJson('/api/supplementary-exams/schedule', [
            'attempt_ids' => [$retakeReg['id']],
            'exam_period_id' => $f['suppPeriod']->id,
            'exam_date' => '2026-07-18',
            'start_time' => '09:00',
            'end_time' => '12:00',
            'room_id' => $f['room1']->id,
            'max_score' => 70,
            'weight' => 70,
            'status' => 'approved',
        ])->assertOk()->json('data.exam_paper.id');

        $this->actingAs($f['teacherUser1'])->putJson("/api/teacher/examinations/{$retakePaperId}/marks", [
            'mode' => 'submitted',
            'marks' => [['student_profile_id' => $f['sRetake']['profile']->id, 'score' => 56, 'is_absent' => false]],
        ])->assertOk();

        $this->actingAs($f['admin'])->postJson("/api/exam-papers/{$retakePaperId}/marks/lock")->assertOk();

        $this->actingAs($f['admin'])->postJson("/api/supplementary-exams/{$retakeReg['id']}/calculate-revision")->assertOk();
        $this->actingAs($f['admin'])->postJson("/api/supplementary-exams/{$retakeReg['id']}/approve-revision")->assertOk();
        $this->actingAs($f['admin'])->postJson("/api/supplementary-exams/{$retakeReg['id']}/publish-revision")->assertOk();

        $finalRetakeResult = StudentUnitResult::findOrFail($retakeSeedResultId);
        $this->assertSame('A', $finalRetakeResult->grade);
        $this->assertSame('76.00', (string) $finalRetakeResult->total_score);
        // Both original primary sitting (35.00% F) and Attempt #1 Supplementary failure (38.00% F) are permanently archived!
        $this->assertCount(2, $finalRetakeResult->calculation_metadata['attempt_history'] ?? []);
        $this->assertSame('35.00', $finalRetakeResult->calculation_metadata['attempt_history'][0]['total_score']);
        $this->assertSame('38.00', $finalRetakeResult->calculation_metadata['attempt_history'][1]['total_score']);
        $this->assertTrue(AuditLog::where('action', 'supplementary_revision_published')->exists());
    }

    public function test_configurable_trusted_finance_integration_and_non_blocking_transcript_access(): void
    {
        $f = $this->createStage86Fixture();

        $failResultId = StudentUnitResult::where('student_profile_id', $f['sFail']['profile']->id)->where('unit_id', $f['unit1']->id)->value('id');

        $attempt = $this->actingAs($f['registrar'])->postJson('/api/supplementary-exams/register', [
            'student_unit_result_ids' => [$failResultId],
            'exam_type' => 'supplementary',
            'exam_period_id' => $f['suppPeriod']->id,
            'auto_approve' => true,
        ])->assertCreated()->json('data.records.0');

        // Default unconfigured state: zero arbitrary hardcoded fee amounts
        $this->assertSame('not_configured', $attempt['finance']['payment_status']);
        $this->assertTrue($attempt['finance']['is_cleared']);

        // Configure an active FeeType::EXAM FeeStructure (KES 1,500) and enable require_supplementary_fee_clearance
        $examFeeStructure = FeeStructure::create([
            'code' => 'FS-S86-SUPP-EXAM',
            'name' => 'Supplementary Examination Fee',
            'program_id' => $f['program']->id,
            'academic_year_id' => $f['ay']->id,
            'semester_id' => $f['sem']->id,
            'amount' => 1500.00,
            'currency' => 'KES',
            'type' => FeeType::EXAM,
            'is_mandatory' => false,
            'is_active' => true,
            'created_by' => $f['finance']->id,
        ]);

        Setting::updateOrCreate(
            ['key' => 'supplementary_fee_structure_id'],
            ['value' => (string) $examFeeStructure->id, 'group' => 'examinations', 'type' => 'string']
        );
        Setting::updateOrCreate(
            ['key' => 'require_supplementary_fee_clearance'],
            ['value' => 'true', 'group' => 'examinations', 'type' => 'boolean']
        );

        // Non-finance roles (registrar, teacher, student, admissions) cannot issue examination fee invoices
        foreach ([$f['registrar'], $f['teacherUser1'], $f['sFail']['user'], $f['admissions']] as $unauthBillingUser) {
            $this->actingAs($unauthBillingUser)->postJson("/api/supplementary-exams/{$attempt['id']}/invoice", [
                'fee_structure_id' => $examFeeStructure->id,
            ])->assertForbidden();
        }

        // Finance Officer generates real ledger-backed Invoice; malicious client payment flags are ignored!
        $invRes = $this->actingAs($f['finance'])->postJson("/api/supplementary-exams/{$attempt['id']}/invoice", [
            'fee_structure_id' => $examFeeStructure->id,
            'is_paid' => true,
            'status' => 'paid',
        ])->assertOk();

        $invoiceId = $invRes->json('data.finance.invoice.id');
        $this->assertNotNull($invoiceId);
        $this->assertSame('unpaid', $invRes->json('data.finance.payment_status'));
        $this->assertFalse($invRes->json('data.finance.is_cleared'));
        $this->assertSame('1500.00', $invRes->json('data.finance.invoice.balance'));

        // Schedule, enter marks, lock, calculate, and approve revision
        $paperId = $this->actingAs($f['admin'])->postJson('/api/supplementary-exams/schedule', [
            'attempt_ids' => [$attempt['id']],
            'exam_period_id' => $f['suppPeriod']->id,
            'exam_date' => '2026-07-15',
            'start_time' => '09:00',
            'end_time' => '12:00',
            'room_id' => $f['room1']->id,
            'max_score' => 70,
            'weight' => 70,
            'status' => 'approved',
        ])->assertOk()->json('data.exam_paper.id');

        $this->actingAs($f['teacherUser1'])->putJson("/api/teacher/examinations/{$paperId}/marks", [
            'mode' => 'submitted',
            'marks' => [['student_profile_id' => $f['sFail']['profile']->id, 'score' => 50, 'is_absent' => false]],
        ])->assertOk();

        $this->actingAs($f['admin'])->postJson("/api/exam-papers/{$paperId}/marks/lock")->assertOk();

        $this->actingAs($f['admin'])->postJson("/api/supplementary-exams/{$attempt['id']}/calculate-revision")->assertOk();
        $this->actingAs($f['admin'])->postJson("/api/supplementary-exams/{$attempt['id']}/approve-revision")->assertOk();

        // Publication is blocked (422 fee_clearance) while invoice is unpaid!
        $this->actingAs($f['admin'])->postJson("/api/supplementary-exams/{$attempt['id']}/publish-revision")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['fee_clearance']);

        // Unpaid supplementary fee NEVER blocks student access to their official published transcript!
        $this->actingAs($f['sFail']['user'])->getJson('/api/student/transcript')->assertOk();

        // Finance Officer records a real completed payment settling the invoice
        $this->actingAs($f['finance'])->postJson('/api/finance/payments', [
            'student_profile_id' => $f['sFail']['profile']->id,
            'invoice_id' => $invoiceId,
            'amount' => 1500.00,
            'payment_method' => 'bank_transfer',
            'reference_number' => 'BNK-S86-SUPP-001',
            'payment_date' => '2026-07-16',
        ])->assertCreated();

        $this->assertSame('paid', Invoice::findOrFail($invoiceId)->canonicalStatus()->value);

        // Now publication succeeds!
        $pubRes = $this->actingAs($f['admin'])
            ->postJson("/api/supplementary-exams/{$attempt['id']}/publish-revision")
            ->assertOk();

        $this->assertSame('published', $pubRes->json('data.revision_status'));
        $this->assertSame('paid', $pubRes->json('data.finance.payment_status'));
        $this->assertTrue($pubRes->json('data.finance.is_cleared'));
    }
}
