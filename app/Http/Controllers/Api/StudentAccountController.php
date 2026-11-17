<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StudentAccount;
use App\Models\Invoice;
use App\Models\Payment;
use App\Services\StudentLedgerService;
use Illuminate\Http\Request;

class StudentAccountController extends Controller
{
    protected $ledgerService;

    public function __construct(StudentLedgerService $ledgerService)
    {
        $this->ledgerService = $ledgerService;
    }

    public function show(Request $request, int $studentId)
    {
        if (!$request->user()->hasPermission('finance.view_all')) {
            // Check view own
            if (!$request->user()->hasPermission('finance.view_own') || $request->user()->studentProfile?->id !== $studentId) {
                abort(403);
            }
        }

        $account = StudentAccount::firstOrCreate(['student_profile_id' => $studentId]);
        $invoices = Invoice::where('student_profile_id', $studentId)->get();
        $payments = Payment::where('student_profile_id', $studentId)->get();

        return response()->json([
            'account' => $account,
            'invoices' => $invoices,
            'payments' => $payments
        ]);
    }

    public function billStudent(Request $request)
    {
        if (!$request->user()->hasPermission('finance.manage_structures')) {
            abort(403);
        }

        $validated = $request->validate([
            'student_profile_id' => 'required|exists:student_profiles,id',
            'fee_structure_id' => 'required|exists:fee_structures,id',
            'academic_year_id' => 'required|exists:academic_years,id',
            'semester_id' => 'required|exists:semesters,id',
            'description' => 'required|string',
            'amount' => 'required|numeric|min:0',
            'due_date' => 'nullable|date',
        ]);

        $invoice = $this->ledgerService->createInvoice($validated);
        return response()->json(['data' => $invoice], 201);
    }
}