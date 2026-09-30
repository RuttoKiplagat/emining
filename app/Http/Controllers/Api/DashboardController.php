<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class DashboardController extends Controller
{
    /**
     * Dashboard overview placeholder.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $primaryRole = $user->roles()->first();
        
        return response()->json([
            'status' => 'success',
            'message' => 'Dashboard data retrieved successfully',
            'data' => [
                'role' => $primaryRole ? $primaryRole->name : 'User',
                'stats' => [
                    'active_courses' => 0,
                    'completed_courses' => 0,
                    'pending_tasks' => 0,
                ]
            ]
        ]);
    }
}
