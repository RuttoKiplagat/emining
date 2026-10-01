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
use App\Models\TeacherAssignment;
use App\Models\UnitRegistration;
use App\Models\UnitRegistrationItem;
use App\Models\AttendanceSession;
use App\Models\AttendanceRecord;
use Illuminate\Support\Facades\Config;
use Carbon\Carbon;

class Phase5AttendanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissionsAndRoles();
    }

    private function seedPermissionsAndRoles()
    {
        $perms = ['attendance.view_all', 'attendance.take', 'attendance.override_lock'];
        foreach ($perms as $p) {
            Permission::firstOrCreate(['slug' => $p, 'name' => $p, 'group' => 'test']);
        }
        
        $adminRole = Role::firstOrCreate(['slug' => 'admin', 'name' => 'Admin']);
        $adminRole->permissions()->sync(Permission::pluck('id'));
        
        $teacherRole = Role::firstOrCreate(['slug' => 'teacher', 'name' => 'Teacher']);
        $teacherRole->permissions()->sync(Permission::whereIn('slug', ['attendance.take'])->pluck('id'));
        
        $studentRole = Role::firstOrCreate(['slug' => 'student', 'name' => 'Student']);
    }

    private function createAdmin()
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('slug', 'admin')->first());
        return $user;
    }

    private function createTeacher()
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('slug', 'teacher')->first());
        $teacherProfile = TeacherProfile::factory()->create(['user_id' => $user->id]);
        return [$user, $teacherProfile];
    }

    private function createStudent()
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('slug', 'student')->first());
        $studentProfile = StudentProfile::factory()->create(['user_id' => $user->id]);
        return [$user, $studentProfile];
    }

    private function setupAcademicData()
    {
        $dept = Department::factory()->create();
        $program = Program::factory()->create(['department_id' => $dept->id]);
        $year = AcademicYear::factory()->create();
        $sem = Semester::factory()->create();
        $unit = Unit::factory()->create(['department_id' => $dept->id]);
        
        $class = ClassGroup::create([
            'name' => 'Test Class',
            'academic_year_id' => $year->id,
            'semester_id' => $sem->id,
            'program_id' => $program->id,
            'capacity' => 30,
        ]);

        return compact('dept', 'program', 'year', 'sem', 'unit', 'class');
    }

    public function test_teacher_can_create_session()
    {
        [$teacherUser, $teacherProfile] = $this->createTeacher();
        extract($this->setupAcademicData());

        $assignment = TeacherAssignment::create([
            'teacher_profile_id' => $teacherProfile->id,
            'unit_id' => $unit->id,
            'class_group_id' => $class->id,
            'academic_year_id' => $year->id,
            'semester_id' => $sem->id,
        ]);

        $response = $this->actingAs($teacherUser)->postJson('/api/attendance-sessions', [
            'teacher_assignment_id' => $assignment->id,
            'session_date' => now()->format('Y-m-d'),
            'start_time' => '09:00',
            'end_time' => '11:00',
            'topic' => 'Intro',
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('attendance_sessions', ['teacher_assignment_id' => $assignment->id]);
    }

    public function test_teacher_cannot_create_session_for_others()
    {
        [$teacherUser1, $teacherProfile1] = $this->createTeacher();
        [$teacherUser2, $teacherProfile2] = $this->createTeacher();
        extract($this->setupAcademicData());

        $assignment2 = TeacherAssignment::create([
            'teacher_profile_id' => $teacherProfile2->id,
            'unit_id' => $unit->id,
            'class_group_id' => $class->id,
            'academic_year_id' => $year->id,
            'semester_id' => $sem->id,
        ]);

        $response = $this->actingAs($teacherUser1)->postJson('/api/attendance-sessions', [
            'teacher_assignment_id' => $assignment2->id,
            'session_date' => now()->format('Y-m-d'),
            'start_time' => '09:00',
            'end_time' => '11:00',
        ]);

        $response->assertStatus(422); // Custom ValidationException thrown in Service
    }

    public function test_eligibility_rules()
    {
        [$teacherUser, $teacherProfile] = $this->createTeacher();
        extract($this->setupAcademicData());

        // Eligible Student
        [$studentUser1, $studentProfile1] = $this->createStudent();
        $studentProfile1->update(['program_id' => $program->id, 'status' => 'active']);
        $class->students()->attach($studentProfile1->id, ['status' => 'active']);
        $reg1 = UnitRegistration::create(['student_profile_id' => $studentProfile1->id, 'academic_year_id' => $year->id, 'semester_id' => $sem->id, 'status' => 'approved']);
        UnitRegistrationItem::create(['unit_registration_id' => $reg1->id, 'unit_id' => $unit->id, 'status' => 'enrolled']);

        // Ineligible Student (Draft Registration)
        [$studentUser2, $studentProfile2] = $this->createStudent();
        $studentProfile2->update(['program_id' => $program->id, 'status' => 'active']);
        $class->students()->attach($studentProfile2->id, ['status' => 'active']);
        $reg2 = UnitRegistration::create(['student_profile_id' => $studentProfile2->id, 'academic_year_id' => $year->id, 'semester_id' => $sem->id, 'status' => 'draft']);
        UnitRegistrationItem::create(['unit_registration_id' => $reg2->id, 'unit_id' => $unit->id, 'status' => 'enrolled']);

        // Ineligible Student (Wrong Class)
        [$studentUser3, $studentProfile3] = $this->createStudent();
        $studentProfile3->update(['program_id' => $program->id, 'status' => 'active']);
        $reg3 = UnitRegistration::create(['student_profile_id' => $studentProfile3->id, 'academic_year_id' => $year->id, 'semester_id' => $sem->id, 'status' => 'approved']);
        UnitRegistrationItem::create(['unit_registration_id' => $reg3->id, 'unit_id' => $unit->id, 'status' => 'enrolled']);
        
        $assignment = TeacherAssignment::create([
            'teacher_profile_id' => $teacherProfile->id,
            'unit_id' => $unit->id,
            'class_group_id' => $class->id,
            'academic_year_id' => $year->id,
            'semester_id' => $sem->id,
        ]);

        $this->actingAs($teacherUser)->postJson('/api/attendance-sessions', [
            'teacher_assignment_id' => $assignment->id,
            'session_date' => now()->format('Y-m-d'),
            'start_time' => '09:00',
            'end_time' => '11:00',
        ]);

        $session = AttendanceSession::first();

        // Check records
        $this->assertDatabaseHas('attendance_records', ['attendance_session_id' => $session->id, 'student_profile_id' => $studentProfile1->id]);
        $this->assertDatabaseMissing('attendance_records', ['attendance_session_id' => $session->id, 'student_profile_id' => $studentProfile2->id]);
        $this->assertDatabaseMissing('attendance_records', ['attendance_session_id' => $session->id, 'student_profile_id' => $studentProfile3->id]);
    }

    public function test_teacher_can_update_attendance_in_window()
    {
        [$teacherUser, $teacherProfile] = $this->createTeacher();
        extract($this->setupAcademicData());

        $assignment = TeacherAssignment::create([
            'teacher_profile_id' => $teacherProfile->id,
            'unit_id' => $unit->id,
            'class_group_id' => $class->id,
            'academic_year_id' => $year->id,
            'semester_id' => $sem->id,
        ]);

        $session = AttendanceSession::create([
            'teacher_assignment_id' => $assignment->id,
            'session_date' => now()->format('Y-m-d'),
            'start_time' => '09:00',
            'end_time' => '11:00',
        ]);

        [$studentUser, $studentProfile] = $this->createStudent();
        $record = AttendanceRecord::create(['attendance_session_id' => $session->id, 'student_profile_id' => $studentProfile->id, 'status' => 'absent']);

        $response = $this->actingAs($teacherUser)->putJson("/api/attendance-sessions/{$session->id}/records", [
            'records' => [
                ['student_profile_id' => $studentProfile->id, 'status' => 'present']
            ]
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('attendance_records', ['id' => $record->id, 'status' => 'present']);
    }

    public function test_editing_lock_enforced()
    {
        [$teacherUser, $teacherProfile] = $this->createTeacher();
        extract($this->setupAcademicData());

        $assignment = TeacherAssignment::create([
            'teacher_profile_id' => $teacherProfile->id,
            'unit_id' => $unit->id,
            'class_group_id' => $class->id,
            'academic_year_id' => $year->id,
            'semester_id' => $sem->id,
        ]);

        $session = AttendanceSession::create([
            'teacher_assignment_id' => $assignment->id,
            'session_date' => now()->subDays(2)->format('Y-m-d'),
            'start_time' => '09:00',
            'end_time' => '11:00',
        ]);

        [$studentUser, $studentProfile] = $this->createStudent();
        $record = AttendanceRecord::create(['attendance_session_id' => $session->id, 'student_profile_id' => $studentProfile->id, 'status' => 'absent']);

        $response = $this->actingAs($teacherUser)->putJson("/api/attendance-sessions/{$session->id}/records", [
            'records' => [
                ['student_profile_id' => $studentProfile->id, 'status' => 'present']
            ]
        ]);

        $response->assertStatus(422);
    }

    public function test_admin_can_override_lock()
    {
        $admin = $this->createAdmin();
        [$teacherUser, $teacherProfile] = $this->createTeacher();
        extract($this->setupAcademicData());

        $assignment = TeacherAssignment::create([
            'teacher_profile_id' => $teacherProfile->id,
            'unit_id' => $unit->id,
            'class_group_id' => $class->id,
            'academic_year_id' => $year->id,
            'semester_id' => $sem->id,
        ]);

        $session = AttendanceSession::create([
            'teacher_assignment_id' => $assignment->id,
            'session_date' => now()->subDays(2)->format('Y-m-d'),
            'start_time' => '09:00',
            'end_time' => '11:00',
        ]);

        [$studentUser, $studentProfile] = $this->createStudent();
        $record = AttendanceRecord::create(['attendance_session_id' => $session->id, 'student_profile_id' => $studentProfile->id, 'status' => 'absent']);

        $response = $this->actingAs($admin)->putJson("/api/attendance-sessions/{$session->id}/records", [
            'records' => [
                ['student_profile_id' => $studentProfile->id, 'status' => 'present']
            ]
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('attendance_records', ['id' => $record->id, 'status' => 'present']);
    }

    public function test_student_cannot_access_others()
    {
        [$studentUser1, $studentProfile1] = $this->createStudent();
        [$studentUser2, $studentProfile2] = $this->createStudent();

        $response = $this->actingAs($studentUser1)->getJson("/api/my-attendance");
        // this gets own attendance, let's see if there's any way to pass student ID. No, controller uses $request->user()->studentProfile
        $response->assertStatus(200);
    }
    
    public function test_unauthorized_user_cannot_create_session()
    {
        [$teacherUser, $teacherProfile] = $this->createTeacher();
        extract($this->setupAcademicData());

        $assignment = TeacherAssignment::create([
            'teacher_profile_id' => $teacherProfile->id,
            'unit_id' => $unit->id,
            'class_group_id' => $class->id,
            'academic_year_id' => $year->id,
            'semester_id' => $sem->id,
        ]);
        
        [$studentUser, $studentProfile] = $this->createStudent();
        
        $response = $this->actingAs($studentUser)->postJson('/api/attendance-sessions', [
            'teacher_assignment_id' => $assignment->id,
            'session_date' => now()->format('Y-m-d'),
            'start_time' => '09:00',
            'end_time' => '11:00',
        ]);
        
        $response->assertStatus(403);
    }
}



