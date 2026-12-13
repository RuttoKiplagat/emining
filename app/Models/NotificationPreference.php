<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NotificationPreference extends Model
{
    use HasFactory;

    public const CATEGORIES = [
        'academic' => 'Academic & Examinations',
        'attendance' => 'Attendance & Class Schedules',
        'finance' => 'Finance, Invoices & Payments',
        'enrollment' => 'Enrollments & Programs',
        'registration' => 'Unit Registrations',
        'admissions' => 'Admissions & Applications',
        'security' => 'Account Security Alerts',
        'system' => 'General Institutional Notices',
    ];

    public const MANDATORY_IN_APP_CATEGORIES = ['security'];

    protected $fillable = [
        'user_id',
        'category',
        'in_app_enabled',
        'email_enabled',
        'sms_enabled',
    ];

    protected $casts = [
        'in_app_enabled' => 'boolean',
        'email_enabled' => 'boolean',
        'sms_enabled' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
