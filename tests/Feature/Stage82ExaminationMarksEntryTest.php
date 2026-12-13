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
use App\Models\AuditLog;
use App\Models\ClassGroup;
use App\Models\Department;
use App\Models\ExamMark;
use App\Models\ExamPaper;
use App\Models\ExamPeriod;
use App\Models\Permission;
use App\Models\Program;
use App\Models\Role;
use App\Models\Room;
use App\Models\Semester;
use App\Models\StudentEnrollment;
use App\Models\StudentProfile;
use App\Models\TeacherAssignment;
use App\Models\TeacherProfile;
use App\Models\Unit;
use App\Models\UnitRegistration;
use App\Models\UnitRegistrationItem;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Stage82ExaminationMarksEntryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
    }

    protected function createRoleUser(string $roleSlug, string $username): User
    {
        $user = User::factory()->create([
            'username' => $username,
            'email' => strtolower($username).'@stage82.test',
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
    protected function createMarksFixture(): array
    {
        $superAdmin = $this->createRoleUser('super_admin', 'S82_SUPER');
        $admin = $this->createRoleUser('admin', 'S82_ADMIN');
        $registrar = $this->createRoleUser('registrar', 'S82_REGISTRAR');
        $finance = $this->createRoleUser('finance_officer', 'S82_FINANCE');
        $admissions = $this->createRoleUser('admissions_officer', 'S82_ADMISSIONS');

        $dept = Department::factory()->create(['code' => 'S82-DEPT', 'name' => 'School of Computing', 'is_active' => true]);
        $ay = AcademicYear::factory()->create([
            'code' => 'S82-2026',
            'name' => '2026/2027',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
            'is_current' => true,
        ]);
        $sem = Semester::factory()->create([
            'academic_year_id' => $ay->id,
            'code' => 'S82-SEM1',
            'name' => 'Semester 1',
            'start_date' => '2026-01-05',
            'end_date' => '2026-05-30',
            'is_active' => true,
            'is_current' => true,
        ]);

        $programA = Program::factory()->create(['department_id' => $dept->id, 'code' => 'S82-PA', 'name' => 'Diploma in IT', 'is_active' => true]);
        $programB = Program::factory()->create(['department_id' => $dept->id, 'code' => 'S82-PB', 'name' => 'Certificate in Cyber', 'is_active' => true]);

        $unit1 = Unit::factory()->create(['department_id' => $dept->id, 'code' => 'S82-CSC101', 'name' => 'Algorithms & Logic', 'is_active' => true]);
        $unit2 = Unit::factory()->create(['department_id' => $dept->id, 'code' => 'S82-NET101', 'name' => 'Network Operations', 'is_active' => true]);

        $programA->units()->attach($unit1->id, ['academic_year_level' => 1, 'semester_number' => 1, 'is_core' => true]);
        $programB->units()->attach($unit2->id, ['academic_year_level' => 1, 'semester_number' => 1, 'is_core' => true]);

        $classA = ClassGroup::factory()->create([
            'code' => 'S82-CLSA',
            'name' => 'Cohort A',
            'program_id' => $programA->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'is_active' => true,
        ]);
        $classB = ClassGroup::factory()->create([
            'code' => 'S82-CLSB',
            'name' => 'Cohort B',
            'program_id' => $programB->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'is_active' => true,
        ]);

        $room = Room::create(['name' => 'Main Exam Hall S82', 'capacity' => 80, 'type' => 'exam_hall', 'is_active' => true]);

        $teacherUserA = $this->createRoleUser('teacher', 'S82_TEACHER_A');
        $teacherA = TeacherProfile::factory()->create([
            'user_id' => $teacherUserA->id,
            'employee_number' => 'EMP-S82-01',
            'first_name' => 'Grace',
            'last_name' => 'Muthoni',
            'status' => 'active',
        ]);
        $assignmentA = TeacherAssignment::create([
            'teacher_profile_id' => $teacherA->id,
            'unit_id' => $unit1->id,
            'class_group_id' => $classA->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'status' => TeacherAssignmentStatus::ACTIVE->value,
        ]);

        $teacherUserB = $this->createRoleUser('teacher', 'S82_TEACHER_B');
        $teacherB = TeacherProfile::factory()->create([
            'user_id' => $teacherUserB->id,
            'employee_number' => 'EMP-S82-02',
            'first_name' => 'David',
            'last_name' => 'Ochieng',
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

        // Eligible Student 1 & Student 2 in Cohort A + Program A + Active Enrollment + Approved Reg
        $studentUser1 = $this->createRoleUser('student', 'S82_STU_1');
        $student1 = StudentProfile::factory()->create([
            'user_id' => $studentUser1->id,
            'admission_number' => 'ADM-S82-001',
            'first_name' => 'Alice',
            'last_name' => 'Chebet',
            'phone' => '0711000001',
            'national_id' => '99887766',
            'program_id' => $programA->id,
            'status' => StudentStatus::ACTIVE->value,
        ]);
        $classA->students()->attach($student1->id, ['status' => 'active']);
        StudentEnrollment::create([
            'student_profile_id' => $student1->id,
            'program_id' => $programA->id,
            'class_group_id' => $classA->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'status' => EnrollmentStatus::ACTIVE->value,
            'enrollment_date' => '2026-01-10',
        ]);
        $reg1 = UnitRegistration::create([
            'student_profile_id' => $student1->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'status' => 'approved',
        ]);
        UnitRegistrationItem::create(['unit_registration_id' => $reg1->id, 'unit_id' => $unit1->id, 'status' => 'enrolled']);

        $studentUser2 = $this->createRoleUser('student', 'S82_STU_2');
        $student2 = StudentProfile::factory()->create([
            'user_id' => $studentUser2->id,
            'admission_number' => 'ADM-S82-002',
            'first_name' => 'Brian',
            'last_name' => 'Kiprop',
            'program_id' => $programA->id,
            'status' => StudentStatus::ACTIVE->value,
        ]);
        $classA->students()->attach($student2->id, ['status' => 'active']);
        StudentEnrollment::create([
            'student_profile_id' => $student2->id,
            'program_id' => $programA->id,
            'class_group_id' => $classA->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'status' => EnrollmentStatus::ACTIVE->value,
            'enrollment_date' => '2026-01-10',
        ]);
        $reg2 = UnitRegistration::create([
            'student_profile_id' => $student2->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'status' => 'approved',
        ]);
        UnitRegistrationItem::create(['unit_registration_id' => $reg2->id, 'unit_id' => $unit1->id, 'status' => 'enrolled']);

        // Ineligible 1: Deferred enrollment (despite approved registration)
        $deferredUser = $this->createRoleUser('student', 'S82_STU_DEF');
        $deferredStudent = StudentProfile::factory()->create([
            'user_id' => $deferredUser->id,
            'admission_number' => 'ADM-S82-003',
            'first_name' => 'Clara',
            'last_name' => 'Deferred',
            'program_id' => $programA->id,
            'status' => StudentStatus::ACTIVE->value,
        ]);
        $classA->students()->attach($deferredStudent->id, ['status' => 'active']);
        StudentEnrollment::create([
            'student_profile_id' => $deferredStudent->id,
            'program_id' => $programA->id,
            'class_group_id' => $classA->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'status' => EnrollmentStatus::DEFERRED->value,
            'enrollment_date' => '2026-01-10',
        ]);
        $regDef = UnitRegistration::create([
            'student_profile_id' => $deferredStudent->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'status' => 'approved',
        ]);
        UnitRegistrationItem::create(['unit_registration_id' => $regDef->id, 'unit_id' => $unit1->id, 'status' => 'enrolled']);

        // Ineligible 2: Pending (unapproved) unit registration
        $pendingRegUser = $this->createRoleUser('student', 'S82_STU_PEN');
        $pendingRegStudent = StudentProfile::factory()->create([
            'user_id' => $pendingRegUser->id,
            'admission_number' => 'ADM-S82-004',
            'first_name' => 'Daniel',
            'last_name' => 'Pending',
            'program_id' => $programA->id,
            'status' => StudentStatus::ACTIVE->value,
        ]);
        $classA->students()->attach($pendingRegStudent->id, ['status' => 'active']);
        StudentEnrollment::create([
            'student_profile_id' => $pendingRegStudent->id,
            'program_id' => $programA->id,
            'class_group_id' => $classA->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'status' => EnrollmentStatus::ACTIVE->value,
            'enrollment_date' => '2026-01-10',
        ]);
        $regPen = UnitRegistration::create([
            'student_profile_id' => $pendingRegStudent->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'status' => 'submitted',
        ]);
        UnitRegistrationItem::create(['unit_registration_id' => $regPen->id, 'unit_id' => $unit1->id, 'status' => 'enrolled']);

        $period = ExamPeriod::create([
            'code' => 'EXMP-2026-8201',
            'name' => '2026 Semester 1 Finals',
            'academic_year_id' => $ay->id,
            'semester_id' => $sem->id,
            'start_date' => '2026-04-15',
            'end_date' => '2026-05-05',
            'status' => ExamPeriodStatus::ACTIVE->value,
            'created_by' => $registrar->id,
            'updated_by' => $registrar->id,
        ]);

        $paper = ExamPaper::create([
            'reference_number' => 'EXM-2026-820001',
            'title' => 'Algorithms & Logic Final Paper',
            'exam_period_id' => $period->id,
            'program_id' => $programA->id,
            'unit_id' => $unit1->id,
            'class_group_id' => $classA->id,
            'exam_type' => ExamType::END_OF_SEMESTER->value,
            'exam_date' => '2026-04-20',
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
            'duration_minutes' => 120,
            'room_id' => $room->id,
            'venue' => $room->name,
            'max_score' => 70,
            'weight' => 70,
            'status' => ExamPaperStatus::APPROVED->value,
            'created_by' => $registrar->id,
            'updated_by' => $registrar->id,
        ]);

        return compact(
            'superAdmin', 'admin', 'registrar', 'finance', 'admissions',
            'ay', 'sem', 'programA', 'programB', 'unit1', 'unit2', 'classA', 'room',
            'teacherUserA', 'teacherA', 'assignmentA', 'teacherUserB', 'teacherB',
            'studentUser1', 'student1', 'studentUser2', 'student2',
            'deferredStudent', 'pendingRegStudent', 'period', 'paper'
        );
    }

    public function test_candidate_list_derivation_enrollment_filters_and_pii_protection(): void
    {
        $fx = $this->createMarksFixture();
        $paper = $fx['paper'];

        // Teacher A retrieves candidate roster cleanly: exactly student1 & student2 ordered by admission_number
        $teacherRes = $this->actingAs($fx['teacherUserA'])
            ->getJson("/api/teacher/examinations/{$paper->id}/candidates")
            ->assertOk();

        $candidates = $teacherRes->json('data.candidates');
        $this->assertCount(2, $candidates);
        $this->assertSame('ADM-S82-001', $candidates[0]['admission_number']);
        $this->assertSame('ADM-S82-002', $candidates[1]['admission_number']);
        // PII redacted for teacher without students.view_all
        $this->assertNull($candidates[0]['email']);
        $this->assertArrayNotHasKey('national_id', $candidates[0]);
        $this->assertArrayNotHasKey('phone', $candidates[0]);

        $ids = array_column($candidates, 'student_profile_id');
        $this->assertNotContains($fx['deferredStudent']->id, $ids);
        $this->assertNotContains($fx['pendingRegStudent']->id, $ids);

        // Admin (has students.view_all) gets email cleanly and same candidate count
        $adminRes = $this->actingAs($fx['admin'])
            ->getJson("/api/exam-papers/{$paper->id}/candidates")
            ->assertOk();
        $this->assertCount(2, $adminRes->json('data.candidates'));
        $this->assertSame($fx['studentUser1']->email, $adminRes->json('data.candidates.0.email'));
    }

    public function test_teacher_draft_save_validation_boundaries_absent_rules_and_atomic_rollback(): void
    {
        $fx = $this->createMarksFixture();
        $paper = $fx['paper'];

        // 1. Out-of-bounds score (> max_score 70), negative score, >2 decimal precision rejected atomically (422)
        $this->actingAs($fx['teacherUserA'])->putJson("/api/teacher/examinations/{$paper->id}/marks", [
            'mode' => 'draft',
            'marks' => [
                ['student_profile_id' => $fx['student1']->id, 'score' => 55.25],
                ['student_profile_id' => $fx['student2']->id, 'score' => 70.50],
            ],
        ])->assertStatus(422);
        $this->assertDatabaseCount('exam_marks', 0);

        $this->actingAs($fx['teacherUserA'])->putJson("/api/teacher/examinations/{$paper->id}/marks", [
            'mode' => 'draft',
            'marks' => [
                ['student_profile_id' => $fx['student1']->id, 'score' => -1],
            ],
        ])->assertStatus(422);

        $this->actingAs($fx['teacherUserA'])->putJson("/api/teacher/examinations/{$paper->id}/marks", [
            'mode' => 'draft',
            'marks' => [
                ['student_profile_id' => $fx['student1']->id, 'score' => '55.125'],
            ],
        ])->assertStatus(422);

        // 2. Absent student WITH a numeric score is rejected (422)
        $this->actingAs($fx['teacherUserA'])->putJson("/api/teacher/examinations/{$paper->id}/marks", [
            'mode' => 'draft',
            'marks' => [
                ['student_profile_id' => $fx['student1']->id, 'score' => 40, 'is_absent' => true],
            ],
        ])->assertStatus(422);

        // 3. Ineligible student rejected (422)
        $this->actingAs($fx['teacherUserA'])->putJson("/api/teacher/examinations/{$paper->id}/marks", [
            'mode' => 'draft',
            'marks' => [
                ['student_profile_id' => $fx['deferredStudent']->id, 'score' => 50],
            ],
        ])->assertStatus(422);

        // 4. Duplicate student in payload rejected (422)
        $this->actingAs($fx['teacherUserA'])->putJson("/api/teacher/examinations/{$paper->id}/marks", [
            'mode' => 'draft',
            'marks' => [
                ['student_profile_id' => $fx['student1']->id, 'score' => 50],
                ['student_profile_id' => $fx['student1']->id, 'score' => 52],
            ],
        ])->assertStatus(422);

        // 5. Partial Draft Save succeeds cleanly & updates paper status to marks_entry
        $draftRes = $this->actingAs($fx['teacherUserA'])->putJson("/api/teacher/examinations/{$paper->id}/marks", [
            'mode' => 'draft',
            'marks' => [
                [
                    'student_profile_id' => $fx['student1']->id,
                    'score' => 61.5,
                    'is_absent' => false,
                    'irregularity_reported' => false,
                    'remarks' => 'Strong algorithm design',
                ],
                [
                    'student_profile_id' => $fx['student2']->id,
                    'score' => null,
                    'is_absent' => false,
                ],
            ],
        ])->assertOk();

        $this->assertSame('marks_entry', $draftRes->json('data.exam_paper.status'));
        $this->assertSame(1, $draftRes->json('data.marks_summary.entered_count'));
        $this->assertSame(2, $draftRes->json('data.marks_summary.eligible_count'));
        $this->assertSame(50, $draftRes->json('data.marks_summary.completion_percentage'));
        $this->assertDatabaseHas('exam_marks', [
            'exam_paper_id' => $paper->id,
            'student_profile_id' => $fx['student1']->id,
            'score' => '61.50',
            'max_score' => '70.00',
            'entry_status' => ExamMarkStatus::DRAFT->value,
            'entered_by' => $fx['teacherUserA']->id,
        ]);

        // 6. Final submit fails while student2 still has no score and is not absent (422)
        $this->actingAs($fx['teacherUserA'])->putJson("/api/teacher/examinations/{$paper->id}/marks", [
            'mode' => 'submitted',
            'marks' => [
                ['student_profile_id' => $fx['student1']->id, 'score' => 61.5],
            ],
        ])->assertStatus(422);

        // 7. Marking student2 as Absent + irregularity & Final Submitting transitions cleanly
        $submitRes = $this->actingAs($fx['teacherUserA'])->putJson("/api/teacher/examinations/{$paper->id}/marks", [
            'mode' => 'submitted',
            'marks' => [
                ['student_profile_id' => $fx['student1']->id, 'score' => 61.5, 'is_absent' => false],
                ['student_profile_id' => $fx['student2']->id, 'score' => null, 'is_absent' => true, 'irregularity_reported' => true, 'remarks' => 'Medical note verified'],
            ],
        ])->assertOk();

        $this->assertSame('submitted', $submitRes->json('data.exam_paper.status'));
        $this->assertSame(2, $submitRes->json('data.marks_summary.entered_count'));
        $this->assertSame(100, $submitRes->json('data.marks_summary.completion_percentage'));
        $this->assertSame(1, $submitRes->json('data.marks_summary.absent_count'));
        $this->assertSame(1, $submitRes->json('data.marks_summary.irregularity_count'));

        // 8. Lecturer cannot casually alter submitted marks afterwards
        $this->actingAs($fx['teacherUserA'])->putJson("/api/teacher/examinations/{$paper->id}/marks", [
            'mode' => 'draft',
            'marks' => [
                ['student_profile_id' => $fx['student1']->id, 'score' => 65],
            ],
        ])->assertStatus(422);
    }

    public function test_admin_registrar_oversight_lock_override_reopen_and_audit_trail(): void
    {
        $fx = $this->createMarksFixture();
        $paper = $fx['paper'];

        // Second incomplete paper for oversight filtering verification
        $paperIncomplete = ExamPaper::create([
            'reference_number' => 'EXM-2026-820002',
            'title' => 'Algorithms CAT Paper',
            'exam_period_id' => $fx['period']->id,
            'program_id' => $fx['programA']->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classA']->id,
            'exam_type' => ExamType::CAT->value,
            'exam_date' => '2026-04-17',
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'duration_minutes' => 60,
            'room_id' => $fx['room']->id,
            'max_score' => 30,
            'weight' => 30,
            'status' => ExamPaperStatus::APPROVED->value,
            'created_by' => $fx['registrar']->id,
            'updated_by' => $fx['registrar']->id,
        ]);

        // Submit paper 1 marks as lecturer
        $this->actingAs($fx['teacherUserA'])->putJson("/api/teacher/examinations/{$paper->id}/marks", [
            'mode' => 'submitted',
            'marks' => [
                ['student_profile_id' => $fx['student1']->id, 'score' => 60],
                ['student_profile_id' => $fx['student2']->id, 'score' => 48],
            ],
        ])->assertOk();

        // Admin oversight filter: incomplete_only=1 excludes submitted paper1 and includes incomplete paper2
        $incompleteList = $this->actingAs($fx['registrar'])
            ->getJson('/api/exam-papers?incomplete_only=1')
            ->assertOk()
            ->json('data');
        $incompleteIds = array_column($incompleteList, 'id');
        $this->assertContains($paperIncomplete->id, $incompleteIds);
        $this->assertNotContains($paper->id, $incompleteIds);

        // Registrar locks paper 1 marks cleanly
        $lockRes = $this->actingAs($fx['registrar'])
            ->postJson("/api/exam-papers/{$paper->id}/marks/lock")
            ->assertOk();
        $this->assertSame('locked', $lockRes->json('data.exam_paper.status'));
        $this->assertSame(2, $lockRes->json('data.marks_summary.locked_count'));

        // Registrar lacks examination.override_lock -> cannot reopen or override locked marks (403/422)
        $this->actingAs($fx['registrar'])
            ->postJson("/api/exam-papers/{$paper->id}/marks/reopen", ['reason' => 'Attempt reopen'])
            ->assertStatus(403);
        $this->actingAs($fx['registrar'])
            ->putJson("/api/exam-papers/{$paper->id}/marks", [
                'mode' => 'override',
                'override_reason' => 'Registrar attempt without perm',
                'marks' => [['student_profile_id' => $fx['student1']->id, 'score' => 64]],
            ])
            ->assertStatus(422);

        // Admin WITH examination.override_lock MUST still supply mandatory override_reason >= 5 chars
        $this->actingAs($fx['admin'])
            ->putJson("/api/exam-papers/{$paper->id}/marks", [
                'mode' => 'override',
                'override_reason' => 'no',
                'marks' => [['student_profile_id' => $fx['student1']->id, 'score' => 64]],
            ])
            ->assertStatus(422);

        // Authorized Admin override with reason succeeds and writes detailed audit diff
        $overrideRes = $this->actingAs($fx['admin'])
            ->putJson("/api/exam-papers/{$paper->id}/marks", [
                'mode' => 'override',
                'override_reason' => 'Remark verification approved by Academic Board #44',
                'marks' => [
                    ['student_profile_id' => $fx['student1']->id, 'score' => 64.5, 'remarks' => 'Corrected post-moderation'],
                ],
            ])
            ->assertOk();

        $this->assertSame('64.50', $overrideRes->json('data.candidates.0.score'));
        $this->assertSame('locked', $overrideRes->json('data.exam_paper.status'));

        $auditLog = AuditLog::where('auditable_type', ExamPaper::class)
            ->where('auditable_id', $paper->id)
            ->where('action', 'marks_override_correction')
            ->latest('id')
            ->first();
        $this->assertNotNull($auditLog);
        $this->assertSame('Remark verification approved by Academic Board #44', $auditLog->new_values['override_reason']);

        // Admin reopens locked paper cleanly
        $reopenRes = $this->actingAs($fx['admin'])
            ->postJson("/api/exam-papers/{$paper->id}/marks/reopen", [
                'reason' => 'Reopen for missing practical score adjustment',
            ])
            ->assertOk();
        $this->assertSame('marks_entry', $reopenRes->json('data.exam_paper.status'));
    }

    public function test_rbac_teacher_isolation_cancelled_paper_block_and_student_privacy(): void
    {
        $fx = $this->createMarksFixture();
        $paper = $fx['paper'];

        // 1. Unauthenticated blocked
        $this->getJson("/api/exam-papers/{$paper->id}/candidates")->assertStatus(401);
        $this->getJson("/api/teacher/examinations/{$paper->id}/candidates")->assertStatus(401);

        // 2. Student, Finance Officer, Admissions Officer strictly 403 across all marks/candidate endpoints
        foreach ([$fx['studentUser1'], $fx['finance'], $fx['admissions']] as $unauthorized) {
            $this->actingAs($unauthorized)->getJson("/api/exam-papers/{$paper->id}/candidates")->assertStatus(403);
            $this->actingAs($unauthorized)->putJson("/api/exam-papers/{$paper->id}/marks", ['mode' => 'draft', 'marks' => []])->assertStatus(403);
            $this->actingAs($unauthorized)->postJson("/api/exam-papers/{$paper->id}/marks/lock")->assertStatus(403);
            $this->actingAs($unauthorized)->postJson("/api/exam-papers/{$paper->id}/marks/reopen", ['reason' => 'Testing'])->assertStatus(403);
            $this->actingAs($unauthorized)->getJson("/api/teacher/examinations/{$paper->id}/candidates")->assertStatus(403);
            $this->actingAs($unauthorized)->putJson("/api/teacher/examinations/{$paper->id}/marks", ['mode' => 'draft', 'marks' => []])->assertStatus(403);
        }

        // 3. Teacher B (not assigned to unit1 and not invigilator) strictly 403
        $this->actingAs($fx['teacherUserB'])->getJson("/api/teacher/examinations/{$paper->id}/candidates")->assertStatus(403);
        $this->actingAs($fx['teacherUserB'])->putJson("/api/teacher/examinations/{$paper->id}/marks", ['mode' => 'draft', 'marks' => []])->assertStatus(403);

        // 4. Draft mark entry does NOT leak into Student Portal examination schedule
        $this->actingAs($fx['teacherUserA'])->putJson("/api/teacher/examinations/{$paper->id}/marks", [
            'mode' => 'draft',
            'marks' => [['student_profile_id' => $fx['student1']->id, 'score' => 59]],
        ])->assertOk();

        $studentSched = $this->actingAs($fx['studentUser1'])->getJson('/api/student/examinations')->assertOk();
        $firstExam = $studentSched->json('data.examinations.0');
        $this->assertNotNull($firstExam);
        $this->assertArrayNotHasKey('score', $firstExam);
        $this->assertArrayNotHasKey('marks', $firstExam);
        $this->assertArrayNotHasKey('marks_summary', $firstExam);

        // 5. Deactivating Teacher A's assignment revokes marks access immediately
        $fx['assignmentA']->update(['status' => TeacherAssignmentStatus::INACTIVE->value]);
        $this->actingAs($fx['teacherUserA'])->getJson("/api/teacher/examinations/{$paper->id}/candidates")->assertStatus(403);

        // 6. Explicitly cancelled exam paper blocks marks entry even by Admin
        $paper->update(['status' => ExamPaperStatus::CANCELLED->value, 'cancellation_reason' => 'Postponed']);
        $this->actingAs($fx['admin'])->putJson("/api/exam-papers/{$paper->id}/marks", [
            'mode' => 'draft',
            'marks' => [['student_profile_id' => $fx['student1']->id, 'score' => 55]],
        ])->assertStatus(422);

        // 7. Soft-deleted exam_mark restores cleanly on re-entry without unique violation
        $activePaper = ExamPaper::create([
            'reference_number' => 'EXM-2026-820009',
            'title' => 'Restored Mark Paper',
            'exam_period_id' => $fx['period']->id,
            'program_id' => $fx['programA']->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classA']->id,
            'exam_type' => ExamType::CAT->value,
            'exam_date' => '2026-04-22',
            'max_score' => 50,
            'weight' => 30,
            'status' => ExamPaperStatus::SCHEDULED->value,
            'created_by' => $fx['admin']->id,
        ]);
        $soft = ExamMark::create(['exam_paper_id' => $activePaper->id, 'student_profile_id' => $fx['student1']->id, 'score' => 20]);
        $soft->delete();

        $this->actingAs($fx['admin'])->putJson("/api/exam-papers/{$activePaper->id}/marks", [
            'mode' => 'draft',
            'marks' => [['student_profile_id' => $fx['student1']->id, 'score' => 42.5]],
        ])->assertOk();
        $this->assertDatabaseHas('exam_marks', [
            'exam_paper_id' => $activePaper->id,
            'student_profile_id' => $fx['student1']->id,
            'score' => '42.50',
            'deleted_at' => null,
        ]);

        // Clear permission cache check sanity (not leaked)
        Cache::flush();
        $this->assertTrue(Permission::where('slug', 'examinations.enter_marks')->exists());
    }
}
