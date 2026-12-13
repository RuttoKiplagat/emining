<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\EnrollmentStatus;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\StudentAccountStatus;
use App\Enums\StudentStatus;
use App\Models\AcademicYear;
use App\Models\Department;
use App\Models\FeeStructure;
use App\Models\Intake;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Program;
use App\Models\Role;
use App\Models\Semester;
use App\Models\StudentAccount;
use App\Models\StudentEnrollment;
use App\Models\StudentGuardian;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\StudentAccountService;
use App\Services\StudentInvoiceService;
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
use LogicException;
use Tests\TestCase;

class Stage63PaymentAllocationTest extends TestCase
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

    /**
     * @return array<string, mixed>
     */
    private function createAcademicFixture(): array
    {
        $dept = Department::factory()->create(['code' => 'S63-ICT', 'name' => 'Computing & Engineering', 'is_active' => true]);
        $program = Program::factory()->create(['department_id' => $dept->id, 'code' => 'S63-DIT', 'name' => 'Diploma in IT', 'is_active' => true]);

        $ay = AcademicYear::factory()->create([
            'code' => 'S63-AY26',
            'name' => 'Academic Year 2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
            'is_current' => true,
        ]);

        $sem = Semester::factory()->create([
            'academic_year_id' => $ay->id,
            'code' => 'S63-SEM1',
            'name' => 'Semester 1 2026',
            'start_date' => '2026-01-05',
            'end_date' => '2026-04-30',
            'is_active' => true,
            'is_current' => true,
        ]);

        $intake = Intake::factory()->create([
            'academic_year_id' => $ay->id,
            'name' => 'Jan 2026 Intake',
            'start_date' => '2026-01-05',
            'end_date' => '2026-04-30',
            'is_active' => true,
        ]);

        return compact('dept', 'program', 'ay', 'sem', 'intake');
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @return array{user: User, student: StudentProfile, enrollment: StudentEnrollment, account: ?StudentAccount}
     */
    private function createEnrolledStudent(array $fixture, bool $provisionAccount = true): array
    {
        static $seq = 1;
        $num = $seq++;

        $user = $this->createUserWithRole('student', [
            'name' => "S63 Student {$num}",
            'email' => "s63_student_{$num}@example.test",
            'username' => "s63stu{$num}",
        ]);

        $student = StudentProfile::factory()->create([
            'user_id' => $user->id,
            'admission_number' => 'ETI/2026/63'.str_pad((string) $num, 3, '0', STR_PAD_LEFT),
            'first_name' => 'Stage63First'.$num,
            'last_name' => 'Stage63Last'.$num,
            'national_id' => 'NATID63'.str_pad((string) $num, 4, '0', STR_PAD_LEFT),
            'program_id' => $fixture['program']->id,
            'intake_id' => $fixture['intake']->id,
            'status' => StudentStatus::ACTIVE->value,
        ]);

        StudentGuardian::create([
            'student_profile_id' => $student->id,
            'full_name' => 'Secret Guardian '.$num,
            'relationship' => 'parent',
            'phone' => '+254711000'.str_pad((string) $num, 3, '0', STR_PAD_LEFT),
            'is_primary' => true,
        ]);

        $enrollment = StudentEnrollment::create([
            'student_profile_id' => $student->id,
            'program_id' => $fixture['program']->id,
            'academic_year_id' => $fixture['ay']->id,
            'semester_id' => $fixture['sem']->id,
            'intake_id' => $fixture['intake']->id,
            'enrollment_date' => '2026-01-10',
            'status' => EnrollmentStatus::ACTIVE->value,
            'created_by' => $user->id,
        ]);

        $account = null;
        if ($provisionAccount) {
            $account = app(StudentAccountService::class)->ensureAccountForStudent($student->id, $user);
        }

        return compact('user', 'student', 'enrollment', 'account');
    }

    private function createIssuedInvoice(
        array $fixture,
        StudentProfile $student,
        User $actor,
        string $amount = '10000.00',
        string $name = 'Tuition Fee',
        bool $saveAsDraft = false
    ): Invoice {
        static $feeSeq = 1;
        $idx = $feeSeq++;

        $fee = FeeStructure::create([
            'code' => 'FEE-S63-'.str_pad((string) $idx, 4, '0', STR_PAD_LEFT),
            'name' => $name.' '.$idx,
            'program_id' => $fixture['program']->id,
            'academic_year_id' => $fixture['ay']->id,
            'semester_id' => $fixture['sem']->id,
            'intake_id' => $fixture['intake']->id,
            'amount' => $amount,
            'currency' => 'KES',
            'type' => 'tuition',
            'is_mandatory' => false,
            'is_active' => true,
            'criteria_hash' => hash('sha256', "s63-fee-{$idx}-".uniqid('', true)),
        ]);

        return app(StudentInvoiceService::class)->generateInvoice([
            'student_profile_id' => $student->id,
            'academic_year_id' => $fixture['ay']->id,
            'semester_id' => $fixture['sem']->id,
            'fee_structure_ids' => [$fee->id],
            'issue_date' => '2026-01-15',
            'due_date' => '2026-02-15',
            'save_as_draft' => $saveAsDraft,
            'description' => "{$name} #{$idx}",
        ], $actor);
    }

    public function test_valid_manual_payment_recording_all_channels_with_receipt_number_and_snapshots(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $student = $stuCtx['student'];

        $channels = [
            ['payment_method' => PaymentMethod::CASH->value, 'amount' => '1500.00', 'external_reference' => null],
            ['payment_method' => PaymentMethod::BANK_TRANSFER->value, 'amount' => '2500.50', 'external_reference' => 'KCB-TRF-001'],
            ['payment_method' => PaymentMethod::BANK_DEPOSIT->value, 'amount' => '3200.25', 'external_reference' => 'SLIP-DEP-002'],
            ['payment_method' => PaymentMethod::CHEQUE->value, 'amount' => '4100.00', 'external_reference' => 'CHQ-778899'],
            ['payment_method' => PaymentMethod::OTHER->value, 'amount' => '500.00', 'external_reference' => null],
        ];

        $year = date('Y');
        foreach ($channels as $idx => $spec) {
            $res = $this->actingAs($finance)->postJson('/api/finance/payments/record', [
                'student_profile_id' => $student->id,
                'payment_method' => $spec['payment_method'],
                'amount' => $spec['amount'],
                'payment_date' => '2026-03-'.str_pad((string) ($idx + 10), 2, '0', STR_PAD_LEFT),
                'external_reference' => $spec['external_reference'],
                'description' => "Channel check {$spec['payment_method']}",
            ]);

            $res->assertStatus(201)
                ->assertJsonPath('data.payment_method', $spec['payment_method'])
                ->assertJsonPath('data.status', PaymentStatus::COMPLETED->value)
                ->assertJsonPath('data.verification_status', 'manual_entry')
                ->assertJsonPath('data.student_name', "{$student->first_name} {$student->last_name}")
                ->assertJsonPath('data.admission_number', $student->admission_number);

            $receipt = (string) $res->json('data.receipt_number');
            $this->assertMatchesRegularExpression("/^RCP-{$year}-\\d{6}$/", $receipt);

            $payment = Payment::findOrFail((int) $res->json('data.id'));
            $this->assertSame($spec['amount'], Money::fromDecimalString($payment->amount));
            $this->assertSame('0.00', Money::fromDecimalString($payment->allocated_amount));
            $this->assertSame($spec['amount'], Money::fromDecimalString($payment->unallocated_amount));
            $this->assertSame("{$student->first_name} {$student->last_name}", $payment->student_name_snapshot);
            $this->assertSame($student->admission_number, $payment->admission_number_snapshot);
        }
    }

    public function test_invalid_payment_amount_rejected(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);

        foreach ([0, '0.00', -150, '-1.00'] as $badAmount) {
            $this->actingAs($finance)->postJson('/api/finance/payments/record', [
                'student_profile_id' => $stuCtx['student']->id,
                'payment_method' => PaymentMethod::CASH->value,
                'amount' => $badAmount,
                'payment_date' => '2026-03-10',
            ])->assertStatus(422)->assertJsonValidationErrors(['amount']);
        }
    }

    public function test_missing_external_reference_for_bank_and_cheque_rejected(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);

        foreach ([PaymentMethod::BANK_TRANSFER->value, PaymentMethod::BANK_DEPOSIT->value, PaymentMethod::CHEQUE->value] as $method) {
            $this->actingAs($finance)->postJson('/api/finance/payments/record', [
                'student_profile_id' => $stuCtx['student']->id,
                'payment_method' => $method,
                'amount' => 2500,
                'payment_date' => '2026-03-10',
            ])->assertStatus(422)->assertJsonValidationErrors(['external_reference']);
        }
    }

    public function test_closed_or_missing_account_and_currency_mismatch_rejected(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $unprovisioned = $this->createEnrolledStudent($fixture, provisionAccount: false);
        $activeCtx = $this->createEnrolledStudent($fixture, provisionAccount: true);

        $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $unprovisioned['student']->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => 1000,
            'payment_date' => '2026-03-10',
        ])->assertStatus(422)->assertJsonValidationErrors(['student_account_id']);

        $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $activeCtx['student']->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => 1000,
            'currency' => 'USD',
            'payment_date' => '2026-03-10',
        ])->assertStatus(422)->assertJsonValidationErrors(['currency']);

        $activeCtx['account']->update(['status' => StudentAccountStatus::CLOSED->value]);

        $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $activeCtx['student']->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => 1000,
            'payment_date' => '2026-03-10',
        ])->assertStatus(422)->assertJsonValidationErrors(['student_account_id']);
    }

    public function test_valid_partial_invoice_payment_updates_status_to_partially_paid(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $invoice = $this->createIssuedInvoice($fixture, $stuCtx['student'], $finance, '10000.00');

        $res = $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuCtx['student']->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '4000.00',
            'payment_date' => '2026-03-11',
            'allocations' => [
                ['invoice_id' => $invoice->id, 'amount' => '4000.00', 'notes' => 'First installment'],
            ],
        ]);

        $res->assertStatus(201)
            ->assertJsonPath('data.allocation_state', 'allocated');

        $this->assertEqualsWithDelta(4000.00, $res->json('data.allocated_amount'), 0.001);
        $this->assertEqualsWithDelta(0.00, $res->json('data.unallocated_amount'), 0.001);

        $invoice->refresh();
        $this->assertSame(InvoiceStatus::PARTIALLY_PAID->value, $invoice->status);
        $this->assertSame('4000.00', Money::fromDecimalString($invoice->amount_paid));
        $this->assertSame('6000.00', Money::fromDecimalString($invoice->balance));

        $account = $stuCtx['account']->fresh();
        $this->assertSame('10000.00', Money::fromDecimalString($account->total_billed));
        $this->assertSame('4000.00', Money::fromDecimalString($account->total_paid));
        $this->assertSame('6000.00', Money::fromDecimalString($account->balance));
    }

    public function test_multiple_payments_applied_sequentially_to_same_invoice_reach_paid(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $invoice = $this->createIssuedInvoice($fixture, $stuCtx['student'], $finance, '9000.00');

        $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuCtx['student']->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '3500.00',
            'payment_date' => '2026-03-10',
            'allocations' => [['invoice_id' => $invoice->id, 'amount' => '3500.00']],
        ])->assertStatus(201);

        $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuCtx['student']->id,
            'payment_method' => PaymentMethod::BANK_TRANSFER->value,
            'amount' => '5500.00',
            'external_reference' => 'TRF-INV-FINAL',
            'payment_date' => '2026-03-12',
            'allocations' => [['invoice_id' => $invoice->id, 'amount' => '5500.00']],
        ])->assertStatus(201);

        $invoice->refresh();
        $this->assertSame(InvoiceStatus::PAID->value, $invoice->status);
        $this->assertSame('9000.00', Money::fromDecimalString($invoice->amount_paid));
        $this->assertSame('0.00', Money::fromDecimalString($invoice->balance));
        $this->assertCount(2, $invoice->allocations);
    }

    public function test_single_payment_allocated_across_multiple_eligible_invoices_on_record(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $inv1 = $this->createIssuedInvoice($fixture, $stuCtx['student'], $finance, '6000.00', 'Tuition');
        $inv2 = $this->createIssuedInvoice($fixture, $stuCtx['student'], $finance, '12000.00', 'Boarding');

        $res = $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuCtx['student']->id,
            'payment_method' => PaymentMethod::BANK_DEPOSIT->value,
            'amount' => '20000.00',
            'external_reference' => 'DEP-MULTI-001',
            'payment_date' => '2026-03-12',
            'allocations' => [
                ['invoice_id' => $inv1->id, 'amount' => '6000.00', 'notes' => 'Settle tuition'],
                ['invoice_id' => $inv2->id, 'amount' => '10000.00', 'notes' => 'Partial boarding'],
            ],
        ]);

        $res->assertStatus(201)
            ->assertJsonPath('data.allocation_state', 'partial')
            ->assertJsonPath('data.can_allocate', true);

        $this->assertEqualsWithDelta(16000.00, $res->json('data.allocated_amount'), 0.001);
        $this->assertEqualsWithDelta(4000.00, $res->json('data.unallocated_amount'), 0.001);

        $inv1->refresh();
        $inv2->refresh();
        $this->assertSame(InvoiceStatus::PAID->value, $inv1->status);
        $this->assertSame('0.00', Money::fromDecimalString($inv1->balance));
        $this->assertSame(InvoiceStatus::PARTIALLY_PAID->value, $inv2->status);
        $this->assertSame('2000.00', Money::fromDecimalString($inv2->balance));

        $account = $stuCtx['account']->fresh();
        $this->assertSame('18000.00', Money::fromDecimalString($account->total_billed));
        $this->assertSame('20000.00', Money::fromDecimalString($account->total_paid));
        $this->assertSame('0.00', Money::fromDecimalString($account->balance));
        $this->assertSame('2000.00', Money::fromDecimalString($account->credit_balance));
    }

    public function test_unallocated_payment_allocated_post_creation_across_multiple_invoices(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $inv1 = $this->createIssuedInvoice($fixture, $stuCtx['student'], $finance, '4000.00', 'Exam Fee');
        $inv2 = $this->createIssuedInvoice($fixture, $stuCtx['student'], $finance, '8000.00', 'Workshop Fee');

        $recordRes = $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuCtx['student']->id,
            'payment_method' => PaymentMethod::CHEQUE->value,
            'amount' => '12000.00',
            'external_reference' => 'CHQ-POST-ALLOC',
            'payment_date' => '2026-03-14',
        ]);
        $recordRes->assertStatus(201)->assertJsonPath('data.allocation_state', 'unallocated');

        $paymentId = (int) $recordRes->json('data.id');

        $allocRes = $this->actingAs($finance)->postJson("/api/finance/payments/{$paymentId}/allocate", [
            'allocations' => [
                ['invoice_id' => $inv1->id, 'amount' => '4000.00'],
                ['invoice_id' => $inv2->id, 'amount' => '8000.00'],
            ],
        ]);

        $allocRes->assertOk()
            ->assertJsonPath('data.allocation_state', 'allocated')
            ->assertJsonPath('data.can_allocate', false);

        $this->assertEqualsWithDelta(12000.00, $allocRes->json('data.allocated_amount'), 0.001);
        $this->assertEqualsWithDelta(0.00, $allocRes->json('data.unallocated_amount'), 0.001);

        $inv1->refresh();
        $inv2->refresh();
        $this->assertSame(InvoiceStatus::PAID->value, $inv1->status);
        $this->assertSame(InvoiceStatus::PAID->value, $inv2->status);
    }

    public function test_bcmath_decimal_invoice_and_payment_balance_precision(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $inv1 = $this->createIssuedInvoice($fixture, $stuCtx['student'], $finance, '3333.33', 'Precision A');
        $inv2 = $this->createIssuedInvoice($fixture, $stuCtx['student'], $finance, '1666.67', 'Precision B');

        $res = $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuCtx['student']->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '4111.12',
            'payment_date' => '2026-03-15',
            'allocations' => [
                ['invoice_id' => $inv1->id, 'amount' => '2444.45'],
                ['invoice_id' => $inv2->id, 'amount' => '1666.66'],
            ],
        ]);

        $res->assertStatus(201);

        $payment = Payment::findOrFail((int) $res->json('data.id'));
        $this->assertSame('4111.11', Money::fromDecimalString($payment->allocated_amount));
        $this->assertSame('0.01', Money::fromDecimalString($payment->unallocated_amount));

        $inv1->refresh();
        $inv2->refresh();
        $this->assertSame('2444.45', Money::fromDecimalString($inv1->amount_paid));
        $this->assertSame('888.88', Money::fromDecimalString($inv1->balance));
        $this->assertSame('1666.66', Money::fromDecimalString($inv2->amount_paid));
        $this->assertSame('0.01', Money::fromDecimalString($inv2->balance));
        $this->assertSame(InvoiceStatus::PARTIALLY_PAID->value, $inv2->status);
    }

    public function test_over_allocation_of_available_payment_balance_prevented(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $inv1 = $this->createIssuedInvoice($fixture, $stuCtx['student'], $finance, '5000.00');
        $inv2 = $this->createIssuedInvoice($fixture, $stuCtx['student'], $finance, '5000.00');

        $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuCtx['student']->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '6000.00',
            'payment_date' => '2026-03-15',
            'allocations' => [
                ['invoice_id' => $inv1->id, 'amount' => '4000.00'],
                ['invoice_id' => $inv2->id, 'amount' => '2000.01'],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['allocations']);

        $this->assertSame(0, Payment::count());
    }

    public function test_overpayment_beyond_invoice_remaining_balance_prevented(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $invoice = $this->createIssuedInvoice($fixture, $stuCtx['student'], $finance, '5000.00');

        $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuCtx['student']->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '7000.00',
            'payment_date' => '2026-03-15',
            'allocations' => [
                ['invoice_id' => $invoice->id, 'amount' => '5000.01'],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['allocations']);

        $this->assertSame(0, Payment::count());
    }

    public function test_cross_student_invoice_allocation_rejected(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuA = $this->createEnrolledStudent($fixture);
        $stuB = $this->createEnrolledStudent($fixture);
        $invB = $this->createIssuedInvoice($fixture, $stuB['student'], $finance, '5000.00');

        $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuA['student']->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '3000.00',
            'payment_date' => '2026-03-15',
            'allocations' => [
                ['invoice_id' => $invB->id, 'amount' => '3000.00'],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['invoice_id']);

        $this->assertSame(0, Payment::count());
    }

    public function test_duplicate_receipt_number_prevented(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);

        $first = $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuCtx['student']->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '1000.00',
            'payment_date' => '2026-03-15',
            'receipt_number' => 'RCP-2026-999001',
        ]);
        $first->assertStatus(201);

        $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuCtx['student']->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '1200.00',
            'payment_date' => '2026-03-15',
            'receipt_number' => 'RCP-2026-999001',
        ])->assertStatus(422)->assertJsonValidationErrors(['receipt_number']);
    }

    public function test_duplicate_external_reference_and_reference_number_prevented(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);

        $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuCtx['student']->id,
            'payment_method' => PaymentMethod::BANK_TRANSFER->value,
            'amount' => '2500.00',
            'payment_date' => '2026-03-15',
            'external_reference' => 'BANK-TXN-884422',
        ])->assertStatus(201);

        $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuCtx['student']->id,
            'payment_method' => PaymentMethod::BANK_DEPOSIT->value,
            'amount' => '3000.00',
            'payment_date' => '2026-03-16',
            'external_reference' => 'BANK-TXN-884422',
        ])->assertStatus(422)->assertJsonValidationErrors(['external_reference']);
    }

    public function test_idempotency_key_prevents_duplicate_submission(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $key = 'idem-stage63-doubleclick-check';

        $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuCtx['student']->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '1800.00',
            'payment_date' => '2026-03-15',
            'idempotency_key' => $key,
        ])->assertStatus(201);

        $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuCtx['student']->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '1800.00',
            'payment_date' => '2026-03-15',
            'idempotency_key' => $key,
        ])->assertStatus(422)->assertJsonValidationErrors(['idempotency_key']);

        $this->assertSame(1, Payment::count());
    }

    public function test_duplicate_payment_invoice_allocation_prevented_by_service_and_db_constraint(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $invoice = $this->createIssuedInvoice($fixture, $stuCtx['student'], $finance, '10000.00');

        $payRes = $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuCtx['student']->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '8000.00',
            'payment_date' => '2026-03-15',
            'allocations' => [['invoice_id' => $invoice->id, 'amount' => '3000.00']],
        ])->assertStatus(201);

        $paymentId = (int) $payRes->json('data.id');

        // Re-allocating the same payment to the same invoice fails cleanly at service layer
        $this->actingAs($finance)->postJson("/api/finance/payments/{$paymentId}/allocate", [
            'allocations' => [['invoice_id' => $invoice->id, 'amount' => '2000.00']],
        ])->assertStatus(422)->assertJsonValidationErrors(['allocations']);

        // Direct DB duplicate violates unique constraint uq_s63_payment_invoice_alloc
        $this->expectException(UniqueConstraintViolationException::class);
        PaymentAllocation::create([
            'payment_id' => $paymentId,
            'invoice_id' => $invoice->id,
            'student_profile_id' => $stuCtx['student']->id,
            'student_account_id' => $stuCtx['account']->id,
            'amount' => '1000.00',
            'allocated_at' => now(),
            'allocated_by' => $finance->id,
        ]);
    }

    public function test_atomic_rollback_on_second_invoice_failure_leaves_zero_partial_state(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuA = $this->createEnrolledStudent($fixture);
        $stuB = $this->createEnrolledStudent($fixture);
        $invA1 = $this->createIssuedInvoice($fixture, $stuA['student'], $finance, '5000.00');
        $invB1 = $this->createIssuedInvoice($fixture, $stuB['student'], $finance, '5000.00');

        // First allocation line is valid, second invoice belongs to another student -> entire transaction must roll back
        $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuA['student']->id,
            'payment_method' => PaymentMethod::BANK_TRANSFER->value,
            'amount' => '7000.00',
            'external_reference' => 'TXN-ROLLBACK-001',
            'payment_date' => '2026-03-16',
            'allocations' => [
                ['invoice_id' => $invA1->id, 'amount' => '3000.00'],
                ['invoice_id' => $invB1->id, 'amount' => '4000.00'],
            ],
        ])->assertStatus(422);

        $this->assertSame(0, Payment::count());
        $this->assertSame(0, PaymentAllocation::count());
        $invA1->refresh();
        $this->assertSame(InvoiceStatus::ISSUED->value, $invA1->status);
        $this->assertSame('0.00', Money::fromDecimalString($invA1->amount_paid));
        $this->assertSame('5000.00', Money::fromDecimalString($stuA['account']->fresh()->balance));
    }

    public function test_cancelled_draft_and_paid_invoice_allocation_rejected(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);

        $draftInv = $this->createIssuedInvoice($fixture, $stuCtx['student'], $finance, '4000.00', 'Draft', saveAsDraft: true);
        $cancelledInv = $this->createIssuedInvoice($fixture, $stuCtx['student'], $finance, '4000.00', 'Cancelled');
        app(StudentInvoiceService::class)->cancelInvoice($cancelledInv, 'Erroneous charge', $finance);
        $paidInv = $this->createIssuedInvoice($fixture, $stuCtx['student'], $finance, '2000.00', 'Settled');

        $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuCtx['student']->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '2000.00',
            'payment_date' => '2026-03-14',
            'allocations' => [['invoice_id' => $paidInv->id, 'amount' => '2000.00']],
        ])->assertStatus(201);

        foreach ([$draftInv, $cancelledInv, $paidInv] as $ineligible) {
            $this->actingAs($finance)->postJson('/api/finance/payments/record', [
                'student_profile_id' => $stuCtx['student']->id,
                'payment_method' => PaymentMethod::CASH->value,
                'amount' => '1000.00',
                'payment_date' => '2026-03-15',
                'allocations' => [['invoice_id' => $ineligible->id, 'amount' => '1000.00']],
            ])->assertStatus(422)->assertJsonValidationErrors(['invoice_id']);
        }
    }

    public function test_confirmed_payment_and_allocation_immutability_guards_and_no_mutation_routes(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $invoice = $this->createIssuedInvoice($fixture, $stuCtx['student'], $finance, '5000.00');

        $payRes = $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuCtx['student']->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '3000.00',
            'payment_date' => '2026-03-15',
            'allocations' => [['invoice_id' => $invoice->id, 'amount' => '3000.00']],
        ])->assertStatus(201);

        $payment = Payment::findOrFail((int) $payRes->json('data.id'));
        $allocation = PaymentAllocation::where('payment_id', $payment->id)->firstOrFail();

        // No HTTP PUT/PATCH/DELETE endpoints exist for payments
        $putRes = $this->actingAs($finance)->putJson("/api/finance/payments/{$payment->id}", ['amount' => 100]);
        $this->assertTrue(in_array($putRes->status(), [404, 405], true));
        $delRes = $this->actingAs($finance)->deleteJson("/api/finance/payments/{$payment->id}");
        $this->assertTrue(in_array($delRes->status(), [404, 405], true));

        // Model guard rejects altering confirmed amount
        try {
            $payment->update(['amount' => '9999.00']);
            $this->fail('Expected LogicException when modifying confirmed payment amount.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('immutable', $e->getMessage());
        }

        // Model guard rejects deleting confirmed payment
        try {
            $payment->fresh()->delete();
            $this->fail('Expected LogicException when deleting confirmed payment.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('permanent financial records', $e->getMessage());
        }

        // Model guard rejects modifying or deleting confirmed allocation
        try {
            $allocation->update(['amount' => '500.00']);
            $this->fail('Expected LogicException when modifying confirmed allocation.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('immutable', $e->getMessage());
        }

        try {
            $allocation->fresh()->delete();
            $this->fail('Expected LogicException when deleting confirmed allocation.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('cannot be deleted', $e->getMessage());
        }
    }

    public function test_multi_criteria_payment_filtering_and_pagination(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $invoice = $this->createIssuedInvoice($fixture, $stuCtx['student'], $finance, '10000.00');

        $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuCtx['student']->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '2500.00',
            'payment_date' => '2026-02-10',
            'allocations' => [['invoice_id' => $invoice->id, 'amount' => '2500.00']],
        ])->assertStatus(201);

        $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuCtx['student']->id,
            'payment_method' => PaymentMethod::BANK_TRANSFER->value,
            'amount' => '5000.00',
            'external_reference' => 'FILTER-EQ-999',
            'payment_date' => '2026-03-10',
        ])->assertStatus(201);

        $this->actingAs($finance)->getJson('/api/finance/payments?payment_method=bank_transfer')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.external_reference', 'FILTER-EQ-999');

        $this->actingAs($finance)->getJson('/api/finance/payments?allocation_status=unallocated')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.allocation_state', 'unallocated');

        $this->actingAs($finance)->getJson('/api/finance/payments?search=FILTER-EQ-999')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->actingAs($finance)->getJson('/api/finance/payments?date_from=2026-03-01&date_to=2026-03-31&per_page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 1);
    }

    public function test_finance_overview_payments_summary_and_zero_ledger_double_counting(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $inv = $this->createIssuedInvoice($fixture, $stuCtx['student'], $finance, '10000.00');

        // 1. Partial allocated payment of 4000, leaving 2000 unallocated (total cash paid = 6000)
        $payRes = $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuCtx['student']->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '6000.00',
            'payment_date' => now()->toDateString(),
            'allocations' => [['invoice_id' => $inv->id, 'amount' => '4000.00']],
        ])->assertStatus(201);

        $paymentId = (int) $payRes->json('data.id');

        // Confirm zero double counting: total_paid stays 6000 (not 10000!), balance is 4000
        $account = $stuCtx['account']->fresh();
        $this->assertSame('10000.00', Money::fromDecimalString($account->total_billed));
        $this->assertSame('6000.00', Money::fromDecimalString($account->total_paid));
        $this->assertSame('4000.00', Money::fromDecimalString($account->balance));

        // 2. Allocate another 4000 post-creation -> balance becomes 2000, total_paid STILL 6000!
        $this->actingAs($finance)->postJson("/api/finance/payments/{$paymentId}/allocate", [
            'allocations' => [['invoice_id' => $inv->id, 'amount' => '4000.00']],
        ])->assertStatus(422); // Same payment + same invoice already allocated cleanly throws 422

        // Record second payment of 2000 on same invoice
        $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuCtx['student']->id,
            'payment_method' => PaymentMethod::OTHER->value,
            'amount' => '2000.00',
            'payment_date' => now()->toDateString(),
            'allocations' => [['invoice_id' => $inv->id, 'amount' => '2000.00']],
        ])->assertStatus(201);

        $account->refresh();
        $this->assertSame('8000.00', Money::fromDecimalString($account->total_paid));
        $this->assertSame('2000.00', Money::fromDecimalString($account->balance));

        $overview = $this->actingAs($finance)->getJson('/api/finance/overview');
        $overview->assertOk();
        $this->assertSame(2, $overview->json('payments_summary.total_payments'));
        $this->assertEqualsWithDelta(8000.00, $overview->json('payments_summary.total_collected'), 0.001);
        $this->assertEqualsWithDelta(6000.00, $overview->json('payments_summary.total_allocated'), 0.001);
        $this->assertEqualsWithDelta(2000.00, $overview->json('payments_summary.total_unallocated'), 0.001);
        $this->assertSame(1, $overview->json('payments_summary.unallocated_count'));

        // Check invoice payments & student account payments endpoints
        $this->actingAs($finance)->getJson("/api/finance/invoices/{$inv->id}/payments")
            ->assertOk()
            ->assertJsonCount(2, 'data.payments');

        $this->actingAs($finance)->getJson("/api/finance/student-account/{$stuCtx['student']->id}/payments")
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_seven_role_rbac_enforcement_on_finance_payment_endpoints(): void
    {
        $fixture = $this->createAcademicFixture();
        $superAdmin = $this->createUserWithRole('super_admin');
        $finance = $this->createUserWithRole('finance_officer');
        $admin = $this->createUserWithRole('admin');
        $registrar = $this->createUserWithRole('registrar');
        $admissions = $this->createUserWithRole('admissions_officer');
        $teacher = $this->createUserWithRole('teacher');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $invoice = $this->createIssuedInvoice($fixture, $stuCtx['student'], $finance, '10000.00');

        $payRes = $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuCtx['student']->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '4000.00',
            'payment_date' => '2026-03-16',
        ])->assertStatus(201);
        $paymentId = (int) $payRes->json('data.id');

        // super_admin & finance_officer can view, receipt, record, allocate
        foreach ([$superAdmin, $finance] as $privileged) {
            $this->actingAs($privileged)->getJson('/api/finance/payments')->assertOk();
            $this->actingAs($privileged)->getJson('/api/finance/payments/lookups')->assertOk();
            $this->actingAs($privileged)->getJson("/api/finance/payments/{$paymentId}")->assertOk();
            $this->actingAs($privileged)->getJson("/api/finance/payments/{$paymentId}/receipt")->assertOk();
        }

        $this->actingAs($superAdmin)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuCtx['student']->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '1000.00',
            'payment_date' => '2026-03-16',
        ])->assertStatus(201);

        // admin: read-only access allowed; mutating actions (record, allocate) forbidden
        $this->actingAs($admin)->getJson('/api/finance/payments')->assertOk();
        $this->actingAs($admin)->getJson("/api/finance/payments/{$paymentId}")->assertOk();
        $this->actingAs($admin)->getJson("/api/finance/payments/{$paymentId}/receipt")->assertOk();
        $this->actingAs($admin)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuCtx['student']->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '500.00',
            'payment_date' => '2026-03-16',
        ])->assertStatus(403);
        $this->actingAs($admin)->postJson("/api/finance/payments/{$paymentId}/allocate", [
            'allocations' => [['invoice_id' => $invoice->id, 'amount' => '1000.00']],
        ])->assertStatus(403);

        // Non-finance roles strictly 403 across all finance payment endpoints
        foreach ([$registrar, $admissions, $teacher, $stuCtx['user']] as $blocked) {
            $this->actingAs($blocked)->getJson('/api/finance/payments')->assertStatus(403);
            $this->actingAs($blocked)->getJson('/api/finance/payments/lookups')->assertStatus(403);
            $this->actingAs($blocked)->getJson("/api/finance/payments/student-open-invoices/{$stuCtx['student']->id}")->assertStatus(403);
            $this->actingAs($blocked)->getJson("/api/finance/payments/{$paymentId}")->assertStatus(403);
            $this->actingAs($blocked)->getJson("/api/finance/payments/{$paymentId}/receipt")->assertStatus(403);
            $this->actingAs($blocked)->postJson('/api/finance/payments/record', [
                'student_profile_id' => $stuCtx['student']->id,
                'payment_method' => PaymentMethod::CASH->value,
                'amount' => '500.00',
                'payment_date' => '2026-03-16',
            ])->assertStatus(403);
            $this->actingAs($blocked)->postJson("/api/finance/payments/{$paymentId}/allocate", [
                'allocations' => [['invoice_id' => $invoice->id, 'amount' => '1000.00']],
            ])->assertStatus(403);
        }
    }

    public function test_student_portal_lists_only_own_confirmed_payments_and_excludes_pending_and_pii(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuA = $this->createEnrolledStudent($fixture);
        $stuB = $this->createEnrolledStudent($fixture);
        $invA = $this->createIssuedInvoice($fixture, $stuA['student'], $finance, '10000.00');

        // Confirmed payment for Student A
        $confirmedRes = $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuA['student']->id,
            'payment_method' => PaymentMethod::BANK_TRANSFER->value,
            'amount' => '4500.00',
            'external_reference' => 'STU-A-TXN-1',
            'payment_date' => '2026-03-17',
            'allocations' => [['invoice_id' => $invA->id, 'amount' => '4500.00']],
        ])->assertStatus(201);

        // Pending payment for Student A (must NOT show up in student portal)
        $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuA['student']->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '900.00',
            'payment_date' => '2026-03-17',
            'status' => PaymentStatus::PENDING->value,
        ])->assertStatus(201);

        // Confirmed payment for Student B
        $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuB['student']->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '3000.00',
            'payment_date' => '2026-03-17',
        ])->assertStatus(201);

        $portalRes = $this->actingAs($stuA['user'])->getJson('/api/student/payments');
        $portalRes->assertOk()
            ->assertJsonPath('data.has_profile', true)
            ->assertJsonCount(1, 'data.payments')
            ->assertJsonPath('data.payments.0.id', $confirmedRes->json('data.id'));

        $raw = json_encode($portalRes->json());
        $this->assertStringNotContainsString((string) $stuA['student']->national_id, (string) $raw);
        $this->assertStringNotContainsString('Secret Guardian', (string) $raw);
    }

    public function test_student_portal_receipt_anti_idor_for_other_student_and_missing_id(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuA = $this->createEnrolledStudent($fixture);
        $stuB = $this->createEnrolledStudent($fixture);

        $payA = $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuA['student']->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '2500.00',
            'payment_date' => '2026-03-17',
        ])->assertStatus(201);

        $payPendingA = $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuA['student']->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '750.00',
            'payment_date' => '2026-03-17',
            'status' => PaymentStatus::PENDING->value,
        ])->assertStatus(201);

        $payB = $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuB['student']->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '3200.00',
            'payment_date' => '2026-03-17',
        ])->assertStatus(201);

        $payAId = (int) $payA->json('data.id');
        $pendingAId = (int) $payPendingA->json('data.id');
        $payBId = (int) $payB->json('data.id');

        // Own confirmed receipt works cleanly without leaking sensitive PII
        $receiptRes = $this->actingAs($stuA['user'])->getJson("/api/student/payments/{$payAId}/receipt");
        $receiptRes->assertOk()
            ->assertJsonPath('data.payment.id', $payAId);
        $this->actingAs($stuA['user'])->getJson("/api/student/payments/{$payAId}")->assertOk();

        // Cross-student IDOR & non-existent ID return indistinguishable 403
        $this->actingAs($stuA['user'])->getJson("/api/student/payments/{$payBId}")->assertStatus(403);
        $this->actingAs($stuA['user'])->getJson("/api/student/payments/{$payBId}/receipt")->assertStatus(403);
        $this->actingAs($stuA['user'])->getJson('/api/student/payments/999999')->assertStatus(403);
        $this->actingAs($stuA['user'])->getJson('/api/student/payments/999999/receipt')->assertStatus(403);
        $this->actingAs($stuA['user'])->getJson("/api/student/payments/{$pendingAId}/receipt")->assertStatus(403);
    }

    public function test_lookups_and_student_open_invoices_endpoints_enforce_eligibility(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $openInv = $this->createIssuedInvoice($fixture, $stuCtx['student'], $finance, '7500.00', 'Open Tuition');
        $draftInv = $this->createIssuedInvoice($fixture, $stuCtx['student'], $finance, '2500.00', 'Draft', saveAsDraft: true);

        $lookups = $this->actingAs($finance)->getJson("/api/finance/payments/lookups?student_profile_id={$stuCtx['student']->id}");
        $lookups->assertOk()
            ->assertJsonPath('default_currency', 'KES')
            ->assertJsonCount(1, 'open_invoices')
            ->assertJsonPath('open_invoices.0.id', $openInv->id);

        $openRes = $this->actingAs($finance)->getJson("/api/finance/payments/student-open-invoices/{$stuCtx['student']->id}");
        $openRes->assertOk()
            ->assertJsonCount(1, 'data.invoices')
            ->assertJsonPath('data.invoices.0.id', $openInv->id);

        $ids = array_column($openRes->json('data.invoices'), 'id');
        $this->assertNotContains($draftInv->id, $ids);
    }

    public function test_invoice_details_and_student_ledger_integrate_allocations_accurately(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $inv = $this->createIssuedInvoice($fixture, $stuCtx['student'], $finance, '10000.00', 'Term Fees');

        $payRes = $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuCtx['student']->id,
            'payment_method' => PaymentMethod::BANK_TRANSFER->value,
            'amount' => '6500.00',
            'external_reference' => 'INV-LEDGER-SYNC-1',
            'payment_date' => '2026-03-18',
            'allocations' => [['invoice_id' => $inv->id, 'amount' => '5000.00']],
        ])->assertStatus(201);

        $invDetail = $this->actingAs($finance)->getJson("/api/finance/invoices/{$inv->id}");
        $invDetail->assertOk()
            ->assertJsonPath('data.status', InvoiceStatus::PARTIALLY_PAID->value)
            ->assertJsonCount(1, 'data.payments');
        $this->assertEqualsWithDelta(5000.00, $invDetail->json('data.payments.0.amount'), 0.001);
        $this->assertEqualsWithDelta(6500.00, $invDetail->json('data.payments.0.payment_total_amount'), 0.001);
        $this->assertSame($payRes->json('data.receipt_number'), $invDetail->json('data.payments.0.receipt_number'));

        $ledgerDetail = $this->actingAs($finance)->getJson("/api/finance/student-account/{$stuCtx['student']->id}");
        $ledgerDetail->assertOk();
        $this->assertEqualsWithDelta(10000.00, $ledgerDetail->json('account.total_billed'), 0.001);
        $this->assertEqualsWithDelta(6500.00, $ledgerDetail->json('account.total_paid'), 0.001);
        $this->assertEqualsWithDelta(3500.00, $ledgerDetail->json('account.balance'), 0.001);
        $this->assertCount(1, $ledgerDetail->json('payments'));
    }
}
