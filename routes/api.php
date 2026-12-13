<?php

use App\Http\Controllers\AcademicYearController;
use App\Http\Controllers\Api\AdmissionApplicationController;
use App\Http\Controllers\Api\AssessmentController;
use App\Http\Controllers\Api\AssessmentTypeController;
use App\Http\Controllers\Api\AttendanceSessionController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ClassGroupController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DocumentController;
use App\Http\Controllers\Api\ExamPaperController;
use App\Http\Controllers\Api\ExamPeriodController;
use App\Http\Controllers\Api\FeeStructureController;
use App\Http\Controllers\Api\FinanceController;
use App\Http\Controllers\Api\FinanceIntegrationController;
use App\Http\Controllers\Api\GradingSchemeController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\MpesaWebhookController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\NotificationManagementController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\ResultProcessingController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\RoomController;
use App\Http\Controllers\Api\SettingController;
use App\Http\Controllers\Api\StudentAccountController;
use App\Http\Controllers\Api\StudentAssessmentController;
use App\Http\Controllers\Api\StudentAttendanceController;
use App\Http\Controllers\Api\StudentController;
use App\Http\Controllers\Api\StudentEnrollmentController;
use App\Http\Controllers\Api\StudentPortalController;
use App\Http\Controllers\Api\StudentResultController;
use App\Http\Controllers\Api\StudentTimetableController;
use App\Http\Controllers\Api\SupplementarySpecialExamController;
use App\Http\Controllers\Api\TeacherAssignmentController;
use App\Http\Controllers\Api\TeacherController;
use App\Http\Controllers\Api\TeacherPortalController;
use App\Http\Controllers\Api\TeacherTimetableController;
use App\Http\Controllers\Api\TimetableController;
use App\Http\Controllers\Api\UnitRegistrationController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\IntakeController;
use App\Http\Controllers\ProgramController;
use App\Http\Controllers\SemesterController;
use App\Http\Controllers\UnitController;
use Illuminate\Support\Facades\Route;

// Phase 9 & Stage 7: Public Admissions
Route::get('/admissions/public/options', [AdmissionApplicationController::class, 'publicOptions'])
    ->middleware('throttle:30,1');
Route::post('/admissions/public/applications', [AdmissionApplicationController::class, 'publicSubmit'])
    ->middleware('throttle:10,1');
Route::post('/admissions/public/status', [AdmissionApplicationController::class, 'publicStatus'])
    ->middleware('throttle:15,1');
Route::post('/admissions/apply', [AdmissionApplicationController::class, 'store'])
    ->middleware('throttle:10,1');

// Stage 6.5: Public M-Pesa Daraja Webhooks (verified via webhook secret / allowlist inside controller)
Route::prefix('webhooks/mpesa')->middleware('throttle:60,1')->group(function () {
    Route::post('/stk-callback', [MpesaWebhookController::class, 'stkCallback']);
    Route::post('/c2b/validation', [MpesaWebhookController::class, 'c2bValidation']);
    Route::post('/c2b/confirmation', [MpesaWebhookController::class, 'c2bConfirmation']);
});

Route::prefix('auth')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])
        ->middleware('throttle:5,1');
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])
        ->middleware('throttle:5,1');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])
        ->middleware('throttle:5,1');

    Route::middleware(['auth:sanctum', 'active'])->group(function () {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/me', [AuthController::class, 'me']);
        Route::put('/change-password', [AuthController::class, 'changePassword'])
            ->middleware('throttle:10,1');
    });
});

// Authenticated user self-service profile (Stage 2.2)
Route::middleware(['auth:sanctum', 'active'])->group(function () {
    Route::get('/profile', [ProfileController::class, 'show']);
    Route::put('/profile', [ProfileController::class, 'update']);
});

// Dashboard route (authenticated)
Route::middleware(['auth:sanctum', 'active'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index']);

    // Phase 1: Users, Roles, Settings, Audit
    Route::apiResource('users', UserController::class);
    Route::get('permissions', [RoleController::class, 'permissions']);
    Route::apiResource('roles', RoleController::class);
    Route::get('settings', [SettingController::class, 'index']);
    Route::post('settings/bulk-update', [SettingController::class, 'update']);
    Route::get('audit-logs', [AuditLogController::class, 'index']);

    // Academic Structure Routes
    Route::apiResource('departments', DepartmentController::class);
    Route::patch('departments/{department}/status', [DepartmentController::class, 'updateStatus']);
    Route::apiResource('programs', ProgramController::class);
    Route::patch('programs/{program}/status', [ProgramController::class, 'updateStatus']);
    Route::apiResource('units', UnitController::class);
    Route::patch('units/{unit}/status', [UnitController::class, 'updateStatus']);
    Route::put('units/{unit}/programs', [UnitController::class, 'syncPrograms']);
    Route::apiResource('academic-years', AcademicYearController::class);
    Route::apiResource('semesters', SemesterController::class);
    Route::apiResource('intakes', IntakeController::class);

    // Phase 3: Student & Teacher Profiles
    Route::apiResource('students', StudentController::class);
    Route::apiResource('teachers', TeacherController::class);
});

// Phase 4: Classes & Unit Registration
Route::middleware(['auth:sanctum', 'active'])->group(function () {
    Route::apiResource('classes', ClassGroupController::class)
        ->parameters(['classes' => 'classGroup']);
    Route::patch('classes/{classGroup}/status', [ClassGroupController::class, 'updateStatus']);
    Route::post('classes/{classGroup}/add-student', [ClassGroupController::class, 'addStudent']);
    Route::post('classes/{classGroup}/remove-student', [ClassGroupController::class, 'removeStudent']);

    // Stage 5.1: Student Enrollments
    Route::get('enrollments/eligible-students', [StudentEnrollmentController::class, 'eligibleStudents']);
    Route::apiResource('enrollments', StudentEnrollmentController::class);
    Route::patch('enrollments/{enrollment}/status', [StudentEnrollmentController::class, 'updateStatus']);
    Route::get('enrollments/{enrollment}/history', [StudentEnrollmentController::class, 'history']);
    Route::get('students/{student}/enrollments', [StudentEnrollmentController::class, 'studentHistory']);

    Route::get('teacher-assignments/eligible-teachers', [TeacherAssignmentController::class, 'eligibleTeachers']);
    Route::apiResource('teacher-assignments', TeacherAssignmentController::class);
    Route::patch('teacher-assignments/{teacherAssignment}/status', [TeacherAssignmentController::class, 'updateStatus']);
    Route::get('teacher-assignments/{teacherAssignment}/history', [TeacherAssignmentController::class, 'history']);

    Route::get('unit-registrations/eligible-units', [UnitRegistrationController::class, 'eligibleUnits']);
    Route::apiResource('unit-registrations', UnitRegistrationController::class)->except(['destroy']);
    Route::patch('unit-registrations/{unitRegistration}/status', [UnitRegistrationController::class, 'updateStatus']);
    Route::post('unit-registrations/{unitRegistration}/submit', [UnitRegistrationController::class, 'submit']);
    Route::post('unit-registrations/{unitRegistration}/approve', [UnitRegistrationController::class, 'approve']);
    Route::post('unit-registrations/{unitRegistration}/reject', [UnitRegistrationController::class, 'reject']);

    // Phase 5 & Stage 9: Attendance Governance & Oversight
    Route::get('attendance-sessions/assignment-summary/{teacherAssignment}', [AttendanceSessionController::class, 'assignmentSummary'])->whereNumber('teacherAssignment');
    Route::apiResource('attendance-sessions', AttendanceSessionController::class)->only(['index', 'store', 'show', 'update']);
    Route::put('attendance-sessions/{attendanceSession}/records', [AttendanceSessionController::class, 'updateRecords'])->whereNumber('attendanceSession');
    Route::post('attendance-sessions/{attendanceSession}/sync-roster', [AttendanceSessionController::class, 'syncRoster'])->whereNumber('attendanceSession');
    Route::post('attendance-sessions/{attendanceSession}/lock', [AttendanceSessionController::class, 'lock'])->whereNumber('attendanceSession');
    Route::post('attendance-sessions/{attendanceSession}/unlock', [AttendanceSessionController::class, 'unlock'])->whereNumber('attendanceSession');
    Route::get('my-attendance', [StudentAttendanceController::class, 'getMyAttendance']);
    // Phase 6: Assessments & Examinations
    Route::apiResource('assessment-types', AssessmentTypeController::class)->only(['index', 'store']);
    Route::apiResource('assessments', AssessmentController::class)->except(['destroy']);
    Route::put('assessments/{assessment}/scores', [AssessmentController::class, 'submitScores']);
    Route::get('my-assessments', [StudentAssessmentController::class, 'index']);

    Route::get('exam-periods', [ExamPeriodController::class, 'index']);
    Route::post('exam-periods', [ExamPeriodController::class, 'store']);
    Route::get('exam-periods/{examPeriod}', [ExamPeriodController::class, 'show'])->whereNumber('examPeriod');
    Route::put('exam-periods/{examPeriod}', [ExamPeriodController::class, 'update'])->whereNumber('examPeriod');
    Route::post('exam-periods/{examPeriod}/transition', [ExamPeriodController::class, 'transition'])->whereNumber('examPeriod');

    Route::get('exam-papers/lookups', [ExamPaperController::class, 'lookups']);
    Route::get('exam-papers', [ExamPaperController::class, 'index']);
    Route::post('exam-papers', [ExamPaperController::class, 'store']);
    Route::get('exam-papers/{examPaper}', [ExamPaperController::class, 'show'])->whereNumber('examPaper');
    Route::put('exam-papers/{examPaper}', [ExamPaperController::class, 'update'])->whereNumber('examPaper');
    Route::post('exam-papers/{examPaper}/transition', [ExamPaperController::class, 'transition'])->whereNumber('examPaper');
    Route::get('exam-papers/{examPaper}/candidates', [ExamPaperController::class, 'candidates'])->whereNumber('examPaper');
    Route::put('exam-papers/{examPaper}/marks', [ExamPaperController::class, 'submitMarks'])->whereNumber('examPaper');
    Route::post('exam-papers/{examPaper}/marks/lock', [ExamPaperController::class, 'lockMarks'])->whereNumber('examPaper');
    Route::post('exam-papers/{examPaper}/marks/reopen', [ExamPaperController::class, 'reopenMarks'])->whereNumber('examPaper');

    // Phase 7 & Stage 8.3–8.5: Grading, Results Calculation, Review, Approval, Publication & Freezing
    Route::get('grading-schemes/lookups', [GradingSchemeController::class, 'lookups']);
    Route::apiResource('grading-schemes', GradingSchemeController::class)->only(['index', 'store']);
    Route::put('grading-schemes/{gradingScheme}/save', [GradingSchemeController::class, 'update'])->whereNumber('gradingScheme');
    Route::get('results/lookups', [ResultProcessingController::class, 'lookups']);
    Route::get('results/readiness', [ResultProcessingController::class, 'readiness']);
    Route::get('results/review-summary', [ResultProcessingController::class, 'reviewSummary']);
    Route::get('results', [ResultProcessingController::class, 'index']);
    Route::post('results/process', [ResultProcessingController::class, 'processSemesterUnit']);
    Route::post('results/calculate-batch', [ResultProcessingController::class, 'calculateBatch']);
    Route::post('results/approve', [ResultProcessingController::class, 'approve']);
    Route::post('results/reject', [ResultProcessingController::class, 'reject']);
    Route::post('results/publish', [ResultProcessingController::class, 'publish']);
    Route::post('results/withdraw', [ResultProcessingController::class, 'withdraw']);
    Route::post('results/freeze', [ResultProcessingController::class, 'freeze']);
    Route::post('results/unfreeze', [ResultProcessingController::class, 'unfreeze']);

    // Stage 8.6: Supplementary, Special & Retake Examinations Workflow
    Route::get('supplementary-exams/lookups', [SupplementarySpecialExamController::class, 'lookups']);
    Route::get('supplementary-exams/eligibility', [SupplementarySpecialExamController::class, 'eligibility']);
    Route::get('supplementary-exams', [SupplementarySpecialExamController::class, 'index']);
    Route::post('supplementary-exams/register', [SupplementarySpecialExamController::class, 'register']);
    Route::post('supplementary-exams/special-requests', [SupplementarySpecialExamController::class, 'storeSpecialStaff']);
    Route::post('supplementary-exams/schedule', [SupplementarySpecialExamController::class, 'schedule']);
    Route::post('supplementary-exams/papers/{examPaper}/calculate-revisions', [SupplementarySpecialExamController::class, 'calculatePaperRevisions'])->whereNumber('examPaper');
    Route::post('supplementary-exams/{attempt}/decide', [SupplementarySpecialExamController::class, 'decide'])->whereNumber('attempt');
    Route::post('supplementary-exams/{attempt}/invoice', [SupplementarySpecialExamController::class, 'attachInvoice'])->whereNumber('attempt');
    Route::post('supplementary-exams/{attempt}/calculate-revision', [SupplementarySpecialExamController::class, 'calculateRevision'])->whereNumber('attempt');
    Route::post('supplementary-exams/{attempt}/approve-revision', [SupplementarySpecialExamController::class, 'approveRevision'])->whereNumber('attempt');
    Route::post('supplementary-exams/{attempt}/publish-revision', [SupplementarySpecialExamController::class, 'publishRevision'])->whereNumber('attempt');

    Route::get('student/my-results', [StudentResultController::class, 'index']);
    Route::get('student/transcript', [ReportController::class, 'ownTranscript']);
    Route::get('student/transcript/export', [ReportController::class, 'exportOwnTranscript'])->middleware('throttle:30,1');
    Route::get('student/special-exams', [SupplementarySpecialExamController::class, 'studentIndex']);
    Route::post('student/special-exams', [SupplementarySpecialExamController::class, 'studentRequestSpecial']);

    // Stage 4.1: Dedicated Student Portal (strictly self-scoped to authenticated student)
    Route::prefix('student')->group(function () {
        Route::get('program', [StudentPortalController::class, 'program']);
        Route::get('units', [StudentPortalController::class, 'units']);
        Route::get('academic-records', [StudentPortalController::class, 'academicRecords']);
        Route::get('fees', [StudentPortalController::class, 'fees']);
        Route::get('invoices', [StudentPortalController::class, 'invoices']);
        Route::get('invoices/{invoiceId}', [StudentPortalController::class, 'showInvoice'])->whereNumber('invoiceId');
        Route::get('payments', [StudentPortalController::class, 'payments']);
        Route::get('payments/mpesa', [StudentPortalController::class, 'mpesaTransactions']);
        Route::post('payments/mpesa/stk-push', [StudentPortalController::class, 'initiateMpesaStk'])->middleware('throttle:15,1');
        Route::get('payments/mpesa/{transactionId}', [StudentPortalController::class, 'mpesaTransactionStatus'])->whereNumber('transactionId');
        Route::post('payments/mpesa/{transactionId}/query', [StudentPortalController::class, 'queryMpesaStatus'])->whereNumber('transactionId')->middleware('throttle:20,1');
        Route::get('payments/{paymentId}', [StudentPortalController::class, 'showPayment'])->whereNumber('paymentId');
        Route::get('payments/{paymentId}/receipt', [StudentPortalController::class, 'paymentReceipt'])->whereNumber('paymentId');
        Route::get('ledger', [StudentPortalController::class, 'ledger']);
        Route::get('statement', [StudentPortalController::class, 'statement']);
        Route::get('attendance', [StudentPortalController::class, 'attendance']);
        Route::get('examinations', [StudentPortalController::class, 'examinations']);
    });

    // Stage 4.2: Dedicated Teacher Portal (strictly self-scoped to authenticated teacher)
    Route::prefix('teacher')->group(function () {
        Route::get('classes', [TeacherPortalController::class, 'classes']);
        Route::get('units', [TeacherPortalController::class, 'units']);
        Route::get('students', [TeacherPortalController::class, 'students']);
        Route::get('students/{student}', [TeacherPortalController::class, 'showStudent']);
        Route::get('responsibilities', [TeacherPortalController::class, 'responsibilities']);
        Route::get('academic-records', [TeacherPortalController::class, 'academicRecords']);
        Route::get('examinations', [TeacherPortalController::class, 'examinations']);
        Route::get('examinations/{examPaper}/candidates', [TeacherPortalController::class, 'examinationCandidates'])->whereNumber('examPaper');
        Route::put('examinations/{examPaper}/marks', [TeacherPortalController::class, 'saveExaminationMarks'])->whereNumber('examPaper');
    });

    // Phase 10 & Stage 9: Timetable, Rooms, Availability & Publication
    Route::apiResource('timetable/rooms', RoomController::class);
    Route::get('timetable/lookups', [TimetableController::class, 'lookups']);
    Route::get('timetable/entries', [TimetableController::class, 'index']);
    Route::post('timetable/entries', [TimetableController::class, 'store']);
    Route::post('timetable/check-conflicts', [TimetableController::class, 'checkConflicts']);
    Route::post('timetable/publish', [TimetableController::class, 'publish']);
    Route::post('timetable/unpublish', [TimetableController::class, 'unpublish']);
    Route::post('timetable/archive', [TimetableController::class, 'archive']);
    Route::put('timetable/entries/{timetableEntry}', [TimetableController::class, 'update'])->whereNumber('timetableEntry');
    Route::delete('timetable/entries/{timetableEntry}', [TimetableController::class, 'destroy'])->whereNumber('timetableEntry');
    Route::get('timetable/availabilities', [TimetableController::class, 'availabilitiesIndex']);
    Route::post('timetable/availabilities', [TimetableController::class, 'storeAvailability']);
    Route::delete('timetable/availabilities/{availability}', [TimetableController::class, 'destroyAvailability'])->whereNumber('availability');
    Route::get('student/my-timetable', [StudentTimetableController::class, 'index']);
    Route::get('teacher/my-timetable', [TeacherTimetableController::class, 'index']);

    // Phase 11 & Stage 9: Notifications, Preferences, Announcements & Communications
    Route::get('notifications', [NotificationController::class, 'index']);
    Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount']);
    Route::post('notifications/mark-all-as-read', [NotificationController::class, 'markAllAsRead']);
    Route::delete('notifications/clear-read', [NotificationController::class, 'clearRead']);
    Route::get('notifications/preferences', [NotificationController::class, 'preferences']);
    Route::put('notifications/preferences', [NotificationController::class, 'updatePreferences']);
    Route::get('notifications/announcements/active', [NotificationController::class, 'activeAnnouncements']);
    Route::get('notifications/{id}', [NotificationController::class, 'show']);
    Route::post('notifications/{id}/mark-as-read', [NotificationController::class, 'markAsRead']);
    Route::post('notifications/{id}/mark-as-unread', [NotificationController::class, 'markAsUnread']);
    Route::delete('notifications/{id}', [NotificationController::class, 'destroy']);

    Route::prefix('communications')->group(function () {
        Route::get('lookups', [NotificationManagementController::class, 'lookups']);
        Route::get('templates', [NotificationManagementController::class, 'templatesIndex']);
        Route::post('templates', [NotificationManagementController::class, 'storeTemplate']);
        Route::put('templates/{template}', [NotificationManagementController::class, 'updateTemplate'])->whereNumber('template');
        Route::delete('templates/{template}', [NotificationManagementController::class, 'destroyTemplate'])->whereNumber('template');
        Route::post('templates/{template}/preview', [NotificationManagementController::class, 'previewTemplate'])->whereNumber('template');
        Route::get('announcements', [NotificationManagementController::class, 'announcementsIndex']);
        Route::post('announcements', [NotificationManagementController::class, 'storeAnnouncement'])->middleware('throttle:20,1');
        Route::post('announcements/preview-recipients', [NotificationManagementController::class, 'previewAnnouncementRecipients']);
        Route::post('announcements/{announcement}/publish', [NotificationManagementController::class, 'publishAnnouncement'])->whereNumber('announcement')->middleware('throttle:15,1');
        Route::post('announcements/{announcement}/archive', [NotificationManagementController::class, 'archiveAnnouncement'])->whereNumber('announcement');
        Route::get('deliveries', [NotificationManagementController::class, 'deliveriesIndex']);
        Route::post('deliveries/{delivery}/retry', [NotificationManagementController::class, 'retryDelivery'])->whereNumber('delivery')->middleware('throttle:20,1');
    });

    Route::get('documents', [DocumentController::class, 'index']);
    Route::post('documents', [DocumentController::class, 'store'])->middleware('throttle:30,1');
    Route::get('documents/{document}/download', [DocumentController::class, 'download'])->whereNumber('document');
    Route::get('documents/{document}/preview', [DocumentController::class, 'preview'])->whereNumber('document');
    Route::post('documents/{document}/verify', [DocumentController::class, 'verify'])->whereNumber('document');
    Route::post('documents/{document}/reject', [DocumentController::class, 'reject'])->whereNumber('document');
    Route::post('documents/{document}/replace', [DocumentController::class, 'replace'])->whereNumber('document')->middleware('throttle:30,1');
    Route::delete('documents/{document}', [DocumentController::class, 'destroy'])->whereNumber('document');

    // Phase 12: Reporting & Analytics
    Route::get('reports/academic/performance/{unitId}', [ReportController::class, 'performance'])->whereNumber('unitId');
    Route::get('reports/academic/students/{studentId}/transcript', [ReportController::class, 'transcript'])->whereNumber('studentId');
    Route::get('reports/academic/students/{studentId}/transcript/export', [ReportController::class, 'exportTranscript'])->whereNumber('studentId')->middleware('throttle:30,1');
    Route::get('reports/academic/attendance-deficit', [ReportController::class, 'attendanceDeficit']);
    Route::get('reports/academic/attendance-deficit/export', [ReportController::class, 'exportAttendanceDeficit'])->middleware('throttle:30,1');
    Route::get('reports/finance/lookups', [ReportController::class, 'financeLookups']);
    Route::get('reports/finance/collection', [ReportController::class, 'feeCollection']);
    Route::get('reports/finance/defaulters', [ReportController::class, 'feeDefaulters']);
    Route::get('reports/finance/outstanding-balances', [ReportController::class, 'outstandingBalances']);
    Route::get('reports/finance/invoices', [ReportController::class, 'financeInvoices']);
    Route::get('reports/finance/payments', [ReportController::class, 'financePayments']);
    Route::get('reports/finance/allocations', [ReportController::class, 'financeAllocations']);
    Route::get('reports/finance/reconciliation', [ReportController::class, 'financeReconciliation']);
    Route::get('reports/finance/statements/{studentId}', [ReportController::class, 'studentStatement'])->whereNumber('studentId');
    Route::get('reports/finance/integrity-audit', [ReportController::class, 'financeIntegrityAudit']);
    Route::get('reports/finance/export/{reportType}', [ReportController::class, 'exportFinanceReport'])->middleware('throttle:30,1');
    Route::get('reports/admissions/enrollment-stats', [ReportController::class, 'enrollmentStats']);
    Route::get('reports/admissions/funnel', [ReportController::class, 'admissionsFunnel']);

    // Phase 9 & Stage 7: Admissions Management
    Route::get('admissions/lookups', [AdmissionApplicationController::class, 'lookups']);
    Route::get('admissions/applications', [AdmissionApplicationController::class, 'index']);
    Route::post('admissions/applications', [AdmissionApplicationController::class, 'storeStaff']);
    Route::get('admissions/applications/{application}', [AdmissionApplicationController::class, 'show'])->whereNumber('application');
    Route::put('admissions/applications/{application}', [AdmissionApplicationController::class, 'update'])->whereNumber('application');
    Route::post('admissions/applications/{application}/submit', [AdmissionApplicationController::class, 'submitDraft'])->whereNumber('application');
    Route::post('admissions/applications/{application}/start-review', [AdmissionApplicationController::class, 'startReview'])->whereNumber('application');
    Route::post('admissions/applications/{application}/request-documents', [AdmissionApplicationController::class, 'requestDocuments'])->whereNumber('application');
    Route::post('admissions/applications/{application}/decision', [AdmissionApplicationController::class, 'decide'])->whereNumber('application');
    Route::post('admissions/applications/{application}/accept', [AdmissionApplicationController::class, 'accept'])->whereNumber('application');
    Route::post('admissions/applications/{application}/convert', [AdmissionApplicationController::class, 'convert'])->whereNumber('application');
    Route::post('admissions/applications/{application}/documents', [AdmissionApplicationController::class, 'uploadDocument'])->whereNumber('application')->middleware('throttle:30,1');
    Route::post('admissions/applications/{application}/documents/{document}/verify', [AdmissionApplicationController::class, 'verifyDocument'])->whereNumber(['application', 'document']);
    Route::post('admissions/applications/{application}/documents/{document}/reject', [AdmissionApplicationController::class, 'rejectDocument'])->whereNumber(['application', 'document']);
    Route::post('admissions/applications/{id}/review', [AdmissionApplicationController::class, 'review'])->whereNumber('id');

    // Stage 6.1: Finance Foundation & Fee Structures
    Route::get('finance/overview', [FinanceController::class, 'overview']);
    Route::get('finance/lookups', [FeeStructureController::class, 'lookups']);

    Route::get('finance/fee-structures', [FeeStructureController::class, 'index']);
    Route::post('finance/fee-structures', [FeeStructureController::class, 'store']);
    Route::get('finance/fee-structures/{feeStructure}', [FeeStructureController::class, 'show'])->whereNumber('feeStructure');
    Route::put('finance/fee-structures/{feeStructure}', [FeeStructureController::class, 'update'])->whereNumber('feeStructure');
    Route::patch('finance/fee-structures/{feeStructure}/status', [FeeStructureController::class, 'updateStatus'])->whereNumber('feeStructure');
    Route::delete('finance/fee-structures/{feeStructure}', [FeeStructureController::class, 'destroy'])->whereNumber('feeStructure');

    Route::get('finance/student-accounts', [StudentAccountController::class, 'index']);
    Route::get('finance/student-accounts/candidates', [StudentAccountController::class, 'candidates']);
    Route::post('finance/student-accounts/provision', [StudentAccountController::class, 'provision']);
    Route::get('finance/student-account/{studentId}', [StudentAccountController::class, 'show'])->whereNumber('studentId');
    Route::get('finance/student-account/{studentId}/ledger', [StudentAccountController::class, 'ledger'])->whereNumber('studentId');
    Route::get('finance/student-account/{studentId}/statement', [StudentAccountController::class, 'statement'])->whereNumber('studentId');
    Route::post('finance/student-account/{studentId}/recalculate', [StudentAccountController::class, 'recalculate'])->whereNumber('studentId');
    Route::patch('finance/student-account/{studentId}/status', [StudentAccountController::class, 'updateStatus'])->whereNumber('studentId');

    // Stage 6.2: Student Invoices & Fee Charging
    Route::get('finance/invoices', [InvoiceController::class, 'index']);
    Route::get('finance/invoices/lookups', [InvoiceController::class, 'lookups']);
    Route::post('finance/invoices/preview', [InvoiceController::class, 'preview']);
    Route::post('finance/invoices/generate', [InvoiceController::class, 'generate']);
    Route::post('finance/invoices/generate-bulk', [InvoiceController::class, 'generateBulk']);
    Route::post('finance/invoices/sync-overdue', [InvoiceController::class, 'syncOverdue']);
    Route::get('finance/invoices/{invoice}', [InvoiceController::class, 'show'])->whereNumber('invoice');
    Route::put('finance/invoices/{invoice}', [InvoiceController::class, 'update'])->whereNumber('invoice');
    Route::post('finance/invoices/{invoice}/issue', [InvoiceController::class, 'issue'])->whereNumber('invoice');
    Route::post('finance/invoices/{invoice}/cancel', [InvoiceController::class, 'cancel'])->whereNumber('invoice');
    Route::get('finance/invoices/{invoice}/payments', [PaymentController::class, 'invoicePayments'])->whereNumber('invoice');

    // Stage 6.3: Payment Recording & Invoice Allocation
    Route::get('finance/payments', [PaymentController::class, 'index']);
    Route::get('finance/payments/lookups', [PaymentController::class, 'lookups']);
    Route::get('finance/payments/student-open-invoices/{studentId}', [PaymentController::class, 'studentOpenInvoices'])->whereNumber('studentId');
    Route::post('finance/payments/record', [PaymentController::class, 'record']);
    Route::get('finance/payments/{payment}', [PaymentController::class, 'show'])->whereNumber('payment');
    Route::post('finance/payments/{payment}/allocate', [PaymentController::class, 'allocate'])->whereNumber('payment');
    Route::get('finance/payments/{payment}/receipt', [PaymentController::class, 'receipt'])->whereNumber('payment');
    Route::get('finance/student-account/{studentId}/payments', [PaymentController::class, 'studentPayments'])->whereNumber('studentId');

    // Stage 6.5: M-Pesa Integration, Bank CSV Imports & Reconciliation
    Route::get('finance/integrations/status', [FinanceIntegrationController::class, 'status']);
    Route::get('finance/mpesa/transactions', [FinanceIntegrationController::class, 'mpesaIndex']);
    Route::post('finance/mpesa/stk-push', [FinanceIntegrationController::class, 'initiateMpesaStk']);
    Route::post('finance/mpesa/{mpesaTransaction}/query', [FinanceIntegrationController::class, 'queryMpesaStatus'])->whereNumber('mpesaTransaction');
    Route::get('finance/bank-imports', [FinanceIntegrationController::class, 'bankImportsIndex']);
    Route::post('finance/bank-imports', [FinanceIntegrationController::class, 'importBankCsv']);
    Route::get('finance/bank-imports/{bankImport}', [FinanceIntegrationController::class, 'bankImportShow'])->whereNumber('bankImport');
    Route::get('finance/reconciliation/queue', [FinanceIntegrationController::class, 'reconciliationQueue']);
    Route::post('finance/reconciliation/bank/{line}', [FinanceIntegrationController::class, 'reconcileBankLine'])->whereNumber('line');
    Route::post('finance/reconciliation/mpesa/{mpesaTransaction}', [FinanceIntegrationController::class, 'reconcileMpesaTransaction'])->whereNumber('mpesaTransaction');

    // Legacy Phase 8 endpoints preserved cleanly
    Route::post('finance/invoices', [StudentAccountController::class, 'billStudent']);
    Route::post('finance/payments', [PaymentController::class, 'store']);
});
