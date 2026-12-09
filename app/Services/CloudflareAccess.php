<?php

namespace App\Services;

use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\SignatureInvalidException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Who is asking, for the self-service page (/my): the email in the
 * Cloudflare Access application token, and nothing else.
 *
 * Cloudflare Access sends the token in the Cf-Access-Jwt-Assertion header on
 * every request it lets through. It is verified here on every request:
 *
 *  - the header names RS256 and a key id; nothing else is accepted, whatever
 *    the token says (the header is the attacker-controlled half);
 *  - the signature, against that key from the team's own certs endpoint
 *    (https://<team>.cloudflareaccess.com/cdn-cgi/access/certs), cached and
 *    refetched when an unknown key id shows up (key rotation), at most once
 *    every REFRESH_SECONDS so forged key ids cannot hammer Cloudflare;
 *  - exp (required), nbf and iat, with LEEWAY seconds of clock skew;
 *  - iss is exactly the team domain, aud contains the configured AUD tag;
 *  - an email is present (service tokens have none and are refused).
 *
 * The Cf-Access-Authenticated-User-Email header and the CF_Authorization
 * cookie are never read. Any failure, a missing setting or an unreachable
 * certs endpoint included, refuses: it fails closed.
 */
class CloudflareAccess
{
    public const HEADER = 'Cf-Access-Jwt-Assertion';

    public const LEEWAY = 10;

    public const KEYS_TTL = 3600;

    public const REFRESH_SECONDS = 30;

    public const MAX_TOKEN_BYTES = 8192;

    public static function team(): string
    {
        return (string) config('cortendesk.self_service.access_team');
    }

    public static function audience(): string
    {
        return (string) config('cortendesk.self_service.access_aud');
    }

    /** A team name is one DNS label; anything else could point the certs fetch elsewhere. */
    public static function configured(): bool
    {
        return (bool) preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', self::team())
            && self::audience() !== '';
    }

    public static function issuer(): string
    {
        return 'https://'.self::team().'.cloudflareaccess.com';
    }

    public static function certsUrl(): string
    {
        return self::issuer().'/cdn-cgi/access/certs';
    }

    /**
     * The verified, lowercased email of the person this token was issued to.
     *
     * @throws CloudflareAccessDenied with a short reason code
     */
    public function verify(?string $token): string
    {
        return $this->identity($token)['email'];
    }

    /**
     * The verified email and, when the identity provider passes it through
     * (an `oid` claim in the token's `custom` claims, configured on the Access
     * identity provider), the Entra object ID; else oid is null.
     *
     * @return array{email: string, oid: ?string}
     *
     * @throws CloudflareAccessDenied with a short reason code
     */
    public function identity(?string $token): array
    {
        if (! self::configured()) {
            throw new CloudflareAccessDenied('not_configured');
        }
        $token = trim((string) $token);
        if ($token === '') {
            throw new CloudflareAccessDenied('missing_token');
        }
        if (strlen($token) > self::MAX_TOKEN_BYTES || substr_count($token, '.') !== 2) {
            throw new CloudflareAccessDenied('malformed_token');
        }

        $header = json_decode((string) JWT::urlsafeB64Decode(explode('.', $token, 2)[0]), true);
        if (! is_array($header)) {
            throw new CloudflareAccessDenied('malformed_token');
        }
        if (($header['alg'] ?? null) !== 'RS256') {
            throw new CloudflareAccessDenied('bad_algorithm');
        }
        $kid = $header['kid'] ?? null;
        if (! is_string($kid) || $kid === '' || strlen($kid) > 200) {
            throw new CloudflareAccessDenied('malformed_token');
        }

        $jwk = $this->key($kid);
        if ($jwk === null) {
            throw new CloudflareAccessDenied('unknown_key');
        }

        try {
            $key = JWK::parseKey($jwk, 'RS256');
            if ($key === null) {
                throw new CloudflareAccessDenied('unknown_key');
            }
            JWT::$leeway = self::LEEWAY;
            $claims = (array) JWT::decode($token, $key);
        } catch (CloudflareAccessDenied $e) {
            throw $e;
        } catch (ExpiredException) {
            throw new CloudflareAccessDenied('expired');
        } catch (BeforeValidException) {
            throw new CloudflareAccessDenied('not_yet_valid');
        } catch (SignatureInvalidException) {
            throw new CloudflareAccessDenied('bad_signature');
        } catch (\Throwable) {
            throw new CloudflareAccessDenied('invalid_token');
        }

        // php-jwt checks exp only when present: a token without one never ends.
        if (! isset($claims['exp']) || ! is_numeric($claims['exp'])) {
            throw new CloudflareAccessDenied('no_expiry');
        }
        if (! is_string($claims['iss'] ?? null) || ! hash_equals(self::issuer(), $claims['iss'])) {
            throw new CloudflareAccessDenied('wrong_issuer');
        }
        $aud = $claims['aud'] ?? null;
        $audiences = is_array($aud) ? $aud : [$aud];
        $match = false;
        foreach ($audiences as $value) {
            if (is_string($value) && hash_equals(self::audience(), $value)) {
                $match = true;
            }
        }
        if (! $match) {
            throw new CloudflareAccessDenied('wrong_audience');
        }
        if (isset($claims['type']) && $claims['type'] !== 'app') {
            throw new CloudflareAccessDenied('wrong_token_type');
        }

        $email = $claims['email'] ?? null;
        if (! is_string($email) || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new CloudflareAccessDenied('no_email');
        }

        $custom = $claims['custom'] ?? null;
        $custom = is_object($custom) ? (array) $custom : (is_array($custom) ? $custom : []);
        $oid = $custom['oid'] ?? null;
        $oid = is_string($oid) && EntraDirectory::isOid($oid) ? strtolower($oid) : null;

        return ['email' => mb_strtolower($email), 'oid' => $oid];
    }

    /**
     * The JWK for $kid: from the cache, else from a fresh fetch of the certs
     * (rate limited). Null when the team does not publish it.
     *
     * @return array<string, mixed>|null
     */
    private function key(string $kid): ?array
    {
        $cacheKey = 'cortendesk:cf-access:certs:'.self::team();
        $keys = Cache::get($cacheKey);

        if (! is_array($keys) || ! isset($keys[$kid])) {
            if (! Cache::add($cacheKey.':refresh', 1, self::REFRESH_SECONDS) && is_array($keys)) {
                return null;
            }
            $fresh = $this->fetchKeys();
            if ($fresh === null) {
                return is_array($keys) ? ($keys[$kid] ?? null) : null;
            }
            Cache::put($cacheKey, $fresh, self::KEYS_TTL);
            $keys = $fresh;
        }

        return $keys[$kid] ?? null;
    }

    /**
     * The team's RSA signing keys by key id, or null when they cannot be
     * fetched.
     *
     * @return array<string, array<string, mixed>>|null
     */
    private function fetchKeys(): ?array
    {
        try {
            $response = Http::timeout(5)->connectTimeout(3)->acceptJson()
                ->withoutRedirecting()->get(self::certsUrl());
        } catch (\Throwable) {
            return null;
        }
        if (! $response->successful() || ! is_array($response->json('keys'))) {
            return null;
        }

        $keys = [];
        foreach ($response->json('keys') as $jwk) {
            if (! is_array($jwk) || ($jwk['kty'] ?? null) !== 'RSA' || ! is_string($jwk['kid'] ?? null)
                || ! is_string($jwk['n'] ?? null) || ! is_string($jwk['e'] ?? null)) {
                continue;
            }
            if (isset($jwk['alg']) && $jwk['alg'] !== 'RS256') {
                continue;
            }
            if (isset($jwk['use']) && $jwk['use'] !== 'sig') {
                continue;
            }
            $keys[$jwk['kid']] = ['kty' => 'RSA', 'kid' => $jwk['kid'], 'n' => $jwk['n'], 'e' => $jwk['e'], 'alg' => 'RS256'];
        }

        return $keys === [] ? null : $keys;
    }
}
