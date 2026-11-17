<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Models\User;
use App\Models\Role;
use App\Models\Department;
use App\Models\Program;
use App\Models\Unit;
use App\Models\AcademicYear;
use App\Models\Semester;
use App\Models\Intake;
use App\Models\StudentProfile;

class Phase2AcademicStructureTest extends TestCase
{
    use RefreshDatabase;

    protected User $superAdmin;
    protected User $admin;
    protected User $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RoleSeeder::class);
        $this->seed(\Database\Seeders\PermissionSeeder::class);

        $this->superAdmin = User::factory()->create();
        $this->superAdmin->assignRole('super_admin');

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');

        $this->student = User::factory()->create();
        $this->student->assignRole('student');
    }

    public function test_can_list_and_search_departments(): void
    {
        Department::create(['code' => 'CS', 'name' => 'Computer Science', 'is_active' => true]);
        Department::create(['code' => 'BUS', 'name' => 'Business Studies', 'is_active' => true]);

        $response = $this->actingAs($this->admin)->getJson('/api/departments?search=Computer');
        $response->assertStatus(200);
        $response->assertJsonFragment(['code' => 'CS']);
        $response->assertJsonMissing(['code' => 'BUS']);
    }

    public function test_can_create_and_update_department(): void
    {
        $createRes = $this->actingAs($this->admin)->postJson('/api/departments', [
            'code' => 'ENG',
            'name' => 'Engineering',
            'description' => 'School of Engineering',
            'is_active' => true,
        ]);
        $createRes->assertStatus(201);
        $deptId = $createRes->json('data.id');

        $updateRes = $this->actingAs($this->admin)->putJson("/api/departments/{$deptId}", [
            'code' => 'ENG-MECH',
            'name' => 'Mechanical Engineering',
            'description' => 'Updated desc',
            'is_active' => false,
        ]);
        $updateRes->assertStatus(200);
        $this->assertEquals('ENG-MECH', Department::find($deptId)->code);
    }

    public function test_cannot_delete_department_with_programs(): void
    {
        $dept = Department::create(['code' => 'IT', 'name' => 'Information Tech']);
        Program::create([
            'department_id' => $dept->id,
            'code' => 'DIT',
            'name' => 'Diploma in IT',
            'level' => 'Diploma',
            'duration_months' => 24,
        ]);

        $res = $this->actingAs($this->admin)->deleteJson("/api/departments/{$dept->id}");
        $res->assertStatus(422);
        $this->assertDatabaseHas('departments', ['id' => $dept->id]);
    }

    public function test_cannot_delete_department_with_units(): void
    {
        $dept = Department::create(['code' => 'SCI', 'name' => 'Science Department']);
        Unit::create([
            'department_id' => $dept->id,
            'code' => 'PHY101',
            'name' => 'Physics I',
            'credit_hours' => 3,
            'type' => 'Core',
        ]);

        $res = $this->actingAs($this->admin)->deleteJson("/api/departments/{$dept->id}");
        $res->assertStatus(422);
        $this->assertDatabaseHas('departments', ['id' => $dept->id]);
    }

    public function test_can_delete_isolated_department(): void
    {
        $dept = Department::create(['code' => 'ART', 'name' => 'Arts Department']);
        $res = $this->actingAs($this->admin)->deleteJson("/api/departments/{$dept->id}");
        $res->assertStatus(200);
        $this->assertSoftDeleted('departments', ['id' => $dept->id]);
    }

    public function test_can_create_program_and_filter_by_department(): void
    {
        $dept = Department::create(['code' => 'HOSP', 'name' => 'Hospitality']);
        $res = $this->actingAs($this->admin)->postJson('/api/programs', [
            'department_id' => $dept->id,
            'code' => 'DHCA',
            'name' => 'Diploma in Culinary Arts',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);
        $res->assertStatus(201);

        $filterRes = $this->actingAs($this->admin)->getJson("/api/programs?department_id={$dept->id}");
        $filterRes->assertStatus(200);
        $filterRes->assertJsonFragment(['code' => 'DHCA']);
    }

    public function test_cannot_delete_program_with_enrolled_students(): void
    {
        $dept = Department::create(['code' => 'MED', 'name' => 'Medicine']);
        $program = Program::create([
            'department_id' => $dept->id,
            'code' => 'NURS',
            'name' => 'Nursing',
            'level' => 'Diploma',
            'duration_months' => 36,
        ]);

        StudentProfile::create([
            'user_id' => $this->student->id,
            'admission_number' => 'STU/2026/999',
            'first_name' => 'John',
            'last_name' => 'Doe',
            'program_id' => $program->id,
            'status' => 'active',
        ]);

        $res = $this->actingAs($this->admin)->deleteJson("/api/programs/{$program->id}");
        $res->assertStatus(422);
        $this->assertDatabaseHas('programs', ['id' => $program->id]);
    }

    public function test_can_manage_units(): void
    {
        $dept = Department::create(['code' => 'MATH', 'name' => 'Mathematics']);

        $res = $this->actingAs($this->admin)->postJson('/api/units', [
            'department_id' => $dept->id,
            'code' => 'CALC1',
            'name' => 'Calculus I',
            'credit_hours' => 4,
            'type' => 'Core',
            'is_active' => true,
        ]);
        $res->assertStatus(201);
        $unitId = $res->json('data.id');

        $updateRes = $this->actingAs($this->admin)->putJson("/api/units/{$unitId}", [
            'department_id' => $dept->id,
            'code' => 'CALC101',
            'name' => 'Calculus I Updated',
            'credit_hours' => 4,
            'type' => 'Core',
            'is_active' => true,
        ]);
        $updateRes->assertStatus(200);
        $this->assertEquals('CALC101', Unit::find($unitId)->code);
    }

    public function test_academic_calendar_date_validation(): void
    {
        // end_date must be after start_date
        $res = $this->actingAs($this->admin)->postJson('/api/academic-years', [
            'code' => '2026/2027',
            'name' => 'Academic Year 2026/2027',
            'start_date' => '2026-10-01',
            'end_date' => '2026-05-01', // Before start_date
            'is_active' => true,
        ]);
        $res->assertStatus(422);
        $res->assertJsonValidationErrors(['end_date']);
    }

    public function test_can_manage_academic_year_and_safeguards(): void
    {
        $yearRes = $this->actingAs($this->admin)->postJson('/api/academic-years', [
            'code' => '2026/2027',
            'name' => 'Academic Year 2026/2027',
            'start_date' => '2026-09-01',
            'end_date' => '2027-08-31',
            'is_current' => true,
            'is_active' => true,
        ]);
        $yearRes->assertStatus(201);
        $yearId = $yearRes->json('data.id');

        // Create semester under this year
        $semesterRes = $this->actingAs($this->admin)->postJson('/api/semesters', [
            'academic_year_id' => $yearId,
            'code' => 'SEM1-2026',
            'name' => 'Semester 1',
            'start_date' => '2026-09-01',
            'end_date' => '2026-12-20',
            'is_current' => true,
            'is_active' => true,
        ]);
        $semesterRes->assertStatus(201);
        $semesterId = $semesterRes->json('data.id');

        // Deleting year should fail because semester exists
        $delYearRes = $this->actingAs($this->admin)->deleteJson("/api/academic-years/{$yearId}");
        $delYearRes->assertStatus(422);

        // Deleting semester should succeed if isolated
        $delSemRes = $this->actingAs($this->admin)->deleteJson("/api/semesters/{$semesterId}");
        $delSemRes->assertStatus(200);

        // Now year deletion should succeed
        $delYearRes2 = $this->actingAs($this->admin)->deleteJson("/api/academic-years/{$yearId}");
        $delYearRes2->assertStatus(200);
    }

    public function test_unauthorized_student_cannot_manage_academic_structure(): void
    {
        $dept = Department::create(['code' => 'EXISTING', 'name' => 'Existing Dept']);

        $deptRes = $this->actingAs($this->student)->postJson('/api/departments', [
            'code' => 'ILLEGAL',
            'name' => 'Illegal Dept',
        ]);
        $deptRes->assertStatus(403);

        $progRes = $this->actingAs($this->student)->postJson('/api/programs', [
            'department_id' => $dept->id,
            'code' => 'ILLEGAL',
            'name' => 'Illegal Program',
            'level' => 'Diploma',
            'duration_months' => 24,
        ]);
        $progRes->assertStatus(403);

        $unitRes = $this->actingAs($this->student)->postJson('/api/units', [
            'department_id' => $dept->id,
            'code' => 'ILLEGAL',
            'name' => 'Illegal Unit',
            'credit_hours' => 3,
            'type' => 'Core',
        ]);
        $unitRes->assertStatus(403);

        $ayRes = $this->actingAs($this->student)->postJson('/api/academic-years', [
            'code' => '2026/2027',
            'name' => 'Illegal Year',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
        ]);
        $ayRes->assertStatus(403);
    }
}
