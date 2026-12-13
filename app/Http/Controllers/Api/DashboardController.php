<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DashboardService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    use ApiResponse;

    public function __construct(protected DashboardService $dashboardService) {}

    /**
     * Return role- and permission-scoped dashboard data for the authenticated user.
     * Any query parameters attempting to override role or user scope are ignored.
     */
    public function index(Request $request): JsonResponse
    {
        $data = $this->dashboardService->getDashboardForUser($request->user());

        return $this->successResponse($data, 'Dashboard data retrieved successfully');
    }
}
