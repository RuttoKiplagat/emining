<?php

declare(strict_types=1);

namespace App\Enums;

enum StudentAccountStatus: string
{
    case ACTIVE = 'active';
    case HOLD = 'hold';
    case CLOSED = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::ACTIVE => 'Active',
            self::HOLD => 'Financial Hold',
            self::CLOSED => 'Closed',
        };
    }

    /**
     * @return string[]
     */
    public static function values(): array
    {
        return array_map(fn (self $case) => $case->value, self::cases());
    }
}
