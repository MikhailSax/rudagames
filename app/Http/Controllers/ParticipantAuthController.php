<?php

namespace App\Http\Controllers;

use App\Models\Game;
use App\Models\Participant;
use App\Services\ClientCommunications\ClientInbox;
use App\Services\ParticipantAuth\OAuthClient;
use App\Services\ParticipantAuth\Provider;
use App\Services\RegistrationNotifications\Messenger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\View\View;

class ParticipantAuthController
{
    private const ATTEMPT = 'participant.oauth';

    public function show(): RedirectResponse|View
    {
        return Auth::guard('participant')->check() ? redirect()->route('play.account') : view('public-games.login');
    }

    public function redirect(Provider $provider, Request $request, OAuthClient $client): RedirectResponse
    {
        $requestedGame = $request->query('game');
        $game = null;
        if (is_string($requestedGame) && ctype_digit($requestedGame)) {
            $game = Game::findOrFail($requestedGame);
            if (! $game->isOpenForRegistration()) {
                return redirect()->route('games.show', $game);
            }
        }

        if (! $provider->isConfigured()) {
            return $this->returnTo($game?->id)->with('play_auth_error', 'Этот способ входа пока недоступен.');
        }

        $state = Str::random(48);
        $verifier = Str::random(64);
        $nonce = Str::random(48);
        $request->session()->put(self::ATTEMPT, [
            'provider' => $provider->value,
            'game_id' => $game?->id,
            'feedback_id' => $game === null ? $request->session()->get('play.feedback_return') : null,
            'state' => $state,
            'verifier' => $verifier,
            'nonce' => $nonce,
            'expires_at' => now()->addMinutes(10)->getTimestamp(),
        ]);

        return redirect()->away($client->authorizationUrl($provider, $state, $verifier, $nonce))
            ->withHeaders(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    public function callback(Provider $provider, Request $request, OAuthClient $client, ClientInbox $inbox, Messenger $messenger): RedirectResponse
    {
        $attempt = $request->session()->get(self::ATTEMPT);
        $parameters = $this->callbackParameters($provider, $request);
        $state = $parameters['state'] ?? null;
        $code = $parameters['code'] ?? null;
        $deviceId = $parameters['device_id'] ?? null;

        if (! is_array($attempt) || $attempt['provider'] !== $provider->value
            || ! is_string($state) || ! hash_equals($attempt['state'], $state)) {
            return $this->returnTo($attempt['game_id'] ?? null)
                ->with('play_auth_error', 'Не удалось проверить вход. Начните вход заново.');
        }

        $request->session()->forget(self::ATTEMPT);
        $target = $this->returnTo($attempt['game_id']);

        if ($attempt['expires_at'] <= now()->getTimestamp() || ! $provider->isConfigured()) {
            return $target->with('play_auth_error', 'Время для входа истекло. Попробуйте ещё раз.');
        }

        if (array_key_exists('error', $parameters) || ! is_string($code) || $code === '' || strlen($code) > 4096) {
            return $target->with('play_auth_error', 'Вход не завершён. Вы можете попробовать ещё раз.');
        }

        $identity = $client->identity($provider, $code, $state, $attempt['verifier'], $attempt['nonce'],
            is_string($deviceId) && $deviceId !== '' && strlen($deviceId) <= 512 ? $deviceId : null);

        if ($identity === null) {
            return $target->with('play_auth_error', 'Сервис входа не подтвердил аккаунт. Попробуйте ещё раз.');
        }

        $participant = $inbox->login($provider, $identity);
        $checkedAt = now()->timestamp;
        if ($provider === Provider::VK && in_array($participant->notification_status, [Participant::UNCONFIRMED, Participant::AWAITING_CHANNEL], true)
            && $messenger->vkHasPermission($participant->messenger_id ?? $participant->provider_subject)) {
            $inbox->setPermission($provider, $participant->messenger_id ?? $participant->provider_subject, true, $checkedAt);
            $participant->refresh();
        }

        Auth::guard('participant')->login($participant);

        $request->session()->forget('play.feedback_return');
        $feedback = $attempt['feedback_id'] ?? null;
        if (is_int($feedback)) {
            return redirect()->route('play.feedback.show', $feedback);
        }

        return $this->returnTo($attempt['game_id'], 'play.account');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('participant')->logout();
        $request->session()->forget([self::ATTEMPT, 'play.feedback_return', 'play.feedback_draft']);
        $request->session()->regenerate(true);

        return redirect()->route('home');
    }

    /** @return array<string, mixed> */
    private function callbackParameters(Provider $provider, Request $request): array
    {
        $query = $request->query();
        if ($provider !== Provider::VK || ! array_key_exists('payload', $query)) {
            return $query;
        }

        $payload = $query['payload'];
        if (! is_string($payload) || strlen($payload) > 8192) {
            return [];
        }

        // VK ID can wrap the authorization response in a JSON query parameter.
        // Use either that response or the flat query, without mixing their fields.
        $response = json_decode($payload, true, 4);

        return is_array($response) && ($response['type'] ?? null) === 'code_v2' ? $response : [];
    }

    private function returnTo(?int $gameId, string $fallback = 'play.login'): RedirectResponse
    {
        $response = $gameId !== null && Game::whereKey($gameId)->exists()
            ? redirect()->route('games.show', $gameId)
            : redirect()->route($fallback);

        return $response->withHeaders(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }
}
