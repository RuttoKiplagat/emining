<?php

declare(strict_types=1);

namespace App\Enums;

enum EnrollmentStatus: string
{
    case PENDING = 'pending';
    case ACTIVE = 'active';
    case DEFERRED = 'deferred';
    case SUSPENDED = 'suspended';
    case COMPLETED = 'completed';
    case WITHDRAWN = 'withdrawn';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'Pending',
            self::ACTIVE => 'Active',
            self::DEFERRED => 'Deferred',
            self::SUSPENDED => 'Suspended',
            self::COMPLETED => 'Completed',
            self::WITHDRAWN => 'Withdrawn',
        };
    }

    public function isBlockingDuplicate(): bool
    {
        return in_array($this, [self::PENDING, self::ACTIVE], true);
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::COMPLETED, self::WITHDRAWN], true);
    }

    /**
     * Valid lifecycle transitions from the current enrollment status.
     *
     * @return self[]
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::PENDING => [self::ACTIVE, self::DEFERRED, self::WITHDRAWN],
            self::ACTIVE => [self::DEFERRED, self::SUSPENDED, self::COMPLETED, self::WITHDRAWN],
            self::DEFERRED => [self::ACTIVE, self::WITHDRAWN],
            self::SUSPENDED => [self::ACTIVE, self::WITHDRAWN],
            self::COMPLETED => [],
            self::WITHDRAWN => [],
        };
    }

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, $this->allowedTransitions(), true);
    }

    /**
     * @return string[]
     */
    public static function values(): array
    {
        return array_map(fn (self $case) => $case->value, self::cases());
    }
}
