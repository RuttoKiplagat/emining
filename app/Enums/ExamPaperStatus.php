<?php

declare(strict_types=1);

namespace App\Enums;

enum ExamPaperStatus: string
{
    case DRAFT = 'draft';
    case SCHEDULED = 'scheduled';
    case APPROVED = 'approved';
    case IN_PROGRESS = 'in_progress';
    case COMPLETED = 'completed';
    case CANCELLED = 'cancelled';
    case MARKS_ENTRY = 'marks_entry';
    case SUBMITTED = 'submitted';
    case LOCKED = 'locked';

    public function label(): string
    {
        return match ($this) {
            self::DRAFT => 'Draft',
            self::SCHEDULED => 'Scheduled',
            self::APPROVED => 'Approved',
            self::IN_PROGRESS => 'In Progress',
            self::COMPLETED => 'Completed',
            self::CANCELLED => 'Cancelled',
            self::MARKS_ENTRY => 'Marks Entry',
            self::SUBMITTED => 'Submitted',
            self::LOCKED => 'Locked',
        };
    }

    public function isTerminalForScheduling(): bool
    {
        return in_array($this, [self::COMPLETED, self::CANCELLED, self::LOCKED], true);
    }

    public function isScheduleLocked(): bool
    {
        return in_array($this, [self::IN_PROGRESS, self::COMPLETED, self::CANCELLED, self::LOCKED, self::SUBMITTED], true);
    }

    public function isOpenForMarksEntry(): bool
    {
        return in_array($this, [
            self::SCHEDULED,
            self::APPROVED,
            self::IN_PROGRESS,
            self::COMPLETED,
            self::MARKS_ENTRY,
        ], true);
    }

    public function isMarksLocked(): bool
    {
        return $this === self::LOCKED;
    }

    public function isMarksSubmittedOrLocked(): bool
    {
        return in_array($this, [self::SUBMITTED, self::LOCKED], true);
    }

    /**
     * Controlled lifecycle transitions supporting both Stage 8.1 scheduling workflow
     * and existing Phase 7 / Stage 4.4 / Stage 5.6 examination mark states.
     *
     * @return array<int, self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::DRAFT => [self::SCHEDULED, self::APPROVED, self::CANCELLED],
            self::SCHEDULED => [self::APPROVED, self::IN_PROGRESS, self::MARKS_ENTRY, self::LOCKED, self::CANCELLED],
            self::APPROVED => [self::IN_PROGRESS, self::COMPLETED, self::MARKS_ENTRY, self::LOCKED, self::CANCELLED],
            self::IN_PROGRESS => [self::COMPLETED, self::MARKS_ENTRY, self::SUBMITTED, self::CANCELLED],
            self::MARKS_ENTRY => [self::SUBMITTED, self::APPROVED, self::COMPLETED, self::LOCKED, self::CANCELLED],
            self::SUBMITTED => [self::APPROVED, self::LOCKED],
            self::COMPLETED, self::CANCELLED, self::LOCKED => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTransitions(), true);
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public static function schedulingOptions(): array
    {
        return array_map(
            fn (self $status) => ['value' => $status->value, 'label' => $status->label()],
            [
                self::DRAFT,
                self::SCHEDULED,
                self::APPROVED,
                self::IN_PROGRESS,
                self::COMPLETED,
                self::CANCELLED,
            ]
        );
    }
}
