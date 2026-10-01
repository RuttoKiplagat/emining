<?php

// Phase 7 appending script
$append = <<<EOF

    // Phase 7: Grading & Results
    Route::apiResource('grading-schemes', App\Http\Controllers\Api\GradingSchemeController::class);
    Route::post('results/process', [App\Http\Controllers\Api\ResultProcessingController::class, 'processSemesterUnit']);
    Route::get('student/my-results', [App\Http\Controllers\Api\StudentResultController::class, 'index']);
EOF;

$file = 'c:\xampp\htdocs\emining\routes\api.php';
$current = file_get_contents($file);
$current = preg_replace('/}\);\s*\Z/', "$append\n});\n", $current);
file_put_contents($file, $current);
