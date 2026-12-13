<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Http\Requests\AllocatePaymentRequest;
use App\Http\Requests\StorePaymentRequest;
use App\Http\Resources\InvoiceResource;
use App\Http\Resources\PaymentResource;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\StudentAccount;
use App\Services\PaymentAllocationService;
use App\Services\StudentInvoiceService;
use App\Services\StudentLedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PaymentController extends Controller
{
    public function __construct(
        private PaymentAllocationService $paymentService,
        private StudentLedgerService $ledgerService,
        private StudentInvoiceService $invoiceService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Payment::class);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'student_profile_id' => ['nullable', 'integer', 'min:1'],
            'admission_number' => ['nullable', 'string', 'max:60'],
            'receipt_number' => ['nullable', 'string', 'max:60'],
            'reference_number' => ['nullable', 'string', 'max:120'],
            'payment_method' => ['nullable', 'string', 'max:40'],
            'status' => ['nullable', 'string', 'max:30'],
            'allocation_status' => ['nullable', 'string', 'in:all,unallocated,partial,allocated'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $result = $this->paymentService->list($validated, $request->user());

        $paginator = $result['items'];

        return response()->json([
            'data' => PaymentResource::collection($paginator->getCollection())->resolve(),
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

    public function lookups(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Payment::class);

        return response()->json($this->paymentService->getRecordingLookups($request->only([
            'search',
            'student_profile_id',
        ])));
    }

    public function studentOpenInvoices(Request $request, int $studentId): JsonResponse
    {
        $this->authorize('viewAny', Payment::class);

        return response()->json([
            'data' => $this->paymentService->getStudentOpenInvoices($studentId),
        ]);
    }

    public function record(StorePaymentRequest $request): JsonResponse
    {
        $this->authorize('create', Payment::class);

        $payment = $this->paymentService->recordPayment($request->validated(), $request->user(), legacyCompatMode: false);

        return response()->json([
            'message' => 'Payment recorded and receipt issued successfully.',
            'data' => PaymentResource::make($payment)->resolve(),
        ], 201);
    }

    /**
     * Backward-compatible Phase 8 payment recording endpoint (POST /api/finance/payments).
     */
    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Payment::class);

        $validated = $request->validate([
            'student_profile_id' => ['required', 'integer', 'exists:student_profiles,id'],
            'invoice_id' => ['nullable', 'integer', 'exists:invoices,id'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_method' => ['required', 'string', Rule::in(PaymentMethod::allAcceptedValues())],
            'reference_number' => ['required', 'string', 'max:100', 'unique:payments,reference_number'],
            'external_reference' => ['nullable', 'string', 'max:120'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
            'payment_date' => ['required', 'date'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'allocations' => ['nullable', 'array'],
            'allocations.*.invoice_id' => ['required_with:allocations', 'integer', 'exists:invoices,id'],
            'allocations.*.amount' => ['required_with:allocations', 'numeric', 'gt:0'],
        ]);

        $validated['status'] = 'completed';

        $payment = $this->paymentService->recordPayment($validated, $request->user(), legacyCompatMode: true);

        return response()->json([
            'message' => 'Payment recorded successfully.',
            'data' => PaymentResource::make($payment)->resolve(),
        ], 201);
    }

    public function show(Request $request, Payment $payment): JsonResponse
    {
        $this->authorize('viewAny', Payment::class);
        $this->authorize('view', $payment);

        $details = $this->paymentService->getPaymentDetails($payment);

        return response()->json([
            'data' => PaymentResource::make($details['payment'])->resolve(),
            'open_invoices' => $details['open_invoices'],
            'audit_logs' => $details['audit_logs'],
        ]);
    }

    public function allocate(AllocatePaymentRequest $request, Payment $payment): JsonResponse
    {
        $this->authorize('allocate', $payment);

        $validated = $request->validated();
        $updated = $this->paymentService->allocatePayment($payment, $validated['allocations'], $request->user());

        return response()->json([
            'message' => 'Payment allocated to selected invoice(s) successfully.',
            'data' => PaymentResource::make($updated)->resolve(),
        ]);
    }

    public function receipt(Request $request, Payment $payment): JsonResponse
    {
        $this->authorize('viewAny', Payment::class);
        $this->authorize('issueReceipt', $payment);

        $payload = $this->paymentService->buildReceiptPayload($payment);

        return response()->json([
            'data' => [
                'institute' => $payload['institute'],
                'payment' => PaymentResource::make($payload['payment'])->resolve(),
            ],
        ]);
    }

    public function invoicePayments(Request $request, Invoice $invoice): JsonResponse
    {
        $this->authorize('viewAny', Invoice::class);
        $this->authorize('view', $invoice);

        $details = $this->invoiceService->getInvoiceDetails($invoice, $request->user());
        $resolved = InvoiceResource::make($details['invoice'])->resolve();

        return response()->json([
            'data' => [
                'invoice' => [
                    'id' => $resolved['id'],
                    'invoice_number' => $resolved['invoice_number'],
                    'amount' => $resolved['amount'],
                    'amount_paid' => $resolved['amount_paid'],
                    'balance' => $resolved['balance'],
                    'currency' => $resolved['currency'],
                    'status' => $resolved['status'],
                    'status_label' => $resolved['status_label'],
                ],
                'payments' => $resolved['payments'] ?? [],
            ],
        ]);
    }

    public function studentPayments(Request $request, int $studentId): JsonResponse
    {
        $user = $request->user();
        $account = StudentAccount::where('student_profile_id', $studentId)->first();
        if ($account) {
            $this->authorize('view', $account);
        } elseif (! $user->hasPermission('finance.view_all')) {
            $this->authorize('viewAny', Payment::class);
        }

        $isStaff = $user->isSuperAdmin() || $user->hasPermission('finance.view_all');
        $filters = [
            'student_profile_id' => $studentId,
            'per_page' => max(1, min(100, (int) $request->input('per_page', 50))),
            'page' => max(1, (int) $request->input('page', 1)),
        ];
        if (! $isStaff) {
            $filters['status'] = 'completed';
        }

        $result = $this->paymentService->list($filters, $user);

        $paginator = $result['items'];
        $items = $paginator->getCollection()->map(function (Payment $pmt) use ($isStaff) {
            if (! $isStaff) {
                $pmt->setRelation('processor', null);
                $pmt->setRelation('creator', null);
                $pmt->makeHidden(['remarks']);
            }

            return PaymentResource::make($pmt)->resolve();
        })->values()->all();

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'currency' => $result['currency'],
        ]);
    }
}
