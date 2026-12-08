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

    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'bot_username' => env('TELEGRAM_BOT_USERNAME'),
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
    ],

    'participant_oauth' => [
        'telegram' => [
            'client_id' => env('PLAY_TELEGRAM_CLIENT_ID'),
            'client_secret' => env('PLAY_TELEGRAM_CLIENT_SECRET'),
            'redirect_uri' => env('PLAY_TELEGRAM_REDIRECT_URI'),
        ],
        'vk' => [
            'client_id' => env('PLAY_VK_CLIENT_ID'),
            'redirect_uri' => env('PLAY_VK_REDIRECT_URI'),
        ],
    ],

    'participant_notifications' => [
        'telegram' => [
            'bot_token' => env('PLAY_TELEGRAM_BOT_TOKEN') ?: env('TELEGRAM_BOT_TOKEN'),
            'bot_username' => env('PLAY_TELEGRAM_BOT_USERNAME') ?: env('TELEGRAM_BOT_USERNAME'),
        ],
        'vk' => [
            'group_id' => env('PLAY_VK_GROUP_ID'),
            'group_token' => env('PLAY_VK_GROUP_TOKEN'),
            'callback_secret' => env('PLAY_VK_CALLBACK_SECRET'),
            'callback_confirmation' => env('PLAY_VK_CALLBACK_CONFIRMATION'),
        ],
    ],

    // Вебхуки платформы Руда: базовый адрес для настроек партнера —
    // {APP_URL}/ruda/webhook/{RUDA_WEBHOOK_SECRET}
    'ruda' => [
        'webhook_secret' => env('RUDA_WEBHOOK_SECRET'),
        // Продукт для новых игр, название которых ещё не встречалось в CRM
        'default_product' => env('RUDA_DEFAULT_PRODUCT', 'Мозгобойня'),
        // Сколько процентов с доходов по регулярным играм отдаём Руде (выездные не облагаются)
        'royalty_percent' => env('RUDA_ROYALTY_PERCENT', 15),
    ],

];
