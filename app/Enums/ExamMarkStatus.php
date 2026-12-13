<?php

declare(strict_types=1);

namespace App\Enums;

enum ExamMarkStatus: string
{
    case DRAFT = 'draft';
    case SUBMITTED = 'submitted';
    case LOCKED = 'locked';

    public function label(): string
    {
        return match ($this) {
            self::DRAFT => 'Draft',
            self::SUBMITTED => 'Submitted',
            self::LOCKED => 'Locked',
        };
    }

    public function isLocked(): bool
    {
        return $this === self::LOCKED;
    }

    public function isSubmittedOrLocked(): bool
    {
        return in_array($this, [self::SUBMITTED, self::LOCKED], true);
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            fn (self $status) => ['value' => $status->value, 'label' => $status->label()],
            self::cases()
        );
    }
}
