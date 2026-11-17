<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Services\DocumentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class DocumentController extends Controller
{
    protected $service;

    public function __construct(DocumentService $service)
    {
        $this->service = $service;
    }

    public function index(Request $request)
    {
        $user = $request->user();

        if ($user->hasPermission('documents.view_all')) {
            $documents = Document::with('user')->get();
        } else {
            $documents = Document::where('user_id', $user->id)->get();
        }

        // Strip sensitive info from response
        $documents->makeHidden('file_path');

        return response()->json(['data' => $documents]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'file' => 'required|file|max:10240|mimes:pdf,jpg,jpeg,png',
            'document_type' => 'required|string|max:100'
        ]);

        $user = $request->user();

        // Check if uploader is uploading for another user
        $targetUserId = $request->input('user_id', $user->id);

        if ($targetUserId != $user->id && !$user->hasPermission('documents.manage')) {
            abort(403, 'Unauthorized to upload documents for other users.');
        }

        try {
            $document = $this->service->upload(
                $request->file('file'),
                $targetUserId,
                $user->id,
                $request->input('document_type')
            );
            
            $document->makeHidden('file_path');
            return response()->json(['data' => $document], 201);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function download(Request $request, Document $document)
    {
        $user = $request->user();

        if ($document->user_id !== $user->id && !$user->hasPermission('documents.view_all')) {
            abort(403, 'Unauthorized access to document.');
        }

        if (!Storage::disk('local')->exists($document->file_path)) {
            abort(404, 'File not found on server.');
        }

        return Storage::disk('local')->download($document->file_path, $document->file_name);
    }

    public function verify(Request $request, Document $document)
    {
        if (!$request->user()->hasPermission('documents.verify')) {
            abort(403);
        }

        $this->service->verify($document);
        $document->makeHidden('file_path');
        return response()->json(['data' => $document]);
    }

    public function destroy(Request $request, Document $document)
    {
        $user = $request->user();

        if ($document->user_id !== $user->id && !$user->hasPermission('documents.delete')) {
            abort(403, 'Unauthorized to delete this document.');
        }

        $this->service->delete($document);
        return response()->json(null, 204);
    }
}
