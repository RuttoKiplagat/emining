<?php

declare(strict_types=1);

namespace App\Enums;

enum PaymentVerificationStatus: string
{
    case MANUAL_ENTRY = 'manual_entry';
    case GATEWAY_VERIFIED = 'gateway_verified';
    case BANK_RECONCILED = 'bank_reconciled';
    case PENDING_VERIFICATION = 'pending_verification';
    case UNVERIFIED = 'unverified';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $v) => $v->value, self::cases());
    }

    public function label(): string
    {
        return match ($this) {
            self::MANUAL_ENTRY => 'Manual Entry (Finance Recorded)',
            self::GATEWAY_VERIFIED => 'M-Pesa Gateway Verified',
            self::BANK_RECONCILED => 'Bank Statement Reconciled',
            self::PENDING_VERIFICATION => 'Pending Provider Verification',
            self::UNVERIFIED => 'Unverified Transaction',
        };
    }

    public static function labelFor(?string $status): string
    {
        if ($status === null || trim($status) === '') {
            return self::MANUAL_ENTRY->label();
        }

        return self::tryFrom(strtolower(trim($status)))?->label()
            ?? ucfirst(str_replace('_', ' ', $status));
    }
}
