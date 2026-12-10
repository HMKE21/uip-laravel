<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Realtime\RealtimeCredentials;
use Illuminate\Http\Request;

/**
 * POST /api/v1/realtime/auth — the Pusher-protocol handshake for the person's
 * own private channel (private-App.Models.User.{id}). Echo posts socket_id +
 * channel_name; we answer with the signature only if the channel is theirs.
 * Optional 'provider' (reverb|pusher) = the socket the browser is connected to; omitted = reverb.
 * Signing lives in RealtimeCredentials (HMAC-SHA256 with that provider's secret).
 */
class RealtimeAuthController extends Controller
{
    public function auth(Request $request)
    {
        $uid = (int) $request->attributes->get('uip_user_id');
        $socketId = (string) $request->input('socket_id', '');
        $channel = (string) $request->input('channel_name', '');

        // قناتين بس: قناة الشخص نفسه، وقناة المنشورات العامة المشتركة (ids بس — شوف PostsPing).
        // الاسم لازم يشيل بادئة العميل الحالي (t5.) — فمستخدم 5 عند عميل مينفعش يدخل قناة مستخدم 5 عند عميل تاني.
        $p = \App\Services\Tenancy\TenantContext::channelPrefix();
        $allowed = $channel === 'private-' . $p . 'App.Models.User.' . $uid || $channel === 'private-' . $p . 'posts.feed';
        if (!$uid || !preg_match('/^\d+\.\d+$/', $socketId) || !$allowed) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        try {
            $provider = RealtimeCredentials::signingProvider((string) $request->input('provider', ''));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(RealtimeCredentials::sign($provider, $socketId, $channel));
    }
}
