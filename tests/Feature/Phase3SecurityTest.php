<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithFaker;
use Tests\TestCase;
use App\Models\User;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\TeacherProfile;
use App\Models\Program;
use App\Models\Intake;
use App\Models\Department;
use App\Enums\StudentStatus;
use App\Enums\TeacherStatus;
use Illuminate\Support\Str;

class Phase3SecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        
        // Ensure roles exist
        Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true]);
        Role::firstOrCreate(['slug' => 'student'], ['name' => 'Student', 'is_system' => true]);
        Role::firstOrCreate(['slug' => 'teacher'], ['name' => 'Teacher', 'is_system' => true]);

        // Create Permissions used in policy
        \App\Models\Permission::firstOrCreate(['slug' => 'students.view_all'], ['name' => 'View all students', 'group' => 'students']);
        \App\Models\Permission::firstOrCreate(['slug' => 'students.view_own'], ['name' => 'View own student', 'group' => 'students']);
        \App\Models\Permission::firstOrCreate(['slug' => 'students.update'], ['name' => 'Update student', 'group' => 'students']);
        \App\Models\Permission::firstOrCreate(['slug' => 'students.update_own_profile'], ['name' => 'Update own student', 'group' => 'students']);
        
        \App\Models\Permission::firstOrCreate(['slug' => 'teachers.view_all'], ['name' => 'View all teachers', 'group' => 'teachers']);
        \App\Models\Permission::firstOrCreate(['slug' => 'teachers.view_own'], ['name' => 'View own teacher', 'group' => 'teachers']);
        \App\Models\Permission::firstOrCreate(['slug' => 'teachers.manage'], ['name' => 'Manage teachers', 'group' => 'teachers']);
        \App\Models\Permission::firstOrCreate(['slug' => 'teachers.update_own_profile'], ['name' => 'Update own teacher', 'group' => 'teachers']);

        // Attach permissions to roles
        $adminRole = Role::where('slug', 'super_admin')->first();
        $adminRole->permissions()->sync(\App\Models\Permission::pluck('id'));

        $studentRole = Role::where('slug', 'student')->first();
        $studentRole->permissions()->sync(\App\Models\Permission::whereIn('slug', ['students.view_own', 'students.update_own_profile'])->pluck('id'));

        $teacherRole = Role::where('slug', 'teacher')->first();
        $teacherRole->permissions()->sync(\App\Models\Permission::whereIn('slug', ['teachers.view_own', 'teachers.update_own_profile'])->pluck('id'));

        \Illuminate\Support\Facades\Cache::flush();
    }

    private function createAdmin()
    {
        $user = User::factory()->create(['username' => 'admin_' . Str::random(5)]);
        $user->roles()->attach(Role::where('slug', 'super_admin')->first()->id);
        return $user;
    }

    private function createStudent()
    {
        $user = User::factory()->create(['username' => 'student_' . Str::random(5)]);
        $user->roles()->attach(Role::where('slug', 'student')->first()->id);
        
        $dept = Department::factory()->create(['code' => 'DEPT_' . Str::random(3), 'name' => 'Dept ' . Str::random(3)]);
        $program = Program::factory()->create(['department_id' => $dept->id, 'code' => 'PROG_' . Str::random(3), 'name' => 'Prog ' . Str::random(3)]);
        $academicYear = \App\Models\AcademicYear::factory()->create(['code' => 'YR_' . Str::random(3), 'name' => 'Year ' . Str::random(3), 'start_date' => now(), 'end_date' => now()->addMonths(12)]);
        $intake = Intake::factory()->create(['academic_year_id' => $academicYear->id, 'name' => 'Intake ' . Str::random(3), 'start_date' => now(), 'end_date' => now()->addMonths(6)]);

        $profile = clone StudentProfile::create([
            'user_id' => $user->id,
            'admission_number' => 'EMI/2026/TEST' . rand(100, 999),
            'first_name' => 'Test',
            'last_name' => 'Student',
            'program_id' => $program->id,
            'intake_id' => $intake->id,
            'status' => StudentStatus::ACTIVE
        ]);
        
        return ['user' => $user, 'profile' => $profile];
    }

    private function createTeacher()
    {
        $user = User::factory()->create(['username' => 'teacher_' . Str::random(5)]);
        $user->roles()->attach(Role::where('slug', 'teacher')->first()->id);

        $profile = clone TeacherProfile::create([
            'user_id' => $user->id,
            'employee_number' => 'EMP' . rand(100, 999),
            'first_name' => 'Test',
            'last_name' => 'Teacher',
            'status' => TeacherStatus::ACTIVE
        ]);
        
        return ['user' => $user, 'profile' => $profile];
    }

    /** STUDENT TESTS **/

    public function test_admin_can_update_administrative_fields()
    {
        $admin = $this->createAdmin();
        $student = $this->createStudent();
        
        $response = $this->actingAs($admin, 'sanctum')->putJson("/api/students/{$student['profile']->id}", [
            'status' => 'graduated'
        ]);

        $response->assertStatus(200);
        $this->assertEquals('graduated', $student['profile']->fresh()->status->value);
    }

    public function test_student_can_update_personal_fields()
    {
        $student = $this->createStudent();
        
        $response = $this->actingAs($student['user'], 'sanctum')->putJson("/api/students/{$student['profile']->id}", [
            'first_name' => 'UpdatedName'
        ]);

        $response->assertStatus(200);
        $this->assertEquals('UpdatedName', $student['profile']->fresh()->first_name);
    }

    public function test_student_cannot_change_program_id()
    {
        $student = $this->createStudent();
        $dept = Department::factory()->create(['code' => 'D_' . Str::random(3), 'name' => 'D ' . Str::random(3)]);
        $newProgram = Program::factory()->create(['department_id' => $dept->id, 'code' => 'P_' . Str::random(3), 'name' => 'P ' . Str::random(3)]);
        
        $response = $this->actingAs($student['user'], 'sanctum')->putJson("/api/students/{$student['profile']->id}", [
            'program_id' => $newProgram->id,
            'first_name' => 'ValidChange' // Include a valid field
        ]);

        // Status should be 200 (ValidChange accepted), but program_id should be ignored
        $response->assertStatus(200);
        $this->assertNotEquals($newProgram->id, $student['profile']->fresh()->program_id);
    }

    public function test_student_cannot_change_status()
    {
        $student = $this->createStudent();
        
        $response = $this->actingAs($student['user'], 'sanctum')->putJson("/api/students/{$student['profile']->id}", [
            'status' => 'graduated',
            'first_name' => 'ValidChange'
        ]);

        $response->assertStatus(200);
        $this->assertEquals(StudentStatus::ACTIVE, $student['profile']->fresh()->status);
    }

    public function test_student_cannot_modify_another_student()
    {
        $student1 = $this->createStudent();
        $student2 = $this->createStudent();
        
        $response = $this->actingAs($student1['user'], 'sanctum')->putJson("/api/students/{$student2['profile']->id}", [
            'first_name' => 'HackedName'
        ]);

        $response->assertStatus(403);
    }

    public function test_unauthorized_user_receives_403()
    {
        $unauth = User::factory()->create(['username' => 'unauth_' . Str::random(5)]); // No roles/permissions
        $student = $this->createStudent();
        
        $response = $this->actingAs($unauth, 'sanctum')->getJson("/api/students/{$student['profile']->id}");

        $response->assertStatus(403);
    }

    /** TEACHER TESTS **/

    public function test_teacher_cannot_change_employee_number()
    {
        $teacher = $this->createTeacher();
        
        // dd($teacher['user']->getAllPermissions()->pluck('slug')->toArray());

        $response = $this->actingAs($teacher['user'], 'sanctum')->putJson("/api/teachers/{$teacher['profile']->id}", [
            'employee_number' => 'HACKED999',
            'first_name' => 'ValidChange'
        ]);

        $response->assertStatus(200);
        $this->assertNotEquals('HACKED999', $teacher['profile']->fresh()->employee_number);
    }

    public function test_teacher_cannot_manipulate_department_membership()
    {
        $teacher = $this->createTeacher();
        $dept = Department::factory()->create(['code' => 'DEPT_' . Str::random(3), 'name' => 'Dept ' . Str::random(3)]);
        
        $response = $this->actingAs($teacher['user'], 'sanctum')->putJson("/api/teachers/{$teacher['profile']->id}", [
            'department_ids' => [$dept->id],
            'first_name' => 'ValidChange'
        ]);

        $response->assertStatus(200);
        $this->assertEmpty($teacher['profile']->fresh()->departments);
    }

    public function test_teacher_cannot_modify_another_teacher()
    {
        $teacher1 = $this->createTeacher();
        $teacher2 = $this->createTeacher();
        
        $response = $this->actingAs($teacher1['user'], 'sanctum')->putJson("/api/teachers/{$teacher2['profile']->id}", [
            'first_name' => 'HackedName'
        ]);

        $response->assertStatus(403);
    }
}
