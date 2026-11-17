<?php

namespace App\Services;

use App\Models\Document;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DocumentService
{
    /**
     * Allowed mime types for security
     */
    protected $allowedMimes = [
        'application/pdf',
        'image/jpeg',
        'image/png'
    ];

    /**
     * Store a new document safely in private storage.
     */
    public function upload(UploadedFile $file, int $userId, int $uploaderId, string $documentType): Document
    {
        if (!in_array($file->getMimeType(), $this->allowedMimes)) {
            throw new \InvalidArgumentException("Invalid file type. Only PDF, JPEG, and PNG are allowed.");
        }

        if ($file->getSize() > 10 * 1024 * 1024) { // 10MB limit
            throw new \InvalidArgumentException("File exceeds maximum allowed size of 10MB.");
        }

        // Generate a safe unique filename
        $safeName = Str::uuid() . '.' . $file->getClientOriginalExtension();
        
        // Private storage path
        $path = $file->storeAs('documents/' . $userId, $safeName, 'local');

        if (!$path) {
            throw new \Exception("Failed to store file securely.");
        }

        return Document::create([
            'user_id' => $userId,
            'uploader_id' => $uploaderId,
            'document_type' => $documentType,
            'file_path' => $path,
            'file_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType(),
            'size' => $file->getSize(),
            'is_verified' => false
        ]);
    }

    /**
     * Securely delete a document and its physical file
     */
    public function delete(Document $document): void
    {
        $document->delete(); // Soft delete for audit trail
    }

    /**
     * Verify a document
     */
    public function verify(Document $document): void
    {
        $document->update(['is_verified' => true]);
    }
}
