<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Department;
use App\Models\Program;
use App\Models\Unit;
use App\Models\AcademicYear;
use App\Models\Semester;
use App\Models\Intake;

class AcademicStructureSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // 1. Create Departments
        $csDept = Department::create([
            'code' => 'CS',
            'name' => 'Computer Science & IT',
            'description' => 'Department of Computing and Information Technology',
            'is_active' => true,
        ]);

        $busDept = Department::create([
            'code' => 'BUS',
            'name' => 'Business Administration',
            'description' => 'Department of Business and Commerce',
            'is_active' => true,
        ]);

        // 2. Create Programs
        $dse = Program::create([
            'department_id' => $csDept->id,
            'code' => 'DSE',
            'name' => 'Diploma in Software Engineering',
            'duration_months' => 24,
            'level' => 'Diploma',
            'is_active' => true,
        ]);

        $cit = Program::create([
            'department_id' => $csDept->id,
            'code' => 'CIT',
            'name' => 'Certificate in Information Technology',
            'duration_months' => 6,
            'level' => 'Certificate',
            'is_active' => true,
        ]);

        $dba = Program::create([
            'department_id' => $busDept->id,
            'code' => 'DBA',
            'name' => 'Diploma in Business Administration',
            'duration_months' => 24,
            'level' => 'Diploma',
            'is_active' => true,
        ]);

        // 3. Create Units
        $prog1 = Unit::create([
            'department_id' => $csDept->id,
            'code' => 'CS101',
            'name' => 'Programming I',
            'credit_hours' => 3,
            'type' => 'Core',
            'is_active' => true,
        ]);

        $db1 = Unit::create([
            'department_id' => $csDept->id,
            'code' => 'CS102',
            'name' => 'Database Systems I',
            'credit_hours' => 3,
            'type' => 'Core',
            'is_active' => true,
        ]);

        $prog2 = Unit::create([
            'department_id' => $csDept->id,
            'code' => 'CS201',
            'name' => 'Programming II',
            'credit_hours' => 3,
            'type' => 'Core',
            'is_active' => true,
        ]);

        // Prerequisite for Prog II is Prog I
        $prog2->prerequisites()->attach($prog1->id);

        $acc1 = Unit::create([
            'department_id' => $busDept->id,
            'code' => 'BA101',
            'name' => 'Principles of Accounting',
            'credit_hours' => 3,
            'type' => 'Core',
            'is_active' => true,
        ]);

        // 4. Create Academic Year
        $ay26 = AcademicYear::create([
            'code' => '2026/2027',
            'name' => 'Academic Year 2026/2027',
            'start_date' => '2026-09-01',
            'end_date' => '2027-08-31',
            'is_active' => true,
            'is_current' => true,
        ]);

        // 5. Create Semesters
        $sem1 = Semester::create([
            'academic_year_id' => $ay26->id,
            'code' => 'SEM1',
            'name' => 'Semester 1',
            'start_date' => '2026-09-01',
            'end_date' => '2026-12-15',
            'is_active' => true,
            'is_current' => true,
        ]);

        $sem2 = Semester::create([
            'academic_year_id' => $ay26->id,
            'code' => 'SEM2',
            'name' => 'Semester 2',
            'start_date' => '2027-01-10',
            'end_date' => '2027-04-30',
            'is_active' => true,
            'is_current' => false,
        ]);

        // 6. Create Intake
        $intakeSept = Intake::create([
            'academic_year_id' => $ay26->id,
            'name' => 'September 2026 Intake',
            'start_date' => '2026-09-01',
            'end_date' => '2026-09-30',
            'is_active' => true,
        ]);
    }
}
