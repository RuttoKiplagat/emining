<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\EnrollmentStatus;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentVerificationStatus;
use App\Enums\StudentAccountStatus;
use App\Enums\StudentStatus;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Department;
use App\Models\FeeStructure;
use App\Models\Intake;
use App\Models\Invoice;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\Program;
use App\Models\Role;
use App\Models\Semester;
use App\Models\StudentAccount;
use App\Models\StudentEnrollment;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\PaymentAllocationService;
use App\Services\ReportService;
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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class Stage65MpesaBankReconciliationTest extends TestCase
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
        $dept = Department::factory()->create(['code' => 'S65-ICT', 'name' => 'Computing & Integration', 'is_active' => true]);
        $program = Program::factory()->create(['department_id' => $dept->id, 'code' => 'S65-DIT', 'name' => 'Diploma in IT', 'is_active' => true]);

        $ay = AcademicYear::factory()->create([
            'code' => 'S65-AY26',
            'name' => 'Academic Year 2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
            'is_current' => true,
        ]);

        $sem = Semester::factory()->create([
            'academic_year_id' => $ay->id,
            'code' => 'S65-SEM1',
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
            'name' => "S65 Student {$num}",
            'email' => "s65_student_{$num}@example.test",
            'username' => "s65stu{$num}",
        ]);

        $student = StudentProfile::factory()->create([
            'user_id' => $user->id,
            'admission_number' => 'ETI/2026/65'.str_pad((string) $num, 3, '0', STR_PAD_LEFT),
            'first_name' => 'MpesaFirst'.$num,
            'last_name' => 'MpesaLast'.$num,
            'national_id' => 'NAT65PRIV'.str_pad((string) $num, 4, '0', STR_PAD_LEFT),
            'phone' => '0712000'.str_pad((string) $num, 3, '0', STR_PAD_LEFT),
            'program_id' => $fixture['program']->id,
            'intake_id' => $fixture['intake']->id,
            'status' => StudentStatus::ACTIVE->value,
        ]);

        $enrollment = StudentEnrollment::create([
            'student_profile_id' => $student->id,
            'program_id' => $fixture['program']->id,
            'academic_year_id' => $fixture['ay']->id,
            'semester_id' => $fixture['sem']->id,
            'intake_id' => $fixture['intake']->id,
            'enrollment_date' => '2026-01-10',
            'status' => EnrollmentStatus::ACTIVE->value,
        ]);

        $account = app(StudentAccountService::class)->ensureAccountForStudent($student->id, null);

        return compact('user', 'student', 'enrollment', 'account');
    }

    private function createIssuedInvoice(array $fixture, StudentProfile $student, User $actor, string $amount, string $desc): Invoice
    {
        static $fSeq = 1;
        $n = $fSeq++;

        $fee = FeeStructure::create([
            'code' => "FS-S65-{$n}",
            'name' => $desc,
            'type' => 'tuition',
            'amount' => $amount,
            'currency' => 'KES',
            'program_id' => $fixture['program']->id,
            'academic_year_id' => $fixture['ay']->id,
            'semester_id' => $fixture['sem']->id,
            'is_active' => true,
            'is_mandatory' => false,
            'created_by' => $actor->id,
        ]);

        return app(StudentInvoiceService::class)->generateInvoice([
            'student_profile_id' => $student->id,
            'program_id' => $fixture['program']->id,
            'academic_year_id' => $fixture['ay']->id,
            'semester_id' => $fixture['sem']->id,
            'fee_structure_ids' => [$fee->id],
            'issue_date' => '2026-02-01',
            'due_date' => '2026-05-30',
            'save_as_draft' => false,
            'description' => $desc,
        ], $actor);
    }

    private function configureFakeMpesaSandbox(): void
    {
        Config::set('services.mpesa.enabled', true);
        Config::set('services.mpesa.env', 'sandbox');
        Config::set('services.mpesa.consumer_key', 'SUPER_SECRET_KEY_123');
        Config::set('services.mpesa.consumer_secret', 'SUPER_SECRET_CONSUMER_456');
        Config::set('services.mpesa.shortcode', '174379');
        Config::set('services.mpesa.passkey', 'SUPER_SECRET_PASSKEY_789');
        Config::set('services.mpesa.callback_url', 'https://ems.test/api/webhooks/mpesa/stk-callback');
        Config::set('services.mpesa.webhook_secret', 'whsec_stage65_secret_token');
        Config::set('services.mpesa.require_webhook_secret', true);
        Config::set('services.mpesa.verify_stk_via_query', true);
    }

    public function test_unconfigured_mpesa_provider_fails_cleanly_exposes_no_credentials_and_preserves_manual_payments(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $inv = $this->createIssuedInvoice($fixture, $stuCtx['student'], $finance, '10000.00', 'Unconfigured Test Tuition');

        // Default unconfigured state
        Config::set('services.mpesa.enabled', false);
        Config::set('services.mpesa.consumer_secret', 'DO_NOT_LEAK_THIS');
        Config::set('services.mpesa.passkey', 'DO_NOT_LEAK_PASSKEY');
        Config::set('services.mpesa.webhook_secret', 'DO_NOT_LEAK_WHSEC');

        $statusRes = $this->actingAs($finance)->getJson('/api/finance/integrations/status')->assertOk();
        $statusRes->assertJsonPath('data.providers.mpesa.configured', false)
            ->assertJsonPath('data.providers.mpesa.mode', 'unconfigured')
            ->assertJsonPath('data.providers.mpesa.manual_fallback_available', true);

        $raw = (string) json_encode($statusRes->json());
        $this->assertStringNotContainsString('DO_NOT_LEAK_THIS', $raw);
        $this->assertStringNotContainsString('DO_NOT_LEAK_PASSKEY', $raw);
        $this->assertStringNotContainsString('DO_NOT_LEAK_WHSEC', $raw);

        // Attempting STK push returns clean 422 without crashing
        $this->actingAs($stuCtx['user'])->postJson('/api/student/payments/mpesa/stk-push', [
            'invoice_id' => $inv->id,
            'phone_number' => '0712345678',
            'amount' => 5000,
        ])->assertStatus(422);

        // Existing manual payment flow still works cleanly
        $manualRes = $this->actingAs($finance)->postJson('/api/finance/payments/record', [
            'student_profile_id' => $stuCtx['student']->id,
            'payment_method' => PaymentMethod::CASH->value,
            'amount' => 2500,
            'payment_date' => '2026-02-10',
            'allocations' => [['invoice_id' => $inv->id, 'amount' => 2500]],
        ])->assertStatus(201);

        $manualRes->assertJsonPath('data.verification_status', PaymentVerificationStatus::MANUAL_ENTRY->value);
    }

    public function test_mpesa_stk_initiation_valid_callback_query_verification_ledger_integration_and_idempotency(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $student = $stuCtx['student'];
        $inv = $this->createIssuedInvoice($fixture, $student, $finance, '15000.00', 'Term 1 Fee');

        $this->configureFakeMpesaSandbox();

        Http::fake([
            'sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response(['access_token' => 'tok_secret_999', 'expires_in' => '3599'], 200),
            'sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => Http::response([
                'MerchantRequestID' => 'MRQ-S65-001',
                'CheckoutRequestID' => 'ws_CO_05122026_001',
                'ResponseCode' => '0',
                'ResponseDescription' => 'Success. Request accepted for processing',
                'CustomerMessage' => 'Success. Request accepted for processing',
            ], 200),
            'sandbox.safaricom.co.ke/mpesa/stkpushquery/v1/query' => Http::response([
                'ResponseCode' => '0',
                'ResultCode' => '0',
                'ResultDesc' => 'The service request is processed successfully.',
                'MerchantRequestID' => 'MRQ-S65-001',
                'CheckoutRequestID' => 'ws_CO_05122026_001',
            ], 200),
        ]);

        // 1. Student initiates STK Push (same idempotency key returns identical request without double initiation)
        $initRes1 = $this->actingAs($stuCtx['user'])->postJson('/api/student/payments/mpesa/stk-push', [
            'invoice_id' => $inv->id,
            'phone_number' => '0712345678',
            'amount' => 10000,
            'idempotency_key' => 'idem-stk-001',
        ])->assertStatus(201);

        $txId = $initRes1->json('data.id');
        $initRes1->assertJsonPath('data.status', 'initiated')
            ->assertJsonPath('data.checkout_request_id', 'ws_CO_05122026_001');

        $this->actingAs($stuCtx['user'])->postJson('/api/student/payments/mpesa/stk-push', [
            'invoice_id' => $inv->id,
            'phone_number' => '0712345678',
            'amount' => 10000,
            'idempotency_key' => 'idem-stk-001',
        ])->assertStatus(201)->assertJsonPath('data.id', $txId);

        // Initiation MUST NOT confirm any payment or reduce student balance yet!
        $this->assertSame(0, Payment::count());
        $this->actingAs($stuCtx['user'])->getJson('/api/student/fees')
            ->assertOk()
            ->assertJsonPath('data.summary.total_paid', 0)
            ->assertJsonPath('data.summary.outstanding_balance', 15000);

        // Verify stored raw_request & AuditLogs NEVER persist credentials/secrets
        $rawTx = MpesaTransaction::findOrFail($txId);
        $rawReqStr = json_encode($rawTx->raw_request);
        $this->assertStringNotContainsString('SUPER_SECRET_PASSKEY_789', (string) $rawReqStr);
        $this->assertStringNotContainsString('whsec_stage65_secret_token', (string) $rawReqStr);
        $this->assertStringContainsString('[REDACTED]', (string) $rawReqStr);

        // 2. Deliver authentic Daraja STK callback -> server-side query verifies -> posts Payment & allocates to invoice!
        $cbPayload = [
            'Body' => [
                'stkCallback' => [
                    'MerchantRequestID' => 'MRQ-S65-001',
                    'CheckoutRequestID' => 'ws_CO_05122026_001',
                    'ResultCode' => 0,
                    'ResultDesc' => 'The service request is processed successfully.',
                    'CallbackMetadata' => [
                        'Item' => [
                            ['Name' => 'Amount', 'Value' => 10000],
                            ['Name' => 'MpesaReceiptNumber', 'Value' => 'UAB12XYZ99'],
                            ['Name' => 'TransactionDate', 'Value' => 20260215143022],
                            ['Name' => 'PhoneNumber', 'Value' => 254712345678],
                        ],
                    ],
                ],
            ],
        ];

        $cbRes1 = $this->postJson('/api/webhooks/mpesa/stk-callback?token=whsec_stage65_secret_token', $cbPayload)
            ->assertOk()
            ->assertJsonPath('meta.outcome', 'completed');

        $paymentId = $cbRes1->json('meta.payment_id');
        $this->assertNotNull($paymentId);
        $this->assertSame(1, Payment::count());

        $payment = Payment::findOrFail($paymentId);
        $this->assertSame('completed', $payment->status);
        $this->assertSame(PaymentMethod::MPESA_STK->value, $payment->payment_method);
        $this->assertSame(PaymentVerificationStatus::GATEWAY_VERIFIED->value, $payment->verification_status);
        $this->assertSame('UAB12XYZ99', $payment->external_reference);
        $this->assertSame('10000.00', Money::fromDecimalString($payment->allocated_amount));
        $this->assertSame('0.00', Money::fromDecimalString($payment->unallocated_amount));

        $inv->refresh();
        $this->assertSame(InvoiceStatus::PARTIALLY_PAID->value, $inv->status);
        $this->assertSame('5000.00', Money::fromDecimalString($inv->balance));

        // 3. Repeated identical callback MUST remain 100% idempotent (no duplicate Payment or double counting)
        $this->postJson('/api/webhooks/mpesa/stk-callback', $cbPayload, ['X-Mpesa-Webhook-Token' => 'whsec_stage65_secret_token'])
            ->assertOk()
            ->assertJsonPath('meta.outcome', 'already_processed')
            ->assertJsonPath('meta.payment_id', $paymentId);

        $this->assertSame(1, Payment::count());

        // 4. Late conflicting failed callback AFTER settlement preserves immutable Payment & flags conflict
        $this->postJson('/api/webhooks/mpesa/stk-callback', [
            'Body' => [
                'stkCallback' => [
                    'MerchantRequestID' => 'MRQ-S65-001',
                    'CheckoutRequestID' => 'ws_CO_05122026_001',
                    'ResultCode' => 1032,
                    'ResultDesc' => 'Late duplicate cancel notice',
                ],
            ],
        ], ['X-Mpesa-Webhook-Token' => 'whsec_stage65_secret_token'])->assertOk();

        $this->assertSame('completed', $payment->fresh()->status);
        $this->assertSame('conflict', $rawTx->fresh()->reconciliation_status);

        // 5. Student Portal & Finance Ledger reconcile exact 15,000 - 10,000 = 5,000 without double counting
        $this->actingAs($stuCtx['user'])->getJson('/api/student/fees')
            ->assertOk()
            ->assertJsonPath('data.summary.total_billed', 15000)
            ->assertJsonPath('data.summary.total_paid', 10000)
            ->assertJsonPath('data.summary.outstanding_balance', 5000);

        $this->actingAs($finance)->getJson("/api/finance/student-account/{$student->id}/ledger")
            ->assertOk()
            ->assertJsonPath('data.balance_summary.total_billed', 15000)
            ->assertJsonPath('data.balance_summary.total_paid', 10000)
            ->assertJsonPath('data.balance_summary.balance', 5000);
    }

    public function test_mpesa_rejects_unauthenticated_and_spoofed_callbacks_amount_currency_duplicates_and_failures(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $inv = $this->createIssuedInvoice($fixture, $stuCtx['student'], $finance, '8000.00', 'Spoof Protection Fee');

        $this->configureFakeMpesaSandbox();

        // 1. Wrong or missing webhook secret MUST reject with 401
        $this->postJson('/api/webhooks/mpesa/stk-callback', ['Body' => ['stkCallback' => ['CheckoutRequestID' => 'X']]])
            ->assertStatus(401);
        $this->postJson('/api/webhooks/mpesa/stk-callback', ['Body' => ['stkCallback' => ['CheckoutRequestID' => 'X']]], ['X-Mpesa-Webhook-Token' => 'wrong_secret'])
            ->assertStatus(401);

        // Seed initiated transaction directly & test provider query REJECTING spoofed ResultCode=0 callback!
        $txSpoof = MpesaTransaction::create([
            'transaction_mode' => 'stk_push',
            'merchant_request_id' => 'MRQ-SPOOF',
            'checkout_request_id' => 'ws_CO_SPOOF_1',
            'student_profile_id' => $stuCtx['student']->id,
            'student_account_id' => $stuCtx['account']->id,
            'invoice_id' => $inv->id,
            'phone_number' => '254712000001',
            'account_reference' => $inv->invoice_number,
            'amount' => '8000.00',
            'expected_amount' => '8000.00',
            'currency' => 'KES',
            'environment' => 'sandbox',
            'status' => 'initiated',
            'reconciliation_status' => 'pending',
        ]);

        Http::fake([
            'sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response(['access_token' => 'tok_spoof_check'], 200),
            'sandbox.safaricom.co.ke/mpesa/stkpushquery/v1/query' => Http::response([
                'ResponseCode' => '0',
                'ResultCode' => '1032',
                'ResultDesc' => 'Request cancelled by user.',
            ], 200),
        ]);

        $this->postJson('/api/webhooks/mpesa/stk-callback', [
            'Body' => [
                'stkCallback' => [
                    'CheckoutRequestID' => 'ws_CO_SPOOF_1',
                    'ResultCode' => 0,
                    'ResultDesc' => 'Spoofed success',
                    'CallbackMetadata' => [
                        'Item' => [
                            ['Name' => 'Amount', 'Value' => 8000],
                            ['Name' => 'MpesaReceiptNumber', 'Value' => 'FAKE1111'],
                            ['Name' => 'TransactionDate', 'Value' => 20260216100000],
                            ['Name' => 'PhoneNumber', 'Value' => 254712000001],
                        ],
                    ],
                ],
            ],
        ], ['X-Mpesa-Webhook-Token' => 'whsec_stage65_secret_token'])
            ->assertOk()
            ->assertJsonPath('meta.outcome', 'cancelled');

        $this->assertSame(0, Payment::count());
        $this->assertSame('cancelled', $txSpoof->fresh()->status);

        // 2. Amount mismatch callback -> flagged amount_mismatch, ZERO payment posted!
        $txMismatch = MpesaTransaction::create([
            'transaction_mode' => 'stk_push',
            'checkout_request_id' => 'ws_CO_MISMATCH_1',
            'student_profile_id' => $stuCtx['student']->id,
            'student_account_id' => $stuCtx['account']->id,
            'invoice_id' => $inv->id,
            'account_reference' => $inv->invoice_number,
            'amount' => '8000.00',
            'expected_amount' => '8000.00',
            'currency' => 'KES',
            'status' => 'initiated',
            'reconciliation_status' => 'pending',
        ]);

        $this->postJson('/api/webhooks/mpesa/stk-callback', [
            'Body' => [
                'stkCallback' => [
                    'CheckoutRequestID' => 'ws_CO_MISMATCH_1',
                    'ResultCode' => 0,
                    'CallbackMetadata' => [
                        'Item' => [
                            ['Name' => 'Amount', 'Value' => 4500],
                            ['Name' => 'MpesaReceiptNumber', 'Value' => 'UAB88MISMATCH'],
                        ],
                    ],
                ],
            ],
        ], ['X-Mpesa-Webhook-Token' => 'whsec_stage65_secret_token'])
            ->assertOk()
            ->assertJsonPath('meta.outcome', 'amount_mismatch');

        $this->assertSame(0, Payment::count());
        $this->assertSame('amount_mismatch', $txMismatch->fresh()->reconciliation_status);

        // 3. Failed / timeout ResultCode=1037 callback + Duplicate MpesaReceiptNumber check
        $txTimeout = MpesaTransaction::create([
            'transaction_mode' => 'stk_push',
            'checkout_request_id' => 'ws_CO_TIMEOUT_1',
            'student_profile_id' => $stuCtx['student']->id,
            'student_account_id' => $stuCtx['account']->id,
            'account_reference' => $inv->invoice_number,
            'amount' => '8000.00',
            'expected_amount' => '8000.00',
            'currency' => 'KES',
            'status' => 'initiated',
            'reconciliation_status' => 'pending',
        ]);

        $this->postJson('/api/webhooks/mpesa/stk-callback', [
            'Body' => [
                'stkCallback' => [
                    'CheckoutRequestID' => 'ws_CO_TIMEOUT_1',
                    'ResultCode' => 1037,
                    'ResultDesc' => 'DS timeout user cannot be reached',
                ],
            ],
        ], ['X-Mpesa-Webhook-Token' => 'whsec_stage65_secret_token'])
            ->assertOk()
            ->assertJsonPath('meta.outcome', 'timeout');

        $this->assertSame('timeout', $txTimeout->fresh()->status);

        // Existing Payment with external_reference -> duplicate MpesaReceiptNumber must block posting
        app(PaymentAllocationService::class)->recordPayment([
            'student_profile_id' => $stuCtx['student']->id,
            'payment_method' => PaymentMethod::BANK_TRANSFER->value,
            'external_reference' => 'DUP_MPESA_RCPT',
            'amount' => '1000.00',
            'payment_date' => '2026-02-17',
        ], $finance);

        $txDup = MpesaTransaction::create([
            'transaction_mode' => 'stk_push',
            'checkout_request_id' => 'ws_CO_DUP_1',
            'student_profile_id' => $stuCtx['student']->id,
            'student_account_id' => $stuCtx['account']->id,
            'account_reference' => $inv->invoice_number,
            'amount' => '1000.00',
            'expected_amount' => '1000.00',
            'currency' => 'KES',
            'status' => 'initiated',
            'reconciliation_status' => 'pending',
        ]);

        $this->postJson('/api/webhooks/mpesa/stk-callback', [
            'Body' => [
                'stkCallback' => [
                    'CheckoutRequestID' => 'ws_CO_DUP_1',
                    'ResultCode' => 0,
                    'CallbackMetadata' => [
                        'Item' => [
                            ['Name' => 'Amount', 'Value' => 1000],
                            ['Name' => 'MpesaReceiptNumber', 'Value' => 'DUP_MPESA_RCPT'],
                        ],
                    ],
                ],
            ],
        ], ['X-Mpesa-Webhook-Token' => 'whsec_stage65_secret_token'])
            ->assertOk()
            ->assertJsonPath('meta.outcome', 'duplicate');

        $this->assertSame('duplicate', $txDup->fresh()->reconciliation_status);
        $this->assertSame(1, Payment::count());
    }

    public function test_mpesa_c2b_validation_confirmation_unmatched_staging_and_finance_multi_invoice_reconciliation(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuA = $this->createEnrolledStudent($fixture);
        $stuB = $this->createEnrolledStudent($fixture);

        $invA1 = $this->createIssuedInvoice($fixture, $stuA['student'], $finance, '6000.00', 'Lab Fee');
        $invA2 = $this->createIssuedInvoice($fixture, $stuA['student'], $finance, '4000.00', 'Library Fee');

        $this->configureFakeMpesaSandbox();

        // 1. C2B Validation rejects unknown account reference & accepts exact Admission / Account / Invoice ref
        $this->postJson('/api/webhooks/mpesa/c2b/validation', [
            'BillRefNumber' => 'UNKNOWN-999',
            'TransAmount' => '5000',
        ], ['X-Mpesa-Webhook-Token' => 'whsec_stage65_secret_token'])
            ->assertOk()
            ->assertJsonPath('ResultCode', 'C2B00012');

        $this->postJson('/api/webhooks/mpesa/c2b/validation', [
            'BillRefNumber' => $invA1->invoice_number,
            'TransAmount' => '6000',
        ], ['X-Mpesa-Webhook-Token' => 'whsec_stage65_secret_token'])
            ->assertOk()
            ->assertJsonPath('ResultCode', 0);

        // 2. C2B Confirmation for closed student account MUST NOT post to account!
        $stuB['account']->update(['status' => StudentAccountStatus::CLOSED->value]);
        $this->postJson('/api/webhooks/mpesa/c2b/validation', [
            'BillRefNumber' => $stuB['account']->account_number,
            'TransAmount' => '2000',
        ], ['X-Mpesa-Webhook-Token' => 'whsec_stage65_secret_token'])
            ->assertOk()
            ->assertJsonPath('ResultCode', 'C2B00016');

        // 3. C2B Confirmation with unmatched BillRefNumber stages cleanly without creating Payment
        $c2bUnmatched = $this->postJson('/api/webhooks/mpesa/c2b/confirmation', [
            'TransID' => 'UAB_C2B_UNMATCH_1',
            'TransAmount' => '9500.00',
            'TransTime' => '20260218113000',
            'BillRefNumber' => 'WRONG-TYPO-REF',
            'MSISDN' => '254711222333',
            'FirstName' => 'Alice',
            'LastName' => 'Guardian',
        ], ['X-Mpesa-Webhook-Token' => 'whsec_stage65_secret_token'])->assertOk();

        $c2bUnmatched->assertJsonPath('reconciliation_status', 'unmatched');
        $txUnmatchedId = $c2bUnmatched->json('transaction_id');
        $this->assertSame(0, Payment::count());

        // Foreign currency C2B confirmation stages cleanly as amount_mismatch
        $this->postJson('/api/webhooks/mpesa/c2b/confirmation', [
            'TransID' => 'UAB_C2B_USD_1',
            'TransAmount' => '50.00',
            'Currency' => 'USD',
            'BillRefNumber' => $stuA['student']->admission_number,
        ], ['X-Mpesa-Webhook-Token' => 'whsec_stage65_secret_token'])
            ->assertOk()
            ->assertJsonPath('reconciliation_status', 'amount_mismatch');
        $this->assertSame(0, Payment::count());

        // 4. Finance reconciles unmatched C2B across multiple invoices of Student A (6,000 + 3,500 = 9,500)
        $this->actingAs($finance)->postJson("/api/finance/reconciliation/mpesa/{$txUnmatchedId}", [
            'action' => 'post_payment',
            'student_profile_id' => $stuA['student']->id,
            'allocations' => [
                ['invoice_id' => $invA1->id, 'amount' => 6000],
                ['invoice_id' => $invA2->id, 'amount' => 3500],
            ],
            'notes' => 'Verified guardian Paybill slip typo against student A admission form.',
        ])->assertOk()
            ->assertJsonPath('data.reconciliation_status', 'reconciled')
            ->assertJsonPath('data.status', 'completed');

        $invA1->refresh();
        $invA2->refresh();
        $this->assertSame(InvoiceStatus::PAID->value, $invA1->status);
        $this->assertSame(InvoiceStatus::PARTIALLY_PAID->value, $invA2->status);
        $this->assertSame('500.00', Money::fromDecimalString($invA2->balance));

        // Repeated C2B confirmation for SAME TransID remains idempotent (zero duplicate payment!)
        $this->postJson('/api/webhooks/mpesa/c2b/confirmation', [
            'TransID' => 'UAB_C2B_UNMATCH_1',
            'TransAmount' => '9500.00',
            'BillRefNumber' => 'WRONG-TYPO-REF',
        ], ['X-Mpesa-Webhook-Token' => 'whsec_stage65_secret_token'])
            ->assertOk()
            ->assertJsonPath('already_processed', true);
        $this->assertSame(1, Payment::count());
    }

    public function test_bank_csv_import_matching_duplicates_mismatch_ambiguous_debit_and_atomic_rollback(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuA = $this->createEnrolledStudent($fixture);
        $stuB = $this->createEnrolledStudent($fixture);

        $invA = $this->createIssuedInvoice($fixture, $stuA['student'], $finance, '12000.00', 'Engineering Tuition');
        $invB = $this->createIssuedInvoice($fixture, $stuB['student'], $finance, '7000.00', 'Lab Tuition');

        // Existing manually recorded payments for reference match & amount mismatch test
        app(PaymentAllocationService::class)->recordPayment([
            'student_profile_id' => $stuA['student']->id,
            'payment_method' => PaymentMethod::BANK_TRANSFER->value,
            'external_reference' => 'KCB-EXACT-01',
            'amount' => '4000.00',
            'payment_date' => '2026-02-05',
            'allocations' => [['invoice_id' => $invA->id, 'amount' => '4000.00']],
        ], $finance);

        app(PaymentAllocationService::class)->recordPayment([
            'student_profile_id' => $stuA['student']->id,
            'payment_method' => PaymentMethod::BANK_DEPOSIT->value,
            'external_reference' => 'KCB-AMT-DIFF',
            'amount' => '3000.00',
            'payment_date' => '2026-02-06',
        ], $finance);

        // 1. Invalid CSV row (malformed date on row 3) MUST atomically roll back batch (0 imports saved)
        $badCsv = "Transaction Date,Reference,Narration,Credit,Debit\n".
            "2026-02-10,REF-OK,{$stuA['student']->admission_number},1000,0\n".
            "NOT-A-DATE,REF-BAD,Corrupt row,500,0\n";

        $this->actingAs($finance)->post('/api/finance/bank-imports', [
            'bank_name' => 'KCB Bank Kenya',
            'account_number' => '11223344',
            'file' => UploadedFile::fake()->createWithContent('bad_stmt.csv', $badCsv),
        ], ['Accept' => 'application/json'])->assertStatus(422);

        $this->assertSame(0, BankStatementImport::count());
        $this->assertSame(0, BankStatementLine::count());

        // 2. Valid comprehensive CSV testing: matched_existing, suggested, amount_mismatch, ambiguous, unmatched, and debit ignored
        $goodCsv = "Transaction Date,Reference,Narration,Payer,Credit,Debit,Currency\n".
            "2026-02-05,KCB-EXACT-01,Direct fee payment,Alice,4000.00,0,KES\n".
            "2026-02-10,KCB-SUGG-01,Tuition {$invA->invoice_number},Parent A,5000.00,0,KES\n".
            "2026-02-06,KCB-AMT-DIFF,Bank slip mismatch,Alice,3500.00,0,KES\n".
            "2026-02-11,KCB-AMB-01,Split for {$stuA['student']->admission_number} and {$stuB['student']->admission_number},Uncle,6000.00,0,KES\n".
            "2026-02-12,KCB-UNM-01,Unknown cash deposit counter,Walkin,2000.00,0,KES\n".
            "2026-02-12,KCB-FEE-01,Monthly ledger charge,KCB,0,250.00,KES\n";

        $impRes = $this->actingAs($finance)->post('/api/finance/bank-imports', [
            'bank_name' => 'KCB Bank Kenya',
            'account_number' => '11223344',
            'file' => UploadedFile::fake()->createWithContent('kcb_feb_stmt.csv', $goodCsv),
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $impRes->assertJsonPath('data.total_rows', 6)
            ->assertJsonPath('data.matched_rows', 2)
            ->assertJsonPath('data.unmatched_rows', 3);

        $lines = collect($impRes->json('data.lines'))->keyBy('bank_reference');
        $this->assertSame('matched_existing', $lines['KCB-EXACT-01']['reconciliation_status']);
        $this->assertSame('suggested', $lines['KCB-SUGG-01']['reconciliation_status']);
        $this->assertSame($invA->id, $lines['KCB-SUGG-01']['matched_invoice']['id']);
        $this->assertSame('amount_mismatch', $lines['KCB-AMT-DIFF']['reconciliation_status']);
        $this->assertSame('ambiguous', $lines['KCB-AMB-01']['reconciliation_status']);
        $this->assertSame('unmatched', $lines['KCB-UNM-01']['reconciliation_status']);
        $this->assertSame('ignored', $lines['KCB-FEE-01']['reconciliation_status']);

        // Bank CSV import MUST NEVER auto-create Payments silently before reconciliation!
        $this->assertSame(2, Payment::count());

        // 3. Re-uploading identical CSV file is blocked with 422
        $this->actingAs($finance)->post('/api/finance/bank-imports', [
            'bank_name' => 'KCB Bank Kenya',
            'account_number' => '11223344',
            'file' => UploadedFile::fake()->createWithContent('kcb_feb_stmt.csv', $goodCsv),
        ], ['Accept' => 'application/json'])->assertStatus(422);

        // 4. Overlapping second CSV statement flags identical row as 'duplicate' without allowing posting!
        $overlapCsv = "Transaction Date,Reference,Narration,Credit,Debit\n".
            "2026-02-05,KCB-EXACT-01,Direct fee payment,4000.00,0\n".
            "2026-02-15,KCB-NEW-01,Second batch credit {$stuB['account']->account_number},4500.00,0\n";

        $imp2 = $this->actingAs($finance)->post('/api/finance/bank-imports', [
            'bank_name' => 'KCB Bank Kenya',
            'account_number' => '11223344',
            'file' => UploadedFile::fake()->createWithContent('kcb_overlap_stmt.csv', $overlapCsv),
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $imp2->assertJsonPath('data.duplicate_rows', 1)
            ->assertJsonPath('data.matched_rows', 1);

        $dupLine = collect($imp2->json('data.lines'))->firstWhere('bank_reference', 'KCB-EXACT-01');
        $this->assertSame('duplicate', $dupLine['reconciliation_status']);

        // Attempting to post a duplicate row into a Payment MUST fail cleanly with 422
        $this->actingAs($finance)->postJson("/api/finance/reconciliation/bank/{$dupLine['id']}", [
            'action' => 'post_payment',
            'student_profile_id' => $stuA['student']->id,
        ])->assertStatus(422);
    }

    public function test_bank_line_reconciliation_confirm_existing_post_payment_allocations_unallocated_credit_and_audit(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuA = $this->createEnrolledStudent($fixture);
        $invA = $this->createIssuedInvoice($fixture, $stuA['student'], $finance, '10000.00', 'Main Tuition');

        $existingManual = app(PaymentAllocationService::class)->recordPayment([
            'student_profile_id' => $stuA['student']->id,
            'payment_method' => PaymentMethod::BANK_TRANSFER->value,
            'external_reference' => 'BNK-MAN-900',
            'amount' => '3000.00',
            'payment_date' => '2026-02-01',
            'allocations' => [['invoice_id' => $invA->id, 'amount' => '3000.00']],
        ], $finance);

        $csv = "Transaction Date,Reference,Narration,Credit,Debit\n".
            "2026-02-01,BNK-MAN-900,Verified transfer,3000.00,0\n".
            "2026-02-10,BNK-EXCESS-901,Deposit over invoice {$invA->invoice_number},9000.00,0\n".
            "2026-02-11,BNK-FEE-IGNORE,Unknown reversal test,500.00,0\n";

        $imp = $this->actingAs($finance)->post('/api/finance/bank-imports', [
            'bank_name' => 'Equity Bank Kenya',
            'account_number' => '0192837465',
            'file' => UploadedFile::fake()->createWithContent('equity_feb.csv', $csv),
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $lines = collect($imp->json('data.lines'))->keyBy('bank_reference');
        $lineExisting = $lines['BNK-MAN-900'];
        $lineExcess = $lines['BNK-EXCESS-901'];
        $lineIgnore = $lines['BNK-FEE-IGNORE'];

        // 1. Confirm existing manual receipt (marks bank_reconciled, creates ZERO duplicate Payment, preserves immutable amount)
        $this->actingAs($finance)->postJson("/api/finance/reconciliation/bank/{$lineExisting['id']}", [
            'action' => 'confirm_existing_payment',
            'payment_id' => $existingManual->id,
            'notes' => 'Matched exact ref and amount.',
        ])->assertOk()
            ->assertJsonPath('data.reconciliation_status', 'reconciled')
            ->assertJsonPath('data.matched_payment.verification_status', PaymentVerificationStatus::BANK_RECONCILED->value);

        $this->assertSame(1, Payment::count());
        $this->assertSame('3000.00', Money::fromDecimalString($existingManual->fresh()->amount));

        // 2. Post suggested bank deposit (9,000 against 7,000 remaining invoice -> allocates 7,000 + leaves 2,000 unallocated_credit!)
        $this->actingAs($finance)->postJson("/api/finance/reconciliation/bank/{$lineExcess['id']}", [
            'action' => 'post_payment',
            'student_profile_id' => $stuA['student']->id,
            'invoice_id' => $invA->id,
            'notes' => 'Confirmed Equity deposit receipt.',
        ])->assertOk()
            ->assertJsonPath('data.reconciliation_status', 'reconciled')
            ->assertJsonPath('data.matched_payment.verification_status', PaymentVerificationStatus::BANK_RECONCILED->value)
            ->assertJsonPath('data.matched_payment.allocated_amount', 7000)
            ->assertJsonPath('data.matched_payment.unallocated_amount', 2000);

        $this->assertSame(2, Payment::count());

        // 3. Ignoring exception requires non-empty audit notes
        $this->actingAs($finance)->postJson("/api/finance/reconciliation/bank/{$lineIgnore['id']}", [
            'action' => 'ignore',
            'notes' => '',
        ])->assertStatus(422);

        $this->actingAs($finance)->postJson("/api/finance/reconciliation/bank/{$lineIgnore['id']}", [
            'action' => 'ignore',
            'notes' => 'Duplicate contra entry, verified with Equity RM.',
        ])->assertOk()->assertJsonPath('data.reconciliation_status', 'ignored');

        // 4. Ledger reconciles cleanly: Billed 10,000, Paid 12,000, Balance 0, Credit 2,000, Unallocated Credit 2,000!
        $this->actingAs($finance)->getJson("/api/finance/student-account/{$stuA['student']->id}/ledger")
            ->assertOk()
            ->assertJsonPath('data.balance_summary.total_billed', 10000)
            ->assertJsonPath('data.balance_summary.total_paid', 12000)
            ->assertJsonPath('data.balance_summary.balance', 0)
            ->assertJsonPath('data.balance_summary.credit_balance', 2000)
            ->assertJsonPath('data.balance_summary.unallocated_credit', 2000);

        $this->assertTrue(AuditLog::where('action', 'bank_line_reconciled')->exists());
        $this->assertTrue(AuditLog::where('action', 'payment_bank_reconciled')->exists());
        $this->assertTrue(AuditLog::where('action', 'bank_line_ignored')->exists());
    }

    public function test_seven_role_rbac_admin_readonly_student_portal_anti_idor_and_pii_security(): void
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

        $invA = $this->createIssuedInvoice($fixture, $stuA['student'], $finance, '5000.00', 'Stu A Fee');
        $invB = $this->createIssuedInvoice($fixture, $stuB['student'], $finance, '6000.00', 'Stu B Fee');

        $txB = MpesaTransaction::create([
            'transaction_mode' => 'stk_push',
            'checkout_request_id' => 'ws_CO_RBAC_B',
            'student_profile_id' => $stuB['student']->id,
            'student_account_id' => $stuB['account']->id,
            'invoice_id' => $invB->id,
            'phone_number' => '254712000002',
            'account_reference' => $invB->invoice_number,
            'amount' => '6000.00',
            'expected_amount' => '6000.00',
            'currency' => 'KES',
            'status' => 'unmatched',
            'reconciliation_status' => 'unmatched',
            'mpesa_receipt_number' => 'RBAC_UNM_1',
        ]);

        // 1. Privileged read: super_admin, finance_officer, and admin can read reconciliation endpoints
        foreach ([$superAdmin, $finance, $admin] as $reader) {
            $this->actingAs($reader)->getJson('/api/finance/integrations/status')->assertOk();
            $this->actingAs($reader)->getJson('/api/finance/mpesa/transactions')->assertOk();
            $this->actingAs($reader)->getJson('/api/finance/bank-imports')->assertOk();
            $this->actingAs($reader)->getJson('/api/finance/reconciliation/queue')->assertOk();
        }

        // 2. Strict Admin read-only enforcement on mutations!
        $this->actingAs($admin)->postJson('/api/finance/mpesa/stk-push', [
            'student_profile_id' => $stuA['student']->id,
            'phone_number' => '0712000001',
            'amount' => 1000,
        ])->assertStatus(403);

        $this->actingAs($admin)->postJson('/api/finance/bank-imports', [
            'bank_name' => 'KCB',
            'csv_content' => "Date,Credit\n2026-02-01,1000\n",
        ])->assertStatus(403);

        $this->actingAs($admin)->postJson("/api/finance/reconciliation/mpesa/{$txB->id}", [
            'action' => 'ignore',
            'notes' => 'Should be forbidden for admin',
        ])->assertStatus(403);

        // 3. Registrar, Admissions, Teacher, and Student are blocked from ALL /api/finance/* endpoints
        foreach ([$registrar, $admissions, $teacher, $stuA['user']] as $blocked) {
            $this->actingAs($blocked)->getJson('/api/finance/integrations/status')->assertStatus(403);
            $this->actingAs($blocked)->getJson('/api/finance/reconciliation/queue')->assertStatus(403);
            $this->actingAs($blocked)->postJson('/api/finance/mpesa/stk-push', [
                'student_profile_id' => $stuA['student']->id,
                'phone_number' => '0712000001',
                'amount' => 1000,
            ])->assertStatus(403);
        }

        // 4. Student self-portal M-Pesa ownership & cross-student anti-IDOR
        $this->actingAs($stuA['user'])->getJson('/api/student/payments/mpesa')->assertOk()
            ->assertJsonMissing(['checkout_request_id' => 'ws_CO_RBAC_B']);

        // Tampered student_profile_id + cross-student invoice_id rejected cleanly
        $this->actingAs($stuA['user'])->postJson('/api/student/payments/mpesa/stk-push', [
            'student_profile_id' => $stuB['student']->id,
            'invoice_id' => $invB->id,
            'phone_number' => '0712000001',
            'amount' => 1000,
        ])->assertStatus(422);

        // Cross-student & missing ID return indistinguishable 403
        $this->actingAs($stuA['user'])->getJson("/api/student/payments/mpesa/{$txB->id}")->assertStatus(403);
        $this->actingAs($stuA['user'])->getJson('/api/student/payments/mpesa/999999')->assertStatus(403);
        $this->actingAs($stuA['user'])->postJson("/api/student/payments/mpesa/{$txB->id}/query")->assertStatus(403);

        // Non-student roles cannot call /api/student/payments/mpesa
        foreach ([$superAdmin, $finance, $admin, $registrar, $admissions, $teacher] as $nonStu) {
            $this->actingAs($nonStu)->getJson('/api/student/payments/mpesa')->assertStatus(403);
        }

        // Finance Officer authorized mutation succeeds cleanly
        $this->actingAs($finance)->postJson("/api/finance/reconciliation/mpesa/{$txB->id}", [
            'action' => 'ignore',
            'notes' => 'Authorized finance cleanup',
        ])->assertOk();
    }

    public function test_delayed_mpesa_query_verification_and_report_integration(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $stuCtx = $this->createEnrolledStudent($fixture);
        $inv = $this->createIssuedInvoice($fixture, $stuCtx['student'], $finance, '11000.00', 'Workshop Fee');

        $this->configureFakeMpesaSandbox();

        Http::fake([
            'sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response(['access_token' => 'tok_delay_check'], 200),
            'sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => Http::response([
                'MerchantRequestID' => 'MRQ-DELAY-01',
                'CheckoutRequestID' => 'ws_CO_DELAY_01',
                'ResponseCode' => '0',
                'ResponseDescription' => 'Accepted',
                'CustomerMessage' => 'Check phone',
            ], 200),
            'sandbox.safaricom.co.ke/mpesa/stkpushquery/v1/query' => Http::sequence()
                ->push(['ResponseCode' => '0', 'ResultCode' => '1037', 'ResultDesc' => 'DS timeout'], 200)
                ->push([
                    'ResponseCode' => '0',
                    'ResultCode' => '0',
                    'ResultDesc' => 'The service request is processed successfully.',
                    'MpesaReceiptNumber' => 'DELAYED_OK_777',
                    'Amount' => 11000,
                ], 200),
        ]);

        // 1. Staff initiates STK push
        $init = $this->actingAs($finance)->postJson('/api/finance/mpesa/stk-push', [
            'student_profile_id' => $stuCtx['student']->id,
            'invoice_id' => $inv->id,
            'phone_number' => '254712000001',
            'amount' => 11000,
        ])->assertStatus(201);

        $txId = $init->json('data.id');

        // 2. First student status query hits temporary timeout (no Payment posted yet)
        $this->actingAs($stuCtx['user'])->postJson("/api/student/payments/mpesa/{$txId}/query")
            ->assertOk()
            ->assertJsonPath('data.status', 'timeout');
        $this->assertSame(0, Payment::count());

        // 3. Delayed finance verification query confirms & posts full 11,000 payment cleanly!
        $this->actingAs($finance)->postJson("/api/finance/mpesa/{$txId}/query")
            ->assertOk()
            ->assertJsonPath('outcome', 'completed')
            ->assertJsonPath('data.payment.verification_status', PaymentVerificationStatus::GATEWAY_VERIFIED->value);

        $this->assertSame(1, Payment::count());
        $this->assertSame(InvoiceStatus::PAID->value, $inv->fresh()->status);

        // 4. Finance collection report includes the verified M-Pesa payment accurately without double counting
        $report = app(ReportService::class)->getFeeCollection([
            'academic_year_id' => $fixture['ay']->id,
            'semester_id' => $fixture['sem']->id,
        ]);
        $this->assertEqualsWithDelta(11000.00, (float) $report['total_collected'], 0.001);
        $this->assertSame(1, $report['number_of_payments']);
    }
}
