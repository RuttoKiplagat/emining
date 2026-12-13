<?php

declare(strict_types=1);

namespace App\Enums;

enum InvoiceStatus: string
{
    case DRAFT = 'draft';
    case ISSUED = 'issued';
    case PARTIALLY_PAID = 'partially_paid';
    case PAID = 'paid';
    case OVERDUE = 'overdue';
    case CANCELLED = 'cancelled';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $s) => $s->value, self::cases());
    }

    /**
     * Map legacy Phase 8 DB status aliases (`unpaid`, `partial`) into canonical Stage 6.2 statuses.
     */
    public static function normalize(string $status): self
    {
        return match (strtolower(trim($status))) {
            'draft' => self::DRAFT,
            'issued', 'unpaid' => self::ISSUED,
            'partially_paid', 'partial' => self::PARTIALLY_PAID,
            'paid' => self::PAID,
            'overdue' => self::OVERDUE,
            'cancelled' => self::CANCELLED,
            default => self::ISSUED,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::DRAFT => 'Draft',
            self::ISSUED => 'Issued',
            self::PARTIALLY_PAID => 'Partially Paid',
            self::PAID => 'Paid',
            self::OVERDUE => 'Overdue',
            self::CANCELLED => 'Cancelled',
        };
    }

    /**
     * All equivalent persisted DB strings for queries filtering a canonical Stage 6.2 status.
     *
     * @return list<string>
     */
    public static function dbValuesFor(self $status): array
    {
        return match ($status) {
            self::DRAFT => ['draft'],
            self::ISSUED => ['issued', 'unpaid'],
            self::PARTIALLY_PAID => ['partially_paid', 'partial'],
            self::PAID => ['paid'],
            self::OVERDUE => ['overdue'],
            self::CANCELLED => ['cancelled'],
        };
    }

    /**
     * Authoritative non-draft, non-cancelled statuses that count toward student financial balances.
     *
     * @return list<string>
     */
    public static function excludedFromLedgerValues(): array
    {
        return ['draft', 'cancelled'];
    }

    /**
     * Statuses considered open (with unpaid/remaining balance).
     *
     * @return list<string>
     */
    public static function openDbValues(): array
    {
        return ['unpaid', 'partial', 'issued', 'partially_paid', 'overdue'];
    }

    public function isModifiableDraft(): bool
    {
        return $this === self::DRAFT;
    }

    public function isCancellable(string $amountPaid = '0.00'): bool
    {
        if (bccomp($amountPaid, '0.00', 2) > 0) {
            return false;
        }

        return in_array($this, [self::DRAFT, self::ISSUED, self::OVERDUE], true);
    }

    public function isPayable(): bool
    {
        return in_array($this, [self::ISSUED, self::PARTIALLY_PAID, self::OVERDUE], true);
    }

    public function canTransitionTo(self $target): bool
    {
        if ($this === $target) {
            return false;
        }

        return match ($this) {
            self::DRAFT => in_array($target, [self::ISSUED, self::CANCELLED], true),
            self::ISSUED => in_array($target, [self::PARTIALLY_PAID, self::PAID, self::OVERDUE, self::CANCELLED], true),
            self::PARTIALLY_PAID => in_array($target, [self::PAID, self::OVERDUE], true),
            self::OVERDUE => in_array($target, [self::PARTIALLY_PAID, self::PAID, self::CANCELLED], true),
            self::PAID, self::CANCELLED => false,
        };
    }
}
