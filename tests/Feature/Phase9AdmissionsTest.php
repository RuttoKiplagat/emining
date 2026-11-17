<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Models\User;
use App\Models\Role;
use App\Models\Program;
use App\Models\Intake;
use App\Models\AcademicYear;
use App\Models\AdmissionApplication;

class Phase9AdmissionsTest extends TestCase
{
    use RefreshDatabase;

    protected $admissionsOfficer;
    protected $program;
    protected $intake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RoleSeeder::class);
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $this->seed(\Database\Seeders\Phase9AdmissionsSeeder::class);

        $this->admissionsOfficer = User::factory()->create();
        $this->admissionsOfficer->roles()->attach(Role::where('slug', 'admissions_officer')->first());

        $this->program = Program::factory()->create(['name' => 'Software Eng', 'code' => 'SE101']);
        $year = AcademicYear::factory()->create(['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
        $this->intake = Intake::factory()->create(['academic_year_id' => $year->id, 'name' => 'Jan 2026', 'start_date' => '2026-01-01', 'end_date' => '2026-04-30']);
    }

    public function test_public_can_submit_application()
    {
        $payload = [
            'first_name' => 'John',
            'last_name' => 'Doe',
            'phone' => '+123456789',
            'dob' => '2000-01-01',
            'gender' => 'Male',
            'program_id' => $this->program->id,
            'intake_id' => $this->intake->id,
            'email' => 'john.doe@example.com'
        ];

        $response = $this->postJson('/api/admissions/apply', $payload);
        $response->assertStatus(201);
        $this->assertDatabaseHas('admission_applications', ['email' => 'john.doe@example.com']);
    }

    public function test_duplicate_application_is_prevented()
    {
        AdmissionApplication::create([
            'first_name' => 'John',
            'last_name' => 'Doe',
            'phone' => '+123456789',
            'dob' => '2000-01-01',
            'gender' => 'Male',
            'program_id' => $this->program->id,
            'intake_id' => $this->intake->id,
            'email' => 'john.doe@example.com'
        ]);

        $payload = [
            'first_name' => 'John',
            'last_name' => 'Doe',
            'phone' => '+123456789',
            'dob' => '2000-01-01',
            'gender' => 'Male',
            'program_id' => $this->program->id,
            'intake_id' => $this->intake->id,
            'email' => 'john.doe@example.com'
        ];

        $response = $this->postJson('/api/admissions/apply', $payload);
        $response->assertStatus(500); // Handled by Exception in DB transaction
    }

    public function test_admissions_officer_can_approve_and_create_student()
    {
        $application = AdmissionApplication::create([
            'first_name' => 'Jane',
            'last_name' => 'Smith',
            'phone' => '+987654321',
            'dob' => '2001-02-02',
            'gender' => 'Female',
            'program_id' => $this->program->id,
            'intake_id' => $this->intake->id,
            'email' => 'jane.smith@example.com'
        ]);

        $response = $this->actingAs($this->admissionsOfficer)
             ->postJson("/api/admissions/applications/{$application->id}/review", [
                 'status' => 'approved',
                 'remarks' => 'Welcome aboard'
             ]);

        $response->assertStatus(200);
        
        $application->refresh();
        $this->assertEquals('approved', $application->status);
        $this->assertNotNull($application->created_student_id);

        $this->assertDatabaseHas('student_profiles', [
            'id' => $application->created_student_id,
            'first_name' => 'Jane',
            'last_name' => 'Smith',
        ]);

        $this->assertDatabaseHas('users', [
            'email' => 'jane.smith@example.com'
        ]);
    }
}
