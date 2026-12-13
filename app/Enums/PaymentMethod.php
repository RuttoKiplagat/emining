<?php

declare(strict_types=1);

namespace App\Enums;

enum PaymentMethod: string
{
    // Stage 6.3 manual payment recording methods
    case CASH = 'cash';
    case BANK_TRANSFER = 'bank_transfer';
    case BANK_DEPOSIT = 'bank_deposit';
    case CHEQUE = 'cheque';
    case OTHER = 'other';

    // Stage 6.5 provider / automated channels
    case MPESA_STK = 'mpesa_stk';
    case MPESA_C2B = 'mpesa_c2b';

    // Legacy Phase 8 / Stage 6.1 compatibility channels
    case MPESA_LEGACY = 'm-pesa';
    case BANK_LEGACY = 'bank';
    case CARD_LEGACY = 'card';
    case WAIVER_LEGACY = 'waiver';

    /**
     * Manual methods exposed in the Stage 6.3 manual recording workflow.
     *
     * @return list<string>
     */
    public static function manualValues(): array
    {
        return [
            self::CASH->value,
            self::BANK_TRANSFER->value,
            self::BANK_DEPOSIT->value,
            self::CHEQUE->value,
            self::OTHER->value,
        ];
    }

    /**
     * Online/integrated M-Pesa payment channels (Stage 6.5).
     *
     * @return list<string>
     */
    public static function mpesaValues(): array
    {
        return [
            self::MPESA_STK->value,
            self::MPESA_C2B->value,
            self::MPESA_LEGACY->value,
        ];
    }

    /**
     * All accepted persisted payment method strings (including legacy Phase 8 methods).
     *
     * @return list<string>
     */
    public static function allAcceptedValues(): array
    {
        return array_map(static fn (self $m) => $m->value, self::cases());
    }

    public function label(): string
    {
        return match ($this) {
            self::CASH => 'Cash',
            self::BANK_TRANSFER => 'Bank Transfer',
            self::BANK_DEPOSIT => 'Bank Deposit',
            self::CHEQUE => 'Cheque',
            self::OTHER => 'Other Approved Manual Method',
            self::MPESA_STK => 'M-Pesa STK Push',
            self::MPESA_C2B => 'M-Pesa Paybill (C2B)',
            self::MPESA_LEGACY => 'M-Pesa (Manual/Legacy Ref)',
            self::BANK_LEGACY => 'Bank Transfer (Legacy)',
            self::CARD_LEGACY => 'Card (Manual Ref)',
            self::WAIVER_LEGACY => 'Waiver / Bursary',
        };
    }

    public function requiresExternalReference(): bool
    {
        return in_array($this, [
            self::BANK_TRANSFER,
            self::BANK_DEPOSIT,
            self::CHEQUE,
            self::MPESA_STK,
            self::MPESA_C2B,
        ], true);
    }

    public function isMpesa(): bool
    {
        return in_array($this, [self::MPESA_STK, self::MPESA_C2B, self::MPESA_LEGACY], true);
    }

    /**
     * Filter dropdown options combining manual + Stage 6.5 provider channels.
     *
     * @return array<int, array{value: string, label: string, requires_reference: bool}>
     */
    public static function filterOptions(): array
    {
        return array_map(
            static fn (string $val) => [
                'value' => $val,
                'label' => self::from($val)->label(),
                'requires_reference' => self::from($val)->requiresExternalReference(),
            ],
            array_merge(self::manualValues(), [self::MPESA_STK->value, self::MPESA_C2B->value])
        );
    }

    /**
     * @return array<int, array{value: string, label: string, requires_reference: bool}>
     */
    public static function manualOptions(): array
    {
        return array_map(
            static fn (string $val) => [
                'value' => $val,
                'label' => self::from($val)->label(),
                'requires_reference' => self::from($val)->requiresExternalReference(),
            ],
            self::manualValues()
        );
    }
}
