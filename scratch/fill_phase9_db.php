<?php

\ = 'c:/xampp/htdocs/emining/database/migrations';
\ = 'c:/xampp/htdocs/emining/app/Models';

\ = <<<PHP
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admission_applications', function (Blueprint \) {
            \->id();
            \->string('first_name', 100);
            \->string('last_name', 100);
            \->string('middle_name', 100)->nullable();
            \->string('email', 150)->nullable();
            \->string('phone', 50);
            \->date('dob');
            \->enum('gender', ['Male', 'Female', 'Other']);
            \->string('national_id', 50)->nullable();
            \->text('address')->nullable();
            \->foreignId('program_id')->constrained('programs')->onDelete('cascade');
            \->foreignId('intake_id')->constrained('intakes')->onDelete('cascade');
            \->enum('status', ['pending', 'under_review', 'approved', 'rejected'])->default('pending');
            \->timestamp('application_date')->useCurrent();
            \->foreignId('reviewed_by')->nullable()->constrained('users')->onDelete('set null');
            \->timestamp('review_date')->nullable();
            \->text('remarks')->nullable();
            \->foreignId('created_student_id')->nullable()->constrained('student_profiles')->onDelete('set null');
            \->timestamps();
            \->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admission_applications');
    }
};
PHP;

\ = time();
file_put_contents(\ . '/' . date('Y_m_d_His', \) . '_create_admission_applications_table.php', \);

\ = <<<PHP
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Traits\Auditable;

class AdmissionApplication extends Model
{
    use SoftDeletes, HasFactory, Auditable;

    protected \ = [
        'first_name', 'last_name', 'middle_name', 'email', 'phone', 'dob',
        'gender', 'national_id', 'address', 'program_id', 'intake_id',
        'status', 'application_date', 'reviewed_by', 'review_date', 'remarks',
        'created_student_id'
    ];

    protected \ = [
        'dob' => 'date',
        'application_date' => 'datetime',
        'review_date' => 'datetime',
    ];

    public function program() { return \->belongsTo(Program::class); }
    public function intake() { return \->belongsTo(Intake::class); }
    public function reviewer() { return \->belongsTo(User::class, 'reviewed_by'); }
    public function student() { return \->belongsTo(StudentProfile::class, 'created_student_id'); }
}
PHP;

file_put_contents(\ . '/AdmissionApplication.php', \);

echo "Phase 9 Migrations and Models generated successfully.\n";
