<?php

declare(strict_types=1);

namespace App\Enums;

enum PaymentStatus: string
{
    case PENDING = 'pending';
    case COMPLETED = 'completed';
    case FAILED = 'failed';
    case REFUNDED = 'refunded';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $s) => $s->value, self::cases());
    }

    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'Pending Verification',
            self::COMPLETED => 'Confirmed',
            self::FAILED => 'Failed / Void',
            self::REFUNDED => 'Refunded',
        };
    }

    public function isConfirmed(): bool
    {
        return $this === self::COMPLETED;
    }

    public function isAllocatable(): bool
    {
        return $this === self::COMPLETED;
    }
}
