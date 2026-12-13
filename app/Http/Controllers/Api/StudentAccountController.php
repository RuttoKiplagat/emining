<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\StudentAccountStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateStudentAccountStatusRequest;
use App\Http\Resources\InvoiceResource;
use App\Http\Resources\StudentAccountResource;
use App\Models\Invoice;
use App\Models\StudentAccount;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\AuditService;
use App\Services\StudentAccountService;
use App\Services\StudentLedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StudentAccountController extends Controller
{
    public function __construct(
        private StudentLedgerService $ledgerService,
        private StudentAccountService $accountService,
        private AuditService $auditService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', StudentAccount::class);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'program_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'string', 'max:30'],
            'balance_state' => ['nullable', 'string', 'in:all,owing,cleared,credit'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $result = $this->accountService->list($validated, $request->user());

        $paginator = $result['items'];

        return response()->json([
            'data' => StudentAccountResource::collection($paginator->getCollection())->resolve(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'stats' => $result['stats'],
            'currency' => $result['currency'],
        ]);
    }

    public function candidates(Request $request): JsonResponse
    {
        $this->authorize('manage', StudentAccount::class);

        $search = trim((string) $request->input('search', ''));
        $onlyUnprovisioned = filter_var($request->input('only_unprovisioned', true), FILTER_VALIDATE_BOOLEAN);

        $query = StudentProfile::query()
            ->with(['program:id,code,name', 'studentAccount:id,student_profile_id,account_number'])
            ->orderByDesc('id');

        if ($onlyUnprovisioned) {
            $query->whereDoesntHave('studentAccount');
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('admission_number', 'like', "%{$search}%")
                    ->orWhere('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%");
            });
        }

        $students = $query->limit(50)->get()->map(fn (StudentProfile $student) => [
            'id' => $student->id,
            'admission_number' => $student->admission_number,
            'full_name' => trim($student->first_name.' '.$student->last_name),
            'status' => $student->status instanceof \BackedEnum ? $student->status->value : (string) $student->status,
            'program' => $student->program ? [
                'id' => $student->program->id,
                'code' => $student->program->code,
                'name' => $student->program->name,
            ] : null,
            'has_account' => $student->studentAccount !== null,
            'account_number' => $student->studentAccount?->account_number,
        ]);

        return response()->json(['data' => $students]);
    }

    public function provision(Request $request): JsonResponse
    {
        $this->authorize('manage', StudentAccount::class);

        $validated = $request->validate([
            'student_profile_id' => ['required', 'integer', Rule::exists('student_profiles', 'id')->whereNull('deleted_at')],
        ]);

        $existed = StudentAccount::withTrashed()
            ->where('student_profile_id', (int) $validated['student_profile_id'])
            ->whereNull('deleted_at')
            ->exists();

        $account = $this->accountService->ensureAccountForStudent((int) $validated['student_profile_id'], $request->user());
        $account->load([
            'student:id,user_id,admission_number,first_name,last_name,other_names,program_id,intake_id,status',
            'student.user:id,name,username,email,is_active',
            'student.program:id,code,name,level',
            'student.activeEnrollment',
            'student.activeEnrollment.academicYear:id,code,name',
            'creator:id,name,username',
            'updater:id,name,username',
        ])->loadCount([
            'invoices as invoices_count' => fn ($q) => $q->whereNotIn('status', ['draft', 'cancelled']),
            'payments as payments_count' => fn ($q) => $q->where('status', 'completed'),
        ]);

        return response()->json([
            'message' => $existed
                ? 'Student financial account already exists and is active.'
                : 'Student financial account provisioned successfully.',
            'data' => StudentAccountResource::make($account)->resolve(),
        ], $existed ? 200 : 201);
    }

    public function show(Request $request, int $studentId): JsonResponse
    {
        $user = $request->user();
        $isStaff = $this->authorizeAccountAccess($user, $studentId);

        $this->normalizeBooleanQueryParams($request, ['include_cancelled']);
        $filters = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'entry_type' => ['nullable', 'string', 'in:all,charge,invoice_charge,payment'],
            'search' => ['nullable', 'string', 'max:120'],
            'include_cancelled' => ['sometimes', 'boolean'],
            'sort_direction' => ['nullable', 'string', 'in:asc,desc'],
            'per_page' => ['nullable'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $details = $this->accountService->getAccountDetails($studentId, $user, $filters);
        $account = $details['account'];
        $this->authorize('view', $account);

        $account->load([
            'creator:id,name,username',
            'updater:id,name,username',
        ])->loadCount([
            'invoices as invoices_count' => fn ($q) => $q->whereNotIn('status', ['draft', 'cancelled']),
            'payments as payments_count' => fn ($q) => $q->where('status', 'completed'),
        ]);

        return response()->json([
            'account' => StudentAccountResource::make($account)->resolve(),
            'student' => $details['student'],
            'active_enrollment' => $details['active_enrollment'],
            'balance_summary' => $details['balance_summary'],
            'period_summary' => $details['period_summary'],
            'ledger_entries' => $details['ledger_entries'],
            'ledger_meta' => $details['ledger_meta'],
            'open_invoices' => $details['open_invoices'],
            'unallocated_payments' => $details['unallocated_payments'],
            'invoices' => $details['invoices'],
            'payments' => $details['payments'],
            'audit_logs' => $details['audit_logs'],
            'viewer_is_staff' => $isStaff,
        ]);
    }

    public function ledger(Request $request, int $studentId): JsonResponse
    {
        $isStaff = $this->authorizeAccountAccess($request->user(), $studentId);

        $this->normalizeBooleanQueryParams($request, ['include_cancelled']);
        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'entry_type' => ['nullable', 'string', 'in:all,charge,invoice_charge,payment'],
            'search' => ['nullable', 'string', 'max:120'],
            'include_cancelled' => ['sometimes', 'boolean'],
            'sort_direction' => ['nullable', 'string', 'in:asc,desc'],
            'per_page' => ['nullable'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $ledger = $this->ledgerService->getStudentLedger($studentId, $validated, $isStaff);

        return response()->json(['data' => $ledger]);
    }

    public function statement(Request $request, int $studentId): JsonResponse
    {
        $isStaff = $this->authorizeAccountAccess($request->user(), $studentId);

        $this->normalizeBooleanQueryParams($request, ['include_cancelled']);
        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'include_cancelled' => ['sometimes', 'boolean'],
        ]);

        $statement = $this->ledgerService->buildStudentStatement($studentId, $validated, $isStaff);

        return response()->json(['data' => $statement]);
    }

    private function authorizeAccountAccess(User $user, int $studentId): bool
    {
        $isStaff = $user->can('viewAny', StudentAccount::class);
        if (! $isStaff) {
            if (! $user->hasPermission('finance.view_own') || (int) $user->studentProfile?->id !== $studentId) {
                abort(403, 'Unauthorized to view student financial account.');
            }
        }

        return $isStaff;
    }

    public function recalculate(Request $request, int $studentId): JsonResponse
    {
        $this->authorize('manage', StudentAccount::class);

        StudentProfile::findOrFail($studentId);
        $account = $this->accountService->ensureAccountForStudent($studentId, $request->user());
        $this->authorize('recalculate', $account);

        $oldValues = $account->only(['total_billed', 'total_paid', 'balance', 'credit_balance']);
        $updated = $this->ledgerService->recalculateAccount($studentId);
        $updated->updated_by = $request->user()->id;
        $updated->save();

        $this->auditService->log(
            'student_account_recalculated',
            $updated,
            $oldValues,
            $updated->only(['total_billed', 'total_paid', 'balance', 'credit_balance']),
            "Recalculated financial account {$updated->account_number} balances"
        );

        $updated->load([
            'student:id,user_id,admission_number,first_name,last_name,other_names,program_id,intake_id,status',
            'student.user:id,name,username,email,is_active',
            'student.program:id,code,name,level',
            'student.activeEnrollment',
            'student.activeEnrollment.academicYear:id,code,name',
            'creator:id,name,username',
            'updater:id,name,username',
        ])->loadCount([
            'invoices as invoices_count' => fn ($q) => $q->whereNotIn('status', ['draft', 'cancelled']),
            'payments as payments_count' => fn ($q) => $q->where('status', 'completed'),
        ]);

        return response()->json([
            'message' => 'Student account balances recalculated successfully.',
            'data' => StudentAccountResource::make($updated)->resolve(),
        ]);
    }

    public function updateStatus(UpdateStudentAccountStatusRequest $request, int $studentId): JsonResponse
    {
        $this->authorize('manage', StudentAccount::class);

        StudentProfile::findOrFail($studentId);
        $validated = $request->validated();
        $statusEnum = StudentAccountStatus::from($validated['status']);

        $updated = $this->accountService->updateStatus(
            $studentId,
            $statusEnum,
            $validated['remarks'] ?? null,
            $request->user()
        );

        $updated->load([
            'student:id,user_id,admission_number,first_name,last_name,other_names,program_id,intake_id,status',
            'student.user:id,name,username,email,is_active',
            'student.program:id,code,name,level',
            'student.activeEnrollment',
            'student.activeEnrollment.academicYear:id,code,name',
        ])->loadCount([
            'invoices as invoices_count' => fn ($q) => $q->whereNotIn('status', ['draft', 'cancelled']),
            'payments as payments_count' => fn ($q) => $q->where('status', 'completed'),
        ]);

        return response()->json([
            'message' => 'Student financial account status updated successfully.',
            'data' => StudentAccountResource::make($updated)->resolve(),
        ]);
    }

    public function billStudent(Request $request): JsonResponse
    {
        $this->authorize('create', Invoice::class);

        $validated = $request->validate([
            'student_profile_id' => ['required', 'integer', Rule::exists('student_profiles', 'id')->whereNull('deleted_at')],
            'fee_structure_id' => ['required', 'integer', 'exists:fee_structures,id'],
            'academic_year_id' => ['required', 'integer', Rule::exists('academic_years', 'id')->whereNull('deleted_at')],
            'semester_id' => ['required', 'integer', Rule::exists('semesters', 'id')->whereNull('deleted_at')],
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'due_date' => ['nullable', 'date'],
        ]);

        $invoice = $this->ledgerService->createInvoice($validated);

        return response()->json([
            'data' => InvoiceResource::make(
                $invoice->load(['student', 'studentAccount', 'program', 'academicYear', 'semester'])
            )->resolve(),
        ], 201);
    }
}
