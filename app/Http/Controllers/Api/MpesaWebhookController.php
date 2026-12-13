<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\MpesaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MpesaWebhookController extends Controller
{
    public function __construct(
        private MpesaService $mpesaService
    ) {}

    public function stkCallback(Request $request): JsonResponse
    {
        $result = $this->mpesaService->handleStkCallback($request->all(), $request);

        return response()->json([
            'ResultCode' => 0,
            'ResultDesc' => 'Callback processed',
            'meta' => [
                'outcome' => $result['outcome'] ?? 'processed',
                'transaction_id' => $result['tx_id'] ?? null,
                'payment_id' => $result['payment_id'] ?? null,
            ],
        ]);
    }

    public function c2bValidation(Request $request): JsonResponse
    {
        return response()->json($this->mpesaService->handleC2bValidation($request->all(), $request));
    }

    public function c2bConfirmation(Request $request): JsonResponse
    {
        return response()->json($this->mpesaService->handleC2bConfirmation($request->all(), $request));
    }
}
