<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Models\User;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\Unit;
use App\Models\Semester;
use App\Models\AcademicYear;
use App\Models\GradingScheme;
use App\Models\Assessment;
use App\Models\AssessmentScore;
use App\Models\ExamPeriod;
use App\Models\ExamPaper;
use App\Models\ExamMark;
use App\Models\TeacherProfile;
use App\Models\TeacherAssignment;
use App\Models\ClassGroup;
use App\Models\Program;
use App\Models\Intake;
use App\Models\Department;
use App\Models\StudentUnitResult;
use App\Models\StudentSemesterSummary;

class Phase7GradingTest extends TestCase
{
    use RefreshDatabase;

    protected $admin;
    protected $student;
    protected $studentUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RoleSeeder::class);
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $this->seed(\Database\Seeders\Phase7PermissionsSeeder::class);

        $this->admin = User::factory()->create();
        $adminRole = Role::where('slug', 'admin')->first();
        $this->admin->roles()->attach($adminRole);

        $this->studentUser = User::factory()->create();
        $studentRole = Role::where('slug', 'student')->first();
        $this->studentUser->roles()->attach($studentRole);

        $this->student = StudentProfile::factory()->create([
            'user_id' => $this->studentUser->id
        ]);
    }

    private function setupAcademicData() {
        $year = AcademicYear::factory()->create();
        $sem = Semester::factory()->create(['academic_year_id' => $year->id, 'start_date' => now(), 'end_date' => now()->addMonths(3)]);
        $dept = Department::factory()->create();
        $program = Program::factory()->create(['department_id' => $dept->id]);
        $intake = Intake::factory()->create(['academic_year_id' => $year->id, 'name' => 'Test Intake', 'start_date' => now(), 'end_date' => now()->addMonths(12)]);
        
        $classGroup = ClassGroup::create([
            'name' => 'Test Class',
            'program_id' => $program->id,
            'academic_year_id' => $year->id,
            'semester_id' => $sem->id,
            'intake_id' => $intake->id,
        ]);

        return [$year, $sem, $dept, $program, $intake, $classGroup];
    }

    public function test_results_consolidation_and_idempotency()
    {
        $scheme = GradingScheme::create([
            'name' => 'Test Scheme',
            'is_default' => true,
        ]);
        $scheme->rules()->createMany([
            ['min_score' => 70, 'max_score' => 100, 'grade' => 'A', 'grade_point' => 4.0, 'is_passing' => true],
            ['min_score' => 60, 'max_score' => 69.99, 'grade' => 'B', 'grade_point' => 3.0, 'is_passing' => true],
            ['min_score' => 0, 'max_score' => 59.99, 'grade' => 'F', 'grade_point' => 0, 'is_passing' => false],
        ]);

        list($year, $sem, $dept, $program, $intake, $classGroup) = $this->setupAcademicData();

        $unit = Unit::factory()->create(['department_id' => $dept->id, 'credit_hours' => 3]);
        $teacher = TeacherProfile::factory()->create();
        
        $assignment = TeacherAssignment::create([
            'teacher_profile_id' => $teacher->id,
            'unit_id' => $unit->id,
            'semester_id' => $sem->id,
            'academic_year_id' => $year->id,
            'class_group_id' => $classGroup->id,
        ]);

        $assessmentType = \App\Models\AssessmentType::create([
            'name' => 'CAT',
            'code' => 'CAT',
            'default_weight' => 30,
            'is_active' => true,
        ]);

        $assessment = Assessment::create([
            'teacher_assignment_id' => $assignment->id,
            'assessment_type_id' => $assessmentType->id,
            'title' => 'CAT 1',
            'max_score' => 30,
            'weight' => 30,
            'status' => 'locked',
        ]);
        AssessmentScore::create([
            'assessment_id' => $assessment->id,
            'student_profile_id' => $this->student->id,
            'score' => 25,
        ]);

        $period = ExamPeriod::create([
            'name' => 'Test Exams',
            'academic_year_id' => $year->id,
            'semester_id' => $sem->id,
            'start_date' => now(),
            'end_date' => now()->addDays(5)
        ]);
        $paper = ExamPaper::create([
            'exam_period_id' => $period->id,
            'unit_id' => $unit->id,
            'name' => 'Final Exam',
            'max_score' => 70,
            'weight' => 70,
            'status' => 'locked'
        ]);
        ExamMark::create([
            'exam_paper_id' => $paper->id,
            'student_profile_id' => $this->student->id,
            'score' => 50,
        ]);

        $response = $this->actingAs($this->admin)->postJson('/api/results/process', [
            'semester_id' => $sem->id,
            'unit_id' => $unit->id,
            'student_id' => $this->student->id,
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('student_unit_results', [
            'student_profile_id' => $this->student->id,
            'unit_id' => $unit->id,
            'total_score' => 75,
            'grade' => 'A',
            'result_status' => 'pass'
        ]);

        $this->assertDatabaseHas('student_semester_summaries', [
            'student_profile_id' => $this->student->id,
            'semester_id' => $sem->id,
            'credits_attempted' => 3,
            'quality_points' => 12,
            'semester_gpa' => 4.0
        ]);

        // Test Idempotency
        $response2 = $this->actingAs($this->admin)->postJson('/api/results/process', [
            'semester_id' => $sem->id,
            'unit_id' => $unit->id,
            'student_id' => $this->student->id,
        ]);
        $response2->assertStatus(200);

        $this->assertCount(1, StudentUnitResult::where('unit_id', $unit->id)->get());
        $this->assertCount(1, StudentSemesterSummary::where('semester_id', $sem->id)->get());
    }

    public function test_overlapping_grading_rules_rejected()
    {
        $response = $this->actingAs($this->admin)->postJson('/api/grading-schemes', [
            'name' => 'Overlapping Scheme',
            'is_active' => true,
            'rules' => [
                ['min_score' => 0, 'max_score' => 50, 'grade' => 'F', 'grade_point' => 0, 'is_passing' => false],
                ['min_score' => 40, 'max_score' => 100, 'grade' => 'A', 'grade_point' => 4, 'is_passing' => true],
            ]
        ]);

        $response->assertStatus(422);
    }

    public function test_student_cannot_view_unpublished_results()
    {
        list($year, $sem, $dept, $program, $intake, $classGroup) = $this->setupAcademicData();
        $unit = Unit::factory()->create(['department_id' => $dept->id]);

        StudentUnitResult::create([
            'student_profile_id' => $this->student->id,
            'unit_id' => $unit->id,
            'semester_id' => $sem->id,
            'total_score' => 80,
            'grade' => 'A',
            'is_published' => false
        ]);

        $response = $this->actingAs($this->studentUser)->getJson('/api/student/my-results');
        $response->assertStatus(200);
        $this->assertCount(0, $response->json('results'));
    }

    public function test_cumulative_gpa_math()
    {
        list($year, $sem1, $dept, $program, $intake, $classGroup) = $this->setupAcademicData();
        $sem2 = Semester::factory()->create(['academic_year_id' => $year->id, 'start_date' => now(), 'end_date' => now()->addMonths(3)]);

        StudentUnitResult::create([
            'student_profile_id' => $this->student->id,
            'unit_id' => Unit::factory()->create(['credit_hours' => 3])->id,
            'semester_id' => $sem1->id,
            'grade_point' => 4.0,
            'credit_hours' => 3,
            'credit_points' => 12,
            'result_status' => 'pass'
        ]);

        StudentUnitResult::create([
            'student_profile_id' => $this->student->id,
            'unit_id' => Unit::factory()->create(['credit_hours' => 6])->id,
            'semester_id' => $sem2->id,
            'grade_point' => 3.0,
            'credit_hours' => 6,
            'credit_points' => 18,
            'result_status' => 'pass'
        ]);

        $service = new \App\Services\ResultConsolidationService();
        
        $summary1 = $service->calculateSemesterSummary($this->student->id, $sem1->id);
        $this->assertEquals(4.0, $summary1->semester_gpa);

        $summary2 = $service->calculateSemesterSummary($this->student->id, $sem2->id);
        $this->assertEquals(3.0, $summary2->semester_gpa);
        
        $this->assertEquals(round(30/9, 2), round($summary2->cumulative_gpa, 2));
    }
}

