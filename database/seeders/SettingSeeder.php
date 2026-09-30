<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use App\Models\Setting;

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

            // Security
            ['group' => 'security', 'key' => 'max_login_attempts', 'value' => '5', 'type' => 'integer'],
            ['group' => 'security', 'key' => 'lockout_duration_minutes', 'value' => '15', 'type' => 'integer'],
            ['group' => 'security', 'key' => 'password_min_length', 'value' => '8', 'type' => 'integer'],
            ['group' => 'security', 'key' => 'token_expiry_hours', 'value' => '24', 'type' => 'integer'],
        ];

        foreach ($settings as $setting) {
            Setting::updateOrCreate(
                ['group' => $setting['group'], 'key' => $setting['key']],
                $setting
            );
        }
    }
}
