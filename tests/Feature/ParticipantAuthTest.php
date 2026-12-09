<?php

use App\Models\Game;
use App\Models\Participant;
use App\Models\Product;
use App\Models\User;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['services.participant_oauth' => [
        'telegram' => ['client_id' => '12345', 'client_secret' => 'test-secret', 'redirect_uri' => 'https://play.example.test/play/auth/telegram/callback'],
        'vk' => ['client_id' => '67890', 'redirect_uri' => 'https://play.example.test/play/auth/vk/callback'],
    ]]);

    Http::preventStrayRequests();
});

function participantAuthGame(): Game
{
    $product = Product::create(['name' => 'Квиз']);
    $category = $product->categories()->create(['name' => 'Классика']);

    return Game::create([
        'product_id' => $product->id,
        'category_id' => $category->id,
        'name' => 'Игра на выходных',
        'played_at' => now('Asia/Irkutsk')->addDay()->toDateTimeString(),
    ]);
}

function participantAuthQuery(string $provider, ?Game $game = null): array
{
    $response = test()->get(route('play.auth.redirect', ['provider' => $provider, 'game' => $game?->id]));
    $response->assertRedirect();
    parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $params);

    return $params;
}

test('the public sign-in links to both social providers and the staff panel', function () {
    $this->get(route('home'))->assertSeeText('Войти')->assertSee(route('play.login'));
    $this->get(route('play.login'))->assertOk()
        ->assertSeeText('Войти через Telegram')
        ->assertSeeText('Войти через ВКонтакте')
        ->assertSee(route('login'));
    $this->get(route('play.account'))->assertRedirect(route('play.login'));
    $this->get('/play/auth/unknown/redirect')->assertNotFound();
});

test('telegram verifies the signed identity and returns the captain to their selected game', function () {
    $game = participantAuthGame();
    $params = participantAuthQuery('telegram', $game);
    $verifier = session('participant.oauth.verifier');

    expect($params['code_challenge_method'])->toBe('S256')
        ->and($params['code_challenge'])->toBe(rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='))
        ->and($params['scope'])->toContain('telegram:bot_access');

    $opensslConfig = tempnam(sys_get_temp_dir(), 'ruda-openssl-');
    try {
        $privateKey = openssl_pkey_new([
            'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $opensslConfig,
        ]);
    } finally {
        unlink($opensslConfig);
    }
    expect($privateKey)->toBeInstanceOf(OpenSSLAsymmetricKey::class);
    $rsa = openssl_pkey_get_details($privateKey)['rsa'];
    $jwk = ['kty' => 'RSA', 'alg' => 'RS256', 'kid' => 'test-rsa', 'n' => JWT::urlsafeB64Encode($rsa['n']), 'e' => JWT::urlsafeB64Encode($rsa['e'])];
    $claims = [
        'iss' => 'https://oauth.telegram.org', 'aud' => '12345', 'sub' => 'participant-100',
        'name' => 'Имя из Telegram', 'id' => 951002, 'iat' => time() - 3, 'exp' => time() + 300,
        'nonce' => $params['nonce'],
    ];
    Http::fake([
        'https://oauth.telegram.org/token' => Http::response(['id_token' => JWT::encode($claims, $privateKey, 'RS256', 'test-rsa')]),
        'https://oauth.telegram.org/.well-known/jwks.json' => Http::response(['keys' => [$jwk]]),
    ]);

    $callback = route('play.auth.callback', ['provider' => 'telegram', 'state' => $params['state'], 'code' => 'test-code', 'game' => '999']);
    $this->get($callback)->assertRedirect(route('games.show', $game))->assertSessionMissing('participant.oauth');
    $this->assertAuthenticated('participant');
    $this->assertGuest('web');
    $this->assertDatabaseHas('participants', ['provider_subject' => 'participant-100', 'messenger_id' => '951002', 'notification_status' => 'unconfirmed']);
    $this->assertDatabaseCount('game_registrations', 0);
    $this->get(route('games.show', $game))->assertOk()->assertDontSeeText('Получать сообщения об играх?');
    Http::assertSent(fn (Request $request) => $request->url() === 'https://oauth.telegram.org/token'
        && $request['code_verifier'] === $verifier && $request->hasHeader('Authorization', 'Basic '.base64_encode('12345:test-secret')));

    $this->get($callback)->assertRedirect(route('play.login'));
    Http::assertSentCount(2);

    $this->post(route('play.logout'))->assertRedirect(route('home'));
    $this->assertGuest('participant');
    $params = participantAuthQuery('telegram');
    $claims['nonce'] = 'another-attempt';
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake([
        'https://oauth.telegram.org/token' => Http::response(['id_token' => JWT::encode($claims, $privateKey, 'RS256', 'test-rsa')]),
        'https://oauth.telegram.org/.well-known/jwks.json' => Http::response(['keys' => [$jwk]]),
    ]);
    $this->get(route('play.auth.callback', ['provider' => 'telegram', 'state' => $params['state'], 'code' => 'old-token']))
        ->assertRedirect(route('play.login'))->assertSessionHas('play_auth_error');
    $this->assertGuest('participant');
});

test('VK exchanges a device-bound code and reuses an existing participant without staff access', function (bool $wrapped) {
    $participant = Participant::create(['provider' => 'vk', 'provider_subject' => '231', 'name' => 'Прежнее имя']);
    $params = participantAuthQuery('vk');
    $verifier = session('participant.oauth.verifier');

    Http::fake([
        'https://id.vk.ru/oauth2/auth' => Http::response(['state' => $params['state'], 'user_id' => 231, 'access_token' => 'vk-test-token']),
        'https://id.vk.ru/oauth2/user_info' => Http::response(['user' => ['user_id' => '231', 'first_name' => 'Никита', 'last_name' => 'Тестов']]),
    ]);

    $callback = ['state' => $params['state'], 'code' => 'vk-test-code', 'device_id' => 'test-device'];
    if ($wrapped) {
        $callback = ['payload' => json_encode($callback + ['type' => 'code_v2'], JSON_THROW_ON_ERROR)];
    }

    $this->get(route('play.auth.callback', ['provider' => 'vk'] + $callback))
        ->assertRedirect(route('play.account'));
    $this->assertAuthenticatedAs($participant, 'participant');
    $this->assertDatabaseCount('participants', 1);
    $this->get(route('play.account'))->assertOk()->assertSeeText('Никита Тестов');
    $this->get(route('admin.games'))->assertRedirect(route('login'));
    $this->get(route('profile.edit'))->assertRedirect(route('login'));
    Http::assertSent(fn (Request $request) => $request->url() === 'https://id.vk.ru/oauth2/auth'
        && $request['device_id'] === 'test-device' && $request['code_verifier'] === $verifier);
})->with(['flat parameters' => false, 'JSON payload' => true]);

test('VK rejects a callback with an invalid payload even when the query includes a valid state', function () {
    $game = participantAuthGame();
    $params = participantAuthQuery('vk', $game);

    $this->get(route('play.auth.callback', [
        'provider' => 'vk', 'payload' => '{', 'state' => $params['state'], 'code' => 'test-code', 'device_id' => 'test-device',
    ]))->assertRedirect(route('games.show', $game))->assertSessionHas('play_auth_error');

    Http::assertNothingSent();
    $this->assertGuest('participant');
});

test('wrong, cancelled and expired callbacks never exchange a code and keep the selected game', function () {
    $game = participantAuthGame();
    $params = participantAuthQuery('vk', $game);

    $this->get(route('play.auth.callback', ['provider' => 'vk', 'state' => 'mismatch', 'code' => 'skipped']))
        ->assertRedirect(route('games.show', $game))->assertSessionHas('participant.oauth');
    $this->get(route('play.auth.callback', ['provider' => 'vk', 'state' => $params['state'], 'error' => 'access_denied']))
        ->assertRedirect(route('games.show', $game))->assertSessionMissing('participant.oauth');

    $params = participantAuthQuery('telegram', $game);
    $this->travel(11)->minutes();
    $this->get(route('play.auth.callback', ['provider' => 'telegram', 'state' => $params['state'], 'code' => 'expired']))
        ->assertRedirect(route('games.show', $game))->assertSessionMissing('participant.oauth');

    Http::assertNothingSent();
    $this->assertGuest('participant');
});

test('participant logout preserves the staff session', function () {
    $participant = Participant::create(['provider' => 'vk', 'provider_subject' => '500']);
    $staff = User::factory()->create();
    $this->actingAs($staff, 'web')->actingAs($participant, 'participant');

    $this->post(route('play.logout'))->assertRedirect(route('home'));
    $this->assertGuest('participant');
    $this->assertAuthenticatedAs($staff, 'web');
});
