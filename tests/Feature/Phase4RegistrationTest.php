<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Models\User;
use App\Models\Role;
use App\Models\Permission;
use App\Models\StudentProfile;
use App\Models\TeacherProfile;
use App\Models\Department;
use App\Models\Program;
use App\Models\Unit;
use App\Models\AcademicYear;
use App\Models\Semester;
use App\Models\ClassGroup;
use App\Models\UnitRegistration;

class Phase4RegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissionsAndRoles();
    }

    private function seedPermissionsAndRoles()
    {
        $perms = ['classes.manage', 'classes.view', 'teacher_assignments.manage', 'registrations.manage', 'registrations.register_own'];
        foreach ($perms as $p) {
            Permission::firstOrCreate(['slug' => $p, 'name' => $p, 'group' => 'test']);
        }
        $adminRole = Role::firstOrCreate(['slug' => 'admin', 'name' => 'Admin']);
        $adminRole->permissions()->sync(Permission::pluck('id'));
        
        $studentRole = Role::firstOrCreate(['slug' => 'student', 'name' => 'Student']);
        $studentRole->permissions()->sync(Permission::whereIn('slug', ['classes.view', 'registrations.register_own'])->pluck('id'));
    }

    private function createAdmin()
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('slug', 'admin')->first());
        return $user;
    }

    private function createStudentUser()
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('slug', 'student')->first());
        return $user;
    }

    public function test_admin_can_create_class()
    {
        $admin = $this->createAdmin();
        $dept = Department::factory()->create();
        $program = Program::factory()->create(['department_id' => $dept->id]);
        $year = AcademicYear::factory()->create();
        $sem = Semester::factory()->create(['academic_year_id' => $year->id]);

        $response = $this->actingAs($admin)->postJson('/api/classes', [
            'name' => 'BSc Y1S1',
            'academic_year_id' => $year->id,
            'semester_id' => $sem->id,
            'program_id' => $program->id,
            'capacity' => 30,
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('classes', ['name' => 'BSc Y1S1']);
    }

    public function test_capacity_is_enforced()
    {
        $admin = $this->createAdmin();
        $dept = Department::factory()->create();
        $program = Program::factory()->create(['department_id' => $dept->id]);
        $class = ClassGroup::create([
            'name' => 'Small Class',
            'academic_year_id' => AcademicYear::factory()->create()->id,
            'semester_id' => Semester::factory()->create()->id,
            'program_id' => $program->id,
            'capacity' => 1,
        ]);

        $student1 = StudentProfile::factory()->create(['program_id' => $program->id]);
        $student2 = StudentProfile::factory()->create(['program_id' => $program->id]);

        $res1 = $this->actingAs($admin)->postJson("/api/classes/{$class->id}/add-student", [
            'student_profile_id' => $student1->id
        ]);
        $res1->assertStatus(200);

        $res2 = $this->actingAs($admin)->postJson("/api/classes/{$class->id}/add-student", [
            'student_profile_id' => $student2->id
        ]);
        $res2->assertStatus(422); // Capacity exceeded
    }

    public function test_student_registers_own_units()
    {
        $studentUser = $this->createStudentUser();
        $dept = Department::factory()->create();
        $program = Program::factory()->create(['department_id' => $dept->id]);
        $studentProfile = StudentProfile::factory()->create(['user_id' => $studentUser->id, 'program_id' => $program->id]);
        
        $year = AcademicYear::factory()->create();
        $sem = Semester::factory()->create(['academic_year_id' => $year->id]);
        $unit = Unit::factory()->create(['department_id' => $dept->id]);

        $response = $this->actingAs($studentUser)->postJson('/api/unit-registrations', [
            'student_profile_id' => $studentProfile->id,
            'academic_year_id' => $year->id,
            'semester_id' => $sem->id,
            'unit_ids' => [$unit->id]
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('unit_registrations', ['student_profile_id' => $studentProfile->id]);
        $this->assertDatabaseHas('unit_registration_items', ['unit_id' => $unit->id]);
    }

    public function test_student_cannot_register_others()
    {
        $studentUser1 = $this->createStudentUser();
        $studentUser2 = $this->createStudentUser();
        
        $dept = Department::factory()->create();
        $program = Program::factory()->create(['department_id' => $dept->id]);
        
        $studentProfile1 = StudentProfile::factory()->create(['user_id' => $studentUser1->id, 'program_id' => $program->id]);
        $studentProfile2 = StudentProfile::factory()->create(['user_id' => $studentUser2->id, 'program_id' => $program->id]);
        
        $year = AcademicYear::factory()->create();
        $sem = Semester::factory()->create(['academic_year_id' => $year->id]);
        $unit = Unit::factory()->create(['department_id' => $dept->id]);

        // Student 1 tries to register Student 2
        $response = $this->actingAs($studentUser1)->postJson('/api/unit-registrations', [
            'student_profile_id' => $studentProfile2->id,
            'academic_year_id' => $year->id,
            'semester_id' => $sem->id,
            'unit_ids' => [$unit->id]
        ]);

        $response->assertStatus(403);
    }

    public function test_prerequisites_enforced()
    {
        $studentUser = $this->createStudentUser();
        $dept = Department::factory()->create();
        $program = Program::factory()->create(['department_id' => $dept->id]);
        $studentProfile = StudentProfile::factory()->create(['user_id' => $studentUser->id, 'program_id' => $program->id]);
        
        $year = AcademicYear::factory()->create();
        $sem = Semester::factory()->create(['academic_year_id' => $year->id]);
        
        $unit1 = Unit::factory()->create(['department_id' => $dept->id]);
        $unit2 = Unit::factory()->create(['department_id' => $dept->id]);
        
        // Unit 2 requires Unit 1
        $unit2->prerequisites()->attach($unit1->id);

        $response = $this->actingAs($studentUser)->postJson('/api/unit-registrations', [
            'student_profile_id' => $studentProfile->id,
            'academic_year_id' => $year->id,
            'semester_id' => $sem->id,
            'unit_ids' => [$unit2->id] // registering for unit 2 without unit 1
        ]);

        $response->assertStatus(422);
    }

    public function test_student_cannot_view_others_registration()
    {
        $studentUser1 = $this->createStudentUser();
        $studentUser2 = $this->createStudentUser();
        
        $dept = Department::factory()->create();
        $program = Program::factory()->create(['department_id' => $dept->id]);
        
        $studentProfile2 = StudentProfile::factory()->create(['user_id' => $studentUser2->id, 'program_id' => $program->id]);
        
        $reg = UnitRegistration::create([
            'student_profile_id' => $studentProfile2->id,
            'academic_year_id' => AcademicYear::factory()->create()->id,
            'semester_id' => Semester::factory()->create()->id,
            'status' => 'draft',
        ]);

        $response = $this->actingAs($studentUser1)->getJson("/api/unit-registrations/{$reg->id}");
        $response->assertStatus(403);
    }

    public function test_student_cannot_submit_others_registration()
    {
        $studentUser1 = $this->createStudentUser();
        $studentUser2 = $this->createStudentUser();
        
        $dept = Department::factory()->create();
        $program = Program::factory()->create(['department_id' => $dept->id]);
        
        $studentProfile2 = StudentProfile::factory()->create(['user_id' => $studentUser2->id, 'program_id' => $program->id]);
        
        $reg = UnitRegistration::create([
            'student_profile_id' => $studentProfile2->id,
            'academic_year_id' => AcademicYear::factory()->create()->id,
            'semester_id' => Semester::factory()->create()->id,
            'status' => 'draft',
        ]);

        $response = $this->actingAs($studentUser1)->postJson("/api/unit-registrations/{$reg->id}/submit");
        $response->assertStatus(403);
    }

    public function test_student_cannot_approve_reject_registration()
    {
        $studentUser = $this->createStudentUser();
        $dept = Department::factory()->create();
        $program = Program::factory()->create(['department_id' => $dept->id]);
        $studentProfile = StudentProfile::factory()->create(['user_id' => $studentUser->id, 'program_id' => $program->id]);
        
        $reg = UnitRegistration::create([
            'student_profile_id' => $studentProfile->id,
            'academic_year_id' => AcademicYear::factory()->create()->id,
            'semester_id' => Semester::factory()->create()->id,
            'status' => 'submitted',
        ]);

        $responseApprove = $this->actingAs($studentUser)->postJson("/api/unit-registrations/{$reg->id}/approve");
        $responseApprove->assertStatus(403);

        $responseReject = $this->actingAs($studentUser)->postJson("/api/unit-registrations/{$reg->id}/reject", ['remarks' => 'no']);
        $responseReject->assertStatus(403);
    }

    public function test_unauthorized_user_cannot_create_class()
    {
        $studentUser = $this->createStudentUser(); // student has no classes.manage perm
        
        $response = $this->actingAs($studentUser)->postJson('/api/classes', [
            'name' => 'BSc Y1S1',
            'academic_year_id' => AcademicYear::factory()->create()->id,
            'semester_id' => Semester::factory()->create()->id,
            'program_id' => Program::factory()->create(['department_id' => Department::factory()->create()->id])->id,
            'capacity' => 30,
        ]);

        $response->assertStatus(403);
    }
}