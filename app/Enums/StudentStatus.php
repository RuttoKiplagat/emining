<?php
namespace App\Enums;

enum StudentStatus: string {
    case ACTIVE = "active";
    case SUSPENDED = "suspended";
    case WITHDRAWN = "withdrawn";
    case GRADUATED = "graduated";

    public function label(): string {
        return match($this) {
            self::ACTIVE => "Active",
            self::SUSPENDED => "Suspended",
            self::WITHDRAWN => "Withdrawn",
            self::GRADUATED => "Graduated",
        };
    }
}
