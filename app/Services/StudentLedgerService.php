<?php

namespace App\Services;

use App\Models\StudentAccount;
use App\Models\Invoice;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;
use Exception;

class StudentLedgerService
{
    /**
     * Re-calculates the student's account balance safely based on all active invoices and payments.
     */
    public function recalculateAccount(int $studentId): StudentAccount
    {
        return DB::transaction(function () use ($studentId) {
            $account = StudentAccount::firstOrCreate(['student_profile_id' => $studentId]);

            $totalBilled = Invoice::where('student_profile_id', $studentId)
                ->where('status', '!=', 'cancelled')
                ->sum('amount');

            // Only count completed/verified payments towards total paid
            $totalPaid = Payment::where('student_profile_id', $studentId)
                ->where('status', 'completed')
                ->sum('amount');

            $account->total_billed = $totalBilled;
            $account->total_paid = $totalPaid;
            $account->balance = $totalBilled - $totalPaid;
            $account->save();

            return $account;
        });
    }

    /**
     * Bill a student for a specific fee structure.
     */
    public function createInvoice(array $data): Invoice
    {
        return DB::transaction(function () use ($data) {
            // Check if this exact fee structure was already billed to the student for the given period to prevent duplicate billing
            if (isset($data['fee_structure_id']) && isset($data['semester_id'])) {
                $existing = Invoice::where('student_profile_id', $data['student_profile_id'])
                    ->where('fee_structure_id', $data['fee_structure_id'])
                    ->where('semester_id', $data['semester_id'])
                    ->where('status', '!=', 'cancelled')
                    ->first();
                    
                if ($existing) {
                    throw new Exception("Student has already been billed for this fee structure in the given semester.");
                }
            }

            $invoice = Invoice::create($data);
            $this->recalculateAccount($data['student_profile_id']);
            return $invoice;
        });
    }

    /**
     * Record a payment and optionally allocate it to a specific invoice.
     */
    public function recordPayment(array $data): Payment
    {
        return DB::transaction(function () use ($data) {
            // Idempotency: verify reference number
            $existingPayment = Payment::where('reference_number', $data['reference_number'])->first();
            if ($existingPayment) {
                throw new Exception("Payment with this reference number already exists.");
            }

            $payment = Payment::create($data);

            if ($payment->status === 'completed') {
                if ($payment->invoice_id) {
                    $this->allocatePaymentToInvoice($payment);
                }
                $this->recalculateAccount($payment->student_profile_id);
            }

            return $payment;
        });
    }

    /**
     * Allocate payment amount to an invoice
     */
    protected function allocatePaymentToInvoice(Payment $payment): void
    {
        $invoice = Invoice::findOrFail($payment->invoice_id);
        $invoice->amount_paid += $payment->amount;

        if ($invoice->amount_paid >= $invoice->amount) {
            $invoice->status = 'paid';
        } else {
            $invoice->status = 'partial';
        }
        
        $invoice->save();
    }
}
