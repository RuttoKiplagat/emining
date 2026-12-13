<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\DocumentVerificationStatus;
use App\Models\Document;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DocumentService
{
    /**
     * Strict magic-byte MIME allowlist mapped to canonical safe extensions.
     *
     * @var array<string, string>
     */
    public const MIME_TO_EXTENSION = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];

    /**
     * Client extensions explicitly permitted alongside matching MIME type.
     *
     * @var array<int, string>
     */
    public const ALLOWED_CLIENT_EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png'];

    public const MAX_SIZE_BYTES = 10485760; // 10 MB

    /**
     * Store a new document safely on the private local disk.
     */
    public function upload(
        UploadedFile $file,
        ?int $userId,
        ?int $uploaderId,
        string $documentType,
        ?int $admissionApplicationId = null,
        ?string $notes = null,
        int $version = 1
    ): Document {
        if ($userId === null && $admissionApplicationId === null) {
            throw new \InvalidArgumentException('A document must be linked to a user or an admission application.');
        }

        $detectedMime = (string) $file->getMimeType();
        if (! isset(self::MIME_TO_EXTENSION[$detectedMime])) {
            throw new \InvalidArgumentException('Invalid file type. Only PDF, JPEG, and PNG documents are allowed.');
        }

        $clientExt = strtolower((string) $file->getClientOriginalExtension());
        if ($clientExt !== '' && ! in_array($clientExt, self::ALLOWED_CLIENT_EXTENSIONS, true)) {
            throw new \InvalidArgumentException('Disallowed file extension detected.');
        }

        $size = (int) $file->getSize();
        if ($size <= 0 || $size > self::MAX_SIZE_BYTES) {
            throw new \InvalidArgumentException('File must be between 1 byte and 10MB.');
        }

        // Extension derived strictly from validated MIME map, never raw user filename
        $canonicalExt = self::MIME_TO_EXTENSION[$detectedMime];
        $safeStorageName = Str::uuid().'.'.$canonicalExt;
        $directory = $userId !== null
            ? "documents/{$userId}"
            : "documents/applications/{$admissionApplicationId}";

        $path = $file->storeAs($directory, $safeStorageName, 'local');
        if (! $path) {
            throw new \RuntimeException('Failed to store document in private storage.');
        }

        $sanitizedOriginal = $this->sanitizeDisplayFilename($file->getClientOriginalName(), $safeStorageName);

        return Document::create([
            'user_id' => $userId,
            'admission_application_id' => $admissionApplicationId,
            'uploader_id' => $uploaderId,
            'document_type' => trim($documentType),
            'file_path' => $path,
            'file_name' => $sanitizedOriginal,
            'mime_type' => $detectedMime,
            'size' => $size,
            'is_verified' => false,
            'verification_status' => DocumentVerificationStatus::PENDING->value,
            'version' => max(1, $version),
            'notes' => $notes !== null ? trim($notes) : null,
        ]);
    }

    /**
     * Upload a replacement version linked atomically to its predecessor.
     */
    public function replace(
        Document $existing,
        UploadedFile $file,
        ?int $uploaderId,
        ?string $notes = null
    ): Document {
        return DB::transaction(function () use ($existing, $file, $uploaderId, $notes) {
            $locked = Document::where('id', $existing->id)->lockForUpdate()->firstOrFail();

            if ($locked->replaced_by_document_id !== null) {
                throw ValidationException::withMessages([
                    'file' => 'This document version has already been superseded.',
                ]);
            }

            $replacement = $this->upload(
                $file,
                $locked->user_id,
                $uploaderId,
                $locked->document_type,
                $locked->admission_application_id,
                $notes,
                ((int) $locked->version) + 1
            );

            $locked->update([
                'replaced_by_document_id' => $replacement->id,
            ]);

            return $replacement;
        });
    }

    /**
     * Verify a document and record reviewer/timestamp metadata.
     */
    public function verify(Document $document, ?int $verifierId = null, ?string $notes = null): Document
    {
        return DB::transaction(function () use ($document, $verifierId, $notes) {
            $locked = Document::where('id', $document->id)->lockForUpdate()->firstOrFail();

            if ($locked->replaced_by_document_id !== null) {
                throw ValidationException::withMessages([
                    'document' => 'Cannot verify an older superseded document version.',
                ]);
            }

            $locked->update([
                'is_verified' => true,
                'verification_status' => DocumentVerificationStatus::VERIFIED->value,
                'verified_by' => $verifierId,
                'verified_at' => now(),
                'rejected_by' => null,
                'rejected_at' => null,
                'rejection_reason' => null,
                'notes' => $notes !== null ? trim($notes) : $locked->notes,
            ]);

            return $locked->fresh(['verifiedBy:id,name,username', 'rejectedBy:id,name,username']);
        });
    }

    /**
     * Reject a document with a mandatory audit reason.
     */
    public function reject(Document $document, int $reviewerId, string $reason): Document
    {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw ValidationException::withMessages([
                'rejection_reason' => 'A rejection reason is required.',
            ]);
        }

        return DB::transaction(function () use ($document, $reviewerId, $cleanReason) {
            $locked = Document::where('id', $document->id)->lockForUpdate()->firstOrFail();

            if ($locked->replaced_by_document_id !== null) {
                throw ValidationException::withMessages([
                    'document' => 'Cannot reject an older superseded document version.',
                ]);
            }

            $locked->update([
                'is_verified' => false,
                'verification_status' => DocumentVerificationStatus::REJECTED->value,
                'rejected_by' => $reviewerId,
                'rejected_at' => now(),
                'rejection_reason' => $cleanReason,
                'verified_by' => null,
                'verified_at' => null,
            ]);

            return $locked->fresh(['verifiedBy:id,name,username', 'rejectedBy:id,name,username']);
        });
    }

    /**
     * Soft-delete a document record for audit retention.
     */
    public function delete(Document $document): void
    {
        $document->delete();
    }

    /**
     * Bind application documents cleanly onto the newly converted student's User account.
     */
    public function transferApplicationDocumentsToUser(int $applicationId, int $userId): int
    {
        return Document::where('admission_application_id', $applicationId)
            ->whereNull('user_id')
            ->update(['user_id' => $userId]);
    }

    /**
     * Validate private disk storage path against path traversal before reading/streaming.
     */
    public function assertSafeStoragePath(string $path): void
    {
        $normalized = str_replace('\\', '/', $path);
        if (
            ! str_starts_with($normalized, 'documents/')
            || str_contains($normalized, '..')
            || str_contains($normalized, "\0")
            || str_starts_with($normalized, '/')
        ) {
            abort(403, 'Unsafe document storage path blocked.');
        }

        if (! Storage::disk('local')->exists($path)) {
            abort(404, 'File not found on server.');
        }
    }

    private function sanitizeDisplayFilename(string $rawName, string $fallback): string
    {
        $clean = str_replace(["\0", '\\', '/'], '_', basename(str_replace('\\', '/', $rawName)));
        $clean = preg_replace('/[^\w.\-\s()]/u', '_', $clean) ?? $fallback;
        $clean = trim($clean);
        if ($clean === '' || $clean === '.' || $clean === '..') {
            return $fallback;
        }

        return Str::limit($clean, 180, '');
    }
}
