<?php

namespace App\Models;

use App\Enums\DocumentVerificationStatus;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Document extends Model
{
    use Auditable, HasFactory, SoftDeletes;

    /**
     * Institutional document types with admissions completeness metadata.
     *
     * @var array<string, array{label: string, required_for_admission: bool}>
     */
    public const DOCUMENT_TYPES = [
        'national_id' => ['label' => 'National ID / Passport / Birth Certificate', 'required_for_admission' => true],
        'transcript' => ['label' => 'Academic Transcript / Result Slip', 'required_for_admission' => true],
        'passport_photo' => ['label' => 'Passport Photograph', 'required_for_admission' => false],
        'leaving_certificate' => ['label' => 'School / College Leaving Certificate', 'required_for_admission' => false],
        'other' => ['label' => 'Supporting / Guardian Letter', 'required_for_admission' => false],
    ];

    protected $fillable = [
        'user_id',
        'admission_application_id',
        'uploader_id',
        'document_type',
        'file_path',
        'file_name',
        'mime_type',
        'size',
        'is_verified',
        'verification_status',
        'verified_by',
        'verified_at',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
        'replaced_by_document_id',
        'version',
        'notes',
    ];

    protected $hidden = [
        'file_path',
    ];

    protected $casts = [
        'is_verified' => 'boolean',
        'verified_at' => 'datetime',
        'rejected_at' => 'datetime',
        'size' => 'integer',
        'version' => 'integer',
    ];

    public function statusEnum(): DocumentVerificationStatus
    {
        if ($this->is_verified && (! $this->verification_status || $this->verification_status === 'pending')) {
            return DocumentVerificationStatus::VERIFIED;
        }

        return DocumentVerificationStatus::tryFrom((string) $this->verification_status)
            ?? DocumentVerificationStatus::PENDING;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploader_id');
    }

    public function admissionApplication(): BelongsTo
    {
        return $this->belongsTo(AdmissionApplication::class, 'admission_application_id');
    }

    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function replacedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaced_by_document_id');
    }

    public function replaces(): HasOne
    {
        return $this->hasOne(self::class, 'replaced_by_document_id');
    }
}
