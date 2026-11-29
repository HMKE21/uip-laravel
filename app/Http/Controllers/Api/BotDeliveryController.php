<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuditLogService;
use App\Services\Bot\BotReportDelivery;
use App\Services\Bot\TelegramApi;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * إرسال تقارير/ملفات/صور لرقم موبايل عبر بوت الأمان على Telegram — أي مستخدم مسجّل (uip.auth)، من أي مكان في المنصة:
 *   GET    /api/v1/bot/telegram/delivery               حالة البوت + مستلميني + الحدود
 *   POST   /api/v1/bot/telegram/delivery/recipients    { phone, label? } تسجيل رقم (بيفضل "مستني التأكيد" لحد ما صاحبه يشاركه مع البوت)
 *   DELETE /api/v1/bot/telegram/delivery/recipients/{id}
 *   POST   /api/v1/bot/telegram/delivery/send          multipart: recipient_id، message?، files[] (أي نوع ملف/صورة) — أو message لوحده
 * الملف بيترفع من المتصفح (اللي المستخدم أصلًا شايفه/نزّله)، فمفيش وصول لملفات السيرفر بمسار من العميل.
 */
class BotDeliveryController extends Controller
{
    public function __construct(private BotReportDelivery $delivery, private AuditLogService $audit)
    {
    }

    private function uid(Request $r): int
    {
        return (int) $r->attributes->get('uip_user_id');
    }

    private function botInfo(): array
    {
        $username = ltrim((string) config('bot.telegram.username', ''), '@');
        $api = new TelegramApi();
        $ready = BotReportDelivery::enabled() && (bool) config('bot.telegram.enabled', true) && $api->configured() && (string) config('bot.telegram.webhook_secret', '') !== '';

        return [
            'configured' => $ready,
            'username'   => $username,
            'url'        => $username !== '' ? 'https://t.me/' . $username : null,
            'share_url'  => $username !== '' ? 'https://t.me/' . $username . '?start=deliver' : null,
        ];
    }

    public function index(Request $request)
    {
        return $this->apiSuccess([
            'bot'        => $this->botInfo(),
            'recipients' => BotReportDelivery::enabled() ? $this->delivery->list($this->uid($request)) : [],
            'limits'     => [
                'max_file_mb' => (int) config('bot.delivery.max_file_mb', 45),
                'max_files'   => (int) config('bot.delivery.max_files_per_send', 10),
            ],
        ], 'OK');
    }

    public function register(Request $request)
    {
        if (!BotReportDelivery::enabled()) {
            return $this->apiError('Report delivery is not available right now.', null, 503);
        }
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:32'],
            'label' => ['nullable', 'string', 'max:120'],
        ]);
        $uid = $this->uid($request);
        $key = 'bot-delivery-register:' . $uid;
        if (!RateLimiter::attempt($key, 20, fn () => true, 60)) {
            return $this->apiError('Too many requests. Please wait ' . RateLimiter::availableIn($key) . ' seconds and try again.', null, 429);
        }
        $res = $this->delivery->register($uid, $data['phone'], $data['label'] ?? null);
        if (!$res['ok']) {
            return $res['error'] === 'too_many'
                ? $this->apiError('You reached the maximum number of saved recipients.', null, 422)
                : $this->apiError('Enter a valid phone number with the country code, e.g. +201012345678.', null, 422);
        }
        $this->audit->record($uid, 'bot.delivery_recipient_added', 'bot_report_recipient', $res['recipient']['id'], null, null, $request->ip());

        return $this->apiSuccess([
            'recipient' => $res['recipient'],
            'bot'       => $this->botInfo(),
        ], $res['recipient']['verified'] ? 'Recipient is ready.' : 'Recipient saved. They must share their number with the bot to start receiving.', 201);
    }

    public function destroy(Request $request, $id)
    {
        $uid = $this->uid($request);
        if (!$this->delivery->remove($uid, (int) $id)) {
            return $this->apiError('Recipient not found.', null, 404);
        }
        $this->audit->record($uid, 'bot.delivery_recipient_removed', 'bot_report_recipient', (int) $id, null, null, $request->ip());

        return $this->apiSuccess(null, 'Recipient removed.');
    }

    public function send(Request $request)
    {
        if (!BotReportDelivery::enabled()) {
            return $this->apiError('Report delivery is not available right now.', null, 503);
        }
        $uid = $this->uid($request);
        $maxFiles = max(1, (int) config('bot.delivery.max_files_per_send', 10));
        $maxMb = max(1, (int) config('bot.delivery.max_file_mb', 45));
        $request->validate([
            'recipient_id' => ['required', 'integer'],
            'message'      => ['nullable', 'string', 'max:3500'],
            'files'        => ['nullable', 'array', 'max:' . $maxFiles],
            'files.*'      => ['file', 'max:' . ($maxMb * 1024)],
            'file'         => ['nullable', 'file', 'max:' . ($maxMb * 1024)],
        ]);

        $uploads = $request->file('files', []);
        $uploads = is_array($uploads) ? $uploads : [$uploads];
        if ($request->hasFile('file')) {
            $uploads[] = $request->file('file');
        }
        $uploads = array_values(array_filter($uploads, fn ($f) => $f && $f->isValid()));
        $message = trim((string) $request->input('message', ''));
        if (!$uploads && $message === '') {
            return $this->apiError('Add a message or at least one file.', null, 422);
        }

        $key = 'bot-delivery-send:' . $uid;
        if (!RateLimiter::attempt($key, max(1, (int) config('bot.delivery.rate_per_minute', 12)), fn () => true, 60)) {
            return $this->apiError('Too many requests. Please wait ' . RateLimiter::availableIn($key) . ' seconds and try again.', null, 429);
        }

        $files = [];
        foreach ($uploads as $f) {
            $name = trim((string) preg_replace('/[\x00-\x1F\x7F\\\\\/]+/u', '_', (string) $f->getClientOriginalName()));
            $files[] = [
                'path' => (string) $f->getRealPath(),
                'name' => $name !== '' ? mb_substr($name, -120) : 'file',
                'mime' => (string) $f->getClientMimeType(),
            ];
        }

        $u = DB::table('users')->where('id', $uid)->first(['full_name', 'preferred_language']);
        $res = $this->delivery->send($uid, (int) $request->input('recipient_id'), $message, $files, (string) ($u->full_name ?? 'UIPE'), (string) ($u->preferred_language ?? 'ar'));

        $this->audit->record($uid, 'bot.delivery_sent', 'bot_report_recipient', (int) $request->input('recipient_id'), null, [
            'ok' => $res['ok'], 'files' => array_map(fn ($f) => $f['name'], $files), 'sent_files' => $res['sent_files'], 'error' => $res['error'],
        ], $request->ip());

        if ($res['ok']) {
            return $this->apiSuccess(['sent_files' => $res['sent_files']], 'Sent.');
        }

        return match ($res['error']) {
            'recipient_not_found'    => $this->apiError('Recipient not found.', null, 404),
            'not_verified'           => $this->apiError('This number has not been confirmed yet. Ask the person to open the bot and tap "Share my number".', null, 409),
            'recipient_blocked_bot'  => $this->apiError('The recipient stopped the bot. Ask them to open it again and share their number.', null, 409),
            'bot_unavailable'        => $this->apiError('The Telegram bot is not available right now.', null, 503),
            default                  => $this->apiError('Some files could not be delivered: ' . implode(', ', array_slice($res['failed'], 0, 5)), null, 502),
        };
    }
}
