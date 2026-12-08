<?php

namespace App\Http\Controllers;

use App\Models\ClientMessage;
use App\Services\RegistrationNotifications\Messenger;
use Illuminate\Support\Facades\Storage;

class ClientPhotoController
{
    public function __invoke(ClientMessage $message, int $index, Messenger $messenger)
    {
        $photo = $message->photos[$index] ?? null;
        abort_if($photo === null, 404);
        $headers = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];

        if ($photo['type'] === 'local') {
            abort_unless(Storage::disk('local')->exists($photo['path']), 404);

            return Storage::disk('local')->response($photo['path'], null, $headers);
        }

        if ($photo['type'] === 'vk') {
            abort_unless(preg_match('#^https://[a-z0-9.-]+\.(vk\.com|userapi\.com|vkuserphoto\.ru|vk-cdn\.net)/#i', $photo['url']), 404);

            return redirect()->away($photo['url'], 302, $headers + ['Referrer-Policy' => 'no-referrer']);
        }

        $bytes = $messenger->telegramPhoto($photo['file']);
        $mime = $bytes !== null ? (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) : null;
        abort_unless(in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true), 404);

        return response($bytes, 200, $headers + ['Content-Type' => $mime]);
    }
}
