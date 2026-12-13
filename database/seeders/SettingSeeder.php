<?php

namespace Database\Seeders;

use App\Models\Setting;
use Illuminate\Database\Seeder;

class SettingSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $settings = [
            // General
            ['group' => 'general', 'key' => 'institution_name', 'value' => 'Emining Training Institute', 'type' => 'string', 'is_public' => true, 'description' => 'Official institution name'],
            ['group' => 'general', 'key' => 'institution_short_name', 'value' => 'EMI', 'type' => 'string', 'is_public' => true],
            ['group' => 'general', 'key' => 'institution_email', 'value' => 'info@emining.ac.ke', 'type' => 'string', 'is_public' => true],
            ['group' => 'general', 'key' => 'institution_phone', 'value' => '+254700000000', 'type' => 'string', 'is_public' => true],
            ['group' => 'general', 'key' => 'institution_address', 'value' => 'Emining, Baringo County, Kenya', 'type' => 'string', 'is_public' => true],
            ['group' => 'general', 'key' => 'currency', 'value' => 'KES', 'type' => 'string', 'is_public' => true],
            ['group' => 'general', 'key' => 'currency_symbol', 'value' => 'KSh', 'type' => 'string', 'is_public' => true],

            // Academic
            ['group' => 'academic', 'key' => 'admission_number_prefix', 'value' => 'EMI', 'type' => 'string'],
            ['group' => 'academic', 'key' => 'admission_number_format', 'value' => '{prefix}/{year}/{sequence}', 'type' => 'string'],
            ['group' => 'academic', 'key' => 'registration_mode', 'value' => 'approval', 'type' => 'string', 'description' => 'auto or approval'],
            ['group' => 'academic', 'key' => 'max_units_per_semester', 'value' => '8', 'type' => 'integer'],
            ['group' => 'academic', 'key' => 'min_attendance_percentage', 'value' => '75', 'type' => 'integer'],
            ['group' => 'academic', 'key' => 'attendance_edit_window_hours', 'value' => '24', 'type' => 'integer', 'description' => 'Hours after session end time before attendance automatically locks for lecturers'],
            ['group' => 'academic', 'key' => 'supplementary_fee_structure_id', 'value' => '', 'type' => 'string', 'description' => 'Optional active EXAM FeeStructure ID billed for supplementary examinations'],
            ['group' => 'academic', 'key' => 'special_fee_structure_id', 'value' => '', 'type' => 'string', 'description' => 'Optional active EXAM FeeStructure ID billed for special examinations'],
            ['group' => 'academic', 'key' => 'retake_fee_structure_id', 'value' => '', 'type' => 'string', 'description' => 'Optional active EXAM FeeStructure ID billed for retake examinations'],
            ['group' => 'academic', 'key' => 'require_supplementary_fee_clearance', 'value' => 'false', 'type' => 'boolean', 'description' => 'Require linked examination fee invoice to be fully paid before publishing supplementary/retake revisions'],

            // Security
            ['group' => 'security', 'key' => 'max_login_attempts', 'value' => '5', 'type' => 'integer'],
            ['group' => 'security', 'key' => 'lockout_duration_minutes', 'value' => '15', 'type' => 'integer'],
            ['group' => 'security', 'key' => 'password_min_length', 'value' => '8', 'type' => 'integer'],
            ['group' => 'security', 'key' => 'token_expiry_hours', 'value' => '24', 'type' => 'integer'],

            // Notifications & Communications
            ['group' => 'notifications', 'key' => 'mail_notifications_enabled', 'value' => 'false', 'type' => 'boolean', 'description' => 'Enable outbound email delivery for opted-in notification categories'],
            ['group' => 'notifications', 'key' => 'sms_notifications_enabled', 'value' => 'false', 'type' => 'boolean', 'description' => 'Enable outbound SMS delivery for opted-in notification categories'],
            ['group' => 'notifications', 'key' => 'sms_driver', 'value' => 'log', 'type' => 'string', 'description' => 'SMS transport adapter (log records safely without external network calls)'],
            ['group' => 'notifications', 'key' => 'sms_sender_id', 'value' => 'EMINING_AMS', 'type' => 'string', 'description' => 'Default alphanumeric sender ID for SMS communications'],
            ['group' => 'notifications', 'key' => 'notification_from_name', 'value' => 'Emining Training Institute AMS', 'type' => 'string', 'description' => 'Display sender name used for outbound notification emails'],
        ];

        foreach ($settings as $setting) {
            Setting::updateOrCreate(
                ['group' => $setting['group'], 'key' => $setting['key']],
                $setting
            );
        }
    }
}
