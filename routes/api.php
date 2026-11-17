<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DashboardController;

// Phase 9: Public Admissions
Route::post('/admissions/apply', [\App\Http\Controllers\Api\AdmissionApplicationController::class, 'store']);

Route::prefix('auth')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])
        ->middleware('throttle:5,1');
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword']);
    Route::post('/reset-password', [AuthController::class, 'resetPassword']);

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/me', [AuthController::class, 'me']);
        Route::put('/change-password', [AuthController::class, 'changePassword']);
    });
});

// Dashboard route (authenticated)
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index']);

    // Phase 1: Users, Roles, Settings, Audit
    Route::apiResource('users', \App\Http\Controllers\Api\UserController::class);
    Route::get('permissions', [\App\Http\Controllers\Api\RoleController::class, 'permissions']);
    Route::apiResource('roles', \App\Http\Controllers\Api\RoleController::class);
    Route::get('settings', [\App\Http\Controllers\Api\SettingController::class, 'index']);
    Route::post('settings/bulk-update', [\App\Http\Controllers\Api\SettingController::class, 'update']);
    Route::get('audit-logs', [\App\Http\Controllers\Api\AuditLogController::class, 'index']);

    // Academic Structure Routes
    Route::apiResource('departments', \App\Http\Controllers\DepartmentController::class);
    Route::apiResource('programs', \App\Http\Controllers\ProgramController::class);
    Route::apiResource('units', \App\Http\Controllers\UnitController::class);
    Route::apiResource('academic-years', \App\Http\Controllers\AcademicYearController::class);
    Route::apiResource('semesters', \App\Http\Controllers\SemesterController::class);
    Route::apiResource('intakes', \App\Http\Controllers\IntakeController::class);

    // Phase 3: Student & Teacher Profiles
    Route::apiResource('students', \App\Http\Controllers\Api\StudentController::class);
    Route::apiResource('teachers', \App\Http\Controllers\Api\TeacherController::class);
});


// Phase 4: Classes & Unit Registration
Route::middleware('auth:sanctum')->group(function () {
    Route::apiResource('classes', \App\Http\Controllers\Api\ClassGroupController::class);
    Route::post('classes/{classGroup}/add-student', [\App\Http\Controllers\Api\ClassGroupController::class, 'addStudent']);
    Route::post('classes/{classGroup}/remove-student', [\App\Http\Controllers\Api\ClassGroupController::class, 'removeStudent']);

    Route::apiResource('teacher-assignments', \App\Http\Controllers\Api\TeacherAssignmentController::class)->except(['show', 'update']);

    Route::apiResource('unit-registrations', \App\Http\Controllers\Api\UnitRegistrationController::class)->except(['update', 'destroy']);
    Route::post('unit-registrations/{unitRegistration}/submit', [\App\Http\Controllers\Api\UnitRegistrationController::class, 'submit']);
    Route::post('unit-registrations/{unitRegistration}/approve', [\App\Http\Controllers\Api\UnitRegistrationController::class, 'approve']);
    Route::post('unit-registrations/{unitRegistration}/reject', [\App\Http\Controllers\Api\UnitRegistrationController::class, 'reject']);

    // Phase 5: Attendance
    Route::apiResource('attendance-sessions', \App\Http\Controllers\Api\AttendanceSessionController::class)->except(['destroy']);
    Route::put('attendance-sessions/{attendanceSession}/records', [\App\Http\Controllers\Api\AttendanceSessionController::class, 'updateRecords']);
    Route::get('my-attendance', [\App\Http\Controllers\Api\StudentAttendanceController::class, 'getMyAttendance']);
    // Phase 6: Assessments & Examinations
    Route::apiResource('assessment-types', \App\Http\Controllers\Api\AssessmentTypeController::class)->only(['index', 'store']);
    Route::apiResource('assessments', \App\Http\Controllers\Api\AssessmentController::class)->except(['destroy']);
    Route::put('assessments/{assessment}/scores', [\App\Http\Controllers\Api\AssessmentController::class, 'submitScores']);
    Route::get('my-assessments', [\App\Http\Controllers\Api\StudentAssessmentController::class, 'index']);

    Route::apiResource('exam-periods', \App\Http\Controllers\Api\ExamPeriodController::class)->only(['index', 'store']);
    Route::apiResource('exam-papers', \App\Http\Controllers\Api\ExamPaperController::class)->except(['destroy']);
    Route::put('exam-papers/{examPaper}/marks', [\App\Http\Controllers\Api\ExamPaperController::class, 'submitMarks']);

    // Phase 7: Grading & Results
    Route::apiResource('grading-schemes', App\Http\Controllers\Api\GradingSchemeController::class);
    Route::post('results/process', [App\Http\Controllers\Api\ResultProcessingController::class, 'processSemesterUnit']);
    Route::get('student/my-results', [App\Http\Controllers\Api\StudentResultController::class, 'index']);

    // Phase 10: Timetable & Scheduling
    Route::apiResource('timetable/rooms', \App\Http\Controllers\Api\RoomController::class);
    Route::get('timetable/entries', [\App\Http\Controllers\Api\TimetableController::class, 'index']);
    Route::post('timetable/entries', [\App\Http\Controllers\Api\TimetableController::class, 'store']);
    Route::put('timetable/entries/{timetableEntry}', [\App\Http\Controllers\Api\TimetableController::class, 'update']);
    Route::delete('timetable/entries/{timetableEntry}', [\App\Http\Controllers\Api\TimetableController::class, 'destroy']);
    Route::get('student/my-timetable', [\App\Http\Controllers\Api\StudentTimetableController::class, 'index']);
    Route::get('teacher/my-timetable', [\App\Http\Controllers\Api\TeacherTimetableController::class, 'index']);

    // Phase 11: Notifications & Documents
    Route::get('notifications', [\App\Http\Controllers\Api\NotificationController::class, 'index']);
    Route::get('notifications/unread-count', [\App\Http\Controllers\Api\NotificationController::class, 'unreadCount']);
    Route::post('notifications/mark-all-as-read', [\App\Http\Controllers\Api\NotificationController::class, 'markAllAsRead']);
    Route::post('notifications/{id}/mark-as-read', [\App\Http\Controllers\Api\NotificationController::class, 'markAsRead']);

    Route::get('documents', [\App\Http\Controllers\Api\DocumentController::class, 'index']);
    Route::post('documents', [\App\Http\Controllers\Api\DocumentController::class, 'store']);
    Route::get('documents/{document}/download', [\App\Http\Controllers\Api\DocumentController::class, 'download']);
    Route::post('documents/{document}/verify', [\App\Http\Controllers\Api\DocumentController::class, 'verify']);
    Route::delete('documents/{document}', [\App\Http\Controllers\Api\DocumentController::class, 'destroy']);

    // Phase 12: Reporting & Analytics
    Route::get('reports/academic/performance/{unitId}', [\App\Http\Controllers\Api\ReportController::class, 'performance']);
    Route::get('reports/academic/students/{studentId}/transcript', [\App\Http\Controllers\Api\ReportController::class, 'transcript']);
    Route::get('reports/academic/attendance-deficit', [\App\Http\Controllers\Api\ReportController::class, 'attendanceDeficit']);
    Route::get('reports/finance/collection', [\App\Http\Controllers\Api\ReportController::class, 'feeCollection']);
    Route::get('reports/finance/defaulters', [\App\Http\Controllers\Api\ReportController::class, 'feeDefaulters']);
    Route::get('reports/admissions/enrollment-stats', [\App\Http\Controllers\Api\ReportController::class, 'enrollmentStats']);
    Route::get('reports/admissions/funnel', [\App\Http\Controllers\Api\ReportController::class, 'admissionsFunnel']);

    // Phase 9: Admissions Management
    Route::get('admissions/applications', [\App\Http\Controllers\Api\AdmissionApplicationController::class, 'index']);
    Route::post('admissions/applications/{id}/review', [\App\Http\Controllers\Api\AdmissionApplicationController::class, 'review']);

    // Phase 8: Finance & Fees
    Route::get('finance/fee-structures', [\App\Http\Controllers\Api\FeeStructureController::class, 'index']);
    Route::post('finance/fee-structures', [\App\Http\Controllers\Api\FeeStructureController::class, 'store']);
    Route::get('finance/student-account/{studentId}', [\App\Http\Controllers\Api\StudentAccountController::class, 'show']);
    Route::post('finance/invoices', [\App\Http\Controllers\Api\StudentAccountController::class, 'billStudent']);
    Route::post('finance/payments', [\App\Http\Controllers\Api\PaymentController::class, 'store']);
});
