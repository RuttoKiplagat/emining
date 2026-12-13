<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\EnrollmentStatus;
use App\Enums\StudentAccountStatus;
use App\Enums\StudentStatus;
use App\Models\AcademicYear;
use App\Models\AdmissionApplication;
use App\Models\Department;
use App\Models\FeeStructure;
use App\Models\Intake;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Program;
use App\Models\Role;
use App\Models\Semester;
use App\Models\StudentAccount;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\AdmissionsService;
use App\Services\StudentAccountService;
use App\Services\StudentEnrollmentService;
use App\Services\StudentLedgerService;
use App\Services\StudentService;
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
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class Stage61FinanceFoundationTest extends TestCase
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
        $dept = Department::factory()->create(['code' => 'S61-ICT', 'name' => 'Computing & Informatics', 'is_active' => true]);
        $programA = Program::factory()->create(['department_id' => $dept->id, 'code' => 'S61-DIT', 'name' => 'Diploma in ICT', 'is_active' => true]);
        $programB = Program::factory()->create(['department_id' => $dept->id, 'code' => 'S61-CIT', 'name' => 'Certificate in ICT', 'is_active' => true]);
        $inactiveProgram = Program::factory()->create(['department_id' => $dept->id, 'code' => 'S61-OLD', 'name' => 'Archived Program', 'is_active' => false]);

        $ay1 = AcademicYear::factory()->create([
            'code' => 'S61-AY26',
            'name' => 'Academic Year 2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
            'is_current' => true,
        ]);
        $ay2 = AcademicYear::factory()->create([
            'code' => 'S61-AY27',
            'name' => 'Academic Year 2027',
            'start_date' => '2027-01-01',
            'end_date' => '2027-12-31',
            'is_active' => true,
            'is_current' => false,
        ]);
        $inactiveAy = AcademicYear::factory()->create([
            'code' => 'S61-AY20',
            'name' => 'Academic Year 2020',
            'start_date' => '2020-01-01',
            'end_date' => '2020-12-31',
            'is_active' => false,
            'is_current' => false,
        ]);

        $sem1 = Semester::factory()->create([
            'academic_year_id' => $ay1->id,
            'code' => 'S61-SEM1',
            'name' => 'Semester 1 2026',
            'start_date' => '2026-01-05',
            'end_date' => '2026-04-30',
            'is_active' => true,
            'is_current' => true,
        ]);
        $semAy2 = Semester::factory()->create([
            'academic_year_id' => $ay2->id,
            'code' => 'S61-SEM27',
            'name' => 'Semester 1 2027',
            'start_date' => '2027-01-05',
            'end_date' => '2027-04-30',
            'is_active' => true,
            'is_current' => false,
        ]);
        $inactiveSem = Semester::factory()->create([
            'academic_year_id' => $ay1->id,
            'code' => 'S61-SEM0',
            'name' => 'Inactive Sem',
            'start_date' => '2026-05-01',
            'end_date' => '2026-08-30',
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

        return compact('dept', 'programA', 'programB', 'inactiveProgram', 'ay1', 'ay2', 'inactiveAy', 'sem1', 'semAy2', 'inactiveSem', 'intake');
    }

    public function test_fee_structure_crud_status_lifecycle_duplicate_and_validation_guards(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');

        $payload = [
            'name' => 'Semester 1 Tuition Fee',
            'program_id' => $fixture['programA']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'intake_id' => $fixture['intake']->id,
            'amount' => 25500,
            'currency' => 'KES',
            'type' => 'tuition',
            'is_mandatory' => true,
            'description' => 'Core tuition fee for Diploma ICT',
        ];

        $createRes = $this->actingAs($finance)->postJson('/api/finance/fee-structures', $payload);
        $createRes->assertStatus(201)->assertJsonPath('data.name', 'Semester 1 Tuition Fee');
        $feeId = (int) $createRes->json('data.id');
        $feeCode = (string) $createRes->json('data.code');

        $this->assertNotEmpty($feeCode);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'fee_structure_created',
            'auditable_type' => FeeStructure::class,
            'auditable_id' => $feeId,
        ]);

        // Duplicate scope + name + type blocked
        $this->actingAs($finance)->postJson('/api/finance/fee-structures', $payload)->assertStatus(422);

        // Duplicate code blocked
        $this->actingAs($finance)->postJson('/api/finance/fee-structures', array_merge($payload, [
            'code' => $feeCode,
            'name' => 'Different Fee Name',
        ]))->assertStatus(422);

        // Negative amount blocked
        $this->actingAs($finance)->postJson('/api/finance/fee-structures', array_merge($payload, [
            'name' => 'Negative Fee',
            'amount' => -100,
        ]))->assertStatus(422);

        // Mismatched semester vs academic year blocked
        $this->actingAs($finance)->postJson('/api/finance/fee-structures', array_merge($payload, [
            'name' => 'Mismatched Period Fee',
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['semAy2']->id,
        ]))->assertStatus(422);

        // Inactive program / AY / semester blocked
        $this->actingAs($finance)->postJson('/api/finance/fee-structures', array_merge($payload, [
            'name' => 'Inactive Program Fee',
            'program_id' => $fixture['inactiveProgram']->id,
        ]))->assertStatus(422);

        $this->actingAs($finance)->postJson('/api/finance/fee-structures', array_merge($payload, [
            'name' => 'Inactive AY Fee',
            'academic_year_id' => $fixture['inactiveAy']->id,
            'semester_id' => null,
            'intake_id' => null,
        ]))->assertStatus(422);

        $this->actingAs($finance)->postJson('/api/finance/fee-structures', array_merge($payload, [
            'name' => 'Inactive Sem Fee',
            'semester_id' => $fixture['inactiveSem']->id,
        ]))->assertStatus(422);

        // Update unbilled fee structure
        $this->actingAs($finance)->putJson("/api/finance/fee-structures/{$feeId}", [
            'name' => 'Semester 1 Tuition Fee Revised',
            'amount' => 26000,
        ])->assertStatus(200)->assertJsonPath('data.amount', 26000);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'fee_structure_updated',
            'auditable_id' => $feeId,
        ]);

        // Deactivate and reactivate
        $this->actingAs($finance)->patchJson("/api/finance/fee-structures/{$feeId}/status", [
            'is_active' => false,
            'reason' => 'Mid-year pause',
        ])->assertStatus(200)->assertJsonPath('data.is_active', false);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'fee_structure_deactivated',
            'auditable_id' => $feeId,
        ]);

        $this->actingAs($finance)->patchJson("/api/finance/fee-structures/{$feeId}/status", [
            'is_active' => true,
        ])->assertStatus(200)->assertJsonPath('data.is_active', true);

        // Filter & lookups endpoints
        $this->actingAs($finance)->getJson('/api/finance/lookups')
            ->assertStatus(200)
            ->assertJsonStructure(['default_currency', 'fee_types', 'programs', 'academic_years', 'semesters', 'intakes']);

        $this->actingAs($finance)->getJson('/api/finance/fee-structures?search=Revised')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        // Delete unbilled fee structure
        $this->actingAs($finance)->deleteJson("/api/finance/fee-structures/{$feeId}")
            ->assertStatus(200);

        $this->assertSoftDeleted('fee_structures', ['id' => $feeId]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'fee_structure_deleted',
            'auditable_id' => $feeId,
        ]);
    }

    public function test_historical_fee_structure_with_invoices_protects_scope_amount_and_deletion(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $admin = $this->createUserWithRole('admin');

        $student = app(StudentService::class)->createStudent([
            'first_name' => 'Grace',
            'last_name' => 'Muthoni',
            'email' => 'grace.muthoni.s61@example.com',
            'program_id' => $fixture['programA']->id,
            'intake_id' => $fixture['intake']->id,
        ], $admin);

        $res = $this->actingAs($finance)->postJson('/api/finance/fee-structures', [
            'name' => 'Workshop Materials Fee',
            'program_id' => $fixture['programA']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'amount' => 4500,
            'type' => 'other',
        ]);
        $res->assertStatus(201);
        $feeId = (int) $res->json('data.id');

        Invoice::create([
            'student_profile_id' => $student->id,
            'fee_structure_id' => $feeId,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'description' => 'Workshop Materials Fee',
            'amount' => 4500,
            'amount_paid' => 0,
            'status' => 'unpaid',
        ]);

        // Deleting billed structure must return 422
        $this->actingAs($finance)->deleteJson("/api/finance/fee-structures/{$feeId}")
            ->assertStatus(422);

        // Mutating financial amount or program scope must return 422
        $this->actingAs($finance)->putJson("/api/finance/fee-structures/{$feeId}", [
            'amount' => 5200,
        ])->assertStatus(422);

        $this->actingAs($finance)->putJson("/api/finance/fee-structures/{$feeId}", [
            'program_id' => $fixture['programB']->id,
        ])->assertStatus(422);

        // Updating description/effective window or deactivating remains allowed
        $this->actingAs($finance)->putJson("/api/finance/fee-structures/{$feeId}", [
            'description' => 'Updated descriptive note only',
        ])->assertStatus(200);

        $this->actingAs($finance)->patchJson("/api/finance/fee-structures/{$feeId}/status", [
            'is_active' => false,
        ])->assertStatus(200)->assertJsonPath('data.is_active', false);
    }

    public function test_student_account_auto_provisioning_uniqueness_recalculation_and_status_lifecycle(): void
    {
        $fixture = $this->createAcademicFixture();
        $finance = $this->createUserWithRole('finance_officer');
        $admin = $this->createUserWithRole('admin');

        // 1. Auto-provision via StudentService::createStudent
        $student = app(StudentService::class)->createStudent([
            'first_name' => 'Brian',
            'last_name' => 'Kiprop',
            'email' => 'brian.kiprop.s61@example.com',
            'program_id' => $fixture['programA']->id,
            'intake_id' => $fixture['intake']->id,
        ], $admin);

        $this->assertDatabaseHas('student_accounts', [
            'student_profile_id' => $student->id,
            'account_number' => sprintf('FIN-STU-%05d', $student->id),
            'currency' => 'KES',
            'status' => StudentAccountStatus::ACTIVE->value,
        ]);

        // Re-running ensureAccountForStudent is idempotent
        $accountA = app(StudentAccountService::class)->ensureAccountForStudent($student->id, $finance);
        $accountB = app(StudentAccountService::class)->ensureAccountForStudent($student->id, $finance);
        $this->assertSame($accountA->id, $accountB->id);
        $this->assertSame(1, StudentAccount::where('student_profile_id', $student->id)->count());

        // 2. Manual student without account can be provisioned via endpoint (201 once, 200 if repeated)
        $manualUser = $this->createUserWithRole('student');
        $manualStudent = StudentProfile::create([
            'user_id' => $manualUser->id,
            'admission_number' => 'EMI/2026/9901',
            'first_name' => 'Alice',
            'last_name' => 'Njeri',
            'program_id' => $fixture['programA']->id,
            'intake_id' => $fixture['intake']->id,
            'status' => StudentStatus::ACTIVE,
        ]);

        $this->actingAs($finance)->postJson('/api/finance/student-accounts/provision', [
            'student_profile_id' => $manualStudent->id,
        ])->assertStatus(201);

        $this->actingAs($finance)->postJson('/api/finance/student-accounts/provision', [
            'student_profile_id' => $manualStudent->id,
        ])->assertStatus(200);

        // 3. Recalculation handles active invoices, cancelled invoices, and overpayments cleanly
        $fee = FeeStructure::create([
            'code' => 'FS-S61-CALC',
            'name' => 'Term Tuition',
            'program_id' => $fixture['programA']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'amount' => 10000,
            'currency' => 'KES',
            'type' => 'tuition',
            'is_active' => true,
        ]);

        $inv = Invoice::create([
            'student_profile_id' => $student->id,
            'fee_structure_id' => $fee->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'description' => 'Term Tuition',
            'amount' => 10000,
            'amount_paid' => 0,
            'status' => 'unpaid',
        ]);

        // Cancelled invoice should be excluded
        Invoice::create([
            'student_profile_id' => $student->id,
            'fee_structure_id' => null,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'description' => 'Cancelled Misc Invoice',
            'amount' => 3000,
            'amount_paid' => 0,
            'status' => 'cancelled',
        ]);

        Payment::create([
            'student_profile_id' => $student->id,
            'invoice_id' => $inv->id,
            'amount' => 12500,
            'payment_method' => 'bank',
            'reference_number' => 'S61-OVERPAY-001',
            'payment_date' => now(),
            'status' => 'completed',
            'processed_by' => $finance->id,
        ]);

        $recalcRes = $this->actingAs($finance)->postJson("/api/finance/student-account/{$student->id}/recalculate");
        $recalcRes->assertStatus(200)
            ->assertJsonPath('data.total_billed', 10000)
            ->assertJsonPath('data.total_paid', 12500)
            ->assertJsonPath('data.balance', 0)
            ->assertJsonPath('data.credit_balance', 2500);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'student_account_recalculated',
            'auditable_id' => $accountA->id,
        ]);

        // 4. Status lifecycle transition & audit
        $this->actingAs($finance)->patchJson("/api/finance/student-account/{$student->id}/status", [
            'status' => 'hold',
            'remarks' => 'Clearance verification pending',
        ])->assertStatus(200)->assertJsonPath('data.status', 'hold');

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'student_account_status_updated',
            'auditable_id' => $accountA->id,
        ]);

        // 5. Overview & directory filters
        $this->actingAs($finance)->getJson('/api/finance/overview')
            ->assertStatus(200)
            ->assertJsonStructure([
                'currency',
                'fee_structures_summary',
                'accounts_summary',
                'recent_fee_structures',
                'recent_accounts',
                'recent_audit_logs',
                'programs',
            ]);

        $this->actingAs($finance)->getJson('/api/finance/student-accounts?balance_state=credit&status=hold')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }

    public function test_admissions_approval_and_enrollment_auto_provision_student_account(): void
    {
        $fixture = $this->createAcademicFixture();
        $admissions = $this->createUserWithRole('admissions_officer');
        $registrar = $this->createUserWithRole('registrar');

        $application = AdmissionApplication::create([
            'first_name' => 'faith',
            'last_name' => 'chebet',
            'email' => 'faith.chebet.s61@example.com',
            'phone' => '0712000111',
            'dob' => '2003-04-12',
            'gender' => 'Female',
            'national_id' => '34567890',
            'address' => 'Nakuru',
            'program_id' => $fixture['programA']->id,
            'intake_id' => $fixture['intake']->id,
            'status' => 'pending',
            'application_date' => now(),
        ]);

        $reviewed = app(AdmissionsService::class)->reviewApplication($application->id, 'approved', $admissions->id, 'Meets entry requirements');
        $this->assertNotNull($reviewed->created_student_id);
        $this->assertDatabaseHas('student_accounts', [
            'student_profile_id' => $reviewed->created_student_id,
            'status' => 'active',
        ]);

        // Manual unprovisioned student enrolled via StudentEnrollmentService also receives StudentAccount
        $u = $this->createUserWithRole('student');
        $manualStudent = StudentProfile::create([
            'user_id' => $u->id,
            'admission_number' => 'EMI/2026/9902',
            'first_name' => 'Samuel',
            'last_name' => 'Otieno',
            'program_id' => $fixture['programA']->id,
            'intake_id' => $fixture['intake']->id,
            'status' => StudentStatus::ACTIVE,
        ]);

        $this->assertDatabaseMissing('student_accounts', ['student_profile_id' => $manualStudent->id]);

        app(StudentEnrollmentService::class)->enrollStudent([
            'student_profile_id' => $manualStudent->id,
            'program_id' => $fixture['programA']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'intake_id' => $fixture['intake']->id,
            'status' => EnrollmentStatus::ACTIVE->value,
        ], $registrar);

        $this->assertDatabaseHas('student_accounts', ['student_profile_id' => $manualStudent->id]);
    }

    public function test_cascade_and_dependency_protection_preserves_financial_history(): void
    {
        $fixture = $this->createAcademicFixture();
        $superAdmin = $this->createUserWithRole('super_admin');
        $finance = $this->createUserWithRole('finance_officer');

        $isolatedStudent = app(StudentService::class)->createStudent([
            'first_name' => 'Isolated',
            'last_name' => 'Student',
            'email' => 'isolated.s61@example.com',
            'program_id' => $fixture['programA']->id,
            'intake_id' => $fixture['intake']->id,
        ], $superAdmin);

        // Isolated 0-balance student can be soft-deleted safely
        app(StudentService::class)->deleteStudent($isolatedStudent);
        $this->assertSoftDeleted('student_profiles', ['id' => $isolatedStudent->id]);
        $this->assertSoftDeleted('student_accounts', ['student_profile_id' => $isolatedStudent->id]);

        // Student with invoice cannot be deleted directly or via user endpoint
        $billedStudent = app(StudentService::class)->createStudent([
            'first_name' => 'Billed',
            'last_name' => 'Student',
            'email' => 'billed.s61@example.com',
            'program_id' => $fixture['programA']->id,
            'intake_id' => $fixture['intake']->id,
        ], $superAdmin);

        $fee = FeeStructure::create([
            'code' => 'FS-S61-DEL',
            'name' => 'Exam Fee',
            'program_id' => $fixture['programB']->id,
            'academic_year_id' => $fixture['ay2']->id,
            'semester_id' => $fixture['semAy2']->id,
            'amount' => 1500,
            'type' => 'exam',
            'is_active' => true,
        ]);

        Invoice::create([
            'student_profile_id' => $billedStudent->id,
            'fee_structure_id' => $fee->id,
            'academic_year_id' => $fixture['ay2']->id,
            'semester_id' => $fixture['semAy2']->id,
            'description' => 'Exam Fee',
            'amount' => 1500,
            'status' => 'unpaid',
        ]);

        try {
            app(StudentService::class)->deleteStudent($billedStudent);
            $this->fail('Expected ValidationException when deleting student with invoices.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('student', $e->errors());
        }

        $this->actingAs($superAdmin)->deleteJson("/api/users/{$billedStudent->user_id}")
            ->assertStatus(422);

        // Academic hierarchy deletions blocked when fee structures or invoices reference them
        $this->actingAs($superAdmin)->deleteJson("/api/academic-years/{$fixture['ay2']->id}")->assertStatus(422);
        $this->actingAs($superAdmin)->deleteJson("/api/semesters/{$fixture['semAy2']->id}")->assertStatus(422);

        $ayWithIntakeOnly = AcademicYear::factory()->create([
            'code' => 'S61-AY28',
            'name' => 'Academic Year 2028',
            'start_date' => '2028-01-01',
            'end_date' => '2028-12-31',
            'is_active' => true,
        ]);
        $intakeOnly = Intake::factory()->create([
            'academic_year_id' => $ayWithIntakeOnly->id,
            'name' => 'Jan 2028 Intake',
            'start_date' => '2028-01-05',
            'end_date' => '2028-04-30',
            'is_active' => true,
        ]);
        FeeStructure::create([
            'code' => 'FS-S61-INK',
            'name' => 'Intake Registration Fee',
            'intake_id' => $intakeOnly->id,
            'academic_year_id' => $ayWithIntakeOnly->id,
            'amount' => 500,
            'type' => 'other',
            'is_active' => true,
        ]);
        $this->actingAs($superAdmin)->deleteJson("/api/intakes/{$intakeOnly->id}")->assertStatus(422);

        // Unknown student account detail -> 404 for authorized finance officer
        $this->actingAs($finance)->getJson('/api/finance/student-account/999999')->assertStatus(404);
    }

    public function test_rbac_seven_role_matrix_and_student_ownership_isolation(): void
    {
        $fixture = $this->createAcademicFixture();

        $superAdmin = $this->createUserWithRole('super_admin');
        $admin = $this->createUserWithRole('admin');
        $finance = $this->createUserWithRole('finance_officer');
        $registrar = $this->createUserWithRole('registrar');
        $admissions = $this->createUserWithRole('admissions_officer');
        $teacher = $this->createUserWithRole('teacher');

        $studentA = app(StudentService::class)->createStudent([
            'first_name' => 'StudentA',
            'last_name' => 'Own',
            'email' => 'student.a.s61@example.com',
            'national_id' => '99887766',
            'program_id' => $fixture['programA']->id,
            'intake_id' => $fixture['intake']->id,
        ], $admin);

        $studentB = app(StudentService::class)->createStudent([
            'first_name' => 'StudentB',
            'last_name' => 'Other',
            'email' => 'student.b.s61@example.com',
            'national_id' => '55443322',
            'program_id' => $fixture['programA']->id,
            'intake_id' => $fixture['intake']->id,
        ], $admin);

        $fee = FeeStructure::create([
            'code' => 'FS-S61-RBAC',
            'name' => 'Library Fee',
            'program_id' => $fixture['programA']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'amount' => 1200,
            'type' => 'library',
            'is_active' => true,
        ]);

        // Authorized finance / admin / super_admin can view finance modules
        foreach ([$finance, $admin, $superAdmin] as $authorized) {
            $this->actingAs($authorized)->getJson('/api/finance/overview')->assertStatus(200);
            $this->actingAs($authorized)->getJson('/api/finance/lookups')->assertStatus(200);
            $this->actingAs($authorized)->getJson('/api/finance/fee-structures')->assertStatus(200);
            $this->actingAs($authorized)->getJson('/api/finance/student-accounts')->assertStatus(200);
            $detail = $this->actingAs($authorized)->getJson("/api/finance/student-account/{$studentA->id}");
            $detail->assertStatus(200)->assertJsonStructure(['account', 'student', 'invoices', 'payments', 'audit_logs']);
            $this->assertArrayNotHasKey('national_id', $detail->json('student'));
        }

        // Registrar, admissions, teacher, student cannot access institutional finance directories or mutations
        foreach ([$registrar, $admissions, $teacher, $studentA->user] as $unauthorized) {
            $this->actingAs($unauthorized)->getJson('/api/finance/overview')->assertStatus(403);
            $this->actingAs($unauthorized)->getJson('/api/finance/lookups')->assertStatus(403);
            $this->actingAs($unauthorized)->getJson('/api/finance/fee-structures')->assertStatus(403);
            $this->actingAs($unauthorized)->getJson('/api/finance/student-accounts')->assertStatus(403);
            $this->actingAs($unauthorized)->postJson('/api/finance/fee-structures', [
                'name' => 'Unauthorized',
                'amount' => 100,
                'type' => 'other',
            ])->assertStatus(403);
            $this->actingAs($unauthorized)->patchJson("/api/finance/fee-structures/{$fee->id}/status", [
                'is_active' => false,
            ])->assertStatus(403);
            $this->actingAs($unauthorized)->deleteJson("/api/finance/fee-structures/{$fee->id}")->assertStatus(403);
            $this->actingAs($unauthorized)->postJson('/api/finance/student-accounts/provision', [
                'student_profile_id' => $studentA->id,
            ])->assertStatus(403);
            $this->actingAs($unauthorized)->postJson("/api/finance/student-account/{$studentA->id}/recalculate")->assertStatus(403);
            $this->actingAs($unauthorized)->patchJson("/api/finance/student-account/{$studentA->id}/status", [
                'status' => 'hold',
            ])->assertStatus(403);
        }

        // Student A can view own account (no audit_logs exposed), blocked from Student B & non-existent IDs (403, not 404)
        $ownRes = $this->actingAs($studentA->user)->getJson("/api/finance/student-account/{$studentA->id}");
        $ownRes->assertStatus(200);
        $this->assertSame([], $ownRes->json('audit_logs'));

        $this->actingAs($studentA->user)->getJson("/api/finance/student-account/{$studentB->id}")->assertStatus(403);
        $this->actingAs($studentA->user)->getJson('/api/finance/student-account/999999')->assertStatus(403);

        // Finance officer cannot mutate non-finance academic modules
        $this->actingAs($finance)->postJson('/api/programs', [
            'department_id' => $fixture['dept']->id,
            'code' => 'UNAUTH',
            'name' => 'Unauthorized',
            'level' => 'certificate',
        ])->assertStatus(403);
    }

    public function test_ledger_service_blocks_inactive_and_mismatched_fee_structure_invoicing(): void
    {
        $fixture = $this->createAcademicFixture();
        $admin = $this->createUserWithRole('admin');
        $student = app(StudentService::class)->createStudent([
            'first_name' => 'Guard',
            'last_name' => 'Check',
            'email' => 'guard.check.s61@example.com',
            'program_id' => $fixture['programA']->id,
            'intake_id' => $fixture['intake']->id,
        ], $admin);

        $inactiveFee = FeeStructure::create([
            'code' => 'FS-S61-INACT',
            'name' => 'Inactive Fee',
            'program_id' => $fixture['programA']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'amount' => 2000,
            'type' => 'other',
            'is_active' => false,
        ]);

        $otherProgramFee = FeeStructure::create([
            'code' => 'FS-S61-PROGB',
            'name' => 'Program B Tuition',
            'program_id' => $fixture['programB']->id,
            'academic_year_id' => $fixture['ay1']->id,
            'semester_id' => $fixture['sem1']->id,
            'amount' => 5000,
            'type' => 'tuition',
            'is_active' => true,
        ]);

        $ledgerService = app(StudentLedgerService::class);

        try {
            $ledgerService->createInvoice([
                'student_profile_id' => $student->id,
                'fee_structure_id' => $inactiveFee->id,
                'academic_year_id' => $fixture['ay1']->id,
                'semester_id' => $fixture['sem1']->id,
                'description' => 'Should fail inactive',
                'amount' => 2000,
            ]);
            $this->fail('Expected ValidationException for inactive fee structure.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('fee_structure_id', $e->errors());
        }

        try {
            $ledgerService->createInvoice([
                'student_profile_id' => $student->id,
                'fee_structure_id' => $otherProgramFee->id,
                'academic_year_id' => $fixture['ay1']->id,
                'semester_id' => $fixture['sem1']->id,
                'description' => 'Should fail wrong program',
                'amount' => 5000,
            ]);
            $this->fail('Expected ValidationException for wrong program fee structure.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('fee_structure_id', $e->errors());
        }
    }
}
