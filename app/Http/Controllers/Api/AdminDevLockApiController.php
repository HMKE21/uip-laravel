<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * GET /api/v1/admin/dev-lock — the unlock shortcut of the front-end developer-tools lock.
 * Admin only (uip.auth + uip.admin in routes/api.php): everybody else gets the normal 404, so the combination is never in the public bundle.
 */
class AdminDevLockApiController extends Controller
{
    public function show(Request $request)
    {
        // "Ctrl + Y", ' ctrl+y ' or "ctrl+y" (quotes) all become ctrl+y
        $raw = strtolower(preg_replace('/[\s"\']+/', '', (string) config('devlock.shortcut', 'ctrl+shift+2')));
        // only letters, digits, "+" and function keys: nothing else can reach the page
        $shortcut = preg_match('/^[a-z0-9+]{1,40}$/', $raw) ? $raw : 'off';
        $min = max(1, min(240, (int) config('devlock.unlock_min', 10)));

        return $this->apiSuccess(['shortcut' => $shortcut, 'unlock_min' => $min], 'OK')
            ->header('Cache-Control', 'no-store');
    }
}
