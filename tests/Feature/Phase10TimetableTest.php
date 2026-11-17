<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Models\User;
use App\Models\Role;
use App\Models\Room;
use App\Models\TeacherAssignment;
use App\Models\TimetableEntry;

class Phase10TimetableTest extends TestCase
{
    use RefreshDatabase;

    protected $adminUser;
    protected $room;
    protected $assignment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RoleSeeder::class);
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $this->seed(\Database\Seeders\Phase10TimetableSeeder::class);

        $this->adminUser = User::factory()->create();
        $this->adminUser->roles()->attach(Role::where('slug', 'admin')->first());

        $this->room = Room::create(['name' => 'Room 101', 'capacity' => 30, 'type' => 'lecture', 'is_active' => true]);
        
        // Ensure academic structures exist to build teacher assignment
        $year = \App\Models\AcademicYear::factory()->create();
        $semester = \App\Models\Semester::factory()->create(['academic_year_id' => $year->id]);
        $dept = \App\Models\Department::factory()->create();
        $teacher = \App\Models\TeacherProfile::factory()->create();
        $unit = \App\Models\Unit::factory()->create(['department_id' => $dept->id]);
        $program = \App\Models\Program::factory()->create(['department_id' => $dept->id]);
        $classGroup = \App\Models\ClassGroup::factory()->create([
            'program_id' => $program->id,
            'academic_year_id' => $year->id,
            'semester_id' => $semester->id
        ]);

        $this->assignment = TeacherAssignment::create([
            'teacher_profile_id' => $teacher->id,
            'unit_id' => $unit->id,
            'class_group_id' => $classGroup->id,
            'academic_year_id' => $year->id,
            'semester_id' => $semester->id,
            'status' => 'active'
        ]);
    }

    public function test_can_create_room()
    {
        $response = $this->actingAs($this->adminUser)->postJson('/api/timetable/rooms', [
            'name' => 'Lab 1',
            'capacity' => 20,
            'type' => 'laboratory',
            'is_active' => true
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('rooms', ['name' => 'Lab 1']);
    }

    public function test_can_create_valid_timetable_entry()
    {
        $response = $this->actingAs($this->adminUser)->postJson('/api/timetable/entries', [
            'teacher_assignment_id' => $this->assignment->id,
            'room_id' => $this->room->id,
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '10:00',
            'type' => 'lecture'
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('timetable_entries', ['room_id' => $this->room->id]);
    }

    public function test_prevents_room_conflict()
    {
        TimetableEntry::create([
            'teacher_assignment_id' => $this->assignment->id,
            'room_id' => $this->room->id,
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '10:00',
            'type' => 'lecture'
        ]);

        // Same room, overlapping time
        $response = $this->actingAs($this->adminUser)->postJson('/api/timetable/entries', [
            'teacher_assignment_id' => $this->assignment->id,
            'room_id' => $this->room->id,
            'day_of_week' => 1,
            'start_time' => '09:00', // overlaps
            'end_time' => '11:00',
            'type' => 'lecture'
        ]);

        $response->assertStatus(422);
    }

    public function test_allows_boundary_entries()
    {
        TimetableEntry::create([
            'teacher_assignment_id' => $this->assignment->id,
            'room_id' => $this->room->id,
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '10:00',
            'type' => 'lecture'
        ]);

        // Creates a new assignment to avoid teacher/class conflict for the boundary test
        $teacher2 = \App\Models\TeacherProfile::factory()->create();
        $classGroup2 = \App\Models\ClassGroup::factory()->create([
            'program_id' => $this->assignment->classGroup->program_id,
            'academic_year_id' => $this->assignment->academic_year_id,
            'semester_id' => $this->assignment->semester_id
        ]);
        
        $assignment2 = TeacherAssignment::create([
            'teacher_profile_id' => $teacher2->id,
            'unit_id' => $this->assignment->unit_id,
            'class_group_id' => $classGroup2->id,
            'academic_year_id' => $this->assignment->academic_year_id,
            'semester_id' => $this->assignment->semester_id,
            'status' => 'active'
        ]);

        // Same room, NO overlapping time (starts exactly when previous ends)
        $response = $this->actingAs($this->adminUser)->postJson('/api/timetable/entries', [
            'teacher_assignment_id' => $assignment2->id,
            'room_id' => $this->room->id,
            'day_of_week' => 1,
            'start_time' => '10:00',
            'end_time' => '12:00',
            'type' => 'lecture'
        ]);

        $response->assertStatus(201);
    }

    public function test_student_can_view_own_timetable()
    {
        $studentUser = User::factory()->create();
        $studentUser->roles()->attach(Role::where('slug', 'student')->first());
        
        $studentProfile = \App\Models\StudentProfile::factory()->create(['user_id' => $studentUser->id]);

        \Illuminate\Support\Facades\DB::table('class_student')->insert([
            'class_group_id' => $this->assignment->class_group_id,
            'student_profile_id' => $studentProfile->id,
            'status' => 'active'
        ]);

        TimetableEntry::create([
            'teacher_assignment_id' => $this->assignment->id,
            'room_id' => $this->room->id,
            'day_of_week' => 2,
            'start_time' => '08:00',
            'end_time' => '10:00',
            'type' => 'lecture'
        ]);

        $response = $this->actingAs($studentUser)->getJson('/api/student/my-timetable');
        $response->assertStatus(200);
        $response->assertJsonCount(1, 'data');
    }
}
