<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * يطابق app/Middleware/AdminMiddleware.php القديمة. لازم يتحط بعد
 * uip.auth في نفس المجموعة (محتاج uip_role اللي uip.auth بتحطها في
 * $request->attributes — شوف bootstrap/app.php).
 */
class UipAdminMiddleware
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->attributes->get('uip_role') !== 'admin') {
            // Not an admin: the endpoint must look like it does not exist (404), not like a protected one (403).
            return UipHideForbiddenMiddleware::notFound();
        }

        return $next($request);
    }
}
