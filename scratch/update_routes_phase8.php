<?php
\ = 'c:/xampp/htdocs/emining/routes/api.php';
\ = file_get_contents(\);

\ = <<<PHP
use App\Http\Controllers\Api\FeeStructureController;
use App\Http\Controllers\Api\StudentAccountController;
use App\Http\Controllers\Api\PaymentController;

PHP;
\ = str_replace('use Illuminate\Support\Facades\Route;', "use Illuminate\Support\Facades\Route;\n" . \, \);

\ = <<<PHP

    // Phase 8: Finance
    Route::get('/finance/fee-structures', [FeeStructureController::class, 'index']);
    Route::post('/finance/fee-structures', [FeeStructureController::class, 'store']);
    Route::get('/finance/student-account/{studentId}', [StudentAccountController::class, 'show']);
    Route::post('/finance/invoices', [StudentAccountController::class, 'billStudent']);
    Route::post('/finance/payments', [PaymentController::class, 'store']);

PHP;
\ = preg_replace('/(\/\/\s*Settings.*)/s', \ . "\n    ", \);
file_put_contents(\, \);
echo "Routes added successfully.\n";
