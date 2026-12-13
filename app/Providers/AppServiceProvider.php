<?php

namespace App\Providers;

use App\Models\AcademicYear;
use App\Models\AdmissionApplication;
use App\Models\Announcement;
use App\Models\Assessment;
use App\Models\AssessmentType;
use App\Models\AttendanceSession;
use App\Models\ClassGroup;
use App\Models\Department;
use App\Models\Document;
use App\Models\ExamPaper;
use App\Models\ExamPeriod;
use App\Models\FeeStructure;
use App\Models\GradingScheme;
use App\Models\Intake;
use App\Models\Invoice;
use App\Models\NotificationTemplate;
use App\Models\Payment;
use App\Models\Program;
use App\Models\Room;
use App\Models\Semester;
use App\Models\StudentAccount;
use App\Models\StudentEnrollment;
use App\Models\StudentProfile;
use App\Models\StudentUnitResult;
use App\Models\SupplementarySpecialExam;
use App\Models\TeacherAssignment;
use App\Models\TeacherProfile;
use App\Models\TimetableEntry;
use App\Models\Unit;
use App\Models\UnitRegistration;
use App\Policies\AcademicYearPolicy;
use App\Policies\AdmissionApplicationPolicy;
use App\Policies\AnnouncementPolicy;
use App\Policies\AssessmentPolicy;
use App\Policies\AssessmentTypePolicy;
use App\Policies\AttendanceSessionPolicy;
use App\Policies\ClassGroupPolicy;
use App\Policies\DepartmentPolicy;
use App\Policies\DocumentPolicy;
use App\Policies\ExamPaperPolicy;
use App\Policies\ExamPeriodPolicy;
use App\Policies\FeeStructurePolicy;
use App\Policies\GradingSchemePolicy;
use App\Policies\IntakePolicy;
use App\Policies\InvoicePolicy;
use App\Policies\NotificationTemplatePolicy;
use App\Policies\PaymentPolicy;
use App\Policies\ProgramPolicy;
use App\Policies\RoomPolicy;
use App\Policies\SemesterPolicy;
use App\Policies\StudentAccountPolicy;
use App\Policies\StudentEnrollmentPolicy;
use App\Policies\StudentPolicy;
use App\Policies\StudentUnitResultPolicy;
use App\Policies\SupplementarySpecialExamPolicy;
use App\Policies\TeacherAssignmentPolicy;
use App\Policies\TeacherPolicy;
use App\Policies\TimetableEntryPolicy;
use App\Policies\UnitPolicy;
use App\Policies\UnitRegistrationPolicy;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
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
        RateLimiter::for('api', function (Request $request) {
            $perMinute = app()->environment('testing') ? 1000 : 120;

            return Limit::perMinute($perMinute)->by($request->user()?->id ?: $request->ip());
        });

        ResetPassword::createUrlUsing(function (object $notifiable, string $token): string {
            $frontendUrl = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');
            $email = urlencode((string) $notifiable->getEmailForPasswordReset());

            return "{$frontendUrl}/reset-password?token={$token}&email={$email}";
        });

        Gate::policy(StudentProfile::class, StudentPolicy::class);
        Gate::policy(StudentEnrollment::class, StudentEnrollmentPolicy::class);
        Gate::policy(TeacherProfile::class, TeacherPolicy::class);
        Gate::policy(ClassGroup::class, ClassGroupPolicy::class);
        Gate::policy(TeacherAssignment::class, TeacherAssignmentPolicy::class);
        Gate::policy(UnitRegistration::class, UnitRegistrationPolicy::class);
        Gate::policy(AttendanceSession::class, AttendanceSessionPolicy::class);
        Gate::policy(Department::class, DepartmentPolicy::class);
        Gate::policy(Program::class, ProgramPolicy::class);
        Gate::policy(Unit::class, UnitPolicy::class);
        Gate::policy(AcademicYear::class, AcademicYearPolicy::class);
        Gate::policy(Semester::class, SemesterPolicy::class);
        Gate::policy(Intake::class, IntakePolicy::class);
        Gate::policy(AssessmentType::class, AssessmentTypePolicy::class);
        Gate::policy(Assessment::class, AssessmentPolicy::class);
        Gate::policy(ExamPeriod::class, ExamPeriodPolicy::class);
        Gate::policy(ExamPaper::class, ExamPaperPolicy::class);
        Gate::policy(GradingScheme::class, GradingSchemePolicy::class);
        Gate::policy(StudentUnitResult::class, StudentUnitResultPolicy::class);
        Gate::policy(SupplementarySpecialExam::class, SupplementarySpecialExamPolicy::class);
        Gate::policy(FeeStructure::class, FeeStructurePolicy::class);
        Gate::policy(StudentAccount::class, StudentAccountPolicy::class);
        Gate::policy(Invoice::class, InvoicePolicy::class);
        Gate::policy(Payment::class, PaymentPolicy::class);
        Gate::policy(AdmissionApplication::class, AdmissionApplicationPolicy::class);
        Gate::policy(Document::class, DocumentPolicy::class);
        Gate::policy(Room::class, RoomPolicy::class);
        Gate::policy(TimetableEntry::class, TimetableEntryPolicy::class);
        Gate::policy(NotificationTemplate::class, NotificationTemplatePolicy::class);
        Gate::policy(Announcement::class, AnnouncementPolicy::class);

        Gate::before(function ($user, $ability) {
            if ($user->hasRole('super_admin')) {
                return true;
            }
        });
    }
}
