<?php

declare(strict_types=1);

namespace App\Services\Providers;

use App\Contracts\PaymentProviderInterface;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;
use Throwable;

class BankCsvProvider implements PaymentProviderInterface
{
    public function providerKey(): string
    {
        return 'bank_csv';
    }

    public function displayName(): string
    {
        return 'Bank Statement CSV Import';
    }

    public function mode(): string
    {
        return $this->isConfigured() ? 'csv_import' : 'disabled';
    }

    public function isConfigured(): bool
    {
        return (bool) config('services.bank_import.enabled', true);
    }

    /**
     * @return array<string, mixed>
     */
    public function safeStatus(): array
    {
        return [
            'provider' => $this->providerKey(),
            'name' => $this->displayName(),
            'enabled' => $this->isConfigured(),
            'configured' => $this->isConfigured(),
            'mode' => $this->mode(),
            'max_file_kb' => (int) config('services.bank_import.max_file_kb', 5120),
            'supported_banks' => (array) config('services.bank_import.supported_banks', []),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function initiatePayment(array $payload): array
    {
        throw ValidationException::withMessages([
            'provider' => 'Direct live bank API initiation is disabled; upload an official bank statement CSV for reconciliation.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function verifyTransaction(string $identifier, array $context = []): array
    {
        return [
            'verified' => false,
            'status' => 'manual_reconciliation_required',
            'identifier' => $identifier,
            'verification_mode' => 'csv_statement_match',
        ];
    }

    /**
     * Parse and validate raw CSV statement content into normalized candidate lines.
     *
     * @return array<int, array<string, mixed>>
     */
    public function parseCsv(string $rawCsv, string $defaultCurrency = 'KES'): array
    {
        $cleanCsv = preg_replace('/^\xEF\xBB\xBF/', '', $rawCsv) ?? $rawCsv;
        $lines = preg_split("/\r\n|\n|\r/", trim($cleanCsv));
        if (! is_array($lines) || count($lines) < 2) {
            throw ValidationException::withMessages([
                'file' => 'Bank statement CSV must contain a header row and at least one transaction row.',
            ]);
        }

        if (count($lines) > 5001) {
            throw ValidationException::withMessages([
                'file' => 'Bank statement CSV exceeds the maximum allowed 5,000 transaction rows per upload.',
            ]);
        }

        $header = array_map(
            static fn ($h) => strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '_', (string) $h), '_')),
            str_getcsv((string) array_shift($lines))
        );

        $colMap = $this->resolveColumnMap($header);
        if ($colMap['date'] === null || ($colMap['credit'] === null && $colMap['amount'] === null)) {
            throw ValidationException::withMessages([
                'file' => 'CSV header must include a transaction date column and a Credit / Paid In / Amount column.',
            ]);
        }

        $parsed = [];
        $lineNumber = 1;
        foreach ($lines as $rawLine) {
            $lineNumber++;
            if (trim((string) $rawLine) === '') {
                continue;
            }

            $cells = str_getcsv((string) $rawLine);
            $rawAssoc = [];
            foreach ($header as $idx => $key) {
                $rawAssoc[$key ?: "col_{$idx}"] = $cells[$idx] ?? null;
            }

            $dateRaw = trim((string) ($cells[$colMap['date']] ?? ''));
            try {
                if ($dateRaw === '') {
                    throw new \RuntimeException('Missing date');
                }
                $txDate = Carbon::parse($dateRaw)->format('Y-m-d');
            } catch (Throwable) {
                throw ValidationException::withMessages([
                    'file' => "Row {$lineNumber} contains an invalid or missing transaction date ('{$dateRaw}').",
                ]);
            }

            $valueDate = null;
            if ($colMap['value_date'] !== null && trim((string) ($cells[$colMap['value_date']] ?? '')) !== '') {
                try {
                    $valueDate = Carbon::parse(trim((string) $cells[$colMap['value_date']]))->format('Y-m-d');
                } catch (Throwable) {
                    $valueDate = $txDate;
                }
            }

            $creditStr = $this->parseMoneyCell($colMap['credit'] !== null ? ($cells[$colMap['credit']] ?? '0') : '0', $lineNumber, 'credit');
            $debitStr = $this->parseMoneyCell($colMap['debit'] !== null ? ($cells[$colMap['debit']] ?? '0') : '0', $lineNumber, 'debit');

            if ($colMap['credit'] === null && $colMap['amount'] !== null) {
                $amtRaw = str_replace([',', ' '], '', trim((string) ($cells[$colMap['amount']] ?? '0')));
                if (! is_numeric($amtRaw)) {
                    throw ValidationException::withMessages([
                        'file' => "Row {$lineNumber} contains a non-numeric amount ('{$amtRaw}').",
                    ]);
                }
                if ((float) $amtRaw < 0) {
                    $debitStr = Money::fromDecimalString((string) abs((float) $amtRaw));
                } else {
                    $creditStr = Money::fromDecimalString($amtRaw);
                }
            }

            $bankRef = $colMap['reference'] !== null ? trim((string) ($cells[$colMap['reference']] ?? '')) : '';
            $narration = $colMap['narration'] !== null ? trim((string) ($cells[$colMap['narration']] ?? '')) : '';
            $payerName = $colMap['payer'] !== null ? trim((string) ($cells[$colMap['payer']] ?? '')) : '';
            $rowCurrency = $colMap['currency'] !== null && trim((string) ($cells[$colMap['currency']] ?? '')) !== ''
                ? strtoupper(trim((string) $cells[$colMap['currency']]))
                : strtoupper($defaultCurrency);

            $parsed[] = [
                'line_number' => $lineNumber,
                'transaction_date' => $txDate,
                'value_date' => $valueDate,
                'bank_reference' => $bankRef !== '' ? $bankRef : null,
                'narration' => $narration !== '' ? $narration : null,
                'payer_name' => $payerName !== '' ? $payerName : null,
                'credit_amount' => $creditStr,
                'debit_amount' => $debitStr,
                'currency' => $rowCurrency,
                'raw_row' => $rawAssoc,
            ];
        }

        if (empty($parsed)) {
            throw ValidationException::withMessages([
                'file' => 'No valid transaction rows were found in the uploaded CSV.',
            ]);
        }

        return $parsed;
    }

    /**
     * @param  list<string>  $header
     * @return array<string, int|null>
     */
    private function resolveColumnMap(array $header): array
    {
        $find = static function (array $candidates) use ($header): ?int {
            foreach ($candidates as $name) {
                $idx = array_search($name, $header, true);
                if ($idx !== false) {
                    return (int) $idx;
                }
            }

            return null;
        };

        return [
            'date' => $find(['transaction_date', 'trans_date', 'posting_date', 'date', 'tx_date']),
            'value_date' => $find(['value_date', 'val_date']),
            'reference' => $find(['reference', 'bank_reference', 'ref', 'ref_no', 'reference_number', 'trans_ref', 'cheque_no', 'receipt_no']),
            'narration' => $find(['narration', 'description', 'particulars', 'details', 'memo', 'remarks']),
            'payer' => $find(['payer_name', 'payer', 'customer_name', 'sender', 'account_name']),
            'credit' => $find(['credit', 'credit_amount', 'paid_in', 'deposit', 'deposits', 'cr']),
            'debit' => $find(['debit', 'debit_amount', 'paid_out', 'withdrawal', 'withdrawals', 'dr']),
            'amount' => $find(['amount', 'tx_amount', 'transaction_amount']),
            'currency' => $find(['currency', 'ccy', 'curr']),
        ];
    }

    private function parseMoneyCell(?string $raw, int $lineNumber, string $column): string
    {
        $clean = str_replace([',', ' '], '', trim((string) $raw));
        if ($clean === '' || $clean === '-' || $clean === '--') {
            return '0.00';
        }
        if (! is_numeric($clean) || (float) $clean < 0) {
            throw ValidationException::withMessages([
                'file' => "Row {$lineNumber} contains an invalid {$column} value ('{$raw}').",
            ]);
        }

        return Money::fromDecimalString($clean);
    }
}
