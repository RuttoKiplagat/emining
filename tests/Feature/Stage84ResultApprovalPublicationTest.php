<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\EnrollmentStatus;
use App\Enums\ExamMarkStatus;
use App\Enums\ExamPaperStatus;
use App\Enums\ExamPeriodStatus;
use App\Enums\ExamType;
use App\Enums\ResultApprovalStatus;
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
use App\Models\GradingScheme;
use App\Models\Program;
use App\Models\Role;
use App\Models\Room;
use App\Models\Semester;
use App\Models\StudentEnrollment;
use App\Models\StudentProfile;
use App\Models\StudentUnitResult;
use App\Models\TeacherAssignment;
use App\Models\TeacherProfile;
use App\Models\Unit;
use App\Models\UnitRegistration;
use App\Models\UnitRegistrationItem;
use App\Models\User;
use Database\Seeders\GradingSchemeSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Stage84ResultApprovalPublicationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
        $this->seed(GradingSchemeSeeder::class);
    }

    protected function createRoleUser(string $roleSlug, string $username): User
    {
        $user = User::factory()->create([
            'username' => $username,
            'email' => strtolower($username).'@stage84.test',
            'password' => Hash::make('Password@123'),
            'is_active' => true,
        ]);
        $role = Role::where('slug', $roleSlug)->firstOrFail();
        $user->roles()->attach($role->id);

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    protected function createStage84Fixture(bool $completeStudent5 = true): array
    {
        $superAdmin = $this->createRoleUser('super_admin', 'S84_SUPER');
        $admin = $this->createRoleUser('admin', 'S84_ADMIN');
        $registrar = $this->createRoleUser('registrar', 'S84_REGISTRAR');
        $finance = $this->createRoleUser('finance_officer', 'S84_FINANCE');
        $admissions = $this->createRoleUser('admissions_officer', 'S84_ADMISSIONS');

        $dept = Department::factory()->create(['code' => 'S84-DEPT', 'name' => 'School of Engineering', 'is_active' => true]);
        $ay = AcademicYear::factory()->create([
            'code' => 'S84-2026',
            'name' => '2026/2027',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
            'is_current' => true,
        ]);
        $sem = Semester::factory()->create([
            'academic_year_id' => $ay->id,
            'code' => 'S84-SEM1',
            'name' => 'Semester 1',
            'start_date' => '2026-01-05',
            'end_date' => '2026-05-30',
            'is_active' => true,
            'is_current' => true,
        ]);

        $programA = Program::factory()->create(['department_id' => $dept->id, 'code' => 'S84-PA', 'name' => 'Diploma in Electrical', 'is_active' => true]);
        $programB = Program::factory()->create(['department_id' => $dept->id, 'code' => 'S84-PB', 'name' => 'Diploma in Mechanical', 'is_active' => true]);

        $unit1 = Unit::factory()->create(['department_id' => $dept->id, 'code' => 'S84-ENG101', 'name' => 'Circuit Theory', 'credit_hours' => 3, 'is_active' => true]);
        $unit2 = Unit::factory()->create(['department_id' => $dept->id, 'code' => 'S84-ENG102', 'name' => 'Thermodynamics', 'credit_hours' => 3, 'is_active' => true]);

        $programA->units()->attach($unit1->id, ['academic_year_level' => 1, 'semester_number' => 1, 'is_core' => true]);
        $programA->units()->attach($unit2->id, ['academic_year_level' => 1, 'semester_number' => 1, 'is_core' => true]);
        $programB->units()->attach($unit2->id, ['academic_year_level' => 1, 'semester_number' => 1, 'is_core' => true]);

        $classA = ClassGroup::factory()->create([
            'code' => 'S84-CLSA',
            'name' => 'Cohort Alpha',
            'program_id' => $programA->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'is_active' => true,
        ]);
        $classB = ClassGroup::factory()->create([
            'code' => 'S84-CLSB',
            'name' => 'Cohort Beta',
            'program_id' => $programB->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'is_active' => true,
        ]);

        Room::create(['name' => 'Hall S84', 'capacity' => 80, 'type' => 'exam_hall', 'is_active' => true]);

        $teacherUserA = $this->createRoleUser('teacher', 'S84_TEACHER_A');
        $teacherA = TeacherProfile::factory()->create([
            'user_id' => $teacherUserA->id,
            'employee_number' => 'EMP-S84-01',
            'first_name' => 'Grace',
            'last_name' => 'Muthoni',
            'status' => 'active',
        ]);
        $assignA = TeacherAssignment::create([
            'teacher_profile_id' => $teacherA->id,
            'unit_id' => $unit1->id,
            'class_group_id' => $classA->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'status' => TeacherAssignmentStatus::ACTIVE->value,
        ]);

        $teacherUserB = $this->createRoleUser('teacher', 'S84_TEACHER_B');
        $teacherB = TeacherProfile::factory()->create([
            'user_id' => $teacherUserB->id,
            'employee_number' => 'EMP-S84-02',
            'first_name' => 'Mark',
            'last_name' => 'Ochieng',
            'status' => 'active',
        ]);
        $assignB = TeacherAssignment::create([
            'teacher_profile_id' => $teacherB->id,
            'unit_id' => $unit2->id,
            'class_group_id' => $classB->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'status' => TeacherAssignmentStatus::ACTIVE->value,
        ]);

        $makeStudent = function (string $username, string $adm, string $first, string $last, Program $prog, ClassGroup $cls, Unit $regUnit) use ($ay, $sem): array {
            $u = $this->createRoleUser('student', $username);
            $sp = StudentProfile::factory()->create([
                'user_id' => $u->id,
                'admission_number' => $adm,
                'first_name' => $first,
                'last_name' => $last,
                'program_id' => $prog->id,
                'status' => StudentStatus::ACTIVE->value,
            ]);
            $cls->students()->attach($sp->id, ['status' => 'active']);
            StudentEnrollment::create([
                'student_profile_id' => $sp->id,
                'program_id' => $prog->id,
                'class_group_id' => $cls->id,
                'academic_year_id' => $ay->id,
                'semester_id' => $sem->id,
                'status' => EnrollmentStatus::ACTIVE->value,
                'enrollment_date' => '2026-01-10',
            ]);
            $reg = UnitRegistration::create([
                'student_profile_id' => $sp->id,
                'academic_year_id' => $ay->id,
                'semester_id' => $sem->id,
                'status' => 'approved',
            ]);
            UnitRegistrationItem::create(['unit_registration_id' => $reg->id, 'unit_id' => $regUnit->id, 'status' => 'enrolled']);

            return [$u, $sp];
        };

        [$studentUser1, $student1] = $makeStudent('S84_STU_1', 'ADM-S84-001', 'Alice', 'Kamau', $programA, $classA, $unit1);
        [$studentUser2, $student2] = $makeStudent('S84_STU_2', 'ADM-S84-002', 'Brian', 'Kiptoo', $programA, $classA, $unit1);
        [$studentUser3, $student3] = $makeStudent('S84_STU_3', 'ADM-S84-003', 'Carol', 'Wambui', $programA, $classA, $unit1);
        [$studentUser4, $student4] = $makeStudent('S84_STU_4', 'ADM-S84-004', 'David', 'Mwangi', $programA, $classA, $unit1);
        [$studentUser5, $student5] = $makeStudent('S84_STU_5', 'ADM-S84-005', 'Esther', 'Achieng', $programA, $classA, $unit1);
        [$studentUserB, $studentB] = $makeStudent('S84_STU_B', 'ADM-S84-901', 'Zack', 'Kilonzo', $programB, $classB, $unit2);

        $type = AssessmentType::firstOrCreate(
            ['code' => 'CAT_S84'],
            ['name' => 'CAT Assessment S84', 'default_weight' => 30, 'is_active' => true]
        );

        $cat = Assessment::create([
            'teacher_assignment_id' => $assignA->id,
            'assessment_type_id' => $type->id,
            'title' => 'S84 CAT 1',
            'max_score' => 30,
            'weight' => 30,
            'status' => 'locked',
        ]);

        AssessmentScore::create(['assessment_id' => $cat->id, 'student_profile_id' => $student1->id, 'score' => 25]);
        AssessmentScore::create(['assessment_id' => $cat->id, 'student_profile_id' => $student2->id, 'score' => 28]);
        AssessmentScore::create(['assessment_id' => $cat->id, 'student_profile_id' => $student3->id, 'score' => 26]);
        AssessmentScore::create(['assessment_id' => $cat->id, 'student_profile_id' => $student4->id, 'score' => 27]);
        if ($completeStudent5) {
            AssessmentScore::create(['assessment_id' => $cat->id, 'student_profile_id' => $student5->id, 'score' => 22]);
        }

        $period = ExamPeriod::create([
            'code' => 'EXMP-S84-2026',
            'name' => 'Stage 8.4 Exam Period',
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'start_date' => '2026-04-15',
            'end_date' => '2026-05-10',
            'status' => ExamPeriodStatus::ACTIVE->value,
            'created_by' => $registrar->id,
            'updated_by' => $registrar->id,
        ]);

        $paper1 = ExamPaper::create([
            'reference_number' => 'EXM-S84-0001',
            'title' => 'Circuit Theory End of Semester',
            'exam_period_id' => $period->id,
            'program_id' => $programA->id,
            'unit_id' => $unit1->id,
            'class_group_id' => $classA->id,
            'exam_type' => ExamType::END_OF_SEMESTER->value,
            'exam_date' => '2026-04-20',
            'max_score' => 70,
            'weight' => 70,
            'status' => ExamPaperStatus::LOCKED->value,
            'created_by' => $registrar->id,
        ]);

        // Student 1: 25 + 50 = 75 (A, Pass)
        // Student 2: 28 + 20 = 48 (F <40% exam hurdle, Fail)
        // Student 3: 26 + Absent (INC, absent)
        // Student 4: 27 + 55 irregularity (WH, withheld)
        // Student 5: 22 + 45 = 67 (B, Pass) OR incomplete when $completeStudent5=false
        ExamMark::create(['exam_paper_id' => $paper1->id, 'student_profile_id' => $student1->id, 'score' => 50, 'max_score' => 70, 'entry_status' => ExamMarkStatus::LOCKED->value]);
        ExamMark::create(['exam_paper_id' => $paper1->id, 'student_profile_id' => $student2->id, 'score' => 20, 'max_score' => 70, 'entry_status' => ExamMarkStatus::LOCKED->value]);
        ExamMark::create(['exam_paper_id' => $paper1->id, 'student_profile_id' => $student3->id, 'score' => null, 'max_score' => 70, 'is_absent' => true, 'entry_status' => ExamMarkStatus::LOCKED->value]);
        ExamMark::create(['exam_paper_id' => $paper1->id, 'student_profile_id' => $student4->id, 'score' => 55, 'max_score' => 70, 'irregularity_reported' => true, 'entry_status' => ExamMarkStatus::LOCKED->value]);
        ExamMark::create(['exam_paper_id' => $paper1->id, 'student_profile_id' => $student5->id, 'score' => 45, 'max_score' => 70, 'entry_status' => ExamMarkStatus::LOCKED->value]);

        // Separate cohort B unit 2 sitting cleanly locked for teacher isolation & independent cohort publication checks
        $catB = Assessment::create([
            'teacher_assignment_id' => $assignB->id,
            'assessment_type_id' => $type->id,
            'title' => 'S84 CAT B',
            'max_score' => 30,
            'weight' => 30,
            'status' => 'locked',
        ]);
        AssessmentScore::create(['assessment_id' => $catB->id, 'student_profile_id' => $studentB->id, 'score' => 24]);

        $paper2 = ExamPaper::create([
            'reference_number' => 'EXM-S84-0002',
            'title' => 'Thermodynamics End of Semester',
            'exam_period_id' => $period->id,
            'program_id' => $programB->id,
            'unit_id' => $unit2->id,
            'class_group_id' => $classB->id,
            'exam_type' => ExamType::END_OF_SEMESTER->value,
            'exam_date' => '2026-04-22',
            'max_score' => 70,
            'weight' => 70,
            'status' => ExamPaperStatus::LOCKED->value,
            'created_by' => $registrar->id,
        ]);
        ExamMark::create(['exam_paper_id' => $paper2->id, 'student_profile_id' => $studentB->id, 'score' => 56, 'max_score' => 70, 'entry_status' => ExamMarkStatus::LOCKED->value]);

        return compact(
            'superAdmin', 'admin', 'registrar', 'finance', 'admissions',
            'dept', 'ay', 'sem', 'programA', 'programB', 'unit1', 'unit2',
            'classA', 'classB', 'teacherUserA', 'teacherA', 'teacherUserB', 'teacherB',
            'assignA', 'assignB', 'cat', 'catB', 'period', 'paper1', 'paper2',
            'studentUser1', 'student1', 'studentUser2', 'student2',
            'studentUser3', 'student3', 'studentUser4', 'student4',
            'studentUser5', 'student5', 'studentUserB', 'studentB'
        );
    }

    public function test_review_summary_and_approval_block_incomplete_and_unlocked_components(): void
    {
        $fx = $this->createStage84Fixture(completeStudent5: false);

        // Calculate draft results (student5 becomes incomplete)
        $calcResp = $this->actingAs($fx['registrar'])
            ->postJson('/api/results/calculate-batch', [
                'semester_id' => $fx['sem']->id,
                'unit_id' => $fx['unit1']->id,
                'class_group_id' => $fx['classA']->id,
            ])
            ->assertOk();

        $batchRef = $calcResp->json('data.batch_ref');
        $this->assertNotEmpty($batchRef);

        // Review summary detects incomplete record and disables approval/publication
        $sumResp = $this->actingAs($fx['registrar'])
            ->getJson('/api/results/review-summary?semester_id='.$fx['sem']->id.'&unit_id='.$fx['unit1']->id)
            ->assertOk()
            ->json('data');

        $this->assertSame(5, $sumResp['total_count']);
        $this->assertSame(1, $sumResp['outcome_breakdown']['incomplete']);
        $this->assertSame(1, $sumResp['outcome_breakdown']['withheld']);
        $this->assertFalse($sumResp['can_approve']);
        $this->assertFalse($sumResp['can_publish']);

        // Approval MUST fail while incomplete row exists (422)
        $this->actingAs($fx['registrar'])
            ->postJson('/api/results/approve', [
                'semester_id' => $fx['sem']->id,
                'unit_id' => $fx['unit1']->id,
                'processing_batch_ref' => $batchRef,
            ])
            ->assertStatus(422);

        // Supply student5 CAT mark and recalculate cleanly
        AssessmentScore::create(['assessment_id' => $fx['cat']->id, 'student_profile_id' => $fx['student5']->id, 'score' => 22]);
        $this->actingAs($fx['registrar'])
            ->postJson('/api/results/calculate-batch', [
                'semester_id' => $fx['sem']->id,
                'unit_id' => $fx['unit1']->id,
                'class_group_id' => $fx['classA']->id,
            ])
            ->assertOk();

        // Unlocked assessment blocks approval (422)
        $fx['cat']->update(['status' => 'published']);
        $this->actingAs($fx['registrar'])
            ->postJson('/api/results/approve', [
                'semester_id' => $fx['sem']->id,
                'unit_id' => $fx['unit1']->id,
            ])
            ->assertStatus(422);
        $fx['cat']->update(['status' => 'locked']);

        // Unlocked exam paper/mark blocks approval (422)
        $fx['paper1']->update(['status' => ExamPaperStatus::MARKS_ENTRY->value]);
        $this->actingAs($fx['registrar'])
            ->postJson('/api/results/approve', [
                'semester_id' => $fx['sem']->id,
                'unit_id' => $fx['unit1']->id,
            ])
            ->assertStatus(422);
        $fx['paper1']->update(['status' => ExamPaperStatus::LOCKED->value]);

        // Now complete and locked -> approve succeeds!
        $this->actingAs($fx['registrar'])
            ->postJson('/api/results/approve', [
                'semester_id' => $fx['sem']->id,
                'unit_id' => $fx['unit1']->id,
                'notes' => 'Academic Board Sitting May 2026 verified',
            ])
            ->assertOk()
            ->assertJsonPath('data.approved_count', 5)
            ->assertJsonPath('data.withheld_count', 1);

        $this->assertDatabaseHas('student_unit_results', [
            'student_profile_id' => $fx['student1']->id,
            'unit_id' => $fx['unit1']->id,
            'approval_status' => ResultApprovalStatus::APPROVED->value,
            'approved_by' => $fx['registrar']->id,
            'is_published' => false,
        ]);

        $this->assertTrue(AuditLog::where('action', 'results_approved')->exists());

        // CRITICAL: Approved but unpublished results MUST remain hidden from students!
        $stuApi = $this->actingAs($fx['studentUser1'])->getJson('/api/student/my-results')->assertOk();
        $this->assertCount(0, $stuApi->json('results'));

        $stuPortal = $this->actingAs($fx['studentUser1'])->getJson('/api/student/academic-records')->assertOk();
        $this->assertCount(0, $stuPortal->json('data.results'));
        $this->assertCount(0, $stuPortal->json('data.semester_summaries'));
    }

    public function test_rejection_and_automatic_invalidation_preserve_published_historical_integrity(): void
    {
        $fx = $this->createStage84Fixture(completeStudent5: true);

        // Calculate & approve unit 1
        $this->actingAs($fx['registrar'])->postJson('/api/results/calculate-batch', [
            'semester_id' => $fx['sem']->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classA']->id,
        ])->assertOk();

        $this->actingAs($fx['registrar'])->postJson('/api/results/approve', [
            'semester_id' => $fx['sem']->id,
            'unit_id' => $fx['unit1']->id,
        ])->assertOk();

        // Short rejection reason fails 422
        $this->actingAs($fx['registrar'])->postJson('/api/results/reject', [
            'semester_id' => $fx['sem']->id,
            'unit_id' => $fx['unit1']->id,
            'reason' => 'no',
        ])->assertStatus(422);

        // Reject cleanly with mandatory justification
        $this->actingAs($fx['registrar'])->postJson('/api/results/reject', [
            'semester_id' => $fx['sem']->id,
            'unit_id' => $fx['unit1']->id,
            'reason' => 'Verify practical coursework moderation sheet before senate signoff.',
        ])->assertOk()->assertJsonPath('data.rejected_count', 5);

        $this->assertDatabaseHas('student_unit_results', [
            'student_profile_id' => $fx['student1']->id,
            'approval_status' => ResultApprovalStatus::REJECTED->value,
            'rejected_by' => $fx['registrar']->id,
            'approved_by' => null,
            'is_published' => false,
        ]);
        $this->assertTrue(AuditLog::where('action', 'results_rejected')->exists());

        // Re-approve cleanly
        $this->actingAs($fx['registrar'])->postJson('/api/results/approve', [
            'semester_id' => $fx['sem']->id,
            'unit_id' => $fx['unit1']->id,
        ])->assertOk();

        // A. Reopening exam marks automatically invalidates unpublished approval cleanly
        $this->actingAs($fx['admin'])->postJson("/api/exam-papers/{$fx['paper1']->id}/marks/reopen", [
            'reason' => 'Clerical script recount for Q3.',
        ])->assertOk();

        $this->assertDatabaseHas('student_unit_results', [
            'student_profile_id' => $fx['student1']->id,
            'approval_status' => ResultApprovalStatus::DRAFT->value,
            'approved_by' => null,
            'is_published' => false,
        ]);
        $this->assertTrue(AuditLog::where('action', 'results_approval_invalidated')->exists());

        // Re-lock paper1 marks properly via API lock endpoint & verify approve succeeds again
        $fx['paper1']->refresh();
        $this->actingAs($fx['admin'])->putJson("/api/exam-papers/{$fx['paper1']->id}/marks", [
            'mode' => 'submitted',
            'marks' => [
                ['student_profile_id' => $fx['student1']->id, 'score' => 50, 'is_absent' => false],
                ['student_profile_id' => $fx['student2']->id, 'score' => 20, 'is_absent' => false],
                ['student_profile_id' => $fx['student3']->id, 'score' => null, 'is_absent' => true],
                ['student_profile_id' => $fx['student4']->id, 'score' => 55, 'is_absent' => false, 'irregularity_reported' => true],
                ['student_profile_id' => $fx['student5']->id, 'score' => 45, 'is_absent' => false],
            ],
        ])->assertOk();
        $this->actingAs($fx['registrar'])->postJson("/api/exam-papers/{$fx['paper1']->id}/marks/lock")->assertOk();

        $this->actingAs($fx['registrar'])->postJson('/api/results/approve', [
            'semester_id' => $fx['sem']->id,
            'unit_id' => $fx['unit1']->id,
        ])->assertOk();

        // C. Unlocking coursework assessment & submitting scores automatically invalidates unpublished approval too!
        $fx['cat']->update(['status' => 'published']);
        $this->actingAs($fx['teacherUserA'])->putJson("/api/assessments/{$fx['cat']->id}/scores", [
            'scores' => [
                ['student_profile_id' => $fx['student1']->id, 'score' => 26],
            ],
        ])->assertOk();

        $this->assertDatabaseHas('student_unit_results', [
            'student_profile_id' => $fx['student1']->id,
            'unit_id' => $fx['unit1']->id,
            'approval_status' => ResultApprovalStatus::DRAFT->value,
            'approved_by' => null,
        ]);

        // Re-lock CAT and re-approve Unit 1
        $fx['cat']->update(['status' => 'locked']);
        $this->actingAs($fx['registrar'])->postJson('/api/results/calculate-batch', [
            'semester_id' => $fx['sem']->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classA']->id,
        ])->assertOk();
        $this->actingAs($fx['registrar'])->postJson('/api/results/approve', [
            'semester_id' => $fx['sem']->id,
            'unit_id' => $fx['unit1']->id,
        ])->assertOk();

        // Also calculate, approve & PUBLISH Unit 2 / Cohort B to confirm published historical records remain IMMUTABLE
        $this->actingAs($fx['registrar'])->postJson('/api/results/calculate-batch', [
            'semester_id' => $fx['sem']->id,
            'unit_id' => $fx['unit2']->id,
            'class_group_id' => $fx['classB']->id,
        ])->assertOk();
        $this->actingAs($fx['registrar'])->postJson('/api/results/approve', [
            'semester_id' => $fx['sem']->id,
            'unit_id' => $fx['unit2']->id,
        ])->assertOk();
        $this->actingAs($fx['registrar'])->postJson('/api/results/publish', [
            'semester_id' => $fx['sem']->id,
            'unit_id' => $fx['unit2']->id,
        ])->assertOk();

        // B. Updating the default GradingScheme invalidates Unit 1 unpublished approval, WITHOUT touching Unit 2 published history!
        $scheme = GradingScheme::where('is_default', true)->whereNull('program_id')->with('rules')->firstOrFail();
        $rulesPayload = $scheme->rules->map(fn ($r) => [
            'min_score' => (float) $r->min_score,
            'max_score' => (float) $r->max_score,
            'grade' => $r->grade,
            'grade_point' => (float) $r->grade_point,
            'classification' => $r->classification,
            'is_passing' => (bool) $r->is_passing,
        ])->values()->all();

        $this->actingAs($fx['admin'])->putJson("/api/grading-schemes/{$scheme->id}/save", [
            'name' => $scheme->name,
            'is_default' => true,
            'min_exam_pass_percentage' => 40,
            'rounding_decimals' => 2,
            'is_active' => true,
            'rules' => $rulesPayload,
        ])->assertOk();

        // Unit 1 (unpublished) reverted to draft approval
        $this->assertDatabaseHas('student_unit_results', [
            'student_profile_id' => $fx['student1']->id,
            'unit_id' => $fx['unit1']->id,
            'approval_status' => ResultApprovalStatus::DRAFT->value,
            'is_published' => false,
        ]);

        // Unit 2 (published historical record) stayed intact!
        $this->assertDatabaseHas('student_unit_results', [
            'student_profile_id' => $fx['studentB']->id,
            'unit_id' => $fx['unit2']->id,
            'approval_status' => ResultApprovalStatus::APPROVED->value,
            'is_published' => true,
            'total_score' => '80.00',
        ]);

        // Casual batch recalculation CANNOT silently mutate published unit2 even for override admin!
        $this->actingAs($fx['admin'])->postJson('/api/results/calculate-batch', [
            'semester_id' => $fx['sem']->id,
            'unit_id' => $fx['unit2']->id,
            'class_group_id' => $fx['classB']->id,
        ])->assertStatus(422);
    }

    public function test_publication_workflow_withheld_holding_duplicate_prevention_notifications_and_partial_gpa_isolation(): void
    {
        $fx = $this->createStage84Fixture(completeStudent5: true);

        $this->actingAs($fx['registrar'])->postJson('/api/results/calculate-batch', [
            'semester_id' => $fx['sem']->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classA']->id,
        ])->assertOk();

        // Unapproved draft CANNOT be published (422)
        $this->actingAs($fx['registrar'])->postJson('/api/results/publish', [
            'semester_id' => $fx['sem']->id,
            'unit_id' => $fx['unit1']->id,
        ])->assertStatus(422);

        // Approve Cohort A unit 1
        $this->actingAs($fx['registrar'])->postJson('/api/results/approve', [
            'semester_id' => $fx['sem']->id,
            'unit_id' => $fx['unit1']->id,
        ])->assertOk();

        // Add an UNPUBLISHED failed Unit 2 draft directly for Student 1 in the SAME semester to verify zero partial GPA inference leak
        StudentUnitResult::create([
            'student_profile_id' => $fx['student1']->id,
            'unit_id' => $fx['unit2']->id,
            'semester_id' => $fx['sem']->id,
            'coursework_score' => 10,
            'exam_score' => 15,
            'total_score' => 25,
            'grade' => 'F',
            'grade_point' => 0.00,
            'credit_hours' => 3.00,
            'credit_points' => 0.00,
            'result_status' => 'fail',
            'approval_status' => ResultApprovalStatus::DRAFT->value,
            'is_published' => false,
        ]);

        // Publish ONLY Unit 1 (Student 4 withheld row MUST stay held back)
        $pubResp = $this->actingAs($fx['registrar'])->postJson('/api/results/publish', [
            'semester_id' => $fx['sem']->id,
            'unit_id' => $fx['unit1']->id,
        ])->assertOk();

        $pubResp->assertJsonPath('data.published_count', 4)
            ->assertJsonPath('data.withheld_skipped_count', 1)
            ->assertJsonPath('data.notified_students', 4);

        // Clean rows published, irregularity row stayed unpublished!
        $this->assertDatabaseHas('student_unit_results', [
            'student_profile_id' => $fx['student1']->id,
            'unit_id' => $fx['unit1']->id,
            'is_published' => true,
            'published_by' => $fx['registrar']->id,
        ]);
        $this->assertDatabaseHas('student_unit_results', [
            'student_profile_id' => $fx['student4']->id,
            'unit_id' => $fx['unit1']->id,
            'result_status' => 'withheld',
            'is_published' => false,
        ]);

        // Notifications sent to published students, NOT to withheld student4
        $this->assertSame(1, $fx['studentUser1']->fresh()->notifications()->count());
        $this->assertSame(0, $fx['studentUser4']->fresh()->notifications()->count());

        // Duplicate publication strictly blocked (422)
        $this->actingAs($fx['registrar'])->postJson('/api/results/publish', [
            'semester_id' => $fx['sem']->id,
            'unit_id' => $fx['unit1']->id,
        ])->assertStatus(422);

        // Student 1 sees Unit 1 ONLY; semester GPA masked to 4.00 (NOT leaked 2.00 from unpublished Unit 2!)
        $stu1Api = $this->actingAs($fx['studentUser1'])->getJson('/api/student/my-results')->assertOk();
        $this->assertCount(1, $stu1Api->json('results'));
        $this->assertEquals(4.0, (float) $stu1Api->json('summaries.0.semester_gpa'));
        $this->assertEquals(3.0, (float) $stu1Api->json('summaries.0.credits_attempted'));

        $stu1Portal = $this->actingAs($fx['studentUser1'])->getJson('/api/student/academic-records')->assertOk();
        $this->assertCount(1, $stu1Portal->json('data.results'));
        $this->assertEquals(4.0, (float) $stu1Portal->json('data.summary.latest_semester_gpa'));

        // Student 4 (withheld) still sees ZERO results!
        $stu4Portal = $this->actingAs($fx['studentUser4'])->getJson('/api/student/academic-records')->assertOk();
        $this->assertCount(0, $stu4Portal->json('data.results'));

        // Audit trail logged cleanly
        $this->assertTrue(AuditLog::where('action', 'results_published')->exists());
    }

    public function test_safe_withdrawal_rollback_teacher_scoping_and_strict_rbac(): void
    {
        $fx = $this->createStage84Fixture(completeStudent5: true);

        $this->actingAs($fx['registrar'])->postJson('/api/results/calculate-batch', [
            'semester_id' => $fx['sem']->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classA']->id,
        ])->assertOk();

        // Strict RBAC blocks on governance endpoints
        foreach ([$fx['studentUser1'], $fx['teacherUserA'], $fx['finance'], $fx['admissions']] as $unauthorized) {
            $this->actingAs($unauthorized)->getJson('/api/results/review-summary?semester_id='.$fx['sem']->id)->assertStatus(403);
            $this->actingAs($unauthorized)->postJson('/api/results/approve', ['semester_id' => $fx['sem']->id])->assertStatus(403);
            $this->actingAs($unauthorized)->postJson('/api/results/reject', ['semester_id' => $fx['sem']->id, 'reason' => 'Test reason'])->assertStatus(403);
            $this->actingAs($unauthorized)->postJson('/api/results/publish', ['semester_id' => $fx['sem']->id])->assertStatus(403);
            $this->actingAs($unauthorized)->postJson('/api/results/withdraw', ['semester_id' => $fx['sem']->id, 'reason' => 'Test reason'])->assertStatus(403);
        }

        // Approve & publish Unit 1 (and Unit 2 for Cohort B)
        $this->actingAs($fx['registrar'])->postJson('/api/results/approve', ['semester_id' => $fx['sem']->id, 'unit_id' => $fx['unit1']->id])->assertOk();
        $this->actingAs($fx['registrar'])->postJson('/api/results/publish', ['semester_id' => $fx['sem']->id, 'unit_id' => $fx['unit1']->id])->assertOk();

        $this->actingAs($fx['registrar'])->postJson('/api/results/calculate-batch', [
            'semester_id' => $fx['sem']->id,
            'unit_id' => $fx['unit2']->id,
            'class_group_id' => $fx['classB']->id,
        ])->assertOk();
        $this->actingAs($fx['registrar'])->postJson('/api/results/approve', ['semester_id' => $fx['sem']->id, 'unit_id' => $fx['unit2']->id])->assertOk();
        $this->actingAs($fx['registrar'])->postJson('/api/results/publish', ['semester_id' => $fx['sem']->id, 'unit_id' => $fx['unit2']->id])->assertOk();

        // Teacher A portal sees ONLY assigned Cohort A Unit 1 published rows (zero Student 4 withheld, zero Student B, zero email/phone PII)
        $teacherPortal = $this->actingAs($fx['teacherUserA'])->getJson('/api/teacher/academic-records')->assertOk();
        $publishedRows = $teacherPortal->json('data.published_results');
        $this->assertCount(4, $publishedRows);
        foreach ($publishedRows as $row) {
            $this->assertSame('S84-ENG101', $row['unit_code']);
            $this->assertArrayNotHasKey('email', $row);
            $this->assertArrayNotHasKey('phone', $row);
            $this->assertArrayNotHasKey('national_id', $row);
        }

        // Registrar LACKS results.override_lock -> CANNOT withdraw published results (403)
        $this->actingAs($fx['registrar'])->postJson('/api/results/withdraw', [
            'semester_id' => $fx['sem']->id,
            'unit_id' => $fx['unit1']->id,
            'reason' => 'Correction needed.',
        ])->assertStatus(403);

        // Admin WITH results.override_lock requires valid reason >= 5 chars (422 if missing)
        $this->actingAs($fx['admin'])->postJson('/api/results/withdraw', [
            'semester_id' => $fx['sem']->id,
            'unit_id' => $fx['unit1']->id,
            'reason' => 'bad',
        ])->assertStatus(422);

        // Admin executes controlled withdrawal cleanly -> reverts published rows back to draft and hides from Student Portal
        $this->actingAs($fx['admin'])->postJson('/api/results/withdraw', [
            'semester_id' => $fx['sem']->id,
            'unit_id' => $fx['unit1']->id,
            'reason' => 'Academic Senate approved script remarking for Q4.',
        ])->assertOk()->assertJsonPath('data.withdrawn_count', 4);

        $this->assertDatabaseHas('student_unit_results', [
            'student_profile_id' => $fx['student1']->id,
            'unit_id' => $fx['unit1']->id,
            'is_published' => false,
            'approval_status' => ResultApprovalStatus::DRAFT->value,
            'withdrawn_by' => $fx['admin']->id,
        ]);
        $this->assertTrue(AuditLog::where('action', 'results_withdrawn')->exists());

        // Immediately hidden from Student 1 again
        $stu1After = $this->actingAs($fx['studentUser1'])->getJson('/api/student/my-results')->assertOk();
        $this->assertCount(0, $stu1After->json('results'));

        // Student cannot bypass portal via cross-student ID query param or direct results lookup
        $this->actingAs($fx['studentUser1'])->getJson('/api/results?student_profile_id='.$fx['studentB']->id)->assertStatus(403);

        // Transactional rollback guard: if any row in scope is unapproved draft alongside approved rows, batch publish rolls back atomically
        $this->actingAs($fx['registrar'])->postJson('/api/results/approve', ['semester_id' => $fx['sem']->id, 'unit_id' => $fx['unit1']->id])->assertOk();
        StudentUnitResult::where('student_profile_id', $fx['student2']->id)->where('unit_id', $fx['unit1']->id)->update(['approval_status' => ResultApprovalStatus::DRAFT->value]);
        $this->actingAs($fx['registrar'])->postJson('/api/results/publish', ['semester_id' => $fx['sem']->id, 'unit_id' => $fx['unit1']->id])->assertStatus(422);
        $this->assertSame(0, StudentUnitResult::where('unit_id', $fx['unit1']->id)->where('is_published', true)->count());
    }
}
