<?php

declare(strict_types=1);

namespace App\Enums;

enum ExamType: string
{
    case CAT = 'cat';
    case MID_SEMESTER = 'mid_semester';
    case END_OF_SEMESTER = 'end_of_semester';
    case SUPPLEMENTARY = 'supplementary';
    case SPECIAL = 'special';
    case RETAKE = 'retake';

    public function label(): string
    {
        return match ($this) {
            self::CAT => 'CAT',
            self::MID_SEMESTER => 'Mid-Semester Examination',
            self::END_OF_SEMESTER => 'End-of-Semester Examination',
            self::SUPPLEMENTARY => 'Supplementary Examination',
            self::SPECIAL => 'Special Examination',
            self::RETAKE => 'Retake Examination',
        };
    }

    public function isRemedial(): bool
    {
        return in_array($this, [self::SUPPLEMENTARY, self::SPECIAL, self::RETAKE], true);
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            fn (self $type) => ['value' => $type->value, 'label' => $type->label()],
            self::cases()
        );
    }
}
