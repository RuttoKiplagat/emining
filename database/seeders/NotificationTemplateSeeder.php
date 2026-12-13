<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\NotificationTemplate;
use Illuminate\Database\Seeder;

class NotificationTemplateSeeder extends Seeder
{
    public function run(): void
    {
        $templates = [
            [
                'code' => 'results_published',
                'name' => 'Examination Results Published',
                'category' => 'academic',
                'severity' => 'success',
                'title_template' => 'Examination Results Published — {{semester_name}}',
                'body_template' => 'Official examination results for {{unit_codes}} ({{semester_name}}) have been published to your student portal.',
                'email_subject_template' => 'Emining AMS: Results Published for {{semester_name}}',
                'email_body_template' => "Dear {{recipient_name}},\n\nYour official examination results for {{unit_codes}} ({{semester_name}}) are now available in the Academic Records portal.",
                'sms_template' => 'Emining AMS: Official results for {{unit_codes}} ({{semester_name}}) are now published.',
                'default_channels' => ['database', 'mail'],
                'allowed_variables' => ['recipient_name', 'unit_codes', 'semester_name'],
                'is_active' => true,
                'is_system' => true,
            ],
            [
                'code' => 'timetable_published',
                'name' => 'Timetable Published',
                'category' => 'academic',
                'severity' => 'info',
                'title_template' => 'Timetable Published — {{term_name}}',
                'body_template' => 'Your updated teaching/class timetable for {{term_name}} has been published by the Academic Office.',
                'email_subject_template' => 'Emining AMS: Timetable Published ({{term_name}})',
                'email_body_template' => "Dear {{recipient_name}},\n\nThe official timetable for {{term_name}} has been published. Please check your timetable schedule in the portal.",
                'sms_template' => 'Emining AMS: Your timetable for {{term_name}} has been published.',
                'default_channels' => ['database'],
                'allowed_variables' => ['recipient_name', 'term_name'],
                'is_active' => true,
                'is_system' => true,
            ],
            [
                'code' => 'attendance_warning',
                'name' => 'Low Attendance Warning',
                'category' => 'attendance',
                'severity' => 'warning',
                'title_template' => 'Attendance Warning: {{unit_code}}',
                'body_template' => 'Your attendance in {{unit_code}} ({{unit_name}}) is currently {{attendance_rate}}%, which is below the institutional minimum of {{min_threshold}}%.',
                'email_subject_template' => 'Emining AMS: Attendance Warning for {{unit_code}}',
                'email_body_template' => "Dear {{recipient_name}},\n\nYour current attendance rate in {{unit_code}} ({{unit_name}}) is {{attendance_rate}}%, below the required {{min_threshold}}%. Please contact your lecturer or department office.",
                'sms_template' => 'Emining AMS Warning: Attendance in {{unit_code}} is {{attendance_rate}}% (min {{min_threshold}}%).',
                'default_channels' => ['database', 'mail', 'sms'],
                'allowed_variables' => ['recipient_name', 'unit_code', 'unit_name', 'attendance_rate', 'min_threshold'],
                'is_active' => true,
                'is_system' => true,
            ],
            [
                'code' => 'fee_invoice_issued',
                'name' => 'Fee Invoice Issued',
                'category' => 'finance',
                'severity' => 'info',
                'title_template' => 'New Fee Invoice {{invoice_number}}',
                'body_template' => 'An invoice ({{invoice_number}}) for {{currency}} {{amount}} has been issued to your student account.',
                'email_subject_template' => 'Emining AMS: Fee Invoice {{invoice_number}} Issued',
                'email_body_template' => "Dear {{recipient_name}},\n\nInvoice {{invoice_number}} for {{currency}} {{amount}} has been posted to your student account. Due date: {{due_date}}.",
                'sms_template' => 'Emining AMS: Invoice {{invoice_number}} for {{currency}} {{amount}} issued (due {{due_date}}).',
                'default_channels' => ['database', 'mail'],
                'allowed_variables' => ['recipient_name', 'invoice_number', 'currency', 'amount', 'due_date'],
                'is_active' => true,
                'is_system' => true,
            ],
            [
                'code' => 'payment_confirmed',
                'name' => 'Fee Payment Confirmed',
                'category' => 'finance',
                'severity' => 'success',
                'title_template' => 'Payment Confirmed — Receipt {{receipt_number}}',
                'body_template' => 'Your payment of {{currency}} {{amount}} has been confirmed. Receipt {{receipt_number}} is ready.',
                'email_subject_template' => 'Emining AMS: Payment Receipt {{receipt_number}}',
                'email_body_template' => "Dear {{recipient_name}},\n\nWe have confirmed receipt of {{currency}} {{amount}} (Receipt {{receipt_number}}). Thank you.",
                'sms_template' => 'Emining AMS: Payment of {{currency}} {{amount}} confirmed. Receipt {{receipt_number}}.',
                'default_channels' => ['database', 'mail'],
                'allowed_variables' => ['recipient_name', 'currency', 'amount', 'receipt_number'],
                'is_active' => true,
                'is_system' => true,
            ],
            [
                'code' => 'general_announcement',
                'name' => 'Institutional Announcement',
                'category' => 'system',
                'severity' => 'info',
                'title_template' => '{{title}}',
                'body_template' => '{{body}}',
                'email_subject_template' => 'Emining Training Institute: {{title}}',
                'email_body_template' => "Dear {{recipient_name}},\n\n{{body}}",
                'sms_template' => 'Emining Notice: {{title}} - {{body}}',
                'default_channels' => ['database'],
                'allowed_variables' => ['recipient_name', 'title', 'body'],
                'is_active' => true,
                'is_system' => true,
            ],
            [
                'code' => 'security_password_changed',
                'name' => 'Security Alert: Password Changed',
                'category' => 'security',
                'severity' => 'warning',
                'title_template' => 'Account Password Updated',
                'body_template' => 'Your account password was changed on {{changed_at}}. If you did not authorize this change, contact IT support immediately.',
                'email_subject_template' => 'Emining AMS Security Alert: Password Changed',
                'email_body_template' => "Dear {{recipient_name}},\n\nYour account password was updated on {{changed_at}}. If this was not you, contact the system administrator immediately.",
                'sms_template' => 'Emining Security Alert: Your AMS password was changed on {{changed_at}}.',
                'default_channels' => ['database', 'mail'],
                'allowed_variables' => ['recipient_name', 'changed_at'],
                'is_active' => true,
                'is_system' => true,
            ],
        ];

        foreach ($templates as $tpl) {
            NotificationTemplate::updateOrCreate(
                ['code' => $tpl['code']],
                $tpl
            );
        }
    }
}
