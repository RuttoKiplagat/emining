<?php

$apiPath = 'c:/xampp/htdocs/emining/routes/api.php';

if (!file_exists($apiPath)) {
    exit("Error: Could not find {$apiPath}\n");
}

$apiContent = file_get_contents($apiPath);
if ($apiContent === false) {
    exit("Error: Failed to read {$apiPath}\n");
}

// 1. Add controller import
$importLine = 'use App\Http\Controllers\Api\AdmissionApplicationController;';
if (strpos($apiContent, $importLine) === false) {
    $apiContent = str_replace(
        'use Illuminate\Support\Facades\Route;',
        "use Illuminate\Support\Facades\Route;\n" . $importLine,
        $apiContent
    );
}

// 2. Add public admissions routes (fill in your public route(s) below)
$publicRoutes = <<<'PHP'
// Phase 9: Public Admissions
// Example: Route::post('/admissions/apply', [AdmissionApplicationController::class, 'store']);

PHP;

if (strpos($apiContent, '// Phase 9: Public Admissions') === false) {
    $apiContent = preg_replace(
        '/(Route::prefix\(\'auth\'\)->group\()/',
        $publicRoutes . "\n$1",
        $apiContent,
        1,
        $publicCount
    );

    if ($publicCount === 0) {
        echo "Warning: Could not find Route::prefix('auth')->group( anchor.\n";
    }
}

// 3. Add authenticated management routes before Phase 8
$managementRoutes = <<<'PHP'
    // Phase 9: Admissions Management
    Route::get('/admissions/applications', [AdmissionApplicationController::class, 'index']);
    Route::post('/admissions/applications/{id}/review', [AdmissionApplicationController::class, 'review']);
PHP;

if (strpos($apiContent, '/admissions/applications') === false) {
    $apiContent = preg_replace(
        '/(\/\/\s*Phase 8.*)/s',
        $managementRoutes . "\n\n    $1",
        $apiContent,
        1,
        $mgmtCount
    );

    if ($mgmtCount === 0) {
        echo "Warning: Could not find '// Phase 8' anchor.\n";
    }
}

// 4. Write changes back to routes/api.php
if (file_put_contents($apiPath, $apiContent) === false) {
    exit("Error: Failed to write {$apiPath}\n");
}

echo "Routes updated successfully.\n";
