<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Models\User;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\StudentAccount;

class Phase12ReportsTest extends TestCase
{
    use RefreshDatabase;

    protected $financeUser;
    protected $admissionsUser;
    protected $studentUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RoleSeeder::class);
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $this->seed(\Database\Seeders\Phase12ReportsSeeder::class);

        $this->financeUser = User::factory()->create();
        $this->financeUser->roles()->attach(Role::where('slug', 'finance_officer')->first());

        $this->admissionsUser = User::factory()->create();
        $this->admissionsUser->roles()->attach(Role::where('slug', 'admissions_officer')->first());

        $this->studentUser = User::factory()->create();
        $this->studentUser->roles()->attach(Role::where('slug', 'student')->first());
    }

    public function test_finance_officer_can_access_financial_reports()
    {
        $response = $this->actingAs($this->financeUser)->getJson('/api/reports/finance/defaulters');
        $response->assertStatus(200);
    }

    public function test_admissions_officer_cannot_access_financial_reports()
    {
        $response = $this->actingAs($this->admissionsUser)->getJson('/api/reports/finance/defaulters');
        $response->assertStatus(403);
    }

    public function test_admissions_officer_can_access_admissions_reports()
    {
        $response = $this->actingAs($this->admissionsUser)->getJson('/api/reports/admissions/funnel');
        $response->assertStatus(200);
    }

    public function test_finance_officer_cannot_access_admissions_reports()
    {
        $response = $this->actingAs($this->financeUser)->getJson('/api/reports/admissions/funnel');
        $response->assertStatus(403);
    }

    public function test_student_can_access_own_transcript()
    {
        $dept = \App\Models\Department::factory()->create();
        $program = \App\Models\Program::factory()->create(['department_id' => $dept->id]);
        
        $studentProfile = StudentProfile::factory()->create([
            'user_id' => $this->studentUser->id,
            'program_id' => $program->id
        ]);

        $response = $this->actingAs($this->studentUser)->getJson('/api/reports/academic/students/' . $studentProfile->id . '/transcript');
        $response->assertStatus(200);
    }

    public function test_student_cannot_access_other_student_transcript()
    {
        $dept = \App\Models\Department::factory()->create();
        $program = \App\Models\Program::factory()->create(['department_id' => $dept->id]);
        
        $otherStudentProfile = StudentProfile::factory()->create([
            'user_id' => User::factory()->create()->id,
            'program_id' => $program->id
        ]);

        $response = $this->actingAs($this->studentUser)->getJson('/api/reports/academic/students/' . $otherStudentProfile->id . '/transcript');
        $response->assertStatus(403);
    }

    public function test_defaulters_report_shows_correct_data()
    {
        $dept = \App\Models\Department::factory()->create();
        $program = \App\Models\Program::factory()->create(['department_id' => $dept->id]);
        
        $studentProfile = StudentProfile::factory()->create([
            'user_id' => $this->studentUser->id,
            'program_id' => $program->id
        ]);

        StudentAccount::create([
            'student_profile_id' => $studentProfile->id,
            'total_billed' => 1000,
            'total_paid' => 500,
            'balance' => 500,
            'currency' => 'KES'
        ]);

        $response = $this->actingAs($this->financeUser)->getJson('/api/reports/finance/defaulters');
        $response->assertStatus(200);
        $response->assertJsonCount(1, 'data');
        $this->assertEquals(500, $response->json('data.0.balance'));
    }

    public function test_funnel_aggregates_correctly()
    {
        $dept = \App\Models\Department::factory()->create();
        $program = \App\Models\Program::factory()->create(['department_id' => $dept->id]);
        $ay = \App\Models\AcademicYear::factory()->create();
        $intake = \App\Models\Intake::create([
            'name' => 'Jan 2026',
            'academic_year_id' => $ay->id,
            'start_date' => '2026-01-01',
            'end_date' => '2026-06-01',
            'is_active' => true
        ]);
        
        \App\Models\AdmissionApplication::create([
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john@test.com',
            'phone' => '1234',
            'dob' => '2000-01-01',
            'gender' => 'Male',
            'national_id' => '123',
            'program_id' => $program->id,
            'intake_id' => $intake->id,
            'status' => 'pending'
        ]);
        
        \App\Models\AdmissionApplication::create([
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'email' => 'jane@test.com',
            'phone' => '5678',
            'dob' => '2000-01-02',
            'gender' => 'Female',
            'national_id' => '124',
            'program_id' => $program->id,
            'intake_id' => $intake->id,
            'status' => 'approved'
        ]);

        $response = $this->actingAs($this->admissionsUser)->getJson('/api/reports/admissions/funnel');
        $response->assertStatus(200);
        
        $funnel = $response->json('data.funnel');
        $this->assertCount(2, $funnel);
        $this->assertEquals(2, $response->json('data.total'));
    }
}


