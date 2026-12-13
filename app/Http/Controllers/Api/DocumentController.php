<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\DocumentResource;
use App\Models\AdmissionApplication;
use App\Models\Document;
use App\Services\DocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentController extends Controller
{
    public function __construct(private DocumentService $service) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        $this->normalizeBooleanQueryParams($request, ['include_replaced']);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'document_type' => ['nullable', 'string', 'max:60'],
            'verification_status' => ['nullable', 'string', 'in:all,pending,verified,rejected'],
            'admission_application_id' => ['nullable', 'integer', 'min:1'],
            'include_replaced' => ['sometimes', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = Document::query()->with([
            'user:id,name,username,email',
            'uploader:id,name,username',
            'verifiedBy:id,name,username',
            'rejectedBy:id,name,username',
            'admissionApplication:id,reference_number,first_name,last_name,status',
        ]);

        if (! $user->hasPermission('documents.view_all')) {
            if ($user->hasPermission('admissions.view')) {
                $query->where(function ($q) use ($user) {
                    $q->where('user_id', $user->id)
                        ->orWhereNotNull('admission_application_id');
                });
            } else {
                $query->where('user_id', $user->id);
            }
        }

        if (! filter_var($filters['include_replaced'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->whereNull('replaced_by_document_id');
        }

        if (! empty($filters['admission_application_id'])) {
            $query->where('admission_application_id', (int) $filters['admission_application_id']);
        }

        if (! empty($filters['document_type']) && $filters['document_type'] !== 'all') {
            $query->where('document_type', $filters['document_type']);
        }

        if (! empty($filters['verification_status']) && $filters['verification_status'] !== 'all') {
            $status = $filters['verification_status'];
            if ($status === 'verified') {
                $query->where(function ($q) {
                    $q->where('verification_status', 'verified')->orWhere('is_verified', true);
                });
            } else {
                $query->where('verification_status', $status);
            }
        }

        if (! empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            $query->where(function ($sq) use ($term) {
                $sq->where('file_name', 'like', "%{$term}%")
                    ->orWhere('document_type', 'like', "%{$term}%")
                    ->orWhereHas('user', fn ($uq) => $uq->where('name', 'like', "%{$term}%")->orWhere('username', 'like', "%{$term}%"))
                    ->orWhereHas('admissionApplication', fn ($aq) => $aq->where('reference_number', 'like', "%{$term}%")->orWhere('first_name', 'like', "%{$term}%")->orWhere('last_name', 'like', "%{$term}%"));
            });
        }

        $statsQuery = Document::query()->whereNull('replaced_by_document_id');
        if (! $user->hasPermission('documents.view_all')) {
            if ($user->hasPermission('admissions.view')) {
                $statsQuery->where(function ($q) use ($user) {
                    $q->where('user_id', $user->id)->orWhereNotNull('admission_application_id');
                });
            } else {
                $statsQuery->where('user_id', $user->id);
            }
        }

        $statusCounts = $statsQuery->select('verification_status', DB::raw('COUNT(*) as total'))
            ->groupBy('verification_status')
            ->pluck('total', 'verification_status')
            ->all();

        $pending = (int) ($statusCounts['pending'] ?? 0);
        $verified = (int) ($statusCounts['verified'] ?? 0);
        $rejected = (int) ($statusCounts['rejected'] ?? 0);

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));
        $paginator = $query->latest('id')->paginate($perPage);

        return DocumentResource::collection($paginator)->additional([
            'stats' => [
                'total' => $pending + $verified + $rejected,
                'pending' => $pending,
                'verified' => $verified,
                'rejected' => $rejected,
            ],
            'document_types' => collect(Document::DOCUMENT_TYPES)->map(fn ($cfg, $key) => [
                'value' => $key,
                'label' => $cfg['label'],
                'required_for_admission' => $cfg['required_for_admission'],
            ])->values()->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        // Authorize target ownership/scope before running `exists:` DB validation to prevent ID probing
        if ($request->filled('admission_application_id') && ! $user->hasAnyPermission(['documents.manage', 'admissions.manage'])) {
            abort(403, 'Unauthorized to attach documents to admission applications.');
        }
        if ($request->filled('user_id') && (int) $request->input('user_id') !== (int) $user->id && ! $user->hasPermission('documents.manage')) {
            abort(403, 'Unauthorized to upload documents for other users.');
        }

        $validated = $request->validate([
            'file' => ['required', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png'],
            'document_type' => ['required', 'string', 'max:100'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'admission_application_id' => ['nullable', 'integer', 'exists:admission_applications,id'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $user = $request->user();
        $applicationId = isset($validated['admission_application_id']) ? (int) $validated['admission_application_id'] : null;

        if ($applicationId !== null) {
            if (! $user->hasAnyPermission(['documents.manage', 'admissions.manage'])) {
                abort(403, 'Unauthorized to attach documents to admission applications.');
            }
            $app = AdmissionApplication::with('student')->findOrFail($applicationId);
            $targetUserId = isset($validated['user_id'])
                ? (int) $validated['user_id']
                : ($app->student?->user_id ? (int) $app->student->user_id : null);
        } else {
            $targetUserId = (int) ($validated['user_id'] ?? $user->id);
            if ($targetUserId !== (int) $user->id && ! $user->hasPermission('documents.manage')) {
                abort(403, 'Unauthorized to upload documents for other users.');
            }
        }

        try {
            $document = $this->service->upload(
                $request->file('file'),
                $targetUserId,
                $user->id,
                $validated['document_type'],
                $applicationId,
                $validated['notes'] ?? null
            );

            return response()->json([
                'message' => 'Document uploaded cleanly.',
                'data' => new DocumentResource($document->load(['uploader:id,name,username'])),
            ], 201);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function download(Request $request, Document $document): StreamedResponse|BinaryFileResponse
    {
        $this->authorize('download', $document);
        $this->service->assertSafeStoragePath((string) $document->file_path);

        return Storage::disk('local')->download($document->file_path, $document->file_name);
    }

    public function preview(Request $request, Document $document): StreamedResponse|BinaryFileResponse
    {
        $this->authorize('download', $document);
        $this->service->assertSafeStoragePath((string) $document->file_path);

        $mime = in_array($document->mime_type, ['application/pdf', 'image/jpeg', 'image/png'], true)
            ? $document->mime_type
            : 'application/octet-stream';

        return Storage::disk('local')->response($document->file_path, $document->file_name, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="'.addslashes((string) $document->file_name).'"',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    public function verify(Request $request, Document $document): JsonResponse
    {
        $this->authorize('verify', $document);

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $verified = $this->service->verify($document, $request->user()->id, $validated['notes'] ?? null);

        return response()->json([
            'message' => 'Document verified cleanly.',
            'data' => new DocumentResource($verified),
        ]);
    }

    public function reject(Request $request, Document $document): JsonResponse
    {
        $this->authorize('verify', $document);

        $validated = $request->validate([
            'rejection_reason' => ['required', 'string', 'max:1000'],
        ]);

        $rejected = $this->service->reject($document, $request->user()->id, $validated['rejection_reason']);

        return response()->json([
            'message' => 'Document rejected with reason.',
            'data' => new DocumentResource($rejected),
        ]);
    }

    public function replace(Request $request, Document $document): JsonResponse
    {
        $this->authorize('replace', $document);

        $validated = $request->validate([
            'file' => ['required', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $replacement = $this->service->replace(
                $document,
                $request->file('file'),
                $request->user()->id,
                $validated['notes'] ?? null
            );

            return response()->json([
                'message' => 'Replacement document uploaded cleanly.',
                'data' => new DocumentResource($replacement->load(['uploader:id,name,username'])),
            ], 201);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function destroy(Request $request, Document $document): JsonResponse
    {
        $this->authorize('delete', $document);

        $this->service->delete($document);

        return response()->json(null, 204);
    }
}
