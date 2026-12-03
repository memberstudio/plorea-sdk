<?php

declare(strict_types=1);

namespace MemberFlow\Plorea\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Authenticates incoming Plorea webhooks.
 *
 * Real deliveries (captured from Plorea's test environment) carry no
 * Authorization header. Instead they are signed: the X-Plorea-Signature
 * header holds a base64-encoded HMAC-SHA256 of the raw request body. When
 * that header is present it is verified against the configured secret.
 *
 * During a secret rotation Plorea also sends X-Plorea-Signature-Next: the
 * same HMAC under the next secret (API spec 0.31; no rotation observed yet).
 * A delivery passes when either header verifies against the configured
 * secret, so the app can switch PLOREA_WEBHOOK_SECRET to the new secret at
 * any point during the rotation without dropping a delivery.
 *
 * A request without a signature header is rejected. Plorea never sends the
 * secret itself (no Authorization header, stated 2026-12-03), so there is no
 * other way in. Requests are also rejected when no secret is configured, so
 * the endpoint fails closed until webhooks are fully set up.
 *
 * Setting plorea.webhooks.verify to false skips authentication entirely —
 * a non-production stopgap for environments that don't have the signing
 * secret from Plorea yet.
 */
class AuthenticateWebhook
{
    public function __construct(protected Repository $config) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->config->get('plorea.webhooks.verify', true) === false) {
            return $next($request);
        }

        $secret = $this->config->get('plorea.webhooks.secret');

        if (! is_string($secret) || $secret === '') {
            throw new AccessDeniedHttpException(
                'Plorea webhooks require a configured secret (PLOREA_WEBHOOK_SECRET).',
            );
        }

        $signature = (string) $request->header('X-Plorea-Signature', '');
        $nextSignature = (string) $request->header('X-Plorea-Signature-Next', '');

        if ($signature === '' && $nextSignature === '') {
            throw new AccessDeniedHttpException('Missing Plorea webhook signature.');
        }

        $valid = ($signature !== '' && $this->signatureIsValid($request, $secret, $signature))
            || ($nextSignature !== '' && $this->signatureIsValid($request, $secret, $nextSignature));

        if (! $valid) {
            throw new AccessDeniedHttpException('Invalid Plorea webhook signature.');
        }

        return $next($request);
    }

    /**
     * Whether the X-Plorea-Signature header matches a base64-encoded
     * HMAC-SHA256 of the raw request body, keyed with the webhook secret.
     */
    protected function signatureIsValid(Request $request, string $secret, string $signature): bool
    {
        $expected = base64_encode(hash_hmac('sha256', (string) $request->getContent(), $secret, true));

        return hash_equals($expected, $signature);
    }
}
