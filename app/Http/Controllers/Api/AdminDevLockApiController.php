<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DevLock\DevLockPolicy;
use Illuminate\Http\Request;

/**
 * GET  /api/v1/admin/dev-lock        — what the signed-in account gets from the front-end developer-tools lock.
 * POST /api/v1/admin/dev-lock/event  — the browser reports "unlock" / "lock" (monitoring; only accepted from an allowed account).
 *
 * Needs a signed-in account (uip.auth in routes/api.php); the decision comes from DevLockPolicy (Admin → Developer tools lock,
 * with config/devlock.php / .env as the default). The account always comes from the verified token, never from the request.
 *
 * Response: { shortcut, unlock_min, mode: allow|open|deny, expires_in }
 *   allow : page locked, this account unlocks a tab with `shortcut` for `unlock_min` minutes
 *   open  : no lock at all until `expires_in` seconds from now (null = no end)
 *   deny  : locked, no way to unlock (shortcut is "off")
 */
class AdminDevLockApiController extends Controller
{
    public function show(Request $request)
    {
        $p = DevLockPolicy::resolve((string) $request->attributes->get('uip_role'), (string) $request->attributes->get('uip_user_id'));

        $expiresIn = null;
        if ($p['expires_at']) {
            $expiresIn = max(0, strtotime($p['expires_at']) - time());
        }

        return $this->apiSuccess([
            'shortcut'   => $p['shortcut'],
            'unlock_min' => max(1, min(240, (int) $p['unlock_min'])),
            'mode'       => $p['mode'],
            'expires_in' => $expiresIn,
        ], 'OK')->header('Cache-Control', 'no-store');
    }

    public function event(Request $request)
    {
        $uid = (int) $request->attributes->get('uip_user_id');
        $p = DevLockPolicy::resolve((string) $request->attributes->get('uip_role'), (string) $uid);
        if ($p['mode'] === 'deny') {
            return $this->apiSuccess(null, 'OK'); // nothing to record: this account cannot unlock
        }
        DevLockPolicy::recordEvent($uid, (string) $request->input('event'), $request->ip(), (string) $request->userAgent());

        return $this->apiSuccess(null, 'OK');
    }
}
