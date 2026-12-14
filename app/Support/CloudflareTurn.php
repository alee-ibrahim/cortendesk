<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Short-lived TURN credentials from Cloudflare Realtime TURN, minted per page
 * load for the browser (console web client and self-service /my).
 *
 * Why: a device behind a NAT whose mapping depends on the destination (for
 * example an outbound pool that picks a public address per destination)
 * advertises server-reflexive candidates that a browser elsewhere cannot use,
 * and a browser behind a symmetric NAT (carrier NAT, VPNs such as WARP) cannot
 * be reached either. A relay candidate on the browser side lets those sessions
 * run over WebRTC through Cloudflare instead of the console's TCP relay.
 *
 * The TURN key secret stays on the server. Each credential expires after the
 * TTL it was minted with, so a page that leaks one leaks hours of relay, not a
 * standing account; share links never get one.
 */
final class CloudflareTurn
{
    public const ENDPOINT = 'https://rtc.live.cloudflare.com/v1/turn/keys/%s/credentials/generate-ice-servers';

    /** Smallest and largest TTL we ask for, in seconds. */
    public const MIN_TTL = 300;

    public const MAX_TTL = 172800;

    public static function enabled(): bool
    {
        return self::keyId() !== '' && self::token() !== '';
    }

    /**
     * The `ice-servers` entries for one fresh credential (TURN over UDP 3478
     * and TURN over TLS 443, for networks that pass no UDP), or [] when TURN
     * is not configured or Cloudflare does not answer: the session then runs
     * as it would without TURN.
     *
     * @return array<int,string>
     */
    public static function entries(int $ttl): array
    {
        if (! self::enabled()) {
            return [];
        }
        $ttl = max(self::MIN_TTL, min(self::MAX_TTL, $ttl));
        try {
            $response = Http::withToken(self::token())
                ->acceptJson()
                ->connectTimeout(2)
                ->timeout(4)
                ->post(sprintf(self::ENDPOINT, rawurlencode(self::keyId())), ['ttl' => $ttl]);
        } catch (Throwable $e) {
            Log::warning('Cloudflare TURN: credential request failed', ['error' => $e->getMessage()]);

            return [];
        }
        if (! $response->successful()) {
            Log::warning('Cloudflare TURN: credential request refused', ['status' => $response->status()]);

            return [];
        }

        return self::fromResponse((array) $response->json());
    }

    /**
     * @param  array<string,mixed>  $body  the generate-ice-servers answer
     * @return array<int,string>
     */
    public static function fromResponse(array $body): array
    {
        foreach ((array) ($body['iceServers'] ?? []) as $server) {
            if (! is_array($server)) {
                continue;
            }
            $user = (string) ($server['username'] ?? '');
            $pass = (string) ($server['credential'] ?? '');
            $urls = (array) ($server['urls'] ?? []);
            if ($user === '' || $pass === '' || $urls === []) {
                continue;
            }
            $host = self::turnHost($urls);
            if ($host === null) {
                continue;
            }
            $auth = rawurlencode($user).':'.rawurlencode($pass).'@'.$host;

            return ["turn://{$auth}:3478", "turns://{$auth}:443"];
        }

        return [];
    }

    /** @param  array<int,mixed>  $urls */
    private static function turnHost(array $urls): ?string
    {
        foreach ($urls as $url) {
            if (is_string($url) && preg_match('~^turns?:([a-z0-9.-]+)(?::\d+)?(?:\?.*)?$~i', $url, $m)) {
                return strtolower($m[1]);
            }
        }

        return null;
    }

    private static function keyId(): string
    {
        return trim((string) config('cortendesk.cf_turn.key_id', ''));
    }

    private static function token(): string
    {
        return trim((string) config('cortendesk.cf_turn.key_token', ''));
    }
}
