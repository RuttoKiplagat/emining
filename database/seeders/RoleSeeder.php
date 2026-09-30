<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use App\Models\Role;

class RoleSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $roles = [
            ['name' => 'Super Administrator', 'slug' => 'super_admin', 'description' => 'Full system control with all permissions', 'is_system' => true],
            ['name' => 'Administrator', 'slug' => 'admin', 'description' => 'Broad operational access to manage the institution', 'is_system' => true],
            ['name' => 'Registrar', 'slug' => 'registrar', 'description' => 'Academic records, programs, units, results management', 'is_system' => true],
            ['name' => 'Admissions Officer', 'slug' => 'admissions_officer', 'description' => 'Application processing and student admissions', 'is_system' => true],
            ['name' => 'Finance Officer', 'slug' => 'finance_officer', 'description' => 'Fee management, payments, financial reports', 'is_system' => true],
            ['name' => 'Teacher', 'slug' => 'teacher', 'description' => 'Teaching, attendance, marks entry for assigned classes', 'is_system' => true],
            ['name' => 'Student', 'slug' => 'student', 'description' => 'Access own academic records, registration, fees', 'is_system' => true],
        ];

        foreach ($roles as $role) {
            Role::updateOrCreate(['slug' => $role['slug']], $role);
        }
    }
}
