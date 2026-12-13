<?php

$migrationsPath = 'c:/xampp/htdocs/emining/database/migrations';
$modelsPath = 'c:/xampp/htdocs/emining/app/Models';

$migrationContent = <<<'PHP'
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admission_applications', function (Blueprint $table) {
            $table->id();
            $table->string('first_name', 100);
            $table->string('last_name', 100);
            $table->string('middle_name', 100)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('phone', 50);
            $table->date('dob');
            $table->enum('gender', ['Male', 'Female', 'Other']);
            $table->string('national_id', 50)->nullable();
            $table->text('address')->nullable();
            $table->foreignId('program_id')->constrained('programs')->onDelete('cascade');
            $table->foreignId('intake_id')->constrained('intakes')->onDelete('cascade');
            $table->enum('status', ['pending', 'under_review', 'approved', 'rejected'])->default('pending');
            $table->timestamp('application_date')->useCurrent();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->onDelete('set null');
            $table->timestamp('review_date')->nullable();
            $table->text('remarks')->nullable();
            $table->foreignId('created_student_id')->nullable()->constrained('student_profiles')->onDelete('set null');
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admission_applications');
    }
};
PHP;

$timestamp = time();
$migrationFile = $migrationsPath . '/' . date('Y_m_d_His', $timestamp) . '_create_admission_applications_table.php';

if (file_put_contents($migrationFile, $migrationContent) === false) {
    exit("Error: Failed to write {$migrationFile}\n");
}

$modelContent = <<<'PHP'
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Traits\Auditable;

class AdmissionApplication extends Model
{
    use SoftDeletes, HasFactory, Auditable;

    protected $fillable = [
        'first_name', 'last_name', 'middle_name', 'email', 'phone', 'dob',
        'gender', 'national_id', 'address', 'program_id', 'intake_id',
        'status', 'application_date', 'reviewed_by', 'review_date', 'remarks',
        'created_student_id',
    ];

    protected $casts = [
        'dob' => 'date',
        'application_date' => 'datetime',
        'review_date' => 'datetime',
    ];

    public function program() { return $this->belongsTo(Program::class); }
    public function intake() { return $this->belongsTo(Intake::class); }
    public function reviewer() { return $this->belongsTo(User::class, 'reviewed_by'); }
    public function student() { return $this->belongsTo(StudentProfile::class, 'created_student_id'); }
}
PHP;

$modelFile = $modelsPath . '/AdmissionApplication.php';

if (file_put_contents($modelFile, $modelContent) === false) {
    exit("Error: Failed to write {$modelFile}\n");
}

echo "Phase 9 Migrations and Models generated successfully.\n";
