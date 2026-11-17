<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\StudentLedgerService;
use App\Models\Payment;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
    protected $ledgerService;

    public function __construct(StudentLedgerService $ledgerService)
    {
        $this->ledgerService = $ledgerService;
    }

    public function store(Request $request)
    {
        if (!$request->user()->hasPermission('finance.record_payment')) {
            abort(403);
        }

        $validated = $request->validate([
            'student_profile_id' => 'required|exists:student_profiles,id',
            'invoice_id' => 'nullable|exists:invoices,id',
            'amount' => 'required|numeric|min:0',
            'payment_method' => 'required|in:m-pesa,bank,cash,card,waiver',
            'reference_number' => 'required|string|unique:payments',
            'payment_date' => 'required|date',
            'remarks' => 'nullable|string'
        ]);

        $validated['status'] = 'completed';
        $validated['processed_by'] = $request->user()->id;

        $payment = $this->ledgerService->recordPayment($validated);
        return response()->json(['data' => $payment], 201);
    }
}