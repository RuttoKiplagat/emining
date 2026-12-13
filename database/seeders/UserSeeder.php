<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use App\Models\User;
use App\Models\Role;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('UserSeeder contains development demo credentials and cannot be executed in production.');
        }

        $users = [
            ['username' => 'superadmin', 'email' => 'admin@emining.ac.ke', 'password' => Hash::make('password'), 'name' => 'System Administrator', 'role' => 'super_admin'],
            ['username' => 'admin', 'email' => 'administrator@emining.ac.ke', 'password' => Hash::make('password'), 'name' => 'John Admin', 'role' => 'admin'],
            ['username' => 'registrar', 'email' => 'registrar@emining.ac.ke', 'password' => Hash::make('password'), 'name' => 'Jane Registrar', 'role' => 'registrar'],
            ['username' => 'finance', 'email' => 'finance@emining.ac.ke', 'password' => Hash::make('password'), 'name' => 'Mary Finance', 'role' => 'finance_officer'],
            ['username' => 'admissions', 'email' => 'admissions@emining.ac.ke', 'password' => Hash::make('password'), 'name' => 'Peter Admissions', 'role' => 'admissions_officer'],
            ['username' => 'STF/2026/001', 'email' => 'teacher@emining.ac.ke', 'password' => Hash::make('password'), 'name' => 'David Teacher', 'role' => 'teacher'],
            ['username' => 'EMI/2026/001', 'email' => 'student@emining.ac.ke', 'password' => Hash::make('password'), 'name' => 'Alice Student', 'role' => 'student'],
        ];

        foreach ($users as $userData) {
            $roleSlug = $userData['role'];
            unset($userData['role']);
            
            $user = User::updateOrCreate(
                ['email' => $userData['email']],
                $userData
            );

            $role = Role::where('slug', $roleSlug)->first();
            if ($role && method_exists($user, 'assignRole')) {
                $user->assignRole($role);
            }
        }
    }
}
