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
use Tests\Support\FakeGraph;

/*
 * Self-service remote (/my, docs/self-service-remote.md): identity only from
 * a verified Cloudflare Access token, devices only by owner Entra object
 * ID + flag. Microsoft Graph is Tests\Support\FakeGraph.
 */

const SS_TEAM = 'testteam';
const SS_AUD = 'aud-0123456789abcdef';
const SS_PUBLIC = 'https://rd.example.org';
const SS_EMAIL = 'staff@example.org';
const SS_PEER = '123456789';
const SS_PASSWORD = 'Escrowed-Pa55';
const SS_SECRET = 'ss-test-secret';
const SS_OID = '11111111-1111-4111-8111-111111111111';
const SS_UPN = 'staff.upn@example.org';

/** The directory every test starts with. */
function ssDirectory(): array
{
    return [
        // Signs in to Access with mail; the console may know the UPN.
        FakeGraph::user(SS_OID, SS_UPN, SS_EMAIL, 'Staff Person', [
            'onPremisesSamAccountName' => 'staff',
            'proxyAddresses' => ['SMTP:'.SS_EMAIL, 'smtp:staff.alias@example.org'],
        ]),
        FakeGraph::user('22222222-2222-4222-8222-222222222222', 'other@example.org', 'other@example.org', 'Other Person'),
        FakeGraph::user('33333333-3333-4333-8333-333333333333', 'second@example.org', 'second@example.org', 'Second Owner'),
        FakeGraph::user('44444444-4444-4444-8444-444444444444', 'new@example.org', 'new@example.org', 'New Owner'),
        FakeGraph::user('55555555-5555-4555-8555-555555555555', 'someone@example.org', 'someone@example.org', 'Someone Else'),
        FakeGraph::user('66666666-6666-4666-8666-666666666666', 'third@example.org', 'third@example.org', 'Third Owner'),
        FakeGraph::user('77777777-7777-4777-8777-777777777777', 'jdoe@example.org', 'jane.doe@example.org', 'Jane Doe', ['onPremisesSamAccountName' => 'jdoe']),
        FakeGraph::user('88888888-8888-4888-8888-888888888888', 'gone@example.org', 'gone@example.org', 'Gone Person', ['accountEnabled' => false]),
        FakeGraph::user('99999999-9999-4999-8999-999999999999', 'guest_ext#EXT#@example.org', 'guest@partner.example', 'Guest Person', ['userType' => 'Guest']),
    ];
}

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
        if (($graph = FakeGraph::respond($request)) !== null) {
            return $graph;
        }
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

/** Give a device these owners (by mail or UPN, resolved in FakeGraph) and turn remote access on. */
function ssOwn(Device $device, string ...$emails): Device
{
    $device->remoteOwners()->delete();
    foreach ($emails as $email) {
        DeviceRemoteOwner::create(['device_id' => $device->id, 'email' => $email, 'entra_oid' => FakeGraph::oid($email)]);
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
    FakeGraph::reset(ssDirectory());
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

// --- Entra object ID --------------------------------------------------------

it('matches the owner by object ID whether they sign in with mail or UPN', function () {
    // Owner stored from the UPN; Access says mail (or the reverse, or an alias).
    ssOwn($this->device, SS_UPN);
    ssStart(ssJwt(['email' => 'Staff@Example.ORG']))->assertOk();
    SelfServiceSession::query()->each(fn ($s) => SelfService::end($s, 'closed'));
    ssStart(ssJwt(['email' => SS_UPN]))->assertOk();
    SelfServiceSession::query()->whereNull('ended_at')->each(fn ($s) => SelfService::end($s, 'closed'));
    ssStart(ssJwt(['email' => 'staff.alias@example.org']))->assertOk();

    expect(SelfServiceSession::query()->pluck('entra_oid')->unique()->all())->toBe([SS_OID])
        ->and(SelfServiceSession::query()->orderBy('id')->pluck('email')->all())
        ->toBe([SS_EMAIL, SS_UPN, 'staff.alias@example.org']);
});

it('resolves UPN, mail and alias to the same object ID', function () {
    $directory = app(\App\Services\EntraDirectory::class);

    expect($directory->find(SS_UPN)['oid'])->toBe(SS_OID)
        ->and($directory->find(strtoupper(SS_EMAIL))['oid'])->toBe(SS_OID)
        ->and($directory->find('staff.alias@example.org')['oid'])->toBe(SS_OID)
        ->and($directory->find(SS_OID)['upn'])->toBe(SS_UPN)
        ->and($directory->find('nobody@example.org'))->toBeNull()
        ->and($directory->find("o'brien@example.org"))->toBeNull();
    expect(collect(FakeGraph::$requests)->contains(fn ($u) => str_contains($u, rawurlencode("'o''brien@example.org'"))))->toBeTrue();
});

it('caches the sign-in lookup and reuses the Graph token', function () {
    ssStart()->assertOk();
    $asked = count(FakeGraph::$requests);
    ssStart()->assertOk();
    $this->withHeaders(ssHeaders())->get('/my')->assertOk();

    expect(count(FakeGraph::$requests))->toBe($asked)->and(FakeGraph::$tokens)->toBe(1);

    $this->travel(\App\Services\EntraDirectory::SIGN_IN_TTL + 1)->seconds();
    ssStart()->assertOk();
    expect(count(FakeGraph::$requests))->toBeGreaterThan($asked);
});

it('takes the object ID from the Access token when the identity provider passes it', function () {
    ssStart(ssJwt(['email' => 'not-in-graph@example.org', 'custom' => ['oid' => strtoupper(SS_OID)]]))->assertOk();
    expect(SelfServiceSession::sole()->entra_oid)->toBe(SS_OID)
        ->and(FakeGraph::$requests)->toBe([]);

    // Anything that is not an object ID is ignored: Graph decides.
    ssStart(ssJwt(['email' => 'other@example.org', 'custom' => ['oid' => 'not-a-uuid']]))->assertForbidden();
    expect(implode("\n", ssDenied()))->toContain('not_owner');
});

it('refuses a disabled account, and someone Entra does not know', function () {
    ssOwn($this->device, SS_EMAIL, 'gone@example.org');

    ssStart(ssJwt(['email' => 'gone@example.org']))->assertForbidden()->assertJsonPath('reason', 'account_disabled');
    $this->withHeaders(ssHeaders(ssJwt(['email' => 'nobody@example.org'])))->get('/my')
        ->assertForbidden()->assertSee('not available for nobody@example.org');
    $log = implode("\n", ssDenied());
    expect($log)->toContain('account_disabled')->toContain('not_in_directory')
        ->and(SelfServiceSession::count())->toBe(0);
});

it('fails closed when Graph is down or refuses, and logs it', function (string $how) {
    $file = tempnam(sys_get_temp_dir(), 'audit');
    config(['cortendesk.audit_log' => true, 'logging.channels.cortendesk_audit.handler_with.stream' => $file]);
    Log::forgetChannel(AuditLogStream::CHANNEL);
    match ($how) {
        'down' => FakeGraph::$down = true,
        'not consented' => FakeGraph::$status = 403,
        'not configured' => config(['cortendesk.self_service.graph.client_secret' => '']),
    };

    ssStart()->assertStatus(503)->assertJsonPath('reason', 'graph_unavailable');
    $this->withHeaders(ssHeaders())->get('/my')->assertStatus(503)->assertSee('Try again');

    expect(SelfServiceSession::count())->toBe(0)
        ->and(implode("\n", ssDenied()))->toContain('graph_unavailable');
    $denied = collect(array_map(fn ($l) => json_decode($l, true), array_filter(explode("\n", (string) file_get_contents($file)))))
        ->firstWhere('event', 'self_service.denied');
    expect($denied)->toMatchArray(['email' => SS_EMAIL, 'reason' => 'graph_unavailable'])->not->toHaveKey('oid');
})->with(['down', 'not consented', 'not configured']);

it('keeps a live session going through a Graph outage while the lookup is cached', function () {
    $session = ssStart()->assertOk()->json('session');
    FakeGraph::$down = true;
    ssPing($session)->assertOk();

    // Once the cached answer is gone, pings are refused (not ended) and the sweep cuts the page.
    $this->travel(\App\Services\EntraDirectory::SIGN_IN_TTL + 1)->seconds();
    ssPing($session)->assertStatus(503);
    expect(SelfService::sweep())->toBe(1);
});

it('puts the object ID on every audit line', function () {
    $file = tempnam(sys_get_temp_dir(), 'audit');
    config(['cortendesk.audit_log' => true, 'logging.channels.cortendesk_audit.handler_with.stream' => $file]);
    Log::forgetChannel(AuditLogStream::CHANNEL);

    $session = ssStart()->json('session');
    $this->withHeaders(ssHeaders())->postJson('/my/end', ['session' => $session])->assertOk();

    $lines = collect(array_map(fn ($l) => json_decode($l, true), array_filter(explode("\n", (string) file_get_contents($file)))))
        ->where('source', 'self_service');
    expect($lines->pluck('event')->all())->toContain('self_service.connect', 'self_service.end')
        ->and($lines->pluck('oid')->unique()->all())->toBe([SS_OID])
        ->and($lines->pluck('email')->unique()->all())->toBe([SS_EMAIL])
        ->and(ConsoleAudit::where('action', 'self_service.connect')->value('summary'))->toContain('[oid '.SS_OID.']');
});

it('ends a session when another person signs in on the same page', function () {
    $session = ssStart()->json('session');
    // Same email text is not enough: the object ID must be the same.
    ssPing($session, ssJwt(['email' => SS_EMAIL, 'custom' => ['oid' => '22222222-2222-4222-8222-222222222222']]))->assertStatus(410);
    expect(SelfServiceSession::sole()->end_reason)->toBe('identity_changed');
});

it('grants nothing to an owner row that is not resolved yet', function () {
    $this->device->remoteOwners()->update(['entra_oid' => null]);
    ssStart()->assertForbidden();
    expect(implode("\n", ssDenied()))->toContain('not_owner');
});

it('resolves pending owners with the command, dropping duplicates', function () {
    $this->device->remoteOwners()->delete();
    $other = Device::create(['rustdesk_id' => '555666777', 'uuid' => 'u-2', 'hostname' => 'laptop']);
    DeviceRemoteOwner::create(['device_id' => $this->device->id, 'email' => SS_UPN]);
    DeviceRemoteOwner::create(['device_id' => $this->device->id, 'email' => SS_EMAIL]); // the same person again
    DeviceRemoteOwner::create(['device_id' => $other->id, 'email' => 'nobody@example.org']);

    FakeGraph::$down = true;
    $this->artisan('cortendesk:remote-owners:resolve')->assertFailed();
    expect(DeviceRemoteOwner::whereNotNull('entra_oid')->count())->toBe(0);

    FakeGraph::$down = false;
    $this->artisan('cortendesk:remote-owners:resolve')
        ->expectsOutput('Resolved 1, unresolved 1, duplicates removed 1.')
        ->assertSuccessful();

    $row = $this->device->remoteOwners()->sole();
    expect($row->only(['entra_oid', 'upn', 'mail', 'display_name']))
        ->toBe(['entra_oid' => SS_OID, 'upn' => SS_UPN, 'mail' => SS_EMAIL, 'display_name' => 'Staff Person'])
        ->and($row->resolved_at)->not->toBeNull()
        ->and($other->remoteOwners()->sole()->entra_oid)->toBeNull();
    ssStart()->assertOk();
});

// --- console --------------------------------------------------------------

/** The owner keys (object IDs) the form holds. */
function ssKeys($component): array
{
    return array_column($component->get('remoteOwners'), 'key');
}

it('adds owners by UPN, mail or a picked match, audited per owner with the object ID', function () {
    $this->device->forceFill(['remote_enabled' => false])->save();
    $someone = FakeGraph::oid('someone@example.org');
    $third = FakeGraph::oid('third@example.org');
    $jane = FakeGraph::oid('jdoe@example.org');

    $form = Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id]);
    expect(ssKeys($form))->toBe([SS_OID]);

    $form->set('remoteNewOwner', ' Someone@Example.org ')
        ->call('addRemoteOwner')
        ->assertHasNoErrors()
        ->assertSet('remoteNewOwner', '');
    // The people picker: three letters list enabled members to pick.
    $form->set('remoteNewOwner', 'jan')
        ->assertSee('Jane Doe')->assertSee('jane.doe@example.org')
        ->call('addRemoteOwner', $jane)
        ->assertSet('remoteMatches', []);
    $form->set('remoteNewOwner', 'third@example.org') // typed, not added: Save adds it
        ->set('remoteEnabled', true)
        ->call('saveRemoteAccess')
        ->assertHasNoErrors()
        ->assertSet('remoteResult', 'Saved.');

    $rows = $this->device->fresh()->remoteOwners;
    expect($rows->pluck('entra_oid')->sort()->values()->all())->toBe(collect([SS_OID, $someone, $third, $jane])->sort()->values()->all())
        ->and($rows->firstWhere('entra_oid', $jane)->only(['email', 'upn', 'mail', 'display_name']))
        ->toBe(['email' => 'jane.doe@example.org', 'upn' => 'jdoe@example.org', 'mail' => 'jane.doe@example.org', 'display_name' => 'Jane Doe'])
        ->and($this->device->fresh()->remote_enabled)->toBeTrue()
        ->and(ConsoleAudit::where('action', 'device.remote-owner.add')->count())->toBe(3)
        ->and(ConsoleAudit::where('action', 'device.remote-owner.add')->pluck('summary')->implode("\n"))->toContain('(oid '.$jane.')')
        ->and(ConsoleAudit::where('action', 'device.remote-access')->count())->toBe(1);
});

it('lets an owner added by UPN in the console in with their mail', function () {
    $this->device->remoteOwners()->delete();
    Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])
        ->set('remoteNewOwner', SS_UPN)
        ->set('remoteEnabled', true)
        ->call('saveRemoteAccess')
        ->assertHasNoErrors();

    expect($this->device->fresh()->remoteOwners()->sole()->entra_oid)->toBe(SS_OID);
    ssStart(ssJwt(['email' => SS_EMAIL]))->assertOk();
});

it('people picker lists only enabled members, matching name, mail or UPN', function () {
    $form = Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id]);

    $names = fn () => array_column($form->get('remoteMatches'), 'display_name');
    $form->set('remoteNewOwner', 'pe');
    expect($form->get('remoteMatches'))->toBe([]);
    $form->set('remoteNewOwner', 'person');
    // Staff Person is already an owner; Gone is disabled; Guest is a guest.
    expect($names())->toBe(['Other Person']);
    $form->set('remoteNewOwner', 'jdoe@');
    expect($names())->toBe(['Jane Doe']);

    $search = collect(FakeGraph::$requests)->last();
    expect(rawurldecode($search))->toContain('$search="displayName:jdoe@" OR "mail:jdoe@" OR "userPrincipalName:jdoe@"')
        ->toContain('$top=8');
});

it('refuses unknown, disabled and guest people and saves nothing', function (string $typed, string $error) {
    Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])
        ->set('remoteNewOwner', $typed)
        ->call('saveRemoteAccess')
        ->assertHasErrors('remoteNewOwner')
        ->assertSee($error);

    expect(ssKeys(Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])))->toBe([SS_OID])
        ->and(ConsoleAudit::count())->toBe(0);
})->with([
    ['nobody@example.org', 'Nobody in Entra ID is nobody@example.org'],
    ['gone@example.org', 'Gone Person is disabled in Entra ID'],
    ['guest@partner.example', 'Guest Person is a guest'],
    ['not an email', 'Nobody in Entra ID matches not an email'],
    ['a@', 'Enter a valid email address'],
]);

it('refuses a disabled or unknown object ID from the picker', function () {
    Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])
        ->call('addRemoteOwner', FakeGraph::oid('gone@example.org'))->assertHasErrors('remoteNewOwner')
        ->call('addRemoteOwner', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa')->assertHasErrors('remoteNewOwner')
        ->call('addRemoteOwner', '<script>')->assertHasErrors('remoteNewOwner');
});

it('says when Entra cannot be searched and adds nobody', function () {
    FakeGraph::$down = true;
    Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])
        ->set('remoteNewOwner', 'jane')
        ->assertHasErrors('remoteNewOwner')
        ->assertSee('cannot be searched')
        ->call('addRemoteOwner', FakeGraph::oid('jdoe@example.org'))
        ->assertSee('cannot be reached');
    expect($this->device->fresh()->remoteOwners()->count())->toBe(1);
});

it('keeps the owner list out of the browser\'s hands', function () {
    $form = Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id]);
    foreach (['remoteOwners' => [['key' => 'x', 'oid' => 'x']], 'remoteMatches' => [], 'remoteDeviceId' => 999] as $property => $value) {
        try {
            $form->set($property, $value);
            $this->fail($property.' was writable');
        } catch (\Throwable $e) {
            expect(strtolower($e->getMessage()))->toContain('locked');
        }
    }
    expect(ssKeys(Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])))->toBe([SS_OID]);
});

it('needs an owner for access', function () {
    Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])
        ->call('removeRemoteOwner', SS_OID)
        ->set('remoteEnabled', true)
        ->call('saveRemoteAccess');

    $device = $this->device->fresh();
    expect($device->remoteOwners()->count())->toBe(0)
        ->and($device->remote_enabled)->toBeFalse()
        ->and(ConsoleAudit::where('action', 'device.remote-owner.remove')->count())->toBe(1);
});

it('ends only the removed owner\'s session', function () {
    ssOwn($this->device, SS_EMAIL, 'second@example.org');
    ssStart()->assertOk();
    $mine = SelfServiceSession::sole();

    // Removing someone else leaves the connected owner alone.
    Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])
        ->call('removeRemoteOwner', FakeGraph::oid('second@example.org'))
        ->call('saveRemoteAccess');
    expect($mine->fresh()->ended_at)->toBeNull();

    $conn = AuditConnection::create(['action' => 'new', 'conn_id' => 7, 'rustdesk_id' => SS_PEER, 'from_peer' => 'web-self-'.$mine->id]);
    Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])
        ->call('removeRemoteOwner', SS_OID)
        ->call('addRemoteOwner', FakeGraph::oid('new@example.org'))
        ->call('saveRemoteAccess');

    expect($mine->fresh()->end_reason)->toBe('console_change')
        ->and($conn->fresh()->disconnect_requested_at)->not->toBeNull()
        ->and(ConsoleAudit::where('action', 'device.remote-owner.remove')->pluck('summary')->implode("\n"))
        ->toContain('second@example.org')->toContain(SS_EMAIL)->toContain('(oid '.SS_OID.')');
});

it('needs device write access to change remote access', function () {
    $viewer = User::factory()->create(['role_id' => \App\Models\Role::create([
        'name' => 'Device viewer', 'permissions' => \App\Models\Role::normalizePermissions(['device' => 'r']),
    ])->id]);
    $this->device->forceFill(['user_id' => $viewer->id])->save();

    Livewire::actingAs($viewer)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])
        ->assertSee(SS_EMAIL)
        ->call('removeRemoteOwner', SS_OID)
        ->assertForbidden();
    Livewire::actingAs($viewer)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])
        ->call('saveRemoteAccess')
        ->assertForbidden();
    Livewire::actingAs($viewer)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])
        ->set('remoteNewOwner', 'jane');
    expect($this->device->fresh()->remoteOwners()->pluck('entra_oid')->all())->toBe([SS_OID])
        ->and(collect(FakeGraph::$requests)->filter(fn ($u) => str_contains($u, 'search'))->count())->toBe(0);

    Livewire::actingAs($viewer)->test(DeviceList::class)
        ->assertDontSee('ri-home-wifi-line', false)
        ->call('openRemoteAccess', $this->device->id)
        ->assertForbidden();
});

it('opens remote access from the Devices row and suggests the Entra user of the Windows user', function () {
    $pc = Device::create(['rustdesk_id' => '555666777', 'uuid' => 'u-2', 'hostname' => 'laptop', 'username' => 'CORP\\JDoe']);
    $jane = FakeGraph::oid('jdoe@example.org');

    $list = Livewire::actingAs($this->admin)->test(DeviceList::class)
        ->assertSee('ri-home-wifi-line', false)
        ->assertSee('Remote access (My PC): on')
        ->assertSee('Remote access (My PC): off')
        ->call('openRemoteAccess', $pc->id)
        ->assertSet('remoteOpen', true)
        ->assertSee('Add Jane Doe (jane.doe@example.org)') // onPremisesSamAccountName jdoe
        ->call('addRemoteOwner', $jane)
        ->assertDontSee('Add Jane Doe')
        ->set('remoteEnabled', true)
        ->call('saveRemoteAccess')
        ->assertSet('remoteOpen', false)
        ->assertSet('bulkResult', 'Remote access for 555666777: saved.');

    expect($pc->fresh()->remoteOwners()->pluck('entra_oid')->all())->toBe([$jane])
        ->and($pc->fresh()->remoteAccessOn())->toBeTrue()
        ->and(ConsoleAudit::where('action', 'device.remote-owner.add')->where('target_id', '555666777')->count())->toBe(1);

    $list->call('openRemoteAccess', $pc->id)->call('closeRemoteAccess')->assertSet('remoteOpen', false);
});

it('suggests by UPN prefix when the on-premises account name does not match', function () {
    config(['cortendesk.self_service.owner_domain' => 'example.org']);
    $device = new Device(['username' => 'CORP\\other']);
    expect(\App\Services\RemoteOwners::suggestFor($device)['oid'])->toBe(FakeGraph::oid('other@example.org'));

    // Disabled people and people Entra does not know suggest nothing; neither does Graph down.
    expect(\App\Services\RemoteOwners::suggestFor(new Device(['username' => 'gone'])))->toBeNull()
        ->and(\App\Services\RemoteOwners::suggestFor(new Device(['username' => 'nobody'])))->toBeNull();
    FakeGraph::$down = true;
    expect(\App\Services\RemoteOwners::suggestFor(new Device(['username' => 'third'])))->toBeNull();
});

it('turns remote access off from the Devices row and ends the open session', function () {
    ssStart()->assertOk();

    Livewire::actingAs($this->admin)->test(DeviceList::class)
        ->call('openRemoteAccess', $this->device->id)
        ->set('remoteEnabled', false)
        ->call('saveRemoteAccess');

    expect($this->device->fresh()->remote_enabled)->toBeFalse()
        ->and($this->device->fresh()->remoteOwners()->pluck('entra_oid')->all())->toBe([SS_OID])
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

it('reads the Windows user for the suggestion', function (string $username, ?string $expected) {
    expect(\App\Services\RemoteOwners::windowsUser(new Device(['username' => $username])))->toBe($expected);
})->with([
    ['jdoe', 'jdoe'],
    ['CORP\\J.Doe', 'j.doe'],
    ['jdoe@corp.local', 'jdoe'],
    ['Administrator', null],
    ['', null],
    ['two words', null],
]);

it('no longer has the remote access page', function () {
    $this->actingAs($this->admin)->get('/remote-access')->assertNotFound();
});
