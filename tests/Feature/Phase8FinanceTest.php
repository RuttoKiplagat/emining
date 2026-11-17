<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Models\User;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\FeeStructure;
use App\Models\AcademicYear;
use App\Models\Semester;

class Phase8FinanceTest extends TestCase
{
    use RefreshDatabase;

    protected $admin;
    protected $finance;
    protected $student;
    protected $studentUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RoleSeeder::class);
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $this->seed(\Database\Seeders\Phase8FinanceSeeder::class);

        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::where('slug', 'admin')->first());

        $this->finance = User::factory()->create();
        $this->finance->roles()->attach(Role::where('slug', 'finance_officer')->first());

        $this->studentUser = User::factory()->create();
        $this->studentUser->roles()->attach(Role::where('slug', 'student')->first());

        $this->student = StudentProfile::factory()->create([
            'user_id' => $this->studentUser->id
        ]);
    }

    public function test_finance_officer_can_create_fee_structure()
    {
        $response = $this->actingAs($this->finance)->postJson('/api/finance/fee-structures', [
            'name' => 'Tuition 2026',
            'amount' => 50000,
            'type' => 'tuition'
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('fee_structures', ['name' => 'Tuition 2026', 'amount' => 50000]);
    }

    public function test_student_cannot_create_fee_structure()
    {
        $response = $this->actingAs($this->studentUser)->postJson('/api/finance/fee-structures', [
            'name' => 'Tuition 2026',
            'amount' => 50000,
            'type' => 'tuition'
        ]);

        $response->assertStatus(403);
    }

    public function test_billing_student_updates_ledger_idempotently()
    {
        $fee = FeeStructure::create(['name' => 'Tuition', 'amount' => 10000, 'type' => 'tuition']);
        $year = AcademicYear::factory()->create();
        $sem = Semester::factory()->create(['academic_year_id' => $year->id]);

        $payload = [
            'student_profile_id' => $this->student->id,
            'fee_structure_id' => $fee->id,
            'academic_year_id' => $year->id,
            'semester_id' => $sem->id,
            'description' => 'Semester 1 Tuition',
            'amount' => $fee->amount,
        ];

        $response = $this->actingAs($this->finance)->postJson('/api/finance/invoices', $payload);
        $response->assertStatus(201);

        $this->assertDatabaseHas('student_accounts', [
            'student_profile_id' => $this->student->id,
            'total_billed' => 10000,
            'total_paid' => 0,
            'balance' => 10000,
        ]);

        // Test idempotency (duplicate bill)
        $response2 = $this->actingAs($this->finance)->postJson('/api/finance/invoices', $payload);
        $response2->assertStatus(500); // Because we throw an exception in the service
    }

    public function test_payment_updates_ledger_and_allocates()
    {
        $fee = FeeStructure::create(['name' => 'Tuition', 'amount' => 10000, 'type' => 'tuition']);
        $year = AcademicYear::factory()->create();
        $sem = Semester::factory()->create(['academic_year_id' => $year->id]);

        // Bill student
        $invoice = $this->actingAs($this->finance)->postJson('/api/finance/invoices', [
            'student_profile_id' => $this->student->id,
            'fee_structure_id' => $fee->id,
            'academic_year_id' => $year->id,
            'semester_id' => $sem->id,
            'description' => 'Tuition',
            'amount' => 10000,
        ])->json('data');

        // Pay student
        $response = $this->actingAs($this->finance)->postJson('/api/finance/payments', [
            'student_profile_id' => $this->student->id,
            'invoice_id' => $invoice['id'],
            'amount' => 5000,
            'payment_method' => 'm-pesa',
            'reference_number' => 'MPESA123',
            'payment_date' => now()->toDateString()
        ]);
        
        $response->assertStatus(201);

        $this->assertDatabaseHas('student_accounts', [
            'student_profile_id' => $this->student->id,
            'total_paid' => 5000,
            'balance' => 5000,
        ]);

        $this->assertDatabaseHas('invoices', [
            'id' => $invoice['id'],
            'amount_paid' => 5000,
            'status' => 'partial'
        ]);

        // Duplicate payment reference test
        $response2 = $this->actingAs($this->finance)->postJson('/api/finance/payments', [
            'student_profile_id' => $this->student->id,
            'invoice_id' => $invoice['id'],
            'amount' => 5000,
            'payment_method' => 'm-pesa',
            'reference_number' => 'MPESA123', // duplicate
            'payment_date' => now()->toDateString()
        ]);
        $response2->assertStatus(422); // Assuming Laravel validates unique:payments, wait, in PaymentController I have 'reference_number' => 'required|string|unique:payments' so it should be 422
    }

    public function test_student_can_view_own_ledger()
    {
        $response = $this->actingAs($this->studentUser)->getJson("/api/finance/student-account/{$this->student->id}");
        $response->assertStatus(200);
        $response->assertJsonStructure(['account', 'invoices', 'payments']);
    }

    public function test_student_cannot_view_other_ledger()
    {
        $otherStudent = StudentProfile::factory()->create();
        $response = $this->actingAs($this->studentUser)->getJson("/api/finance/student-account/{$otherStudent->id}");
        $response->assertStatus(403);
    }
}
