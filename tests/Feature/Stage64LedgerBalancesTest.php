<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\EnrollmentStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\StudentStatus;
use App\Models\AcademicYear;
use App\Models\Department;
use App\Models\FeeStructure;
use App\Models\Intake;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Program;
use App\Models\Role;
use App\Models\Semester;
use App\Models\StudentAccount;
use App\Models\StudentEnrollment;
use App\Models\StudentGuardian;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\PaymentAllocationService;
use App\Services\ReportService;
use App\Services\StudentAccountService;
use App\Services\StudentInvoiceService;
use App\Services\StudentLedgerService;
use App\Support\Money;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\Phase10TimetableSeeder;
use Database\Seeders\Phase11DocumentsSeeder;
use Database\Seeders\Phase12ReportsSeeder;
use Database\Seeders\Phase6PermissionsSeeder;
use Database\Seeders\Phase7PermissionsSeeder;
use Database\Seeders\Phase8FinanceSeeder;
use Database\Seeders\Phase9AdmissionsSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Stage64LedgerBalancesTest extends TestCase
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
        $dept = Department::factory()->create(['code' => 'S64-ICT', 'name' => 'Computing & Finance', 'is_active' => true]);
        $program = Program::factory()->create(['department_id' => $dept->id, 'code' => 'S64-DIT', 'name' => 'Diploma in Software Engineering', 'is_active' => true]);

        $ay = AcademicYear::factory()->create([
            'code' => 'S64-AY26',
            'name' => 'Academic Year 2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
            'is_current' => true,
        ]);

        $sem = Semester::factory()->create([
            'academic_year_id' => $ay->id,
            'code' => 'S64-SEM1',
            'name' => 'Semester 1 2026',
            'start_date' => '2026-01-05',
            'end_date' => '2026-06-30',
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
     * @return array{user: User, student: StudentProfile, enrollment: StudentEnrollment, account: StudentAccount}
     */
    private function createEnrolledStudent(array $fixture): array
    {
        static $seq = 1;
        $num = $seq++;

        $user = $this->createUserWithRole('student', [
            'name' => "S64 Student {$num}",
            'email' => "s64_student_{$num}@example.test",
            'username' => "s64stu{$num}",
        ]);

        $student = StudentProfile::factory()->create([
            'user_id' => $user->id,
            'admission_number' => 'ETI/2026/64'.str_pad((string) $num, 3, '0', STR_PAD_LEFT),
            'first_name' => 'LedgerFirst'.$num,
            'last_name' => 'LedgerLast'.$num,
            'national_id' => 'NAT64PRIV'.str_pad((string) $num, 4, '0', STR_PAD_LEFT),
            'program_id' => $fixture['program']->id,
            'intake_id' => $fixture['intake']->id,
            'status' => StudentStatus::ACTIVE->value,
        ]);

        StudentGuardian::create([
            'student_profile_id' => $student->id,
            'full_name' => 'Private Guardian '.$num,
            'relationship' => 'parent',
            'phone' => '+254799000'.str_pad((string) $num, 3, '0', STR_PAD_LEFT),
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

        $account = app(StudentAccountService::class)->ensureAccountForStudent($student->id, $user);

        return compact('user', 'student', 'enrollment', 'account');
    }

    private function createFeeAndInvoice(
        array $fixture,
        StudentProfile $student,
        User $actor,
        string $amount,
        string $name,
        string $issueDate = '2026-01-15',
        string $dueDate = '2026-02-15',
        bool $saveAsDraft = false
    ): Invoice {
        static $feeSeq = 1;
        $idx = $feeSeq++;

        $fee = FeeStructure::create([
            'code' => 'FEE-S64-'.str_pad((string) $idx, 4, '0', STR_PAD_LEFT),
            'name' => $name,
            'program_id' => $fixture['program']->id,
            'academic_year_id' => $fixture['ay']->id,
            'semester_id' => $fixture['sem']->id,
            'intake_id' => $fixture['intake']->id,
            'amount' => $amount,
            'currency' => 'KES',
            'type' => 'tuition',
            'is_mandatory' => false,
            'is_active' => true,
            'criteria_hash' => hash('sha256', "s64-fee-{$idx}-".uniqid('', true)),
        ]);

        return app(StudentInvoiceService::class)->generateInvoice([
            'student_profile_id' => $student->id,
            'academic_year_id' => $fixture['ay']->id,
            'semester_id' => $fixture['sem']->id,
            'fee_structure_ids' => [$fee->id],
            'issue_date' => $issueDate,
            'due_date' => $dueDate,
            'save_as_draft' => $saveAsDraft,
            'description' => $name,
        ], $actor);
    }

    public function test_authoritative_charges_draft_exclusion_cancelled_exclusion_and_pending_exclusion(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $student = $stuCtx['student'];

        // 1. Valid issued invoices (3333.33 + 1666.67 = 5000.00 exact bcmath)
        $this->createFeeAndInvoice($fixture, $student, $finance, '3333.33', 'Term 1 Tuition', '2026-01-15', '2026-02-15');
        $inv2 = $this->createFeeAndInvoice($fixture, $student, $finance, '1666.67', 'Lab Usage Fee', '2026-01-20', '2026-02-20');

        // 2. Draft invoice (must be excluded everywhere)
        $this->createFeeAndInvoice($fixture, $student, $finance, '9999.99', 'Draft Unpublished Charge', '2026-01-22', '2026-03-01', saveAsDraft: true);

        // 3. Cancelled unpaid invoice (must be excluded from active charges and balances)
        $toCancel = $this->createFeeAndInvoice($fixture, $student, $finance, '4500.00', 'Cancelled Erroneous Bill', '2026-01-25', '2026-02-25');
        app(StudentInvoiceService::class)->cancelInvoice($toCancel, 'Posted in error', $finance);

        // 4. Pending unverified payment (must not count as paid)
        app(PaymentAllocationService::class)->recordPayment([
            'student_profile_id' => $student->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '1500.00',
            'payment_date' => '2026-02-01',
            'status' => PaymentStatus::PENDING->value,
        ], $finance);

        // 5. Valid confirmed partial payment on inv2 (1000.00)
        app(PaymentAllocationService::class)->recordPayment([
            'student_profile_id' => $student->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '1000.00',
            'payment_date' => '2026-02-05',
            'allocations' => [['invoice_id' => $inv2->id, 'amount' => '1000.00']],
        ], $finance);

        $balances = app(StudentLedgerService::class)->calculateStudentBalances($student->id);
        $this->assertSame('5000.00', $balances['total_billed_raw']);
        $this->assertSame('1000.00', $balances['total_paid_raw']);
        $this->assertSame('1000.00', $balances['total_allocated_raw']);
        $this->assertSame('0.00', $balances['unallocated_credit_raw']);
        $this->assertSame('4000.00', $balances['balance_raw']);
        $this->assertSame('4000.00', $balances['invoice_outstanding_raw']);
        $this->assertSame(1, $balances['draft_invoices_count']);
        $this->assertSame(1, $balances['cancelled_invoices_count']);
        $this->assertSame(1, $balances['payments_count']);

        // Default ledger hides draft and cancelled charges; include_cancelled=1 displays cancelled row with zero charge effect
        $defaultLedger = $this->actingAs($finance)->getJson("/api/finance/student-account/{$student->id}/ledger")
            ->assertOk()
            ->assertJsonPath('data.balance_summary.total_billed', 5000)
            ->assertJsonPath('data.balance_summary.total_paid', 1000)
            ->assertJsonPath('data.balance_summary.balance', 4000)
            ->assertJsonCount(3, 'data.entries');

        $this->assertSame(4000, (int) $defaultLedger->json('data.period_summary.closing_balance'));

        $withCancelled = $this->actingAs($finance)->getJson("/api/finance/student-account/{$student->id}/ledger?include_cancelled=1")
            ->assertOk()
            ->assertJsonCount(4, 'data.entries');
        $cancelledRow = collect($withCancelled->json('data.entries'))->firstWhere('transaction_type', 'invoice_cancelled');
        $this->assertNotNull($cancelledRow);
        $this->assertSame(0, (int) $cancelledRow['charge_amount']);
        $this->assertSame(5000, (int) $cancelledRow['running_balance']);
    }

    public function test_partial_multi_payment_multi_invoice_and_unallocated_credit_no_double_counting(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $student = $stuCtx['student'];

        $inv1 = $this->createFeeAndInvoice($fixture, $student, $finance, '10000.00', 'Tuition Inv 1', '2026-01-10');
        $inv2 = $this->createFeeAndInvoice($fixture, $student, $finance, '15000.00', 'Hostel Inv 2', '2026-01-15');

        $svc = app(PaymentAllocationService::class);

        // Payment A: 5,000 partial on inv1
        $svc->recordPayment([
            'student_profile_id' => $student->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '5000.00',
            'payment_date' => '2026-02-01',
            'allocations' => [['invoice_id' => $inv1->id, 'amount' => '5000.00']],
        ], $finance);

        // Payment B: 18,000 bank transfer allocated 5,000 to inv1 (settles inv1) + 10,000 to inv2, leaving 3,000 unallocated!
        $svc->recordPayment([
            'student_profile_id' => $student->id,
            'payment_method' => PaymentMethod::BANK_TRANSFER->value,
            'external_reference' => 'KCB-S64-SPLIT-01',
            'amount' => '18000.00',
            'payment_date' => '2026-02-10',
            'allocations' => [
                ['invoice_id' => $inv1->id, 'amount' => '5000.00'],
                ['invoice_id' => $inv2->id, 'amount' => '10000.00'],
            ],
        ], $finance);

        // Total Billed = 25,000 ; Total Confirmed Paid = 23,000 (NO double count!)
        // Allocated = 20,000 ; Unallocated Credit = 3,000 ; Invoice Outstanding = 5,000 ; Net Account Balance = 2,000
        $res = $this->actingAs($finance)->getJson("/api/finance/student-account/{$student->id}/ledger")->assertOk();
        $res->assertJsonPath('data.balance_summary.total_billed', 25000)
            ->assertJsonPath('data.balance_summary.total_paid', 23000)
            ->assertJsonPath('data.balance_summary.total_allocated', 20000)
            ->assertJsonPath('data.balance_summary.unallocated_credit', 3000)
            ->assertJsonPath('data.balance_summary.invoice_outstanding_balance', 5000)
            ->assertJsonPath('data.balance_summary.balance', 2000)
            ->assertJsonPath('data.balance_summary.credit_balance', 0)
            ->assertJsonCount(1, 'data.unallocated_payments')
            ->assertJsonCount(1, 'data.open_invoices');

        // StudentAccount persisted row reconciles cleanly
        $acct = $stuCtx['account']->fresh();
        $this->assertSame('25000.00', Money::fromDecimalString($acct->total_billed));
        $this->assertSame('23000.00', Money::fromDecimalString($acct->total_paid));
        $this->assertSame('2000.00', Money::fromDecimalString($acct->balance));

        // Payment C: Overpayment of 5,000 -> total paid = 28,000 -> balance = 0, credit_balance = 3,000, unallocated = 8,000
        $svc->recordPayment([
            'student_profile_id' => $student->id,
            'payment_method' => PaymentMethod::BANK_DEPOSIT->value,
            'external_reference' => 'SLIP-S64-OVER-02',
            'amount' => '5000.00',
            'payment_date' => '2026-02-20',
        ], $finance);

        $afterOverpay = $this->actingAs($finance)->getJson("/api/finance/student-account/{$student->id}/ledger")->assertOk();
        $afterOverpay->assertJsonPath('data.balance_summary.total_billed', 25000)
            ->assertJsonPath('data.balance_summary.total_paid', 28000)
            ->assertJsonPath('data.balance_summary.balance', 0)
            ->assertJsonPath('data.balance_summary.credit_balance', 3000)
            ->assertJsonPath('data.balance_summary.unallocated_credit', 8000)
            ->assertJsonCount(2, 'data.unallocated_payments');

        // ReportService::getFeeCollection respects payment_allocations under AY/Semester filter without double-counting multi-invoice payments!
        $report = app(ReportService::class)->getFeeCollection([
            'academic_year_id' => $fixture['ay']->id,
            'semester_id' => $fixture['sem']->id,
        ]);
        $this->assertEqualsWithDelta(20000.00, (float) $report['total_collected'], 0.001);
        $this->assertSame(2, $report['number_of_payments']);
    }

    public function test_chronological_running_balance_same_day_ordering_date_ranges_and_as_of_history(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $student = $stuCtx['student'];

        // Prepayment in Jan (-4000 CR), same-day Charge (+10000) and Payment (-2000) on 2026-02-10 -> net +4000 DR,
        // Payment in March (-6000 -> -2000 CR) allocated only on 2026-03-20!
        $paySvc = app(PaymentAllocationService::class);
        $paySvc->recordPayment([
            'student_profile_id' => $student->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '4000.00',
            'payment_date' => '2026-01-10',
            'description' => 'Early Deposit',
        ], $finance);

        $inv = $this->createFeeAndInvoice($fixture, $student, $finance, '10000.00', 'Same-Day Charge', '2026-02-10', '2026-03-01');

        Carbon::setTestNow('2026-02-10 12:00:00');
        try {
            $paySvc->recordPayment([
                'student_profile_id' => $student->id,
                'payment_method' => PaymentMethod::CASH->value,
                'amount' => '2000.00',
                'payment_date' => '2026-02-10',
                'allocations' => [['invoice_id' => $inv->id, 'amount' => '2000.00']],
                'description' => 'Same-Day Counter Payment',
            ], $finance);
        } finally {
            Carbon::setTestNow();
        }

        Carbon::setTestNow('2026-03-20 10:00:00');
        try {
            $marchPay = $paySvc->recordPayment([
                'student_profile_id' => $student->id,
                'payment_method' => PaymentMethod::BANK_TRANSFER->value,
                'external_reference' => 'MAR-TXN-001',
                'amount' => '6000.00',
                'payment_date' => '2026-03-05',
                'allocations' => [['invoice_id' => $inv->id, 'amount' => '6000.00']],
            ], $finance);
            $this->assertNotNull($marchPay);
        } finally {
            Carbon::setTestNow();
        }

        // Full ledger chronological running balance verification
        $fullRes = $this->actingAs($finance)->getJson("/api/finance/student-account/{$student->id}/ledger")->assertOk();
        $entries = $fullRes->json('data.entries');
        $this->assertCount(4, $entries);

        // 2026-01-10 Payment -4000 => running -4000 (CR)
        $this->assertSame('2026-01-10', $entries[0]['transaction_date']);
        $this->assertSame('payment', $entries[0]['transaction_type']);
        $this->assertSame('CR', $entries[0]['running_balance_direction']);
        $this->assertEqualsWithDelta(-4000.0, $entries[0]['running_balance'], 0.001);

        // 2026-02-10 Charge +10000 MUST come before same-day Payment -2000 => +6000 DR then +4000 DR
        $this->assertSame('2026-02-10', $entries[1]['transaction_date']);
        $this->assertSame('invoice_charge', $entries[1]['transaction_type']);
        $this->assertEqualsWithDelta(6000.0, $entries[1]['running_balance'], 0.001);

        $this->assertSame('2026-02-10', $entries[2]['transaction_date']);
        $this->assertSame('payment', $entries[2]['transaction_type']);
        $this->assertEqualsWithDelta(4000.0, $entries[2]['running_balance'], 0.001);

        // 2026-03-05 Payment -6000 => -2000 (CR)
        $this->assertSame('2026-03-05', $entries[3]['transaction_date']);
        $this->assertSame('CR', $entries[3]['running_balance_direction']);
        $this->assertEqualsWithDelta(-2000.0, $entries[3]['running_balance'], 0.001);

        // Date-range slice: 2026-02-01..2026-02-28 => opening -4000, charges 10000, payments 2000, closing +4000 DR
        $febRes = $this->actingAs($finance)->getJson("/api/finance/student-account/{$student->id}/ledger?date_from=2026-02-01&date_to=2026-02-28")->assertOk();
        $febRes->assertJsonCount(2, 'data.entries')
            ->assertJsonPath('data.period_summary.opening_balance', -4000)
            ->assertJsonPath('data.period_summary.opening_direction', 'CR')
            ->assertJsonPath('data.period_summary.period_charges', 10000)
            ->assertJsonPath('data.period_summary.period_payments', 2000)
            ->assertJsonPath('data.period_summary.closing_balance', 4000)
            ->assertJsonPath('data.period_summary.closing_direction', 'DR');

        // Filtered entry_type=payment preserves chronological running balances on rows AND full period totals!
        $febPayOnly = $this->actingAs($finance)->getJson("/api/finance/student-account/{$student->id}/ledger?date_from=2026-02-01&date_to=2026-02-28&entry_type=payment")->assertOk();
        $febPayOnly->assertJsonCount(1, 'data.entries')
            ->assertJsonPath('data.entries.0.running_balance', 4000)
            ->assertJsonPath('data.period_summary.closing_balance', 4000);

        // Historical as_of_summary as of 2026-03-10 (payment received 03-05, allocation recorded 03-20)
        $asOfRes = $this->actingAs($finance)->getJson("/api/finance/student-account/{$student->id}/ledger?date_to=2026-03-10")->assertOk();
        $asOfRes->assertJsonPath('data.as_of_summary.total_billed', 10000)
            ->assertJsonPath('data.as_of_summary.total_paid', 12000)
            ->assertJsonPath('data.as_of_summary.total_allocated', 2000)
            ->assertJsonPath('data.as_of_summary.unallocated_credit', 10000)
            ->assertJsonPath('data.as_of_summary.credit_balance', 2000);

        // Inverted date range rejects cleanly with 422
        $this->actingAs($finance)->getJson("/api/finance/student-account/{$student->id}/ledger?date_from=2026-05-01&date_to=2026-04-01")
            ->assertStatus(422);
    }

    public function test_account_recalculate_repairs_stale_drift_and_matches_dashboard_and_portal(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $student = $stuCtx['student'];

        $inv = $this->createFeeAndInvoice($fixture, $student, $finance, '12345.67', 'Precision Billed Fee', '2026-02-01');
        app(PaymentAllocationService::class)->recordPayment([
            'student_profile_id' => $student->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => '2345.67',
            'payment_date' => '2026-02-15',
            'allocations' => [['invoice_id' => $inv->id, 'amount' => '2000.00']],
        ], $finance);

        // Simulate stale cached StudentAccount drift in DB
        $stuCtx['account']->update([
            'total_billed' => '1.00',
            'total_paid' => '9999.00',
            'balance' => '555.00',
        ]);

        // Recalculate fixes cached columns from authoritative live ledger records
        $recalc = $this->actingAs($finance)->postJson("/api/finance/student-account/{$student->id}/recalculate")->assertOk();
        $this->assertEqualsWithDelta(12345.67, $recalc->json('data.total_billed'), 0.001);
        $this->assertEqualsWithDelta(2345.67, $recalc->json('data.total_paid'), 0.001);
        $this->assertEqualsWithDelta(10000.00, $recalc->json('data.balance'), 0.001);

        // Dashboard, Overview, Account Detail, and Student Portal all agree cleanly
        $finDash = $this->actingAs($finance)->getJson('/api/dashboard')->assertOk();
        $this->assertEqualsWithDelta(12345.67, $finDash->json('data.summary.total_billed'), 0.001);
        $this->assertEqualsWithDelta(2345.67, $finDash->json('data.summary.total_collected'), 0.001);
        $this->assertEqualsWithDelta(10000.00, $finDash->json('data.summary.outstanding_balance'), 0.001);
        $this->assertEqualsWithDelta(345.67, $finDash->json('data.summary.total_unallocated'), 0.001);

        $stuFees = $this->actingAs($stuCtx['user'])->getJson('/api/student/fees')->assertOk();
        $this->assertEqualsWithDelta(12345.67, $stuFees->json('data.summary.total_billed'), 0.001);
        $this->assertEqualsWithDelta(2345.67, $stuFees->json('data.summary.total_paid'), 0.001);
        $this->assertEqualsWithDelta(10000.00, $stuFees->json('data.summary.outstanding_balance'), 0.001);
        $this->assertEqualsWithDelta(345.67, $stuFees->json('data.summary.unallocated_credit'), 0.001);

        $stuDash = $this->actingAs($stuCtx['user'])->getJson('/api/dashboard')->assertOk();
        $this->assertEqualsWithDelta(12345.67, $stuDash->json('data.summary.fee_billed'), 0.001);
        $this->assertEqualsWithDelta(2345.67, $stuDash->json('data.summary.fee_paid'), 0.001);
        $this->assertEqualsWithDelta(10000.00, $stuDash->json('data.summary.fee_balance'), 0.001);
        $this->assertEqualsWithDelta(345.67, $stuDash->json('data.summary.fee_unallocated'), 0.001);
    }

    public function test_seven_role_rbac_anti_idor_and_pii_privacy_on_ledger_and_statement_endpoints(): void
    {
        $fixture = $this->createAcademicFixture();
        $superAdmin = $this->createUserWithRole('super_admin');
        $admin = $this->createUserWithRole('admin');
        $finance = $this->createUserWithRole('finance_officer');
        $registrar = $this->createUserWithRole('registrar');
        $admissions = $this->createUserWithRole('admissions_officer');
        $teacher = $this->createUserWithRole('teacher');
        $stuA = $this->createEnrolledStudent($fixture);
        $stuB = $this->createEnrolledStudent($fixture);

        $this->createFeeAndInvoice($fixture, $stuA['student'], $finance, '8000.00', 'Student A Tuition');
        $this->createFeeAndInvoice($fixture, $stuB['student'], $finance, '9500.00', 'Student B Secret Bill');

        // Privileged finance & admin roles succeed
        foreach ([$superAdmin, $finance, $admin] as $allowed) {
            $this->actingAs($allowed)->getJson("/api/finance/student-account/{$stuA['student']->id}/ledger")->assertOk();
            $this->actingAs($allowed)->getJson("/api/finance/student-account/{$stuA['student']->id}/statement")
                ->assertOk()
                ->assertJsonPath('data.institute.name', 'Emining Training Institute');
        }

        // Registrar, admissions, and teacher are strictly blocked (403)
        foreach ([$registrar, $admissions, $teacher] as $blocked) {
            $this->actingAs($blocked)->getJson("/api/finance/student-account/{$stuA['student']->id}/ledger")->assertStatus(403);
            $this->actingAs($blocked)->getJson("/api/finance/student-account/{$stuA['student']->id}/statement")->assertStatus(403);
            $this->actingAs($blocked)->postJson("/api/finance/student-account/{$stuA['student']->id}/recalculate")->assertStatus(403);
            $this->actingAs($blocked)->getJson('/api/student/ledger')->assertStatus(403);
            $this->actingAs($blocked)->getJson('/api/student/statement')->assertStatus(403);
        }

        // Staff roles cannot call /api/student/ledger
        foreach ([$superAdmin, $finance, $admin] as $staff) {
            $this->actingAs($staff)->getJson('/api/student/ledger')->assertStatus(403);
            $this->actingAs($staff)->getJson('/api/student/statement')->assertStatus(403);
        }

        // Student A cannot trigger staff recalculate or access Student B
        $this->actingAs($stuA['user'])->postJson("/api/finance/student-account/{$stuA['student']->id}/recalculate")->assertStatus(403);

        // Student A can access ONLY own ledger/statement; cross-student & non-existent ID return indistinguishable 403
        $ownLedger = $this->actingAs($stuA['user'])->getJson('/api/student/ledger?student_profile_id='.$stuB['student']->id);
        $ownLedger->assertOk()
            ->assertJsonPath('data.has_profile', true)
            ->assertJsonPath('data.student.id', $stuA['student']->id)
            ->assertJsonPath('data.balance_summary.total_billed', 8000);

        $this->actingAs($stuA['user'])->getJson('/api/student/invoices')
            ->assertOk()
            ->assertJsonPath('data.summary.total_billed', 8000)
            ->assertJsonPath('data.summary.outstanding_balance', 8000)
            ->assertJsonPath('data.summary.unallocated_credit', 0)
            ->assertJsonPath('data.summary.credit_balance', 0);

        $raw = json_encode($ownLedger->json());
        $this->assertStringNotContainsString((string) $stuA['student']->national_id, (string) $raw);
        $this->assertStringNotContainsString('Private Guardian', (string) $raw);
        $this->assertStringNotContainsString('Student B Secret Bill', (string) $raw);

        $this->actingAs($stuA['user'])->getJson('/api/student/statement')->assertOk()
            ->assertJsonPath('data.balance_summary.total_billed', 8000);

        $this->actingAs($stuA['user'])->getJson("/api/finance/student-account/{$stuA['student']->id}/ledger")->assertOk();
        $this->actingAs($stuA['user'])->getJson("/api/finance/student-account/{$stuB['student']->id}/ledger")->assertStatus(403);
        $this->actingAs($stuA['user'])->getJson("/api/finance/student-account/{$stuB['student']->id}/statement")->assertStatus(403);
        $this->actingAs($stuA['user'])->getJson('/api/finance/student-account/999999/ledger')->assertStatus(403);
        $this->actingAs($stuA['user'])->getJson('/api/finance/student-account/999999/statement')->assertStatus(403);
    }

    public function test_historical_snapshot_and_ledger_preservation_after_fee_mutation_and_student_soft_delete(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $student = $stuCtx['student'];

        $inv = $this->createFeeAndInvoice($fixture, $student, $finance, '14000.00', 'Original Engineering Tuition', '2026-01-12');
        $feeStructure = FeeStructure::findOrFail($inv->items()->firstOrFail()->fee_structure_id);

        app(PaymentAllocationService::class)->recordPayment([
            'student_profile_id' => $student->id,
            'payment_method' => PaymentMethod::BANK_TRANSFER->value,
            'external_reference' => 'HIST-KEEP-999',
            'amount' => '9000.00',
            'payment_date' => '2026-02-01',
            'allocations' => [['invoice_id' => $inv->id, 'amount' => '9000.00']],
        ], $finance);

        // Direct FeeStructure DB mutation must not alter issued invoice or ledger running balance
        $feeStructure->update(['amount' => '55000.00', 'name' => 'Inflated Future Fee']);

        $ledgerAfterFeeEdit = $this->actingAs($finance)->getJson("/api/finance/student-account/{$student->id}/statement")->assertOk();
        $ledgerAfterFeeEdit->assertJsonPath('data.balance_summary.total_billed', 14000)
            ->assertJsonPath('data.balance_summary.total_paid', 9000)
            ->assertJsonPath('data.balance_summary.balance', 5000);

        $rawStmt = json_encode($ledgerAfterFeeEdit->json());
        $this->assertStringNotContainsString('Inflated Future Fee', (string) $rawStmt);
        $this->assertStringContainsString('HIST-KEEP-999', (string) $rawStmt);

        // Soft-deleting the student profile must preserve historical ledger & statement access for finance staff
        $student->delete();

        $archivedLedger = $this->actingAs($finance)->getJson("/api/finance/student-account/{$student->id}/ledger")->assertOk();
        $archivedLedger->assertJsonPath('data.balance_summary.total_billed', 14000)
            ->assertJsonPath('data.balance_summary.total_paid', 9000)
            ->assertJsonPath('data.balance_summary.balance', 5000);

        $archivedAccount = $this->actingAs($finance)->getJson("/api/finance/student-account/{$student->id}")->assertOk();
        $archivedAccount->assertJsonPath('balance_summary.total_billed', 14000)
            ->assertJsonPath('balance_summary.balance', 5000);
    }
}
