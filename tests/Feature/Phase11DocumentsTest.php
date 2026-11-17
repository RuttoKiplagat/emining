<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use App\Models\User;
use App\Models\Document;

class Phase11DocumentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_upload_document()
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $file = UploadedFile::fake()->create('test.pdf', 100, 'application/pdf');

        $response = $this->actingAs($user)->postJson('/api/documents', [
            'file' => $file,
            'document_type' => 'transcript'
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('documents', [
            'user_id' => $user->id,
            'file_name' => 'test.pdf'
        ]);
        
        Storage::disk('local')->assertExists($response->json('data.file_path'));
    }

    public function test_prevents_unauthorized_download()
    {
        Storage::fake('local');

        $owner = User::factory()->create();
        $otherUser = User::factory()->create();

        $doc = Document::create([
            'user_id' => $owner->id,
            'document_type' => 'id_copy',
            'file_path' => 'documents/' . $owner->id . '/test.pdf',
            'file_name' => 'test.pdf',
            'mime_type' => 'application/pdf',
            'size' => 100
        ]);

        // Attempt to download as other user
        $response = $this->actingAs($otherUser)->getJson('/api/documents/' . $doc->id . '/download');
        $response->assertStatus(403);
    }
}
