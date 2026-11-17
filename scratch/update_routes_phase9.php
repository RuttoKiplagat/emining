<?php
\ = 'c:/xampp/htdocs/emining/routes/api.php';
\ = file_get_contents(\);

\ = <<<PHP
use App\Http\Controllers\Api\AdmissionApplicationController;

PHP;
\ = str_replace('use Illuminate\Support\Facades\Route;', "use Illuminate\Support\Facades\Route;\n" . \, \);

\ = <<<PHP

// Phase 9: Public Admissions
Route::post('/admissions/apply', [AdmissionApplicationController::class, 'store']);

PHP;

\ = preg_replace('/(Route::prefix\(\'auth\'\)->group\()/', \ . "\n\", \);

\ = <<<PHP

    // Phase 9: Admissions Management
    Route::get('/admissions/applications', [AdmissionApplicationController::class, 'index']);
    Route::post('/admissions/applications/{id}/review', [AdmissionApplicationController::class, 'review']);

PHP;

\ = preg_replace('/(\/\/\s*Phase 8.*)/s', \ . "\n    ", \);

file_put_contents(\, \);
echo "Routes updated successfully.\n";
