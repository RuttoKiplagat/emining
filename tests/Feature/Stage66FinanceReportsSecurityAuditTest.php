<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\PaymentMethod;
use App\Enums\PaymentVerificationStatus;
use App\Enums\StudentStatus;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\ClassGroup;
use App\Models\Department;
use App\Models\FeeStructure;
use App\Models\Intake;
use App\Models\Invoice;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Program;
use App\Models\Role;
use App\Models\Semester;
use App\Models\Setting;
use App\Models\StudentAccount;
use App\Models\StudentEnrollment;
use App\Models\StudentGuardian;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\AuditService;
use App\Services\FinanceIntegrityAuditService;
use App\Services\PaymentAllocationService;
use App\Services\StudentAccountService;
use App\Services\StudentInvoiceService;
use App\Services\StudentLedgerService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\Phase12ReportsSeeder;
use Database\Seeders\Phase6PermissionsSeeder;
use Database\Seeders\Phase7PermissionsSeeder;
use Database\Seeders\Phase8FinanceSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Stage66FinanceReportsSecurityAuditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([
            RoleSeeder::class,
            PermissionSeeder::class,
            Phase6PermissionsSeeder::class,
            Phase7PermissionsSeeder::class,
            Phase8FinanceSeeder::class,
            Phase12ReportsSeeder::class,
        ]);

        // Re-run PermissionSeeder explicitly to verify it no longer strips reports.export from finance_officer
        $this->seed(PermissionSeeder::class);

        Setting::updateOrCreate(['key' => 'currency'], ['value' => 'KES', 'type' => 'string', 'group' => 'general']);
        Setting::updateOrCreate(['key' => 'school_name'], ['value' => 'Emining Training Institute', 'type' => 'string', 'group' => 'general']);
    }

    private function createUserWithRole(string $slug, array $overrides = []): User
    {
        $user = User::factory()->create(array_merge([
            'is_active' => true,
            'password' => Hash::make('Password@123'),
        ], $overrides));

        $role = Role::where('slug', $slug)->firstOrFail();
        $user->roles()->attach($role->id);

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildComprehensiveFinanceDataset(): array
    {
        $finance = $this->createUserWithRole('finance_officer', ['name' => 'Faith Finance', 'username' => 's66_fin']);
        $superAdmin = $this->createUserWithRole('super_admin', ['name' => 'Samuel Super', 'username' => 's66_sup']);
        $admin = $this->createUserWithRole('admin', ['name' => 'Alice Admin', 'username' => 's66_adm']);
        $registrar = $this->createUserWithRole('registrar', ['name' => 'Reg Registrar', 'username' => 's66_reg']);
        $admissions = $this->createUserWithRole('admissions_officer', ['name' => 'Ada Admissions', 'username' => 's66_adms']);
        $teacher = $this->createUserWithRole('teacher', ['name' => 'Tom Teacher', 'username' => 's66_tchr']);

        $dept = Department::create(['code' => 'ICT66', 'name' => 'Computing & Finance Audit', 'is_active' => true]);
        $programA = Program::create([
            'department_id' => $dept->id,
            'code' => 'DICT66',
            'name' => 'Diploma in ICT',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);
        $programB = Program::create([
            'department_id' => $dept->id,
            'code' => 'DBUS66',
            'name' => 'Diploma in Business',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);

        $ay = AcademicYear::create([
            'code' => '2026',
            'name' => '2026 Academic Year',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_current' => true,
            'is_active' => true,
        ]);
        $sem1 = Semester::create([
            'academic_year_id' => $ay->id,
            'code' => 'S1-2026',
            'name' => 'Semester 1',
            'start_date' => '2026-01-10',
            'end_date' => '2026-05-15',
            'is_current' => true,
            'is_active' => true,
        ]);
        $intake = Intake::factory()->create([
            'name' => 'Jan 2026',
            'academic_year_id' => $ay->id,
            'start_date' => '2026-01-05',
            'end_date' => '2026-04-30',
            'is_active' => true,
        ]);
        $classA = ClassGroup::create([
            'program_id' => $programA->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem1->id,
            'code' => 'DICT66-A',
            'name' => 'DICT 2026 Group A',
            'is_active' => true,
        ]);

        $tuitionA = FeeStructure::create([
            'code' => 'FS-TUI-66A',
            'name' => 'Tuition Fee 2026',
            'program_id' => $programA->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem1->id,
            'amount' => '12000.00',
            'currency' => 'KES',
            'type' => 'tuition',
            'is_mandatory' => true,
            'is_active' => true,
        ]);
        $labA = FeeStructure::create([
            'code' => 'FS-LAB-66A',
            'name' => 'ICT Lab Fee 2026',
            'program_id' => $programA->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem1->id,
            'amount' => '8000.00',
            'currency' => 'KES',
            'type' => 'other',
            'is_mandatory' => false,
            'is_active' => true,
        ]);
        $tuitionB = FeeStructure::create([
            'code' => 'FS-TUI-66B',
            'name' => 'Business Tuition 2026',
            'program_id' => $programB->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem1->id,
            'amount' => '15000.00',
            'currency' => 'KES',
            'type' => 'tuition',
            'is_mandatory' => true,
            'is_active' => true,
        ]);

        // Student A (with sensitive PII & formula-like name to test both PII protection and CSV injection escaping!)
        $stuUserA = $this->createUserWithRole('student', ['name' => 'Zainab Amina', 'username' => 'EMI/2026/6601']);
        $studentA = StudentProfile::create([
            'user_id' => $stuUserA->id,
            'admission_number' => 'EMI/2026/6601',
            'first_name' => 'Zainab',
            'last_name' => 'Amina',
            'national_id' => '99887766',
            'phone' => '+254711000661',
            'address' => '123 Sensitive Street, Nairobi',
            'date_of_birth' => '2003-04-11',
            'program_id' => $programA->id,
            'intake_id' => $intake->id,
            'status' => StudentStatus::ACTIVE->value,
        ]);
        StudentGuardian::create([
            'student_profile_id' => $studentA->id,
            'full_name' => 'Secret Guardian Name',
            'relationship' => 'Parent',
            'phone' => '+254722111222',
            'email' => 'guardian@secret.test',
        ]);
        StudentEnrollment::create([
            'student_profile_id' => $studentA->id,
            'program_id' => $programA->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem1->id,
            'intake_id' => $intake->id,
            'class_group_id' => $classA->id,
            'status' => 'active',
        ]);
        app(StudentAccountService::class)->ensureAccountForStudent($studentA->id, $finance);

        // Student B (formula injection name probe + Business Program, with overpayment credit)
        $stuUserB = $this->createUserWithRole('student', ['name' => '=CMD|calc', 'username' => 'EMI/2026/6602']);
        $studentB = StudentProfile::create([
            'user_id' => $stuUserB->id,
            'admission_number' => 'EMI/2026/6602',
            'first_name' => '=SUM(1,2)',
            'last_name' => 'FormulaProbe',
            'national_id' => '55443322',
            'phone' => '+254711000662',
            'program_id' => $programB->id,
            'intake_id' => $intake->id,
            'status' => StudentStatus::ACTIVE->value,
        ]);
        StudentEnrollment::create([
            'student_profile_id' => $studentB->id,
            'program_id' => $programB->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem1->id,
            'intake_id' => $intake->id,
            'status' => 'active',
        ]);
        app(StudentAccountService::class)->ensureAccountForStudent($studentB->id, $finance);

        $invSvc = app(StudentInvoiceService::class);
        $paySvc = app(PaymentAllocationService::class);

        // Student A: Issued 12,000 + Issued 8,000 = 20,000 active; plus Draft 5,000 (excluded) and Cancelled 3,000 (excluded)
        $invA1 = $invSvc->generateInvoice([
            'student_profile_id' => $studentA->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem1->id,
            'fee_structure_ids' => [$tuitionA->id],
            'issue_date' => '2026-02-01',
            'due_date' => '2026-02-20',
            'description' => 'Sem 1 Tuition S66',
            'save_as_draft' => false,
        ], $finance);
        $invA2 = $invSvc->generateInvoice([
            'student_profile_id' => $studentA->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem1->id,
            'fee_structure_ids' => [$labA->id],
            'issue_date' => '2026-02-10',
            'due_date' => '2026-02-25',
            'description' => 'Lab Fee S66',
            'save_as_draft' => false,
        ], $finance);
        $invADraft = $invSvc->generateInvoice([
            'student_profile_id' => $studentA->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem1->id,
            'fee_structure_ids' => [$tuitionA->id],
            'issue_date' => '2026-03-01',
            'due_date' => '2026-03-20',
            'description' => 'Draft Should Not Count',
            'is_additional_charge' => true,
            'adjustment_reason' => 'Draft check',
            'save_as_draft' => true,
        ], $finance);
        $invACancel = $invSvc->generateInvoice([
            'student_profile_id' => $studentA->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem1->id,
            'fee_structure_ids' => [$labA->id],
            'issue_date' => '2026-03-02',
            'due_date' => '2026-03-20',
            'description' => 'Cancelled Should Not Count',
            'is_additional_charge' => true,
            'adjustment_reason' => 'Cancel check',
            'save_as_draft' => false,
        ], $finance);
        $invSvc->cancelInvoice($invACancel, 'Voided prior to settlement', $finance);

        // Student B: Issued 15,000 active
        $invB1 = $invSvc->generateInvoice([
            'student_profile_id' => $studentB->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem1->id,
            'fee_structure_ids' => [$tuitionB->id],
            'issue_date' => '2026-02-05',
            'due_date' => '2026-03-01',
            'description' => 'Business Tuition S66',
            'save_as_draft' => false,
        ], $finance);

        // Payments:
        // P1: Cash 4,000 -> invA1 (4,000)
        $p1 = $paySvc->recordPayment([
            'student_profile_id' => $studentA->id,
            'amount' => '4000.00',
            'payment_method' => PaymentMethod::CASH->value,
            'payment_date' => '2026-02-02',
            'description' => 'Cash deposit',
            'allocations' => [['invoice_id' => $invA1->id, 'amount' => '4000.00']],
        ], $finance);

        // P2: M-Pesa STK verified 9,000 -> split 5,000 invA1 + 4,000 invA2
        $p2 = $paySvc->recordVerifiedProviderPayment([
            'student_profile_id' => $studentA->id,
            'amount' => '9000.00',
            'currency' => 'KES',
            'payment_method' => PaymentMethod::MPESA_STK->value,
            'provider' => 'mpesa_stk',
            'external_reference' => 'MP66VERIFIED1',
            'reference_number' => 'MP66VERIFIED1',
            'idempotency_key' => 's66-p2',
            'payment_date' => '2026-02-12',
            'verification_status' => PaymentVerificationStatus::GATEWAY_VERIFIED->value,
            'verified_by' => $finance->id,
            'allocations' => [
                ['invoice_id' => $invA1->id, 'amount' => '5000.00'],
                ['invoice_id' => $invA2->id, 'amount' => '4000.00'],
            ],
        ], $finance);

        // P3: Student B overpays 17,000 via Bank Transfer -> 15,000 invB1 + 2,000 unallocated credit!
        $p3 = $paySvc->recordPayment([
            'student_profile_id' => $studentB->id,
            'amount' => '17000.00',
            'payment_method' => PaymentMethod::BANK_TRANSFER->value,
            'external_reference' => '=BANK66+REF',
            'payment_date' => '2026-02-15',
            'description' => '+Tuition Wire',
            'allocations' => [['invoice_id' => $invB1->id, 'amount' => '15000.00']],
        ], $finance);

        // Non-confirmed transactions that MUST NEVER enter confirmed totals:
        // Pending direct payment row + pending M-Pesa STK tx + failed M-Pesa tx + unmatched bank CSV line
        Payment::create([
            'student_profile_id' => $studentA->id,
            'student_account_id' => StudentAccount::where('student_profile_id', $studentA->id)->value('id'),
            'receipt_number' => 'RCP-PENDING-66',
            'reference_number' => 'PEND-REF-66',
            'amount' => '2500.00',
            'allocated_amount' => '0.00',
            'unallocated_amount' => '0.00',
            'currency' => 'KES',
            'payment_method' => 'cash',
            'status' => 'pending',
            'verification_status' => PaymentVerificationStatus::PENDING_VERIFICATION->value,
            'payment_date' => '2026-02-18',
        ]);

        MpesaTransaction::create([
            'transaction_mode' => 'stk_push',
            'checkout_request_id' => 'ws_CO_66_PENDING',
            'student_profile_id' => $studentA->id,
            'invoice_id' => $invA2->id,
            'phone_number' => '254711000661',
            'account_reference' => $studentA->admission_number,
            'amount' => '1500.00',
            'expected_amount' => '1500.00',
            'currency' => 'KES',
            'status' => 'initiated',
            'reconciliation_status' => 'pending',
        ]);

        $bankImport = BankStatementImport::create([
            'bank_name' => 'KCB Bank Kenya',
            'account_number' => '11223344',
            'file_name' => 'kcb_s66.csv',
            'file_hash' => hash('sha256', 'kcb_s66_sample'),
            'currency' => 'KES',
            'total_rows' => 1,
            'matched_rows' => 0,
            'unmatched_rows' => 1,
            'status' => 'processed',
            'imported_by' => $finance->id,
            'imported_at' => now(),
        ]);
        $bankLine = BankStatementLine::create([
            'bank_statement_import_id' => $bankImport->id,
            'line_number' => 1,
            'row_hash' => hash('sha256', 'kcb_s66_line1'),
            'transaction_date' => '2026-02-20',
            'bank_reference' => 'KCB-S66-UNMATCHED',
            'narration' => 'Unreferenced Tuition Deposit',
            'credit_amount' => '3300.00',
            'debit_amount' => '0.00',
            'currency' => 'KES',
            'reconciliation_status' => 'unmatched',
        ]);

        // Totals expectation:
        // Active Invoiced: Student A = 20,000 (12k + 8k), Student B = 15,000 -> Global Active Invoiced = 35,000
        // Confirmed Payments: Student A = 13,000 (4k + 9k), Student B = 17,000 -> Global Confirmed Collected = 30,000
        // Allocated Total: 4,000 + 9,000 + 15,000 = 28,000; Unallocated Total = 2,000 (Student B)
        // Student Net Balances: Student A owes 7,000; Student B has 2,000 credit -> Global Outstanding = 7,000, Overpayment Credit = 2,000
        return compact(
            'finance', 'superAdmin', 'admin', 'registrar', 'admissions', 'teacher',
            'dept', 'programA', 'programB', 'ay', 'sem1', 'classA',
            'stuUserA', 'studentA', 'stuUserB', 'studentB',
            'invA1', 'invA2', 'invADraft', 'invACancel', 'invB1',
            'p1', 'p2', 'p3', 'bankImport', 'bankLine'
        );
    }

    public function test_finance_collection_balances_invoices_payments_allocations_reconciliation_and_statement_parity(): void
    {
        $fx = $this->buildComprehensiveFinanceDataset();

        // 1. Collection Report + Dashboard parity + Non-confirmed/Draft/Cancelled isolation
        $colRes = $this->actingAs($fx['finance'])
            ->getJson('/api/reports/finance/collection')
            ->assertOk();

        $this->assertEqualsWithDelta(35000.00, (float) $colRes->json('data.summary.total_invoiced'), 0.001);
        $this->assertEqualsWithDelta(30000.00, (float) $colRes->json('data.summary.total_collected'), 0.001);
        $this->assertEqualsWithDelta(28000.00, (float) $colRes->json('data.summary.total_allocated'), 0.001);
        $this->assertEqualsWithDelta(2000.00, (float) $colRes->json('data.summary.total_unallocated'), 0.001);
        $this->assertEqualsWithDelta(7000.00, (float) $colRes->json('data.summary.outstanding_balance'), 0.001);
        $this->assertEqualsWithDelta(2000.00, (float) $colRes->json('data.summary.overpayment_credit'), 0.001);
        $this->assertSame(3, (int) $colRes->json('data.number_of_payments'));
        $this->assertSame(1, (int) $colRes->json('data.summary.draft_invoices_count'));
        $this->assertSame(1, (int) $colRes->json('data.summary.cancelled_invoices_count'));
        $this->assertSame(1, (int) $colRes->json('data.summary.pending_mpesa_count'));

        // Verify Finance Officer /api/dashboard matches 1:1
        $dashRes = $this->actingAs($fx['finance'])->getJson('/api/dashboard')->assertOk();
        $this->assertEqualsWithDelta(35000.00, (float) $dashRes->json('data.summary.total_billed'), 0.001);
        $this->assertEqualsWithDelta(30000.00, (float) $dashRes->json('data.summary.total_collected'), 0.001);
        $this->assertEqualsWithDelta(7000.00, (float) $dashRes->json('data.summary.outstanding_balance'), 0.001);
        $this->assertEqualsWithDelta(2000.00, (float) $dashRes->json('data.summary.total_credit'), 0.001);
        $this->assertEqualsWithDelta(2000.00, (float) $dashRes->json('data.summary.total_unallocated'), 0.001);
        $this->assertSame(1, (int) $dashRes->json('data.summary.reconciliation_backlog'));

        // Period-scoped collection filters cleanly without double counting split payment p2
        $periodCol = $this->actingAs($fx['finance'])
            ->getJson("/api/reports/finance/collection?academic_year_id={$fx['ay']->id}&semester_id={$fx['sem1']->id}")
            ->assertOk();
        $this->assertEqualsWithDelta(28000.00, (float) $periodCol->json('data.total_collected'), 0.001);
        $this->assertSame(3, (int) $periodCol->json('data.number_of_payments'));

        // 2. Outstanding Balances Report (with PII strict exclusion)
        $balRes = $this->actingAs($fx['finance'])
            ->getJson('/api/reports/finance/outstanding-balances?balance_state=owing')
            ->assertOk();
        $balRes->assertJsonCount(1, 'data');
        $this->assertSame($fx['studentA']->admission_number, $balRes->json('data.0.admission_number'));
        $this->assertEqualsWithDelta(7000.00, (float) $balRes->json('data.0.balance'), 0.001);
        $balRes->assertJsonMissing(['national_id' => '99887766', 'phone' => '+254711000661', 'address' => '123 Sensitive Street, Nairobi']);

        // 3. Invoice Report excludes draft & cancelled from totals
        $invRes = $this->actingAs($fx['finance'])
            ->getJson('/api/reports/finance/invoices')
            ->assertOk();
        $this->assertSame(3, (int) $invRes->json('summary.billable_count'));
        $this->assertEqualsWithDelta(35000.00, (float) $invRes->json('summary.total_invoiced'), 0.001);
        $this->assertEqualsWithDelta(28000.00, (float) $invRes->json('summary.total_paid'), 0.001);
        $this->assertEqualsWithDelta(7000.00, (float) $invRes->json('summary.total_outstanding'), 0.001);

        // 4. Payment Report excludes pending cash & M-Pesa initiated rows from confirmed total
        $pmtRes = $this->actingAs($fx['finance'])
            ->getJson('/api/reports/finance/payments?status=all')
            ->assertOk();
        $this->assertSame(3, (int) $pmtRes->json('summary.confirmed_count'));
        $this->assertEqualsWithDelta(30000.00, (float) $pmtRes->json('summary.confirmed_total'), 0.001);
        $this->assertEqualsWithDelta(2000.00, (float) $pmtRes->json('summary.unallocated_total'), 0.001);
        $this->assertSame(1, (int) $pmtRes->json('summary.excluded_non_completed_count'));

        // 5. Allocation Report avoids double counting P2 (2 invoice rows totaling 9,000 -> unique gross = 30,000 total across P1,P2,P3)
        $allocRes = $this->actingAs($fx['finance'])
            ->getJson('/api/reports/finance/allocations')
            ->assertOk();
        $this->assertSame(4, (int) $allocRes->json('summary.allocation_count'));
        $this->assertSame(3, (int) $allocRes->json('summary.unique_payments_count'));
        $this->assertEqualsWithDelta(28000.00, (float) $allocRes->json('summary.total_allocated'), 0.001);
        $this->assertEqualsWithDelta(30000.00, (float) $allocRes->json('summary.unique_payments_gross_total'), 0.001);
        $this->assertEqualsWithDelta(2000.00, (float) $allocRes->json('summary.institutional_unallocated_credit'), 0.001);

        // 6. Reconciliation Report exposes unmatched bank & pending STK cleanly
        $reconRes = $this->actingAs($fx['finance'])
            ->getJson('/api/reports/finance/reconciliation')
            ->assertOk();
        $reconRes->assertJsonCount(2, 'data');
        $reconRes->assertJsonFragment(['reference' => 'KCB-S66-UNMATCHED']);
        $reconRes->assertJsonFragment(['reference' => 'ws_CO_66_PENDING']);

        // 7. Student Financial Statement matches authoritative StudentLedgerService
        $stmtRes = $this->actingAs($fx['finance'])
            ->getJson("/api/reports/finance/statements/{$fx['studentA']->id}")
            ->assertOk();
        $this->assertEqualsWithDelta(20000.00, (float) $stmtRes->json('data.balance_summary.total_billed'), 0.001);
        $this->assertEqualsWithDelta(13000.00, (float) $stmtRes->json('data.balance_summary.total_paid'), 0.001);
        $this->assertEqualsWithDelta(7000.00, (float) $stmtRes->json('data.balance_summary.balance'), 0.001);
        $this->assertEqualsWithDelta(7000.00, (float) $stmtRes->json('data.period_summary.closing_balance'), 0.001);
    }

    public function test_csv_exports_prevent_formula_injection_and_enforce_permissions(): void
    {
        $fx = $this->buildComprehensiveFinanceDataset();

        // Export with formula probe name `=SUM(1,2)` and reference `=BANK66+REF`
        $balCsv = $this->actingAs($fx['finance'])
            ->get('/api/reports/finance/export/outstanding_balances?balance_state=all');
        $balCsv->assertOk();
        $csvContent = $balCsv->streamedContent();
        $this->assertStringContainsString("'=SUM(1,2)", $csvContent);
        $this->assertStringNotContainsString('"=SUM(1,2) FormulaProbe"', $csvContent);

        $pmtCsv = $this->actingAs($fx['finance'])
            ->get('/api/reports/finance/export/payments');
        $pmtCsv->assertOk();
        $pmtContent = $pmtCsv->streamedContent();
        $this->assertStringContainsString("'=BANK66+REF", $pmtContent);
        $this->assertStringContainsString("'+Tuition Wire", $pmtContent);

        // Verify direct Statement CSV export works & logs audit event
        $stmtCsv = $this->actingAs($fx['finance'])
            ->get("/api/reports/finance/export/statement?student_profile_id={$fx['studentA']->id}");
        $stmtCsv->assertOk();
        $this->assertStringContainsString('EMI/2026/6601', $stmtCsv->streamedContent());
        $this->assertDatabaseHas('audit_logs', ['action' => 'finance_report_exported', 'user_id' => $fx['finance']->id]);

        // Custom role with ONLY reports.view_finance (no reports.export) -> JSON 200, CSV export 403
        $viewOnlyRole = Role::create(['name' => 'Finance Viewer S66', 'slug' => 'finance_viewer_s66']);
        $viewOnlyRole->permissions()->attach(Permission::where('slug', 'reports.view_finance')->firstOrFail()->id);
        $viewerUser = User::factory()->create(['is_active' => true]);
        $viewerUser->roles()->attach($viewOnlyRole->id);

        $this->actingAs($viewerUser)->getJson('/api/reports/finance/collection')->assertOk();
        $this->actingAs($viewerUser)->get('/api/reports/finance/export/collection')->assertStatus(403);
    }

    public function test_final_security_rbac_anti_idor_pii_and_audit_secret_redaction(): void
    {
        $fx = $this->buildComprehensiveFinanceDataset();

        // 1. AuditLog::sanitizeUrl redacts webhook secret query parameters on BOTH write and historical read!
        DB::table('audit_logs')->insert([
            'user_id' => $fx['superAdmin']->id,
            'action' => 'legacy_webhook_probe',
            'description' => 'Probed callback URL',
            'url' => 'https://example.test/api/webhooks/mpesa/stk-callback?token=MY_SECRET_TOKEN_999&foo=bar',
            'created_at' => now(),
        ]);

        // Test live sanitize on AuditService::log via mock request URI
        $logRes = $this->actingAs($fx['superAdmin'])
            ->getJson('/api/audit-logs?action=legacy_webhook_probe')
            ->assertOk();
        $urlReturned = (string) $logRes->json('data.0.url');
        $this->assertStringNotContainsString('MY_SECRET_TOKEN_999', $urlReturned);
        $this->assertStringContainsString('token=[REDACTED]', $urlReturned);

        // 2. Privilege Escalation Closed: read-only Admin CANNOT call legacy POST /api/finance/invoices anymore (403)
        $this->actingAs($fx['admin'])->postJson('/api/finance/invoices', [
            'student_profile_id' => $fx['studentA']->id,
            'fee_structure_id' => FeeStructure::first()->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
            'description' => 'Admin escalation test',
            'amount' => 1000,
        ])->assertStatus(403);

        // Admin CAN view reports & export (if reports.export granted in PermissionSeeder)
        $this->actingAs($fx['admin'])->getJson('/api/reports/finance/collection')->assertOk();
        $this->actingAs($fx['admin'])->getJson('/api/reports/finance/integrity-audit')->assertOk();

        // 3. Non-finance roles strictly 403 across ALL Stage 6.6 endpoints & exports
        $endpoints = [
            '/api/reports/finance/lookups',
            '/api/reports/finance/collection',
            '/api/reports/finance/defaulters',
            '/api/reports/finance/outstanding-balances',
            '/api/reports/finance/invoices',
            '/api/reports/finance/payments',
            '/api/reports/finance/allocations',
            '/api/reports/finance/reconciliation',
            "/api/reports/finance/statements/{$fx['studentA']->id}",
            '/api/reports/finance/integrity-audit',
            '/api/reports/finance/export/collection',
        ];
        foreach ([$fx['registrar'], $fx['admissions'], $fx['teacher'], $fx['stuUserA']] as $unauthorized) {
            foreach ($endpoints as $uri) {
                $this->actingAs($unauthorized)->getJson($uri)->assertStatus(403);
            }
        }

        // 4. Defaulters report strips national_id & guardian PII even for finance_officer
        $defRes = $this->actingAs($fx['finance'])->getJson('/api/reports/finance/defaulters')->assertOk();
        $defRes->assertJsonMissing(['national_id' => '99887766', 'phone' => '+254711000661', 'address' => '123 Sensitive Street, Nairobi']);

        // 5. Student account & student payments endpoints exclude pending payments & secret metadata
        $acctShow = $this->actingAs($fx['stuUserA'])
            ->getJson("/api/finance/student-account/{$fx['studentA']->id}")
            ->assertOk();
        $acctShow->assertJsonMissing(['receipt_number' => 'RCP-PENDING-66', 'idempotency_key' => 's66-p2']);

        $stuPmts = $this->actingAs($fx['stuUserA'])
            ->getJson("/api/finance/student-account/{$fx['studentA']->id}/payments")
            ->assertOk();
        $stuPmts->assertJsonMissing(['receipt_number' => 'RCP-PENDING-66']);

        // Cross-student IDOR blocked cleanly (403)
        $this->actingAs($fx['stuUserB'])->getJson("/api/finance/student-account/{$fx['studentA']->id}/payments")->assertStatus(403);

        // 6. Invalid filter inputs rejected cleanly (422) and non-numeric route param rejected cleanly (404, not 500)
        $this->actingAs($fx['finance'])->getJson('/api/reports/finance/collection?from=2026-05-01&to=2026-01-01')->assertStatus(422);
        $this->actingAs($fx['finance'])->getJson('/api/finance/invoices?date_from=not-a-date')->assertStatus(422);
        $this->actingAs($fx['superAdmin'])->getJson('/api/reports/academic/performance/not-an-id')->assertStatus(404);
    }

    public function test_reconciliation_double_claim_guard_and_read_only_integrity_audit(): void
    {
        $fx = $this->buildComprehensiveFinanceDataset();

        // 1. Healthy DB audit passes all checks cleanly with zero mutations
        $auditRes = $this->actingAs($fx['finance'])
            ->getJson('/api/reports/finance/integrity-audit')
            ->assertOk();
        $this->assertSame('healthy', $auditRes->json('data.status'));
        $this->assertSame(0, (int) $auditRes->json('data.issues_count'));
        $this->assertSame(0, (int) $auditRes->json('data.warnings_count'));

        // Artisan CLI runs read-only cleanly
        $this->artisan('finance:audit-integrity')->assertSuccessful();

        // 2. Settled M-Pesa transaction linked to payment CANNOT be marked ignored (422)
        $settledMpesa = MpesaTransaction::create([
            'transaction_mode' => 'stk_push',
            'checkout_request_id' => 'ws_CO_66_SETTLED',
            'mpesa_receipt_number' => 'MP66VERIFIED1',
            'student_profile_id' => $fx['studentA']->id,
            'payment_id' => $fx['p2']->id,
            'amount' => '9000.00',
            'expected_amount' => '9000.00',
            'currency' => 'KES',
            'status' => 'completed',
            'reconciliation_status' => 'reconciled',
        ]);
        $this->actingAs($fx['finance'])
            ->postJson("/api/finance/reconciliation/mpesa/{$settledMpesa->id}", [
                'action' => 'ignore',
                'notes' => 'Should be blocked cleanly',
            ])
            ->assertStatus(422);

        // 3. Double bank-line confirm_existing_payment on same Payment is rejected (422)
        $lineA = BankStatementLine::create([
            'bank_statement_import_id' => $fx['bankImport']->id,
            'line_number' => 2,
            'row_hash' => hash('sha256', 'line-dup-claim-1'),
            'transaction_date' => '2026-02-02',
            'bank_reference' => $fx['p1']->receipt_number,
            'credit_amount' => '4000.00',
            'currency' => 'KES',
            'reconciliation_status' => 'matched_existing',
            'matched_payment_id' => $fx['p1']->id,
        ]);
        $lineB = BankStatementLine::create([
            'bank_statement_import_id' => $fx['bankImport']->id,
            'line_number' => 3,
            'row_hash' => hash('sha256', 'line-dup-claim-2'),
            'transaction_date' => '2026-02-02',
            'bank_reference' => 'SECOND-CLAIM',
            'credit_amount' => '4000.00',
            'currency' => 'KES',
            'reconciliation_status' => 'matched_existing',
            'matched_payment_id' => $fx['p1']->id,
        ]);

        $this->actingAs($fx['finance'])->postJson("/api/finance/reconciliation/bank/{$lineA->id}", [
            'action' => 'confirm_existing_payment',
            'payment_id' => $fx['p1']->id,
        ])->assertOk();

        $this->actingAs($fx['finance'])->postJson("/api/finance/reconciliation/bank/{$lineB->id}", [
            'action' => 'confirm_existing_payment',
            'payment_id' => $fx['p1']->id,
        ])->assertStatus(422);

        // 4. Integrity audit detects cached StudentAccount drift safely WITHOUT silently mutating the DB
        DB::table('student_accounts')
            ->where('student_profile_id', $fx['studentA']->id)
            ->update(['balance' => '99999.00']);

        $driftAudit = app(FinanceIntegrityAuditService::class)->runAudit();
        $this->assertSame('warnings_present', $driftAudit['status']);
        $parityCheck = collect($driftAudit['checks'])->firstWhere('key', 'student_account_ledger_parity');
        $this->assertSame('warning', $parityCheck['status']);
        $this->assertSame(1, $parityCheck['count']);

        // Confirm read-only guarantee: cached balance remains 99999.00 until explicit Finance recalculation
        $this->assertSame('99999.00', (string) StudentAccount::where('student_profile_id', $fx['studentA']->id)->value('balance'));

        // 5. String boolean query params (?flag=false / ?flag=true from Axios/SPAs) normalize cleanly while invalid strings reject with 422
        $this->actingAs($fx['finance'])
            ->getJson('/api/reports/finance/outstanding-balances?include_archived=false')
            ->assertOk();

        $this->actingAs($fx['finance'])
            ->getJson('/api/reports/finance/invoices?overdue_only=false')
            ->assertOk();

        $this->actingAs($fx['finance'])
            ->getJson("/api/reports/finance/statements/{$fx['studentA']->id}?include_cancelled=false")
            ->assertOk();

        $this->actingAs($fx['finance'])
            ->getJson("/api/reports/finance/statements/{$fx['studentA']->id}?include_cancelled=invalid")
            ->assertStatus(422);
    }
}
