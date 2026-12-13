<?php

declare(strict_types=1);

namespace App\Enums;

enum FeeType: string
{
    case TUITION = 'tuition';
    case EXAM = 'exam';
    case LIBRARY = 'library';
    case ACTIVITY = 'activity';
    case OTHER = 'other';

    public function label(): string
    {
        return match ($this) {
            self::TUITION => 'Tuition Fees',
            self::EXAM => 'Examination Fees',
            self::LIBRARY => 'Library & Learning Resources',
            self::ACTIVITY => 'Student Activity & Co-Curricular',
            self::OTHER => 'Other Institutional Fees',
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
