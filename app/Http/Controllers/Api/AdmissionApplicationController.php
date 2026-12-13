<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\AdmissionApplicationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreAdmissionApplicationRequest;
use App\Http\Requests\StoreStaffAdmissionApplicationRequest;
use App\Http\Requests\UpdateAdmissionApplicationRequest;
use App\Http\Resources\AdmissionApplicationResource;
use App\Http\Resources\DocumentResource;
use App\Models\AcademicYear;
use App\Models\AdmissionApplication;
use App\Models\ClassGroup;
use App\Models\Document;
use App\Models\Intake;
use App\Models\Program;
use App\Models\Semester;
use App\Services\AdmissionsService;
use App\Services\DocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AdmissionApplicationController extends Controller
{
    public function __construct(
        private AdmissionsService $service,
        private DocumentService $documentService
    ) {}

    /**
     * Public dropdown metadata for prospective online applicants (/apply).
     */
    public function publicOptions(): JsonResponse
    {
        $programs = Program::whereNull('deleted_at')
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'level', 'duration_months']);

        $intakes = Intake::whereNull('deleted_at')
            ->where('is_active', true)
            ->orderByDesc('start_date')
            ->get(['id', 'academic_year_id', 'name', 'start_date', 'end_date']);

        return response()->json([
            'data' => [
                'programs' => $programs,
                'intakes' => $intakes,
                'document_types' => collect(Document::DOCUMENT_TYPES)->map(fn ($cfg, $key) => [
                    'value' => $key,
                    'label' => $cfg['label'],
                    'required_for_admission' => $cfg['required_for_admission'],
                ])->values()->all(),
                'genders' => ['Male', 'Female', 'Other'],
            ],
        ]);
    }

    /**
     * Stage 7 public application submission returning structured 422 errors, reference tracking, and initial documents.
     */
    public function publicSubmit(StoreAdmissionApplicationRequest $request): JsonResponse
    {
        $files = $this->extractUploadedDocuments($request);

        $application = $this->service->createApplication(
            $request->validated(),
            actor: null,
            throwValidationException: true,
            uploadedDocuments: $files,
            defaultSubmittedStatus: AdmissionApplicationStatus::SUBMITTED->value
        );

        return response()->json([
            'message' => 'Application submitted successfully.',
            'data' => [
                'id' => $application->id,
                'reference_number' => $application->reference_number,
                'status' => $application->status,
                'status_label' => $application->statusEnum()->label(),
                'applicant_name' => trim($application->first_name.' '.$application->last_name),
                'program' => $application->program ? "{$application->program->code} — {$application->program->name}" : null,
                'intake' => $application->intake?->name,
                'submitted_at' => $application->submitted_at?->toIso8601String(),
                'documents_count' => $application->documents->count(),
            ],
        ], 201);
    }

    /**
     * Public non-PII status tracker requiring both reference number and matching email or phone.
     */
    public function publicStatus(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'reference_number' => ['required', 'string', 'max:40'],
            'contact' => ['required', 'string', 'max:150'],
        ]);

        return response()->json([
            'data' => $this->service->getPublicStatusSummary(
                $validated['reference_number'],
                $validated['contact']
            ),
        ]);
    }

    /**
     * Legacy Phase 9 public endpoint preserved cleanly for existing callers and integration tests.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'first_name' => 'required|string|max:100',
            'last_name' => 'required|string|max:100',
            'middle_name' => 'nullable|string|max:100',
            'email' => 'nullable|email|max:150',
            'phone' => 'required|string|max:50',
            'dob' => 'required|date',
            'gender' => 'required|in:Male,Female,Other',
            'national_id' => 'nullable|string|max:50',
            'address' => 'nullable|string',
            'program_id' => ['required', Rule::exists('programs', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'intake_id' => ['required', Rule::exists('intakes', 'id')->whereNull('deleted_at')->where('is_active', true)],
        ]);

        $application = $this->service->submitApplication($validated);

        return response()->json(['data' => $application], 201);
    }

    /**
     * Scoped Admissions lookup payload (permits admissions_officer UI operations without altering sidebar nav permissions).
     */
    public function lookups(Request $request): JsonResponse
    {
        $this->authorize('viewAny', AdmissionApplication::class);

        $programs = Program::whereNull('deleted_at')
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'level', 'duration_months']);

        $intakes = Intake::whereNull('deleted_at')
            ->where('is_active', true)
            ->orderByDesc('start_date')
            ->get(['id', 'academic_year_id', 'name', 'start_date', 'end_date', 'is_active']);

        $academicYears = AcademicYear::whereNull('deleted_at')
            ->where('is_active', true)
            ->orderByDesc('is_current')
            ->orderByDesc('start_date')
            ->get(['id', 'code', 'name', 'is_current', 'is_active']);

        $semesters = Semester::whereNull('deleted_at')
            ->where('is_active', true)
            ->orderBy('start_date')
            ->get(['id', 'academic_year_id', 'code', 'name', 'is_current']);

        $classes = ClassGroup::whereNull('deleted_at')
            ->where('is_active', true)
            ->withCount('activeStudents')
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'program_id', 'academic_year_id', 'semester_id', 'capacity']);

        return response()->json([
            'data' => [
                'programs' => $programs,
                'intakes' => $intakes,
                'academic_years' => $academicYears,
                'semesters' => $semesters,
                'classes' => $classes,
                'statuses' => AdmissionApplicationStatus::options(),
                'document_types' => collect(Document::DOCUMENT_TYPES)->map(fn ($cfg, $key) => [
                    'value' => $key,
                    'label' => $cfg['label'],
                    'required_for_admission' => $cfg['required_for_admission'],
                ])->values()->all(),
            ],
        ]);
    }

    /**
     * Paginated, searchable, multi-filter application registry with pipeline summary counts.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', AdmissionApplication::class);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'string', 'max:40'],
            'program_id' => ['nullable', 'integer', 'min:1'],
            'intake_id' => ['nullable', 'integer', 'min:1'],
            'academic_year_id' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = AdmissionApplication::query()
            ->with([
                'program:id,code,name,level,is_active',
                'intake:id,name,academic_year_id,start_date,end_date,is_active',
                'academicYear:id,code,name,is_active',
                'student:id,admission_number,first_name,last_name,status',
                'reviewer:id,name,username',
                'documents' => fn ($q) => $q->whereNull('replaced_by_document_id'),
            ]);

        if (! empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            $query->where(function ($sq) use ($term) {
                $sq->where('reference_number', 'like', "%{$term}%")
                    ->orWhere('first_name', 'like', "%{$term}%")
                    ->orWhere('last_name', 'like', "%{$term}%")
                    ->orWhere('email', 'like', "%{$term}%")
                    ->orWhere('phone', 'like', "%{$term}%")
                    ->orWhere('national_id', 'like', "%{$term}%");
            });
        }

        if (! empty($filters['status']) && $filters['status'] !== 'all') {
            $statusFilter = $filters['status'];
            if ($statusFilter === 'pending_queue') {
                $query->whereIn('status', ['pending', 'submitted', 'under_review', 'documents_required']);
            } elseif ($statusFilter === 'submitted') {
                $query->whereIn('status', ['pending', 'submitted']);
            } else {
                $query->where('status', $statusFilter);
            }
        }

        if (! empty($filters['program_id'])) {
            $query->where('program_id', (int) $filters['program_id']);
        }
        if (! empty($filters['intake_id'])) {
            $query->where('intake_id', (int) $filters['intake_id']);
        }
        if (! empty($filters['academic_year_id'])) {
            $query->where('academic_year_id', (int) $filters['academic_year_id']);
        }

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));
        $paginator = $query->latest('id')->paginate($perPage);

        $rawCounts = AdmissionApplication::select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        $draft = (int) ($rawCounts['draft'] ?? 0);
        $submitted = (int) ($rawCounts['pending'] ?? 0) + (int) ($rawCounts['submitted'] ?? 0);
        $underReview = (int) ($rawCounts['under_review'] ?? 0);
        $docsRequired = (int) ($rawCounts['documents_required'] ?? 0);
        $approved = (int) ($rawCounts['approved'] ?? 0);
        $rejected = (int) ($rawCounts['rejected'] ?? 0);
        $accepted = (int) ($rawCounts['accepted'] ?? 0);
        $enrolled = (int) ($rawCounts['enrolled'] ?? 0);

        return AdmissionApplicationResource::collection($paginator)->additional([
            'stats' => [
                'total' => $draft + $submitted + $underReview + $docsRequired + $approved + $rejected + $accepted + $enrolled,
                'draft' => $draft,
                'submitted' => $submitted,
                'under_review' => $underReview,
                'documents_required' => $docsRequired,
                'approved' => $approved,
                'rejected' => $rejected,
                'accepted' => $accepted,
                'enrolled' => $enrolled,
                'pending_queue' => $submitted + $underReview + $docsRequired,
            ],
        ]);
    }

    /**
     * Authorized admissions staff application creation (supports Draft & Submitted + document uploads).
     */
    public function storeStaff(StoreStaffAdmissionApplicationRequest $request): JsonResponse
    {
        $this->authorize('create', AdmissionApplication::class);

        $files = $this->extractUploadedDocuments($request);
        $application = $this->service->createApplication(
            $request->validated(),
            actor: $request->user(),
            throwValidationException: true,
            uploadedDocuments: $files,
            defaultSubmittedStatus: AdmissionApplicationStatus::SUBMITTED->value
        );

        return response()->json([
            'message' => $application->status === 'draft' ? 'Application draft saved.' : 'Application created and submitted.',
            'data' => new AdmissionApplicationResource($application),
        ], 201);
    }

    public function show(AdmissionApplication $application): JsonResponse
    {
        $this->authorize('view', $application);

        $application->load([
            'program:id,code,name,level,is_active',
            'intake:id,name,academic_year_id,start_date,end_date,is_active',
            'academicYear:id,code,name,is_active',
            'semester:id,academic_year_id,code,name,is_active',
            'classGroup:id,code,name,program_id,academic_year_id',
            'submittedBy:id,name,username',
            'reviewer:id,name,username',
            'decidedBy:id,name,username',
            'acceptedBy:id,name,username',
            'enrolledBy:id,name,username',
            'student:id,admission_number,first_name,last_name,status',
            'enrollment:id,status,enrollment_date',
            'documents.verifiedBy:id,name,username',
            'documents.rejectedBy:id,name,username',
            'documents.uploader:id,name,username',
            'statusHistories.changedBy:id,name,username',
        ]);

        return response()->json([
            'data' => new AdmissionApplicationResource($application),
        ]);
    }

    public function update(UpdateAdmissionApplicationRequest $request, AdmissionApplication $application): JsonResponse
    {
        $this->authorize('update', $application);

        $updated = $this->service->updateApplication($application, $request->validated(), $request->user());

        return response()->json([
            'message' => 'Application updated successfully.',
            'data' => new AdmissionApplicationResource($updated),
        ]);
    }

    public function submitDraft(Request $request, AdmissionApplication $application): JsonResponse
    {
        $this->authorize('update', $application);

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $updated = $this->service->transitionStatus(
            $application->id,
            AdmissionApplicationStatus::SUBMITTED->value,
            $request->user(),
            $validated
        );

        return response()->json([
            'message' => 'Application submitted for review.',
            'data' => new AdmissionApplicationResource($updated),
        ]);
    }

    public function startReview(Request $request, AdmissionApplication $application): JsonResponse
    {
        $this->authorize('review', $application);

        $validated = $request->validate([
            'review_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $updated = $this->service->transitionStatus(
            $application->id,
            AdmissionApplicationStatus::UNDER_REVIEW->value,
            $request->user(),
            $validated
        );

        return response()->json([
            'message' => 'Application marked Under Review.',
            'data' => new AdmissionApplicationResource($updated),
        ]);
    }

    public function requestDocuments(Request $request, AdmissionApplication $application): JsonResponse
    {
        $this->authorize('review', $application);

        $validated = $request->validate([
            'missing_documents_notes' => ['required', 'string', 'max:1000'],
            'review_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $updated = $this->service->transitionStatus(
            $application->id,
            AdmissionApplicationStatus::DOCUMENTS_REQUIRED->value,
            $request->user(),
            $validated
        );

        return response()->json([
            'message' => 'Application flagged for required documents.',
            'data' => new AdmissionApplicationResource($updated),
        ]);
    }

    public function decide(Request $request, AdmissionApplication $application): JsonResponse
    {
        $this->authorize('decide', $application);

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'rejection_reason' => ['required_if:decision,rejected', 'nullable', 'string', 'max:1000'],
            'review_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $updated = $this->service->transitionStatus(
            $application->id,
            $validated['decision'],
            $request->user(),
            [
                'rejection_reason' => $validated['rejection_reason'] ?? null,
                'review_notes' => $validated['review_notes'] ?? null,
                'remarks' => $validated['review_notes'] ?? ($validated['rejection_reason'] ?? null),
            ],
            legacyReviewMode: false
        );

        return response()->json([
            'message' => $validated['decision'] === 'approved'
                ? 'Application approved and admission offer issued.'
                : 'Application rejected.',
            'data' => new AdmissionApplicationResource($updated),
        ]);
    }

    public function accept(Request $request, AdmissionApplication $application): JsonResponse
    {
        $this->authorize('decide', $application);

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $updated = $this->service->transitionStatus(
            $application->id,
            AdmissionApplicationStatus::ACCEPTED->value,
            $request->user(),
            $validated,
            legacyReviewMode: false
        );

        return response()->json([
            'message' => 'Admission offer accepted. Applicant is ready for student conversion.',
            'data' => new AdmissionApplicationResource($updated),
        ]);
    }

    public function convert(Request $request, AdmissionApplication $application): JsonResponse
    {
        $this->authorize('convert', $application);
        $this->normalizeBooleanQueryParams($request, ['create_enrollment']);

        $validated = $request->validate([
            'create_enrollment' => ['sometimes', 'boolean'],
            'program_id' => ['nullable', 'integer', Rule::exists('programs', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'intake_id' => ['nullable', 'integer', Rule::exists('intakes', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'academic_year_id' => ['nullable', 'integer', Rule::exists('academic_years', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'semester_id' => ['nullable', 'integer', Rule::exists('semesters', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'class_group_id' => ['nullable', 'integer', Rule::exists('classes', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'enrollment_date' => ['nullable', 'date'],
            'conversion_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $converted = $this->service->convertToStudent($application->id, $request->user(), $validated);

        return response()->json([
            'message' => 'Applicant successfully converted to enrolled student.',
            'data' => new AdmissionApplicationResource($converted),
        ]);
    }

    /**
     * Legacy /api/admissions/applications/{id}/review preserved cleanly for Phase 9 / Stage 4.4 / Stage 5.5 / Stage 6.1 compatibility.
     */
    public function review(Request $request, int $id): JsonResponse
    {
        if (! $request->user()->hasPermission('admissions.admit')) {
            abort(403);
        }

        $validated = $request->validate([
            'status' => 'required|in:under_review,documents_required,approved,rejected',
            'remarks' => 'nullable|string|max:1000',
            'missing_documents_notes' => 'nullable|string|max:1000',
            'rejection_reason' => 'nullable|string|max:1000',
        ]);

        $application = $this->service->reviewApplication(
            $id,
            $validated['status'],
            $request->user()->id,
            $validated['remarks'] ?? ($validated['rejection_reason'] ?? ($validated['missing_documents_notes'] ?? null))
        );

        return response()->json(['data' => $application]);
    }

    public function uploadDocument(Request $request, AdmissionApplication $application): JsonResponse
    {
        $this->authorize('update', $application);

        $validated = $request->validate([
            'file' => ['required', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png'],
            'document_type' => ['required', 'string', Rule::in(array_keys(Document::DOCUMENT_TYPES))],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $linkedUserId = $application->student?->user_id;

        try {
            $doc = $this->documentService->upload(
                $request->file('file'),
                $linkedUserId ? (int) $linkedUserId : null,
                $request->user()->id,
                $validated['document_type'],
                $application->id,
                $validated['notes'] ?? null
            );

            return response()->json([
                'message' => 'Application document uploaded securely.',
                'data' => new DocumentResource($doc->load(['uploader:id,name,username'])),
            ], 201);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function verifyDocument(Request $request, AdmissionApplication $application, Document $document): JsonResponse
    {
        if ((int) $document->admission_application_id !== (int) $application->id) {
            abort(404, 'Document does not belong to the specified application.');
        }
        $this->authorize('verify', $document);

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $verified = $this->documentService->verify($document, $request->user()->id, $validated['notes'] ?? null);

        return response()->json([
            'message' => 'Document marked as verified.',
            'data' => new DocumentResource($verified),
        ]);
    }

    public function rejectDocument(Request $request, AdmissionApplication $application, Document $document): JsonResponse
    {
        if ((int) $document->admission_application_id !== (int) $application->id) {
            abort(404, 'Document does not belong to the specified application.');
        }
        $this->authorize('verify', $document);

        $validated = $request->validate([
            'rejection_reason' => ['required', 'string', 'max:1000'],
        ]);

        $rejected = $this->documentService->reject($document, $request->user()->id, $validated['rejection_reason']);

        return response()->json([
            'message' => 'Document marked as rejected.',
            'data' => new DocumentResource($rejected),
        ]);
    }

    /**
     * @return array<string, UploadedFile>
     */
    private function extractUploadedDocuments(Request $request): array
    {
        $rawDocs = $request->file('documents', []);
        if (! is_array($rawDocs)) {
            return [];
        }

        $docTypes = $request->input('document_types', []);
        $allowedKeys = array_keys(Document::DOCUMENT_TYPES);
        $mapped = [];

        foreach ($rawDocs as $key => $file) {
            if (! $file) {
                continue;
            }
            $type = is_string($key) && in_array($key, $allowedKeys, true)
                ? $key
                : (isset($docTypes[$key]) && in_array($docTypes[$key], $allowedKeys, true) ? $docTypes[$key] : 'other');
            $mapped[$type] = $file;
        }

        return $mapped;
    }
}
