<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\StudentAccountStatus;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\StudentAccount;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\Providers\BankCsvProvider;
use App\Support\Money;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BankStatementImportService
{
    public function __construct(
        private BankCsvProvider $provider,
        private AuditService $auditService
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     */
    public function listImports(array $filters = []): LengthAwarePaginator
    {
        $query = BankStatementImport::query()
            ->with('importer:id,name,username')
            ->withCount('lines')
            ->orderByDesc('id');

        if (! empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            $query->where(function ($q) use ($term) {
                $q->where('bank_name', 'like', "%{$term}%")
                    ->orWhere('account_number', 'like', "%{$term}%")
                    ->orWhere('file_name', 'like', "%{$term}%");
            });
        }

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));

        return $query->paginate($perPage);
    }

    public function getImportDetail(BankStatementImport $import): BankStatementImport
    {
        return $import->load([
            'importer:id,name,username',
            'lines' => fn ($q) => $q->with([
                'matchedStudent:id,admission_number,first_name,last_name,deleted_at',
                'matchedInvoice:id,invoice_number,description,amount,amount_paid,balance,status',
                'matchedPayment:id,receipt_number,external_reference,amount,status,verification_status',
                'reconciler:id,name',
            ])->orderBy('line_number'),
        ]);
    }

    /**
     * Parse, validate, deduplicate, classify, and store a Bank CSV statement atomically.
     *
     * @param  array<string, mixed>  $data
     */
    public function importStatement(array $data, User $actor): BankStatementImport
    {
        $bankName = trim((string) ($data['bank_name'] ?? ''));
        if ($bankName === '') {
            throw ValidationException::withMessages([
                'bank_name' => 'Bank name is required for statement import.',
            ]);
        }

        $accountNumber = isset($data['account_number']) && trim((string) $data['account_number']) !== ''
            ? trim((string) $data['account_number'])
            : null;
        $notes = isset($data['notes']) && trim((string) $data['notes']) !== ''
            ? trim((string) $data['notes'])
            : null;

        $fileName = 'statement.csv';
        $rawContent = '';

        if (($data['file'] ?? null) instanceof UploadedFile) {
            /** @var UploadedFile $file */
            $file = $data['file'];
            $fileName = $file->getClientOriginalName() ?: 'statement.csv';
            $rawContent = (string) file_get_contents($file->getRealPath());
        } elseif (! empty($data['csv_content'])) {
            $rawContent = (string) $data['csv_content'];
            $fileName = ! empty($data['file_name']) ? trim((string) $data['file_name']) : 'statement.csv';
        }

        if (trim($rawContent) === '') {
            throw ValidationException::withMessages([
                'file' => 'Uploaded bank statement CSV is empty.',
            ]);
        }

        $defaultCurrency = strtoupper(trim((string) ($data['currency'] ?? Setting::get('currency') ?: 'KES')));
        $fileHash = hash('sha256', $bankName.'|'.($accountNumber ?? '').'|'.trim($rawContent));

        $parsedRows = $this->provider->parseCsv($rawContent, $defaultCurrency);
        $storedPath = 'finance/bank-imports/'.date('Y/m').'/'.Str::uuid().'-'.preg_replace('/[^A-Za-z0-9._-]/', '_', $fileName);

        return DB::transaction(function () use ($bankName, $accountNumber, $notes, $fileName, $rawContent, $fileHash, $defaultCurrency, $parsedRows, $storedPath, $actor) {
            if (BankStatementImport::where('file_hash', $fileHash)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages([
                    'file' => 'Duplicate bank statement file detected: this CSV has already been imported.',
                ]);
            }

            $import = BankStatementImport::create([
                'bank_name' => $bankName,
                'account_number' => $accountNumber,
                'file_name' => $fileName,
                'file_path' => $storedPath,
                'file_hash' => $fileHash,
                'currency' => $defaultCurrency,
                'total_rows' => count($parsedRows),
                'status' => 'processed',
                'imported_by' => $actor->id,
                'imported_at' => now(),
                'notes' => $notes,
            ]);

            $matchedCount = 0;
            $unmatchedCount = 0;
            $duplicateCount = 0;
            $seenHashesInFile = [];

            foreach ($parsedRows as $row) {
                $canonicalHash = hash('sha256', implode('|', [
                    strtolower($bankName),
                    strtolower($accountNumber ?? ''),
                    $row['transaction_date'],
                    strtoupper((string) ($row['bank_reference'] ?? '')),
                    $row['credit_amount'],
                    $row['debit_amount'],
                    strtoupper(trim((string) ($row['narration'] ?? ''))),
                ]));

                $creditStr = Money::fromDecimalString($row['credit_amount']);
                $debitStr = Money::fromDecimalString($row['debit_amount']);
                $bankRef = $row['bank_reference'];
                $narration = $row['narration'];

                $isExistingLineDup = isset($seenHashesInFile[$canonicalHash])
                    || BankStatementLine::where('row_hash', $canonicalHash)->lockForUpdate()->exists();

                if (! $isExistingLineDup && $bankRef !== null && Money::isPositive($creditStr)) {
                    $isExistingLineDup = BankStatementLine::where('bank_reference', $bankRef)
                        ->where('credit_amount', $creditStr)
                        ->where('transaction_date', $row['transaction_date'])
                        ->lockForUpdate()
                        ->exists();
                }

                $seenHashesInFile[$canonicalHash] = true;
                $storageRowHash = $isExistingLineDup
                    ? hash('sha256', "DUP:{$import->id}:{$row['line_number']}:{$canonicalHash}")
                    : $canonicalHash;

                $classification = $this->classifyRow(
                    $row,
                    $creditStr,
                    $debitStr,
                    $defaultCurrency,
                    $isExistingLineDup
                );

                if (in_array($classification['status'], ['matched_existing', 'suggested'], true)) {
                    $matchedCount++;
                } elseif ($classification['status'] === 'duplicate') {
                    $duplicateCount++;
                } elseif (in_array($classification['status'], ['unmatched', 'ambiguous', 'amount_mismatch', 'reference_mismatch'], true)) {
                    $unmatchedCount++;
                }

                BankStatementLine::create([
                    'bank_statement_import_id' => $import->id,
                    'line_number' => $row['line_number'],
                    'row_hash' => $storageRowHash,
                    'transaction_date' => $row['transaction_date'],
                    'value_date' => $row['value_date'],
                    'bank_reference' => $bankRef,
                    'narration' => $narration,
                    'payer_name' => $row['payer_name'],
                    'credit_amount' => $creditStr,
                    'debit_amount' => $debitStr,
                    'currency' => $row['currency'],
                    'extracted_reference' => $classification['extracted_reference'],
                    'reconciliation_status' => $classification['status'],
                    'mismatch_reason' => $classification['reason'],
                    'matched_student_profile_id' => $classification['student_id'],
                    'matched_invoice_id' => $classification['invoice_id'],
                    'matched_payment_id' => $classification['payment_id'],
                    'raw_row' => $row['raw_row'],
                ]);
            }

            $import->update([
                'matched_rows' => $matchedCount,
                'unmatched_rows' => $unmatchedCount,
                'duplicate_rows' => $duplicateCount,
            ]);

            Storage::disk('local')->put($storedPath, $rawContent);

            $this->auditService->log(
                'bank_statement_imported',
                $import,
                [],
                [
                    'bank_name' => $bankName,
                    'file_name' => $fileName,
                    'total_rows' => $import->total_rows,
                    'matched_rows' => $matchedCount,
                    'unmatched_rows' => $unmatchedCount,
                    'duplicate_rows' => $duplicateCount,
                ],
                "Imported {$bankName} CSV ({$fileName}): {$import->total_rows} rows ({$matchedCount} matched/suggested, {$unmatchedCount} needing review, {$duplicateCount} duplicates)"
            );

            return $this->getImportDetail($import->fresh());
        });
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{status: string, reason: ?string, extracted_reference: ?string, student_id: ?int, invoice_id: ?int, payment_id: ?int}
     */
    private function classifyRow(
        array $row,
        string $creditStr,
        string $debitStr,
        string $defaultCurrency,
        bool $isDuplicateLine
    ): array {
        if (! Money::isPositive($creditStr)) {
            return [
                'status' => 'ignored',
                'reason' => Money::isPositive($debitStr) ? 'Bank debit / charge entry excluded from student receipts.' : 'Zero credit row.',
                'extracted_reference' => null,
                'student_id' => null,
                'invoice_id' => null,
                'payment_id' => null,
            ];
        }

        if ($isDuplicateLine) {
            return [
                'status' => 'duplicate',
                'reason' => 'Duplicate statement line already imported previously; blocked from double posting.',
                'extracted_reference' => $row['bank_reference'],
                'student_id' => null,
                'invoice_id' => null,
                'payment_id' => null,
            ];
        }

        if (strtoupper((string) $row['currency']) !== $defaultCurrency) {
            return [
                'status' => 'amount_mismatch',
                'reason' => "Row currency ({$row['currency']}) differs from institutional currency ({$defaultCurrency}).",
                'extracted_reference' => $row['bank_reference'],
                'student_id' => null,
                'invoice_id' => null,
                'payment_id' => null,
            ];
        }

        $bankRef = trim((string) ($row['bank_reference'] ?? ''));
        if ($bankRef !== '') {
            $existingPayment = Payment::withTrashed()
                ->where('external_reference', $bankRef)
                ->orWhere('reference_number', $bankRef)
                ->first();

            if ($existingPayment) {
                $pmtAmt = Money::fromDecimalString($existingPayment->amount ?? '0.00');
                if (Money::compare($pmtAmt, $creditStr) !== 0) {
                    return [
                        'status' => 'amount_mismatch',
                        'reason' => "Bank credit {$defaultCurrency} {$creditStr} differs from existing payment {$existingPayment->receipt_number} ({$existingPayment->currency} {$pmtAmt}).",
                        'extracted_reference' => $bankRef,
                        'student_id' => (int) $existingPayment->student_profile_id,
                        'invoice_id' => $existingPayment->invoice_id ? (int) $existingPayment->invoice_id : null,
                        'payment_id' => (int) $existingPayment->id,
                    ];
                }

                return [
                    'status' => 'matched_existing',
                    'reason' => "Matches recorded payment {$existingPayment->receipt_number} ({$existingPayment->external_reference}).",
                    'extracted_reference' => $bankRef,
                    'student_id' => (int) $existingPayment->student_profile_id,
                    'invoice_id' => $existingPayment->invoice_id ? (int) $existingPayment->invoice_id : null,
                    'payment_id' => (int) $existingPayment->id,
                ];
            }
        }

        $haystack = trim(($bankRef !== '' ? $bankRef.' ' : '').(string) ($row['narration'] ?? ''));
        $tokens = $this->extractReferenceTokens($haystack);

        if (empty($tokens)) {
            return [
                'status' => 'unmatched',
                'reason' => 'No recognizable student admission number, account number, or invoice reference found.',
                'extracted_reference' => null,
                'student_id' => null,
                'invoice_id' => null,
                'payment_id' => null,
            ];
        }

        $candidateStudents = [];
        $matchedInvoiceId = null;
        $bestRef = $tokens[0];

        foreach ($tokens as $tok) {
            if (str_starts_with($tok, 'INV-')) {
                $invs = Invoice::whereRaw('UPPER(invoice_number) = ?', [$tok])
                    ->whereIn('status', InvoiceStatus::openDbValues())
                    ->get();
                foreach ($invs as $inv) {
                    $candidateStudents[(int) $inv->student_profile_id] = true;
                    $matchedInvoiceId = $matchedInvoiceId ?: (int) $inv->id;
                    $bestRef = $tok;
                }
            } elseif (str_starts_with($tok, 'FIN-STU-')) {
                $accts = StudentAccount::whereRaw('UPPER(account_number) = ?', [$tok])->get();
                foreach ($accts as $acct) {
                    $candidateStudents[(int) $acct->student_profile_id] = true;
                    $bestRef = $tok;
                }
            } else {
                $stus = StudentProfile::whereNull('deleted_at')->whereRaw('UPPER(admission_number) = ?', [$tok])->get(['id']);
                foreach ($stus as $stu) {
                    $candidateStudents[(int) $stu->id] = true;
                    $bestRef = $tok;
                }
            }
        }

        $studentIds = array_keys($candidateStudents);
        if (count($studentIds) > 1) {
            return [
                'status' => 'ambiguous',
                'reason' => 'Multiple student accounts/references detected in narration; manual disambiguation required.',
                'extracted_reference' => $bestRef,
                'student_id' => null,
                'invoice_id' => null,
                'payment_id' => null,
            ];
        }

        if (count($studentIds) === 1) {
            $sid = (int) $studentIds[0];
            $acct = StudentAccount::where('student_profile_id', $sid)->first();
            $acctStatus = $acct?->status instanceof StudentAccountStatus
                ? $acct->status
                : StudentAccountStatus::tryFrom((string) ($acct?->status ?? 'active'));

            if ($acctStatus === StudentAccountStatus::CLOSED) {
                return [
                    'status' => 'reference_mismatch',
                    'reason' => "Matched student account ({$bestRef}) is closed; cannot auto-suggest payment posting.",
                    'extracted_reference' => $bestRef,
                    'student_id' => $sid,
                    'invoice_id' => $matchedInvoiceId,
                    'payment_id' => null,
                ];
            }

            return [
                'status' => 'suggested',
                'reason' => "Suggested match via '{$bestRef}'; confirm allocation or credit posting.",
                'extracted_reference' => $bestRef,
                'student_id' => $sid,
                'invoice_id' => $matchedInvoiceId,
                'payment_id' => null,
            ];
        }

        return [
            'status' => 'unmatched',
            'reason' => "Extracted token '{$bestRef}' did not match an active student or open invoice.",
            'extracted_reference' => $bestRef,
            'student_id' => null,
            'invoice_id' => null,
            'payment_id' => null,
        ];
    }

    /**
     * @return list<string>
     */
    private function extractReferenceTokens(string $text): array
    {
        $upper = strtoupper($text);
        $found = [];

        if (preg_match_all('/\bINV-\d{4}-\d+\b/', $upper, $m1)) {
            foreach ($m1[0] as $t) {
                $found[$t] = true;
            }
        }
        if (preg_match_all('/\bFIN-STU-\d+\b/', $upper, $m2)) {
            foreach ($m2[0] as $t) {
                $found[$t] = true;
            }
        }
        if (preg_match_all('/\b[A-Z]{2,8}\/\d{4}\/[A-Z0-9-]+\b/', $upper, $m3)) {
            foreach ($m3[0] as $t) {
                $found[$t] = true;
            }
        }

        return array_keys($found);
    }
}
