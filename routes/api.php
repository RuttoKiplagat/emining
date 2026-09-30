<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DashboardController;

Route::prefix('auth')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])
        ->middleware('throttle:5,1');
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword']);
    Route::post('/reset-password', [AuthController::class, 'resetPassword']);

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/me', [AuthController::class, 'me']);
        Route::put('/change-password', [AuthController::class, 'changePassword']);
    });
});

// Dashboard route (authenticated)
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index']);

    // Academic Structure Routes
    Route::apiResource('departments', \App\Http\Controllers\DepartmentController::class);
    Route::apiResource('programs', \App\Http\Controllers\ProgramController::class);
    Route::apiResource('units', \App\Http\Controllers\UnitController::class);
    Route::apiResource('academic-years', \App\Http\Controllers\AcademicYearController::class);
    Route::apiResource('semesters', \App\Http\Controllers\SemesterController::class);
    Route::apiResource('intakes', \App\Http\Controllers\IntakeController::class);
});
