<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CancelInvoiceRequest;
use App\Http\Requests\GenerateBulkInvoiceRequest;
use App\Http\Requests\GenerateInvoiceRequest;
use App\Http\Requests\UpdateDraftInvoiceRequest;
use App\Http\Resources\InvoiceResource;
use App\Models\Invoice;
use App\Services\StudentInvoiceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class InvoiceController extends Controller
{
    public function __construct(private StudentInvoiceService $invoiceService) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Invoice::class);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'student_profile_id' => ['nullable', 'integer', 'min:1'],
            'admission_number' => ['nullable', 'string', 'max:60'],
            'invoice_number' => ['nullable', 'string', 'max:60'],
            'academic_year_id' => ['nullable', 'integer', 'min:1'],
            'semester_id' => ['nullable', 'integer', 'min:1'],
            'program_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'string', 'max:30'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $result = $this->invoiceService->list($validated, $request->user());

        $paginator = $result['items'];

        return response()->json([
            'data' => InvoiceResource::collection($paginator->getCollection())->resolve(),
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
        $this->authorize('viewAny', Invoice::class);

        return response()->json($this->invoiceService->getGenerationLookups($request->only([
            'search',
            'program_id',
            'academic_year_id',
            'semester_id',
            'student_program_id',
        ])));
    }

    public function preview(Request $request): JsonResponse
    {
        $this->authorize('generate', Invoice::class);

        $validated = $request->validate([
            'student_profile_id' => ['required', 'integer', Rule::exists('student_profiles', 'id')->whereNull('deleted_at')],
            'program_id' => ['nullable', 'integer', Rule::exists('programs', 'id')->whereNull('deleted_at')],
            'academic_year_id' => ['required', 'integer', Rule::exists('academic_years', 'id')->whereNull('deleted_at')],
            'semester_id' => ['nullable', 'integer', Rule::exists('semesters', 'id')->whereNull('deleted_at')],
            'intake_id' => ['nullable', 'integer', Rule::exists('intakes', 'id')->whereNull('deleted_at')],
            'fee_structure_ids' => ['nullable', 'array'],
            'fee_structure_ids.*' => ['integer', 'distinct', 'exists:fee_structures,id'],
            'quantities' => ['nullable', 'array'],
            'quantities.*' => ['integer', 'min:1', 'max:100'],
            'include_optional' => ['sometimes', 'boolean'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
        ]);

        return response()->json([
            'data' => $this->invoiceService->previewForStudent($validated),
        ]);
    }

    public function generate(GenerateInvoiceRequest $request): JsonResponse
    {
        $this->authorize('generate', Invoice::class);

        $invoice = $this->invoiceService->generateInvoice($request->validated(), $request->user());

        return response()->json([
            'message' => $invoice->status === 'draft'
                ? 'Draft invoice saved successfully.'
                : 'Student invoice generated and issued successfully.',
            'data' => InvoiceResource::make($invoice)->resolve(),
        ], 201);
    }

    public function generateBulk(GenerateBulkInvoiceRequest $request): JsonResponse
    {
        $this->authorize('generate', Invoice::class);

        $summary = $this->invoiceService->generateBulkInvoices($request->validated(), $request->user());

        return response()->json([
            'message' => "Generated {$summary['created_count']} invoice(s); skipped {$summary['skipped_count']} student(s).",
            'data' => $summary,
        ], $summary['created_count'] > 0 ? 201 : 200);
    }

    public function show(Request $request, Invoice $invoice): JsonResponse
    {
        $this->authorize('viewAny', Invoice::class);
        $this->authorize('view', $invoice);

        $details = $this->invoiceService->getInvoiceDetails($invoice, $request->user());

        return response()->json([
            'data' => InvoiceResource::make($details['invoice'])->resolve(),
            'audit_logs' => $details['audit_logs'],
        ]);
    }

    public function update(UpdateDraftInvoiceRequest $request, Invoice $invoice): JsonResponse
    {
        $this->authorize('update', $invoice);

        $updated = $this->invoiceService->updateDraftInvoice($invoice, $request->validated(), $request->user());

        return response()->json([
            'message' => 'Draft invoice updated successfully.',
            'data' => InvoiceResource::make($updated)->resolve(),
        ]);
    }

    public function issue(Request $request, Invoice $invoice): JsonResponse
    {
        $this->authorize('issue', $invoice);

        $issued = $this->invoiceService->issueInvoice($invoice, $request->user());

        return response()->json([
            'message' => 'Invoice issued successfully.',
            'data' => InvoiceResource::make($issued)->resolve(),
        ]);
    }

    public function cancel(CancelInvoiceRequest $request, Invoice $invoice): JsonResponse
    {
        $this->authorize('cancel', $invoice);

        $validated = $request->validated();
        $cancelled = $this->invoiceService->cancelInvoice($invoice, (string) $validated['reason'], $request->user());

        return response()->json([
            'message' => 'Invoice cancelled successfully.',
            'data' => InvoiceResource::make($cancelled)->resolve(),
        ]);
    }

    public function syncOverdue(Request $request): JsonResponse
    {
        $this->authorize('generate', Invoice::class);

        $updated = $this->invoiceService->syncOverdueInvoices($request->user());

        return response()->json([
            'message' => "Synchronized {$updated} overdue invoice(s).",
            'updated_count' => $updated,
        ]);
    }
}
