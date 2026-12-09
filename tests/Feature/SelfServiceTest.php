<?php

use App\Livewire\DeviceList;
use App\Livewire\DeviceRemoteAccess;
use App\Models\AddressBook;
use App\Models\AuditConnection;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\DeviceRemoteOwner;
use App\Models\SelfServiceSession;
use App\Models\User;
use App\Services\CloudflareAccess;
use App\Services\SelfService;
use App\Support\AuditLogStream;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;

/*
 * Self-service remote (/my, docs/self-service-remote.md): identity only from
 * a verified Cloudflare Access token, devices only by owner email + flag.
 */

const SS_TEAM = 'testteam';
const SS_AUD = 'aud-0123456789abcdef';
const SS_PUBLIC = 'https://rd.example.org';
const SS_EMAIL = 'staff@example.org';
const SS_PEER = '123456789';
const SS_PASSWORD = 'Escrowed-Pa55';
const SS_SECRET = 'ss-test-secret';

/** An RSA key pair: [private PEM, public JWK]. Generated once per kid. */
function ssKey(string $kid = 'kid-1'): array
{
    static $keys = [];
    if (! isset($keys[$kid])) {
        $res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($res, $pem);
        $rsa = openssl_pkey_get_details($res)['rsa'];
        $keys[$kid] = [$pem, [
            'kid' => $kid, 'kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig',
            'n' => JWT::urlsafeB64Encode($rsa['n']), 'e' => JWT::urlsafeB64Encode($rsa['e']),
        ]];
    }

    return $keys[$kid];
}

/** Serve these keys from the team's certs endpoint from now on; null: the endpoint is down. */
function ssCerts(?array $kids = ['kid-1']): void
{
    $GLOBALS['ss_cert_kids'] = $kids;
}

function ssFakeCerts(): void
{
    Http::fake(function ($request) {
        if ($request->url() !== 'https://'.SS_TEAM.'.cloudflareaccess.com/cdn-cgi/access/certs') {
            return Http::response('', 404);
        }
        $kids = $GLOBALS['ss_cert_kids'] ?? null;

        return $kids === null
            ? Http::response('down', 503)
            : Http::response(['keys' => array_map(fn ($kid) => ssKey($kid)[1], $kids)]);
    });
}

/** A Cloudflare Access application token; $claims override the defaults. */
function ssJwt(array $claims = [], string $kid = 'kid-1', ?string $signWithKid = null): string
{
    $payload = array_filter($claims + [
        'aud' => [SS_AUD],
        'email' => SS_EMAIL,
        'exp' => time() + 3600,
        'iat' => time() - 10,
        'nbf' => time() - 10,
        'iss' => 'https://'.SS_TEAM.'.cloudflareaccess.com',
        'type' => 'app',
        'sub' => 'user-uuid',
    ], fn ($v) => $v !== null);

    return JWT::encode($payload, ssKey($signWithKid ?? $kid)[0], 'RS256', $kid);
}

function ssHeaders(?string $jwt = null): array
{
    return ['Cf-Access-Jwt-Assertion' => $jwt ?? ssJwt(), 'Origin' => SS_PUBLIC, 'Cf-IPCountry' => 'MV'];
}

function ssStart(?string $jwt = null, string $device = SS_PEER)
{
    return test()->withHeaders(ssHeaders($jwt))->postJson('/my/start', ['device' => $device]);
}

function ssPing(string $session, ?string $jwt = null)
{
    return test()->withHeaders(ssHeaders($jwt))->postJson('/my/ping', ['session' => $session]);
}

/** Give a device these owners (and nothing else) and turn remote access on. */
function ssOwn(Device $device, string ...$emails): Device
{
    $device->remoteOwners()->delete();
    foreach ($emails as $email) {
        DeviceRemoteOwner::create(['device_id' => $device->id, 'email' => $email]);
    }
    $device->forceFill(['remote_enabled' => true])->save();

    return $device->fresh();
}

function ssDenied(): array
{
    return ConsoleAudit::where('action', 'self_service.denied')->pluck('summary')->all();
}

beforeEach(function () {
    config([
        'cortendesk.self_service.enabled' => true,
        'cortendesk.self_service.access_team' => SS_TEAM,
        'cortendesk.self_service.access_aud' => SS_AUD,
        'cortendesk.self_service.public_url' => SS_PUBLIC,
        'cortendesk.self_service.max_minutes' => 480,
        'cortendesk.server_secret' => SS_SECRET,
    ]);
    ssCerts();
    ssFakeCerts();
    $this->admin = User::factory()->admin()->create();
    $this->device = Device::create(['rustdesk_id' => SS_PEER, 'uuid' => 'u-1', 'hostname' => 'office-pc']);
    ssOwn($this->device, SS_EMAIL);
    $book = AddressBook::create(['name' => 'Fleet', 'owner_user_id' => $this->admin->id, 'is_personal' => false]);
    $book->entries()->create(['rustdesk_id' => SS_PEER, 'alias' => 'Office', 'password_enc' => Crypt::encryptString(SS_PASSWORD)]);
});

// --- feature flag ---------------------------------------------------------

it('is not there at all when the feature is off', function () {
    config(['cortendesk.self_service.enabled' => false]);

    $this->withHeaders(ssHeaders())->get('/my')->assertNotFound();
    ssStart()->assertNotFound();
    ssPing('x')->assertNotFound();
    $this->withHeaders(ssHeaders())->postJson('/my/password', ['id' => SS_PEER, 'salt' => 's', 'session' => 'x'])->assertNotFound();
});

it('refuses everything when Access is not configured', function () {
    config(['cortendesk.self_service.access_aud' => '']);
    ssStart()->assertForbidden();

    config(['cortendesk.self_service.access_aud' => SS_AUD, 'cortendesk.self_service.access_team' => 'evil.com/x']);
    ssStart()->assertForbidden();

    config(['cortendesk.self_service.access_team' => SS_TEAM, 'cortendesk.self_service.public_url' => '']);
    ssStart()->assertForbidden();
});

// --- identity -------------------------------------------------------------

it('refuses a request without the Access token', function () {
    $this->withHeaders(['Origin' => SS_PUBLIC])->postJson('/my/start', ['device' => SS_PEER])->assertForbidden();
    $this->get('/my')->assertForbidden()->assertSee('Access denied');
    expect(implode("\n", ssDenied()))->toContain('missing_token');
    expect(SelfServiceSession::count())->toBe(0);
});

it('never trusts the email header or the Access cookie on their own', function () {
    $this->withHeaders(['Cf-Access-Authenticated-User-Email' => SS_EMAIL, 'Origin' => SS_PUBLIC])
        ->withCookie('CF_Authorization', ssJwt())
        ->postJson('/my/start', ['device' => SS_PEER])
        ->assertForbidden();
    expect(SelfServiceSession::count())->toBe(0);
});

it('refuses a token signed with another key under a real key id', function () {
    ssStart(ssJwt(kid: 'kid-1', signWithKid: 'forger'))->assertForbidden();
    expect(implode("\n", ssDenied()))->toContain('bad_signature');
});

it('refuses a token with a key id the team does not publish', function () {
    ssStart(ssJwt(kid: 'forger'))->assertForbidden();
    expect(implode("\n", ssDenied()))->toContain('unknown_key');
});

it('refuses the wrong audience', function () {
    ssStart(ssJwt(['aud' => ['some-other-app']]))->assertForbidden();
    ssStart(ssJwt(['aud' => 'some-other-app']))->assertForbidden();
    expect(implode("\n", ssDenied()))->toContain('wrong_audience');
});

it('refuses the wrong issuer', function () {
    ssStart(ssJwt(['iss' => 'https://other.cloudflareaccess.com']))->assertForbidden();
    expect(implode("\n", ssDenied()))->toContain('wrong_issuer');
});

it('refuses an expired token, a token not yet valid and one that never expires', function () {
    ssStart(ssJwt(['exp' => time() - 120]))->assertForbidden();
    ssStart(ssJwt(['nbf' => time() + 600]))->assertForbidden();
    ssStart(ssJwt(['exp' => null]))->assertForbidden();
    $log = implode("\n", ssDenied());
    expect($log)->toContain('expired')->toContain('not_yet_valid')->toContain('no_expiry');
});

it('refuses unsigned and HMAC tokens', function () {
    $claims = ['aud' => [SS_AUD], 'email' => SS_EMAIL, 'exp' => time() + 600, 'iss' => 'https://'.SS_TEAM.'.cloudflareaccess.com'];
    $none = JWT::urlsafeB64Encode(json_encode(['alg' => 'none', 'kid' => 'kid-1'])).'.'.JWT::urlsafeB64Encode(json_encode($claims)).'.';
    ssStart($none)->assertForbidden();
    // HS256 keyed with the public key's modulus: the classic confusion attack.
    ssStart(JWT::encode($claims, ssKey()[1]['n'], 'HS256', 'kid-1'))->assertForbidden();
    expect(implode("\n", ssDenied()))->toContain('bad_algorithm');
});

it('refuses a service token, which has no email', function () {
    ssStart(ssJwt(['email' => null, 'common_name' => 'svc.access']))->assertForbidden();
    expect(implode("\n", ssDenied()))->toContain('no_email');
});

it('refuses a POST from another origin or not as JSON', function () {
    $this->withHeaders(['Cf-Access-Jwt-Assertion' => ssJwt(), 'Origin' => 'https://evil.example'])
        ->postJson('/my/start', ['device' => SS_PEER])->assertForbidden();
    $this->withHeaders(['Cf-Access-Jwt-Assertion' => ssJwt()])
        ->postJson('/my/start', ['device' => SS_PEER])->assertForbidden();
    $this->withHeaders(ssHeaders())->post('/my/start', ['device' => SS_PEER])->assertForbidden();
    expect(SelfServiceSession::count())->toBe(0);
});

it('fails closed when the certs endpoint is down', function () {
    ssCerts(null);
    ssStart()->assertForbidden();
    expect(implode("\n", ssDenied()))->toContain('unknown_key');
});

it('follows key rotation', function () {
    ssStart()->assertOk();
    ssCerts(['kid-1', 'kid-2']);
    $this->travel(CloudflareAccess::REFRESH_SECONDS + 1)->seconds();
    ssStart(ssJwt(kid: 'kid-2'))->assertOk();
});

// --- devices --------------------------------------------------------------

it('connects straight to the only device, with no cookie', function () {
    $response = $this->withHeaders(ssHeaders())->get('/my')->assertOk()->assertSee(SS_PEER)->assertSee('/my/start');
    expect($response->headers->getCookies())->toBe([])
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('X-Frame-Options'))->toBe('DENY');
});

it('lists several devices with their status', function () {
    $second = Device::create(['rustdesk_id' => '555666777', 'uuid' => 'u-2', 'hostname' => 'laptop']);
    ssOwn($second, SS_EMAIL)->forceFill(['last_online_at' => now()])->save();

    $this->withHeaders(ssHeaders())->get('/my')->assertOk()
        ->assertSee('office-pc')->assertSee('laptop')->assertSee('Online')->assertSee('Offline')
        ->assertSee('/my?d=555666777', false);
    $this->withHeaders(ssHeaders())->get('/my?d=555666777')->assertOk()->assertSee('/my/start');
});

it('says when no PC is assigned and logs it', function () {
    $this->withHeaders(ssHeaders(ssJwt(['email' => 'someone@example.org'])))->get('/my')
        ->assertOk()->assertSee('No PC assigned');
    expect(implode("\n", ssDenied()))->toContain('no_devices');
});

it('matches the owner email case-insensitively', function () {
    ssStart(ssJwt(['email' => 'Staff@Example.ORG']))->assertOk();
});

it('refuses someone else\'s device', function () {
    ssStart(ssJwt(['email' => 'other@example.org']))->assertForbidden();
    $this->withHeaders(ssHeaders(ssJwt(['email' => 'other@example.org'])))->get('/my?d='.SS_PEER)->assertForbidden();
    expect(implode("\n", ssDenied()))->toContain('not_owner');
    expect(SelfServiceSession::count())->toBe(0);
});

it('refuses a device with remote access off, pending or deleted', function () {
    $this->device->forceFill(['remote_enabled' => false])->save();
    ssStart()->assertForbidden();
    $this->device->forceFill(['remote_enabled' => true, 'status' => Device::STATUS_PENDING])->save();
    ssStart()->assertForbidden();
    $this->device->forceFill(['status' => Device::STATUS_ACTIVE])->save();
    $this->device->delete();
    ssStart()->assertForbidden();
    $log = implode("\n", ssDenied());
    expect($log)->toContain('remote_disabled')->toContain('device_not_approved')->toContain('unknown_device');
});

it('refuses a device with no escrowed password', function () {
    $other = Device::create(['rustdesk_id' => '555666777', 'uuid' => 'u-2', 'hostname' => 'laptop']);
    ssOwn($other, SS_EMAIL);

    ssStart(device: '555666777')->assertStatus(409);
    expect(implode("\n", ssDenied()))->toContain('no_escrowed_password');
});

// --- sessions -------------------------------------------------------------

it('starts an unattended session on the public address', function () {
    $file = tempnam(sys_get_temp_dir(), 'audit');
    config(['cortendesk.audit_log' => true, 'logging.channels.cortendesk_audit.handler_with.stream' => $file]);
    Log::forgetChannel(AuditLogStream::CHANNEL);

    $start = ssStart()->assertOk()
        ->assertJsonPath('client.peerId', SS_PEER)
        ->assertJsonPath('client.wsIdUrl', 'wss://rd.example.org/ws/id')
        ->assertJsonPath('client.wsRelayUrl', 'wss://rd.example.org/ws/relay')
        ->assertJsonPath('client.myName', SS_EMAIL);
    $session = SelfServiceSession::sole();
    expect($start->json('client.myId'))->toBe('web-self-'.$session->id)
        ->and($session->email)->toBe(SS_EMAIL)
        ->and($session->country)->toBe('MV')
        ->and($session->key_hash)->toBe(hash('sha256', $start->json('session')))
        ->and((int) round($session->started_at->diffInMinutes($session->expires_at)))->toBe(480);

    // The ID-server ticket is bound to this device and this client id.
    $ticket = $start->json('client.signalToken');
    [$signed, $sig] = [substr($ticket, 0, strrpos($ticket, '.')), substr($ticket, strrpos($ticket, '.') + 1)];
    expect(hash_equals(hash_hmac('sha256', $signed, SS_SECRET), $sig))->toBeTrue();
    [$prefix, , $target, $subject] = explode('.', $signed);
    expect([$prefix, $target, $subject])->toBe(['cdw2', SS_PEER, 'web-self-'.$session->id]);

    // The device password, as h1 for the device's salt, never the password.
    $pw = $this->withHeaders(ssHeaders())->postJson('/my/password', ['id' => SS_PEER, 'salt' => 'Zx8pQ2', 'session' => $start->json('session')])
        ->assertOk()->assertExactJson(['hash' => hash('sha256', SS_PASSWORD.'Zx8pQ2')]);
    expect($pw->getContent())->not->toContain(SS_PASSWORD);

    $lines = array_map(fn ($l) => json_decode($l, true), array_values(array_filter(explode("\n", (string) file_get_contents($file)))));
    $connect = collect($lines)->firstWhere('event', 'self_service.connect');
    expect($connect)->toMatchArray(['source' => 'self_service', 'email' => SS_EMAIL, 'device' => SS_PEER, 'country' => 'MV'])
        ->and(collect($lines)->firstWhere('event', 'self_service.password'))->not->toBeNull()
        // One line per event: the console-row copy is not written twice.
        ->and(collect($lines)->where('source', 'console')->where('event', 'self_service.connect')->count())->toBe(0)
        ->and(implode("\n", array_map('json_encode', $lines)))->not->toContain(SS_PASSWORD);
});

it('hands out the password only for the session\'s own device and person', function () {
    $session = ssStart()->json('session');

    $this->withHeaders(ssHeaders())->postJson('/my/password', ['id' => '987654321', 'salt' => 's', 'session' => $session])->assertNotFound();
    $this->withHeaders(ssHeaders())->postJson('/my/password', ['id' => SS_PEER, 'salt' => 's', 'session' => 'wrong'])->assertStatus(410);
    $this->withHeaders(ssHeaders(ssJwt(['email' => 'other@example.org'])))
        ->postJson('/my/password', ['id' => SS_PEER, 'salt' => 's', 'session' => $session])->assertStatus(410);
    expect(SelfServiceSession::sole()->end_reason)->toBe('identity_changed');
});

it('keeps one session per person and device', function () {
    $first = ssStart()->json('session');
    ssStart()->assertOk();

    expect(SelfServiceSession::whereNull('ended_at')->count())->toBe(1);
    ssPing($first)->assertStatus(410);
    expect(SelfServiceSession::orderBy('id')->first()->end_reason)->toBe('replaced');
});

it('re-checks everything on each ping and cuts the live connection', function () {
    $session = ssStart()->json('session');
    $row = SelfServiceSession::sole();
    ssPing($session)->assertOk()->assertJsonPath('ok', true);

    $conn = AuditConnection::create(['action' => 'new', 'conn_id' => 42, 'rustdesk_id' => SS_PEER, 'from_peer' => 'web-self-'.$row->id]);
    $this->device->forceFill(['remote_enabled' => false])->save();

    ssPing($session)->assertStatus(410);
    expect($row->fresh()->end_reason)->toBe('remote_disabled')
        ->and($conn->fresh()->disconnect_requested_at)->not->toBeNull()
        ->and(AuditConnection::pendingDisconnectsFor(SS_PEER))->toBe([42])
        ->and(ConsoleAudit::where('action', 'self_service.end')->count())->toBe(1);
});

it('ends a session when the owner changes', function () {
    $session = ssStart()->json('session');
    ssOwn($this->device, 'new@example.org');

    ssPing($session)->assertStatus(410);
    expect(SelfServiceSession::sole()->end_reason)->toBe('not_owner');
});

it('ends a session whose Access token stops verifying', function () {
    $session = ssStart()->json('session');

    ssPing($session, ssJwt(['exp' => time() - 120]))->assertForbidden();
    ssPing($session, ssJwt(['aud' => ['other']]))->assertForbidden();
    expect(SelfServiceSession::sole()->ended_at)->toBeNull();

    // The page stops getting answers; the sweep cuts it.
    $this->travel(SelfServiceSession::LIVE_SECONDS + 1)->seconds();
    expect(SelfService::sweep())->toBe(1)
        ->and(SelfServiceSession::sole()->end_reason)->toBe('no_ping');
});

it('ends a session after its maximum length', function () {
    config(['cortendesk.self_service.max_minutes' => 60]);
    $session = ssStart()->json('session');

    $this->travel(30)->minutes();
    ssPing($session)->assertOk();
    $this->travel(31)->minutes();
    ssPing($session)->assertStatus(410);
    expect(SelfServiceSession::sole()->end_reason)->toBe('max_duration');
});

it('ends a session when the feature is switched off', function () {
    $session = ssStart()->json('session');
    config(['cortendesk.self_service.enabled' => false]);

    ssPing($session)->assertNotFound();
    $this->travel(SelfServiceSession::LIVE_SECONDS + 1)->seconds();
    $this->artisan('cortendesk:self-service-sweep')->assertSuccessful();
    expect(SelfServiceSession::sole()->ended_at)->not->toBeNull();
});

it('ends the session when the page closes', function () {
    $session = ssStart()->json('session');
    $this->withHeaders(ssHeaders())->postJson('/my/end', ['session' => $session])->assertOk();
    expect(SelfServiceSession::sole()->end_reason)->toBe('closed');
});

it('keeps one session per device: another owner sees it in use', function () {
    ssOwn($this->device, SS_EMAIL, 'second@example.org');
    $second = ssJwt(['email' => 'second@example.org']);
    $first = ssStart()->assertOk()->json('session');

    ssStart($second)->assertStatus(409)->assertJsonPath('reason', 'in_use')
        ->assertJsonPath('error', 'This PC is in use by '.SS_EMAIL.'. Try again when they disconnect.');
    $this->withHeaders(ssHeaders($second))->get('/my')->assertOk()->assertSee('In use by '.SS_EMAIL)
        ->assertDontSee('/my/start');
    $this->withHeaders(ssHeaders($second))->get('/my?d='.SS_PEER)->assertStatus(409)->assertSee('in use by '.SS_EMAIL);
    expect(implode("\n", ssDenied()))->toContain('in_use')
        ->and(SelfServiceSession::count())->toBe(1);

    // The same person reconnecting replaces their own session.
    ssStart()->assertOk();
    expect(SelfServiceSession::whereNull('ended_at')->count())->toBe(1);

    // Once they leave, the other owner gets in.
    SelfServiceSession::whereNull('ended_at')->get()->each(fn ($s) => SelfService::end($s, 'closed'));
    ssStart($second)->assertOk();
    ssPing($first)->assertStatus(410);
});

it('shows an in-use PC in the list without a link', function () {
    $laptop = ssOwn(Device::create(['rustdesk_id' => '555666777', 'uuid' => 'u-2', 'hostname' => 'laptop']), 'second@example.org', SS_EMAIL);
    ssOwn($this->device, SS_EMAIL, 'second@example.org');
    ssStart(ssJwt(['email' => 'second@example.org']))->assertOk();

    $this->withHeaders(ssHeaders())->get('/my')->assertOk()
        ->assertSee('In use by second@example.org')
        ->assertDontSee('/my?d='.SS_PEER, false)
        ->assertSee('/my?d='.$laptop->rustdesk_id, false);
});

it('lets a stale session of another owner go once it stops pinging', function () {
    ssOwn($this->device, SS_EMAIL, 'second@example.org');
    $first = ssStart()->assertOk()->json('session');
    $this->travel(SelfServiceSession::LIVE_SECONDS + 1)->seconds();

    ssStart(ssJwt(['email' => 'second@example.org']))->assertOk();
    // The stale page cannot come back alongside the new session.
    ssPing($first)->assertStatus(410);
    expect(SelfServiceSession::whereNull('ended_at')->pluck('email')->all())->toBe(['second@example.org']);
});

// --- console --------------------------------------------------------------

it('sets several owners on the device page, audited per owner', function () {
    $this->device->forceFill(['remote_enabled' => false])->save();

    Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])
        ->assertSet('remoteOwners', [SS_EMAIL])
        ->set('remoteNewOwner', ' Someone@Example.org ')
        ->call('addRemoteOwner')
        ->assertSet('remoteOwners', ['someone@example.org', SS_EMAIL])
        ->assertSet('remoteNewOwner', '')
        ->set('remoteNewOwner', 'third@example.org') // typed, not added: Save adds it
        ->set('remoteEnabled', true)
        ->call('saveRemoteAccess')
        ->assertHasNoErrors()
        ->assertSet('remoteResult', 'Saved.');

    expect($this->device->fresh()->remoteOwnerEmails())->toBe(['someone@example.org', SS_EMAIL, 'third@example.org'])
        ->and($this->device->fresh()->remote_enabled)->toBeTrue()
        ->and(ConsoleAudit::where('action', 'device.remote-owner.add')->count())->toBe(2)
        ->and(ConsoleAudit::where('action', 'device.remote-access')->count())->toBe(1);
});

it('refuses a bad email and saves nothing', function () {
    Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])
        ->set('remoteNewOwner', 'not an email')
        ->call('saveRemoteAccess')
        ->assertHasErrors('remoteNewOwner');

    expect($this->device->fresh()->remoteOwnerEmails())->toBe([SS_EMAIL])
        ->and(ConsoleAudit::count())->toBe(0);
});

it('drops tampered owner entries and needs an owner for access', function () {
    Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])
        ->set('remoteOwners', ['<script>', 'a@', ''])
        ->set('remoteEnabled', true)
        ->call('saveRemoteAccess');

    $device = $this->device->fresh();
    expect($device->remoteOwnerEmails())->toBe([])
        ->and($device->remote_enabled)->toBeFalse()
        ->and(ConsoleAudit::where('action', 'device.remote-owner.remove')->count())->toBe(1);
});

it('ends only the removed owner\'s session', function () {
    ssOwn($this->device, SS_EMAIL, 'second@example.org');
    ssStart()->assertOk();
    $mine = SelfServiceSession::sole();

    // Removing someone else leaves the connected owner alone.
    Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])
        ->call('removeRemoteOwner', 'second@example.org')
        ->call('saveRemoteAccess');
    expect($mine->fresh()->ended_at)->toBeNull();

    $conn = AuditConnection::create(['action' => 'new', 'conn_id' => 7, 'rustdesk_id' => SS_PEER, 'from_peer' => 'web-self-'.$mine->id]);
    Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])
        ->call('removeRemoteOwner', SS_EMAIL)
        ->call('addRemoteOwner', 'new@example.org')
        ->call('saveRemoteAccess');

    expect($mine->fresh()->end_reason)->toBe('console_change')
        ->and($conn->fresh()->disconnect_requested_at)->not->toBeNull()
        ->and(ConsoleAudit::where('action', 'device.remote-owner.remove')->pluck('summary')->implode("\n"))
        ->toContain('second@example.org')->toContain(SS_EMAIL);
});

it('needs device write access to change remote access', function () {
    $viewer = User::factory()->create(['role_id' => \App\Models\Role::create([
        'name' => 'Device viewer', 'permissions' => \App\Models\Role::normalizePermissions(['device' => 'r']),
    ])->id]);
    $this->device->forceFill(['user_id' => $viewer->id])->save();

    Livewire::actingAs($viewer)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])
        ->assertSee(SS_EMAIL)
        ->set('remoteOwners', [])
        ->call('saveRemoteAccess')
        ->assertForbidden();
    expect($this->device->fresh()->remoteOwnerEmails())->toBe([SS_EMAIL]);

    Livewire::actingAs($viewer)->test(DeviceList::class)
        ->assertDontSee('ri-home-wifi-line', false)
        ->call('openRemoteAccess', $this->device->id)
        ->assertForbidden();
});

it('opens remote access from the Devices row and suggests the Windows user', function () {
    $pc = Device::create(['rustdesk_id' => '555666777', 'uuid' => 'u-2', 'hostname' => 'laptop', 'username' => 'CORP\\JDoe']);

    $list = Livewire::actingAs($this->admin)->test(DeviceList::class)
        ->assertSee('ri-home-wifi-line', false)
        ->assertSee('Remote access (My PC): on')
        ->assertSee('Remote access (My PC): off')
        ->call('openRemoteAccess', $pc->id)
        ->assertSet('remoteOpen', true)
        ->assertSee('Add jdoe@example.org') // the domain the owners already have
        ->call('addRemoteOwner', 'jdoe@example.org')
        ->assertDontSee('Add jdoe@example.org')
        ->set('remoteEnabled', true)
        ->call('saveRemoteAccess')
        ->assertSet('remoteOpen', false)
        ->assertSet('bulkResult', 'Remote access for 555666777: saved.');

    expect($pc->fresh()->remoteOwnerEmails())->toBe(['jdoe@example.org'])
        ->and($pc->fresh()->remoteAccessOn())->toBeTrue()
        ->and(ConsoleAudit::where('action', 'device.remote-owner.add')->where('target_id', '555666777')->count())->toBe(1);

    $list->call('openRemoteAccess', $pc->id)->call('closeRemoteAccess')->assertSet('remoteOpen', false);
});

it('turns remote access off from the Devices row and ends the open session', function () {
    ssStart()->assertOk();

    Livewire::actingAs($this->admin)->test(DeviceList::class)
        ->call('openRemoteAccess', $this->device->id)
        ->set('remoteEnabled', false)
        ->call('saveRemoteAccess');

    expect($this->device->fresh()->remote_enabled)->toBeFalse()
        ->and($this->device->fresh()->remoteOwnerEmails())->toBe([SS_EMAIL])
        ->and(SelfServiceSession::sole()->end_reason)->toBe('console_change')
        ->and(ConsoleAudit::where('action', 'device.remote-access')->value('summary'))->toBe('Remote access for '.SS_PEER.' turned off');
});

it('hides the remote access icon when self-service is off', function () {
    config(['cortendesk.self_service.enabled' => false]);
    Livewire::actingAs($this->admin)->test(DeviceList::class)->assertDontSee('ri-home-wifi-line', false);
});

it('opens remote access only for devices in the actor\'s fleet', function () {
    $owner = User::factory()->create();
    $this->device->forceFill(['user_id' => $this->admin->id])->save();
    $role = \App\Models\Role::create(['name' => 'Device admin', 'permissions' => \App\Models\Role::normalizePermissions(['device' => 'rw'])]);
    $owner->forceFill(['role_id' => $role->id])->save();

    Livewire::actingAs($owner)->test(DeviceList::class)
        ->call('openRemoteAccess', $this->device->id)
        ->assertNotFound();
});

it('suggests an owner from the Windows user', function (string $username, ?string $expected) {
    config(['cortendesk.self_service.owner_domain' => 'corp.example']);
    $device = new Device(['username' => $username]);
    expect(\App\Services\RemoteOwners::suggestFor($device))->toBe($expected);
})->with([
    ['jdoe', 'jdoe@corp.example'],
    ['CORP\\J.Doe', 'j.doe@corp.example'],
    ['jdoe@corp.local', 'jdoe@corp.example'],
    ['Administrator', null],
    ['', null],
    ['two words', null],
]);

it('no longer has the remote access page', function () {
    $this->actingAs($this->admin)->get('/remote-access')->assertNotFound();
});
