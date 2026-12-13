<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\EnrollmentStatus;
use App\Enums\InvoiceStatus;
use App\Enums\StudentAccountStatus;
use App\Enums\StudentStatus;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\FeeStructure;
use App\Models\Intake;
use App\Models\Invoice;
use App\Models\InvoiceFeeLock;
use App\Models\InvoiceItem;
use App\Models\Permission;
use App\Models\Program;
use App\Models\Role;
use App\Models\Semester;
use App\Models\StudentAccount;
use App\Models\StudentEnrollment;
use App\Models\StudentGuardian;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\StudentAccountService;
use App\Support\Money;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\Phase10TimetableSeeder;
use Database\Seeders\Phase11DocumentsSeeder;
use Database\Seeders\Phase12ReportsSeeder;
use Database\Seeders\Phase6PermissionsSeeder;
use Database\Seeders\Phase7PermissionsSeeder;
use Database\Seeders\Phase8FinanceSeeder;
use Database\Seeders\Phase9AdmissionsSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Stage62StudentInvoicesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
        $this->seed(Phase6PermissionsSeeder::class);
        $this->seed(Phase7PermissionsSeeder::class);
        $this->seed(Phase8FinanceSeeder::class);
        $this->seed(Phase9AdmissionsSeeder::class);
        $this->seed(Phase10TimetableSeeder::class);
        $this->seed(Phase11DocumentsSeeder::class);
        $this->seed(Phase12ReportsSeeder::class);
    }

    private function createUserWithRole(string $roleSlug, array $attributes = []): User
    {
        $user = User::factory()->create(array_merge([
            'is_active' => true,
            'password' => Hash::make('Password@123'),
        ], $attributes));

        $role = Role::where('slug', $roleSlug)->firstOrFail();
        $user->roles()->attach($role->id);

        return $user;
    }

    private function createFeeStructure(array $attributes): FeeStructure
    {
        static $seq = 1;
        $num = $seq++;

        return FeeStructure::create(array_merge([
            'code' => 'FEE-S62-'.str_pad((string) $num, 4, '0', STR_PAD_LEFT),
            'name' => "Fee Structure {$num}",
            'amount' => '1000.00',
            'currency' => 'KES',
            'type' => 'tuition',
            'is_mandatory' => true,
            'is_active' => true,
            'criteria_hash' => hash('sha256', "s62-fee-{$num}-".uniqid('', true)),
        ], $attributes));
    }

    /**
     * @return array<string, mixed>
     */
    private function createAcademicFixture(): array
    {
        $dept = Department::factory()->create(['code' => 'S62-ICT', 'name' => 'Computing & Informatics', 'is_active' => true]);
        $programA = Program::factory()->create(['department_id' => $dept->id, 'code' => 'S62-DIT', 'name' => 'Diploma in Software Engineering', 'is_active' => true]);
        $programB = Program::factory()->create(['department_id' => $dept->id, 'code' => 'S62-CIT', 'name' => 'Certificate in Networking', 'is_active' => true]);

        $ay1 = AcademicYear::factory()->create([
            'code' => 'S62-AY26',
            'name' => 'Academic Year 2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
            'is_current' => true,
        ]);
        $ay2 = AcademicYear::factory()->create([
            'code' => 'S62-AY27',
            'name' => 'Academic Year 2027',
            'start_date' => '2027-01-01',
            'end_date' => '2027-12-31',
            'is_active' => true,
            'is_current' => false,
        ]);
        $inactiveAy = AcademicYear::factory()->create([
            'code' => 'S62-AY19',
            'name' => 'Academic Year 2019',
            'start_date' => '2019-01-01',
            'end_date' => '2019-12-31',
            'is_active' => false,
            'is_current' => false,
        ]);

        $sem1 = Semester::factory()->create([
            'academic_year_id' => $ay1->id,
            'code' => 'S62-SEM1',
            'name' => 'Semester 1 2026',
            'start_date' => '2026-01-05',
            'end_date' => '2026-04-30',
            'is_active' => true,
            'is_current' => true,
        ]);
        $semAy2 = Semester::factory()->create([
            'academic_year_id' => $ay2->id,
            'code' => 'S62-S27',
            'name' => 'Semester 1 2027',
            'start_date' => '2027-01-05',
            'end_date' => '2027-04-30',
            'is_active' => true,
            'is_current' => false,
        ]);
        $inactiveSem = Semester::factory()->create([
            'academic_year_id' => $ay1->id,
            'code' => 'S62-SEMX',
            'name' => 'Inactive Semester',
            'start_date' => '2026-09-01',
            'end_date' => '2026-12-15',
            'is_active' => false,
            'is_current' => false,
        ]);

        $intake = Intake::factory()->create([
            'academic_year_id' => $ay1->id,
            'name' => 'Jan 2026 Intake',
            'start_date' => '2026-01-05',
            'end_date' => '2026-04-30',
            'is_active' => true,
        ]);

        return compact('dept', 'programA', 'programB', 'ay1', 'ay2', 'inactiveAy', 'sem1', 'semAy2', 'inactiveSem', 'intake');
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @return array{user: User, student: StudentProfile, enrollment: StudentEnrollment, account: ?StudentAccount}
     */
    private function createEnrolledStudent(
        array $fixture,
        ?Program $program = null,
        ?AcademicYear $ay = null,
        ?Semester $sem = null,
        bool $provisionAccount = true,
        string $studentStatus = StudentStatus::ACTIVE->value,
        string $enrollmentStatus = EnrollmentStatus::ACTIVE->value
    ): array {
        static $seq = 1;
        $num = $seq++;
        $prog = $program ?? $fixture['programA'];
        $year = $ay ?? $fixture['ay1'];
        $semester = $sem ?? $fixture['sem1'];

        $user = $this->createUserWithRole('student', [
            'name' => "Student {$num}",
            'email' => "s62_student_{$num}@example.test",
            'username' => "s62stu{$num}",
        ]);

        $student = StudentProfile::factory()->create([
            'user_id' => $user->id,
            'admission_number' => 'ETI/2026/'.str_pad((string) ($num + 100), 4, '0', STR_PAD_LEFT),
            'first_name' => 'TestFirst'.$num,
            'last_name' => 'TestLast'.$num,
            'national_id' => '998877'.str_pad((string) $num, 2, '0', STR_PAD_LEFT),
            'program_id' => $prog->id,
            'intake_id' => $fixture['intake']->id,
            'status' => $studentStatus,
        ]);

        StudentGuardian::create([
            'student_profile_id' => $student->id,
            'full_name' => 'Guardian Sensitive '.$num,
            'relationship' => 'parent',
            'phone' => '+254700999'.str_pad((string) $num, 3, '0', STR_PAD_LEFT),
            'is_primary' => true,
        ]);

        $enrollment = StudentEnrollment::create([
            'student_profile_id' => $student->id,
            'program_id' => $prog->id,
            'academic_year_id' => $year->id,
            'semester_id' => $semester->id,
            'intake_id' => $fixture['intake']->id,
            'enrollment_date' => '2026-01-10',
            'status' => $enrollmentStatus,
            'created_by' => $user->id,
        ]);

        $account = null;
        if ($provisionAccount) {
            $account = app(StudentAccountService::class)->ensureAccountForStudent($student->id, $user);
        }

        return compact('user', 'student', 'enrollment', 'account');
    }

    public function test_single_invoice_generation_preview_bcmath_precision_and_draft_isolation(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $student = $stuCtx['student'];

        $tuition = $this->createFeeStructure([
            'name' => 'Core Tuition Fee',
            'code' => 'FEE-62-TUI',
            'program_id' => $fixture['programA']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'intake_id' => $fixture['intake']->id,
            'amount' => '3333.33',
            'currency' => 'KES',
            'type' => 'tuition',
            'is_mandatory' => true,
        ]);

        $lab = $this->createFeeStructure([
            'name' => 'ICT Lab Fee',
            'code' => 'FEE-62-LAB',
            'program_id' => $fixture['programA']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'intake_id' => $fixture['intake']->id,
            'amount' => '1500.55',
            'currency' => 'KES',
            'type' => 'activity',
            'is_mandatory' => true,
        ]);

        $optionalId = $this->createFeeStructure([
            'name' => 'Student ID Replacement',
            'code' => 'FEE-62-OPT',
            'program_id' => $fixture['programA']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'amount' => '500.00',
            'currency' => 'KES',
            'type' => 'other',
            'is_mandatory' => false,
        ]);

        // 1. Preview should calculate mandatory fees + quantities accurately with zero float drift
        $preview = $this->actingAs($finance)->postJson('/api/finance/invoices/preview', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'quantities' => [
                $tuition->id => 3,
                $lab->id => 2,
            ],
            'discount_amount' => 100.10,
        ]);

        $preview->assertOk()
            ->assertJsonPath('data.student.id', $student->id)
            ->assertJsonPath('data.has_duplicate_conflicts', false);

        // 3333.33*3 + 1500.55*2 = 9999.99 + 3001.10 = 13001.09 ; - 100.10 = 12900.99
        $this->assertCount(2, $preview->json('data.items'));
        $this->assertEqualsWithDelta(13001.09, $preview->json('data.subtotal'), 0.001);
        $this->assertEqualsWithDelta(100.10, $preview->json('data.discount_amount'), 0.001);
        $this->assertEqualsWithDelta(12900.99, $preview->json('data.total_amount'), 0.001);

        // 2. Discount without adjustment_reason fails cleanly (422)
        $this->actingAs($finance)->postJson('/api/finance/invoices/generate', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'discount_amount' => 50,
            'save_as_draft' => true,
        ])->assertStatus(422)->assertJsonValidationErrors(['adjustment_reason']);

        // 3. Save as Draft (auto-selecting mandatory compatible fee structures + discount with reason)
        $draftRes = $this->actingAs($finance)->postJson('/api/finance/invoices/generate', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'quantities' => [
                $tuition->id => 3,
                $lab->id => 2,
            ],
            'discount_amount' => 100.10,
            'adjustment_reason' => 'Merit partial waiver',
            'issue_date' => '2026-01-15',
            'due_date' => '2026-02-15',
            'save_as_draft' => true,
        ]);

        $draftRes->assertStatus(201)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.currency', 'KES')
            ->assertJsonPath('data.items_count', 2);

        $invNumber = $draftRes->json('data.invoice_number');
        $this->assertMatchesRegularExpression('/^INV-\d{4}-\d{6}$/', (string) $invNumber);
        $this->assertEqualsWithDelta(13001.09, $draftRes->json('data.subtotal'), 0.001);
        $this->assertEqualsWithDelta(12900.99, $draftRes->json('data.amount'), 0.001);

        // Draft must NOT charge StudentAccount or appear on Student Portal yet
        $account = $stuCtx['account']->fresh();
        $this->assertSame('0.00', Money::fromDecimalString($account->total_billed));
        $this->assertSame('0.00', Money::fromDecimalString($account->balance));

        $this->actingAs($stuCtx['user'])->getJson('/api/student/invoices')
            ->assertOk()
            ->assertJsonCount(0, 'data.invoices')
            ->assertJsonPath('data.summary.total_billed', 0);

        $draftId = (int) $draftRes->json('data.id');
        $this->actingAs($stuCtx['user'])->getJson("/api/student/invoices/{$draftId}")
            ->assertStatus(403);

        // Include optional explicitly on second issued invoice for optional fee
        $optRes = $this->actingAs($finance)->postJson('/api/finance/invoices/generate', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'fee_structure_ids' => [$optionalId->id],
            'save_as_draft' => false,
        ])->assertStatus(201);

        $this->assertNotSame($invNumber, $optRes->json('data.invoice_number'));
        $accountAfter = $stuCtx['account']->fresh();
        $this->assertSame('500.00', Money::fromDecimalString($accountAfter->total_billed));
        $this->assertSame('500.00', Money::fromDecimalString($accountAfter->balance));
    }

    public function test_snapshot_preservation_after_fee_structure_mutation_and_student_soft_delete(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $student = $stuCtx['student'];

        $tuition = $this->createFeeStructure([
            'name' => 'Original Diploma Tuition',
            'code' => 'ORIG-62-01',
            'program_id' => $fixture['programA']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'amount' => '18500.00',
            'currency' => 'KES',
            'type' => 'tuition',
            'is_mandatory' => true,
        ]);

        $gen = $this->actingAs($finance)->postJson('/api/finance/invoices/generate', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'fee_structure_ids' => [$tuition->id],
            'issue_date' => '2026-01-10',
            'due_date' => '2026-02-10',
        ])->assertStatus(201);

        $invoiceId = (int) $gen->json('data.id');
        $origNameSnapshot = $student->first_name.' '.$student->last_name;
        $origAdm = $student->admission_number;

        // Directly mutate FeeStructure record and StudentProfile record + soft delete student
        $tuition->update([
            'name' => 'Mutated Future Tuition Name',
            'code' => 'MUTATED-999',
            'amount' => '99999.00',
            'is_active' => false,
        ]);
        $student->update([
            'first_name' => 'ChangedName',
            'program_id' => $fixture['programB']->id,
        ]);
        $student->delete();

        $detail = $this->actingAs($finance)->getJson("/api/finance/invoices/{$invoiceId}")
            ->assertOk();

        $detail->assertJsonPath('data.student_name', $origNameSnapshot)
            ->assertJsonPath('data.admission_number', $origAdm)
            ->assertJsonPath('data.program_name', 'S62-DIT — Diploma in Software Engineering')
            ->assertJsonPath('data.academic_year_name', 'Academic Year 2026')
            ->assertJsonPath('data.semester_name', 'Semester 1 2026')
            ->assertJsonPath('data.student_deleted', true)
            ->assertJsonPath('data.items.0.fee_code', 'ORIG-62-01')
            ->assertJsonPath('data.items.0.description', 'Original Diploma Tuition');

        $this->assertEqualsWithDelta(18500.00, $detail->json('data.amount'), 0.01);
        $this->assertEqualsWithDelta(18500.00, $detail->json('data.items.0.unit_amount'), 0.01);

        // Soft-deleted student invoices remain searchable by snapshot fields in list
        $list = $this->actingAs($finance)->getJson('/api/finance/invoices?admission_number='.urlencode($origAdm))
            ->assertOk();
        $list->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $invoiceId)
            ->assertJsonPath('data.0.student_deleted', true);
    }

    public function test_validation_rejects_invalid_account_period_program_enrollment_and_dates(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');

        $validFee = $this->createFeeStructure([
            'name' => 'Valid Fee',
            'code' => 'VAL-62-1',
            'program_id' => $fixture['programA']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'amount' => '10000.00',
        ]);

        // Missing account
        $noAccount = $this->createEnrolledStudent($fixture, provisionAccount: false);
        $this->actingAs($finance)->postJson('/api/finance/invoices/generate', [
            'student_profile_id' => $noAccount['student']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'fee_structure_ids' => [$validFee->id],
        ])->assertStatus(422)->assertJsonValidationErrors(['student_account_id']);

        // Closed account
        $closedCtx = $this->createEnrolledStudent($fixture);
        $closedCtx['account']->update(['status' => StudentAccountStatus::CLOSED->value]);
        $this->actingAs($finance)->postJson('/api/finance/invoices/generate', [
            'student_profile_id' => $closedCtx['student']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'fee_structure_ids' => [$validFee->id],
        ])->assertStatus(422)->assertJsonValidationErrors(['student_account_id']);

        // Valid student for remaining checks
        $stuCtx = $this->createEnrolledStudent($fixture);

        // Inactive AY
        $this->actingAs($finance)->postJson('/api/finance/invoices/generate', [
            'student_profile_id' => $stuCtx['student']->id,
            'academic_year_id' => $fixture['inactiveAy']->id,
            'fee_structure_ids' => [$validFee->id],
        ])->assertStatus(422)->assertJsonValidationErrors(['academic_year_id']);

        // Semester belongs to another AY
        $this->actingAs($finance)->postJson('/api/finance/invoices/generate', [
            'student_profile_id' => $stuCtx['student']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['semAy2']->id,
            'fee_structure_ids' => [$validFee->id],
        ])->assertStatus(422)->assertJsonValidationErrors(['semester_id']);

        // Inactive Semester
        $this->actingAs($finance)->postJson('/api/finance/invoices/generate', [
            'student_profile_id' => $stuCtx['student']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['inactiveSem']->id,
            'fee_structure_ids' => [$validFee->id],
        ])->assertStatus(422)->assertJsonValidationErrors(['semester_id']);

        // Inactive FeeStructure
        $inactiveFee = $this->createFeeStructure([
            'name' => 'Inactive Fee',
            'code' => 'INACT-62',
            'program_id' => $fixture['programA']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'amount' => '5000.00',
            'is_active' => false,
        ]);
        $this->actingAs($finance)->postJson('/api/finance/invoices/generate', [
            'student_profile_id' => $stuCtx['student']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'fee_structure_ids' => [$inactiveFee->id],
        ])->assertStatus(422)->assertJsonValidationErrors(['fee_structure_ids']);

        // Mismatched Program FeeStructure
        $wrongProgramFee = $this->createFeeStructure([
            'name' => 'Program B Fee',
            'code' => 'PRGB-62',
            'program_id' => $fixture['programB']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'amount' => '5000.00',
        ]);
        $this->actingAs($finance)->postJson('/api/finance/invoices/generate', [
            'student_profile_id' => $stuCtx['student']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'fee_structure_ids' => [$wrongProgramFee->id],
        ])->assertStatus(422)->assertJsonValidationErrors(['fee_structure_ids']);

        // Incompatible enrollment status (deferred) & withdrawn student status
        $deferredCtx = $this->createEnrolledStudent($fixture, enrollmentStatus: EnrollmentStatus::DEFERRED->value);
        $this->actingAs($finance)->postJson('/api/finance/invoices/generate', [
            'student_profile_id' => $deferredCtx['student']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'fee_structure_ids' => [$validFee->id],
        ])->assertStatus(422)->assertJsonValidationErrors(['student_profile_id']);

        $withdrawnCtx = $this->createEnrolledStudent($fixture, studentStatus: StudentStatus::WITHDRAWN->value);
        $this->actingAs($finance)->postJson('/api/finance/invoices/generate', [
            'student_profile_id' => $withdrawnCtx['student']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'fee_structure_ids' => [$validFee->id],
        ])->assertStatus(422)->assertJsonValidationErrors(['student_profile_id']);

        // Due date earlier than issue date
        $this->actingAs($finance)->postJson('/api/finance/invoices/generate', [
            'student_profile_id' => $stuCtx['student']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'fee_structure_ids' => [$validFee->id],
            'issue_date' => '2026-03-10',
            'due_date' => '2026-03-01',
        ])->assertStatus(422)->assertJsonValidationErrors(['due_date']);

        // Soft-deleted student rejected
        $stuCtx['student']->delete();
        $this->actingAs($finance)->postJson('/api/finance/invoices/generate', [
            'student_profile_id' => $stuCtx['student']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'fee_structure_ids' => [$validFee->id],
        ])->assertStatus(422)->assertJsonValidationErrors(['student_profile_id']);
    }

    public function test_duplicate_charging_prevention_and_db_unique_lock(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $student = $stuCtx['student'];

        $tuition = $this->createFeeStructure([
            'name' => 'Semester Tuition',
            'code' => 'DUP-62-01',
            'program_id' => $fixture['programA']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'amount' => '22000.00',
        ]);

        // First invoice succeeds and registers InvoiceFeeLock
        $first = $this->actingAs($finance)->postJson('/api/finance/invoices/generate', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'fee_structure_ids' => [$tuition->id],
        ])->assertStatus(201);

        $firstId = (int) $first->json('data.id');
        $firstItem = InvoiceItem::where('invoice_id', $firstId)->firstOrFail();

        $this->assertDatabaseHas('invoice_fee_locks', [
            'student_profile_id' => $student->id,
            'fee_structure_id' => $tuition->id,
            'invoice_id' => $firstId,
            'invoice_item_id' => $firstItem->id,
        ]);

        // Second standard request is rejected cleanly (422)
        $this->actingAs($finance)->postJson('/api/finance/invoices/generate', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'fee_structure_ids' => [$tuition->id],
        ])->assertStatus(422)->assertJsonValidationErrors(['fee_structure_ids']);

        // DB unique constraint protects integrity directly
        $this->expectException(UniqueConstraintViolationException::class);
        InvoiceFeeLock::create([
            'student_profile_id' => $student->id,
            'fee_structure_id' => $tuition->id,
            'academic_year_id' => $fixture['ay1']->id,
            'period_scope_key' => "ay:{$fixture['ay1']->id}:sem:{$fixture['sem1']->id}",
            'invoice_id' => $firstId,
            'invoice_item_id' => $firstItem->id,
        ]);
    }

    public function test_authorized_additional_charge_and_bulk_cohort_generation(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $financeNoAdj = $this->createUserWithRole('finance_officer');
        $financeNoAdj->roles()->detach();
        $customRole = Role::create([
            'name' => 'Junior Billing Officer',
            'slug' => 'junior_billing',
            'description' => 'Billing without adjustments',
            'is_system' => false,
        ]);
        $permIds = Permission::whereIn('slug', [
            'finance.view_all',
            'finance.manage_invoices',
        ])->pluck('id')->all();
        $customRole->permissions()->sync($permIds);
        $financeNoAdj->roles()->attach($customRole->id);

        $tuitionA = $this->createFeeStructure([
            'name' => 'Program A Tuition',
            'code' => 'BLK-62-A',
            'program_id' => $fixture['programA']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'amount' => '15000.00',
        ]);

        // Students in Program A + 1 already billed + 1 Program B + 1 Program A without account
        $stuA1 = $this->createEnrolledStudent($fixture, program: $fixture['programA']);
        $stuA2 = $this->createEnrolledStudent($fixture, program: $fixture['programA']);
        $stuAAlready = $this->createEnrolledStudent($fixture, program: $fixture['programA']);
        $stuANoAccount = $this->createEnrolledStudent($fixture, program: $fixture['programA'], provisionAccount: false);
        $stuB = $this->createEnrolledStudent($fixture, program: $fixture['programB']);

        // Pre-bill stuAAlready
        $this->actingAs($finance)->postJson('/api/finance/invoices/generate', [
            'student_profile_id' => $stuAAlready['student']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'fee_structure_ids' => [$tuitionA->id],
        ])->assertStatus(201);

        // Unauthorized additional charge (lacks finance.perform_adjustments) -> 403
        $this->actingAs($financeNoAdj)->postJson('/api/finance/invoices/generate', [
            'student_profile_id' => $stuAAlready['student']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'fee_structure_ids' => [$tuitionA->id],
            'is_additional_charge' => true,
            'adjustment_reason' => 'Approved repeat module fee',
        ])->assertStatus(403);

        // Authorized additional charge without reason -> 422
        $this->actingAs($finance)->postJson('/api/finance/invoices/generate', [
            'student_profile_id' => $stuAAlready['student']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'fee_structure_ids' => [$tuitionA->id],
            'is_additional_charge' => true,
        ])->assertStatus(422)->assertJsonValidationErrors(['adjustment_reason']);

        // Authorized additional charge with reason succeeds & audits cleanly
        $addRes = $this->actingAs($finance)->postJson('/api/finance/invoices/generate', [
            'student_profile_id' => $stuAAlready['student']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'fee_structure_ids' => [$tuitionA->id],
            'is_additional_charge' => true,
            'adjustment_reason' => 'Approved supplemental semester charge',
        ])->assertStatus(201);
        $addRes->assertJsonPath('data.is_additional_charge', true);
        $this->assertEqualsWithDelta(30000.00, (float) $stuAAlready['account']->fresh()->total_billed, 0.01);

        // Bulk cohort generation for Program A: charges A1 and A2, skips AAlready & ANoAccount, ignores Program B
        $bulkRes = $this->actingAs($finance)->postJson('/api/finance/invoices/generate-bulk', [
            'program_id' => $fixture['programA']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'fee_structure_ids' => [$tuitionA->id],
        ]);

        $bulkRes->assertStatus(201)
            ->assertJsonPath('data.created_count', 2)
            ->assertJsonPath('data.skipped_count', 2);

        $createdStudentIds = collect($bulkRes->json('data.created'))->pluck('student_profile_id')->all();
        $this->assertContains($stuA1['student']->id, $createdStudentIds);
        $this->assertContains($stuA2['student']->id, $createdStudentIds);
        $this->assertNotContains($stuB['student']->id, $createdStudentIds);
        $this->assertNotContains($stuAAlready['student']->id, $createdStudentIds);
        $this->assertNotContains($stuANoAccount['student']->id, $createdStudentIds);
    }

    public function test_lifecycle_draft_edit_issue_overdue_sync_payment_and_cancellation_rules(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $student = $stuCtx['student'];

        $fee1 = $this->createFeeStructure([
            'name' => 'Initial Fee',
            'code' => 'LIF-62-1',
            'program_id' => $fixture['programA']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'amount' => '8000.00',
        ]);
        $fee2 = $this->createFeeStructure([
            'name' => 'Library Fee',
            'code' => 'LIF-62-2',
            'program_id' => $fixture['programA']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'amount' => '2500.00',
            'type' => 'library',
            'is_mandatory' => false,
        ]);

        // Create Draft
        $draftRes = $this->actingAs($finance)->postJson('/api/finance/invoices/generate', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'fee_structure_ids' => [$fee1->id],
            'issue_date' => '2026-01-05',
            'due_date' => '2026-01-20',
            'save_as_draft' => true,
        ])->assertStatus(201);

        $invoiceId = (int) $draftRes->json('data.id');

        // Edit Draft: replace with fee1 + fee2 and add discount
        $editRes = $this->actingAs($finance)->putJson("/api/finance/invoices/{$invoiceId}", [
            'fee_structure_ids' => [$fee1->id, $fee2->id],
            'discount_amount' => 500.00,
            'adjustment_reason' => 'Early registration discount',
            'description' => 'Updated Draft Fee Invoice',
            'issue_date' => '2026-01-05',
            'due_date' => '2026-01-15',
            'notes' => 'Draft verified by bursar',
        ])->assertOk();

        $editRes->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.description', 'Updated Draft Fee Invoice')
            ->assertJsonPath('data.items_count', 2);
        $this->assertEqualsWithDelta(10500.00, $editRes->json('data.subtotal'), 0.01);
        $this->assertEqualsWithDelta(10000.00, $editRes->json('data.amount'), 0.01);

        // Issue Draft -> ISSUED
        $issueRes = $this->actingAs($finance)->postJson("/api/finance/invoices/{$invoiceId}/issue")
            ->assertOk();
        $issueRes->assertJsonPath('data.status', 'issued')
            ->assertJsonPath('data.is_modifiable_draft', false);

        $this->assertEqualsWithDelta(10000.00, (float) $stuCtx['account']->fresh()->total_billed, 0.01);

        // Issued invoice cannot be edited or re-issued
        $this->actingAs($finance)->putJson("/api/finance/invoices/{$invoiceId}", [
            'description' => 'Unauthorized Tamper',
        ])->assertStatus(422)->assertJsonValidationErrors(['status']);

        $this->actingAs($finance)->postJson("/api/finance/invoices/{$invoiceId}/issue")
            ->assertStatus(422)->assertJsonValidationErrors(['status']);

        // Overdue sync marks open past-due invoice overdue cleanly (due_date 2026-01-15 < today)
        $syncRes = $this->actingAs($finance)->postJson('/api/finance/invoices/sync-overdue')
            ->assertOk();
        $this->assertGreaterThanOrEqual(1, (int) $syncRes->json('updated_count'));
        $this->assertSame(InvoiceStatus::OVERDUE->value, Invoice::findOrFail($invoiceId)->status);
        $this->assertTrue(AuditLog::where('action', 'invoice_marked_overdue')->where('auditable_id', $invoiceId)->exists());

        // Cancellable when unpaid overdue -> frees locks cleanly and preserves invoice history
        $cancelRes = $this->actingAs($finance)->postJson("/api/finance/invoices/{$invoiceId}/cancel", [
            'reason' => 'Student switched intake before attendance',
        ])->assertOk();

        $cancelRes->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.cancellation_reason', 'Student switched intake before attendance');
        $this->assertEqualsWithDelta(0.00, $cancelRes->json('data.balance'), 0.01);
        $this->assertSame('0.00', Money::fromDecimalString($stuCtx['account']->fresh()->total_billed));
        $this->assertSame(0, InvoiceFeeLock::where('invoice_id', $invoiceId)->count());
        $this->assertSame(2, InvoiceItem::where('invoice_id', $invoiceId)->count());

        // Cancelled invoice cannot be cancelled twice
        $this->actingAs($finance)->postJson("/api/finance/invoices/{$invoiceId}/cancel", [
            'reason' => 'Second cancel attempt',
        ])->assertStatus(422);

        // Re-invoicing fee1 succeeds because cancellation freed locks; payments transition status cleanly
        $reissued = $this->actingAs($finance)->postJson('/api/finance/invoices/generate', [
            'student_profile_id' => $student->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'fee_structure_ids' => [$fee1->id],
        ])->assertStatus(201);
        $reissuedId = (int) $reissued->json('data.id');

        // Record partial payment using existing Stage 6.1 payment endpoint
        $this->actingAs($finance)->postJson('/api/finance/payments', [
            'student_profile_id' => $student->id,
            'invoice_id' => $reissuedId,
            'amount' => 3000.00,
            'payment_method' => 'bank',
            'reference_number' => 'BNK-62-PARTIAL',
            'payment_date' => '2026-01-20',
        ])->assertStatus(201);

        $invAfterPartial = Invoice::findOrFail($reissuedId);
        $this->assertSame(InvoiceStatus::PARTIALLY_PAID->value, $invAfterPartial->status);
        $this->assertSame('5000.00', Money::fromDecimalString($invAfterPartial->balance));

        // Partially paid invoice CANNOT be cancelled
        $this->actingAs($finance)->postJson("/api/finance/invoices/{$reissuedId}/cancel", [
            'reason' => 'Cannot cancel paid invoice',
        ])->assertStatus(422)->assertJsonValidationErrors(['status']);

        // Finish full payment -> paid
        $this->actingAs($finance)->postJson('/api/finance/payments', [
            'student_profile_id' => $student->id,
            'invoice_id' => $reissuedId,
            'amount' => 5000.00,
            'payment_method' => 'm-pesa',
            'reference_number' => 'MPESA-62-FULL',
            'payment_date' => '2026-01-22',
        ])->assertStatus(201);

        $invPaid = Invoice::findOrFail($reissuedId);
        $this->assertSame(InvoiceStatus::PAID->value, $invPaid->status);
        $this->assertSame('0.00', Money::fromDecimalString($invPaid->balance));

        // Paid invoice cannot be issued/edited/cancelled, delete route disallowed, policy false
        $this->actingAs($finance)->putJson("/api/finance/invoices/{$reissuedId}", [
            'description' => 'Tamper Paid',
        ])->assertStatus(422)->assertJsonValidationErrors(['status']);
        $this->actingAs($finance)->postJson("/api/finance/invoices/{$reissuedId}/issue")
            ->assertStatus(422)->assertJsonValidationErrors(['status']);
        $this->actingAs($finance)->postJson("/api/finance/invoices/{$reissuedId}/cancel", [
            'reason' => 'Tamper Cancel',
        ])->assertStatus(422);
        $this->actingAs($finance)->deleteJson("/api/finance/invoices/{$reissuedId}")->assertStatus(405);
        $this->assertFalse($finance->can('delete', $invPaid));

        // Student portal shows paid invoice and linked payments cleanly
        $this->actingAs($stuCtx['user'])->getJson("/api/student/invoices/{$reissuedId}")
            ->assertOk()
            ->assertJsonPath('data.invoice.status', 'paid')
            ->assertJsonCount(2, 'data.invoice.payments');
    }

    public function test_pagination_filtering_seven_role_rbac_and_student_portal_isolation(): void
    {
        $fixture = $this->createAcademicFixture();
        $superAdmin = $this->createUserWithRole('super_admin');
        $admin = $this->createUserWithRole('admin');
        $registrar = $this->createUserWithRole('registrar');
        $admissions = $this->createUserWithRole('admissions_officer');
        $finance = $this->createUserWithRole('finance_officer');
        $teacher = $this->createUserWithRole('teacher');

        $stu1 = $this->createEnrolledStudent($fixture, program: $fixture['programA']);
        $stu2 = $this->createEnrolledStudent($fixture, program: $fixture['programB']);

        $feeA = $this->createFeeStructure([
            'name' => 'Prog A Semester Fee',
            'code' => 'FLT-62-A',
            'program_id' => $fixture['programA']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'amount' => '12000.00',
        ]);
        $feeB = $this->createFeeStructure([
            'name' => 'Prog B Semester Fee',
            'code' => 'FLT-62-B',
            'program_id' => $fixture['programB']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'amount' => '9500.00',
        ]);

        // Student 1 gets one issued invoice + one draft invoice
        $stu1Issued = $this->actingAs($finance)->postJson('/api/finance/invoices/generate', [
            'student_profile_id' => $stu1['student']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'fee_structure_ids' => [$feeA->id],
            'issue_date' => '2026-01-12',
            'due_date' => '2026-12-30',
        ])->assertStatus(201);
        $stu1IssuedId = (int) $stu1Issued->json('data.id');
        $stu1InvNo = (string) $stu1Issued->json('data.invoice_number');

        $feeA2 = $this->createFeeStructure([
            'name' => 'Prog A Exam Fee',
            'code' => 'FLT-62-A2',
            'program_id' => $fixture['programA']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'amount' => '3000.00',
            'type' => 'exam',
            'is_mandatory' => false,
        ]);
        $stu1Draft = $this->actingAs($finance)->postJson('/api/finance/invoices/generate', [
            'student_profile_id' => $stu1['student']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'fee_structure_ids' => [$feeA2->id],
            'save_as_draft' => true,
        ])->assertStatus(201);
        $stu1DraftId = (int) $stu1Draft->json('data.id');

        // Student 2 gets one issued invoice
        $stu2Issued = $this->actingAs($finance)->postJson('/api/finance/invoices/generate', [
            'student_profile_id' => $stu2['student']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'fee_structure_ids' => [$feeB->id],
        ])->assertStatus(201);
        $stu2IssuedId = (int) $stu2Issued->json('data.id');

        // Filtering & pagination verification
        $this->actingAs($finance)->getJson("/api/finance/invoices?invoice_number={$stu1InvNo}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $stu1IssuedId);

        $this->actingAs($finance)->getJson("/api/finance/invoices?program_id={$fixture['programB']->id}&status=issued")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $stu2IssuedId);

        $this->actingAs($finance)->getJson('/api/finance/invoices?per_page=1&page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 3);

        // PII check on admin/finance invoice responses: no national_id or guardian_* leaked
        $adminShow = $this->actingAs($finance)->getJson("/api/finance/invoices/{$stu1IssuedId}")
            ->assertOk()
            ->getContent();
        $this->assertStringNotContainsString('998877', (string) $adminShow);
        $this->assertStringNotContainsString('Guardian Sensitive', (string) $adminShow);

        // 7-Role Matrix on Finance Invoice API
        $this->actingAs($superAdmin)->getJson('/api/finance/invoices')->assertOk();
        $this->actingAs($admin)->getJson('/api/finance/invoices')->assertOk();
        $this->actingAs($admin)->getJson("/api/finance/invoices/{$stu1IssuedId}")->assertOk();
        $this->actingAs($admin)->postJson('/api/finance/invoices/preview', [
            'student_profile_id' => $stu1['student']->id,
            'academic_year_id' => $fixture['ay1']->id,
        ])->assertStatus(403);
        $this->actingAs($admin)->postJson('/api/finance/invoices/generate', [
            'student_profile_id' => $stu1['student']->id,
            'academic_year_id' => $fixture['ay1']->id,
        ])->assertStatus(403);
        $this->actingAs($admin)->postJson('/api/finance/invoices/sync-overdue')->assertStatus(403);
        $this->actingAs($admin)->postJson("/api/finance/invoices/{$stu1DraftId}/issue")->assertStatus(403);
        $this->actingAs($admin)->putJson("/api/finance/invoices/{$stu1DraftId}", ['description' => 'X'])->assertStatus(403);
        $this->actingAs($admin)->postJson("/api/finance/invoices/{$stu1IssuedId}/cancel", ['reason' => 'No perm'])->assertStatus(403);

        foreach ([$registrar, $admissions, $teacher, $stu1['user']] as $nonFinance) {
            $this->actingAs($nonFinance)->getJson('/api/finance/invoices')->assertStatus(403);
            $this->actingAs($nonFinance)->getJson('/api/finance/invoices/lookups')->assertStatus(403);
            $this->actingAs($nonFinance)->getJson("/api/finance/invoices/{$stu1IssuedId}")->assertStatus(403);
            $this->actingAs($nonFinance)->postJson('/api/finance/invoices/generate', [
                'student_profile_id' => $stu1['student']->id,
                'academic_year_id' => $fixture['ay1']->id,
            ])->assertStatus(403);
            $this->actingAs($nonFinance)->postJson('/api/finance/invoices/generate-bulk', [
                'academic_year_id' => $fixture['ay1']->id,
            ])->assertStatus(403);
        }

        // Student Portal Ownership & IDOR isolation
        $myList = $this->actingAs($stu1['user'])->getJson('/api/student/invoices')
            ->assertOk()
            ->assertJsonPath('data.has_profile', true)
            ->assertJsonCount(1, 'data.invoices')
            ->assertJsonPath('data.invoices.0.id', $stu1IssuedId)
            ->assertJsonPath('data.summary.total_billed', 12000);

        $this->assertStringNotContainsString('998877', (string) $myList->getContent());

        // Student sees own non-draft invoice detail
        $myDetail = $this->actingAs($stu1['user'])->getJson("/api/student/invoices/{$stu1IssuedId}")
            ->assertOk()
            ->assertJsonPath('data.invoice.id', $stu1IssuedId)
            ->assertJsonCount(1, 'data.invoice.items');
        $this->assertStringNotContainsString('Guardian Sensitive', (string) $myDetail->getContent());

        // Student blocked from own draft, another student's invoice, and non-existent invoice ID
        $this->actingAs($stu1['user'])->getJson("/api/student/invoices/{$stu1DraftId}")->assertStatus(403);
        $this->actingAs($stu1['user'])->getJson("/api/student/invoices/{$stu2IssuedId}")->assertStatus(403);
        $this->actingAs($stu1['user'])->getJson('/api/student/invoices/999999')->assertStatus(403);

        // Non-student roles cannot access /api/student/invoices*
        foreach ([$superAdmin, $admin, $registrar, $admissions, $finance, $teacher] as $staff) {
            $this->actingAs($staff)->getJson('/api/student/invoices')->assertStatus(403);
            $this->actingAs($staff)->getJson("/api/student/invoices/{$stu1IssuedId}")->assertStatus(403);
        }
    }
}
