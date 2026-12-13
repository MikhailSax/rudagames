<?php

return [
    'ffmpeg' => env('OUTREACH_FFMPEG', is_file(storage_path('app/private/outreach-tools/ffmpeg.exe')) ? storage_path('app/private/outreach-tools/ffmpeg.exe') : 'ffmpeg'),
    'ffprobe' => env('OUTREACH_FFPROBE', is_file(storage_path('app/private/outreach-tools/ffprobe.exe')) ? storage_path('app/private/outreach-tools/ffprobe.exe') : 'ffprobe'),
    'tests' => json_decode(env('OUTREACH_TEST_CHATS', '{}'), true) ?: [],
    'enabled' => env('OUTREACH_ENABLED', true),
];
