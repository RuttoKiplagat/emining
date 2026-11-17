<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        \Illuminate\Support\Facades\RateLimiter::for('api', function (\Illuminate\Http\Request $request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        \Illuminate\Support\Facades\Gate::policy(\App\Models\StudentProfile::class, \App\Policies\StudentPolicy::class);
        \Illuminate\Support\Facades\Gate::policy(\App\Models\TeacherProfile::class, \App\Policies\TeacherPolicy::class);
        \Illuminate\Support\Facades\Gate::policy(\App\Models\ClassGroup::class, \App\Policies\ClassGroupPolicy::class);
        \Illuminate\Support\Facades\Gate::policy(\App\Models\TeacherAssignment::class, \App\Policies\TeacherAssignmentPolicy::class);
        \Illuminate\Support\Facades\Gate::policy(\App\Models\UnitRegistration::class, \App\Policies\UnitRegistrationPolicy::class);
        \Illuminate\Support\Facades\Gate::policy(\App\Models\AttendanceSession::class, \App\Policies\AttendanceSessionPolicy::class);
        \Illuminate\Support\Facades\Gate::policy(\App\Models\Department::class, \App\Policies\DepartmentPolicy::class);
        \Illuminate\Support\Facades\Gate::policy(\App\Models\Program::class, \App\Policies\ProgramPolicy::class);
        \Illuminate\Support\Facades\Gate::policy(\App\Models\Unit::class, \App\Policies\UnitPolicy::class);
        \Illuminate\Support\Facades\Gate::policy(\App\Models\AcademicYear::class, \App\Policies\AcademicYearPolicy::class);
        \Illuminate\Support\Facades\Gate::policy(\App\Models\Semester::class, \App\Policies\SemesterPolicy::class);
        \Illuminate\Support\Facades\Gate::policy(\App\Models\Intake::class, \App\Policies\IntakePolicy::class);

        \Illuminate\Support\Facades\Gate::before(function ($user, $ability) {
            if ($user->hasRole('super_admin')) {
                return true;
            }
        });
    }
}
