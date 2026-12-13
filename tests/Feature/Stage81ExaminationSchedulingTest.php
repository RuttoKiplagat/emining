<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ExamPaperStatus;
use App\Enums\ExamPeriodStatus;
use App\Enums\ExamType;
use App\Enums\TeacherAssignmentStatus;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\ClassGroup;
use App\Models\Department;
use App\Models\ExamPaper;
use App\Models\ExamPeriod;
use App\Models\Invoice;
use App\Models\Program;
use App\Models\Role;
use App\Models\Room;
use App\Models\Semester;
use App\Models\StudentProfile;
use App\Models\TeacherAssignment;
use App\Models\TeacherProfile;
use App\Models\TimetableEntry;
use App\Models\Unit;
use App\Models\UnitRegistration;
use App\Models\UnitRegistrationItem;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Stage81ExaminationSchedulingTest extends TestCase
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
            'email' => strtolower($username).'@stage81.test',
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
    protected function createSchedulingFixture(): array
    {
        $superAdmin = $this->createRoleUser('super_admin', 'S81_SUPER');
        $admin = $this->createRoleUser('admin', 'S81_ADMIN');
        $registrar = $this->createRoleUser('registrar', 'S81_REGISTRAR');
        $admissions = $this->createRoleUser('admissions_officer', 'S81_ADMISSIONS');
        $finance = $this->createRoleUser('finance_officer', 'S81_FINANCE');

        $dept = Department::factory()->create(['code' => 'S81-DEPT', 'name' => 'School of Engineering', 'is_active' => true]);
        $ay1 = AcademicYear::factory()->create(['code' => 'S81-2026', 'name' => '2026/2027', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true, 'is_current' => true]);
        $ay2 = AcademicYear::factory()->create(['code' => 'S81-2027', 'name' => '2027/2028', 'start_date' => '2027-01-01', 'end_date' => '2027-12-31', 'is_active' => true, 'is_current' => false]);
        $sem1 = Semester::factory()->create(['academic_year_id' => $ay1->id, 'code' => 'S81-SEM1', 'name' => 'Semester 1', 'start_date' => '2026-01-05', 'end_date' => '2026-05-30', 'is_active' => true, 'is_current' => true]);
        $sem2 = Semester::factory()->create(['academic_year_id' => $ay2->id, 'code' => 'S81-SEM2', 'name' => 'Semester 1 (Next Year)', 'start_date' => '2027-01-05', 'end_date' => '2027-05-30', 'is_active' => true]);

        $programA = Program::factory()->create(['department_id' => $dept->id, 'code' => 'S81-PA', 'name' => 'Diploma in Software Systems', 'is_active' => true]);
        $programB = Program::factory()->create(['department_id' => $dept->id, 'code' => 'S81-PB', 'name' => 'Certificate in Networking', 'is_active' => true]);

        $unit1 = Unit::factory()->create(['department_id' => $dept->id, 'code' => 'S81-CSC101', 'name' => 'Structured Programming', 'is_active' => true]);
        $unit2 = Unit::factory()->create(['department_id' => $dept->id, 'code' => 'S81-MAT101', 'name' => 'Engineering Mathematics', 'is_active' => true]);
        $unit3 = Unit::factory()->create(['department_id' => $dept->id, 'code' => 'S81-NET101', 'name' => 'Computer Networks', 'is_active' => true]);
        $unit4 = Unit::factory()->create(['department_id' => $dept->id, 'code' => 'S81-SEC101', 'name' => 'Information Security', 'is_active' => true]);

        $programA->units()->attach($unit1->id, ['academic_year_level' => 1, 'semester_number' => 1, 'is_core' => true]);
        $programB->units()->attach($unit3->id, ['academic_year_level' => 1, 'semester_number' => 1, 'is_core' => true]);

        $classA = ClassGroup::factory()->create([
            'code' => 'S81-CLSA',
            'name' => 'Software Cohort A',
            'program_id' => $programA->id,
            'academic_year_id' => $ay1->id,
            'semester_id' => $sem1->id,
            'is_active' => true,
        ]);
        $classB = ClassGroup::factory()->create([
            'code' => 'S81-CLSB',
            'name' => 'Networking Cohort B',
            'program_id' => $programB->id,
            'academic_year_id' => $ay1->id,
            'semester_id' => $sem1->id,
            'is_active' => true,
        ]);

        $roomA = Room::create(['name' => 'S81 Main Hall', 'capacity' => 80, 'type' => 'lecture', 'is_active' => true]);
        $roomB = Room::create(['name' => 'S81 Lab 2', 'capacity' => 40, 'type' => 'laboratory', 'is_active' => true]);
        $roomInactive = Room::create(['name' => 'S81 Closed Wing', 'capacity' => 30, 'type' => 'lecture', 'is_active' => false]);

        $teacherUserA = $this->createRoleUser('teacher', 'S81_TEACH_A');
        $teacherA = TeacherProfile::factory()->create([
            'user_id' => $teacherUserA->id,
            'employee_number' => 'STF/S81/001',
            'first_name' => 'Alice',
            'last_name' => 'Wanjiku',
            'status' => 'active',
        ]);

        $teacherUserB = $this->createRoleUser('teacher', 'S81_TEACH_B');
        $teacherB = TeacherProfile::factory()->create([
            'user_id' => $teacherUserB->id,
            'employee_number' => 'STF/S81/002',
            'first_name' => 'Brian',
            'last_name' => 'Kiprotich',
            'status' => 'active',
        ]);

        $studentUserA = $this->createRoleUser('student', 'S81_STU_A');
        $studentA = StudentProfile::factory()->create([
            'user_id' => $studentUserA->id,
            'program_id' => $programA->id,
            'admission_number' => 'EMI/S81/001',
            'first_name' => 'Grace',
            'last_name' => 'Mutua',
            'status' => 'active',
        ]);
        $classA->students()->attach($studentA->id, ['status' => 'active']);

        $studentUserB = $this->createRoleUser('student', 'S81_STU_B');
        $studentB = StudentProfile::factory()->create([
            'user_id' => $studentUserB->id,
            'program_id' => $programB->id,
            'admission_number' => 'EMI/S81/002',
            'first_name' => 'David',
            'last_name' => 'Otieno',
            'status' => 'active',
        ]);
        $classB->students()->attach($studentB->id, ['status' => 'active']);

        // Student A takes unit1 & unit2; Student B takes unit3
        $regA = UnitRegistration::create([
            'student_profile_id' => $studentA->id,
            'academic_year_id' => $ay1->id,
            'semester_id' => $sem1->id,
            'status' => 'approved',
        ]);
        UnitRegistrationItem::create(['unit_registration_id' => $regA->id, 'unit_id' => $unit1->id, 'status' => 'enrolled']);
        UnitRegistrationItem::create(['unit_registration_id' => $regA->id, 'unit_id' => $unit2->id, 'status' => 'enrolled']);

        $regB = UnitRegistration::create([
            'student_profile_id' => $studentB->id,
            'academic_year_id' => $ay1->id,
            'semester_id' => $sem1->id,
            'status' => 'approved',
        ]);
        UnitRegistrationItem::create(['unit_registration_id' => $regB->id, 'unit_id' => $unit3->id, 'status' => 'enrolled']);

        // Teacher A actively teaches unit1 (classA) and unit4 (classB)
        TeacherAssignment::create([
            'teacher_profile_id' => $teacherA->id,
            'unit_id' => $unit1->id,
            'class_group_id' => $classA->id,
            'academic_year_id' => $ay1->id,
            'semester_id' => $sem1->id,
            'status' => TeacherAssignmentStatus::ACTIVE->value,
        ]);

        return compact(
            'superAdmin', 'admin', 'registrar', 'admissions', 'finance',
            'ay1', 'ay2', 'sem1', 'sem2', 'programA', 'programB',
            'unit1', 'unit2', 'unit3', 'unit4', 'classA', 'classB',
            'roomA', 'roomB', 'roomInactive',
            'teacherUserA', 'teacherA', 'teacherUserB', 'teacherB',
            'studentUserA', 'studentA', 'studentUserB', 'studentB'
        );
    }

    public function test_exam_period_and_paper_creation_metadata_types_and_unique_references(): void
    {
        $fx = $this->createSchedulingFixture();

        // Period validation: semester must belong to academic_year and end >= start
        $this->actingAs($fx['registrar'])->postJson('/api/exam-periods', [
            'name' => 'Mismatched Term Period',
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem2']->id,
            'start_date' => '2026-04-10',
            'end_date' => '2026-04-20',
        ])->assertStatus(422)->assertJsonValidationErrors('semester_id');

        $this->actingAs($fx['registrar'])->postJson('/api/exam-periods', [
            'name' => 'Backwards Dates Period',
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'start_date' => '2026-04-20',
            'end_date' => '2026-04-10',
        ])->assertStatus(422)->assertJsonValidationErrors('end_date');

        // Valid exam period creation & auto code generation
        $periodRes = $this->actingAs($fx['registrar'])->postJson('/api/exam-periods', [
            'name' => 'Semester 1 Examinations',
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'start_date' => '2026-04-15',
            'end_date' => '2026-04-30',
            'description' => 'Main end of term exam window',
            'status' => 'scheduled',
        ])->assertStatus(201);

        $periodId = (int) $periodRes->json('data.id');
        $this->assertStringStartsWith('EXMP-2026-', (string) $periodRes->json('data.code'));

        // All 5 required exam types + academic metadata + zero auto invoice creation
        foreach ([
            [ExamType::CAT->value, '2026-04-16', '08:00', '09:00', $fx['unit1']->id, $fx['classA']->id, $fx['roomA']->id],
            [ExamType::MID_SEMESTER->value, '2026-04-17', '09:00', '11:00', $fx['unit1']->id, $fx['classA']->id, $fx['roomA']->id],
            [ExamType::END_OF_SEMESTER->value, '2026-04-18', '09:00', '11:00', $fx['unit1']->id, $fx['classA']->id, $fx['roomA']->id],
            [ExamType::SUPPLEMENTARY->value, '2026-04-19', '14:00', '16:00', $fx['unit1']->id, $fx['classA']->id, $fx['roomA']->id],
            [ExamType::SPECIAL->value, '2026-04-20', '14:00', '16:00', $fx['unit3']->id, $fx['classB']->id, $fx['roomB']->id],
        ] as [$type, $date, $start, $end, $unitId, $classId, $roomId]) {
            $paperRes = $this->actingAs($fx['registrar'])->postJson('/api/exam-papers', [
                'exam_period_id' => $periodId,
                'unit_id' => $unitId,
                'class_group_id' => $classId,
                'exam_type' => $type,
                'exam_date' => $date,
                'start_time' => $start,
                'end_time' => $end,
                'room_id' => $roomId,
                'invigilator_id' => $fx['teacherB']->id,
                'max_score' => 70,
                'weight' => 70,
                'instructions' => 'No programmable calculators.',
                'status' => ExamPaperStatus::SCHEDULED->value,
            ])->assertStatus(201);

            $this->assertStringStartsWith('EXM-2026-', (string) $paperRes->json('data.reference_number'));
            $this->assertSame($type, $paperRes->json('data.exam_type'));
            $this->assertSame(1, (int) $paperRes->json('data.academic_level'));
        }

        // Duplicate reference_number rejected 422
        $firstRef = ExamPaper::orderBy('id')->firstOrFail()->reference_number;
        $this->actingAs($fx['admin'])->postJson('/api/exam-papers', [
            'reference_number' => $firstRef,
            'exam_period_id' => $periodId,
            'unit_id' => $fx['unit2']->id,
            'exam_type' => ExamType::CAT->value,
            'max_score' => 30,
            'weight' => 30,
            'status' => 'draft',
        ])->assertStatus(422)->assertJsonValidationErrors('reference_number');

        // Duplicate active (period, unit, type, cohort) rejected 422
        $this->actingAs($fx['admin'])->postJson('/api/exam-papers', [
            'exam_period_id' => $periodId,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classA']->id,
            'exam_type' => ExamType::END_OF_SEMESTER->value,
            'exam_date' => '2026-04-21',
            'start_time' => '09:00',
            'end_time' => '11:00',
            'room_id' => $fx['roomA']->id,
            'max_score' => 70,
            'weight' => 70,
            'status' => 'scheduled',
        ])->assertStatus(422)->assertJsonValidationErrors('unit_id');

        // Zero invoices generated automatically by exam scheduling
        $this->assertSame(0, Invoice::count());

        // Audit logs created cleanly
        $this->assertTrue(AuditLog::where('auditable_type', ExamPeriod::class)->where('action', 'created')->exists());
        $this->assertTrue(AuditLog::where('auditable_type', ExamPaper::class)->where('action', 'created')->exists());
    }

    public function test_scheduling_prevents_invalid_times_outside_period_inactive_entities_and_all_conflicts(): void
    {
        $fx = $this->createSchedulingFixture();

        $period = ExamPeriod::create([
            'name' => 'April Assessment Window',
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'start_date' => '2026-04-10',
            'end_date' => '2026-04-20',
            'status' => ExamPeriodStatus::SCHEDULED->value,
        ]);

        // Inactive room, inactive unit, mismatched class_group -> program, and outside period rejected 422
        $this->actingAs($fx['admin'])->postJson('/api/exam-papers', [
            'exam_period_id' => $period->id,
            'unit_id' => $fx['unit1']->id,
            'exam_date' => '2026-04-25', // outside period
            'start_time' => '09:00',
            'end_time' => '11:00',
            'room_id' => $fx['roomA']->id,
            'max_score' => 70,
            'weight' => 70,
            'status' => 'scheduled',
        ])->assertStatus(422)->assertJsonValidationErrors('exam_date');

        $this->actingAs($fx['admin'])->postJson('/api/exam-papers', [
            'exam_period_id' => $period->id,
            'unit_id' => $fx['unit1']->id,
            'exam_date' => '2026-04-12',
            'start_time' => '11:00',
            'end_time' => '09:00', // end before start
            'room_id' => $fx['roomA']->id,
            'max_score' => 70,
            'weight' => 70,
            'status' => 'scheduled',
        ])->assertStatus(422)->assertJsonValidationErrors('end_time');

        $this->actingAs($fx['admin'])->postJson('/api/exam-papers', [
            'exam_period_id' => $period->id,
            'unit_id' => $fx['unit1']->id,
            'exam_date' => '2026-04-12',
            'start_time' => '09:00',
            'end_time' => '11:00',
            'room_id' => $fx['roomInactive']->id,
            'max_score' => 70,
            'weight' => 70,
            'status' => 'scheduled',
        ])->assertStatus(422)->assertJsonValidationErrors('room_id');

        $this->actingAs($fx['admin'])->postJson('/api/exam-papers', [
            'exam_period_id' => $period->id,
            'unit_id' => $fx['unit1']->id,
            'program_id' => $fx['programB']->id,
            'class_group_id' => $fx['classA']->id, // belongs to programA!
            'max_score' => 70,
            'weight' => 70,
            'status' => 'draft',
        ])->assertStatus(422)->assertJsonValidationErrors('class_group_id');

        $inactiveUnit = Unit::factory()->create(['is_active' => false]);
        $this->actingAs($fx['admin'])->postJson('/api/exam-papers', [
            'exam_period_id' => $period->id,
            'unit_id' => $inactiveUnit->id,
            'max_score' => 70,
            'weight' => 70,
            'status' => 'draft',
        ])->assertStatus(422)->assertJsonValidationErrors('unit_id');

        // Schedule baseline exam: Unit1 (Class A, Room A, 2026-04-12 09:00-11:00, taught by Teacher A, invigilated by Teacher A)
        $basePaperRes = $this->actingAs($fx['registrar'])->postJson('/api/exam-papers', [
            'exam_period_id' => $period->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classA']->id,
            'exam_type' => ExamType::END_OF_SEMESTER->value,
            'exam_date' => '2026-04-12',
            'start_time' => '09:00',
            'end_time' => '11:00',
            'room_id' => $fx['roomA']->id,
            'invigilator_id' => $fx['teacherA']->id,
            'max_score' => 70,
            'weight' => 70,
            'status' => 'scheduled',
        ])->assertStatus(201);
        $basePaperId = (int) $basePaperRes->json('data.id');

        // Shrinking exam period bounds past already scheduled paper fails 422
        $this->actingAs($fx['registrar'])->putJson("/api/exam-periods/{$period->id}", [
            'start_date' => '2026-04-15',
            'end_date' => '2026-04-20',
        ])->assertStatus(422)->assertJsonValidationErrors('start_date');

        // 1. Room conflict (different cohort, different unit, same Room A overlapping 10:00-12:00)
        $this->actingAs($fx['registrar'])->postJson('/api/exam-papers', [
            'exam_period_id' => $period->id,
            'unit_id' => $fx['unit3']->id,
            'class_group_id' => $fx['classB']->id,
            'exam_type' => ExamType::END_OF_SEMESTER->value,
            'exam_date' => '2026-04-12',
            'start_time' => '10:00',
            'end_time' => '12:00',
            'room_id' => $fx['roomA']->id,
            'invigilator_id' => $fx['teacherB']->id,
            'max_score' => 70,
            'weight' => 70,
            'status' => 'scheduled',
        ])->assertStatus(422)->assertJsonValidationErrors('room_id');

        // 2. Teacher/Invigilator conflict (Room B free, Class B free, Unit 3 free, but invigilator Teacher A overlapping!)
        $this->actingAs($fx['registrar'])->postJson('/api/exam-papers', [
            'exam_period_id' => $period->id,
            'unit_id' => $fx['unit3']->id,
            'class_group_id' => $fx['classB']->id,
            'exam_type' => ExamType::END_OF_SEMESTER->value,
            'exam_date' => '2026-04-12',
            'start_time' => '10:00',
            'end_time' => '12:00',
            'room_id' => $fx['roomB']->id,
            'invigilator_id' => $fx['teacherA']->id,
            'max_score' => 70,
            'weight' => 70,
            'status' => 'scheduled',
        ])->assertStatus(422)->assertJsonValidationErrors('invigilator_id');

        // 3. Assigned Subject Lecturer TeacherAssignment conflict even when invigilator_id is omitted
        $taUnit4 = TeacherAssignment::create([
            'teacher_profile_id' => $fx['teacherA']->id,
            'unit_id' => $fx['unit4']->id,
            'class_group_id' => $fx['classB']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => TeacherAssignmentStatus::ACTIVE->value,
        ]);
        $this->actingAs($fx['registrar'])->postJson('/api/exam-papers', [
            'exam_period_id' => $period->id,
            'unit_id' => $fx['unit4']->id,
            'class_group_id' => $fx['classB']->id,
            'exam_type' => ExamType::END_OF_SEMESTER->value,
            'exam_date' => '2026-04-12',
            'start_time' => '09:30',
            'end_time' => '10:30',
            'room_id' => $fx['roomB']->id,
            'max_score' => 70,
            'weight' => 70,
            'status' => 'scheduled',
        ])->assertStatus(422)->assertJsonValidationErrors('start_time');

        // Deactivate taUnit4 so Teacher A no longer blocks unit4, then Cohort & Student conflict checks fire cleanly:
        $taUnit4->update(['status' => TeacherAssignmentStatus::INACTIVE->value]);

        // 4. Same cohort overlap (Class A, Room B, Unit 2 overlapping)
        $this->actingAs($fx['registrar'])->postJson('/api/exam-papers', [
            'exam_period_id' => $period->id,
            'unit_id' => $fx['unit2']->id,
            'class_group_id' => $fx['classA']->id,
            'exam_type' => ExamType::END_OF_SEMESTER->value,
            'exam_date' => '2026-04-12',
            'start_time' => '10:00',
            'end_time' => '12:00',
            'room_id' => $fx['roomB']->id,
            'invigilator_id' => $fx['teacherB']->id,
            'max_score' => 70,
            'weight' => 70,
            'status' => 'scheduled',
        ])->assertStatus(422)->assertJsonValidationErrors('class_group_id');

        // 5. Same registered student overlap even with class_group_id = null (Student A registered for both Unit 1 & Unit 2)
        $this->actingAs($fx['registrar'])->postJson('/api/exam-papers', [
            'exam_period_id' => $period->id,
            'unit_id' => $fx['unit2']->id,
            'exam_type' => ExamType::END_OF_SEMESTER->value,
            'exam_date' => '2026-04-12',
            'start_time' => '10:00',
            'end_time' => '12:00',
            'room_id' => $fx['roomB']->id,
            'invigilator_id' => $fx['teacherB']->id,
            'max_score' => 70,
            'weight' => 70,
            'status' => 'scheduled',
        ])->assertStatus(422)->assertJsonValidationErrors('start_time');

        // Exact boundary back-to-back in Room A (11:00-13:00) for unrelated Unit 3 & Class B SUCCEEDS!
        $this->actingAs($fx['registrar'])->postJson('/api/exam-papers', [
            'exam_period_id' => $period->id,
            'unit_id' => $fx['unit3']->id,
            'class_group_id' => $fx['classB']->id,
            'exam_type' => ExamType::END_OF_SEMESTER->value,
            'exam_date' => '2026-04-12',
            'start_time' => '11:00',
            'end_time' => '13:00',
            'room_id' => $fx['roomA']->id,
            'invigilator_id' => $fx['teacherB']->id,
            'max_score' => 70,
            'weight' => 70,
            'status' => 'scheduled',
        ])->assertStatus(201);

        // TimetableEntry type='exam' on Sunday (2026-04-12 is Sunday = dayOfWeekIso 7) blocks Room B at 14:00-16:00
        $taForTt = TeacherAssignment::where('teacher_profile_id', $fx['teacherA']->id)->where('status', 'active')->firstOrFail();
        TimetableEntry::create([
            'teacher_assignment_id' => $taForTt->id,
            'room_id' => $fx['roomB']->id,
            'day_of_week' => 7,
            'start_time' => '14:00:00',
            'end_time' => '16:00:00',
            'type' => 'exam',
        ]);
        $this->actingAs($fx['registrar'])->postJson('/api/exam-papers', [
            'exam_period_id' => $period->id,
            'unit_id' => $fx['unit4']->id,
            'class_group_id' => $fx['classB']->id,
            'exam_type' => ExamType::CAT->value,
            'exam_date' => '2026-04-12',
            'start_time' => '14:30',
            'end_time' => '15:30',
            'room_id' => $fx['roomB']->id,
            'max_score' => 30,
            'weight' => 30,
            'status' => 'scheduled',
        ])->assertStatus(422)->assertJsonValidationErrors('room_id');

        // Updating basePaper works cleanly on same record without self-conflict
        $this->actingAs($fx['registrar'])->putJson("/api/exam-papers/{$basePaperId}", [
            'instructions' => 'Updated hall instructions.',
        ])->assertOk();
    }

    public function test_controlled_lifecycle_transitions_and_terminal_audit_protection(): void
    {
        $fx = $this->createSchedulingFixture();

        $period = ExamPeriod::create([
            'name' => 'Lifecycle Period',
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'start_date' => '2026-04-10',
            'end_date' => '2026-04-20',
            'status' => ExamPeriodStatus::SCHEDULED->value,
        ]);

        // Create Draft without room/date yet
        $draftRes = $this->actingAs($fx['registrar'])->postJson('/api/exam-papers', [
            'exam_period_id' => $period->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classA']->id,
            'exam_type' => ExamType::MID_SEMESTER->value,
            'max_score' => 40,
            'weight' => 20,
            'status' => 'draft',
        ])->assertStatus(201);
        $paperId = (int) $draftRes->json('data.id');

        // Cannot transition draft directly to scheduled or approved without date/time/room
        $this->actingAs($fx['registrar'])->postJson("/api/exam-papers/{$paperId}/transition", [
            'status' => 'scheduled',
        ])->assertStatus(422);

        $this->actingAs($fx['registrar'])->postJson("/api/exam-papers/{$paperId}/transition", [
            'status' => 'completed',
        ])->assertStatus(422)->assertJsonValidationErrors('status');

        // Assign slot & schedule cleanly -> approve -> in_progress -> completed
        $this->actingAs($fx['registrar'])->putJson("/api/exam-papers/{$paperId}", [
            'exam_date' => '2026-04-14',
            'start_time' => '09:00',
            'end_time' => '11:00',
            'room_id' => $fx['roomA']->id,
            'status' => 'scheduled',
        ])->assertOk()->assertJsonPath('data.status', 'scheduled');

        $this->actingAs($fx['registrar'])->postJson("/api/exam-papers/{$paperId}/transition", ['status' => 'approved'])
            ->assertOk()->assertJsonPath('data.status', 'approved');

        // Casual schedule mutation on approved paper blocked for registrar without override_lock
        $this->actingAs($fx['registrar'])->putJson("/api/exam-papers/{$paperId}", [
            'exam_date' => '2026-04-15',
        ])->assertStatus(422)->assertJsonValidationErrors('status');

        $this->actingAs($fx['registrar'])->postJson("/api/exam-papers/{$paperId}/transition", ['status' => 'in_progress'])
            ->assertOk()->assertJsonPath('data.status', 'in_progress');

        $this->actingAs($fx['registrar'])->postJson("/api/exam-papers/{$paperId}/transition", ['status' => 'completed'])
            ->assertOk()->assertJsonPath('data.status', 'completed');

        // Completed paper cannot revert to draft/scheduled/cancelled even for admin without explicit override? Wait: registrar has no override_lock
        $this->actingAs($fx['registrar'])->putJson("/api/exam-papers/{$paperId}", ['status' => 'draft'])
            ->assertStatus(422)->assertJsonValidationErrors('status');
        $this->actingAs($fx['registrar'])->postJson("/api/exam-papers/{$paperId}/transition", ['status' => 'scheduled'])
            ->assertStatus(422)->assertJsonValidationErrors('status');

        // Cancellation requires reason and frees room/time slot for another paper
        $paper2Res = $this->actingAs($fx['registrar'])->postJson('/api/exam-papers', [
            'exam_period_id' => $period->id,
            'unit_id' => $fx['unit3']->id,
            'class_group_id' => $fx['classB']->id,
            'exam_type' => ExamType::END_OF_SEMESTER->value,
            'exam_date' => '2026-04-16',
            'start_time' => '09:00',
            'end_time' => '11:00',
            'room_id' => $fx['roomA']->id,
            'invigilator_id' => $fx['teacherB']->id,
            'max_score' => 70,
            'weight' => 70,
            'status' => 'scheduled',
        ])->assertStatus(201);
        $paper2Id = (int) $paper2Res->json('data.id');

        $this->actingAs($fx['registrar'])->postJson("/api/exam-papers/{$paper2Id}/transition", [
            'status' => 'cancelled',
            'reason' => '',
        ])->assertStatus(422)->assertJsonValidationErrors('reason');

        $this->actingAs($fx['registrar'])->postJson("/api/exam-papers/{$paper2Id}/transition", [
            'status' => 'cancelled',
            'reason' => 'Venue maintenance clash resolved by rescheduling.',
        ])->assertOk()->assertJsonPath('data.status', 'cancelled');

        // Cancelled paper cannot be restored or edited by registrar
        $this->actingAs($fx['registrar'])->postJson("/api/exam-papers/{$paper2Id}/transition", [
            'status' => 'scheduled',
        ])->assertStatus(422)->assertJsonValidationErrors('status');

        // Freed slot (2026-04-16 09:00-11:00 Room A) can now be booked cleanly!
        $this->actingAs($fx['registrar'])->postJson('/api/exam-papers', [
            'exam_period_id' => $period->id,
            'unit_id' => $fx['unit3']->id,
            'class_group_id' => $fx['classB']->id,
            'exam_type' => ExamType::END_OF_SEMESTER->value,
            'exam_date' => '2026-04-16',
            'start_time' => '09:00',
            'end_time' => '11:00',
            'room_id' => $fx['roomA']->id,
            'invigilator_id' => $fx['teacherB']->id,
            'max_score' => 70,
            'weight' => 70,
            'status' => 'scheduled',
        ])->assertStatus(201);

        $this->assertTrue(AuditLog::where('auditable_type', ExamPaper::class)->where('auditable_id', $paper2Id)->where('action', 'status_transition')->exists());
    }

    public function test_seven_role_rbac_teacher_invigilator_scoping_and_student_schedule_isolation(): void
    {
        $fx = $this->createSchedulingFixture();

        $period = ExamPeriod::create([
            'name' => 'End Term May 2026',
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'start_date' => '2026-05-01',
            'end_date' => '2026-05-20',
            'status' => ExamPeriodStatus::SCHEDULED->value,
        ]);

        // Scheduled exam for Unit 1 (Class A, taught by Teacher A, invigilated by Teacher B)
        $paperUnit1 = $this->actingAs($fx['admin'])->postJson('/api/exam-papers', [
            'exam_period_id' => $period->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classA']->id,
            'exam_type' => ExamType::END_OF_SEMESTER->value,
            'exam_date' => '2026-05-05',
            'start_time' => '09:00',
            'end_time' => '11:00',
            'room_id' => $fx['roomA']->id,
            'invigilator_id' => $fx['teacherB']->id,
            'max_score' => 70,
            'weight' => 70,
            'instructions' => 'Bring student ID.',
            'status' => 'approved',
        ])->assertStatus(201)->json('data');

        // Draft exam for Unit 2 (must stay hidden from both teachers & students!)
        $paperDraft = $this->actingAs($fx['admin'])->postJson('/api/exam-papers', [
            'exam_period_id' => $period->id,
            'unit_id' => $fx['unit2']->id,
            'class_group_id' => $fx['classA']->id,
            'exam_type' => ExamType::CAT->value,
            'max_score' => 30,
            'weight' => 30,
            'status' => 'draft',
        ])->assertStatus(201)->json('data');

        // Scheduled exam for Unit 3 (Class B - Student B's unit, NOT Student A or Teacher A)
        $paperUnit3 = $this->actingAs($fx['admin'])->postJson('/api/exam-papers', [
            'exam_period_id' => $period->id,
            'unit_id' => $fx['unit3']->id,
            'class_group_id' => $fx['classB']->id,
            'exam_type' => ExamType::END_OF_SEMESTER->value,
            'exam_date' => '2026-05-06',
            'start_time' => '09:00',
            'end_time' => '11:00',
            'room_id' => $fx['roomB']->id,
            'max_score' => 70,
            'weight' => 70,
            'status' => 'scheduled',
        ])->assertStatus(201)->json('data');

        // Unauthenticated requests blocked (forget Sanctum/test guard from setup calls)
        $this->app->make('auth')->forgetGuards();
        $this->getJson('/api/exam-periods')->assertStatus(401);
        $this->getJson('/api/exam-papers')->assertStatus(401);
        $this->getJson('/api/teacher/examinations')->assertStatus(401);
        $this->getJson('/api/student/examinations')->assertStatus(401);

        // Unauthorized roles blocked 403
        foreach ([$fx['admissions'], $fx['finance'], $fx['studentUserA']] as $unauthorizedUser) {
            $this->actingAs($unauthorizedUser)->getJson('/api/exam-periods')->assertStatus(403);
            $this->actingAs($unauthorizedUser)->getJson('/api/exam-papers')->assertStatus(403);
            $this->actingAs($unauthorizedUser)->getJson('/api/exam-papers/lookups')->assertStatus(403);
            $this->actingAs($unauthorizedUser)->postJson('/api/exam-papers', [])->assertStatus(403);
            $this->actingAs($unauthorizedUser)->getJson('/api/teacher/examinations')->assertStatus(403);
        }

        // Teachers & staff blocked from /api/student/examinations
        foreach ([$fx['superAdmin'], $fx['admin'], $fx['registrar'], $fx['teacherUserA']] as $nonStudent) {
            $this->actingAs($nonStudent)->getJson('/api/student/examinations')->assertStatus(403);
        }

        // Teacher cannot mutate admin exam scheduling endpoints (returns 403 before 422)
        $this->actingAs($fx['teacherUserA'])->postJson('/api/exam-periods', [])->assertStatus(403);
        $this->actingAs($fx['teacherUserA'])->postJson('/api/exam-papers', [])->assertStatus(403);
        $this->actingAs($fx['teacherUserA'])->postJson("/api/exam-papers/{$paperUnit1['id']}/transition", ['status' => 'cancelled'])->assertStatus(403);

        // Teacher A sees only Unit 1 (assigned subject lecturer) & NOT draft or Unit 3, and gets PII redacted on detail view
        $tARes = $this->actingAs($fx['teacherUserA'])->getJson('/api/teacher/examinations')->assertOk();
        $this->assertCount(1, $tARes->json('data.examinations'));
        $this->assertSame($paperUnit1['reference_number'], $tARes->json('data.examinations.0.reference_number'));
        $this->assertContains('Subject Lecturer', $tARes->json('data.examinations.0.roles'));

        $tAPaperShow = $this->actingAs($fx['teacherUserA'])->getJson("/api/exam-papers/{$paperUnit1['id']}")->assertOk();
        $eligStudent = $tAPaperShow->json('data.eligible_students.0');
        $this->assertNotNull($eligStudent);
        $this->assertArrayNotHasKey('national_id', $eligStudent);
        $this->assertArrayNotHasKey('phone', $eligStudent);
        $this->actingAs($fx['teacherUserA'])->getJson("/api/exam-papers/{$paperUnit3['id']}")->assertStatus(403);

        // Teacher B sees Unit 1 (explicit invigilator!) and NOT Unit 3 or Draft
        $tBRes = $this->actingAs($fx['teacherUserB'])->getJson('/api/teacher/examinations')->assertOk();
        $this->assertCount(1, $tBRes->json('data.examinations'));
        $this->assertContains('Assigned Invigilator', $tBRes->json('data.examinations.0.roles'));

        // Student A sees ONLY Unit 1 (approved & enrolled in Class A), NEVER draft Unit 2 or Class B's Unit 3!
        $sARes = $this->actingAs($fx['studentUserA'])->getJson('/api/student/examinations')->assertOk();
        $this->assertCount(1, $sARes->json('data.examinations'));
        $this->assertSame($paperUnit1['reference_number'], $sARes->json('data.examinations.0.reference_number'));
        $this->assertStringNotContainsString($paperDraft['reference_number'], json_encode($sARes->json('data')));
        $this->assertStringNotContainsString($paperUnit3['reference_number'], json_encode($sARes->json('data')));

        // Unlinked student handles gracefully
        $unlinkedStudent = $this->createRoleUser('student', 'S81_UNLINKED_STU');
        $this->actingAs($unlinkedStudent)->getJson('/api/student/examinations')
            ->assertOk()
            ->assertJsonPath('data.has_profile', false)
            ->assertJsonCount(0, 'data.examinations');

        // Lookups & pagination filters work for admin & registrar
        $filterRes = $this->actingAs($fx['registrar'])->getJson("/api/exam-papers?exam_period_id={$period->id}&program_id={$fx['programA']->id}&status=approved&per_page=10")
            ->assertOk();
        $this->assertCount(1, $filterRes->json('data'));
        $this->assertSame(1, (int) $filterRes->json('meta.total'));
    }
}
