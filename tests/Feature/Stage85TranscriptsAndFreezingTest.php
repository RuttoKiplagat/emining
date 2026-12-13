<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\EnrollmentStatus;
use App\Enums\ExamMarkStatus;
use App\Enums\ExamPaperStatus;
use App\Enums\ExamPeriodStatus;
use App\Enums\ExamType;
use App\Enums\InvoiceStatus;
use App\Enums\StudentAccountStatus;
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
use App\Models\Invoice;
use App\Models\Permission;
use App\Models\Program;
use App\Models\Role;
use App\Models\Room;
use App\Models\Semester;
use App\Models\StudentAccount;
use App\Models\StudentEnrollment;
use App\Models\StudentProfile;
use App\Models\StudentSemesterSummary;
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

class Stage85TranscriptsAndFreezingTest extends TestCase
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
            'email' => strtolower($username).'@stage85.test',
            'password' => Hash::make('Password@123'),
            'is_active' => true,
        ]);
        $role = Role::where('slug', $roleSlug)->firstOrFail();
        $user->roles()->attach($role->id);

        return $user;
    }

    /**
     * Build a multi-semester Stage 8.5 fixture covering all academic standing tiers,
     * withheld irregularity handling, and transcript freezing workflows.
     *
     * @return array<string, mixed>
     */
    protected function createStage85Fixture(): array
    {
        $superAdmin = $this->createRoleUser('super_admin', 'S85_SUPER');
        $admin = $this->createRoleUser('admin', 'S85_ADMIN');
        $registrar = $this->createRoleUser('registrar', 'S85_REGISTRAR');
        $finance = $this->createRoleUser('finance_officer', 'S85_FINANCE');
        $admissions = $this->createRoleUser('admissions_officer', 'S85_ADMISSIONS');

        $dept = Department::factory()->create([
            'code' => 'S85-DEPT',
            'name' => 'Department of Electrical & ICT',
            'is_active' => true,
        ]);

        $ay = AcademicYear::factory()->create([
            'code' => 'S85-2026',
            'name' => '2026/2027',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
            'is_current' => true,
        ]);

        $sem1 = Semester::factory()->create([
            'academic_year_id' => $ay->id,
            'code' => 'S85-SEM1',
            'name' => 'Semester 1',
            'start_date' => '2026-01-05',
            'end_date' => '2026-05-15',
            'is_active' => true,
            'is_current' => false,
        ]);

        $sem2 = Semester::factory()->create([
            'academic_year_id' => $ay->id,
            'code' => 'S85-SEM2',
            'name' => 'Semester 2',
            'start_date' => '2026-06-01',
            'end_date' => '2026-10-30',
            'is_active' => true,
            'is_current' => true,
        ]);

        $program = Program::factory()->create([
            'department_id' => $dept->id,
            'code' => 'S85-DIP-ICT',
            'name' => 'Diploma in Information Communication Technology',
            'is_active' => true,
        ]);

        // Units (deliberately out-of-alphabetical creation order to verify unit.code sorting)
        $unitSem1 = Unit::factory()->create([
            'department_id' => $dept->id,
            'code' => 'S85-ICT101',
            'name' => 'Structured Programming',
            'credit_hours' => 3,
            'is_active' => true,
        ]);
        $unitSem2B = Unit::factory()->create([
            'department_id' => $dept->id,
            'code' => 'S85-ICT202',
            'name' => 'Computer Networks',
            'credit_hours' => 3,
            'is_active' => true,
        ]);
        $unitSem2A = Unit::factory()->create([
            'department_id' => $dept->id,
            'code' => 'S85-ICT201',
            'name' => 'Database Systems',
            'credit_hours' => 4,
            'is_active' => true,
        ]);

        $program->units()->attach($unitSem1->id, ['academic_year_level' => 1, 'semester_number' => 1, 'is_core' => true]);
        $program->units()->attach($unitSem2A->id, ['academic_year_level' => 1, 'semester_number' => 2, 'is_core' => true]);
        $program->units()->attach($unitSem2B->id, ['academic_year_level' => 1, 'semester_number' => 2, 'is_core' => true]);

        $classSem1 = ClassGroup::factory()->create([
            'code' => 'S85-ICT-S1',
            'name' => 'ICT Cohort Sem 1',
            'program_id' => $program->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem1->id,
            'is_active' => true,
        ]);
        $classSem2 = ClassGroup::factory()->create([
            'code' => 'S85-ICT-S2',
            'name' => 'ICT Cohort Sem 2',
            'program_id' => $program->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem2->id,
            'is_active' => true,
        ]);

        Room::create(['name' => 'Hall S85', 'capacity' => 100, 'type' => 'exam_hall', 'is_active' => true]);

        $teacherUser = $this->createRoleUser('teacher', 'S85_TEACHER');
        $teacher = TeacherProfile::factory()->create([
            'user_id' => $teacherUser->id,
            'employee_number' => 'EMP-S85-01',
            'first_name' => 'Daniel',
            'last_name' => 'Kariuki',
            'status' => 'active',
        ]);

        $assign1 = TeacherAssignment::create([
            'teacher_profile_id' => $teacher->id,
            'unit_id' => $unitSem1->id,
            'class_group_id' => $classSem1->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem1->id,
            'status' => TeacherAssignmentStatus::ACTIVE->value,
        ]);
        $assign2A = TeacherAssignment::create([
            'teacher_profile_id' => $teacher->id,
            'unit_id' => $unitSem2A->id,
            'class_group_id' => $classSem2->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem2->id,
            'status' => TeacherAssignmentStatus::ACTIVE->value,
        ]);
        $assign2B = TeacherAssignment::create([
            'teacher_profile_id' => $teacher->id,
            'unit_id' => $unitSem2B->id,
            'class_group_id' => $classSem2->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem2->id,
            'status' => TeacherAssignmentStatus::ACTIVE->value,
        ]);

        $makeStudent = function (string $username, string $adm, string $first, string $last, array $semUnits) use ($program, $ay, $sem1, $sem2, $classSem1, $classSem2): array {
            $u = $this->createRoleUser('student', $username);
            $sp = StudentProfile::factory()->create([
                'user_id' => $u->id,
                'admission_number' => $adm,
                'first_name' => $first,
                'last_name' => $last,
                'national_id' => 'ID-'.$adm,
                'phone' => '+254700111222',
                'address' => 'P.O. Box 100 Emining',
                'program_id' => $program->id,
                'status' => StudentStatus::ACTIVE->value,
            ]);

            $latestSem = isset($semUnits['sem2']) ? $sem2 : $sem1;
            $latestCls = isset($semUnits['sem2']) ? $classSem2 : $classSem1;
            StudentEnrollment::create([
                'student_profile_id' => $sp->id,
                'program_id' => $program->id,
                'class_group_id' => $latestCls->id,
                'academic_year_id' => $ay->id,
                'semester_id' => $latestSem->id,
                'status' => EnrollmentStatus::ACTIVE->value,
                'enrollment_date' => $sem1->start_date,
            ]);

            foreach ($semUnits as $semKey => $units) {
                $semObj = $semKey === 'sem1' ? $sem1 : $sem2;
                $clsObj = $semKey === 'sem1' ? $classSem1 : $classSem2;
                $clsObj->students()->attach($sp->id, ['status' => 'active']);
                $reg = UnitRegistration::create([
                    'student_profile_id' => $sp->id,
                    'academic_year_id' => $ay->id,
                    'semester_id' => $semObj->id,
                    'status' => 'approved',
                ]);
                foreach ($units as $unit) {
                    UnitRegistrationItem::create([
                        'unit_registration_id' => $reg->id,
                        'unit_id' => $unit->id,
                        'status' => 'enrolled',
                    ]);
                }
            }

            return [$u, $sp];
        };

        // Student 1: Good Standing across Sem 1 (A = 4.0) & Sem 2 (B = 3.0 & A = 4.0)
        [$stuUser1, $student1] = $makeStudent('S85_STU_1', 'ADM-S85-001', 'Alice', 'Njeri', [
            'sem1' => [$unitSem1],
            'sem2' => [$unitSem2A, $unitSem2B],
        ]);

        // Student 2: Probation in Sem 1 (Fail = 0.0 < 1.50), Supplementary in Sem 2 (A=4.0 x 4cr + F=0.0 x 3cr => GPA 2.29 with 1 failed unit)
        [$stuUser2, $student2] = $makeStudent('S85_STU_2', 'ADM-S85-002', 'Brian', 'Kiptoo', [
            'sem1' => [$unitSem1],
            'sem2' => [$unitSem2A, $unitSem2B],
        ]);

        // Student 3: Supplementary via 1.50 <= GPA < 2.00 with 0 failed units in Sem 2 (C=2.0 x 3cr + D=1.0 x 4cr => 10/7 = 1.43 probation; wait: C=2.0 x 4cr + D=1.0 x 3cr => 11/7 = 1.57 supplementary!)
        [$stuUser3, $student3] = $makeStudent('S85_STU_3', 'ADM-S85-003', 'Carol', 'Wanjiku', [
            'sem2' => [$unitSem2A, $unitSem2B],
        ]);

        // Student 4: Withheld irregularity in Sem 1
        [$stuUser4, $student4] = $makeStudent('S85_STU_4', 'ADM-S85-004', 'David', 'Ouma', [
            'sem1' => [$unitSem1],
        ]);

        $type = AssessmentType::firstOrCreate(
            ['code' => 'CAT_S85'],
            ['name' => 'CAT Assessment S85', 'default_weight' => 30, 'is_active' => true]
        );

        $cat1 = Assessment::create([
            'teacher_assignment_id' => $assign1->id,
            'assessment_type_id' => $type->id,
            'title' => 'S85 Sem1 CAT',
            'max_score' => 30,
            'weight' => 30,
            'status' => 'locked',
        ]);
        AssessmentScore::create(['assessment_id' => $cat1->id, 'student_profile_id' => $student1->id, 'score' => 25]);
        AssessmentScore::create(['assessment_id' => $cat1->id, 'student_profile_id' => $student2->id, 'score' => 28]);
        AssessmentScore::create(['assessment_id' => $cat1->id, 'student_profile_id' => $student4->id, 'score' => 26]);

        $cat2A = Assessment::create([
            'teacher_assignment_id' => $assign2A->id,
            'assessment_type_id' => $type->id,
            'title' => 'S85 Sem2A CAT',
            'max_score' => 30,
            'weight' => 30,
            'status' => 'locked',
        ]);
        AssessmentScore::create(['assessment_id' => $cat2A->id, 'student_profile_id' => $student1->id, 'score' => 22]);
        AssessmentScore::create(['assessment_id' => $cat2A->id, 'student_profile_id' => $student2->id, 'score' => 26]);
        AssessmentScore::create(['assessment_id' => $cat2A->id, 'student_profile_id' => $student3->id, 'score' => 18]);

        $cat2B = Assessment::create([
            'teacher_assignment_id' => $assign2B->id,
            'assessment_type_id' => $type->id,
            'title' => 'S85 Sem2B CAT',
            'max_score' => 30,
            'weight' => 30,
            'status' => 'locked',
        ]);
        AssessmentScore::create(['assessment_id' => $cat2B->id, 'student_profile_id' => $student1->id, 'score' => 26]);
        AssessmentScore::create(['assessment_id' => $cat2B->id, 'student_profile_id' => $student2->id, 'score' => 20]);
        AssessmentScore::create(['assessment_id' => $cat2B->id, 'student_profile_id' => $student3->id, 'score' => 14]);

        $period1 = ExamPeriod::create([
            'code' => 'EXMP-S85-S1',
            'name' => 'Stage 8.5 Sem 1 Exams',
            'academic_year_id' => $ay->id,
            'semester_id' => $sem1->id,
            'start_date' => '2026-04-15',
            'end_date' => '2026-05-05',
            'status' => ExamPeriodStatus::ACTIVE->value,
            'created_by' => $registrar->id,
            'updated_by' => $registrar->id,
        ]);
        $paper1 = ExamPaper::create([
            'reference_number' => 'EXM-S85-0001',
            'title' => 'Structured Programming Exam',
            'exam_period_id' => $period1->id,
            'program_id' => $program->id,
            'unit_id' => $unitSem1->id,
            'class_group_id' => $classSem1->id,
            'exam_type' => ExamType::END_OF_SEMESTER->value,
            'exam_date' => '2026-04-20',
            'max_score' => 70,
            'weight' => 70,
            'status' => ExamPaperStatus::LOCKED->value,
            'created_by' => $registrar->id,
        ]);
        // Student 1: 25 + 50 = 75 (A, 4.00, pass)
        // Student 2: 28 + 20 = 48 (F <40% exam hurdle, 0.00, fail -> probation)
        // Student 4: 26 + 52 irregularity (WH, withheld)
        ExamMark::create(['exam_paper_id' => $paper1->id, 'student_profile_id' => $student1->id, 'score' => 50, 'max_score' => 70, 'entry_status' => ExamMarkStatus::LOCKED->value]);
        ExamMark::create(['exam_paper_id' => $paper1->id, 'student_profile_id' => $student2->id, 'score' => 20, 'max_score' => 70, 'entry_status' => ExamMarkStatus::LOCKED->value]);
        ExamMark::create(['exam_paper_id' => $paper1->id, 'student_profile_id' => $student4->id, 'score' => 52, 'max_score' => 70, 'irregularity_reported' => true, 'entry_status' => ExamMarkStatus::LOCKED->value]);

        $period2 = ExamPeriod::create([
            'code' => 'EXMP-S85-S2',
            'name' => 'Stage 8.5 Sem 2 Exams',
            'academic_year_id' => $ay->id,
            'semester_id' => $sem2->id,
            'start_date' => '2026-10-01',
            'end_date' => '2026-10-20',
            'status' => ExamPeriodStatus::ACTIVE->value,
            'created_by' => $registrar->id,
            'updated_by' => $registrar->id,
        ]);
        $paper2A = ExamPaper::create([
            'reference_number' => 'EXM-S85-0002',
            'title' => 'Database Systems Exam',
            'exam_period_id' => $period2->id,
            'program_id' => $program->id,
            'unit_id' => $unitSem2A->id,
            'class_group_id' => $classSem2->id,
            'exam_type' => ExamType::END_OF_SEMESTER->value,
            'exam_date' => '2026-10-05',
            'max_score' => 70,
            'weight' => 70,
            'status' => ExamPaperStatus::LOCKED->value,
            'created_by' => $registrar->id,
        ]);
        // Unit 201 (4 credits):
        // Student 1: 22 + 43 = 65 (B, 3.00, pass)
        // Student 2: 26 + 50 = 76 (A, 4.00, pass)
        // Student 3: 18 + 34 = 52 (C, 2.00, pass; exam 34/70 = 48.57% >= 40%)
        ExamMark::create(['exam_paper_id' => $paper2A->id, 'student_profile_id' => $student1->id, 'score' => 43, 'max_score' => 70, 'entry_status' => ExamMarkStatus::LOCKED->value]);
        ExamMark::create(['exam_paper_id' => $paper2A->id, 'student_profile_id' => $student2->id, 'score' => 50, 'max_score' => 70, 'entry_status' => ExamMarkStatus::LOCKED->value]);
        ExamMark::create(['exam_paper_id' => $paper2A->id, 'student_profile_id' => $student3->id, 'score' => 34, 'max_score' => 70, 'entry_status' => ExamMarkStatus::LOCKED->value]);

        $paper2B = ExamPaper::create([
            'reference_number' => 'EXM-S85-0003',
            'title' => 'Computer Networks Exam',
            'exam_period_id' => $period2->id,
            'program_id' => $program->id,
            'unit_id' => $unitSem2B->id,
            'class_group_id' => $classSem2->id,
            'exam_type' => ExamType::END_OF_SEMESTER->value,
            'exam_date' => '2026-10-08',
            'max_score' => 70,
            'weight' => 70,
            'status' => ExamPaperStatus::LOCKED->value,
            'created_by' => $registrar->id,
        ]);
        // Unit 202 (3 credits):
        // Student 1: 26 + 52 = 78 (A, 4.00, pass)
        // Student 2: 20 + 18 = 38 (F, 0.00, fail -> Sem 2 GPA = (4*4 + 3*0)/7 = 16/7 = 2.29 with 1 failed unit => supplementary!)
        // Student 3: 14 + 30 = 44 (D, 1.00, pass; exam 30/70 = 42.86% >= 40% -> Sem 2 GPA = (4*2 + 3*1)/7 = 11/7 = 1.57 with 0 failed units => supplementary!)
        ExamMark::create(['exam_paper_id' => $paper2B->id, 'student_profile_id' => $student1->id, 'score' => 52, 'max_score' => 70, 'entry_status' => ExamMarkStatus::LOCKED->value]);
        ExamMark::create(['exam_paper_id' => $paper2B->id, 'student_profile_id' => $student2->id, 'score' => 18, 'max_score' => 70, 'entry_status' => ExamMarkStatus::LOCKED->value]);
        ExamMark::create(['exam_paper_id' => $paper2B->id, 'student_profile_id' => $student3->id, 'score' => 30, 'max_score' => 70, 'entry_status' => ExamMarkStatus::LOCKED->value]);

        return compact(
            'superAdmin', 'admin', 'registrar', 'finance', 'admissions', 'teacherUser', 'teacher',
            'dept', 'ay', 'sem1', 'sem2', 'program', 'unitSem1', 'unitSem2A', 'unitSem2B',
            'classSem1', 'classSem2', 'stuUser1', 'student1', 'stuUser2', 'student2',
            'stuUser3', 'student3', 'stuUser4', 'student4'
        );
    }

    protected function calculateApproveAndPublish(User $actor, int $semesterId, int $unitId, int $classGroupId): void
    {
        $this->actingAs($actor)->postJson('/api/results/calculate-batch', [
            'semester_id' => $semesterId,
            'unit_id' => $unitId,
            'class_group_id' => $classGroupId,
        ])->assertOk();

        $this->actingAs($actor)->postJson('/api/results/approve', [
            'semester_id' => $semesterId,
            'unit_id' => $unitId,
            'class_group_id' => $classGroupId,
        ])->assertOk();

        $this->actingAs($actor)->postJson('/api/results/publish', [
            'semester_id' => $semesterId,
            'unit_id' => $unitId,
            'class_group_id' => $classGroupId,
        ])->assertOk();
    }

    public function test_official_transcript_chronological_multi_semester_math_academic_standing_and_masking(): void
    {
        $fx = $this->createStage85Fixture();

        // Publish Sem 1 (Unit 101) and only ONE unit of Sem 2 (Unit 201), leaving Unit 202 draft
        $this->calculateApproveAndPublish($fx['admin'], $fx['sem1']->id, $fx['unitSem1']->id, $fx['classSem1']->id);
        $this->calculateApproveAndPublish($fx['admin'], $fx['sem2']->id, $fx['unitSem2A']->id, $fx['classSem2']->id);

        // Calculate Unit 202 as draft ONLY (not published yet)
        $this->actingAs($fx['registrar'])->postJson('/api/results/calculate-batch', [
            'semester_id' => $fx['sem2']->id,
            'unit_id' => $fx['unitSem2B']->id,
            'class_group_id' => $fx['classSem2']->id,
        ])->assertOk();

        // Partial-semester check: Student 1 sees Sem 1 finalized (GPA 4.00) and Sem 2 masked STRICTLY to published Unit 201 (4cr * 3.00 => Sem2 GPA 3.00, CGPA 24/7 = 3.43; unpublished Unit 202 hidden & excluded from GPA!)
        $partialResp = $this->actingAs($fx['stuUser1'])
            ->getJson('/api/student/transcript')
            ->assertOk();

        $partialData = $partialResp->json('data');
        $this->assertTrue($partialData['has_profile']);
        $this->assertSame('Emining Training Institute', $partialData['institution']['name']);
        $this->assertStringStartsWith('TRN-ADMS85001-', $partialData['transcript_reference']);
        $this->assertCount(2, $partialData['transcript']);
        $this->assertSame($fx['sem1']->id, $partialData['transcript'][0]['summary']['semester_id']);
        $this->assertSame($fx['sem2']->id, $partialData['transcript'][1]['summary']['semester_id']);
        $this->assertEquals(4.0, (float) $partialData['transcript'][0]['summary']['semester_gpa']);
        $this->assertSame('good_standing', $partialData['transcript'][0]['summary']['academic_standing']);
        $this->assertEquals(3.0, (float) $partialData['transcript'][1]['summary']['semester_gpa']);
        $this->assertEquals(4.0, (float) $partialData['transcript'][1]['summary']['credits_attempted']);
        $this->assertEquals(3.43, (float) $partialData['overall_summary']['cumulative_gpa']);
        $this->assertCount(1, $partialData['transcript'][1]['results']);

        // Withheld Student 4 sees zero transcript blocks even after Sem 1 cohort publication
        $withheldResp = $this->actingAs($fx['stuUser4'])
            ->getJson('/api/student/transcript')
            ->assertOk();
        $this->assertSame([], $withheldResp->json('data.transcript'));
        $this->assertSame(0, $withheldResp->json('data.overall_summary.published_units_count'));

        // Now approve & publish Unit 202 so Sem 2 is fully published
        $this->actingAs($fx['admin'])->postJson('/api/results/approve', [
            'semester_id' => $fx['sem2']->id,
            'unit_id' => $fx['unitSem2B']->id,
            'class_group_id' => $fx['classSem2']->id,
        ])->assertOk();
        $this->actingAs($fx['admin'])->postJson('/api/results/publish', [
            'semester_id' => $fx['sem2']->id,
            'unit_id' => $fx['unitSem2B']->id,
            'class_group_id' => $fx['classSem2']->id,
        ])->assertOk();

        // Student 1 full transcript:
        // Sem 1: 3 cr * 4.00 = 12 -> GPA 4.00, CGPA 4.00, good_standing
        // Sem 2: 4 cr * 3.00 + 3 cr * 4.00 = 24 / 7 = 3.43 -> CGPA (12 + 24) / 10 = 3.60, good_standing
        $fullResp1 = $this->actingAs($fx['stuUser1'])
            ->getJson('/api/student/transcript')
            ->assertOk()
            ->json('data');

        $this->assertEquals(3.6, (float) $fullResp1['overall_summary']['cumulative_gpa']);
        $this->assertEquals(10.0, (float) $fullResp1['overall_summary']['total_credits_attempted']);
        $this->assertEquals(10.0, (float) $fullResp1['overall_summary']['total_credits_earned']);
        $this->assertSame(3, $fullResp1['overall_summary']['published_units_count']);
        $this->assertSame('good_standing', $fullResp1['overall_summary']['academic_standing']);
        // Verify unit alphabetical order inside Sem 2 (S85-ICT201 then S85-ICT202)
        $this->assertSame('S85-ICT201', $fullResp1['transcript'][1]['results'][0]['unit']['code']);
        $this->assertSame('S85-ICT202', $fullResp1['transcript'][1]['results'][1]['unit']['code']);

        // Student 2 academic standing tiers:
        // Sem 1: GPA 0.00 (< 1.50) => probation
        // Sem 2: GPA 2.29 (>= 1.50 with 1 failed unit) => supplementary
        $fullResp2 = $this->actingAs($fx['admin'])
            ->getJson("/api/reports/academic/students/{$fx['student2']->id}/transcript")
            ->assertOk()
            ->json('data');

        $this->assertSame('probation', $fullResp2['transcript'][0]['summary']['academic_standing']);
        $this->assertEquals(2.29, (float) $fullResp2['transcript'][1]['summary']['semester_gpa']);
        $this->assertSame('supplementary', $fullResp2['transcript'][1]['summary']['academic_standing']);
        $this->assertSame('supplementary', $fullResp2['overall_summary']['academic_standing']);
        $this->assertEquals(10.0, (float) $fullResp2['overall_summary']['total_credits_attempted']);
        $this->assertEquals(4.0, (float) $fullResp2['overall_summary']['total_credits_earned']);

        // Also verify the 1.50 <= GPA < 2.00 with 0 failed units branch of supplementary using a 5-band scheme (D = 1.00 passing)
        $fiveBandScheme = GradingScheme::create([
            'name' => 'S85 Five-Band 4.0 Scheme',
            'program_id' => null,
            'is_default' => false,
            'min_exam_pass_percentage' => 40.00,
            'rounding_decimals' => 2,
            'is_active' => true,
        ]);
        foreach ([
            ['min_score' => 70.00, 'max_score' => 100.00, 'grade' => 'A', 'grade_point' => 4.00, 'classification' => 'Distinction', 'is_passing' => true],
            ['min_score' => 60.00, 'max_score' => 69.99, 'grade' => 'B', 'grade_point' => 3.00, 'classification' => 'Credit', 'is_passing' => true],
            ['min_score' => 50.00, 'max_score' => 59.99, 'grade' => 'C', 'grade_point' => 2.00, 'classification' => 'Pass', 'is_passing' => true],
            ['min_score' => 40.00, 'max_score' => 49.99, 'grade' => 'D', 'grade_point' => 1.00, 'classification' => 'Marginal Pass', 'is_passing' => true],
            ['min_score' => 0.00, 'max_score' => 39.99, 'grade' => 'F', 'grade_point' => 0.00, 'classification' => 'Fail', 'is_passing' => false],
        ] as $band) {
            $fiveBandScheme->rules()->create($band);
        }

        // Withdraw Student 3's Sem 2 results, recalculate under 5-band scheme (52 => C 2.00 x 4cr, 44 => D 1.00 x 3cr => GPA 11/7 = 1.57, 0 fails => supplementary!), approve & publish
        $this->actingAs($fx['admin'])->postJson('/api/results/withdraw', [
            'semester_id' => $fx['sem2']->id,
            'student_ids' => [$fx['student3']->id],
            'reason' => 'Re-evaluate under 5-band scheme for marginal pass standing verification',
        ])->assertOk();

        foreach ([$fx['unitSem2A']->id, $fx['unitSem2B']->id] as $uId) {
            $this->actingAs($fx['admin'])->postJson('/api/results/calculate-batch', [
                'semester_id' => $fx['sem2']->id,
                'unit_id' => $uId,
                'class_group_id' => $fx['classSem2']->id,
                'grading_scheme_id' => $fiveBandScheme->id,
                'student_ids' => [$fx['student3']->id],
            ])->assertOk();
        }
        $this->actingAs($fx['admin'])->postJson('/api/results/approve', [
            'semester_id' => $fx['sem2']->id,
            'student_ids' => [$fx['student3']->id],
        ])->assertOk();
        $this->actingAs($fx['admin'])->postJson('/api/results/publish', [
            'semester_id' => $fx['sem2']->id,
            'student_ids' => [$fx['student3']->id],
        ])->assertOk();

        $fullResp3 = $this->actingAs($fx['admin'])
            ->getJson("/api/reports/academic/students/{$fx['student3']->id}/transcript")
            ->assertOk()
            ->json('data');

        $this->assertEquals(1.57, (float) $fullResp3['transcript'][0]['summary']['semester_gpa']);
        $this->assertSame('supplementary', $fullResp3['transcript'][0]['summary']['academic_standing']);
    }

    public function test_unpaid_fee_balance_does_not_block_student_transcript_or_csv_export(): void
    {
        $fx = $this->createStage85Fixture();
        $this->calculateApproveAndPublish($fx['admin'], $fx['sem1']->id, $fx['unitSem1']->id, $fx['classSem1']->id);

        // Seed an active StudentAccount and unpaid Invoice with KES 45,000 balance for Student 1
        $account = StudentAccount::create([
            'student_profile_id' => $fx['student1']->id,
            'account_number' => 'ACC-S85-001',
            'currency' => 'KES',
            'total_billed' => '45000.00',
            'total_paid' => '0.00',
            'balance' => '45000.00',
            'credit_balance' => '0.00',
            'status' => StudentAccountStatus::ACTIVE->value,
            'created_by' => $fx['finance']->id,
        ]);

        Invoice::create([
            'invoice_number' => 'INV-S85-0001',
            'student_account_id' => $account->id,
            'student_profile_id' => $fx['student1']->id,
            'program_id' => $fx['program']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
            'description' => 'Semester 1 Tuition Fees',
            'issue_date' => '2026-01-10',
            'due_date' => '2026-02-10',
            'subtotal' => '45000.00',
            'discount_amount' => '0.00',
            'amount' => '45000.00',
            'amount_paid' => '0.00',
            'balance' => '45000.00',
            'currency' => 'KES',
            'status' => InvoiceStatus::ISSUED->value,
            'created_by' => $fx['finance']->id,
        ]);

        // Student 1 with unpaid KES 45,000 balance can still access all self-scoped transcript endpoints
        $this->actingAs($fx['stuUser1'])
            ->getJson('/api/student/transcript')
            ->assertOk()
            ->assertJsonPath('data.overall_summary.published_units_count', 1);

        $this->actingAs($fx['stuUser1'])
            ->getJson("/api/reports/academic/students/{$fx['student1']->id}/transcript")
            ->assertOk()
            ->assertJsonPath('data.student.admission_number', 'ADM-S85-001');

        $csvResponse = $this->actingAs($fx['stuUser1'])
            ->get('/api/student/transcript/export');
        $csvResponse->assertOk();
        $this->assertStringContainsString('text/csv', (string) $csvResponse->headers->get('Content-Type'));
        $this->assertStringContainsString('S85-ICT101', $csvResponse->streamedContent());
    }

    public function test_transcript_freezing_blocks_incomplete_semesters_and_enforces_immutability_until_unfrozen(): void
    {
        $fx = $this->createStage85Fixture();

        // Calculate Sem 2 Unit 201 (published) and Unit 202 (draft) -> Freeze must fail because Unit 202 is unpublished
        $this->calculateApproveAndPublish($fx['admin'], $fx['sem2']->id, $fx['unitSem2A']->id, $fx['classSem2']->id);
        $this->actingAs($fx['admin'])->postJson('/api/results/calculate-batch', [
            'semester_id' => $fx['sem2']->id,
            'unit_id' => $fx['unitSem2B']->id,
            'class_group_id' => $fx['classSem2']->id,
        ])->assertOk();

        $this->actingAs($fx['admin'])
            ->postJson('/api/results/freeze', [
                'semester_id' => $fx['sem2']->id,
                'class_group_id' => $fx['classSem2']->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['completeness']);

        // Publish Sem 1 (includes Student 1 pass, Student 2 fail, Student 4 withheld)
        $this->calculateApproveAndPublish($fx['admin'], $fx['sem1']->id, $fx['unitSem1']->id, $fx['classSem1']->id);

        // Review summary shows 2 freezable summaries (Student 1 & Student 2; Student 4 is withheld)
        $summaryBefore = $this->actingAs($fx['admin'])
            ->getJson("/api/results/review-summary?semester_id={$fx['sem1']->id}&class_group_id={$fx['classSem1']->id}")
            ->assertOk()
            ->json('data');
        $this->assertTrue($summaryBefore['can_freeze']);
        $this->assertFalse($summaryBefore['can_unfreeze']);
        $this->assertTrue($summaryBefore['can_withdraw']);
        $this->assertSame(2, $summaryBefore['freezable_summaries_count']);
        $this->assertSame(0, $summaryBefore['frozen_summaries_count']);

        // Freeze Sem 1 official transcripts
        $freezeResp = $this->actingAs($fx['admin'])
            ->postJson('/api/results/freeze', [
                'semester_id' => $fx['sem1']->id,
                'class_group_id' => $fx['classSem1']->id,
                'notes' => 'Academic Board Senate Transcript Seal — Sem 1',
            ])
            ->assertOk();

        $this->assertSame(2, $freezeResp->json('data.frozen_count'));
        $this->assertSame(1, $freezeResp->json('data.withheld_skipped_count'));

        // Verify database state & audit log
        $s1Summary = StudentSemesterSummary::where('student_profile_id', $fx['student1']->id)
            ->where('semester_id', $fx['sem1']->id)
            ->firstOrFail();
        $this->assertTrue($s1Summary->is_frozen_transcript);
        $this->assertSame($fx['admin']->id, $s1Summary->frozen_by);
        $this->assertNotNull($s1Summary->frozen_at);
        $this->assertSame('Academic Board Senate Transcript Seal — Sem 1', $s1Summary->freeze_notes);

        $this->assertTrue(AuditLog::where('action', 'transcripts_frozen')->where('user_id', $fx['admin']->id)->exists());

        // Duplicate freeze is blocked with 422
        $this->actingAs($fx['admin'])
            ->postJson('/api/results/freeze', [
                'semester_id' => $fx['sem1']->id,
                'class_group_id' => $fx['classSem1']->id,
            ])
            ->assertStatus(422);

        // Review summary now reflects frozen lock: can_withdraw=false, can_freeze=false, can_unfreeze=true
        $summaryFrozen = $this->actingAs($fx['admin'])
            ->getJson("/api/results/review-summary?semester_id={$fx['sem1']->id}&class_group_id={$fx['classSem1']->id}")
            ->assertOk()
            ->json('data');
        $this->assertFalse($summaryFrozen['can_freeze']);
        $this->assertTrue($summaryFrozen['can_unfreeze']);
        $this->assertFalse($summaryFrozen['can_withdraw']);
        $this->assertSame(2, $summaryFrozen['frozen_summaries_count']);

        // Results list & official transcript payload expose frozen flag
        $resultsPage = $this->actingAs($fx['admin'])
            ->getJson("/api/results?semester_id={$fx['sem1']->id}&search=ADM-S85-001")
            ->assertOk()
            ->json('data');
        $this->assertTrue($resultsPage[0]['is_frozen_transcript']);

        $transcriptFrozen = $this->actingAs($fx['stuUser1'])
            ->getJson('/api/student/transcript')
            ->assertOk()
            ->json('data');
        $this->assertTrue($transcriptFrozen['transcript'][0]['summary']['is_frozen_transcript']);
        $this->assertFalse($transcriptFrozen['transcript'][1]['summary']['is_frozen_transcript']);
        $this->assertSame(1, $transcriptFrozen['overall_summary']['frozen_semesters_count']);
        $this->assertSame(2, $transcriptFrozen['overall_summary']['published_semesters_count']);
        $this->assertFalse($transcriptFrozen['overall_summary']['all_semesters_frozen']);

        // Once Sem 2 Unit 202 is also approved, published, and frozen, all_semesters_frozen becomes true (2/2)!
        $this->actingAs($fx['admin'])->postJson('/api/results/approve', [
            'semester_id' => $fx['sem2']->id,
            'unit_id' => $fx['unitSem2B']->id,
            'class_group_id' => $fx['classSem2']->id,
        ])->assertOk();
        $this->actingAs($fx['admin'])->postJson('/api/results/publish', [
            'semester_id' => $fx['sem2']->id,
            'unit_id' => $fx['unitSem2B']->id,
            'class_group_id' => $fx['classSem2']->id,
        ])->assertOk();
        $this->actingAs($fx['admin'])->postJson('/api/results/freeze', [
            'semester_id' => $fx['sem2']->id,
            'class_group_id' => $fx['classSem2']->id,
        ])->assertOk();

        $allFrozenTranscript = $this->actingAs($fx['stuUser1'])
            ->getJson('/api/student/transcript')
            ->assertOk()
            ->json('data');
        $this->assertSame(2, $allFrozenTranscript['overall_summary']['frozen_semesters_count']);
        $this->assertTrue($allFrozenTranscript['overall_summary']['all_semesters_frozen']);

        // Frozen immutability: Admin CANNOT withdraw or recalculate frozen semester results!
        $this->actingAs($fx['admin'])
            ->postJson('/api/results/withdraw', [
                'semester_id' => $fx['sem1']->id,
                'unit_id' => $fx['unitSem1']->id,
                'reason' => 'Attempted withdrawal while transcript is frozen',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['frozen_transcript']);

        $this->actingAs($fx['admin'])
            ->postJson('/api/results/calculate-batch', [
                'semester_id' => $fx['sem1']->id,
                'unit_id' => $fx['unitSem1']->id,
                'class_group_id' => $fx['classSem1']->id,
            ])
            ->assertStatus(422);

        // Unfreeze requires mandatory min:5 reason
        $this->actingAs($fx['admin'])
            ->postJson('/api/results/unfreeze', [
                'semester_id' => $fx['sem1']->id,
                'reason' => 'abc',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);

        // Authorized explicit unfreeze succeeds and logs audit trail
        $this->actingAs($fx['admin'])
            ->postJson('/api/results/unfreeze', [
                'semester_id' => $fx['sem1']->id,
                'class_group_id' => $fx['classSem1']->id,
                'reason' => 'Senate Minute 14/2026 authorized clerical mark moderation',
            ])
            ->assertOk()
            ->assertJsonPath('data.unfrozen_count', 2);

        $s1Summary->refresh();
        $this->assertFalse($s1Summary->is_frozen_transcript);
        $this->assertSame($fx['admin']->id, $s1Summary->unfrozen_by);
        $this->assertNotNull($s1Summary->unfrozen_at);
        $this->assertSame('Senate Minute 14/2026 authorized clerical mark moderation', $s1Summary->unfreeze_reason);
        $this->assertTrue(AuditLog::where('action', 'transcripts_unfrozen')->where('user_id', $fx['admin']->id)->exists());

        // Now controlled withdrawal succeeds cleanly
        $this->actingAs($fx['admin'])
            ->postJson('/api/results/withdraw', [
                'semester_id' => $fx['sem1']->id,
                'unit_id' => $fx['unitSem1']->id,
                'class_group_id' => $fx['classSem1']->id,
                'reason' => 'Post-unfreeze clerical moderation correction',
            ])
            ->assertOk();
    }

    public function test_transcript_rbac_matrix_idor_pii_redaction_unlinked_student_and_csv_formula_sanitization(): void
    {
        $fx = $this->createStage85Fixture();

        // Inject formula-like strings in student last_name and unit name to verify CSV sanitization
        $fx['student1']->update(['last_name' => '=CMD("calc")']);
        $fx['unitSem1']->update(['name' => '@IMPORTXML("http://evil")']);

        $this->calculateApproveAndPublish($fx['admin'], $fx['sem1']->id, $fx['unitSem1']->id, $fx['classSem1']->id);

        // Registrar CAN view JSON transcript (reports.view_academic), CANNOT freeze, unfreeze, or export staff CSV
        $this->actingAs($fx['registrar'])
            ->getJson("/api/reports/academic/students/{$fx['student1']->id}/transcript")
            ->assertOk()
            ->assertJsonPath('data.student.admission_number', 'ADM-S85-001');

        $this->actingAs($fx['registrar'])
            ->postJson('/api/results/freeze', ['semester_id' => $fx['sem1']->id])
            ->assertForbidden();

        $this->actingAs($fx['registrar'])
            ->postJson('/api/results/unfreeze', [
                'semester_id' => $fx['sem1']->id,
                'reason' => 'Registrar should not unfreeze',
            ])
            ->assertForbidden();

        $this->actingAs($fx['registrar'])
            ->getJson("/api/reports/academic/students/{$fx['student1']->id}/transcript/export")
            ->assertForbidden();

        // Teacher, Finance Officer, and Admissions Officer are forbidden across transcript & freeze endpoints
        foreach ([$fx['teacherUser'], $fx['finance'], $fx['admissions']] as $unauthorizedUser) {
            $this->actingAs($unauthorizedUser)
                ->getJson("/api/reports/academic/students/{$fx['student1']->id}/transcript")
                ->assertForbidden();
            $this->actingAs($unauthorizedUser)
                ->getJson("/api/reports/academic/students/{$fx['student1']->id}/transcript/export")
                ->assertForbidden();
            $this->actingAs($unauthorizedUser)
                ->getJson('/api/student/transcript')
                ->assertForbidden();
            $this->actingAs($unauthorizedUser)
                ->postJson('/api/results/freeze', ['semester_id' => $fx['sem1']->id])
                ->assertForbidden();
        }

        // Student IDOR guard: Student 2 cannot read or export Student 1's transcript
        $this->actingAs($fx['stuUser2'])
            ->getJson("/api/reports/academic/students/{$fx['student1']->id}/transcript")
            ->assertForbidden();
        $this->actingAs($fx['stuUser2'])
            ->getJson("/api/reports/academic/students/{$fx['student1']->id}/transcript/export")
            ->assertForbidden();
        $this->actingAs($fx['stuUser2'])
            ->postJson('/api/results/freeze', ['semester_id' => $fx['sem1']->id])
            ->assertForbidden();

        // Unlinked student user receives graceful empty transcript response (no 500) and 422 on CSV export
        $unlinkedStudent = $this->createRoleUser('student', 'S85_UNLINKED_STU');
        $this->actingAs($unlinkedStudent)
            ->getJson('/api/student/transcript')
            ->assertOk()
            ->assertJsonPath('data.has_profile', false)
            ->assertJsonPath('data.transcript', []);
        $this->actingAs($unlinkedStudent)
            ->getJson('/api/student/transcript/export')
            ->assertNotFound();

        // Staff user with reports.view_academic WITHOUT students.view_all has sensitive PII stripped
        $academicAuditorRole = Role::create([
            'name' => 'Academic Report Viewer',
            'slug' => 'academic_report_viewer_s85',
            'description' => 'Read-only academic transcript viewer without PII access',
        ]);
        $academicPerm = Permission::where('slug', 'reports.view_academic')->firstOrFail();
        $academicAuditorRole->permissions()->attach($academicPerm->id);
        $auditorUser = User::factory()->create([
            'username' => 'S85_AUDITOR',
            'email' => 's85_auditor@stage85.test',
            'is_active' => true,
        ]);
        $auditorUser->roles()->attach($academicAuditorRole->id);

        $redacted = $this->actingAs($auditorUser)
            ->getJson("/api/reports/academic/students/{$fx['student1']->id}/transcript")
            ->assertOk()
            ->json('data.student');
        $this->assertArrayNotHasKey('national_id', $redacted);
        $this->assertArrayNotHasKey('phone', $redacted);
        $this->assertArrayNotHasKey('address', $redacted);
        $this->assertSame('ADM-S85-001', $redacted['admission_number']);

        // Admin CSV export succeeds with UTF-8 BOM and formula-injection sanitization
        $adminCsvResp = $this->actingAs($fx['admin'])
            ->get("/api/reports/academic/students/{$fx['student1']->id}/transcript/export");
        $adminCsvResp->assertOk();
        $csvBody = $adminCsvResp->streamedContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csvBody);
        $this->assertStringContainsString("'@IMPORTXML", $csvBody);
        $this->assertStringNotContainsString(',=CMD(', $csvBody);
        $this->assertStringNotContainsString(',@IMPORTXML', $csvBody);
    }
}
