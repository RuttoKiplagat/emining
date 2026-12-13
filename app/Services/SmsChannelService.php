<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Log;

class SmsChannelService
{
    /**
     * Pluggable SMS delivery adapter with safe unconfigured defaults (log mode by default).
     *
     * @return array{ok: bool, provider: string, error: ?string}
     */
    public function send(string $phoneNumber, string $message): array
    {
        $cleanPhone = trim($phoneNumber);
        if ($cleanPhone === '') {
            return [
                'ok' => false,
                'provider' => 'unconfigured',
                'error' => 'Recipient has no valid phone number on file.',
            ];
        }

        $driver = 'log';
        $senderId = 'EMINING_AMS';

        try {
            $settings = Setting::query()
                ->whereIn('key', ['sms_driver', 'sms_sender_id'])
                ->pluck('value', 'key');
            $driver = strtolower(trim((string) ($settings['sms_driver'] ?? 'log'))) ?: 'log';
            $senderId = trim((string) ($settings['sms_sender_id'] ?? 'EMINING_AMS')) ?: 'EMINING_AMS';
        } catch (\Throwable) {
        }

        if ($driver === 'log') {
            Log::info('AMS SMS notification (log driver)', [
                'sender_id' => $senderId,
                'recipient' => $cleanPhone,
                'message_length' => mb_strlen($message),
                'preview' => mb_substr($message, 0, 160),
            ]);

            return [
                'ok' => true,
                'provider' => 'log',
                'error' => null,
            ];
        }

        return [
            'ok' => false,
            'provider' => $driver,
            'error' => sprintf('External SMS provider "%s" is not configured with live credentials. Switch sms_driver to "log" or configure gateway credentials.', $driver),
        ];
    }
}
