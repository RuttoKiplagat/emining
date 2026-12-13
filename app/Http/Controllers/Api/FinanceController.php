<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\FeeStructureResource;
use App\Http\Resources\StudentAccountResource;
use App\Models\FeeStructure;
use App\Models\StudentAccount;
use App\Services\PaymentAllocationService;
use App\Services\StudentAccountService;
use App\Services\StudentInvoiceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FinanceController extends Controller
{
    public function __construct(
        private StudentAccountService $accountService,
        private StudentInvoiceService $invoiceService,
        private PaymentAllocationService $paymentService
    ) {}

    public function overview(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->can('viewAny', StudentAccount::class) && ! $user->can('viewAny', FeeStructure::class)) {
            abort(403);
        }

        $overview = $this->accountService->getFinanceOverview();

        return response()->json([
            'currency' => $overview['currency'],
            'fee_structures_summary' => $overview['fee_structures_summary'],
            'accounts_summary' => $overview['accounts_summary'],
            'invoices_summary' => $this->invoiceService->getStats(),
            'payments_summary' => $this->paymentService->getStats(),
            'recent_fee_structures' => FeeStructureResource::collection($overview['recent_fee_structures'])->resolve(),
            'recent_accounts' => StudentAccountResource::collection($overview['recent_accounts'])->resolve(),
            'recent_audit_logs' => $overview['recent_audit_logs'],
            'programs' => $overview['programs'],
        ]);
    }
}
