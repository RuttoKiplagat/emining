<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Models\User;
use App\Models\Role;
use App\Models\ExamPeriod;
use App\Models\ExamPaper;
use App\Models\AcademicYear;
use App\Models\Semester;
use App\Models\Unit;

class Phase6ExaminationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RoleSeeder::class);
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $this->seed(\Database\Seeders\Phase6PermissionsSeeder::class);
    }

    public function test_admin_can_create_exam_period()
    {
        $admin = User::factory()->create();
        $adminRole = Role::where('slug', 'admin')->first();
        $admin->roles()->attach($adminRole);

        $academicYear = AcademicYear::factory()->create();
        $semester = Semester::factory()->create(['academic_year_id' => $academicYear->id]);

        $response = $this->actingAs($admin)->postJson('/api/exam-periods', [
            'name' => 'Semester 1 Exams',
            'academic_year_id' => $academicYear->id,
            'semester_id' => $semester->id,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-15',
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('exam_periods', ['name' => 'Semester 1 Exams']);
    }
}
