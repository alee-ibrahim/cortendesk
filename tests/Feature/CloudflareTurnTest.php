<?php

use App\Models\Setting;
use App\Models\User;
use App\Support\CloudflareTurn;
use App\Support\IceServers;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function cfTurnAnswer(string $user = 'u1', string $pass = 'p/1'): array
{
    return ['iceServers' => [
        ['urls' => ['stun:stun.cloudflare.com:3478', 'stun:stun.cloudflare.com:53']],
        ['urls' => [
            'turn:turn.cloudflare.com:3478?transport=udp',
            'turn:turn.cloudflare.com:3478?transport=tcp',
            'turns:turn.cloudflare.com:5349?transport=tcp',
        ], 'username' => $user, 'credential' => $pass],
    ]];
}

beforeEach(function () {
    config(['cortendesk.cf_turn.key_id' => 'key-1', 'cortendesk.cf_turn.key_token' => 'secret-token']);
});

it('turns the generate-ice-servers answer into client option entries', function () {
    expect(CloudflareTurn::fromResponse(cfTurnAnswer()))->toBe([
        'turn://u1:p%2F1@turn.cloudflare.com:3478',
        'turns://u1:p%2F1@turn.cloudflare.com:443',
    ])->and(CloudflareTurn::fromResponse(['iceServers' => [['urls' => ['stun:x:3478']]]]))->toBe([])
        ->and(CloudflareTurn::fromResponse([]))->toBe([]);

    // What it produces is what the console itself accepts as an ice-servers list.
    expect(IceServers::normalize(implode(',', CloudflareTurn::fromResponse(cfTurnAnswer()))))->not->toBeNull();
});

it('mints a credential with a bounded TTL and the key secret only in the header', function () {
    Http::fake(['rtc.live.cloudflare.com/*' => Http::response(cfTurnAnswer(), 201)]);

    expect(CloudflareTurn::entries(10))->toHaveCount(2);

    Http::assertSent(fn (Request $r) => $r->url() === 'https://rtc.live.cloudflare.com/v1/turn/keys/key-1/credentials/generate-ice-servers'
        && $r->method() === 'POST'
        && $r->hasHeader('Authorization', 'Bearer secret-token')
        && $r['ttl'] === CloudflareTurn::MIN_TTL);
});

it('falls back to no TURN when it is not configured or Cloudflare refuses', function () {
    Http::fake(['rtc.live.cloudflare.com/*' => Http::response(['error' => 'no'], 401)]);
    expect(CloudflareTurn::entries(3600))->toBe([]);

    config(['cortendesk.cf_turn.key_token' => '']);
    expect(CloudflareTurn::enabled())->toBeFalse()->and(CloudflareTurn::entries(3600))->toBe([]);
    Http::assertSentCount(1);
});

it('gives the console web client page its own TURN credential', function () {
    Http::fake(['rtc.live.cloudflare.com/*' => Http::response(cfTurnAnswer(), 201)]);
    Setting::put('webclient_ice_servers', 'stun:stun.example.com:3478');

    $this->actingAs(User::factory()->create())->get('/webclient')->assertOk()
        ->assertSee('stun:stun.example.com:3478,turn:\/\/u1:p%2F1@turn.cloudflare.com:3478,turns:\/\/u1:p%2F1@turn.cloudflare.com:443', false);
});

it('mints for self-service but never for share links', function () {
    Http::fake(['rtc.live.cloudflare.com/*' => Http::response(cfTurnAnswer(), 201)]);
    Setting::put('webclient_ice_servers', 'stun:stun.example.com:3478,turn://static:pw@turn.example.com:3478');

    expect(IceServers::forShareViewer())->toBe(['iceServers' => 'stun:stun.example.com:3478'])
        ->and(IceServers::forSelfService(7200)['iceServers'])->toBe(
            'stun:stun.example.com:3478,turn://u1:p%2F1@turn.cloudflare.com:3478,turns://u1:p%2F1@turn.cloudflare.com:443'
        );
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $r) => $r['ttl'] === 7200);
});
