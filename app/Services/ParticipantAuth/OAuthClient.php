<?php

namespace App\Services\ParticipantAuth;

use DomainException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use UnexpectedValueException;

class OAuthClient
{
    private const TELEGRAM = 'https://oauth.telegram.org';

    private const VK = 'https://id.vk.ru';

    public function authorizationUrl(Provider $provider, string $state, string $verifier, string $nonce): string
    {
        $url = $provider === Provider::Telegram ? self::TELEGRAM.'/auth' : self::VK.'/authorize';
        $params = [
            'response_type' => 'code',
            'client_id' => $provider->clientId(),
            'redirect_uri' => $provider->redirectUri(),
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ];

        if ($provider === Provider::Telegram) {
            $params['scope'] = 'openid profile telegram:bot_access';
            $params['nonce'] = $nonce;
        }

        return $url.'?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array{provider_subject: string, name: string|null, messenger_id: string|null}|null */
    public function identity(Provider $provider, string $code, string $state, string $verifier, string $nonce, ?string $deviceId): ?array
    {
        $form = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => $provider->clientId(),
            'redirect_uri' => $provider->redirectUri(),
            'code_verifier' => $verifier,
        ];

        try {
            return match ($provider) {
                Provider::Telegram => $this->telegramIdentity($provider, $form, $nonce),
                Provider::VK => $deviceId === null ? null : $this->vkIdentity($provider, $form + ['device_id' => $deviceId, 'state' => $state]),
            };
        } catch (ConnectionException|DomainException|InvalidArgumentException|UnexpectedValueException) {
            return null;
        }
    }

    /**
     * @param  array<string, string>  $form
     * @return array{provider_subject: string, name: string|null, messenger_id: string|null}|null
     */
    private function telegramIdentity(Provider $provider, array $form, string $nonce): ?array
    {
        $token = $this->http()->asForm()->withBasicAuth($provider->clientId(), $provider->clientSecret())
            ->post(self::TELEGRAM.'/token', $form);
        $idToken = $token->json('id_token');

        if (! $token->ok() || ! is_string($idToken) || $idToken === '') {
            return null;
        }

        $jwks = $this->http()->get(self::TELEGRAM.'/.well-known/jwks.json');
        $keys = $jwks->json('keys');
        if (! $jwks->ok() || ! is_array($keys)) {
            return null;
        }

        $rsaKeys = array_filter($keys, fn ($key): bool => is_array($key)
            && ($key['kty'] ?? null) === 'RSA' && ($key['alg'] ?? 'RS256') === 'RS256');
        $claims = JWT::decode($idToken, JWK::parseKeySet(['keys' => $rsaKeys], 'RS256'));
        $subject = $claims->sub ?? null;

        if (($claims->iss ?? null) !== self::TELEGRAM
            || ($claims->aud ?? null) !== $provider->clientId()
            || ($claims->nonce ?? null) !== $nonce
            || ! is_int($claims->exp ?? null)
            || ! is_int($claims->iat ?? null)
            || ! is_string($subject)
            || ! preg_match('/^[!-~]{1,255}$/D', $subject)) {
            return null;
        }

        return [
            'provider_subject' => $subject,
            'name' => $this->profileName($claims->name ?? null),
            'messenger_id' => $this->numericId($claims->id ?? null),
        ];
    }

    /**
     * @param  array<string, string>  $form
     * @return array{provider_subject: string, name: string|null, messenger_id: null}|null
     */
    private function vkIdentity(Provider $provider, array $form): ?array
    {
        $token = $this->http()->asForm()->post(self::VK.'/oauth2/auth', $form);
        $accessToken = $token->json('access_token');
        $tokenSubject = $this->numericId($token->json('user_id'));

        if (! $token->ok() || $token->json('error') !== null || ! is_string($accessToken) || $accessToken === ''
            || $token->json('state') !== $form['state'] || $tokenSubject === null) {
            return null;
        }

        $profile = $this->http()->asForm()->post(self::VK.'/oauth2/user_info', [
            'client_id' => $provider->clientId(),
            'access_token' => $accessToken,
        ]);
        $subject = $this->numericId($profile->json('user.user_id'));

        if (! $profile->ok() || $profile->json('error') !== null || $subject !== $tokenSubject) {
            return null;
        }

        $name = trim(implode(' ', array_filter([
            $this->profileName($profile->json('user.first_name')),
            $this->profileName($profile->json('user.last_name')),
        ])));

        return [
            'provider_subject' => $subject,
            'name' => $this->profileName($name),
            'messenger_id' => null,
        ];
    }

    private function numericId(mixed $value): ?string
    {
        return (is_int($value) || is_string($value)) && preg_match('/^[1-9][0-9]{0,31}$/D', (string) $value)
            ? (string) $value : null;
    }

    private function profileName(mixed $name): ?string
    {
        if (! is_string($name) || trim($name) === '') {
            return null;
        }

        return mb_substr(trim($name), 0, 255);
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
