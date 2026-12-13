<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\EnrollmentStatus;
use App\Models\AcademicYear;
use App\Models\AdmissionApplication;
use App\Models\AuditLog;
use App\Models\ClassGroup;
use App\Models\Department;
use App\Models\Document;
use App\Models\Intake;
use App\Models\Program;
use App\Models\Role;
use App\Models\Semester;
use App\Models\StudentAccount;
use App\Models\StudentEnrollment;
use App\Models\StudentProfile;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Stage7AdmissionsManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
    }

    private function createUserWithRole(string $slug, array $overrides = []): User
    {
        $user = User::factory()->create(array_merge(['is_active' => true], $overrides));
        $role = Role::where('slug', $slug)->firstOrFail();
        $user->roles()->attach($role->id);

        return $user->fresh('roles');
    }

    /**
     * @return array<string, mixed>
     */
    private function seedAdmissionsFixtures(): array
    {
        $superAdmin = $this->createUserWithRole('super_admin', ['username' => 's7_super']);
        $admin = $this->createUserWithRole('admin', ['username' => 's7_admin']);
        $registrar = $this->createUserWithRole('registrar', ['username' => 's7_reg']);
        $admissions = $this->createUserWithRole('admissions_officer', ['username' => 's7_adms']);
        $finance = $this->createUserWithRole('finance_officer', ['username' => 's7_fin']);
        $teacher = $this->createUserWithRole('teacher', ['username' => 's7_teach']);
        $studentUser = $this->createUserWithRole('student', ['username' => 's7_stu']);

        $dept = Department::create([
            'code' => 'S7-ICT',
            'name' => 'School of Computing & Information',
            'is_active' => true,
        ]);

        $progActive = Program::create([
            'department_id' => $dept->id,
            'code' => 'S7-DICT',
            'name' => 'Diploma in Software Systems',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);

        $progOther = Program::create([
            'department_id' => $dept->id,
            'code' => 'S7-DBUS',
            'name' => 'Diploma in Accounting',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);

        $progInactive = Program::create([
            'department_id' => $dept->id,
            'code' => 'S7-OLD',
            'name' => 'Archived Program',
            'level' => 'Certificate',
            'duration_months' => 12,
            'is_active' => false,
        ]);

        $ayActive = AcademicYear::create([
            'code' => 'S7-AY26',
            'name' => '2026 Stage7 Academic Year',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_current' => true,
            'is_active' => true,
        ]);

        $semActive = Semester::create([
            'academic_year_id' => $ayActive->id,
            'code' => 'S7-SEM1',
            'name' => 'Semester 1',
            'start_date' => '2026-01-10',
            'end_date' => '2026-06-30',
            'is_current' => true,
            'is_active' => true,
        ]);

        $intakeOpen = Intake::create([
            'academic_year_id' => $ayActive->id,
            'name' => 'Stage7 September 2026 Intake',
            'start_date' => '2026-09-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
        ]);

        $intakeClosed = Intake::create([
            'academic_year_id' => $ayActive->id,
            'name' => 'Closed Intake',
            'start_date' => '2025-01-01',
            'end_date' => '2025-03-01',
            'is_active' => false,
        ]);

        $classDict = ClassGroup::create([
            'code' => 'S7-DICT-26A',
            'name' => 'DICT Cohort 2026 A',
            'program_id' => $progActive->id,
            'academic_year_id' => $ayActive->id,
            'semester_id' => $semActive->id,
            'intake_id' => $intakeOpen->id,
            'capacity' => 30,
            'is_active' => true,
        ]);

        $classOther = ClassGroup::create([
            'code' => 'S7-DBUS-26A',
            'name' => 'DBUS Cohort 2026 A',
            'program_id' => $progOther->id,
            'academic_year_id' => $ayActive->id,
            'semester_id' => $semActive->id,
            'intake_id' => $intakeOpen->id,
            'capacity' => 30,
            'is_active' => true,
        ]);

        return compact(
            'superAdmin', 'admin', 'registrar', 'admissions', 'finance', 'teacher', 'studentUser',
            'dept', 'progActive', 'progOther', 'progInactive', 'ayActive', 'semActive',
            'intakeOpen', 'intakeClosed', 'classDict', 'classOther'
        );
    }

    public function test_public_application_submission_duplicate_guard_and_safe_status_tracking(): void
    {
        Storage::fake('local');
        $fx = $this->seedAdmissionsFixtures();

        // 1. Public dropdown options exclude inactive programs and intakes
        $opts = $this->getJson('/api/admissions/public/options')->assertOk();
        $progIds = collect($opts->json('data.programs'))->pluck('id')->all();
        $intakeIds = collect($opts->json('data.intakes'))->pluck('id')->all();
        $this->assertContains($fx['progActive']->id, $progIds);
        $this->assertNotContains($fx['progInactive']->id, $progIds);
        $this->assertContains($fx['intakeOpen']->id, $intakeIds);
        $this->assertNotContains($fx['intakeClosed']->id, $intakeIds);

        // 2. Reject inactive program / inactive intake cleanly (422)
        $this->postJson('/api/admissions/public/applications', [
            'first_name' => 'Bad',
            'last_name' => 'Intake',
            'phone' => '+254700000101',
            'dob' => '2004-05-10',
            'gender' => 'Male',
            'program_id' => $fx['progActive']->id,
            'intake_id' => $fx['intakeClosed']->id,
        ])->assertStatus(422);

        $this->postJson('/api/admissions/public/applications', [
            'first_name' => 'Bad',
            'last_name' => 'Program',
            'phone' => '+254700000102',
            'dob' => '2004-05-10',
            'gender' => 'Male',
            'program_id' => $fx['progInactive']->id,
            'intake_id' => $fx['intakeOpen']->id,
        ])->assertStatus(422);

        // 3. Valid public submission with multipart documents stored on private local disk
        $idPdf = UploadedFile::fake()->create('national_id.pdf', 250, 'application/pdf');
        $transcriptImg = UploadedFile::fake()->create('kcse_slip.png', 200, 'image/png');

        $submitRes = $this->post('/api/admissions/public/applications', [
            'first_name' => 'Amina',
            'last_name' => 'Ochieng',
            'email' => 'amina.ochieng@stage7.test',
            'phone' => '+254711223344',
            'dob' => '2005-03-14',
            'gender' => 'Female',
            'national_id' => '41234567',
            'address' => 'Eldoret Town',
            'guardian_name' => 'Grace Ochieng',
            'guardian_relationship' => 'Mother',
            'guardian_phone' => '+254722111000',
            'program_id' => $fx['progActive']->id,
            'intake_id' => $fx['intakeOpen']->id,
            'documents' => [
                'national_id' => $idPdf,
                'transcript' => $transcriptImg,
            ],
        ], ['Accept' => 'application/json']);

        $submitRes->assertStatus(201);
        $ref = (string) $submitRes->json('data.reference_number');
        $appId = (int) $submitRes->json('data.id');
        $this->assertStringStartsWith('APP-', $ref);
        $this->assertSame('submitted', $submitRes->json('data.status'));
        $this->assertSame(2, $submitRes->json('data.documents_count'));

        // Verify stored files physically exist on private local disk and path follows documents/applications/{id}/uuid.ext
        $docs = Document::where('admission_application_id', $appId)->get();
        $this->assertCount(2, $docs);
        foreach ($docs as $doc) {
            $this->assertNull($doc->user_id);
            $this->assertStringStartsWith("documents/applications/{$appId}/", $doc->file_path);
            Storage::disk('local')->assertExists($doc->file_path);
        }

        // 4. Duplicate email or national ID in same intake fails with HTTP 422 (NOT 500)
        $this->postJson('/api/admissions/public/applications', [
            'first_name' => 'Duplicate',
            'last_name' => 'Email',
            'email' => 'AMINA.OCHIENG@STAGE7.TEST',
            'phone' => '+254799999999',
            'dob' => '2005-01-01',
            'gender' => 'Female',
            'program_id' => $fx['progActive']->id,
            'intake_id' => $fx['intakeOpen']->id,
        ])->assertStatus(422);

        $this->postJson('/api/admissions/public/applications', [
            'first_name' => 'Duplicate',
            'last_name' => 'Nid',
            'email' => 'different@stage7.test',
            'phone' => '+254788888888',
            'dob' => '2005-01-01',
            'gender' => 'Female',
            'national_id' => '41234567',
            'program_id' => $fx['progActive']->id,
            'intake_id' => $fx['intakeOpen']->id,
        ])->assertStatus(422);

        // 5. Public status tracker requires exact reference AND contact, and leaks zero sensitive PII
        $this->postJson('/api/admissions/public/status', [
            'reference_number' => $ref,
            'contact' => 'wrong@stage7.test',
        ])->assertStatus(422);

        $trackRes = $this->postJson('/api/admissions/public/status', [
            'reference_number' => $ref,
            'contact' => 'amina.ochieng@stage7.test',
        ])->assertOk();
        $this->assertSame($ref, $trackRes->json('data.reference_number'));
        $this->assertArrayNotHasKey('national_id', $trackRes->json('data'));
        $this->assertArrayNotHasKey('guardian_phone', $trackRes->json('data'));
        $this->assertCount(2, $trackRes->json('data.documents'));
    }

    public function test_controlled_lifecycle_transitions_document_verification_and_conversion_to_student_and_enrollment(): void
    {
        Storage::fake('local');
        $fx = $this->seedAdmissionsFixtures();

        // 1. Staff creates Draft application, edits it, attaches docs, and submits
        $draftRes = $this->actingAs($fx['admissions'])->postJson('/api/admissions/applications', [
            'first_name' => 'Brian',
            'last_name' => 'Kiprop',
            'email' => 'brian.kiprop@stage7.test',
            'phone' => '+254701112233',
            'dob' => '2004-06-15',
            'gender' => 'Male',
            'national_id' => '39887766',
            'address' => 'Kabarnet',
            'guardian_name' => 'Peter Kiprop',
            'guardian_relationship' => 'Father',
            'guardian_phone' => '+254722888999',
            'program_id' => $fx['progActive']->id,
            'intake_id' => $fx['intakeOpen']->id,
            'save_as_draft' => true,
        ])->assertStatus(201);

        $appId = (int) $draftRes->json('data.id');
        $this->assertSame('draft', $draftRes->json('data.status'));

        // Cannot approve or convert straight from Draft (state bypass guard)
        $this->actingAs($fx['admissions'])->postJson("/api/admissions/applications/{$appId}/decision", [
            'decision' => 'approved',
        ])->assertStatus(422);
        $this->actingAs($fx['admissions'])->postJson("/api/admissions/applications/{$appId}/convert")->assertStatus(422);

        // Update draft academic metadata cleanly
        $this->actingAs($fx['admissions'])->putJson("/api/admissions/applications/{$appId}", [
            'previous_institution' => 'Baringo High School',
            'highest_qualification' => 'KCSE',
            'qualification_year' => 2023,
            'qualification_grade' => 'B+',
            'academic_year_id' => $fx['ayActive']->id,
        ])->assertOk();

        // Attach National ID & blurry Transcript
        $nidUpload = $this->actingAs($fx['admissions'])->post("/api/admissions/applications/{$appId}/documents", [
            'file' => UploadedFile::fake()->create('id.pdf', 120, 'application/pdf'),
            'document_type' => 'national_id',
        ], ['Accept' => 'application/json'])->assertStatus(201);
        $nidDocId = (int) $nidUpload->json('data.id');

        $trUpload = $this->actingAs($fx['admissions'])->post("/api/admissions/applications/{$appId}/documents", [
            'file' => UploadedFile::fake()->create('blurry.pdf', 120, 'application/pdf'),
            'document_type' => 'transcript',
        ], ['Accept' => 'application/json'])->assertStatus(201);
        $trDocId = (int) $trUpload->json('data.id');

        // Submit draft -> Under Review -> Request Missing Docs (reject blurry doc)
        $this->actingAs($fx['admissions'])->postJson("/api/admissions/applications/{$appId}/submit")->assertOk();
        $this->actingAs($fx['admissions'])->postJson("/api/admissions/applications/{$appId}/start-review")->assertOk();

        $this->actingAs($fx['admissions'])
            ->postJson("/api/admissions/applications/{$appId}/documents/{$nidDocId}/verify")
            ->assertOk();

        $this->actingAs($fx['admissions'])
            ->postJson("/api/admissions/applications/{$appId}/documents/{$trDocId}/reject", [
                'rejection_reason' => 'Scanned copy unreadable',
            ])
            ->assertOk();

        // Request missing docs requires notes
        $this->actingAs($fx['admissions'])->postJson("/api/admissions/applications/{$appId}/request-documents", [
            'missing_documents_notes' => '',
        ])->assertStatus(422);

        $this->actingAs($fx['admissions'])->postJson("/api/admissions/applications/{$appId}/request-documents", [
            'missing_documents_notes' => 'Please upload a clear transcript scan.',
        ])->assertOk();

        // Resubmit & resume review; still blocked from approval while rejected doc has NOT been replaced!
        $this->actingAs($fx['admissions'])->postJson("/api/admissions/applications/{$appId}/start-review")->assertOk();
        $this->actingAs($fx['admissions'])->postJson("/api/admissions/applications/{$appId}/decision", [
            'decision' => 'approved',
        ])->assertStatus(422);

        // Replace rejected transcript with clean PDF & verify it
        $replaceRes = $this->actingAs($fx['admissions'])->post("/api/documents/{$trDocId}/replace", [
            'file' => UploadedFile::fake()->create('clear_transcript.pdf', 180, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertStatus(201);
        $newTrDocId = (int) $replaceRes->json('data.id');
        $this->assertSame(2, $replaceRes->json('data.version'));

        $this->actingAs($fx['admissions'])
            ->postJson("/api/admissions/applications/{$appId}/documents/{$newTrDocId}/verify")
            ->assertOk();

        // Now Approve (offer issued — NO student yet!) -> Accept -> Convert atomically!
        $decRes = $this->actingAs($fx['admissions'])->postJson("/api/admissions/applications/{$appId}/decision", [
            'decision' => 'approved',
            'review_notes' => 'All entry criteria verified',
        ])->assertOk();
        $this->assertSame('approved', $decRes->json('data.status'));
        $this->assertNull($decRes->json('data.created_student_id'));

        // Cannot convert before acceptance
        $this->actingAs($fx['admissions'])->postJson("/api/admissions/applications/{$appId}/convert")->assertStatus(422);

        $accRes = $this->actingAs($fx['admissions'])->postJson("/api/admissions/applications/{$appId}/accept", [
            'notes' => 'Signed offer received',
        ])->assertOk();
        $this->assertSame('accepted', $accRes->json('data.status'));
        $this->assertTrue($accRes->json('data.can_convert'));

        // Conversion rollback check: incompatible class cohort fails cleanly with ZERO orphan StudentProfile/User/Enrollment!
        $usersBeforeFail = User::count();
        $studentsBeforeFail = StudentProfile::count();
        $this->actingAs($fx['admissions'])->postJson("/api/admissions/applications/{$appId}/convert", [
            'create_enrollment' => true,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['semActive']->id,
            'class_group_id' => $fx['classOther']->id, // Wrong program!
        ])->assertStatus(422);
        $this->assertSame($usersBeforeFail, User::count());
        $this->assertSame($studentsBeforeFail, StudentProfile::count());
        $this->assertSame('accepted', AdmissionApplication::find($appId)->status);

        // Valid atomic conversion creates Student (EMI/YYYY/NNN) + User + Guardian + StudentAccount (0 charges) + Active Enrollment + Class seat + binds docs!
        $convRes = $this->actingAs($fx['admissions'])->postJson("/api/admissions/applications/{$appId}/convert", [
            'create_enrollment' => true,
            'academic_year_id' => $fx['ayActive']->id,
            'semester_id' => $fx['semActive']->id,
            'class_group_id' => $fx['classDict']->id,
            'conversion_notes' => 'Admitted cleanly into DICT',
        ])->assertOk();

        $this->assertSame('enrolled', $convRes->json('data.status'));
        $studentId = (int) $convRes->json('data.created_student_id');
        $enrollmentId = (int) $convRes->json('data.created_enrollment_id');
        $this->assertGreaterThan(0, $studentId);
        $this->assertGreaterThan(0, $enrollmentId);

        $student = StudentProfile::with(['user', 'guardians', 'studentAccount'])->findOrFail($studentId);
        $this->assertStringStartsWith('EMI/', $student->admission_number);
        $this->assertCount(1, $student->guardians);
        $this->assertSame('Peter Kiprop', $student->guardians->first()->full_name);
        $this->assertNotNull($student->studentAccount);
        $this->assertSame('0.00', (string) $student->studentAccount->total_billed);
        $this->assertCount(0, $student->invoices); // Zero unrequested invoices created automatically

        $enrollment = StudentEnrollment::findOrFail($enrollmentId);
        $this->assertSame($fx['classDict']->id, $enrollment->class_group_id);
        $this->assertSame(EnrollmentStatus::ACTIVE, $enrollment->status);

        // Linked documents now belong to the converted student's User so /my-documents sees them!
        $this->assertDatabaseHas('documents', ['id' => $nidDocId, 'user_id' => $student->user_id]);
        $this->assertDatabaseHas('documents', ['id' => $newTrDocId, 'user_id' => $student->user_id]);

        // Repeat conversion blocked cleanly (422)
        $this->actingAs($fx['admissions'])->postJson("/api/admissions/applications/{$appId}/convert")->assertStatus(422);

        // Full audit status history timeline verified
        $detail = $this->actingAs($fx['admissions'])->getJson("/api/admissions/applications/{$appId}")->assertOk();
        $actions = collect($detail->json('data.status_histories'))->pluck('action')->all();
        $this->assertContains('converted_to_student', $actions);
        $this->assertContains('accepted', $actions);
        $this->assertContains('approved', $actions);
        $this->assertContains('documents_required', $actions);
    }

    public function test_rejected_terminal_lock_and_soft_deleted_user_conflict_guards(): void
    {
        $fx = $this->seedAdmissionsFixtures();

        $app = AdmissionApplication::create([
            'reference_number' => 'APP-2026-990001',
            'first_name' => 'Term',
            'last_name' => 'Test',
            'email' => 'term.test@stage7.test',
            'phone' => '+254700990001',
            'dob' => '2003-08-01',
            'gender' => 'Male',
            'program_id' => $fx['progActive']->id,
            'intake_id' => $fx['intakeOpen']->id,
            'status' => 'submitted',
        ]);

        // Decision reject requires reason
        $this->actingAs($fx['admissions'])->postJson("/api/admissions/applications/{$app->id}/decision", [
            'decision' => 'rejected',
        ])->assertStatus(422);

        $this->actingAs($fx['admissions'])->postJson("/api/admissions/applications/{$app->id}/decision", [
            'decision' => 'rejected',
            'rejection_reason' => 'Does not meet minimum grade',
        ])->assertOk();

        // Terminal lock: rejected CANNOT transition to under_review or approved or accepted
        $this->actingAs($fx['admissions'])->postJson("/api/admissions/applications/{$app->id}/start-review")->assertStatus(422);
        $this->actingAs($fx['admissions'])->postJson("/api/admissions/applications/{$app->id}/review", ['status' => 'under_review'])->assertStatus(422);
        $this->actingAs($fx['admissions'])->postJson("/api/admissions/applications/{$app->id}/decision", ['decision' => 'approved'])->assertStatus(422);
        $this->actingAs($fx['admissions'])->postJson("/api/admissions/applications/{$app->id}/convert")->assertStatus(422);

        // Soft-deleted conflicting email blocked with 422 before SQL crash on conversion
        $trashedUser = User::factory()->create(['email' => 'soft.deleted@stage7.test']);
        $trashedUser->delete();

        $appConflict = AdmissionApplication::create([
            'reference_number' => 'APP-2026-990002',
            'first_name' => 'Conflict',
            'last_name' => 'Applicant',
            'email' => 'soft.deleted@stage7.test',
            'phone' => '+254700990002',
            'dob' => '2003-09-01',
            'gender' => 'Female',
            'program_id' => $fx['progActive']->id,
            'intake_id' => $fx['intakeOpen']->id,
            'status' => 'accepted',
        ]);

        $this->actingAs($fx['admissions'])->postJson("/api/admissions/applications/{$appConflict->id}/convert")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }

    public function test_document_upload_security_spoofing_traversal_and_idor_guards(): void
    {
        Storage::fake('local');
        $fx = $this->seedAdmissionsFixtures();
        $otherStudent = $this->createUserWithRole('student', ['username' => 's7_stu2']);

        // 1. Disallowed executable/script extension spoofed with allowed MIME or bad MIME must return 422
        $fakePhp = UploadedFile::fake()->create('exploit.php', 10, 'application/pdf');
        $this->actingAs($fx['studentUser'])->postJson('/api/documents', [
            'file' => $fakePhp,
            'document_type' => 'national_id',
        ])->assertStatus(422);

        $txtFile = UploadedFile::fake()->create('notes.txt', 10, 'text/plain');
        $this->actingAs($fx['studentUser'])->postJson('/api/documents', [
            'file' => $txtFile,
            'document_type' => 'national_id',
        ])->assertStatus(422);

        // 2. Student A uploads own valid PDF; Student B is blocked (403) from download, preview, replace, verify, delete
        $validRes = $this->actingAs($fx['studentUser'])->postJson('/api/documents', [
            'file' => UploadedFile::fake()->create('../etc/passwd/my_id.pdf', 120, 'application/pdf'),
            'document_type' => 'national_id',
        ])->assertStatus(201);

        $docId = (int) $validRes->json('data.id');
        $this->assertArrayNotHasKey('file_path', $validRes->json('data'));
        $doc = Document::findOrFail($docId);
        $this->assertStringNotContainsString('..', $doc->file_name);
        $this->assertStringEndsWith('.pdf', $doc->file_path);

        $this->actingAs($otherStudent)->getJson("/api/documents/{$docId}/download")->assertStatus(403);
        $this->actingAs($otherStudent)->getJson("/api/documents/{$docId}/preview")->assertStatus(403);
        $this->actingAs($otherStudent)->postJson("/api/documents/{$docId}/verify")->assertStatus(403);
        $this->actingAs($otherStudent)->postJson("/api/documents/{$docId}/replace", [
            'file' => UploadedFile::fake()->create('new.pdf', 100, 'application/pdf'),
        ])->assertStatus(403);
        $this->actingAs($otherStudent)->deleteJson("/api/documents/{$docId}")->assertStatus(403);

        // 3. Safe inline preview emits nosniff + sandbox CSP headers for owner
        $previewRes = $this->actingAs($fx['studentUser'])->get("/api/documents/{$docId}/preview");
        $previewRes->assertOk();
        $this->assertSame('nosniff', $previewRes->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('sandbox', (string) $previewRes->headers->get('Content-Security-Policy'));

        // 4. Path traversal stored path blocked cleanly if DB row ever corrupted
        $doc->update(['file_path' => '../../.env']);
        $this->actingAs($fx['studentUser'])->getJson("/api/documents/{$docId}/download")->assertStatus(403);
        $this->actingAs($fx['studentUser'])->getJson("/api/documents/{$docId}/preview")->assertStatus(403);
    }

    public function test_seven_role_rbac_and_admissions_officer_permission_boundaries(): void
    {
        $fx = $this->seedAdmissionsFixtures();

        $app = AdmissionApplication::create([
            'reference_number' => 'APP-2026-770001',
            'first_name' => 'Rbac',
            'last_name' => 'Candidate',
            'email' => 'rbac.cand@stage7.test',
            'phone' => '+254700770001',
            'dob' => '2004-04-04',
            'gender' => 'Female',
            'program_id' => $fx['progActive']->id,
            'intake_id' => $fx['intakeOpen']->id,
            'status' => 'accepted',
        ]);

        // Unauthenticated blocked from protected admissions & documents APIs
        $this->getJson('/api/admissions/applications')->assertStatus(401);
        $this->getJson('/api/admissions/lookups')->assertStatus(401);
        $this->getJson('/api/documents')->assertStatus(401);

        // Registrar has admissions.view (can list/view/lookups), but CANNOT create, decide, accept, or convert!
        $this->actingAs($fx['registrar'])->getJson('/api/admissions/applications')->assertOk();
        $this->actingAs($fx['registrar'])->getJson("/api/admissions/applications/{$app->id}")->assertOk();
        $this->actingAs($fx['registrar'])->getJson('/api/admissions/lookups')->assertOk();
        $this->actingAs($fx['registrar'])->postJson("/api/admissions/applications/{$app->id}/decision", ['decision' => 'rejected', 'rejection_reason' => 'test'])->assertStatus(403);
        $this->actingAs($fx['registrar'])->postJson("/api/admissions/applications/{$app->id}/convert")->assertStatus(403);

        // Finance Officer, Teacher, Student blocked completely (403) from Admissions endpoints
        foreach ([$fx['finance'], $fx['teacher'], $fx['studentUser']] as $unauthorized) {
            $this->actingAs($unauthorized)->getJson('/api/admissions/applications')->assertStatus(403);
            $this->actingAs($unauthorized)->getJson('/api/admissions/lookups')->assertStatus(403);
            $this->actingAs($unauthorized)->getJson("/api/admissions/applications/{$app->id}")->assertStatus(403);
            $this->actingAs($unauthorized)->postJson('/api/admissions/applications', [])->assertStatus(403);
            $this->actingAs($unauthorized)->postJson("/api/admissions/applications/{$app->id}/decision", ['decision' => 'approved'])->assertStatus(403);
            $this->actingAs($unauthorized)->postJson("/api/admissions/applications/{$app->id}/convert")->assertStatus(403);
        }

        // Admissions Officer holds admissions.*, students.view_all/create, enrollments.view, departments.view, programs.view
        // WITHOUT documents.view_all or intakes.view (preserving exact 7-link sidebar!)
        $this->assertFalse($fx['admissions']->hasPermission('documents.view_all'));
        $this->assertFalse($fx['admissions']->hasPermission('intakes.view'));

        // Student, Teacher, Finance CANNOT verify/reject non-owned documents
        $otherDoc = Document::create([
            'user_id' => $fx['studentUser']->id,
            'document_type' => 'national_id',
            'file_path' => 'documents/test_non_app.pdf',
            'file_name' => 'test_non_app.pdf',
            'mime_type' => 'application/pdf',
            'size' => 100,
        ]);
        foreach ([$fx['finance'], $fx['teacher'], $fx['admissions'], $fx['studentUser']] as $user) {
            $this->actingAs($user)->postJson("/api/documents/{$otherDoc->id}/verify")->assertStatus(403);
        }

        // Audit trail logs actions cleanly without leaking secrets
        $this->actingAs($fx['admissions'])->postJson("/api/admissions/applications/{$app->id}/convert")->assertOk();
        $this->assertDatabaseHas('audit_logs', [
            'auditable_type' => AdmissionApplication::class,
            'auditable_id' => $app->id,
        ]);
        $this->assertGreaterThan(0, AuditLog::count());
    }
}
