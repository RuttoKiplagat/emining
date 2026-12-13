<?php

namespace App\Models;

use App\Enums\AdmissionApplicationStatus;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AdmissionApplication extends Model
{
    use Auditable, HasFactory, SoftDeletes;

    protected $fillable = [
        'reference_number',
        'first_name',
        'last_name',
        'middle_name',
        'email',
        'phone',
        'alternative_phone',
        'dob',
        'gender',
        'national_id',
        'address',
        'previous_institution',
        'highest_qualification',
        'qualification_year',
        'qualification_grade',
        'guardian_name',
        'guardian_relationship',
        'guardian_phone',
        'guardian_email',
        'program_id',
        'intake_id',
        'academic_year_id',
        'semester_id',
        'class_group_id',
        'status',
        'application_date',
        'submitted_at',
        'review_date',
        'remarks',
        'review_notes',
        'rejection_reason',
        'missing_documents_notes',
        'conversion_notes',
    ];

    protected $casts = [
        'dob' => 'date',
        'application_date' => 'datetime',
        'submitted_at' => 'datetime',
        'review_date' => 'datetime',
        'decided_at' => 'datetime',
        'accepted_at' => 'datetime',
        'enrolled_at' => 'datetime',
        'qualification_year' => 'integer',
    ];

    public function statusEnum(): AdmissionApplicationStatus
    {
        return AdmissionApplicationStatus::tryFrom((string) $this->status)
            ?? AdmissionApplicationStatus::PENDING;
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function intake(): BelongsTo
    {
        return $this->belongsTo(Intake::class);
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function semester(): BelongsTo
    {
        return $this->belongsTo(Semester::class);
    }

    public function classGroup(): BelongsTo
    {
        return $this->belongsTo(ClassGroup::class);
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function acceptedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accepted_by');
    }

    public function enrolledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'enrolled_by');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(StudentProfile::class, 'created_student_id');
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(StudentEnrollment::class, 'created_enrollment_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class, 'admission_application_id')->latest('id');
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(AdmissionApplicationStatusHistory::class, 'admission_application_id')->latest('id');
    }
}
