<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * GET /api/v1/admin/dev-lock — the unlock shortcut of the front-end developer-tools lock.
 * Needs a signed-in account (uip.auth in routes/api.php). The account must match the allow-list in config/devlock.php
 * (DEVTOOLS_ROLES / DEVTOOLS_USER_IDS / DEVTOOLS_EMAILS in .env); anyone else just receives shortcut "off",
 * so the combination is never in the public bundle and never reaches an account that is not on the list.
 */
class AdminDevLockApiController extends Controller
{
    public function show(Request $request)
    {
        $shortcut = $this->allowed($request) ? $this->shortcut() : 'off';
        $min = max(1, min(240, (int) config('devlock.unlock_min', 10)));

        return $this->apiSuccess(['shortcut' => $shortcut, 'unlock_min' => $min], 'OK')
            ->header('Cache-Control', 'no-store');
    }

    private function shortcut(): string
    {
        // "Ctrl + Y", ' ctrl+y ' or "ctrl+y" (quotes) all become ctrl+y
        $raw = strtolower(preg_replace('/[\s"\']+/', '', (string) config('devlock.shortcut', 'ctrl+shift+2')));
        // only letters, digits, "+" and function keys: nothing else can reach the page
        return preg_match('/^[a-z0-9+]{1,40}$/', $raw) ? $raw : 'off';
    }

    /** Role, id or e-mail of the signed-in account is on the allow-list. The account always comes from the verified token, never from the request. */
    private function allowed(Request $request): bool
    {
        $role = strtolower((string) $request->attributes->get('uip_role'));
        $uid  = (string) $request->attributes->get('uip_user_id');

        $roles = (array) config('devlock.roles', ['admin']);
        if (in_array('*', $roles, true) || ($role !== '' && in_array($role, $roles, true))) {
            return true;
        }

        if ($uid !== '' && in_array(strtolower($uid), (array) config('devlock.user_ids', []), true)) {
            return true;
        }

        $emails = (array) config('devlock.emails', []);
        if ($uid !== '' && $emails) {
            try {
                $email = strtolower(trim((string) DB::table('users')->where('id', $uid)->value('email')));
                if ($email !== '' && in_array($email, $emails, true)) {
                    return true;
                }
            } catch (\Throwable $e) { /* no e-mail match: not allowed */ }
        }

        return false;
    }
}
