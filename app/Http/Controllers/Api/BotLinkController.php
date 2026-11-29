<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuditLogService;
use App\Services\Bot\BotAccountLinker;
use App\Services\Bot\TelegramApi;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * ربط حساب الموقع ببوت المحادثة العام على Telegram — أي مستخدم مسجّل (uip.auth):
 *   POST /api/v1/bot/telegram/link-code   يطلع كود لمرة واحدة + رابط مباشر t.me/<bot>?start=<CODE>
 *   GET  /api/v1/bot/telegram/linked      حالة البوت + المحادثات المربوطة بالحساب
 *   POST /api/v1/bot/telegram/unlink      { session_id? } يفك ربط محادثة (أو كل المحادثات)
 */
class BotLinkController extends Controller
{
    public function __construct(private BotAccountLinker $linker, private AuditLogService $audit)
    {
    }

    private function uid(Request $r): int
    {
        return (int) $r->attributes->get('uip_user_id');
    }

    private function botInfo(): array
    {
        $username = ltrim((string) config('bot.chat_bot.username', ''), '@');

        return [
            'configured' => TelegramApi::forChat()->configured() && (string) config('bot.chat_bot.webhook_secret', '') !== '' && (bool) config('bot.chat_bot.enabled', true),
            'username'   => $username,
            'url'        => $username !== '' ? 'https://t.me/' . $username : null,
        ];
    }

    public function linkCode(Request $request)
    {
        $info = $this->botInfo();
        if (!$info['configured']) {
            return $this->apiError('The Telegram assistant is not available right now.', null, 503);
        }
        $uid = $this->uid($request);
        $key = 'bot-link-code:' . $uid;
        if (!RateLimiter::attempt($key, 5, fn () => true, 60)) {
            return $this->apiError('Too many requests. Please wait a moment.', ['retry_after' => RateLimiter::availableIn($key)], 429);
        }
        $c = $this->linker->issueCode($uid, BotAccountLinker::PURPOSE_CHAT);
        $this->audit->record($uid, 'bot.chat_link_code_issued', 'bot', null, null, null, $request->ip());

        return $this->apiSuccess([
            'code'               => $c['code'],
            'expires_in_minutes' => $c['expires_in_minutes'],
            'bot_username'       => $info['username'],
            'deep_link'          => $info['url'] ? $info['url'] . '?start=' . $c['code'] : null,
            'instruction'        => 'Open the bot on Telegram and send: /link ' . $c['code'],
        ], 'Link code created.');
    }

    public function linked(Request $request)
    {
        return $this->apiSuccess(['bot' => $this->botInfo(), 'chats' => $this->linker->linkedChats($this->uid($request))], 'OK');
    }

    public function unlink(Request $request)
    {
        $uid = $this->uid($request);
        $sid = $request->input('session_id');
        $n = $this->linker->unlinkUser($uid, $sid !== null ? (int) $sid : null);
        $this->audit->record($uid, 'bot.chat_unlinked', 'bot', null, null, ['count' => $n], $request->ip());

        return $this->apiSuccess(['unlinked' => $n], 'OK');
    }
}
