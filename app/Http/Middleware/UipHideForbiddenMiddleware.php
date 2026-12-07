<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "No access" must look like "does not exist".
 *
 * A signed-in person who calls an endpoint that belongs to another role (e.g. a student calling /api/v1/admin/...,
 * or any controller that answers "Admins only." / "للمسؤولين فقط") used to get 403 — which proves the endpoint exists.
 * This middleware turns such plain role refusals into the same 404 an unknown address gets.
 *
 * What it does NOT touch (the page needs the real status to react):
 *   - any 403 that carries `errors.code` (permission_denied, password_change_required, staff_account_inactive,
 *     device_blocked, anonymizer_blocked, mfa_required, maintenance_mode …) — those are actionable states, not role walls;
 *   - 403s before sign-in (network / device / IP blocks run earlier and the request is not authenticated yet).
 *
 * Registered with ->api(append: …) so it sits INSIDE UipResponseEncryptionMiddleware and still sees the readable JSON.
 */
class UipHideForbiddenMiddleware
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        if ($response->getStatusCode() !== 403 || !$request->attributes->get('uip_user_id')) {
            return $response;
        }

        $body = $response instanceof JsonResponse
            ? $response->getData(true)
            : json_decode((string) $response->getContent(), true);

        // Not a JSON envelope (or a structured refusal with a code) => leave as is.
        if (!is_array($body) || !empty($body['errors']['code'])) {
            return $response;
        }

        return self::notFound();
    }

    /** The same envelope the app uses everywhere, with the generic not-found text. */
    public static function notFound(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Not found.',
            'data'    => null,
            'errors'  => null,
            'meta'    => (object) [],
        ], 404);
    }
}
