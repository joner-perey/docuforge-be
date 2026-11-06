<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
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

    'github' => [
        'api_url' => env('GITHUB_API_URL', 'https://api.github.com'),
        'token' => env('GITHUB_TOKEN'),
        'timeout' => (int) env('GITHUB_TIMEOUT', 15),
        'max_extracted_files' => (int) env('GITHUB_MAX_EXTRACTED_FILES', 28),
        'max_file_size_bytes' => (int) env('GITHUB_MAX_FILE_SIZE_BYTES', 100000),
        'max_file_chars' => (int) env('GITHUB_MAX_FILE_CHARS', 12000),
        'max_total_extracted_chars' => (int) env('GITHUB_MAX_TOTAL_EXTRACTED_CHARS', 180000),
        'concurrency' => (int) env('GITHUB_EXTRACTION_CONCURRENCY', 6),
    ],

    'openrouter' => [
        'api_url' => env('OPENROUTER_API_URL', 'https://openrouter.ai/api/v1'),
        'api_key' => env('OPENROUTER_API_KEY'),
        'model' => env('OPENROUTER_MODEL', 'google/gemini-2.0-flash-001'),
        'timeout' => (int) env('OPENROUTER_TIMEOUT', 60),
    ],

];
