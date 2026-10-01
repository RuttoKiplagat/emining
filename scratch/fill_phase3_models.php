<?php

$files = [
    'app/Enums/StudentStatus.php' => '<?php
namespace App\Enums;

enum StudentStatus: string {
    case ACTIVE = "active";
    case SUSPENDED = "suspended";
    case WITHDRAWN = "withdrawn";
    case GRADUATED = "graduated";

    public function label(): string {
        return match($this) {
            self::ACTIVE => "Active",
            self::SUSPENDED => "Suspended",
            self::WITHDRAWN => "Withdrawn",
            self::GRADUATED => "Graduated",
        };
    }
}
',
    'app/Enums/TeacherStatus.php' => '<?php
namespace App\Enums;

enum TeacherStatus: string {
    case ACTIVE = "active";
    case ON_LEAVE = "on_leave";
    case TERMINATED = "terminated";

    public function label(): string {
        return match($this) {
            self::ACTIVE => "Active",
            self::ON_LEAVE => "On Leave",
            self::TERMINATED => "Terminated",
        };
    }
}
',
    'app/Models/StudentProfile.php' => '<?php
namespace App\Models;

use App\Traits\Auditable;
use App\Enums\StudentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StudentProfile extends Model
{
    use HasFactory, SoftDeletes, Auditable;

    protected $fillable = [
        "user_id", "admission_number", "first_name", "last_name", "other_names",
        "date_of_birth", "gender", "national_id", "phone", "alternative_phone",
        "address", "program_id", "intake_id", "status"
    ];

    protected $casts = [
        "date_of_birth" => "date",
        "status" => StudentStatus::class,
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function intake(): BelongsTo
    {
        return $this->belongsTo(Intake::class);
    }

    public function guardians(): HasMany
    {
        return $this->hasMany(StudentGuardian::class);
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(StudentStatusHistory::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(StudentDocument::class);
    }
}
',
    'app/Models/StudentGuardian.php' => '<?php
namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentGuardian extends Model
{
    use HasFactory, Auditable;

    protected $fillable = [
        "student_profile_id", "full_name", "relationship", "phone",
        "alternative_phone", "email", "address", "is_primary", "is_emergency_contact"
    ];

    protected $casts = [
        "is_primary" => "boolean",
        "is_emergency_contact" => "boolean",
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(StudentProfile::class, "student_profile_id");
    }
}
',
    'app/Models/StudentStatusHistory.php' => '<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentStatusHistory extends Model
{
    use HasFactory;

    protected $fillable = [
        "student_profile_id", "old_status", "new_status", "reason", "changed_by"
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(StudentProfile::class, "student_profile_id");
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, "changed_by");
    }
}
',
    'app/Models/StudentDocument.php' => '<?php
namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentDocument extends Model
{
    use HasFactory, Auditable;

    protected $fillable = [
        "student_profile_id", "document_type", "file_path", "original_name", "uploaded_by"
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(StudentProfile::class, "student_profile_id");
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, "uploaded_by");
    }
}
',
    'app/Models/TeacherProfile.php' => '<?php
namespace App\Models;

use App\Traits\Auditable;
use App\Enums\TeacherStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class TeacherProfile extends Model
{
    use HasFactory, SoftDeletes, Auditable;

    protected $fillable = [
        "user_id", "employee_number", "first_name", "last_name", "other_names",
        "date_of_birth", "gender", "national_id", "phone", "address",
        "qualifications", "hire_date", "status"
    ];

    protected $casts = [
        "date_of_birth" => "date",
        "hire_date" => "date",
        "qualifications" => "array",
        "status" => TeacherStatus::class,
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function departments(): BelongsToMany
    {
        return $this->belongsToMany(Department::class, "department_teacher");
    }
}
'
];

foreach ($files as $path => $content) {
    file_put_contents(__DIR__ . '/../' . $path, $content);
    echo "Wrote $path\n";
}
