<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

/**
 * Microsoft Entra ID users, read app-only through Microsoft Graph, for the
 * self-service page (/my, docs/self-service-remote.md). Owners are matched by
 * Entra object ID: an email is only how a person is looked up, because the
 * same person signs in with their mail (ali.ibrahim@...) in one place and
 * their UPN (ali@...) in another.
 *
 * Credentials (client credentials grant, application permission User.Read.All
 * with admin consent): CORTENDESK_GRAPH_TENANT / _CLIENT_ID / _CLIENT_SECRET,
 * else the console's own Entra SSO app (the OIDC settings: tenant from the
 * login.microsoftonline.com discovery URL, client ID, stored secret).
 *
 * A user is returned as
 *   ['oid', 'upn', 'mail', 'display_name', 'enabled' (bool), 'member' (bool)].
 * Not found is null; any other failure throws EntraUnavailable.
 */
class EntraDirectory
{
    public const GRAPH = 'https://graph.microsoft.com/v1.0';

    public const LOGIN = 'https://login.microsoftonline.com';

    /** How long a sign-in email -> user answer is kept (seconds). */
    public const SIGN_IN_TTL = 600;

    /** A sign-in email Entra does not know is asked again after this. */
    public const NOT_FOUND_TTL = 60;

    private const SELECT = 'id,displayName,userPrincipalName,mail,accountEnabled,userType';

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    /** @return array{tenant: string, client_id: string, client_secret: string}|null */
    public function credentials(): ?array
    {
        $tenant = trim((string) config('cortendesk.self_service.graph.tenant', ''));
        $clientId = trim((string) config('cortendesk.self_service.graph.client_id', ''));
        $secret = (string) config('cortendesk.self_service.graph.client_secret', '');

        if ($tenant === '' || $clientId === '' || $secret === '') {
            // The console's own SSO app, when it is Entra ID.
            $discovery = trim((string) Setting::get('oidc_discovery_url', ''));
            if (! preg_match('~^https://login\.microsoftonline\.com/([A-Za-z0-9.-]+)/~', $discovery, $m)) {
                return null;
            }
            $tenant = $tenant !== '' ? $tenant : $m[1];
            $clientId = $clientId !== '' ? $clientId : trim((string) Setting::get('oidc_client_id', ''));
            if ($secret === '') {
                $stored = (string) Setting::get('oidc_client_secret', '');
                try {
                    $secret = $stored === '' ? '' : (string) Crypt::decryptString($stored);
                } catch (\Throwable) {
                    $secret = $stored;
                }
            }
        }

        if (! preg_match('/^[A-Za-z0-9.-]{1,253}$/', $tenant) || $clientId === '' || $secret === '') {
            return null;
        }

        return ['tenant' => strtolower($tenant), 'client_id' => $clientId, 'client_secret' => $secret];
    }

    public function configured(): bool
    {
        return $this->credentials() !== null;
    }

    public static function isOid(?string $value): bool
    {
        return is_string($value) && preg_match(self::UUID, strtolower($value)) === 1;
    }

    /** A user by object ID, or null. */
    public function user(string $oid): ?array
    {
        $oid = strtolower(trim($oid));
        if (! self::isOid($oid)) {
            return null;
        }

        return $this->one($this->get('/users/'.$oid, ['$select' => self::SELECT]));
    }

    /**
     * A user by UPN, mail or any SMTP alias (proxyAddresses), or by object ID.
     * Null when Entra has nobody by that name.
     */
    public function find(string $identifier): ?array
    {
        $identifier = mb_strtolower(trim($identifier));
        if (self::isOid($identifier)) {
            return $this->user($identifier);
        }
        if (strlen($identifier) > 254 || filter_var($identifier, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }
        $quoted = self::quote($identifier);

        return $this->one($this->get('/users/'.rawurlencode($identifier), ['$select' => self::SELECT]))
            ?? $this->first($this->get('/users', ['$filter' => "mail eq $quoted", '$select' => self::SELECT, '$top' => '2']))
            ?? $this->first($this->get('/users', [
                '$filter' => 'proxyAddresses/any(p:p eq '.self::quote('smtp:'.$identifier).')',
                '$select' => self::SELECT, '$top' => '2', '$count' => 'true',
            ], advanced: true));
    }

    /**
     * The user a verified sign-in email belongs to, cached SIGN_IN_TTL
     * (not found: NOT_FOUND_TTL). Failures are not cached.
     */
    public function forSignIn(string $email): ?array
    {
        $key = 'cortendesk:entra:sign-in:'.sha1(mb_strtolower(trim($email)));
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached['user'] ?? null;
        }
        $user = $this->find($email);
        Cache::put($key, ['user' => $user], $user ? self::SIGN_IN_TTL : self::NOT_FOUND_TTL);

        return $user;
    }

    /**
     * People picker: enabled member users whose name, mail or UPN starts with
     * the words typed. At most $top.
     *
     * @return list<array<string, mixed>>
     */
    public function search(string $term, int $top = 8): array
    {
        // $search takes "property:words"; quotes and backslashes would end the phrase.
        $term = trim(preg_replace('/\s+/', ' ', str_replace(['"', '\\'], ' ', $term)));
        if (mb_strlen($term) < 3) {
            return [];
        }
        $term = mb_substr($term, 0, 64);
        $search = '"displayName:'.$term.'" OR "mail:'.$term.'" OR "userPrincipalName:'.$term.'"';

        $json = $this->get('/users', [
            '$search' => $search,
            '$filter' => "accountEnabled eq true and userType eq 'Member'",
            '$select' => self::SELECT,
            '$top' => (string) max(1, min(25, $top)),
            '$count' => 'true',
        ], advanced: true);

        $users = array_values(array_filter(
            array_map(fn ($u) => is_array($u) ? self::shape($u) : null, (array) ($json['value'] ?? [])),
            fn ($u) => $u !== null && $u['enabled'] && $u['member'],
        ));
        usort($users, fn ($a, $b) => strcasecmp((string) $a['display_name'], (string) $b['display_name']));

        return $users;
    }

    /** An enabled member user by on-premises sAMAccountName (the Windows user), or null. */
    public function bySamAccountName(string $sam): ?array
    {
        $sam = mb_strtolower(trim($sam));
        if (! preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/', $sam)) {
            return null;
        }
        $user = $this->first($this->get('/users', [
            '$filter' => 'onPremisesSamAccountName eq '.self::quote($sam),
            '$select' => self::SELECT, '$top' => '2', '$count' => 'true',
        ], advanced: true));

        return $user && $user['enabled'] && $user['member'] ? $user : null;
    }

    /** OData string literal. */
    private static function quote(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }

    /** @return array<string, mixed>|null */
    public static function shape(array $u): ?array
    {
        $oid = strtolower((string) ($u['id'] ?? ''));
        if (! self::isOid($oid)) {
            return null;
        }

        return [
            'oid' => $oid,
            'upn' => mb_strtolower((string) ($u['userPrincipalName'] ?? '')) ?: null,
            'mail' => mb_strtolower((string) ($u['mail'] ?? '')) ?: null,
            'display_name' => trim((string) ($u['displayName'] ?? '')) ?: null,
            'enabled' => ($u['accountEnabled'] ?? false) === true,
            'member' => strcasecmp((string) ($u['userType'] ?? 'Member'), 'Member') === 0,
        ];
    }

    private function one(?array $json): ?array
    {
        return $json === null ? null : self::shape($json);
    }

    /** The only match, or null when there is none (or, ambiguously, several). */
    private function first(?array $json): ?array
    {
        $value = (array) ($json['value'] ?? []);

        return count($value) === 1 && is_array($value[0]) ? self::shape($value[0]) : null;
    }

    /**
     * GET a Graph path. Null on 404 (and 400 for a lookup by UPN that is not
     * one); throws on every other failure.
     */
    private function get(string $path, array $query, bool $advanced = false): ?array
    {
        $url = self::GRAPH.$path.'?'.implode('&', array_map(
            fn ($k, $v) => $k.'='.rawurlencode((string) $v),
            array_keys($query), $query,
        ));

        $response = $this->send($url, $advanced);
        if ($response->status() === 401) {
            // A stale or revoked token: once more with a fresh one.
            $this->forgetToken();
            $response = $this->send($url, $advanced);
        }
        if ($response->status() === 404 || ($response->status() === 400 && str_starts_with($path, '/users/'))) {
            return null;
        }
        if (! $response->successful() || ! is_array($response->json())) {
            throw new EntraUnavailable('graph_http_'.$response->status());
        }

        return $response->json();
    }

    private function send(string $url, bool $advanced): Response
    {
        try {
            return Http::timeout(8)->connectTimeout(4)->acceptJson()->withoutRedirecting()
                ->withToken($this->token())
                ->withHeaders($advanced ? ['ConsistencyLevel' => 'eventual'] : [])
                ->get($url);
        } catch (EntraUnavailable $e) {
            throw $e;
        } catch (\Throwable) {
            throw new EntraUnavailable('graph_unreachable');
        }
    }

    private function tokenKey(array $c): string
    {
        return 'cortendesk:entra:token:'.sha1($c['tenant'].'|'.$c['client_id'].'|'.$c['client_secret']);
    }

    private function forgetToken(): void
    {
        if ($c = $this->credentials()) {
            Cache::forget($this->tokenKey($c));
        }
    }

    private function token(): string
    {
        $c = $this->credentials();
        if ($c === null) {
            throw new EntraUnavailable('graph_not_configured');
        }
        $key = $this->tokenKey($c);
        $cached = Cache::get($key);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        try {
            $response = Http::asForm()->timeout(8)->connectTimeout(4)->acceptJson()->withoutRedirecting()
                ->post(self::LOGIN.'/'.rawurlencode($c['tenant']).'/oauth2/v2.0/token', [
                    'grant_type' => 'client_credentials',
                    'client_id' => $c['client_id'],
                    'client_secret' => $c['client_secret'],
                    'scope' => 'https://graph.microsoft.com/.default',
                ]);
        } catch (\Throwable) {
            throw new EntraUnavailable('token_unreachable');
        }
        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new EntraUnavailable('token_http_'.$response->status());
        }
        $ttl = max(60, (int) $response->json('expires_in', 3600) - 300);
        Cache::put($key, $token, $ttl);

        return $token;
    }
}
