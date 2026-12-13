<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'mpesa' => [
        'enabled' => (bool) env('MPESA_ENABLED', false),
        'env' => env('MPESA_ENV', 'sandbox'),
        'consumer_key' => env('MPESA_CONSUMER_KEY'),
        'consumer_secret' => env('MPESA_CONSUMER_SECRET'),
        'shortcode' => env('MPESA_SHORTCODE'),
        'passkey' => env('MPESA_PASSKEY'),
        'transaction_type' => env('MPESA_TRANSACTION_TYPE', 'CustomerPayBillOnline'),
        'callback_url' => env('MPESA_CALLBACK_URL'),
        'c2b_validation_url' => env('MPESA_C2B_VALIDATION_URL'),
        'c2b_confirmation_url' => env('MPESA_C2B_CONFIRMATION_URL'),
        'webhook_secret' => env('MPESA_WEBHOOK_SECRET'),
        'require_webhook_secret' => (bool) env('MPESA_REQUIRE_WEBHOOK_SECRET', true),
        'allowed_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('MPESA_ALLOWED_IPS', ''))))),
        'verify_stk_via_query' => (bool) env('MPESA_VERIFY_STK_VIA_QUERY', true),
        'verify_c2b_via_query' => (bool) env('MPESA_VERIFY_C2B_VIA_QUERY', false),
        'allow_simulation' => (bool) env('MPESA_ALLOW_SIMULATION', false),
        'timeout' => (int) env('MPESA_TIMEOUT', 20),
        'timezone' => env('MPESA_TIMEZONE', 'Africa/Nairobi'),
        'default_currency' => env('MPESA_CURRENCY', 'KES'),
    ],

    'bank_import' => [
        'enabled' => (bool) env('BANK_IMPORT_ENABLED', true),
        'max_file_kb' => (int) env('BANK_IMPORT_MAX_KB', 5120),
        'supported_banks' => [
            'KCB Bank Kenya',
            'Equity Bank Kenya',
            'Co-operative Bank of Kenya',
            'NCBA Bank',
            'ABSA Bank Kenya',
            'Standard Chartered Kenya',
            'Family Bank',
            'Other Approved Bank Statement CSV',
        ],
    ],

];
