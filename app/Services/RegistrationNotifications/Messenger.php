<?php

namespace App\Services\RegistrationNotifications;

use App\Models\ClientMessage;
use App\Models\Participant;
use App\Models\RegistrationDelivery;
use App\Services\ParticipantAuth\Provider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class Messenger
{
    /** @return array{status: string, reason: string|null, delay: int} */
    public function send(Participant $participant, RegistrationDelivery|ClientMessage $delivery, string $message, ?string $photo = null): array
    {
        return match ($participant->provider) {
            Provider::Telegram => $this->telegram((string) $participant->messenger_id, $message, $photo),
            Provider::VK => $this->vk((string) $participant->messenger_id, $delivery->event_key, $message, $photo),
        };
    }

    public function campaign(Participant $participant, string $key, array $block): array
    {
        $recipient = (string) $participant->messenger_id;

        return match ($participant->provider) {
            Provider::Telegram => $this->telegram($recipient, $block['text'], $block['file'], $block),
            Provider::VK => $this->vk($recipient, $key, $block['text'], $block['file'], $block),
        };
    }

    public function configured(Provider $provider): bool
    {
        return match ($provider) {
            Provider::Telegram => $this->telegramToken() !== null,
            Provider::VK => (string) config('services.participant_notifications.vk.group_token') !== ''
                && preg_match('/^[1-9][0-9]*$/D', (string) config('services.participant_notifications.vk.group_id')) === 1,
        };
    }

    private function telegramToken(): ?string
    {
        $token = (string) config('services.participant_notifications.telegram.bot_token');

        return preg_match('/^([1-9][0-9]*):[A-Za-z0-9_-]+$/D', $token, $parts) && $parts[1] === Provider::Telegram->clientId()
            ? $token : null;
    }

    public function telegramPhoto(string $file): ?string
    {
        $token = $this->telegramToken();
        if ($token === null) {
            return null;
        }

        try {
            $info = $this->http()->get("https://api.telegram.org/bot{$token}/getFile", ['file_id' => $file]);
            $path = $info->json('result.file_path');
            if (! $info->ok() || ! is_string($path) || ! preg_match('#^photos/[A-Za-z0-9_-]+\.(jpg|jpeg|png|webp)$#D', $path)) {
                return null;
            }

            $photo = $this->http()->get("https://api.telegram.org/file/bot{$token}/{$path}");

            return $photo->ok() ? $photo->body() : null;
        } catch (ConnectionException) {
            return null;
        }
    }

    /** @return array{status: string, reason: string|null, delay: int} */
    private function telegram(string $recipient, string $message, ?string $photo, array $block = []): array
    {
        $token = $this->telegramToken();
        if ($token === null) {
            return $this->result('pending', 'telegram_configuration', 900);
        }

        try {
            $extra = [];
            if (! empty($block['buttons'])) {
                $extra['reply_markup'] = ['inline_keyboard' => $block['buttons']];
            }
            if (! empty($block['entities'])) {
                $extra[$photo ? 'caption_entities' : 'entities'] = $block['entities'];
            }
            if ($photo !== null) {
                $bytes = Storage::disk('local')->get($photo);
                if ($bytes === null) {
                    return $this->result('failed', 'photo_missing');
                }
                $field = ($block['type'] ?? '') === 'video' ? 'video' : 'photo';
                $method = $field === 'video' ? 'sendVideo' : 'sendPhoto';
                $response = $this->http()->timeout(30)->attach($field, $bytes, basename($photo))
                    ->post("https://api.telegram.org/bot{$token}/{$method}", ['chat_id' => $recipient, 'caption' => $message] + array_map('json_encode', $extra));
            } else {
                $response = $this->http()->post("https://api.telegram.org/bot{$token}/sendMessage", [
                    'chat_id' => $recipient,
                    'text' => $message,
                    'link_preview_options' => ['is_disabled' => true],
                ] + $extra);
            }
        } catch (ConnectionException) {
            // Telegram does not accept a per-message idempotency key.
            return $this->result('unknown', 'telegram_connection');
        }

        if ($response->ok() && $response->json('ok') === true && is_int($response->json('result.message_id'))) {
            return $this->result('sent') + ['external' => $response->json('result.message_id')];
        }

        $code = $response->json('error_code', $response->status());
        if ($code === 429) {
            return $this->result('pending', 'telegram_rate_limit', max(60, (int) $response->json('parameters.retry_after', 60)));
        }

        if ($code === 403 || ($code === 400 && str_contains(strtolower((string) $response->json('description')), 'chat not found'))) {
            return $this->result('blocked', 'telegram_permission');
        }

        if ($code === 401 || $code === 404) {
            return $this->result('pending', 'telegram_configuration', 900);
        }

        return $response->serverError() || $response->successful()
            ? $this->result('unknown', 'telegram_unknown_response')
            : $this->result('failed', 'telegram_rejected');
    }

    /** @return array{status: string, reason: string|null, delay: int} */
    private function vk(string $recipient, string $key, string $message, ?string $photo, array $block = []): array
    {
        $token = (string) config('services.participant_notifications.vk.group_token');
        $group = (string) config('services.participant_notifications.vk.group_id');
        if (! $this->configured(Provider::VK)) {
            return $this->result('pending', 'vk_configuration', 900);
        }

        $credentials = ['access_token' => $token, 'v' => '5.199'];
        try {
            $permission = $this->vkPermissionResponse($recipient, $group, $credentials);
            $allowed = $permission->json('response.is_allowed');
            if (! $permission->ok() || $permission->json('error') !== null || ! in_array($allowed, [0, 1, false, true], true)) {
                return $this->vkFailure($permission->json('error.error_code', $permission->status()));
            }

            if (! $allowed) {
                return $this->result('blocked', 'vk_permission');
            }

            $attachment = [];
            if (! empty($block['vkVideo'])) {
                $attachment['attachment'] = $block['vkVideo'];
            }
            if (! empty($block['buttons'])) {
                $rows = array_map(fn ($row) => array_map(fn ($button) => ['action' => ['type' => 'open_link', 'label' => $button['text'], 'link' => $button['url']]], $row), $block['buttons']);
                $attachment['keyboard'] = json_encode(['inline' => true, 'buttons' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            if ($photo !== null) {
                $uploaded = $this->vkPhoto($recipient, $photo, $credentials);
                if ($uploaded === null) {
                    return $this->result('failed', 'vk_photo_upload');
                }
                $attachment['attachment'] = $uploaded;
            }

            $scope = (string) config('app.key');
            $randomId = 1 + (int) (hexdec(substr(hash('sha256', $scope.'|'.$key), 0, 8)) % 2147483647);
            $response = $this->http()->asForm()->post('https://api.vk.com/method/messages.send', $credentials + $attachment + [
                'peer_id' => $recipient,
                'random_id' => $randomId,
                'message' => $message,
                'dont_parse_links' => 1,
            ]);
        } catch (ConnectionException) {
            return $this->result('pending', 'vk_connection', 60);
        }

        $id = $response->json('response');
        if ($response->ok() && $response->json('error') === null && is_int($id) && $id > 0) {
            return $this->result('sent') + ['external' => $id];
        }

        return $this->vkFailure($response->json('error.error_code', $response->status()));
    }

    public function vkPermission(string $recipient): ?bool
    {
        if (! $this->configured(Provider::VK) || ! preg_match('/^[1-9][0-9]{0,31}$/D', $recipient)) {
            return null;
        }

        try {
            $response = $this->vkPermissionResponse($recipient, (string) config('services.participant_notifications.vk.group_id'), [
                'access_token' => (string) config('services.participant_notifications.vk.group_token'),
                'v' => '5.199',
            ]);

            $allowed = $response->json('response.is_allowed');

            return $response->ok() && $response->json('error') === null && in_array($allowed, [0, 1, false, true], true)
                ? (bool) $allowed : null;
        } catch (ConnectionException) {
            return null;
        }
    }

    private function vkPermissionResponse(string $recipient, string $group, array $credentials): Response
    {
        return $this->http()->asForm()->post('https://api.vk.com/method/messages.isMessagesFromGroupAllowed', $credentials + [
            'group_id' => $group,
            'user_id' => $recipient,
        ]);
    }

    private function vkPhoto(string $recipient, string $photo, array $credentials): ?string
    {
        $bytes = Storage::disk('local')->get($photo);
        if ($bytes === null) {
            return null;
        }

        $server = $this->http()->asForm()->post('https://api.vk.com/method/photos.getMessagesUploadServer',
            $credentials + ['peer_id' => $recipient]);
        $url = $server->json('response.upload_url');
        if (! $server->ok() || ! is_string($url) || ! preg_match('#^https://[a-z0-9.-]+\.(vk\.com|userapi\.com|vkuserphoto\.ru)/#i', $url)) {
            return null;
        }

        $upload = $this->http()->attach('photo', $bytes, basename($photo))->post($url);
        $parts = $upload->json();
        if (! $upload->ok() || ! is_array($parts) || ! isset($parts['server'], $parts['photo'], $parts['hash'])) {
            return null;
        }

        $saved = $this->http()->asForm()->post('https://api.vk.com/method/photos.saveMessagesPhoto',
            $credentials + ['server' => $parts['server'], 'photo' => $parts['photo'], 'hash' => $parts['hash']]);
        $owner = $saved->json('response.0.owner_id');
        $id = $saved->json('response.0.id');

        return $saved->ok() && is_int($owner) && is_int($id) ? "photo{$owner}_{$id}" : null;
    }

    /** @return array{status: string, reason: string|null, delay: int} */
    private function vkFailure(mixed $code): array
    {
        return match (true) {
            in_array($code, [900, 901, 902, 917], true) => $this->result('blocked', 'vk_permission'),
            in_array($code, [5, 15, 27, 28, 401, 403], true) => $this->result('pending', 'vk_configuration', 900),
            in_array($code, [1, 6, 9, 10, 29, 200, 429], true) || (is_int($code) && $code >= 500 && $code <= 599) => $this->result('pending', 'vk_unavailable', 60),
            default => $this->result('failed', 'vk_rejected'),
        };
    }

    /** @return array{status: string, reason: string|null, delay: int} */
    private function result(string $status, ?string $reason = null, int $delay = 0): array
    {
        return compact('status', 'reason', 'delay');
    }

    private function http(): PendingRequest
    {
        $request = Http::acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(7);
        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA') && ! ini_get('curl.cainfo')) {
            $request->withOptions(['curl' => [CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA]]);
        }

        return $request;
    }
}
