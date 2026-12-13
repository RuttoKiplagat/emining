<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\PaymentMethod;
use App\Models\AcademicYear;
use App\Models\AdmissionApplication;
use App\Models\Assessment;
use App\Models\AssessmentScore;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\AuditLog;
use App\Models\BankStatementLine;
use App\Models\ClassGroup;
use App\Models\Department;
use App\Models\ExamPaper;
use App\Models\Intake;
use App\Models\Invoice;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\Program;
use App\Models\Role;
use App\Models\Semester;
use App\Models\Setting;
use App\Models\StudentAccount;
use App\Models\StudentEnrollment;
use App\Models\StudentProfile;
use App\Models\StudentSemesterSummary;
use App\Models\StudentUnitResult;
use App\Models\TeacherAssignment;
use App\Models\TeacherProfile;
use App\Models\TimetableEntry;
use App\Models\Unit;
use App\Models\UnitRegistration;
use App\Models\User;
use App\Support\Money;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;

class DashboardService
{
    private const ROLE_PRIORITY = [
        'super_admin',
        'admin',
        'registrar',
        'admissions_officer',
        'finance_officer',
        'teacher',
        'student',
    ];

    /**
     * Build a role- and permission-scoped dashboard payload strictly for the authenticated user.
     *
     * @return array<string, mixed>
     */
    public function getDashboardForUser(User $user): array
    {
        $user->loadMissing('roles:id,name,slug');
        $dashboardType = $this->resolveDashboardType($user);
        $primaryRole = $this->resolvePrimaryRole($user);

        $context = $this->getInstitutionalContext();
        $notifications = $this->getRecentUserNotifications($user, 5);

        $payload = match ($dashboardType) {
            'super_admin' => $this->buildSuperAdminDashboard($user),
            'admin' => $this->buildAdminDashboard($user),
            'registrar' => $this->buildRegistrarDashboard($user),
            'admissions_officer' => $this->buildAdmissionsDashboard($user),
            'finance_officer' => $this->buildFinanceDashboard($user),
            'teacher' => $this->buildTeacherDashboard($user),
            'student' => $this->buildStudentDashboard($user),
            default => $this->buildGeneralDashboard($user),
        };

        return array_merge([
            'dashboard_type' => $dashboardType,
            'role' => [
                'slug' => $primaryRole?->slug ?? 'user',
                'name' => $primaryRole?->name ?? 'User',
            ],
            'generated_at' => now()->toIso8601String(),
            'context' => $context,
            'notifications' => $notifications,
        ], $payload);
    }

    protected function resolveDashboardType(User $user): string
    {
        $slugs = $user->roles->pluck('slug')->all();

        foreach (self::ROLE_PRIORITY as $candidate) {
            if (in_array($candidate, $slugs, true)) {
                return $candidate;
            }
        }

        return 'general';
    }

    protected function resolvePrimaryRole(User $user): ?Role
    {
        foreach (self::ROLE_PRIORITY as $candidate) {
            $match = $user->roles->firstWhere('slug', $candidate);
            if ($match) {
                return $match;
            }
        }

        return $user->roles->first();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getInstitutionalContext(): array
    {
        $activeYear = AcademicYear::where('is_active', true)->latest('id')->first(['id', 'code', 'name']);
        $activeSemester = Semester::where('is_active', true)->latest('id')->first(['id', 'code', 'name']);
        $currencySetting = Setting::get('currency');

        return [
            'active_academic_year' => $activeYear ? [
                'id' => $activeYear->id,
                'code' => $activeYear->code,
                'name' => $activeYear->name,
            ] : null,
            'active_semester' => $activeSemester ? [
                'id' => $activeSemester->id,
                'code' => $activeSemester->code,
                'name' => $activeSemester->name,
            ] : null,
            'currency' => $currencySetting ?: 'KES',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getRecentUserNotifications(User $user, int $limit = 5): array
    {
        $recent = $user->notifications()
            ->latest()
            ->limit($limit)
            ->get()
            ->map(function (DatabaseNotification $n) {
                $data = is_array($n->data) ? $n->data : [];

                return [
                    'id' => $n->id,
                    'title' => $data['title'] ?? 'System Notification',
                    'message' => $data['message'] ?? '',
                    'category' => $data['category'] ?? 'system',
                    'action_url' => $data['action_url'] ?? null,
                    'is_read' => ! is_null($n->read_at),
                    'created_at' => $n->created_at?->toIso8601String(),
                ];
            })
            ->values()
            ->all();

        return [
            'unread_count' => $user->unreadNotifications()->count(),
            'recent' => $recent,
        ];
    }

    /**
     * 1. Super Admin Dashboard — system-wide governance, user accounts, academic & audit overview.
     *
     * @return array<string, mixed>
     */
    protected function buildSuperAdminDashboard(User $user): array
    {
        $nowStr = now()->toDateTimeString();
        $userAgg = User::query()->selectRaw(
            'COUNT(*) as total_users, '
            .'SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active_users, '
            .'SUM(CASE WHEN is_active = 0 THEN 1 ELSE 0 END) as inactive_users, '
            .'SUM(CASE WHEN locked_until IS NOT NULL AND locked_until > ? THEN 1 ELSE 0 END) as locked_users, '
            .'SUM(CASE WHEN is_active = 1 AND (locked_until IS NULL OR locked_until <= ?) THEN 1 ELSE 0 END) as active_unlocked_users',
            [$nowStr, $nowStr]
        )->first();

        $totalUsers = (int) ($userAgg->total_users ?? 0);
        $activeUsers = (int) ($userAgg->active_users ?? 0);
        $inactiveUsers = (int) ($userAgg->inactive_users ?? 0);
        $lockedUsers = (int) ($userAgg->locked_users ?? 0);
        $activeUnlockedUsers = (int) ($userAgg->active_unlocked_users ?? 0);

        $studentCounts = StudentProfile::select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();
        $totalStudents = array_sum(array_map('intval', $studentCounts));
        $activeStudents = (int) ($studentCounts['active'] ?? 0);

        $teacherCounts = TeacherProfile::select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();
        $totalTeachers = array_sum(array_map('intval', $teacherCounts));
        $activeTeachers = (int) ($teacherCounts['active'] ?? 0);

        $staffRoleSlugs = ['super_admin', 'admin', 'registrar', 'admissions_officer', 'finance_officer'];
        $totalAdminStaff = User::whereHas('roles', fn ($q) => $q->whereIn('slug', $staffRoleSlugs))->count();

        $totalDepartments = Department::count();
        $totalPrograms = Program::count();
        $totalUnits = Unit::count();
        $totalClasses = ClassGroup::count();
        $totalRoles = Role::count();
        $totalRegistrations = UnitRegistration::count();
        $pendingApplications = AdmissionApplication::whereIn('status', ['pending', 'submitted', 'under_review', 'documents_required'])->count();
        $auditLogs7d = AuditLog::where('created_at', '>=', now()->subDays(7))->count();

        $usersByRole = Role::withCount('users')
            ->orderByDesc('users_count')
            ->get(['id', 'name', 'slug'])
            ->map(fn (Role $r) => [
                'label' => $r->name,
                'slug' => $r->slug,
                'count' => (int) $r->users_count,
            ])
            ->values()
            ->all();

        $recentAuditLogs = AuditLog::with('user:id,name,username')
            ->recent()
            ->limit(8)
            ->get()
            ->map(fn (AuditLog $log) => [
                'id' => $log->id,
                'action' => $log->action,
                'user_name' => $log->user?->name ?? 'System',
                'username' => $log->user?->username,
                'model' => $log->auditable_type ? class_basename($log->auditable_type) : 'System',
                'description' => $log->description,
                'created_at' => $log->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        $recentUsers = User::with('roles:id,name,slug')
            ->latest()
            ->limit(6)
            ->get(['id', 'name', 'username', 'email', 'is_active', 'created_at'])
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name ?: $u->username,
                'username' => $u->username,
                'email' => $u->email,
                'is_active' => (bool) $u->is_active,
                'roles' => $u->roles->pluck('name')->values()->all(),
                'created_at' => $u->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return [
            'summary' => [
                'total_users' => $totalUsers,
                'active_users' => $activeUsers,
                'inactive_users' => $inactiveUsers,
                'locked_users' => $lockedUsers,
                'total_students' => $totalStudents,
                'active_students' => $activeStudents,
                'total_teachers' => $totalTeachers,
                'active_teachers' => $activeTeachers,
                'total_admin_staff' => $totalAdminStaff,
                'total_departments' => $totalDepartments,
                'total_programs' => $totalPrograms,
                'total_units' => $totalUnits,
                'total_classes' => $totalClasses,
                'total_roles' => $totalRoles,
                'total_registrations' => $totalRegistrations,
                'pending_applications' => $pendingApplications,
                'audit_logs_7d' => $auditLogs7d,
            ],
            'charts' => [
                'users_by_role' => $usersByRole,
                'account_status' => [
                    ['label' => 'Active', 'value' => $activeUnlockedUsers, 'color' => '#10b981'],
                    ['label' => 'Inactive', 'value' => $inactiveUsers, 'color' => '#9ca3af'],
                    ['label' => 'Locked', 'value' => $lockedUsers, 'color' => '#ef4444'],
                ],
                'academic_overview' => [
                    ['label' => 'Departments', 'count' => $totalDepartments],
                    ['label' => 'Programs', 'count' => $totalPrograms],
                    ['label' => 'Units', 'count' => $totalUnits],
                    ['label' => 'Classes', 'count' => $totalClasses],
                ],
            ],
            'lists' => [
                'recent_audit_logs' => $recentAuditLogs,
                'recent_users' => $recentUsers,
            ],
        ];
    }

    /**
     * 2. Admin Dashboard — institutional statistics, departments, programs, academic & admin activity.
     *
     * @return array<string, mixed>
     */
    protected function buildAdminDashboard(User $user): array
    {
        $totalStudents = StudentProfile::count();
        $activeStudents = StudentProfile::where('status', 'active')->count();
        $totalTeachers = TeacherProfile::count();

        $staffSlugs = ['admin', 'registrar', 'admissions_officer', 'finance_officer', 'teacher'];
        $totalStaff = User::whereHas('roles', fn ($q) => $q->whereIn('slug', $staffSlugs))->count();

        $totalDepartments = Department::count();
        $activeDepartments = Department::where('is_active', true)->count();
        $totalPrograms = Program::count();
        $totalUnits = Unit::count();
        $activeIntakes = Intake::where('is_active', true)->count();
        $totalRegistrations = UnitRegistration::count();
        $pendingRegistrations = UnitRegistration::where('status', 'submitted')->count();
        $pendingApplications = AdmissionApplication::whereIn('status', ['pending', 'submitted', 'under_review', 'documents_required'])->count();

        $departmentsOverview = Department::withCount(['programs', 'units'])
            ->orderByDesc('programs_count')
            ->limit(8)
            ->get(['id', 'code', 'name', 'is_active'])
            ->map(fn (Department $d) => [
                'id' => $d->id,
                'code' => $d->code,
                'name' => $d->name,
                'is_active' => (bool) $d->is_active,
                'programs_count' => (int) $d->programs_count,
                'units_count' => (int) $d->units_count,
            ])
            ->values()
            ->all();

        $programStats = Program::with('department:id,code,name')
            ->withCount('studentProfiles')
            ->orderByDesc('student_profiles_count')
            ->limit(8)
            ->get(['id', 'department_id', 'code', 'name', 'level', 'is_active'])
            ->map(fn (Program $p) => [
                'id' => $p->id,
                'code' => $p->code,
                'name' => $p->name,
                'level' => $p->level,
                'department' => $p->department?->name ?? 'Unassigned',
                'students_count' => (int) $p->student_profiles_count,
            ])
            ->values()
            ->all();

        $recentActivities = [];
        if ($user->hasPermission('audit.view')) {
            $recentActivities = AuditLog::with('user:id,name,username')
                ->recent()
                ->limit(8)
                ->get()
                ->map(fn (AuditLog $log) => [
                    'id' => $log->id,
                    'action' => $log->action,
                    'user_name' => $log->user?->name ?? 'System',
                    'model' => $log->auditable_type ? class_basename($log->auditable_type) : 'System',
                    'description' => $log->description,
                    'created_at' => $log->created_at?->toIso8601String(),
                ])
                ->values()
                ->all();
        }

        return [
            'summary' => [
                'total_students' => $totalStudents,
                'active_students' => $activeStudents,
                'total_staff' => $totalStaff,
                'total_teachers' => $totalTeachers,
                'total_departments' => $totalDepartments,
                'active_departments' => $activeDepartments,
                'total_programs' => $totalPrograms,
                'total_units' => $totalUnits,
                'active_intakes' => $activeIntakes,
                'total_registrations' => $totalRegistrations,
                'pending_registrations' => $pendingRegistrations,
                'pending_applications' => $pendingApplications,
            ],
            'charts' => [
                'departments_overview' => array_map(fn ($d) => [
                    'label' => $d['code'].' — '.$d['name'],
                    'count' => $d['programs_count'],
                    'secondary' => $d['units_count'].' units',
                ], $departmentsOverview),
                'programs_enrollment' => array_map(fn ($p) => [
                    'label' => $p['code'].' — '.$p['name'],
                    'count' => $p['students_count'],
                ], $programStats),
            ],
            'lists' => [
                'departments_summary' => $departmentsOverview,
                'program_statistics' => $programStats,
                'recent_admin_activities' => $recentActivities,
            ],
        ];
    }

    /**
     * 3. Registrar Dashboard — student enrollments, departments/programs, unit registrations.
     *
     * @return array<string, mixed>
     */
    protected function buildRegistrarDashboard(User $user): array
    {
        $statusCounts = StudentProfile::select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();
        $totalStudents = array_sum(array_map('intval', $statusCounts));
        $activeStudents = (int) ($statusCounts['active'] ?? 0);
        $totalDepartments = Department::count();
        $totalPrograms = Program::count();
        $totalUnits = Unit::count();

        $regCounts = UnitRegistration::select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();
        $totalRegistrations = array_sum(array_map('intval', $regCounts));
        $draftRegistrations = (int) ($regCounts['draft'] ?? 0);
        $pendingRegistrations = (int) ($regCounts['submitted'] ?? 0);
        $approvedRegistrations = (int) ($regCounts['approved'] ?? 0);
        $rejectedRegistrations = (int) ($regCounts['rejected'] ?? 0);

        $enrollmentByStatus = [
            ['label' => 'Active', 'value' => (int) ($statusCounts['active'] ?? 0), 'color' => '#10b981'],
            ['label' => 'Deferred', 'value' => (int) ($statusCounts['deferred'] ?? 0), 'color' => '#6366f1'],
            ['label' => 'Suspended', 'value' => (int) ($statusCounts['suspended'] ?? 0), 'color' => '#f59e0b'],
            ['label' => 'Graduated', 'value' => (int) ($statusCounts['graduated'] ?? 0), 'color' => '#0ea5e9'],
            ['label' => 'Withdrawn', 'value' => (int) ($statusCounts['withdrawn'] ?? 0), 'color' => '#ef4444'],
        ];

        $programsEnrollment = Program::with('department:id,code,name')
            ->withCount('studentProfiles')
            ->orderByDesc('student_profiles_count')
            ->limit(8)
            ->get(['id', 'department_id', 'code', 'name', 'level'])
            ->map(fn (Program $p) => [
                'id' => $p->id,
                'code' => $p->code,
                'name' => $p->name,
                'level' => $p->level,
                'department' => $p->department?->name ?? 'Unassigned',
                'students_count' => (int) $p->student_profiles_count,
            ])
            ->values()
            ->all();

        $departmentsSummary = Department::withCount(['programs', 'units'])
            ->orderBy('name')
            ->limit(8)
            ->get(['id', 'code', 'name'])
            ->map(fn (Department $d) => [
                'id' => $d->id,
                'code' => $d->code,
                'name' => $d->name,
                'programs_count' => (int) $d->programs_count,
                'units_count' => (int) $d->units_count,
            ])
            ->values()
            ->all();

        $mapRegistration = fn (UnitRegistration $reg) => [
            'id' => $reg->id,
            'student_name' => trim(($reg->studentProfile?->first_name ?? '').' '.($reg->studentProfile?->last_name ?? '')) ?: 'Unknown Student',
            'admission_number' => $reg->studentProfile?->admission_number ?? 'N/A',
            'semester' => $reg->semester?->name ?? 'N/A',
            'academic_year' => $reg->academicYear?->name ?? 'N/A',
            'units_count' => (int) $reg->items_count,
            'status' => $reg->status,
            'submitted_at' => $reg->submitted_at?->toIso8601String(),
            'approved_at' => $reg->approved_at?->toIso8601String(),
            'updated_at' => $reg->updated_at?->toIso8601String(),
        ];

        $pendingItems = UnitRegistration::with(['studentProfile:id,first_name,last_name,admission_number', 'semester:id,name', 'academicYear:id,name'])
            ->withCount('items')
            ->where('status', 'submitted')
            ->latest('submitted_at')
            ->limit(8)
            ->get()
            ->map($mapRegistration)
            ->values()
            ->all();

        $recentRegistrations = UnitRegistration::with(['studentProfile:id,first_name,last_name,admission_number', 'semester:id,name', 'academicYear:id,name'])
            ->withCount('items')
            ->latest('updated_at')
            ->limit(8)
            ->get()
            ->map($mapRegistration)
            ->values()
            ->all();

        return [
            'summary' => [
                'total_registered_students' => $totalStudents,
                'active_students' => $activeStudents,
                'total_departments' => $totalDepartments,
                'total_programs' => $totalPrograms,
                'total_units' => $totalUnits,
                'total_registrations' => $totalRegistrations,
                'draft_registrations' => $draftRegistrations,
                'pending_registrations' => $pendingRegistrations,
                'approved_registrations' => $approvedRegistrations,
                'rejected_registrations' => $rejectedRegistrations,
            ],
            'charts' => [
                'enrollment_by_status' => $enrollmentByStatus,
                'registrations_by_status' => [
                    ['label' => 'Pending Review', 'count' => $pendingRegistrations],
                    ['label' => 'Approved', 'count' => $approvedRegistrations],
                    ['label' => 'Draft', 'count' => $draftRegistrations],
                    ['label' => 'Rejected', 'count' => $rejectedRegistrations],
                ],
                'programs_enrollment' => array_map(fn ($p) => [
                    'label' => $p['code'].' — '.$p['name'],
                    'count' => $p['students_count'],
                ], $programsEnrollment),
            ],
            'lists' => [
                'pending_registrations' => $pendingItems,
                'recent_registrations' => $recentRegistrations,
                'departments_summary' => $departmentsSummary,
                'programs_summary' => $programsEnrollment,
            ],
        ];
    }

    /**
     * 4. Admissions Officer Dashboard — applications funnel, pending/approved/rejected, recent queue.
     *
     * @return array<string, mixed>
     */
    protected function buildAdmissionsDashboard(User $user): array
    {
        $canViewAdmissions = $user->isSuperAdmin() || $user->hasPermission('admissions.view');

        if (! $canViewAdmissions) {
            return array_merge(['dashboard_type' => 'general'], $this->buildGeneralDashboard($user));
        }

        $appCounts = AdmissionApplication::select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        $totalApps = array_sum(array_map('intval', $appCounts));
        $draftApps = (int) ($appCounts['draft'] ?? 0);
        $newPendingApps = (int) ($appCounts['pending'] ?? 0) + (int) ($appCounts['submitted'] ?? 0);
        $underReviewApps = (int) ($appCounts['under_review'] ?? 0);
        $docsRequiredApps = (int) ($appCounts['documents_required'] ?? 0);
        $pendingApps = $newPendingApps + $underReviewApps + $docsRequiredApps;
        $acceptedApps = (int) ($appCounts['accepted'] ?? 0);
        $enrolledApps = (int) ($appCounts['enrolled'] ?? 0);
        $approvedApps = (int) ($appCounts['approved'] ?? 0) + $acceptedApps + $enrolledApps;
        $rejectedApps = (int) ($appCounts['rejected'] ?? 0);

        $decided = $approvedApps + $rejectedApps;
        $approvalRate = $decided > 0 ? round(($approvedApps / $decided) * 100, 1) : 0.0;

        $activeIntakes = Intake::where('is_active', true)->count();
        $activePrograms = Program::where('is_active', true)->count();

        $appRowsByProgram = AdmissionApplication::select('program_id', DB::raw('COUNT(*) as total'))
            ->groupBy('program_id')
            ->orderByDesc('total')
            ->limit(8)
            ->get();

        $programIds = $appRowsByProgram->pluck('program_id')->filter()->unique()->values()->all();
        $programsMap = empty($programIds)
            ? collect()
            : Program::whereIn('id', $programIds)->get(['id', 'code', 'name'])->keyBy('id');

        $applicationsByProgram = $appRowsByProgram
            ->map(function ($row) use ($programsMap) {
                $program = $programsMap->get($row->program_id);

                return [
                    'label' => $program ? "{$program->code} — {$program->name}" : 'Unknown Program',
                    'count' => (int) $row->total,
                ];
            })
            ->values()
            ->all();

        $recentApplications = AdmissionApplication::with(['program:id,code,name', 'intake:id,name'])
            ->latest('created_at')
            ->limit(10)
            ->get()
            ->map(fn (AdmissionApplication $app) => [
                'id' => $app->id,
                'reference_number' => $app->reference_number,
                'applicant_name' => trim($app->first_name.' '.$app->last_name),
                'email' => $app->email,
                'phone' => $app->phone,
                'program' => $app->program ? "{$app->program->code} — {$app->program->name}" : 'N/A',
                'intake' => $app->intake?->name ?? 'N/A',
                'status' => $app->status,
                'application_date' => ($app->application_date ?? $app->created_at)?->toIso8601String(),
                'review_date' => $app->review_date?->toIso8601String(),
            ])
            ->values()
            ->all();

        $intakeSummary = Intake::withCount('admissionApplications')
            ->where('is_active', true)
            ->orderByDesc('start_date')
            ->limit(6)
            ->get(['id', 'name', 'start_date', 'end_date'])
            ->map(fn (Intake $intake) => [
                'id' => $intake->id,
                'name' => $intake->name,
                'start_date' => $intake->start_date?->format('Y-m-d'),
                'applications_count' => (int) $intake->admission_applications_count,
            ])
            ->values()
            ->all();

        return [
            'summary' => [
                'total_applications' => $totalApps,
                'draft_applications' => $draftApps,
                'pending_applications' => $pendingApps,
                'new_applications' => $newPendingApps,
                'under_review_applications' => $underReviewApps,
                'documents_required_applications' => $docsRequiredApps,
                'approved_applications' => $approvedApps,
                'accepted_applications' => $acceptedApps,
                'enrolled_applications' => $enrolledApps,
                'rejected_applications' => $rejectedApps,
                'approval_rate' => $approvalRate,
                'active_intakes' => $activeIntakes,
                'active_programs' => $activePrograms,
            ],
            'charts' => [
                'application_funnel' => array_values(array_filter([
                    $draftApps > 0 ? ['label' => 'Draft', 'value' => $draftApps, 'color' => '#9ca3af'] : null,
                    ['label' => 'Submitted', 'value' => $newPendingApps, 'color' => '#6366f1'],
                    ['label' => 'Under Review / Docs', 'value' => $underReviewApps + $docsRequiredApps, 'color' => '#f59e0b'],
                    ['label' => 'Approved / Enrolled', 'value' => $approvedApps, 'color' => '#10b981'],
                    ['label' => 'Rejected', 'value' => $rejectedApps, 'color' => '#ef4444'],
                ])),
                'applications_by_program' => $applicationsByProgram,
            ],
            'lists' => [
                'recent_applications' => $recentApplications,
                'intake_summary' => $intakeSummary,
            ],
        ];
    }

    /**
     * 5. Finance Officer Dashboard — billed, collected, balances, payment methods, recent ledger activity.
     *
     * @return array<string, mixed>
     */
    protected function buildFinanceDashboard(User $user): array
    {
        $canViewFinance = $user->isSuperAdmin() || $user->hasPermission('finance.view_all');

        if (! $canViewFinance) {
            return array_merge(['dashboard_type' => 'general'], $this->buildGeneralDashboard($user));
        }

        $activeInvoices = Invoice::query()
            ->whereNotIn('status', ['draft', 'cancelled'])
            ->get(['id', 'status', 'amount', 'amount_paid']);

        $totalBilledStr = '0.00';
        $unpaidInvoices = 0;
        $partialInvoices = 0;
        $paidInvoices = 0;
        foreach ($activeInvoices as $inv) {
            $totalBilledStr = Money::add($totalBilledStr, $inv->amount ?? '0.00');
            if ($inv->status === 'paid') {
                $paidInvoices++;
            } elseif (in_array($inv->status, ['partial', 'partially_paid'], true)) {
                $partialInvoices++;
            } else {
                $unpaidInvoices++;
            }
        }
        $totalInvoices = $activeInvoices->count();

        $completedPayments = Payment::query()
            ->where('status', 'completed')
            ->withCount('allocations')
            ->get(['id', 'invoice_id', 'amount', 'allocated_amount', 'unallocated_amount', 'payment_date']);

        $totalCollectedStr = '0.00';
        $totalUnallocatedStr = '0.00';
        $paymentsThisMonthStr = '0.00';
        $monthStart = now()->startOfMonth()->toDateString();
        $monthEnd = now()->endOfMonth()->toDateString();

        foreach ($completedPayments as $pmt) {
            $amtStr = Money::fromDecimalString($pmt->amount ?? '0.00');
            $allocStr = Money::fromDecimalString($pmt->allocated_amount ?? '0.00');
            $hasAlloc = (int) ($pmt->allocations_count ?? 0) > 0;

            if (! $hasAlloc && ! Money::isPositive($allocStr) && $pmt->invoice_id === null && ! Money::isPositive($pmt->unallocated_amount ?? '0.00')) {
                $unallocStr = $amtStr;
            } elseif ($pmt->unallocated_amount !== null && (Money::isPositive($pmt->unallocated_amount) || Money::isPositive($allocStr) || $pmt->invoice_id !== null)) {
                $unallocStr = Money::fromDecimalString($pmt->unallocated_amount);
            } else {
                $unallocStr = Money::maxZero(Money::sub($amtStr, $allocStr));
            }

            $totalCollectedStr = Money::add($totalCollectedStr, $amtStr);
            $totalUnallocatedStr = Money::add($totalUnallocatedStr, $unallocStr);

            $pDateStr = $pmt->payment_date?->format('Y-m-d');
            if ($pDateStr !== null && $pDateStr >= $monthStart && $pDateStr <= $monthEnd) {
                $paymentsThisMonthStr = Money::add($paymentsThisMonthStr, $amtStr);
            }
        }

        $totalPayments = $completedPayments->count();

        $accounts = StudentAccount::query()->get(['id', 'balance', 'credit_balance']);
        $outstandingStr = '0.00';
        $totalCreditStr = '0.00';
        $studentsWithBalance = 0;

        foreach ($accounts as $acct) {
            $balStr = Money::fromDecimalString($acct->balance ?? '0.00');
            $credStr = Money::fromDecimalString($acct->credit_balance ?? '0.00');
            if (Money::isPositive($balStr)) {
                $outstandingStr = Money::add($outstandingStr, $balStr);
                $studentsWithBalance++;
            }
            if (Money::isPositive($credStr)) {
                $totalCreditStr = Money::add($totalCreditStr, $credStr);
            }
        }

        // Fallback if invoices exist before StudentAccount sync
        if (! Money::isPositive($outstandingStr) && Money::compare($totalBilledStr, $totalCollectedStr) > 0) {
            $outstandingStr = Money::maxZero(Money::sub($totalBilledStr, $totalCollectedStr));
        }

        $totalBilled = Money::toFloat($totalBilledStr);
        $totalCollected = Money::toFloat($totalCollectedStr);
        $outstandingBalance = Money::toFloat($outstandingStr);
        $paymentsThisMonth = Money::toFloat($paymentsThisMonthStr);

        $collectionRate = $totalBilled > 0 ? round(min(100.0, ($totalCollected / $totalBilled) * 100), 1) : 0.0;

        $methodLabels = [
            'm-pesa' => 'M-Pesa',
            'bank' => 'Bank Transfer',
            'cash' => 'Cash',
            'card' => 'Card',
            'waiver' => 'Waiver / Bursary',
        ];

        $paymentsByMethod = Payment::select(
            'payment_method',
            DB::raw('COUNT(*) as tx_count'),
            DB::raw('SUM(amount) as total_amount')
        )
            ->where('status', 'completed')
            ->groupBy('payment_method')
            ->orderByDesc('total_amount')
            ->get()
            ->map(fn ($row) => [
                'method' => $row->payment_method,
                'label' => PaymentMethod::tryFrom((string) $row->payment_method)?->label()
                    ?? ($methodLabels[$row->payment_method] ?? ucfirst(str_replace('_', ' ', (string) $row->payment_method))),
                'count' => (int) $row->tx_count,
                'amount' => Money::toFloat($row->total_amount ?? '0.00'),
            ])
            ->values()
            ->all();

        $recentTransactions = Payment::with(['student:id,first_name,last_name,admission_number'])
            ->where('status', 'completed')
            ->latest('payment_date')
            ->latest('id')
            ->limit(10)
            ->get()
            ->map(fn (Payment $p) => [
                'id' => $p->id,
                'receipt_number' => $p->receipt_number,
                'reference_number' => $p->reference_number,
                'student_name' => $p->student_name_snapshot ?: (trim(($p->student?->first_name ?? '').' '.($p->student?->last_name ?? '')) ?: 'Unknown Student'),
                'admission_number' => $p->admission_number_snapshot ?: ($p->student?->admission_number ?? 'N/A'),
                'amount' => Money::toFloat($p->amount ?? '0.00'),
                'payment_method' => $p->methodLabel(),
                'status' => $p->status,
                'payment_date' => $p->payment_date?->toIso8601String(),
            ])
            ->values()
            ->all();

        $recentInvoices = Invoice::with(['student:id,first_name,last_name,admission_number'])
            ->whereNotIn('status', ['draft', 'cancelled'])
            ->latest('created_at')
            ->limit(8)
            ->get()
            ->map(function (Invoice $inv) {
                $amtStr = Money::fromDecimalString($inv->amount ?? '0.00');
                $paidStr = Money::fromDecimalString($inv->amount_paid ?? '0.00');
                $balStr = Money::maxZero(Money::sub($amtStr, $paidStr));

                return [
                    'id' => $inv->id,
                    'student_name' => trim(($inv->student?->first_name ?? '').' '.($inv->student?->last_name ?? '')) ?: 'Unknown Student',
                    'admission_number' => $inv->student?->admission_number ?? 'N/A',
                    'description' => $inv->description,
                    'amount' => Money::toFloat($amtStr),
                    'amount_paid' => Money::toFloat($paidStr),
                    'balance' => Money::toFloat($balStr),
                    'status' => $inv->status,
                    'due_date' => $inv->due_date?->format('Y-m-d'),
                ];
            })
            ->values()
            ->all();

        $reconciliationSummary = app(ReconciliationService::class)->getSummary();
        $reconciliationBacklog = (int) ($reconciliationSummary['action_required_total'] ?? 0);

        return [
            'summary' => [
                'total_billed' => Money::toFloat($totalBilledStr),
                'total_collected' => Money::toFloat($totalCollectedStr),
                'outstanding_balance' => Money::toFloat($outstandingStr),
                'total_credit' => Money::toFloat($totalCreditStr),
                'total_unallocated' => Money::toFloat($totalUnallocatedStr),
                'collection_rate' => $collectionRate,
                'total_invoices' => $totalInvoices,
                'unpaid_invoices' => $unpaidInvoices,
                'partial_invoices' => $partialInvoices,
                'paid_invoices' => $paidInvoices,
                'total_payments' => $totalPayments,
                'payments_this_month' => Money::toFloat($paymentsThisMonthStr),
                'students_with_balance' => $studentsWithBalance,
                'reconciliation_backlog' => $reconciliationBacklog,
            ],
            'charts' => [
                'payments_by_method' => $paymentsByMethod,
                'invoice_status' => [
                    ['label' => 'Paid', 'value' => $paidInvoices, 'color' => '#10b981'],
                    ['label' => 'Partial', 'value' => $partialInvoices, 'color' => '#f59e0b'],
                    ['label' => 'Unpaid', 'value' => $unpaidInvoices, 'color' => '#ef4444'],
                ],
            ],
            'lists' => [
                'recent_transactions' => $recentTransactions,
                'recent_invoices' => $recentInvoices,
            ],
        ];
    }

    /**
     * 6. Teacher Dashboard — strictly scoped to authenticated teacher's own assignments & classes.
     *
     * @return array<string, mixed>
     */
    protected function buildTeacherDashboard(User $user): array
    {
        $teacher = $user->teacherProfile()->with('departments:id,code,name')->first();

        if (! $teacher) {
            return [
                'has_profile' => false,
                'profile' => [
                    'employee_number' => $user->username,
                    'full_name' => $user->name ?: $user->username,
                    'departments' => [],
                ],
                'summary' => [
                    'assigned_classes_count' => 0,
                    'assigned_units_count' => 0,
                    'total_students' => 0,
                    'attendance_sessions_count' => 0,
                    'average_attendance_rate' => 0.0,
                    'pending_assessments_count' => 0,
                    'total_assessments_count' => 0,
                    'upcoming_exams_count' => 0,
                ],
                'charts' => [
                    'attendance_breakdown' => [],
                    'assessment_status' => [],
                ],
                'lists' => [
                    'assigned_classes' => [],
                    'upcoming_schedule' => [],
                    'pending_assessments' => [],
                    'recent_attendance_sessions' => [],
                    'upcoming_exams' => [],
                ],
            ];
        }

        $assignments = TeacherAssignment::with([
            'unit:id,code,name,credit_hours',
            'classGroup' => fn ($q) => $q->with('program:id,code,name')
                ->withCount(['students' => fn ($sq) => $sq->where('class_student.status', 'active')]),
            'semester:id,code,name',
        ])
            ->where('teacher_profile_id', $teacher->id)
            ->where('status', 'active')
            ->get();

        $assignmentIds = $assignments->pluck('id')->all();
        $classIds = $assignments->pluck('class_group_id')->unique()->filter()->values()->all();
        $unitIds = $assignments->pluck('unit_id')->unique()->filter()->values()->all();

        $totalStudents = empty($classIds)
            ? 0
            : (int) DB::table('class_student')
                ->join('student_profiles', 'student_profiles.id', '=', 'class_student.student_profile_id')
                ->whereIn('class_student.class_group_id', $classIds)
                ->where('class_student.status', 'active')
                ->whereNull('student_profiles.deleted_at')
                ->distinct('class_student.student_profile_id')
                ->count('class_student.student_profile_id');

        $sessionIds = empty($assignmentIds)
            ? []
            : AttendanceSession::whereIn('teacher_assignment_id', $assignmentIds)->pluck('id')->all();

        $attendanceCounts = empty($sessionIds)
            ? []
            : AttendanceRecord::select('status', DB::raw('COUNT(*) as total'))
                ->whereIn('attendance_session_id', $sessionIds)
                ->groupBy('status')
                ->pluck('total', 'status')
                ->all();

        $present = (int) ($attendanceCounts['present'] ?? 0);
        $late = (int) ($attendanceCounts['late'] ?? 0);
        $excused = (int) ($attendanceCounts['excused'] ?? 0);
        $absent = (int) ($attendanceCounts['absent'] ?? 0);
        $totalAttendanceRecords = $present + $late + $excused + $absent;
        $attendanceDenominator = $present + $late + $absent;
        $avgAttendanceRate = $attendanceDenominator > 0
            ? round((($present + $late) / $attendanceDenominator) * 100, 1)
            : ($totalAttendanceRecords > 0 ? 100.0 : 0.0);

        $assessmentStatusCounts = empty($assignmentIds)
            ? []
            : Assessment::whereIn('teacher_assignment_id', $assignmentIds)
                ->select('status', DB::raw('COUNT(*) as total'))
                ->groupBy('status')
                ->pluck('total', 'status')
                ->all();

        $totalAssessments = array_sum(array_map('intval', $assessmentStatusCounts));
        $draftAssessments = (int) ($assessmentStatusCounts['draft'] ?? 0);
        $publishedAssessments = (int) ($assessmentStatusCounts['published'] ?? 0);
        $lockedAssessments = (int) ($assessmentStatusCounts['locked'] ?? 0);
        $pendingAssessmentsCount = $draftAssessments + $publishedAssessments;

        $pendingAssessments = empty($assignmentIds)
            ? []
            : Assessment::with(['assessmentType:id,name', 'teacherAssignment.unit:id,code,name', 'teacherAssignment.classGroup:id,name'])
                ->withCount('scores')
                ->whereIn('teacher_assignment_id', $assignmentIds)
                ->whereIn('status', ['draft', 'published'])
                ->orderBy('due_date')
                ->limit(8)
                ->get()
                ->map(fn (Assessment $a) => [
                    'id' => $a->id,
                    'title' => $a->title,
                    'type' => $a->assessmentType?->name ?? 'Assessment',
                    'unit_code' => $a->teacherAssignment?->unit?->code ?? 'N/A',
                    'class_name' => $a->teacherAssignment?->classGroup?->name ?? 'N/A',
                    'due_date' => $a->due_date?->format('Y-m-d'),
                    'max_score' => (float) $a->max_score,
                    'status' => $a->status,
                    'scores_count' => (int) $a->scores_count,
                ])
                ->values()
                ->all();

        $recentSessions = empty($assignmentIds)
            ? []
            : AttendanceSession::with(['teacherAssignment.unit:id,code,name', 'teacherAssignment.classGroup:id,name'])
                ->withCount('records')
                ->whereIn('teacher_assignment_id', $assignmentIds)
                ->orderByDesc('session_date')
                ->orderByDesc('start_time')
                ->limit(6)
                ->get()
                ->map(fn (AttendanceSession $s) => [
                    'id' => $s->id,
                    'unit_code' => $s->teacherAssignment?->unit?->code ?? 'N/A',
                    'class_name' => $s->teacherAssignment?->classGroup?->name ?? 'N/A',
                    'session_date' => $s->session_date?->format('Y-m-d'),
                    'start_time' => $s->start_time,
                    'end_time' => $s->end_time,
                    'topic' => $s->topic,
                    'records_count' => (int) $s->records_count,
                ])
                ->values()
                ->all();

        $dayNames = [
            1 => 'Monday',
            2 => 'Tuesday',
            3 => 'Wednesday',
            4 => 'Thursday',
            5 => 'Friday',
            6 => 'Saturday',
            7 => 'Sunday',
        ];

        $upcomingSchedule = empty($assignmentIds)
            ? []
            : TimetableEntry::with(['room:id,name', 'teacherAssignment.unit:id,code,name', 'teacherAssignment.classGroup:id,name'])
                ->published()
                ->whereIn('teacher_assignment_id', $assignmentIds)
                ->orderBy('day_of_week')
                ->orderBy('start_time')
                ->limit(8)
                ->get()
                ->map(fn (TimetableEntry $entry) => [
                    'id' => $entry->id,
                    'day_of_week' => is_numeric($entry->day_of_week)
                        ? ($dayNames[(int) $entry->day_of_week] ?? (string) $entry->day_of_week)
                        : (string) $entry->day_of_week,
                    'start_time' => $entry->start_time,
                    'end_time' => $entry->end_time,
                    'type' => $entry->type,
                    'room' => $entry->room?->name ?? 'TBD',
                    'unit_code' => $entry->teacherAssignment?->unit?->code ?? 'N/A',
                    'unit_name' => $entry->teacherAssignment?->unit?->name ?? '',
                    'class_name' => $entry->teacherAssignment?->classGroup?->name ?? 'N/A',
                ])
                ->values()
                ->all();

        $assignmentTermPairs = $assignments
            ->map(fn (TeacherAssignment $a) => [(int) $a->unit_id, (int) $a->semester_id])
            ->unique(fn ($pair) => $pair[0].':'.$pair[1])
            ->values();

        $upcomingExams = ($assignmentTermPairs->isEmpty() && ! $teacher->id)
            ? []
            : ExamPaper::with(['unit:id,code,name', 'examPeriod:id,name,semester_id', 'room:id,name'])
                ->whereNotIn('status', ['draft', 'cancelled'])
                ->where(function ($q) use ($assignmentTermPairs, $teacher) {
                    if ($teacher->id) {
                        $q->where('invigilator_id', $teacher->id);
                    }
                    foreach ($assignmentTermPairs as [$uId, $semId]) {
                        $q->orWhere(function ($sub) use ($uId, $semId) {
                            $sub->where('unit_id', $uId)
                                ->whereHas('examPeriod', fn ($pq) => $pq->where('semester_id', $semId));
                        });
                    }
                })
                ->whereDate('exam_date', '>=', now()->toDateString())
                ->orderBy('exam_date')
                ->orderBy('start_time')
                ->limit(6)
                ->get()
                ->map(fn (ExamPaper $paper) => [
                    'id' => $paper->id,
                    'reference_number' => $paper->reference_number,
                    'unit_code' => $paper->unit?->code ?? 'N/A',
                    'unit_name' => $paper->unit?->name ?? '',
                    'exam_period' => $paper->examPeriod?->name ?? 'Examination',
                    'exam_date' => $paper->exam_date?->format('Y-m-d'),
                    'start_time' => $paper->start_time ? substr((string) $paper->start_time, 0, 5) : null,
                    'end_time' => $paper->end_time ? substr((string) $paper->end_time, 0, 5) : null,
                    'venue' => $paper->venue ?: $paper->room?->name,
                    'status' => $paper->status,
                ])
                ->values()
                ->all();

        $assignedClassesList = $assignments->map(fn (TeacherAssignment $a) => [
            'id' => $a->id,
            'class_name' => $a->classGroup?->name ?? 'N/A',
            'program' => $a->classGroup?->program?->name ?? 'N/A',
            'unit_code' => $a->unit?->code ?? 'N/A',
            'unit_name' => $a->unit?->name ?? 'N/A',
            'semester' => $a->semester?->name ?? 'N/A',
            'students_count' => (int) ($a->classGroup?->students_count ?? 0),
        ])->values()->all();

        return [
            'has_profile' => true,
            'profile' => [
                'employee_number' => $teacher->employee_number,
                'full_name' => trim($teacher->first_name.' '.$teacher->last_name),
                'departments' => $teacher->departments->pluck('name')->values()->all(),
            ],
            'summary' => [
                'assigned_classes_count' => count($classIds),
                'assigned_units_count' => count($unitIds),
                'total_students' => $totalStudents,
                'attendance_sessions_count' => count($sessionIds),
                'average_attendance_rate' => $avgAttendanceRate,
                'pending_assessments_count' => $pendingAssessmentsCount,
                'total_assessments_count' => $totalAssessments,
                'upcoming_exams_count' => $upcomingExamsCount,
            ],
            'charts' => [
                'attendance_breakdown' => [
                    ['label' => 'Present', 'value' => $present, 'color' => '#10b981'],
                    ['label' => 'Late', 'value' => $late, 'color' => '#f59e0b'],
                    ['label' => 'Excused', 'value' => $excused, 'color' => '#6366f1'],
                    ['label' => 'Absent', 'value' => $absent, 'color' => '#ef4444'],
                ],
                'assessment_status' => [
                    ['label' => 'Draft', 'count' => $draftAssessments],
                    ['label' => 'Published', 'count' => $publishedAssessments],
                    ['label' => 'Locked', 'count' => $lockedAssessments],
                ],
            ],
            'lists' => [
                'assigned_classes' => $assignedClassesList,
                'upcoming_schedule' => $upcomingSchedule,
                'pending_assessments' => $pendingAssessments,
                'recent_attendance_sessions' => $recentSessions,
                'upcoming_exams' => $upcomingExams,
            ],
        ];
    }

    /**
     * 7. Student Dashboard — strictly isolated to authenticated student's own academic & finance records.
     *
     * @return array<string, mixed>
     */
    protected function buildStudentDashboard(User $user): array
    {
        $student = $user->studentProfile()
            ->with(['program:id,code,name,level', 'intake:id,name'])
            ->first();

        if (! $student) {
            return [
                'has_profile' => false,
                'profile' => [
                    'admission_number' => $user->username,
                    'full_name' => $user->name ?: $user->username,
                    'program' => null,
                    'intake' => null,
                    'status' => 'active',
                ],
                'summary' => [
                    'registered_units_count' => 0,
                    'registration_status' => 'none',
                    'cumulative_gpa' => null,
                    'semester_gpa' => null,
                    'credits_earned' => 0.0,
                    'credits_attempted' => 0.0,
                    'academic_standing' => null,
                    'published_results_count' => 0,
                    'coursework_count' => 0,
                    'attendance_rate' => 0.0,
                    'sessions_attended' => 0,
                    'sessions_total' => 0,
                    'fee_billed' => 0.0,
                    'fee_paid' => 0.0,
                    'fee_balance' => 0.0,
                ],
                'charts' => [
                    'attendance_breakdown' => [],
                    'fee_progress' => [],
                ],
                'lists' => [
                    'registered_units' => [],
                    'recent_results' => [],
                    'recent_coursework' => [],
                    'recent_payments' => [],
                ],
            ];
        }

        // Prefer the latest approved registration (else latest draft/submitted/rejected registration)
        // in one query so unapproved registrations never mask or inflate official approved units.
        $latestRegistration = UnitRegistration::with(['items.unit:id,code,name,credit_hours', 'semester:id,name', 'academicYear:id,name'])
            ->where('student_profile_id', $student->id)
            ->orderByRaw("CASE WHEN status = 'approved' THEN 0 WHEN status = 'submitted' THEN 1 ELSE 2 END")
            ->latest('id')
            ->first();

        $activeItems = $latestRegistration
            ? $latestRegistration->items->filter(fn ($item) => strtolower((string) $item->status) !== 'dropped')
            : collect();

        $registeredUnits = $activeItems->map(fn ($item) => [
            'id' => $item->id,
            'unit_code' => $item->unit?->code ?? 'N/A',
            'unit_name' => $item->unit?->name ?? 'N/A',
            'credit_hours' => $item->unit?->credit_hours ?? 0,
            'status' => $item->status,
            'registration_status' => $latestRegistration?->status ?? 'none',
        ])->values()->all();

        $enrolledUnitsCount = $activeItems->where('status', 'enrolled')->count();

        $activeEnrollment = StudentEnrollment::with(['program:id,code,name', 'classGroup:id,code,name'])
            ->where('student_profile_id', $student->id)
            ->where('status', 'active')
            ->latest('id')
            ->first();

        $activeClass = $student->classes()
            ->wherePivot('status', 'active')
            ->orderByDesc('class_student.created_at')
            ->first();

        // Academic progress & ONLY published, non-withheld examination results
        // Strictly mask StudentSemesterSummary against published-only scope so unpublished/withheld results never leak into GPA or standing!
        $allStudentUnitResults = StudentUnitResult::with(['unit:id,code,name', 'semester:id,name,start_date'])
            ->where('student_profile_id', $student->id)
            ->get();

        $publishedAll = $allStudentUnitResults
            ->filter(fn (StudentUnitResult $res) => (bool) $res->is_published && $res->result_status !== 'withheld')
            ->values();

        $unpublishedSemesterIds = $allStudentUnitResults
            ->filter(fn (StudentUnitResult $res) => ! $res->is_published)
            ->pluck('semester_id')
            ->unique()
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $publishedSemesterIds = $publishedAll
            ->pluck('semester_id')
            ->unique()
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $rawSummaries = empty($publishedSemesterIds)
            ? collect()
            : StudentSemesterSummary::with('semester:id,name,start_date')
                ->where('student_profile_id', $student->id)
                ->whereIn('semester_id', $publishedSemesterIds)
                ->get();

        $maskedSummaries = $rawSummaries->isEmpty()
            ? collect()
            : app(ResultConsolidationService::class)->maskSummariesForPublishedScope(
                $student->id,
                $publishedAll,
                $rawSummaries,
                $unpublishedSemesterIds
            )->sortBy(fn (StudentSemesterSummary $s) => sprintf(
                '%s-%08d',
                $s->semester?->start_date?->format('Y-m-d') ?? '9999-12-31',
                (int) $s->semester_id
            ))->values();

        $latestSummary = $maskedSummaries->last();

        $publishedResults = $publishedAll
            ->sortByDesc('id')
            ->take(8)
            ->map(fn (StudentUnitResult $res) => [
                'id' => $res->id,
                'unit_code' => $res->unit?->code ?? 'N/A',
                'unit_name' => $res->unit?->name ?? 'N/A',
                'semester' => $res->semester?->name ?? 'N/A',
                'coursework_score' => round((float) $res->coursework_score, 1),
                'exam_score' => round((float) $res->exam_score, 1),
                'total_score' => round((float) $res->total_score, 1),
                'grade' => $res->grade,
                'result_status' => $res->result_status,
            ])
            ->values()
            ->all();

        $publishedResultsCount = $publishedAll->count();

        // Coursework scores owned by this student (exclude unpublished draft assessments)
        $courseworkQuery = AssessmentScore::with([
            'assessment.assessmentType:id,name',
            'assessment.teacherAssignment.unit:id,code,name',
        ])
            ->where('student_profile_id', $student->id)
            ->whereHas('assessment', fn ($q) => $q->whereIn('status', ['published', 'locked']));

        $recentCourseworkCollection = (clone $courseworkQuery)
            ->latest('updated_at')
            ->limit(6)
            ->get();
        $courseworkCount = $recentCourseworkCollection->count() < 6
            ? $recentCourseworkCollection->count()
            : (clone $courseworkQuery)->count();
        $recentCoursework = $recentCourseworkCollection
            ->map(fn (AssessmentScore $sc) => [
                'id' => $sc->id,
                'title' => $sc->assessment?->title ?? 'Assessment',
                'type' => $sc->assessment?->assessmentType?->name ?? 'Coursework',
                'unit_code' => $sc->assessment?->teacherAssignment?->unit?->code ?? 'N/A',
                'score' => round((float) $sc->score, 1),
                'max_score' => round((float) ($sc->assessment?->max_score ?? 100), 1),
                'due_date' => $sc->assessment?->due_date?->format('Y-m-d'),
            ])
            ->values()
            ->all();

        // Attendance owned by this student
        $attendanceCounts = AttendanceRecord::select('status', DB::raw('COUNT(*) as total'))
            ->where('student_profile_id', $student->id)
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        $present = (int) ($attendanceCounts['present'] ?? 0);
        $late = (int) ($attendanceCounts['late'] ?? 0);
        $excused = (int) ($attendanceCounts['excused'] ?? 0);
        $absent = (int) ($attendanceCounts['absent'] ?? 0);
        $sessionsTotal = $present + $late + $excused + $absent;
        $sessionsAttended = $present + $late;
        $attendanceDenominator = $present + $late + $absent;
        $attendanceRate = $attendanceDenominator > 0
            ? round(($sessionsAttended / $attendanceDenominator) * 100, 1)
            : ($sessionsTotal > 0 ? 100.0 : 0.0);

        // Fees & payment history owned by this student (authoritative StudentLedgerService bcmath calculation)
        $account = StudentAccount::where('student_profile_id', $student->id)->first();
        $ledgerSnapshot = app(StudentLedgerService::class)->calculateStudentBalancesWithPayments($student->id, $account);
        $balances = $ledgerSnapshot['balances'];
        $feeBilled = $balances['total_billed'];
        $feePaid = $balances['total_paid'];
        $feeBalance = $balances['balance'];
        $feeCredit = $balances['credit_balance'];
        $feeUnallocated = $balances['unallocated_credit'];

        $recentPayments = $ledgerSnapshot['completed_payments']
            ->sort(function (Payment $a, Payment $b): int {
                $da = $a->payment_date?->format('Y-m-d H:i:s') ?? '';
                $db = $b->payment_date?->format('Y-m-d H:i:s') ?? '';
                if ($da !== $db) {
                    return $db <=> $da;
                }

                return $b->id <=> $a->id;
            })
            ->take(6)
            ->map(fn (Payment $p) => [
                'id' => $p->id,
                'receipt_number' => $p->receipt_number,
                'reference_number' => $p->reference_number,
                'amount' => round((float) $p->amount, 2),
                'payment_method' => $p->methodLabel(),
                'status' => $p->status,
                'payment_date' => $p->payment_date?->toIso8601String(),
            ])
            ->values()
            ->all();

        return [
            'has_profile' => true,
            'profile' => [
                'admission_number' => $student->admission_number,
                'full_name' => trim($student->first_name.' '.$student->last_name),
                'program' => $student->program ? "{$student->program->code} — {$student->program->name}" : null,
                'intake' => $student->intake?->name,
                'class_group' => $activeClass ? "{$activeClass->code} — {$activeClass->name}" : ($activeEnrollment?->classGroup ? "{$activeEnrollment->classGroup->code} — {$activeEnrollment->classGroup->name}" : null),
                'enrollment_status' => $activeEnrollment?->status,
                'status' => $student->status instanceof \BackedEnum ? $student->status->value : (string) $student->status,
            ],
            'summary' => [
                'registered_units_count' => $enrolledUnitsCount,
                'registration_status' => $latestRegistration?->status ?? 'none',
                'registration_semester' => $latestRegistration?->semester?->name,
                'registration_academic_year' => $latestRegistration?->academicYear?->name,
                'cumulative_gpa' => $latestSummary ? round((float) $latestSummary->cumulative_gpa, 2) : null,
                'semester_gpa' => $latestSummary ? round((float) $latestSummary->semester_gpa, 2) : null,
                'credits_earned' => $latestSummary ? round((float) $latestSummary->cumulative_credits_earned, 1) : 0.0,
                'credits_attempted' => $latestSummary ? round((float) $latestSummary->cumulative_credits_attempted, 1) : 0.0,
                'academic_standing' => $latestSummary?->academic_standing,
                'published_results_count' => $publishedResultsCount,
                'coursework_count' => $courseworkCount,
                'attendance_rate' => $attendanceRate,
                'sessions_attended' => $sessionsAttended,
                'sessions_total' => $sessionsTotal,
                'fee_billed' => round($feeBilled, 2),
                'fee_paid' => round($feePaid, 2),
                'fee_balance' => round($feeBalance, 2),
                'fee_credit' => round($feeCredit, 2),
                'fee_unallocated' => round($feeUnallocated, 2),
            ],
            'charts' => [
                'attendance_breakdown' => [
                    ['label' => 'Present', 'value' => $present, 'color' => '#10b981'],
                    ['label' => 'Late', 'value' => $late, 'color' => '#f59e0b'],
                    ['label' => 'Excused', 'value' => $excused, 'color' => '#6366f1'],
                    ['label' => 'Absent', 'value' => $absent, 'color' => '#ef4444'],
                ],
                'fee_progress' => [
                    ['label' => 'Paid', 'value' => round($feePaid, 2), 'color' => '#10b981'],
                    ['label' => 'Balance', 'value' => round(max(0.0, $feeBalance), 2), 'color' => '#f59e0b'],
                ],
            ],
            'lists' => [
                'registered_units' => $registeredUnits,
                'recent_results' => $publishedResults,
                'recent_coursework' => $recentCoursework,
                'recent_payments' => $recentPayments,
            ],
        ];
    }

    /**
     * Safe minimal dashboard for custom or role-less accounts (never leaks privileged metrics).
     *
     * @return array<string, mixed>
     */
    protected function buildGeneralDashboard(User $user): array
    {
        return [
            'summary' => [
                'is_active' => (bool) $user->is_active,
                'unread_notifications' => $user->unreadNotifications()->count(),
                'roles_count' => $user->roles->count(),
            ],
            'charts' => [],
            'lists' => [],
        ];
    }
}
