<?php

declare(strict_types=1);

namespace App\Enums;

enum AdmissionApplicationStatus: string
{
    case DRAFT = 'draft';
    case PENDING = 'pending'; // Legacy initial submitted status preserved for Phase 9 / Stage 2.3 compatibility
    case SUBMITTED = 'submitted';
    case UNDER_REVIEW = 'under_review';
    case DOCUMENTS_REQUIRED = 'documents_required';
    case APPROVED = 'approved';
    case REJECTED = 'rejected';
    case ACCEPTED = 'accepted';
    case ENROLLED = 'enrolled';

    public function label(): string
    {
        return match ($this) {
            self::DRAFT => 'Draft',
            self::PENDING => 'Submitted (Pending Review)',
            self::SUBMITTED => 'Submitted',
            self::UNDER_REVIEW => 'Under Review',
            self::DOCUMENTS_REQUIRED => 'Documents Required',
            self::APPROVED => 'Approved (Offer Issued)',
            self::REJECTED => 'Rejected',
            self::ACCEPTED => 'Accepted by Applicant',
            self::ENROLLED => 'Enrolled (Student Created)',
        };
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::REJECTED, self::ENROLLED], true);
    }

    public function isEditableByStaff(): bool
    {
        return in_array($this, [self::DRAFT, self::PENDING, self::SUBMITTED, self::DOCUMENTS_REQUIRED], true);
    }

    /**
     * Allowed forward lifecycle transitions for Stage 7 controlled workflow.
     *
     * @return array<int, self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::DRAFT => [self::SUBMITTED, self::REJECTED],
            self::PENDING, self::SUBMITTED => [
                self::UNDER_REVIEW,
                self::DOCUMENTS_REQUIRED,
                self::APPROVED,
                self::REJECTED,
            ],
            self::UNDER_REVIEW => [
                self::DOCUMENTS_REQUIRED,
                self::APPROVED,
                self::REJECTED,
            ],
            self::DOCUMENTS_REQUIRED => [
                self::SUBMITTED,
                self::UNDER_REVIEW,
                self::REJECTED,
            ],
            self::APPROVED => [self::ACCEPTED, self::REJECTED],
            self::ACCEPTED => [self::ENROLLED, self::REJECTED],
            self::REJECTED, self::ENROLLED => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTransitions(), true);
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            fn (self $s) => ['value' => $s->value, 'label' => $s->label()],
            self::cases()
        );
    }
}
