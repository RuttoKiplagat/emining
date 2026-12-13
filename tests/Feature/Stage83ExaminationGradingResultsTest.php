<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\EnrollmentStatus;
use App\Enums\ExamMarkStatus;
use App\Enums\ExamPaperStatus;
use App\Enums\ExamPeriodStatus;
use App\Enums\ExamType;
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
use App\Services\ResultConsolidationService;
use Database\Seeders\GradingSchemeSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Stage83ExaminationGradingResultsTest extends TestCase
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
            'email' => strtolower($username).'@stage83.test',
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
    protected function createGradingFixture(): array
    {
        $superAdmin = $this->createRoleUser('super_admin', 'S83_SUPER');
        $admin = $this->createRoleUser('admin', 'S83_ADMIN');
        $registrar = $this->createRoleUser('registrar', 'S83_REGISTRAR');
        $finance = $this->createRoleUser('finance_officer', 'S83_FINANCE');
        $admissions = $this->createRoleUser('admissions_officer', 'S83_ADMISSIONS');

        $dept = Department::factory()->create(['code' => 'S83-DEPT', 'name' => 'School of Applied Tech', 'is_active' => true]);
        $ay = AcademicYear::factory()->create([
            'code' => 'S83-2026',
            'name' => '2026/2027',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
            'is_current' => true,
        ]);
        $sem = Semester::factory()->create([
            'academic_year_id' => $ay->id,
            'code' => 'S83-SEM1',
            'name' => 'Semester 1',
            'start_date' => '2026-01-05',
            'end_date' => '2026-05-30',
            'is_active' => true,
            'is_current' => true,
        ]);

        $programA = Program::factory()->create(['department_id' => $dept->id, 'code' => 'S83-PA', 'name' => 'Diploma in Software', 'is_active' => true]);
        $programB = Program::factory()->create(['department_id' => $dept->id, 'code' => 'S83-PB', 'name' => 'Certificate in Cloud', 'is_active' => true]);

        $unit1 = Unit::factory()->create(['department_id' => $dept->id, 'code' => 'S83-CSC101', 'name' => 'Data Structures', 'credit_hours' => 3, 'is_active' => true]);
        $unit2 = Unit::factory()->create(['department_id' => $dept->id, 'code' => 'S83-CLD101', 'name' => 'Cloud Infra', 'credit_hours' => 4, 'is_active' => true]);

        $programA->units()->attach($unit1->id, ['academic_year_level' => 1, 'semester_number' => 1, 'is_core' => true]);
        $programB->units()->attach($unit2->id, ['academic_year_level' => 1, 'semester_number' => 1, 'is_core' => true]);

        $classA = ClassGroup::factory()->create([
            'code' => 'S83-CLSA',
            'name' => 'Cohort A',
            'program_id' => $programA->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'is_active' => true,
        ]);
        $classB = ClassGroup::factory()->create([
            'code' => 'S83-CLSB',
            'name' => 'Cohort B',
            'program_id' => $programB->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'is_active' => true,
        ]);

        $room = Room::create(['name' => 'Main Exam Hall S83', 'capacity' => 80, 'type' => 'exam_hall', 'is_active' => true]);

        $teacherUserA = $this->createRoleUser('teacher', 'S83_TEACHER_A');
        $teacherA = TeacherProfile::factory()->create([
            'user_id' => $teacherUserA->id,
            'employee_number' => 'EMP-S83-01',
            'first_name' => 'Hannah',
            'last_name' => 'Wanjiku',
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

        $teacherUserB = $this->createRoleUser('teacher', 'S83_TEACHER_B');
        $teacherB = TeacherProfile::factory()->create([
            'user_id' => $teacherUserB->id,
            'employee_number' => 'EMP-S83-02',
            'first_name' => 'Peter',
            'last_name' => 'Mutua',
            'status' => 'active',
        ]);
        TeacherAssignment::create([
            'teacher_profile_id' => $teacherB->id,
            'unit_id' => $unit2->id,
            'class_group_id' => $classB->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'status' => TeacherAssignmentStatus::ACTIVE->value,
        ]);

        $makeStudent = function (string $username, string $adm, string $first, string $last) use ($programA, $classA, $ay, $sem, $unit1): array {
            $u = $this->createRoleUser('student', $username);
            $sp = StudentProfile::factory()->create([
                'user_id' => $u->id,
                'admission_number' => $adm,
                'first_name' => $first,
                'last_name' => $last,
                'program_id' => $programA->id,
                'status' => StudentStatus::ACTIVE->value,
            ]);
            $classA->students()->attach($sp->id, ['status' => 'active']);
            StudentEnrollment::create([
                'student_profile_id' => $sp->id,
                'program_id' => $programA->id,
                'class_group_id' => $classA->id,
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
            UnitRegistrationItem::create(['unit_registration_id' => $reg->id, 'unit_id' => $unit1->id, 'status' => 'enrolled']);

            return [$u, $sp];
        };

        [$studentUser1, $student1] = $makeStudent('S83_STU_1', 'ADM-S83-001', 'Alice', 'Kibet');
        [$studentUser2, $student2] = $makeStudent('S83_STU_2', 'ADM-S83-002', 'Brian', 'Ouma');
        [$studentUser3, $student3] = $makeStudent('S83_STU_3', 'ADM-S83-003', 'Carol', 'Moraa');
        [$studentUser4, $student4] = $makeStudent('S83_STU_4', 'ADM-S83-004', 'Dan', 'Njoroge');
        [$studentUser5, $student5] = $makeStudent('S83_STU_5', 'ADM-S83-005', 'Eva', 'Chepkoech');

        $type = AssessmentType::firstOrCreate(
            ['code' => 'CAT_S83'],
            ['name' => 'CAT Assessment', 'default_weight' => 30, 'is_active' => true]
        );

        $cat = Assessment::create([
            'teacher_assignment_id' => $assignA->id,
            'assessment_type_id' => $type->id,
            'title' => 'S83 CAT 1',
            'max_score' => 30,
            'weight' => 30,
            'status' => 'locked',
        ]);

        // Student 1: CAT 25/30 + Exam 50/70 => Total 75.00 => Grade A (4.0) Pass
        // Student 2: CAT 30/30 + Exam 25/70 (35.71% < 40% min exam pass hurdle!) => Total 55.00 => Fail F (0.0)
        // Student 3: CAT 28/30 + Exam Absent => INC (absent)
        // Student 4: CAT 27/30 + Exam Irregularity Reported (55/70) => WH (withheld)
        // Student 5: Missing CAT + Exam 50/70 => INC (incomplete)
        AssessmentScore::create(['assessment_id' => $cat->id, 'student_profile_id' => $student1->id, 'score' => 25]);
        AssessmentScore::create(['assessment_id' => $cat->id, 'student_profile_id' => $student2->id, 'score' => 30]);
        AssessmentScore::create(['assessment_id' => $cat->id, 'student_profile_id' => $student3->id, 'score' => 28]);
        AssessmentScore::create(['assessment_id' => $cat->id, 'student_profile_id' => $student4->id, 'score' => 27]);

        $period = ExamPeriod::create([
            'code' => 'EXMP-S83-2026',
            'name' => 'Stage 8.3 End Semester Exams',
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'start_date' => '2026-04-15',
            'end_date' => '2026-05-10',
            'status' => ExamPeriodStatus::ACTIVE->value,
            'created_by' => $registrar->id,
            'updated_by' => $registrar->id,
        ]);

        $paper = ExamPaper::create([
            'reference_number' => 'EXM-S83-0001',
            'title' => 'Data Structures End of Semester',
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

        ExamMark::create(['exam_paper_id' => $paper->id, 'student_profile_id' => $student1->id, 'score' => 50, 'max_score' => 70, 'entry_status' => ExamMarkStatus::LOCKED->value]);
        ExamMark::create(['exam_paper_id' => $paper->id, 'student_profile_id' => $student2->id, 'score' => 25, 'max_score' => 70, 'entry_status' => ExamMarkStatus::LOCKED->value]);
        ExamMark::create(['exam_paper_id' => $paper->id, 'student_profile_id' => $student3->id, 'score' => null, 'max_score' => 70, 'is_absent' => true, 'entry_status' => ExamMarkStatus::LOCKED->value]);
        ExamMark::create(['exam_paper_id' => $paper->id, 'student_profile_id' => $student4->id, 'score' => 55, 'max_score' => 70, 'irregularity_reported' => true, 'entry_status' => ExamMarkStatus::LOCKED->value]);
        ExamMark::create(['exam_paper_id' => $paper->id, 'student_profile_id' => $student5->id, 'score' => 50, 'max_score' => 70, 'entry_status' => ExamMarkStatus::LOCKED->value]);

        // Also seed a locked supplementary exam paper to confirm primary calculation ignores supplementary papers
        ExamPaper::create([
            'reference_number' => 'EXM-S83-SUP1',
            'title' => 'Data Structures Supplementary',
            'exam_period_id' => $period->id,
            'program_id' => $programA->id,
            'unit_id' => $unit1->id,
            'class_group_id' => $classA->id,
            'exam_type' => ExamType::SUPPLEMENTARY->value,
            'exam_date' => '2026-05-05',
            'max_score' => 100,
            'weight' => 100,
            'status' => ExamPaperStatus::LOCKED->value,
            'created_by' => $registrar->id,
        ]);

        return compact(
            'superAdmin', 'admin', 'registrar', 'finance', 'admissions',
            'ay', 'sem', 'programA', 'programB', 'unit1', 'unit2', 'classA', 'classB', 'room',
            'teacherUserA', 'teacherA', 'teacherUserB', 'teacherB',
            'studentUser1', 'student1', 'studentUser2', 'student2',
            'studentUser3', 'student3', 'studentUser4', 'student4', 'studentUser5', 'student5',
            'cat', 'period', 'paper'
        );
    }

    public function test_grading_scheme_seeding_update_boundaries_and_half_up_rounding(): void
    {
        $fx = $this->createGradingFixture();

        // 1. Verify institutional default scheme seeded cleanly & idempotently
        $this->seed(GradingSchemeSeeder::class);
        $this->assertEquals(1, GradingScheme::where('name', 'Emining Standard 4.0 GPA Scheme')->count());

        $schemesRes = $this->actingAs($fx['registrar'])->getJson('/api/grading-schemes')->assertOk();
        $this->assertCount(1, $schemesRes->json('data'));
        $this->assertEquals(40.0, (float) $schemesRes->json('data.0.min_exam_pass_percentage'));

        // Registrar has view only -> cannot create or edit schemes (403)
        $this->actingAs($fx['registrar'])->postJson('/api/grading-schemes', [])->assertStatus(403);

        // Admin creates a program-specific grading scheme
        $customRes = $this->actingAs($fx['admin'])->postJson('/api/grading-schemes', [
            'name' => 'Stage 8.3 Custom Program Scale',
            'program_id' => $fx['programB']->id,
            'is_default' => true,
            'min_exam_pass_percentage' => 45,
            'rounding_decimals' => 2,
            'rules' => [
                ['min_score' => 80, 'max_score' => 100, 'grade' => 'A', 'grade_point' => 4.0, 'is_passing' => true],
                ['min_score' => 50, 'max_score' => 79.99, 'grade' => 'B', 'grade_point' => 3.0, 'is_passing' => true],
                ['min_score' => 0, 'max_score' => 49.99, 'grade' => 'F', 'grade_point' => 0.0, 'is_passing' => false],
            ],
        ])->assertStatus(201);

        $customId = $customRes->json('data.id');
        // Update endpoint validates overlaps cleanly
        $this->actingAs($fx['admin'])->putJson("/api/grading-schemes/{$customId}/save", [
            'name' => 'Stage 8.3 Custom Program Scale Updated',
            'program_id' => $fx['programB']->id,
            'is_default' => true,
            'min_exam_pass_percentage' => 40,
            'rounding_decimals' => 2,
            'rules' => [
                ['min_score' => 70, 'max_score' => 100, 'grade' => 'A', 'grade_point' => 4.0, 'is_passing' => true],
                ['min_score' => 60, 'max_score' => 75, 'grade' => 'B', 'grade_point' => 3.0, 'is_passing' => true],
            ],
        ])->assertStatus(422);

        // 2. Rounding half-up boundary test: 69.995 rounds to 70.00 (Grade A)
        // Student 1 CAT score 29.995/30 => 29.995 weight + Exam 40/70 => 40.00 = 69.995 => rounds to 70.00 (A)
        $catRound = Assessment::create([
            'teacher_assignment_id' => TeacherAssignment::where('unit_id', $fx['unit1']->id)->first()->id,
            'assessment_type_id' => AssessmentType::where('code', 'CAT_S83')->first()->id,
            'title' => 'Rounding CAT',
            'max_score' => 3000,
            'weight' => 30,
            'status' => 'locked',
        ]);
        // Disable original cat temporarily by soft-deleting it so only Rounding CAT + Final Paper sum to 100%
        $fx['cat']->delete();
        // 2999.5 / 3000 * 30 = 29.995
        AssessmentScore::create(['assessment_id' => $catRound->id, 'student_profile_id' => $fx['student1']->id, 'score' => 2999.5]);
        ExamMark::where('exam_paper_id', $fx['paper']->id)->where('student_profile_id', $fx['student1']->id)->update(['score' => 40.00]);

        $defaultScheme = GradingScheme::whereNull('program_id')->where('is_default', true)->firstOrFail();
        $resRound = app(ResultConsolidationService::class)->processUnitResult(
            $fx['student1']->id,
            $fx['unit1']->id,
            $fx['sem']->id,
            $defaultScheme
        );

        $this->assertEquals('70.00', (string) $resRound->total_score);
        $this->assertSame('A', $resRound->grade);
        $this->assertSame('pass', $resRound->result_status);
        $this->assertFalse((bool) $resRound->is_published);
    }

    public function test_readiness_batch_calculation_special_cases_idempotency_and_locks(): void
    {
        $fx = $this->createGradingFixture();

        // 1. Check readiness -> ready_to_calculate = true, detects special cases accurately
        $readyRes = $this->actingAs($fx['registrar'])
            ->getJson("/api/results/readiness?semester_id={$fx['sem']->id}&unit_id={$fx['unit1']->id}&class_group_id={$fx['classA']->id}")
            ->assertOk();

        $this->assertTrue($readyRes->json('data.ready_to_calculate'));
        $this->assertEquals(100.0, (float) $readyRes->json('data.weights.total_weight'));
        $this->assertSame(5, $readyRes->json('data.stats.eligible_candidates'));
        $this->assertSame(2, $readyRes->json('data.stats.complete_candidates'));
        $this->assertSame(1, $readyRes->json('data.stats.absent_candidates'));
        $this->assertSame(1, $readyRes->json('data.stats.withheld_candidates'));
        $this->assertSame(1, $readyRes->json('data.stats.incomplete_candidates'));

        // 2. Batch calculation computes all 5 candidates cleanly & logs AuditLog
        $batchRes = $this->actingAs($fx['registrar'])
            ->postJson('/api/results/calculate-batch', [
                'semester_id' => $fx['sem']->id,
                'unit_id' => $fx['unit1']->id,
                'class_group_id' => $fx['classA']->id,
            ])
            ->assertOk();

        $this->assertSame(5, $batchRes->json('data.processed_count'));
        $this->assertSame(['pass' => 1, 'fail' => 1, 'absent' => 1, 'incomplete' => 1, 'withheld' => 1], $batchRes->json('data.breakdown'));

        // Verify Student 1 (Pass A), Student 2 (Failed min 40% exam hurdle despite 55.00 total!), Student 3 (Absent INC), Student 4 (Withheld WH), Student 5 (Incomplete INC)
        $this->assertDatabaseHas('student_unit_results', [
            'student_profile_id' => $fx['student1']->id,
            'unit_id' => $fx['unit1']->id,
            'total_score' => '75.00',
            'exam_percentage' => '71.43',
            'grade' => 'A',
            'result_status' => 'pass',
            'is_published' => false,
        ]);
        $this->assertDatabaseHas('student_unit_results', [
            'student_profile_id' => $fx['student2']->id,
            'unit_id' => $fx['unit1']->id,
            'total_score' => '55.00',
            'exam_percentage' => '35.71',
            'grade' => 'F',
            'grade_point' => '0.00',
            'result_status' => 'fail',
            'is_published' => false,
        ]);
        $this->assertDatabaseHas('student_unit_results', [
            'student_profile_id' => $fx['student3']->id,
            'unit_id' => $fx['unit1']->id,
            'grade' => 'INC',
            'result_status' => 'absent',
            'is_published' => false,
        ]);
        $this->assertDatabaseHas('student_unit_results', [
            'student_profile_id' => $fx['student4']->id,
            'unit_id' => $fx['unit1']->id,
            'grade' => 'WH',
            'result_status' => 'withheld',
            'is_published' => false,
        ]);
        $this->assertDatabaseHas('student_unit_results', [
            'student_profile_id' => $fx['student5']->id,
            'unit_id' => $fx['unit1']->id,
            'grade' => 'INC',
            'result_status' => 'incomplete',
            'is_published' => false,
        ]);

        // Verify AuditLog recorded batch calculation
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'results_calculated_batch',
            'auditable_id' => $fx['unit1']->id,
        ]);

        // 3. Safe idempotent recalculation preserves exact row count without duplicates
        $this->actingAs($fx['registrar'])
            ->postJson('/api/results/calculate-batch', [
                'semester_id' => $fx['sem']->id,
                'unit_id' => $fx['unit1']->id,
                'class_group_id' => $fx['classA']->id,
            ])
            ->assertOk();
        $this->assertCount(5, StudentUnitResult::where('unit_id', $fx['unit1']->id)->get());

        // 4. Published / Frozen / Approved results block recalculation unless results.override_lock (and trigger full rollback!)
        StudentUnitResult::where('student_profile_id', $fx['student1']->id)->update(['result_status' => 'approved']);
        ExamMark::where('exam_paper_id', $fx['paper']->id)->where('student_profile_id', $fx['student2']->id)->update(['score' => 35]);

        $this->actingAs($fx['registrar'])
            ->postJson('/api/results/calculate-batch', [
                'semester_id' => $fx['sem']->id,
                'unit_id' => $fx['unit1']->id,
                'class_group_id' => $fx['classA']->id,
            ])
            ->assertStatus(422);

        // Confirm rollback preserved student2's score (still failed 55.00, NOT partially overwritten to pass!)
        $this->assertDatabaseHas('student_unit_results', [
            'student_profile_id' => $fx['student2']->id,
            'total_score' => '55.00',
            'result_status' => 'fail',
        ]);

        // Admin WITH results.override_lock CAN recalculate safely (keeping is_published = false)
        $this->actingAs($fx['admin'])
            ->postJson('/api/results/calculate-batch', [
                'semester_id' => $fx['sem']->id,
                'unit_id' => $fx['unit1']->id,
                'class_group_id' => $fx['classA']->id,
            ])
            ->assertOk();
        $this->assertDatabaseHas('student_unit_results', [
            'student_profile_id' => $fx['student2']->id,
            'grade' => 'B',
            'result_status' => 'pass',
            'is_published' => false,
        ]);
    }

    public function test_weighting_validation_unlocked_guards_rbac_and_student_privacy(): void
    {
        $fx = $this->createGradingFixture();

        // 1. Unlocked ExamPaper blocks calculation (422)
        $fx['paper']->update(['status' => ExamPaperStatus::SUBMITTED->value]);
        $rUnlockedPaper = $this->actingAs($fx['admin'])
            ->getJson("/api/results/readiness?semester_id={$fx['sem']->id}&unit_id={$fx['unit1']->id}&class_group_id={$fx['classA']->id}")
            ->assertOk();
        $this->assertFalse($rUnlockedPaper->json('data.ready_to_calculate'));
        $this->actingAs($fx['admin'])
            ->postJson('/api/results/calculate-batch', [
                'semester_id' => $fx['sem']->id,
                'unit_id' => $fx['unit1']->id,
                'class_group_id' => $fx['classA']->id,
            ])
            ->assertStatus(422);

        // 2. Locked Paper with Draft Mark blocks calculation (422)
        $fx['paper']->update(['status' => ExamPaperStatus::LOCKED->value]);
        ExamMark::where('exam_paper_id', $fx['paper']->id)->where('student_profile_id', $fx['student1']->id)->update(['entry_status' => ExamMarkStatus::DRAFT->value]);
        $this->actingAs($fx['admin'])
            ->postJson('/api/results/calculate-batch', [
                'semester_id' => $fx['sem']->id,
                'unit_id' => $fx['unit1']->id,
                'class_group_id' => $fx['classA']->id,
            ])
            ->assertStatus(422);
        ExamMark::where('exam_paper_id', $fx['paper']->id)->where('student_profile_id', $fx['student1']->id)->update(['entry_status' => ExamMarkStatus::LOCKED->value]);

        // 3. Invalid component weights sum (e.g. 30 + 60 = 90 != 100) blocks calculation (422)
        $fx['paper']->update(['weight' => 60]);
        $this->actingAs($fx['admin'])
            ->postJson('/api/results/calculate-batch', [
                'semester_id' => $fx['sem']->id,
                'unit_id' => $fx['unit1']->id,
                'class_group_id' => $fx['classA']->id,
            ])
            ->assertStatus(422);
        $fx['paper']->update(['weight' => 70]);

        // Calculate cleanly first to generate unpublished draft results
        $this->actingAs($fx['admin'])
            ->postJson('/api/results/calculate-batch', [
                'semester_id' => $fx['sem']->id,
                'unit_id' => $fx['unit1']->id,
                'class_group_id' => $fx['classA']->id,
            ])
            ->assertOk();

        // 4. Student privacy: completely 403 on calculation/grading routes AND 0 draft results leaked in student portal or transcripts!
        $this->actingAs($fx['studentUser1'])->getJson('/api/grading-schemes')->assertStatus(403);
        $this->actingAs($fx['studentUser1'])->getJson('/api/results')->assertStatus(403);
        $this->actingAs($fx['studentUser1'])->getJson("/api/results/readiness?semester_id={$fx['sem']->id}&unit_id={$fx['unit1']->id}")->assertStatus(403);
        $this->actingAs($fx['studentUser1'])->postJson('/api/results/calculate-batch', [])->assertStatus(403);

        $stuResults = $this->actingAs($fx['studentUser1'])->getJson('/api/student/my-results')->assertOk();
        $this->assertCount(0, $stuResults->json('results'));
        $stuPortal = $this->actingAs($fx['studentUser1'])->getJson('/api/student/academic-records')->assertOk();
        $this->assertCount(0, $stuPortal->json('data.results'));
        $stuTranscript = $this->actingAs($fx['studentUser1'])->getJson("/api/reports/academic/students/{$fx['student1']->id}/transcript")->assertOk();
        $this->assertCount(0, $stuTranscript->json('data.transcript'));

        // 5. Unauthorized staff (finance, admissions) blocked 403
        foreach ([$fx['finance'], $fx['admissions']] as $unauthorized) {
            $this->actingAs($unauthorized)->getJson('/api/grading-schemes')->assertStatus(403);
            $this->actingAs($unauthorized)->getJson('/api/results')->assertStatus(403);
            $this->actingAs($unauthorized)->postJson('/api/results/calculate-batch', [])->assertStatus(403);
        }

        // 6. Teacher scoping: Teacher A cannot calculate/mutate schemes (403) and cannot read Unit 2 (403), CAN read Unit 1 draft results
        $this->actingAs($fx['teacherUserA'])->postJson('/api/results/calculate-batch', [])->assertStatus(403);
        $this->actingAs($fx['teacherUserA'])->getJson("/api/results?unit_id={$fx['unit2']->id}")->assertStatus(403);
        $tAResults = $this->actingAs($fx['teacherUserA'])->getJson("/api/results?unit_id={$fx['unit1']->id}")->assertOk();
        $this->assertGreaterThanOrEqual(5, count($tAResults->json('data')));
        $this->assertArrayNotHasKey('national_id', $tAResults->json('data.0.student_profile'));
        $this->assertArrayNotHasKey('email', $tAResults->json('data.0.student_profile'));
    }
}
