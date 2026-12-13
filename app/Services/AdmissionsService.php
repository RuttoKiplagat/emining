<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AdmissionApplicationStatus;
use App\Enums\EnrollmentStatus;
use App\Models\AcademicYear;
use App\Models\AdmissionApplication;
use App\Models\AdmissionApplicationStatusHistory;
use App\Models\ClassGroup;
use App\Models\Document;
use App\Models\Intake;
use App\Models\Program;
use App\Models\Semester;
use App\Models\StudentProfile;
use App\Models\User;
use Exception;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdmissionsService
{
    public function __construct(
        private StudentService $studentService,
        private StudentEnrollmentService $enrollmentService,
        private DocumentService $documentService,
        private NotificationDispatchService $notifier,
    ) {}

    /**
     * Legacy Phase 9 entry point kept backward-compatible for existing tests and /api/admissions/apply callers.
     */
    public function submitApplication(array $data): AdmissionApplication
    {
        return $this->createApplication(
            $data,
            actor: null,
            throwValidationException: false,
            uploadedDocuments: [],
            defaultSubmittedStatus: $data['status'] ?? AdmissionApplicationStatus::PENDING->value
        );
    }

    /**
     * Create a new application (Draft or Submitted) with optional attached documents and atomic duplicate guard.
     *
     * @param  array<string, UploadedFile>  $uploadedDocuments
     */
    public function createApplication(
        array $data,
        ?User $actor = null,
        bool $throwValidationException = true,
        array $uploadedDocuments = [],
        string $defaultSubmittedStatus = AdmissionApplicationStatus::SUBMITTED->value
    ): AdmissionApplication {
        return DB::transaction(function () use ($data, $actor, $throwValidationException, $uploadedDocuments, $defaultSubmittedStatus) {
            $saveAsDraft = filter_var($data['save_as_draft'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $targetStatus = $saveAsDraft
                ? AdmissionApplicationStatus::DRAFT->value
                : $defaultSubmittedStatus;

            $program = Program::whereNull('deleted_at')->find((int) $data['program_id']);
            if (! $program || ! $program->is_active) {
                $this->fail($throwValidationException, 'program_id', 'Selected academic program is unavailable or inactive.');
            }

            $intake = Intake::whereNull('deleted_at')->find((int) $data['intake_id']);
            if (! $intake || ! $intake->is_active) {
                $this->fail($throwValidationException, 'intake_id', 'Selected admission intake is closed or inactive.');
            }

            [$academicYearId, $semesterId, $classGroupId] = $this->validateAcademicScope(
                $program->id,
                $intake,
                isset($data['academic_year_id']) ? (int) $data['academic_year_id'] : null,
                isset($data['semester_id']) ? (int) $data['semester_id'] : null,
                isset($data['class_group_id']) ? (int) $data['class_group_id'] : null,
                $throwValidationException
            );

            $normalizedEmail = ! empty($data['email']) ? strtolower(trim((string) $data['email'])) : null;
            $normalizedNationalId = ! empty($data['national_id']) ? trim((string) $data['national_id']) : null;

            $this->assertNoDuplicateApplication(
                $intake->id,
                $normalizedEmail,
                $normalizedNationalId,
                null,
                $throwValidationException
            );

            $referenceNumber = $this->generateReferenceNumber();

            $payload = [
                'reference_number' => $referenceNumber,
                'first_name' => trim((string) $data['first_name']),
                'last_name' => trim((string) $data['last_name']),
                'middle_name' => ! empty($data['middle_name']) ? trim((string) $data['middle_name']) : null,
                'email' => $normalizedEmail,
                'phone' => trim((string) $data['phone']),
                'alternative_phone' => ! empty($data['alternative_phone']) ? trim((string) $data['alternative_phone']) : null,
                'dob' => $data['dob'],
                'gender' => $data['gender'],
                'national_id' => $normalizedNationalId,
                'address' => $data['address'] ?? null,
                'previous_institution' => $data['previous_institution'] ?? null,
                'highest_qualification' => $data['highest_qualification'] ?? null,
                'qualification_year' => $data['qualification_year'] ?? null,
                'qualification_grade' => $data['qualification_grade'] ?? null,
                'guardian_name' => $data['guardian_name'] ?? null,
                'guardian_relationship' => $data['guardian_relationship'] ?? null,
                'guardian_phone' => $data['guardian_phone'] ?? null,
                'guardian_email' => ! empty($data['guardian_email']) ? strtolower(trim((string) $data['guardian_email'])) : null,
                'program_id' => $program->id,
                'intake_id' => $intake->id,
                'academic_year_id' => $academicYearId,
                'semester_id' => $semesterId,
                'class_group_id' => $classGroupId,
                'status' => $targetStatus,
                'application_date' => $data['application_date'] ?? now(),
                'submitted_at' => $saveAsDraft ? null : now(),
                'remarks' => $data['remarks'] ?? null,
            ];

            $application = new AdmissionApplication($payload);
            $application->submitted_by = $saveAsDraft ? null : $actor?->id;
            $application->save();

            $this->recordHistory(
                $application,
                null,
                $targetStatus,
                $saveAsDraft ? 'created_draft' : 'submitted',
                null,
                $saveAsDraft ? 'Application saved as draft.' : 'Application submitted for admissions review.',
                $actor?->id
            );

            foreach ($uploadedDocuments as $docType => $file) {
                if ($file instanceof UploadedFile) {
                    $this->documentService->upload(
                        $file,
                        null,
                        $actor?->id,
                        (string) $docType,
                        $application->id
                    );
                }
            }

            if (! $saveAsDraft) {
                $this->notifyNewSubmission($application);
            }

            return $application->fresh(['program', 'intake', 'academicYear', 'semester', 'classGroup', 'documents', 'statusHistories.changedBy']);
        });
    }

    /**
     * Update an editable Draft / Submitted / Documents Required application without altering workflow/conversion fields.
     */
    public function updateApplication(AdmissionApplication $application, array $data, User $actor): AdmissionApplication
    {
        return DB::transaction(function () use ($application, $data, $actor) {
            $locked = AdmissionApplication::where('id', $application->id)->lockForUpdate()->firstOrFail();

            if (! $locked->statusEnum()->isEditableByStaff()) {
                throw ValidationException::withMessages([
                    'status' => "Applications in {$locked->statusEnum()->label()} status cannot be edited directly.",
                ]);
            }

            $programId = (int) ($data['program_id'] ?? $locked->program_id);
            $intakeId = (int) ($data['intake_id'] ?? $locked->intake_id);

            $program = Program::whereNull('deleted_at')->find($programId);
            if (! $program || ! $program->is_active) {
                throw ValidationException::withMessages(['program_id' => 'Selected academic program is unavailable or inactive.']);
            }

            $intake = Intake::whereNull('deleted_at')->find($intakeId);
            if (! $intake || ! $intake->is_active) {
                throw ValidationException::withMessages(['intake_id' => 'Selected admission intake is closed or inactive.']);
            }

            [$academicYearId, $semesterId, $classGroupId] = $this->validateAcademicScope(
                $program->id,
                $intake,
                array_key_exists('academic_year_id', $data) ? ($data['academic_year_id'] ? (int) $data['academic_year_id'] : null) : $locked->academic_year_id,
                array_key_exists('semester_id', $data) ? ($data['semester_id'] ? (int) $data['semester_id'] : null) : $locked->semester_id,
                array_key_exists('class_group_id', $data) ? ($data['class_group_id'] ? (int) $data['class_group_id'] : null) : $locked->class_group_id,
                true
            );

            $normalizedEmail = array_key_exists('email', $data)
                ? (! empty($data['email']) ? strtolower(trim((string) $data['email'])) : null)
                : $locked->email;
            $normalizedNationalId = array_key_exists('national_id', $data)
                ? (! empty($data['national_id']) ? trim((string) $data['national_id']) : null)
                : $locked->national_id;

            $this->assertNoDuplicateApplication(
                $intake->id,
                $normalizedEmail,
                $normalizedNationalId,
                $locked->id,
                true
            );

            $updatable = collect($data)->only([
                'first_name', 'last_name', 'middle_name', 'phone', 'alternative_phone',
                'dob', 'gender', 'address', 'previous_institution', 'highest_qualification',
                'qualification_year', 'qualification_grade', 'guardian_name',
                'guardian_relationship', 'guardian_phone', 'guardian_email', 'remarks',
            ])->toArray();

            $updatable['email'] = $normalizedEmail;
            $updatable['national_id'] = $normalizedNationalId;
            $updatable['program_id'] = $program->id;
            $updatable['intake_id'] = $intake->id;
            $updatable['academic_year_id'] = $academicYearId;
            $updatable['semester_id'] = $semesterId;
            $updatable['class_group_id'] = $classGroupId;

            $locked->update($updatable);

            $this->recordHistory(
                $locked,
                $locked->status,
                $locked->status,
                'profile_updated',
                null,
                'Application details updated by staff.',
                $actor->id
            );

            return $locked->fresh([
                'program', 'intake', 'academicYear', 'semester', 'classGroup',
                'documents.verifiedBy', 'documents.rejectedBy', 'statusHistories.changedBy',
            ]);
        });
    }

    /**
     * Legacy /api/admissions/applications/{id}/review entry point.
     * Enforces strict state machine (blocking rejected -> under_review -> approved bypasses)
     * while preserving direct approved -> Student creation when legacy callers use /review.
     */
    public function reviewApplication(int $applicationId, string $status, int $reviewerId, ?string $remarks = null): AdmissionApplication
    {
        $actor = User::findOrFail($reviewerId);

        return $this->transitionStatus(
            $applicationId,
            $status,
            $actor,
            ['remarks' => $remarks, 'review_notes' => $remarks, 'rejection_reason' => $remarks],
            legacyReviewMode: true
        );
    }

    /**
     * Controlled lifecycle transitions with strict permission/state validation and full history logging.
     *
     * @param  array<string, mixed>  $payload
     */
    public function transitionStatus(
        int $applicationId,
        string $targetStatus,
        User $actor,
        array $payload = [],
        bool $legacyReviewMode = false
    ): AdmissionApplication {
        return DB::transaction(function () use ($applicationId, $targetStatus, $actor, $payload, $legacyReviewMode) {
            $application = AdmissionApplication::where('id', $applicationId)->lockForUpdate()->firstOrFail();

            $currentEnum = $application->statusEnum();
            $targetEnum = AdmissionApplicationStatus::tryFrom($targetStatus);

            if (! $targetEnum) {
                throw ValidationException::withMessages(['status' => 'Unsupported application status target.']);
            }

            if ($currentEnum === $targetEnum) {
                throw ValidationException::withMessages([
                    'status' => "Application is already in {$currentEnum->label()} status.",
                ]);
            }

            if ($currentEnum->isTerminal()) {
                throw ValidationException::withMessages([
                    'status' => "Application is in terminal {$currentEnum->label()} status and cannot transition further.",
                ]);
            }

            if (! $currentEnum->canTransitionTo($targetEnum)) {
                throw ValidationException::withMessages([
                    'status' => "Cannot transition application from {$currentEnum->label()} directly to {$targetEnum->label()}.",
                ]);
            }

            $remarks = isset($payload['remarks']) ? trim((string) $payload['remarks']) : null;
            $notes = isset($payload['notes']) ? trim((string) $payload['notes']) : ($payload['review_notes'] ?? $remarks);
            $reason = isset($payload['reason']) ? trim((string) $payload['reason']) : null;

            if ($targetEnum === AdmissionApplicationStatus::DOCUMENTS_REQUIRED) {
                $missingNotes = trim((string) ($payload['missing_documents_notes'] ?? $notes ?? $remarks ?? ''));
                if ($missingNotes === '') {
                    throw ValidationException::withMessages([
                        'missing_documents_notes' => 'Please specify which documents are missing or require resubmission.',
                    ]);
                }
                $application->missing_documents_notes = $missingNotes;
            }

            if ($targetEnum === AdmissionApplicationStatus::REJECTED) {
                $rejectionReason = trim((string) ($payload['rejection_reason'] ?? $reason ?? $remarks ?? ''));
                if (! $legacyReviewMode && $rejectionReason === '') {
                    throw ValidationException::withMessages([
                        'rejection_reason' => 'A clear rejection reason is required.',
                    ]);
                }
                $application->rejection_reason = $rejectionReason !== '' ? $rejectionReason : 'Application rejected by admissions office.';
            }

            if ($targetEnum === AdmissionApplicationStatus::APPROVED) {
                $hasUnreplacedRejectedDoc = Document::where('admission_application_id', $application->id)
                    ->whereNull('replaced_by_document_id')
                    ->where('verification_status', 'rejected')
                    ->exists();

                if ($hasUnreplacedRejectedDoc) {
                    throw ValidationException::withMessages([
                        'status' => 'Cannot approve application while active uploaded documents remain in Rejected status.',
                    ]);
                }
            }

            if ($targetEnum === AdmissionApplicationStatus::ENROLLED) {
                throw ValidationException::withMessages([
                    'status' => 'Use the dedicated student conversion workflow to mark an accepted applicant as Enrolled.',
                ]);
            }

            $fromStatus = $application->status;
            $application->status = $targetEnum->value;

            if ($targetEnum === AdmissionApplicationStatus::SUBMITTED) {
                $application->submitted_at = $application->submitted_at ?? now();
                $application->submitted_by = $application->submitted_by ?? $actor->id;
            }

            if (in_array($targetEnum, [
                AdmissionApplicationStatus::UNDER_REVIEW,
                AdmissionApplicationStatus::DOCUMENTS_REQUIRED,
                AdmissionApplicationStatus::APPROVED,
                AdmissionApplicationStatus::REJECTED,
            ], true)) {
                $application->reviewed_by = $actor->id;
                $application->review_date = now();
                if ($remarks !== null && $remarks !== '') {
                    $application->remarks = $remarks;
                }
                if ($notes !== null && $notes !== '') {
                    $application->review_notes = $notes;
                }
            }

            if (in_array($targetEnum, [AdmissionApplicationStatus::APPROVED, AdmissionApplicationStatus::REJECTED], true)) {
                $application->decided_by = $actor->id;
                $application->decided_at = now();
            }

            if ($targetEnum === AdmissionApplicationStatus::ACCEPTED) {
                $application->accepted_by = $actor->id;
                $application->accepted_at = now();
            }

            // Preserve legacy Phase 9 / Stage 4.4 / Stage 5.5 / Stage 6.1 auto-provisioning when invoked via legacy /review
            if ($legacyReviewMode && $targetEnum === AdmissionApplicationStatus::APPROVED && $application->created_student_id === null) {
                $this->provisionStudentRecord($application, $actor, createEnrollment: false);
            }

            $application->save();

            $this->recordHistory(
                $application,
                $fromStatus,
                $targetEnum->value,
                $targetEnum->value,
                $targetEnum === AdmissionApplicationStatus::REJECTED
                    ? $application->rejection_reason
                    : ($targetEnum === AdmissionApplicationStatus::DOCUMENTS_REQUIRED ? $application->missing_documents_notes : $reason),
                $notes,
                $actor->id
            );

            if ($targetEnum === AdmissionApplicationStatus::SUBMITTED && $fromStatus === AdmissionApplicationStatus::DRAFT->value) {
                $this->notifyNewSubmission($application, $actor->id);
            }

            if ($legacyReviewMode && $targetEnum === AdmissionApplicationStatus::APPROVED && $application->created_student_id) {
                $this->notifyConversionSuccess($application, $actor->id);
            }

            return $application->fresh([
                'program', 'intake', 'academicYear', 'semester', 'classGroup',
                'reviewer', 'decidedBy', 'acceptedBy', 'enrolledBy',
                'student', 'enrollment', 'documents.verifiedBy', 'documents.rejectedBy', 'statusHistories.changedBy',
            ]);
        });
    }

    /**
     * Explicit, transactional conversion of an Accepted applicant into StudentProfile, User, StudentAccount, and optional StudentEnrollment.
     *
     * @param  array<string, mixed>  $options
     */
    public function convertToStudent(int $applicationId, User $actor, array $options = []): AdmissionApplication
    {
        return DB::transaction(function () use ($applicationId, $actor, $options) {
            $application = AdmissionApplication::where('id', $applicationId)->lockForUpdate()->firstOrFail();

            if ($application->created_student_id !== null || $application->status === AdmissionApplicationStatus::ENROLLED->value) {
                throw ValidationException::withMessages([
                    'application' => 'This application has already been converted to an existing student record.',
                ]);
            }

            if ($application->status !== AdmissionApplicationStatus::ACCEPTED->value) {
                throw ValidationException::withMessages([
                    'status' => "Only Accepted applications can be converted to enrolled students (current status: {$application->statusEnum()->label()}).",
                ]);
            }

            $programId = (int) ($options['program_id'] ?? $application->program_id);
            $intakeId = (int) ($options['intake_id'] ?? $application->intake_id);
            $program = Program::whereNull('deleted_at')->findOrFail($programId);
            if (! $program->is_active) {
                throw ValidationException::withMessages(['program_id' => 'Selected program is not active.']);
            }
            $intake = Intake::whereNull('deleted_at')->findOrFail($intakeId);
            if (! $intake->is_active) {
                throw ValidationException::withMessages(['intake_id' => 'Selected intake is not active.']);
            }

            $application->program_id = $program->id;
            $application->intake_id = $intake->id;

            $createEnrollment = array_key_exists('create_enrollment', $options)
                ? filter_var($options['create_enrollment'], FILTER_VALIDATE_BOOLEAN)
                : true;

            $academicYearId = ! empty($options['academic_year_id'])
                ? (int) $options['academic_year_id']
                : ($application->academic_year_id ?? $intake->academic_year_id);

            $semesterId = ! empty($options['semester_id'])
                ? (int) $options['semester_id']
                : $application->semester_id;

            $classGroupId = ! empty($options['class_group_id'])
                ? (int) $options['class_group_id']
                : $application->class_group_id;

            $student = $this->provisionStudentRecord(
                $application,
                $actor,
                createEnrollment: $createEnrollment,
                enrollmentOptions: [
                    'academic_year_id' => $academicYearId,
                    'semester_id' => $semesterId,
                    'class_group_id' => $classGroupId,
                    'enrollment_date' => $options['enrollment_date'] ?? now()->toDateString(),
                    'remarks' => $options['conversion_notes'] ?? 'Enrolled upon admissions conversion.',
                ]
            );

            $fromStatus = $application->status;
            $application->status = AdmissionApplicationStatus::ENROLLED->value;
            $application->academic_year_id = $academicYearId;
            $application->semester_id = $semesterId;
            $application->class_group_id = $classGroupId;
            $application->enrolled_by = $actor->id;
            $application->enrolled_at = now();
            if (! empty($options['conversion_notes'])) {
                $application->conversion_notes = trim((string) $options['conversion_notes']);
            }
            $application->save();

            $this->recordHistory(
                $application,
                $fromStatus,
                AdmissionApplicationStatus::ENROLLED->value,
                'converted_to_student',
                null,
                "Converted to Student {$student->admission_number}".($application->created_enrollment_id ? ' with active enrollment.' : '.'),
                $actor->id,
                [
                    'student_profile_id' => $student->id,
                    'admission_number' => $student->admission_number,
                    'student_enrollment_id' => $application->created_enrollment_id,
                ]
            );

            $this->notifyConversionSuccess($application, $actor->id);

            return $application->fresh([
                'program', 'intake', 'academicYear', 'semester', 'classGroup',
                'reviewer', 'decidedBy', 'acceptedBy', 'enrolledBy',
                'student.user', 'enrollment', 'documents.verifiedBy', 'documents.rejectedBy', 'statusHistories.changedBy',
            ]);
        });
    }

    /**
     * Reuse existing StudentService (+ optional StudentEnrollmentService) inside the transaction.
     *
     * @param  array<string, mixed>  $enrollmentOptions
     */
    protected function provisionStudentRecord(
        AdmissionApplication $application,
        User $actor,
        bool $createEnrollment = false,
        array $enrollmentOptions = []
    ): StudentProfile {
        if (! empty($application->email)) {
            $existingUser = User::withTrashed()
                ->whereRaw('LOWER(email) = ?', [strtolower(trim((string) $application->email))])
                ->first();
            if ($existingUser) {
                throw ValidationException::withMessages([
                    'email' => 'A user account with this applicant email already exists.',
                ]);
            }
        }

        if (! empty($application->national_id)) {
            $existingStudentNid = StudentProfile::withTrashed()
                ->where('national_id', trim((string) $application->national_id))
                ->first();
            if ($existingStudentNid) {
                throw ValidationException::withMessages([
                    'national_id' => "A student profile already exists with national ID '{$application->national_id}'.",
                ]);
            }
        }

        $guardians = [];
        if (! empty($application->guardian_name) && ! empty($application->guardian_phone)) {
            $guardians[] = [
                'full_name' => $application->guardian_name,
                'relationship' => $application->guardian_relationship ?: 'Guardian',
                'phone' => $application->guardian_phone,
                'email' => $application->guardian_email,
                'is_primary' => true,
                'is_emergency_contact' => true,
            ];
        }

        $profile = $this->studentService->createStudent([
            'first_name' => $application->first_name,
            'last_name' => $application->last_name,
            'other_names' => $application->middle_name,
            'email' => $application->email,
            'phone' => $application->phone,
            'alternative_phone' => $application->alternative_phone,
            'date_of_birth' => $application->dob?->format('Y-m-d'),
            'gender' => $application->gender,
            'national_id' => $application->national_id,
            'address' => $application->address,
            'program_id' => $application->program_id,
            'intake_id' => $application->intake_id,
            'guardians' => $guardians,
        ], $actor);

        $application->created_student_id = $profile->id;

        if ($profile->user_id) {
            $this->documentService->transferApplicationDocumentsToUser($application->id, (int) $profile->user_id);
        }

        if ($createEnrollment && ! empty($enrollmentOptions['academic_year_id'])) {
            $enrollment = $this->enrollmentService->enrollStudent([
                'student_profile_id' => $profile->id,
                'program_id' => $application->program_id,
                'academic_year_id' => (int) $enrollmentOptions['academic_year_id'],
                'semester_id' => $enrollmentOptions['semester_id'] ?? null,
                'class_group_id' => $enrollmentOptions['class_group_id'] ?? null,
                'intake_id' => $application->intake_id,
                'status' => EnrollmentStatus::ACTIVE->value,
                'enrollment_date' => $enrollmentOptions['enrollment_date'] ?? now()->toDateString(),
                'remarks' => $enrollmentOptions['remarks'] ?? 'Created during admissions conversion.',
            ], $actor);

            $application->created_enrollment_id = $enrollment->id;
        }

        return $profile;
    }

    /**
     * Public tracker returning non-PII status and checklist progress after exact reference + contact verification.
     *
     * @return array<string, mixed>
     */
    public function getPublicStatusSummary(string $referenceNumber, string $contact): array
    {
        $ref = strtoupper(trim($referenceNumber));
        $contactNorm = strtolower(trim($contact));

        $application = AdmissionApplication::with(['program:id,code,name', 'intake:id,name,start_date,end_date', 'documents'])
            ->where('reference_number', $ref)
            ->first();

        if (! $application) {
            throw ValidationException::withMessages([
                'reference_number' => 'No matching application found for the supplied reference number and contact.',
            ]);
        }

        $emailMatch = $application->email && strtolower($application->email) === $contactNorm;
        $phoneMatch = preg_replace('/\s+/', '', (string) $application->phone) === preg_replace('/\s+/', '', trim($contact));

        if (! $emailMatch && ! $phoneMatch) {
            throw ValidationException::withMessages([
                'reference_number' => 'No matching application found for the supplied reference number and contact.',
            ]);
        }

        $statusEnum = $application->statusEnum();
        $activeDocs = $application->documents->whereNull('replaced_by_document_id')->values();

        return [
            'reference_number' => $application->reference_number,
            'applicant_initials' => trim(($application->first_name ?? '').' '.Str::substr((string) $application->last_name, 0, 1).'.'),
            'status' => $application->status,
            'status_label' => $statusEnum->label(),
            'program' => $application->program ? "{$application->program->code} — {$application->program->name}" : null,
            'intake' => $application->intake?->name,
            'application_date' => $application->application_date?->toDateString(),
            'submitted_at' => $application->submitted_at?->toIso8601String(),
            'missing_documents_notes' => $application->missing_documents_notes,
            'rejection_reason' => $application->status === 'rejected' ? $application->rejection_reason : null,
            'documents' => $activeDocs->map(fn (Document $d) => [
                'document_type' => $d->document_type,
                'label' => Document::DOCUMENT_TYPES[$d->document_type]['label'] ?? $d->document_type,
                'verification_status' => $d->statusEnum()->value,
                'rejection_reason' => $d->rejection_reason,
            ])->values()->all(),
        ];
    }

    /**
     * @return array{0: ?int, 1: ?int, 2: ?int}
     */
    private function validateAcademicScope(
        int $programId,
        Intake $intake,
        ?int $academicYearId,
        ?int $semesterId,
        ?int $classGroupId,
        bool $throwValidationException
    ): array {
        $resolvedAyId = $academicYearId ?? $intake->academic_year_id;

        if ($resolvedAyId !== null) {
            $ay = AcademicYear::whereNull('deleted_at')->find($resolvedAyId);
            if (! $ay || ! $ay->is_active) {
                $this->fail($throwValidationException, 'academic_year_id', 'Selected academic year is inactive or missing.');
            }
        }

        if ($semesterId !== null) {
            $sem = Semester::whereNull('deleted_at')->find($semesterId);
            if (! $sem || ! $sem->is_active) {
                $this->fail($throwValidationException, 'semester_id', 'Selected semester is inactive or missing.');
            }
            if ($resolvedAyId !== null && (int) $sem->academic_year_id !== $resolvedAyId) {
                $this->fail($throwValidationException, 'semester_id', 'Selected semester does not belong to the chosen academic year.');
            }
        }

        if ($classGroupId !== null) {
            $classGroup = ClassGroup::whereNull('deleted_at')->find($classGroupId);
            if (! $classGroup || ! $classGroup->is_active) {
                $this->fail($throwValidationException, 'class_group_id', 'Selected class cohort is inactive or missing.');
            }
            if ((int) $classGroup->program_id !== $programId) {
                $this->fail($throwValidationException, 'class_group_id', 'Selected class cohort does not belong to the chosen program.');
            }
            if ($resolvedAyId !== null && $classGroup->academic_year_id && (int) $classGroup->academic_year_id !== $resolvedAyId) {
                $this->fail($throwValidationException, 'class_group_id', 'Selected class cohort belongs to a different academic year.');
            }
        }

        return [$resolvedAyId, $semesterId, $classGroupId];
    }

    private function assertNoDuplicateApplication(
        int $intakeId,
        ?string $email,
        ?string $nationalId,
        ?int $excludeId,
        bool $throwValidationException
    ): void {
        if ($email === null && $nationalId === null) {
            return;
        }

        $query = AdmissionApplication::where('intake_id', $intakeId)
            ->where('status', '!=', AdmissionApplicationStatus::REJECTED->value)
            ->where(function ($q) use ($email, $nationalId) {
                if ($email !== null) {
                    $q->whereRaw('LOWER(email) = ?', [$email]);
                }
                if ($nationalId !== null) {
                    $q->orWhere('national_id', $nationalId);
                }
            });

        if ($excludeId !== null) {
            $query->where('id', '!=', $excludeId);
        }

        $existing = $query->lockForUpdate()->first();
        if ($existing) {
            $this->fail($throwValidationException, 'email', 'An active application already exists for this applicant in the selected intake.');
        }
    }

    private function generateReferenceNumber(): string
    {
        $year = now()->format('Y');
        $prefix = "APP-{$year}-";

        $existingRefs = AdmissionApplication::withTrashed()
            ->where('reference_number', 'like', "{$prefix}%")
            ->lockForUpdate()
            ->pluck('reference_number');

        $seq = 0;
        foreach ($existingRefs as $ref) {
            $tail = Str::after((string) $ref, $prefix);
            if (ctype_digit($tail)) {
                $seq = max($seq, (int) $tail);
            }
        }

        do {
            $seq++;
            $candidate = sprintf('APP-%s-%06d', $year, $seq);
        } while (AdmissionApplication::withTrashed()->where('reference_number', $candidate)->exists());

        return $candidate;
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     */
    private function recordHistory(
        AdmissionApplication $application,
        ?string $fromStatus,
        string $toStatus,
        string $action,
        ?string $reason,
        ?string $notes,
        ?int $actorId,
        ?array $metadata = null
    ): void {
        AdmissionApplicationStatusHistory::create([
            'admission_application_id' => $application->id,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'action' => $action,
            'reason' => $reason,
            'notes' => $notes,
            'changed_by' => $actorId,
            'metadata' => $metadata,
        ]);
    }

    private function notifyNewSubmission(AdmissionApplication $application, ?int $excludeActorId = null): void
    {
        $applicantName = trim(($application->first_name ?? '').' '.($application->last_name ?? ''));
        $this->notifier->notifyRoles(
            ['admissions_officer', 'admin', 'super_admin'],
            'New Admission Application',
            "A new admission application ({$application->reference_number}) has been submitted by {$applicantName}.",
            'admissions',
            '/admissions',
            'info',
            ['application_id' => $application->id, 'reference_number' => $application->reference_number],
            $excludeActorId
        );
    }

    private function notifyConversionSuccess(AdmissionApplication $application, int $actorId): void
    {
        if (! $application->created_student_id) {
            return;
        }

        $studentProfile = StudentProfile::with('user')->find($application->created_student_id);
        if (! $studentProfile) {
            return;
        }

        $this->notifier->notifyUser(
            $studentProfile->user,
            'Admission Application Approved',
            "Welcome to Emining Training Institute! Your admission number is {$studentProfile->admission_number}.",
            'admissions',
            '/my-program',
            'success',
            ['application_id' => $application->id, 'student_profile_id' => $studentProfile->id]
        );

        $this->notifier->notifyRoles(
            ['registrar'],
            'New Student Admitted',
            "{$studentProfile->first_name} {$studentProfile->last_name} ({$studentProfile->admission_number}) has been admitted and provisioned.",
            'registration',
            '/students',
            'info',
            ['student_profile_id' => $studentProfile->id],
            $actorId
        );
    }

    private function fail(bool $throwValidationException, string $field, string $message): never
    {
        if ($throwValidationException) {
            throw ValidationException::withMessages([$field => $message]);
        }

        throw new Exception($message);
    }
}
