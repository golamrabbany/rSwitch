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

    'stripe' => [
        'key' => env('STRIPE_KEY'),
        'secret' => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
    ],

    'ami' => [
        'host' => env('AMI_HOST', '127.0.0.1'),
        'port' => (int) env('AMI_PORT', 5038),
        'username' => env('AMI_USER', 'rswitch'),
        'secret' => env('AMI_SECRET', ''),
    ],

    'python_api' => [
        'url' => env('PYTHON_API_URL', 'http://127.0.0.1:8001'),
    ],

    'listen' => [
        'token_secret' => env('LISTEN_TOKEN_SECRET', ''),
    ],

    // Voice broadcast files (8 kHz WAV): written here, played by FreeSWITCH.
    'voice' => [
        'path' => env('BROADCAST_VOICE_PATH', '/var/spool/rswitch/voicebroadcast'),
    ],

];
