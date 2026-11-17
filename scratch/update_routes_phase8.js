const fs = require('fs');
const path = 'c:/xampp/htdocs/emining/routes/api.php';
let code = fs.readFileSync(path, 'utf8');

const useStatements = 
use App\\Http\\Controllers\\Api\\FeeStructureController;
use App\\Http\\Controllers\\Api\\StudentAccountController;
use App\\Http\\Controllers\\Api\\PaymentController;
;
code = code.replace(/use Illuminate\\Support\\Facades\\Route;/, 'use Illuminate\\Support\\Facades\\Route;' + useStatements);

const routes = 

    // Phase 8: Finance
    Route::get('/finance/fee-structures', [FeeStructureController::class, 'index']);
    Route::post('/finance/fee-structures', [FeeStructureController::class, 'store']);
    Route::get('/finance/student-account/{studentId}', [StudentAccountController::class, 'show']);
    Route::post('/finance/invoices', [StudentAccountController::class, 'billStudent']);
    Route::post('/finance/payments', [PaymentController::class, 'store']);
;
code = code.replace(/(\/\/ Settings.*)/s, routes + '\n    ');

fs.writeFileSync(path, code);
console.log('Routes added successfully.');
