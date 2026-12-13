<?php

declare(strict_types=1);

namespace App\Services\Providers;

use App\Contracts\PaymentProviderInterface;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Throwable;

class MpesaDarajaProvider implements PaymentProviderInterface
{
    public function providerKey(): string
    {
        return 'mpesa';
    }

    public function displayName(): string
    {
        return 'M-Pesa Daraja';
    }

    public function mode(): string
    {
        if (! $this->isConfigured()) {
            return 'unconfigured';
        }

        $env = strtolower(trim((string) config('services.mpesa.env', 'sandbox')));

        return $env === 'production' || $env === 'live' ? 'live' : 'sandbox';
    }

    public function isConfigured(): bool
    {
        if (! (bool) config('services.mpesa.enabled', false)) {
            return false;
        }

        foreach (['consumer_key', 'consumer_secret', 'shortcode', 'passkey'] as $required) {
            if (trim((string) config("services.mpesa.{$required}", '')) === '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Expose strictly non-sensitive M-Pesa status details (never keys, secrets, passkeys, or webhook tokens).
     *
     * @return array<string, mixed>
     */
    public function safeStatus(): array
    {
        $enabled = (bool) config('services.mpesa.enabled', false);
        $configured = $this->isConfigured();
        $shortcode = trim((string) config('services.mpesa.shortcode', ''));
        $maskedShortcode = $shortcode !== ''
            ? str_repeat('*', max(0, strlen($shortcode) - 2)).substr($shortcode, -2)
            : null;

        return [
            'provider' => $this->providerKey(),
            'name' => $this->displayName(),
            'enabled' => $enabled,
            'configured' => $configured,
            'mode' => $this->mode(),
            'shortcode_masked' => $maskedShortcode,
            'currency' => (string) config('services.mpesa.default_currency', 'KES'),
            'stk_query_verification' => (bool) config('services.mpesa.verify_stk_via_query', true),
            'webhook_secret_configured' => trim((string) config('services.mpesa.webhook_secret', '')) !== '',
            'manual_fallback_available' => true,
        ];
    }

    public function baseUrl(): string
    {
        return $this->mode() === 'live'
            ? 'https://api.safaricom.co.ke'
            : 'https://sandbox.safaricom.co.ke';
    }

    public function normalizePhoneNumber(string $rawPhone): string
    {
        $digits = preg_replace('/\D+/', '', trim($rawPhone)) ?? '';
        if (strlen($digits) === 10 && str_starts_with($digits, '0')) {
            $digits = '254'.substr($digits, 1);
        } elseif (strlen($digits) === 9 && (str_starts_with($digits, '7') || str_starts_with($digits, '1'))) {
            $digits = '254'.$digits;
        }

        if (! preg_match('/^254(7|1)\d{8}$/', $digits)) {
            throw ValidationException::withMessages([
                'phone_number' => 'Enter a valid Safaricom M-Pesa mobile number (e.g. 07XXXXXXXX or 2547XXXXXXXX).',
            ]);
        }

        return $digits;
    }

    public function validateWebhookAuthenticity(Request $request): ?string
    {
        $allowedIps = (array) config('services.mpesa.allowed_ips', []);
        if (! empty($allowedIps) && ! in_array((string) $request->ip(), $allowedIps, true)) {
            return 'Webhook request source IP is not permitted.';
        }

        $configuredSecret = trim((string) config('services.mpesa.webhook_secret', ''));
        $requireSecret = (bool) config('services.mpesa.require_webhook_secret', true);

        if ($configuredSecret === '') {
            return $requireSecret ? 'M-Pesa webhook verification secret is not configured.' : null;
        }

        $providedToken = trim((string) ($request->header('X-Mpesa-Webhook-Token') ?: $request->query('token', '')));
        if ($providedToken === '' || ! hash_equals($configuredSecret, $providedToken)) {
            return 'Invalid or missing M-Pesa webhook security token.';
        }

        return null;
    }

    /**
     * Initiate Daraja Lipa na M-Pesa Online STK Push request.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function initiatePayment(array $payload): array
    {
        if (! $this->isConfigured()) {
            throw ValidationException::withMessages([
                'provider' => 'M-Pesa Daraja credentials are not configured in this environment. Manual payments remain available.',
            ]);
        }

        $phone = $this->normalizePhoneNumber((string) ($payload['phone_number'] ?? ''));
        $amountNum = (float) ($payload['amount'] ?? 0);
        if ($amountNum < 1) {
            throw ValidationException::withMessages([
                'amount' => 'M-Pesa STK Push requires a minimum payment amount of KES 1.00.',
            ]);
        }

        // Daraja STK requires whole numeric value; round only if strictly .00, else preserve decimal numeric JSON cleanly.
        $darajaAmount = fmod($amountNum, 1.0) === 0.0 ? (int) $amountNum : round($amountNum, 2);

        $shortcode = trim((string) config('services.mpesa.shortcode'));
        $passkey = trim((string) config('services.mpesa.passkey'));
        $tz = (string) config('services.mpesa.timezone', 'Africa/Nairobi');
        $timestamp = Carbon::now($tz)->format('YmdHis');
        $password = base64_encode($shortcode.$passkey.$timestamp);

        $callbackUrl = trim((string) config('services.mpesa.callback_url', ''));
        if ($callbackUrl === '') {
            $callbackUrl = rtrim((string) config('app.url', 'http://localhost'), '/').'/api/webhooks/mpesa/stk-callback';
        }
        $secret = trim((string) config('services.mpesa.webhook_secret', ''));
        if ($secret !== '' && ! str_contains($callbackUrl, 'token=')) {
            $callbackUrl .= (str_contains($callbackUrl, '?') ? '&' : '?').'token='.urlencode($secret);
        }

        $requestBody = [
            'BusinessShortCode' => $shortcode,
            'Password' => $password,
            'Timestamp' => $timestamp,
            'TransactionType' => (string) config('services.mpesa.transaction_type', 'CustomerPayBillOnline'),
            'Amount' => $darajaAmount,
            'PartyA' => $phone,
            'PartyB' => $shortcode,
            'PhoneNumber' => $phone,
            'CallBackURL' => $callbackUrl,
            'AccountReference' => substr((string) ($payload['account_reference'] ?? 'EMINING-FEE'), 0, 32),
            'TransactionDesc' => substr((string) ($payload['description'] ?? 'Emining Fee Payment'), 0, 60),
        ];

        $sanitizedRequest = $this->sanitizePayload($requestBody);
        $timeout = max(5, (int) config('services.mpesa.timeout', 20));

        try {
            $token = $this->getAccessToken($timeout);
            $response = Http::withToken($token)
                ->timeout($timeout)
                ->acceptJson()
                ->post($this->baseUrl().'/mpesa/stkpush/v1/processrequest', $requestBody);
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'provider' => 'Unable to reach M-Pesa gateway at this moment. Please verify network connectivity or record payment manually.',
            ]);
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw ValidationException::withMessages([
                'provider' => 'Received an invalid non-JSON response from M-Pesa STK gateway.',
            ]);
        }

        $responseCode = (string) ($json['ResponseCode'] ?? '');
        if (! $response->successful() || $responseCode !== '0') {
            $errMsg = trim((string) ($json['errorMessage'] ?? $json['ResponseDescription'] ?? 'M-Pesa rejected STK Push initiation.'));
            throw ValidationException::withMessages([
                'provider' => $errMsg,
            ]);
        }

        return [
            'success' => true,
            'environment' => $this->mode(),
            'merchant_request_id' => (string) ($json['MerchantRequestID'] ?? ''),
            'checkout_request_id' => (string) ($json['CheckoutRequestID'] ?? ''),
            'response_code' => $responseCode,
            'response_description' => (string) ($json['ResponseDescription'] ?? 'Request accepted for processing'),
            'customer_message' => (string) ($json['CustomerMessage'] ?? 'Check your phone to complete the M-Pesa prompt.'),
            'phone_number' => $phone,
            'sanitized_request' => $sanitizedRequest,
            'raw_response' => $this->sanitizePayload($json),
        ];
    }

    /**
     * Perform authoritative server-to-server Daraja STK Push status query (`stkpushquery`).
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function verifyTransaction(string $checkoutRequestId, array $context = []): array
    {
        if (! $this->isConfigured()) {
            return [
                'verified' => false,
                'reachable' => false,
                'status' => 'unverified',
                'result_code' => null,
                'result_desc' => 'M-Pesa Daraja credentials are not configured for server-side query verification.',
                'verification_mode' => null,
                'raw' => [],
            ];
        }

        $shortcode = trim((string) config('services.mpesa.shortcode'));
        $passkey = trim((string) config('services.mpesa.passkey'));
        $tz = (string) config('services.mpesa.timezone', 'Africa/Nairobi');
        $timestamp = Carbon::now($tz)->format('YmdHis');
        $password = base64_encode($shortcode.$passkey.$timestamp);
        $timeout = max(5, (int) config('services.mpesa.timeout', 20));

        try {
            $token = $this->getAccessToken($timeout);
            $response = Http::withToken($token)
                ->timeout($timeout)
                ->acceptJson()
                ->post($this->baseUrl().'/mpesa/stkpushquery/v1/query', [
                    'BusinessShortCode' => $shortcode,
                    'Password' => $password,
                    'Timestamp' => $timestamp,
                    'CheckoutRequestID' => $checkoutRequestId,
                ]);
        } catch (Throwable) {
            return [
                'verified' => false,
                'reachable' => false,
                'status' => 'pending_verification',
                'result_code' => null,
                'result_desc' => 'M-Pesa query endpoint unreachable; transaction retained for verification.',
                'verification_mode' => null,
                'raw' => [],
            ];
        }

        $json = $response->json();
        if (! is_array($json)) {
            return [
                'verified' => false,
                'reachable' => false,
                'status' => 'pending_verification',
                'result_code' => null,
                'result_desc' => 'Invalid response received from M-Pesa status query endpoint.',
                'verification_mode' => null,
                'raw' => [],
            ];
        }

        $resultCode = isset($json['ResultCode']) ? (string) $json['ResultCode'] : null;
        $resultDesc = trim((string) ($json['ResultDesc'] ?? $json['ResponseDescription'] ?? $json['errorMessage'] ?? ''));

        if ($resultCode === '0') {
            return [
                'verified' => true,
                'reachable' => true,
                'status' => 'completed',
                'result_code' => $resultCode,
                'result_desc' => $resultDesc ?: 'The service request is processed successfully.',
                'mpesa_receipt_number' => $json['MpesaReceiptNumber'] ?? ($context['mpesa_receipt_number'] ?? null),
                'amount' => $json['Amount'] ?? ($context['amount'] ?? null),
                'verification_mode' => $this->mode().'_query',
                'raw' => $this->sanitizePayload($json),
            ];
        }

        $mappedStatus = match ($resultCode) {
            '1032' => 'cancelled',
            '1037' => 'timeout',
            null, '' => 'pending_verification',
            default => 'failed',
        };

        return [
            'verified' => false,
            'reachable' => true,
            'status' => $mappedStatus,
            'result_code' => $resultCode,
            'result_desc' => $resultDesc ?: 'Transaction not confirmed.',
            'verification_mode' => $this->mode().'_query',
            'raw' => $this->sanitizePayload($json),
        ];
    }

    public function parseDarajaTimestamp(string|int|null $rawTime): Carbon
    {
        $tz = (string) config('services.mpesa.timezone', 'Africa/Nairobi');
        $str = trim((string) $rawTime);
        if (preg_match('/^\d{14}$/', $str)) {
            try {
                return Carbon::createFromFormat('YmdHis', $str, $tz)->setTimezone(config('app.timezone', 'UTC'));
            } catch (Throwable) {
                // Fall back to Carbon::parse
            }
        }

        return $str !== '' ? Carbon::parse($str)->setTimezone(config('app.timezone', 'UTC')) : now();
    }

    /**
     * Strip credentials, secrets, tokens, and tokenized query strings before saving audit/log JSON.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function sanitizePayload(array $data): array
    {
        $secretKeys = ['password', 'passkey', 'consumer_key', 'consumer_secret', 'access_token', 'token', 'secret', 'authorization'];
        $clean = [];
        foreach ($data as $key => $val) {
            $lk = strtolower((string) $key);
            if (in_array($lk, $secretKeys, true)) {
                $clean[$key] = '[REDACTED]';
            } elseif ($lk === 'callbackurl' && is_string($val)) {
                $clean[$key] = preg_replace('/([?&]token=)[^&]+/i', '$1[REDACTED]', $val) ?? $val;
            } elseif (is_array($val)) {
                $clean[$key] = $this->sanitizePayload($val);
            } else {
                $clean[$key] = $val;
            }
        }

        return $clean;
    }

    private function getAccessToken(int $timeout): string
    {
        $key = trim((string) config('services.mpesa.consumer_key'));
        $secret = trim((string) config('services.mpesa.consumer_secret'));

        $response = Http::withBasicAuth($key, $secret)
            ->timeout($timeout)
            ->acceptJson()
            ->get($this->baseUrl().'/oauth/v1/generate', ['grant_type' => 'client_credentials']);

        $json = $response->json();
        $token = is_array($json) ? trim((string) ($json['access_token'] ?? '')) : '';
        if (! $response->successful() || $token === '') {
            throw ValidationException::withMessages([
                'provider' => 'Failed to authenticate with M-Pesa OAuth service. Check sandbox/live configuration.',
            ]);
        }

        return $token;
    }
}
