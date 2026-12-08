<?php

return [
    'timezone' => env('GAMES_TIMEZONE', 'Asia/Irkutsk'),
    'registration_enabled' => env('GAMES_REGISTRATION_ENABLED', true),
    'delivery_enabled' => env('GAMES_DELIVERY_ENABLED', true),
    'feedback_starts_at' => env('GAMES_FEEDBACK_STARTS_AT'),
    'organizer_contact_url' => env('PLAY_ORGANIZER_CONTACT_URL'),
    'privacy_url' => env('PLAY_PRIVACY_URL'),
];
