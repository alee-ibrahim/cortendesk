<?php

namespace App\Http\Middleware;

use App\Services\CloudflareAccess;
use App\Services\CloudflareAccessDenied;
use App\Services\EntraDirectory;
use App\Services\EntraUnavailable;
use App\Services\SelfService;
use App\Support\SelfServiceAudit;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every /my request: the feature must be on (else 404), and the caller must
 * carry a Cloudflare Access token that verifies (CloudflareAccess). The
 * verified email goes on the request as `self_service_email`, and the
 * person's Entra object ID as `self_service_oid`: from the token when the
 * identity provider passes it through, else looked up by that email in
 * Microsoft Graph (EntraDirectory, cached). Owners are matched by the object
 * ID only. Graph down, nobody by that email, or a disabled account: refused
 * (graph_unavailable, not_in_directory, account_disabled), audited. Nothing
 * else about the caller is trusted. No session or cookie is created.
 *
 * POSTs must also come from the public origin itself, as JSON: Access adds
 * its token to any request that carries the person's Access cookie, so a
 * form or fetch from another site would otherwise ride on it.
 */
class SelfServiceIdentity
{
    public const EMAIL = 'self_service_email';

    public const OID = 'self_service_oid';

    public function __construct(private CloudflareAccess $access, private EntraDirectory $directory) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! SelfService::enabled()) {
            abort(404);
        }

        try {
            if (SelfService::publicUrl() === '') {
                throw new CloudflareAccessDenied('not_configured');
            }
            if ($request->isMethod('POST')) {
                $origin = strtolower((string) $request->headers->get('Origin', ''));
                if ($origin === '' || ! hash_equals(SelfService::publicUrl(), $origin)) {
                    throw new CloudflareAccessDenied('bad_origin');
                }
                if (! $request->isJson()) {
                    throw new CloudflareAccessDenied('bad_content_type');
                }
            }
            $identity = $this->access->identity($request->headers->get(CloudflareAccess::HEADER));
        } catch (CloudflareAccessDenied $e) {
            SelfServiceAudit::log('self_service.denied', $request, null, null, $e->reason);

            return self::secure($request->isMethod('GET')
                ? response()->view('self-service.message', [
                    'title' => 'Access denied',
                    'message' => 'Your sign-in could not be verified. Close this tab and open the remote access page again.',
                    'icon' => 'ri-shield-cross-line',
                ], 403)
                : response()->json(['reason' => 'access_denied', 'error' => 'Access denied'], 403));
        }

        $email = $identity['email'];
        $oid = $identity['oid'];
        $reason = null;
        if ($oid === null) {
            try {
                $user = $this->directory->forSignIn($email);
                $reason = match (true) {
                    $user === null => 'not_in_directory',
                    ! $user['enabled'] => 'account_disabled',
                    default => null,
                };
                $oid = $reason === null ? $user['oid'] : null;
            } catch (EntraUnavailable) {
                $reason = 'graph_unavailable';
            }
        }
        if ($reason !== null) {
            SelfServiceAudit::log('self_service.denied', $request, $email, null, $reason);
            $unavailable = $reason === 'graph_unavailable';

            return self::secure($request->isMethod('GET')
                ? response()->view('self-service.message', [
                    'title' => $unavailable ? 'Try again shortly' : 'Not available',
                    'message' => $unavailable
                        ? 'Remote access cannot check your account right now. Try again in a few minutes.'
                        : 'Remote access is not available for '.$email.'. Contact IT.',
                    'icon' => $unavailable ? 'ri-time-line' : 'ri-forbid-line',
                ], $unavailable ? 503 : 403)
                : response()->json(['reason' => $reason, 'error' => 'Access denied'], $unavailable ? 503 : 403));
        }

        $request->attributes->set(self::EMAIL, $email);
        $request->attributes->set(self::OID, $oid);

        return self::secure($next($request));
    }

    /** Headers for every self-service answer. */
    public static function secure(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
