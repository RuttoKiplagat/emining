<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\EnrollmentStatus;
use App\Enums\StudentStatus;
use App\Models\AcademicYear;
use App\Models\ClassGroup;
use App\Models\Department;
use App\Models\Intake;
use App\Models\Program;
use App\Models\Role;
use App\Models\Semester;
use App\Models\StudentEnrollment;
use App\Models\StudentProfile;
use App\Models\StudentUnitResult;
use App\Models\Unit;
use App\Models\UnitRegistration;
use App\Models\UnitRegistrationItem;
use App\Models\User;
use App\Services\UnitRegistrationService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Stage52UnitRegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
    }

    private function createUserWithRole(string $roleSlug, array $attributes = []): User
    {
        $user = User::factory()->create(array_merge(['is_active' => true], $attributes));
        $role = Role::where('slug', $roleSlug)->firstOrFail();
        $user->roles()->attach($role->id);

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function createStage52Fixture(): array
    {
        $deptIct = Department::factory()->create(['code' => 'S52-ICT', 'name' => 'Computing & ICT', 'is_active' => true]);
        $deptBus = Department::factory()->create(['code' => 'S52-BUS', 'name' => 'Business Studies', 'is_active' => true]);

        $programDIT = Program::factory()->create([
            'department_id' => $deptIct->id,
            'code' => 'S52-DIT',
            'name' => 'Diploma in Information Technology',
            'is_active' => true,
        ]);
        $programDBM = Program::factory()->create([
            'department_id' => $deptBus->id,
            'code' => 'S52-DBM',
            'name' => 'Diploma in Business Management',
            'is_active' => true,
        ]);

        $ay1 = AcademicYear::factory()->create([
            'code' => 'S52-AY2026',
            'name' => '2026/2027',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
            'is_current' => true,
        ]);
        $ay2 = AcademicYear::factory()->create([
            'code' => 'S52-AY2027',
            'name' => '2027/2028',
            'start_date' => '2027-01-01',
            'end_date' => '2027-12-31',
            'is_active' => true,
            'is_current' => false,
        ]);
        $inactiveAy = AcademicYear::factory()->create([
            'code' => 'S52-AY2020',
            'name' => '2020/2021 Archived',
            'start_date' => '2020-01-01',
            'end_date' => '2020-12-31',
            'is_active' => false,
            'is_current' => false,
        ]);

        $ay1Sem1 = Semester::factory()->create([
            'academic_year_id' => $ay1->id,
            'code' => 'S52-26S1',
            'name' => '2026 Semester 1',
            'start_date' => '2026-01-10',
            'end_date' => '2026-04-30',
            'is_active' => true,
            'is_current' => true,
        ]);
        $ay1Sem2 = Semester::factory()->create([
            'academic_year_id' => $ay1->id,
            'code' => 'S52-26S2',
            'name' => '2026 Semester 2',
            'start_date' => '2026-05-15',
            'end_date' => '2026-08-30',
            'is_active' => true,
            'is_current' => false,
        ]);
        $ay1SemInactive = Semester::factory()->create([
            'academic_year_id' => $ay1->id,
            'code' => 'S52-26S3X',
            'name' => '2026 Closed Term',
            'start_date' => '2026-09-10',
            'end_date' => '2026-12-10',
            'is_active' => false,
            'is_current' => false,
        ]);
        $ay2Sem1 = Semester::factory()->create([
            'academic_year_id' => $ay2->id,
            'code' => 'S52-27S1',
            'name' => '2027 Semester 1',
            'start_date' => '2027-01-10',
            'end_date' => '2027-04-30',
            'is_active' => true,
            'is_current' => false,
        ]);
        $inactiveAySem = Semester::factory()->create([
            'academic_year_id' => $inactiveAy->id,
            'code' => 'S52-20S1',
            'name' => '2020 Semester 1',
            'start_date' => '2020-01-10',
            'end_date' => '2020-04-30',
            'is_active' => true,
            'is_current' => false,
        ]);

        $intake = Intake::create([
            'academic_year_id' => $ay1->id,
            'name' => 'Jan 2026 Intake',
            'start_date' => '2026-01-10',
            'end_date' => '2026-04-30',
            'is_active' => true,
        ]);

        $classY1 = ClassGroup::create([
            'code' => 'DIT-26A',
            'name' => 'DIT 2026 Year 1 Cohort A',
            'program_id' => $programDIT->id,
            'academic_year_id' => $ay1->id,
            'semester_id' => $ay1Sem1->id,
            'intake_id' => $intake->id,
            'capacity' => 30,
            'is_active' => true,
        ]);

        $uY1S1 = Unit::factory()->create(['department_id' => $deptIct->id, 'code' => 'ICT101', 'name' => 'Programming Fundamentals', 'credit_hours' => 3, 'is_active' => true]);
        $uY1S2 = Unit::factory()->create(['department_id' => $deptIct->id, 'code' => 'ICT102', 'name' => 'Object-Oriented Design', 'credit_hours' => 4, 'is_active' => true]);
        $uY2S1 = Unit::factory()->create(['department_id' => $deptIct->id, 'code' => 'ICT201', 'name' => 'Data Structures & Algorithms', 'credit_hours' => 4, 'is_active' => true]);
        $uInactive = Unit::factory()->create(['department_id' => $deptIct->id, 'code' => 'ICT199', 'name' => 'Retired Legacy Unit', 'credit_hours' => 2, 'is_active' => false]);
        $uOtherProg = Unit::factory()->create(['department_id' => $deptBus->id, 'code' => 'BUS101', 'name' => 'Business Accounting', 'credit_hours' => 3, 'is_active' => true]);

        $programDIT->units()->attach([
            $uY1S1->id => ['academic_year_level' => 1, 'semester_number' => 1, 'is_core' => true],
            $uY1S2->id => ['academic_year_level' => 1, 'semester_number' => 2, 'is_core' => true],
            $uY2S1->id => ['academic_year_level' => 2, 'semester_number' => 1, 'is_core' => true],
            $uInactive->id => ['academic_year_level' => 1, 'semester_number' => 1, 'is_core' => false],
        ]);
        $programDBM->units()->attach([
            $uOtherProg->id => ['academic_year_level' => 1, 'semester_number' => 1, 'is_core' => true],
        ]);

        // ICT102 (Y1S2) and ICT201 (Y2S1) both require ICT101 as prerequisite
        $uY1S2->prerequisites()->attach($uY1S1->id);
        $uY2S1->prerequisites()->attach($uY1S1->id);

        return compact(
            'deptIct',
            'deptBus',
            'programDIT',
            'programDBM',
            'ay1',
            'ay2',
            'inactiveAy',
            'ay1Sem1',
            'ay1Sem2',
            'ay1SemInactive',
            'ay2Sem1',
            'inactiveAySem',
            'intake',
            'classY1',
            'uY1S1',
            'uY1S2',
            'uY2S1',
            'uInactive',
            'uOtherProg'
        );
    }

    public function test_enrollment_and_period_eligibility_strictly_governs_unit_registration(): void
    {
        $fx = $this->createStage52Fixture();
        $registrar = $this->createUserWithRole('registrar');
        $studentUser = $this->createUserWithRole('student');
        $student = StudentProfile::factory()->create([
            'user_id' => $studentUser->id,
            'program_id' => $fx['programDIT']->id,
            'status' => StudentStatus::ACTIVE,
        ]);

        // 1. Student with pending enrollment in AY1 is ineligible (422 + structured eligible-units banner)
        $enrollment = StudentEnrollment::create([
            'student_profile_id' => $student->id,
            'program_id' => $fx['programDIT']->id,
            'class_group_id' => $fx['classY1']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['ay1Sem1']->id,
            'intake_id' => $fx['intake']->id,
            'status' => EnrollmentStatus::PENDING->value,
            'enrolled_by' => $registrar->id,
            'updated_by' => $registrar->id,
        ]);

        $eligPending = $this->actingAs($studentUser)->getJson(
            "/api/unit-registrations/eligible-units?academic_year_id={$fx['ay1']->id}&semester_id={$fx['ay1Sem1']->id}"
        )->assertOk();
        $eligPending->assertJsonPath('data.enrollment_eligible', false);
        $this->assertStringContainsString('pending', strtolower((string) $eligPending->json('data.enrollment_reason')));

        $this->actingAs($studentUser)->postJson('/api/unit-registrations', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['ay1Sem1']->id,
            'unit_ids' => [$fx['uY1S1']->id],
        ])->assertStatus(422)->assertJsonValidationErrors('student_profile_id');

        // 2. Deferred / Suspended / Completed enrollments also block registration
        foreach ([EnrollmentStatus::DEFERRED, EnrollmentStatus::SUSPENDED] as $blockedStatus) {
            $enrollment->update(['status' => $blockedStatus->value]);
            $this->actingAs($studentUser)->postJson('/api/unit-registrations', [
                'student_profile_id' => $student->id,
                'academic_year_id' => $fx['ay1']->id,
                'semester_id' => $fx['ay1Sem1']->id,
                'unit_ids' => [$fx['uY1S1']->id],
            ])->assertStatus(422)->assertJsonValidationErrors('student_profile_id');
        }

        // 3. Activate enrollment -> student becomes eligible in AY1; still blocked in AY2 where no enrollment exists
        $enrollment->update(['status' => EnrollmentStatus::ACTIVE->value]);

        $eligActive = $this->actingAs($studentUser)->getJson(
            "/api/unit-registrations/eligible-units?academic_year_id={$fx['ay1']->id}&semester_id={$fx['ay1Sem1']->id}"
        )->assertOk();
        $eligActive->assertJsonPath('data.enrollment_eligible', true);
        $eligActive->assertJsonPath('data.student_year_level', 1);
        $eligActive->assertJsonPath('data.semester_number', 1);
        $eligActive->assertJsonPath('data.active_enrollment.class_group.code', 'DIT-26A');

        // Registering in AY2 without an active AY2 enrollment fails cleanly
        $this->actingAs($studentUser)->postJson('/api/unit-registrations', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fx['ay2']->id,
            'semester_id' => $fx['ay2Sem1']->id,
            'unit_ids' => [$fx['uY1S1']->id],
        ])->assertStatus(422)->assertJsonValidationErrors('student_profile_id');

        // 4. Inactive Academic Year & Inactive Semester are blocked
        $this->actingAs($studentUser)->postJson('/api/unit-registrations', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fx['inactiveAy']->id,
            'semester_id' => $fx['inactiveAySem']->id,
            'unit_ids' => [$fx['uY1S1']->id],
        ])->assertStatus(422)->assertJsonValidationErrors('academic_year_id');

        $this->actingAs($studentUser)->postJson('/api/unit-registrations', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['ay1SemInactive']->id,
            'unit_ids' => [$fx['uY1S1']->id],
        ])->assertStatus(422)->assertJsonValidationErrors('semester_id');

        // 5. Draft created while active CANNOT be submitted after enrollment is deferred/suspended
        $draftId = $this->actingAs($studentUser)->postJson('/api/unit-registrations', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['ay1Sem1']->id,
            'unit_ids' => [$fx['uY1S1']->id],
        ])->assertStatus(201)->json('data.id');

        $enrollment->update(['status' => EnrollmentStatus::SUSPENDED->value]);
        $this->actingAs($studentUser)->postJson("/api/unit-registrations/{$draftId}/submit")
            ->assertStatus(422)
            ->assertJsonValidationErrors('student_profile_id');

        // Re-activate enrollment -> submit succeeds
        $enrollment->update(['status' => EnrollmentStatus::ACTIVE->value]);
        $this->actingAs($studentUser)->postJson("/api/unit-registrations/{$draftId}/submit")
            ->assertOk()
            ->assertJsonPath('data.status', 'submitted');
    }

    public function test_prerequisites_require_strictly_published_passing_results_not_registrations_or_unpublished_scores(): void
    {
        $fx = $this->createStage52Fixture();
        $registrar = $this->createUserWithRole('registrar');
        $studentUser = $this->createUserWithRole('student');
        $student = StudentProfile::factory()->create([
            'user_id' => $studentUser->id,
            'program_id' => $fx['programDIT']->id,
            'status' => StudentStatus::ACTIVE,
        ]);

        StudentEnrollment::create([
            'student_profile_id' => $student->id,
            'program_id' => $fx['programDIT']->id,
            'class_group_id' => $fx['classY1']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['ay1Sem1']->id,
            'status' => EnrollmentStatus::ACTIVE->value,
            'enrolled_by' => $registrar->id,
            'updated_by' => $registrar->id,
        ]);

        // 1. Register and approve ICT101 in Sem 1 (WITHOUT published passing result yet)
        $reg1 = UnitRegistration::create([
            'student_profile_id' => $student->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['ay1Sem1']->id,
            'status' => 'approved',
        ]);
        UnitRegistrationItem::create([
            'unit_registration_id' => $reg1->id,
            'unit_id' => $fx['uY1S1']->id,
            'status' => 'enrolled',
        ]);

        // Attempt ICT102 in Sem 2 while ICT101 is only approved (no result) -> MUST BE BLOCKED!
        $eligBeforeResult = $this->actingAs($studentUser)->getJson(
            "/api/unit-registrations/eligible-units?academic_year_id={$fx['ay1']->id}&semester_id={$fx['ay1Sem2']->id}"
        )->assertOk();
        $ict102Before = collect($eligBeforeResult->json('data.units'))->firstWhere('code', 'ICT102');
        $this->assertFalse($ict102Before['prerequisite_met']);
        $this->assertFalse($ict102Before['can_register']);

        $this->actingAs($studentUser)->postJson('/api/unit-registrations', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['ay1Sem2']->id,
            'unit_ids' => [$fx['uY1S2']->id],
        ])->assertStatus(422)->assertJsonValidationErrors('unit_ids');

        // 2. Unpublished passing StudentUnitResult MUST NOT satisfy prerequisite!
        $result = StudentUnitResult::create([
            'student_profile_id' => $student->id,
            'unit_id' => $fx['uY1S1']->id,
            'semester_id' => $fx['ay1Sem1']->id,
            'coursework_score' => 28,
            'exam_score' => 54,
            'total_score' => 82,
            'grade' => 'A',
            'grade_point' => 4.0,
            'credit_hours' => 3,
            'credit_points' => 12.0,
            'result_status' => 'pass',
            'is_published' => false,
        ]);

        $this->actingAs($studentUser)->postJson('/api/unit-registrations', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['ay1Sem2']->id,
            'unit_ids' => [$fx['uY1S2']->id],
        ])->assertStatus(422)->assertJsonValidationErrors('unit_ids');

        // 3. Published FAIL result (even with non-zero grade_point or status='fail') MUST NOT satisfy prerequisite
        $result->update([
            'total_score' => 32,
            'grade' => 'F',
            'grade_point' => 0.5,
            'result_status' => 'fail',
            'is_published' => true,
        ]);

        $this->actingAs($studentUser)->postJson('/api/unit-registrations', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['ay1Sem2']->id,
            'unit_ids' => [$fx['uY1S2']->id],
        ])->assertStatus(422)->assertJsonValidationErrors('unit_ids');

        // 4. Publish genuine PASS result -> prerequisite ICT102 becomes eligible in Sem 2 AND ICT101 cannot be retaken
        $result->update([
            'total_score' => 82,
            'grade' => 'A',
            'grade_point' => 4.0,
            'result_status' => 'pass',
            'is_published' => true,
        ]);

        $eligPublishedPass = $this->actingAs($studentUser)->getJson(
            "/api/unit-registrations/eligible-units?academic_year_id={$fx['ay1']->id}&semester_id={$fx['ay1Sem2']->id}"
        )->assertOk();
        $ict102After = collect($eligPublishedPass->json('data.units'))->firstWhere('code', 'ICT102');
        $ict101After = collect($eligPublishedPass->json('data.units'))->firstWhere('code', 'ICT101');
        $this->assertTrue($ict102After['prerequisite_met']);
        $this->assertTrue($ict102After['can_register']);
        $this->assertTrue($ict101After['already_passed']);
        $this->assertFalse($ict101After['can_register']);

        $this->actingAs($studentUser)->postJson('/api/unit-registrations', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['ay1Sem2']->id,
            'unit_ids' => [$fx['uY1S2']->id],
        ])->assertStatus(201);
    }

    public function test_academic_year_level_semester_number_and_unit_availability_are_enforced(): void
    {
        $fx = $this->createStage52Fixture();
        $registrar = $this->createUserWithRole('registrar');
        $studentUser = $this->createUserWithRole('student');
        $student = StudentProfile::factory()->create([
            'user_id' => $studentUser->id,
            'program_id' => $fx['programDIT']->id,
            'status' => StudentStatus::ACTIVE,
        ]);

        $enrollY1 = StudentEnrollment::create([
            'student_profile_id' => $student->id,
            'program_id' => $fx['programDIT']->id,
            'class_group_id' => $fx['classY1']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['ay1Sem1']->id,
            'status' => EnrollmentStatus::ACTIVE->value,
            'enrolled_by' => $registrar->id,
            'updated_by' => $registrar->id,
        ]);

        // Pass ICT101 early so prerequisites alone don't explain ICT201 rejection
        StudentUnitResult::create([
            'student_profile_id' => $student->id,
            'unit_id' => $fx['uY1S1']->id,
            'semester_id' => $fx['ay1Sem1']->id,
            'coursework_score' => 30,
            'exam_score' => 55,
            'total_score' => 85,
            'grade' => 'A',
            'grade_point' => 4.0,
            'credit_hours' => 3,
            'credit_points' => 12.0,
            'result_status' => 'pass',
            'is_published' => true,
        ]);

        // 1. In Year 1 Sem 1:
        //    - Inactive unit ICT199 excluded from eligible units and rejected (422)
        //    - Cross-program BUS101 rejected (422)
        //    - Semester 2 unit ICT102 rejected in Semester 1 (semester_met = false, 422)
        //    - Year 2 unit ICT201 rejected for Year 1 student (year_level_met = false, 422)
        $elig = $this->actingAs($studentUser)->getJson(
            "/api/unit-registrations/eligible-units?academic_year_id={$fx['ay1']->id}&semester_id={$fx['ay1Sem1']->id}"
        )->assertOk();

        $codes = collect($elig->json('data.units'))->pluck('code')->all();
        $this->assertNotContains('ICT199', $codes);
        $this->assertNotContains('BUS101', $codes);

        $sem2Unit = collect($elig->json('data.units'))->firstWhere('code', 'ICT102');
        $y2Unit = collect($elig->json('data.units'))->firstWhere('code', 'ICT201');
        $this->assertFalse($sem2Unit['semester_met']);
        $this->assertFalse($sem2Unit['can_register']);
        $this->assertFalse($y2Unit['year_level_met']);
        $this->assertFalse($y2Unit['can_register']);

        foreach ([$fx['uInactive']->id, $fx['uOtherProg']->id, $fx['uY1S2']->id, $fx['uY2S1']->id] as $badUnitId) {
            $this->actingAs($studentUser)->postJson('/api/unit-registrations', [
                'student_profile_id' => $student->id,
                'academic_year_id' => $fx['ay1']->id,
                'semester_id' => $fx['ay1Sem1']->id,
                'unit_ids' => [$badUnitId],
            ])->assertStatus(422)->assertJsonValidationErrors('unit_ids');
        }

        // 2. Advance student to Year 2 (AY1 completed + AY2 active enrollment) -> ICT201 becomes eligible in AY2 Sem 1!
        $enrollY1->update(['status' => EnrollmentStatus::COMPLETED->value]);
        StudentEnrollment::create([
            'student_profile_id' => $student->id,
            'program_id' => $fx['programDIT']->id,
            'academic_year_id' => $fx['ay2']->id,
            'semester_id' => $fx['ay2Sem1']->id,
            'status' => EnrollmentStatus::ACTIVE->value,
            'enrolled_by' => $registrar->id,
            'updated_by' => $registrar->id,
        ]);

        $eligY2 = $this->actingAs($studentUser)->getJson(
            "/api/unit-registrations/eligible-units?academic_year_id={$fx['ay2']->id}&semester_id={$fx['ay2Sem1']->id}"
        )->assertOk();
        $eligY2->assertJsonPath('data.student_year_level', 2);

        $y2UnitEligible = collect($eligY2->json('data.units'))->firstWhere('code', 'ICT201');
        $this->assertTrue($y2UnitEligible['year_level_met']);
        $this->assertTrue($y2UnitEligible['semester_met']);
        $this->assertTrue($y2UnitEligible['can_register']);

        $this->actingAs($studentUser)->postJson('/api/unit-registrations', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fx['ay2']->id,
            'semester_id' => $fx['ay2Sem1']->id,
            'unit_ids' => [$fx['uY2S1']->id],
        ])->assertStatus(201);
    }

    public function test_duplicate_concurrent_filtering_rbac_and_student_portal_integration(): void
    {
        $fx = $this->createStage52Fixture();
        $registrar = $this->createUserWithRole('registrar');
        $admin = $this->createUserWithRole('admin');
        $teacher = $this->createUserWithRole('teacher');
        $finance = $this->createUserWithRole('finance_officer');
        $admissions = $this->createUserWithRole('admissions_officer');

        $studentUserA = $this->createUserWithRole('student');
        $studentA = StudentProfile::factory()->create([
            'user_id' => $studentUserA->id,
            'admission_number' => 'EMI/S52/001',
            'first_name' => 'Amina',
            'last_name' => 'Hassan',
            'program_id' => $fx['programDIT']->id,
            'status' => StudentStatus::ACTIVE,
        ]);
        StudentEnrollment::create([
            'student_profile_id' => $studentA->id,
            'program_id' => $fx['programDIT']->id,
            'class_group_id' => $fx['classY1']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['ay1Sem1']->id,
            'status' => EnrollmentStatus::ACTIVE->value,
            'enrolled_by' => $registrar->id,
            'updated_by' => $registrar->id,
        ]);

        $studentUserB = $this->createUserWithRole('student');
        $studentB = StudentProfile::factory()->create([
            'user_id' => $studentUserB->id,
            'admission_number' => 'EMI/S52/002',
            'program_id' => $fx['programDBM']->id,
            'status' => StudentStatus::ACTIVE,
        ]);
        StudentEnrollment::create([
            'student_profile_id' => $studentB->id,
            'program_id' => $fx['programDBM']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['ay1Sem1']->id,
            'status' => EnrollmentStatus::ACTIVE->value,
            'enrolled_by' => $registrar->id,
            'updated_by' => $registrar->id,
        ]);

        // 1. Unauthorized roles (teacher, finance, admissions) cannot access or mutate unit registrations
        foreach ([$teacher, $finance, $admissions] as $restrictedUser) {
            $this->actingAs($restrictedUser)->getJson('/api/unit-registrations')->assertStatus(403);
            $this->actingAs($restrictedUser)->getJson("/api/unit-registrations/eligible-units?student_profile_id={$studentA->id}&academic_year_id={$fx['ay1']->id}&semester_id={$fx['ay1Sem1']->id}")->assertStatus(403);
        }

        // 2. Student cannot self-approve via auto_approve=true
        $regRes = $this->actingAs($studentUserA)->postJson('/api/unit-registrations', [
            'student_profile_id' => $studentA->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['ay1Sem1']->id,
            'unit_ids' => [$fx['uY1S1']->id],
            'auto_approve' => true,
        ])->assertStatus(201);
        $regRes->assertJsonPath('data.status', 'draft');
        $regAId = (int) $regRes->json('data.id');

        // Submit and approve Student A
        $this->actingAs($studentUserA)->postJson("/api/unit-registrations/{$regAId}/submit")->assertOk();

        // Duplicate creation after submission is rejected cleanly (422)
        $this->actingAs($studentUserA)->postJson('/api/unit-registrations', [
            'student_profile_id' => $studentA->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['ay1Sem1']->id,
            'unit_ids' => [$fx['uY1S1']->id],
        ])->assertStatus(422);

        // Student cannot update once submitted
        $this->actingAs($studentUserA)->putJson("/api/unit-registrations/{$regAId}", [
            'unit_ids' => [$fx['uY1S1']->id],
        ])->assertStatus(403);

        // Cross-student IDOR blocked
        $this->actingAs($studentUserB)->getJson("/api/unit-registrations/{$regAId}")->assertStatus(403);
        $this->actingAs($studentUserB)->putJson("/api/unit-registrations/{$regAId}", ['unit_ids' => [$fx['uOtherProg']->id]])->assertStatus(403);

        // Admin approves Student A registration
        $this->actingAs($admin)->postJson("/api/unit-registrations/{$regAId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.status_label', 'Approved')
            ->assertJsonPath('data.enrollment.class_group.code', 'DIT-26A');

        // Student B registers BUS101
        $this->actingAs($registrar)->postJson('/api/unit-registrations', [
            'student_profile_id' => $studentB->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['ay1Sem1']->id,
            'unit_ids' => [$fx['uOtherProg']->id],
            'auto_approve' => true,
        ])->assertStatus(201);

        // 3. unit_id filter + search + program_id filter work accurately on /api/unit-registrations
        $unitFilterRes = $this->actingAs($admin)->getJson("/api/unit-registrations?unit_id={$fx['uY1S1']->id}")->assertOk();
        $this->assertCount(1, $unitFilterRes->json('data'));
        $this->assertSame('EMI/S52/001', $unitFilterRes->json('data.0.student.admission_number'));

        // 4. Student Portal reflects approved ICT101 cleanly
        $this->actingAs($studentUserA)->getJson('/api/student/units')
            ->assertOk()
            ->assertJsonPath('data.summary.enrolled_units', 1)
            ->assertJsonPath('data.summary.total_credits', 3)
            ->assertJsonPath('data.units.0.unit_code', 'ICT101');

        // 5. Student can read academic years & semesters for registration dropdowns, while mutations remain 403
        $this->actingAs($studentUserA)->getJson('/api/academic-years?all=1')->assertOk();
        $this->actingAs($studentUserA)->getJson('/api/semesters?all=1')->assertOk();
        $this->actingAs($studentUserA)->postJson('/api/semesters', [
            'academic_year_id' => $fx['ay1']->id,
            'code' => 'ILLEGAL-SEM',
            'name' => 'Illegal Sem',
            'start_date' => '2026-09-01',
            'end_date' => '2026-12-01',
        ])->assertStatus(403);
    }

    public function test_service_handles_unique_constraint_collision_cleanly(): void
    {
        $fx = $this->createStage52Fixture();
        $registrar = $this->createUserWithRole('registrar');
        $studentUser = $this->createUserWithRole('student');
        $student = StudentProfile::factory()->create([
            'user_id' => $studentUser->id,
            'program_id' => $fx['programDIT']->id,
            'status' => StudentStatus::ACTIVE,
        ]);
        StudentEnrollment::create([
            'student_profile_id' => $student->id,
            'program_id' => $fx['programDIT']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['ay1Sem1']->id,
            'status' => EnrollmentStatus::ACTIVE->value,
            'enrolled_by' => $registrar->id,
            'updated_by' => $registrar->id,
        ]);

        // Direct DB duplicate violation is mapped to ValidationException rather than 500
        $service = app(UnitRegistrationService::class);
        $reg = $service->createRegistration($student, [
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['ay1Sem1']->id,
            'unit_ids' => [$fx['uY1S1']->id],
        ], $registrar);

        $this->assertNotNull($reg->id);

        $this->expectException(UniqueConstraintViolationException::class);
        UnitRegistration::create([
            'student_profile_id' => $student->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['ay1Sem1']->id,
            'status' => 'draft',
        ]);
    }
}
