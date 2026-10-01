<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DashboardController;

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
});
