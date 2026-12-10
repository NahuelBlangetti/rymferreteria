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

    'openai' => [
        'key' => env('OPENAI_API_KEY'),
        'model' => env('OPENAI_MODEL', 'gpt-4.1-mini'),
    ],

    'discord' => [
        'webhook_url' => env('DISCORD_WEBHOOK_URL'),
    ],

    'import' => [
        'stale_after_minutes' => (int) env('IMPORT_STALE_AFTER_MINUTES', 15),
    ],

    /*
    | Impresión remota: el print-agent corre en otra PC (la que tiene la
    | impresora por USB) y le pide trabajos a Laravel por HTTP (modo pull).
    | Laravel solo conoce destinos lógicos; el print-agent decide en qué
    | impresora de Windows imprime cada destino.
    */
    'print_agent' => [
        'remote_enabled' => (bool) env('PRINT_AGENT_REMOTE_ENABLED', false),
        'token' => env('PRINT_AGENT_TOKEN'),

        'labels' => [
            'destination' => env('PRINT_AGENT_LABEL_DESTINATION', 'product_labels'),
            'width_mm' => (float) env('PRINT_AGENT_LABEL_WIDTH_MM', 50),
            'height_mm' => (float) env('PRINT_AGENT_LABEL_HEIGHT_MM', 30),
            'dpi' => (int) env('PRINT_AGENT_LABEL_DPI', 203),
            'default_copies' => (int) env('PRINT_AGENT_LABEL_DEFAULT_COPIES', 1),
            'max_copies' => (int) env('PRINT_AGENT_LABEL_MAX_COPIES', 100),
        ],
    ],

];
