<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BotMessage;
use App\Models\BotSession;
use App\Services\Bot\BotBrainService;
use App\Services\Bot\BotTopicCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * شات الموقع (الويدجت العائمة / صفحة المساعد) — /api/v1/bot/*
 * عام (زوار + مسجّلين): uip.auth.optional. لو فيه Bearer صالح البوت بيعرف دور المستخدم وبيرد حسب صلاحياته.
 * الجلسة بتتعرّف بـ session_id (UUID بيتولد هنا ويتخزّن عند الفرونت). محتوى الأمان الداخلي مش بيتعرض لغير أدوار الأمان.
 */
class BotChatController extends Controller
{
    public function __construct(private BotBrainService $brain)
    {
    }

    /**
     * فحوصات مشتركة بين /chat و /chat/stream: البوت شغّال، الرسالة صالحة، الجلسة، حد الاستخدام.
     *
     * @return array{0:?\Symfony\Component\HttpFoundation\Response,1:?BotSession,2:string} [ردّ خطأ جاهز | null, الجلسة, الرسالة]
     */
    private function prepare(Request $request): array
    {
        if (!config('bot.enabled', true)) {
            return [$this->apiError('The assistant is currently unavailable.', null, 503), null, ''];
        }
        $message = trim((string) $request->input('message', ''));
        if ($message === '' || mb_strlen($message) > 4000) {
            return [$this->apiError('message is required (max 4000 characters).', null, 422), null, ''];
        }

        $session = $this->resolveSession($request, true);
        $key = 'bot-web:' . $session->id . '|' . $request->ip();
        $limit = (int) config('bot.rate_limit_web', 20);
        if (!RateLimiter::attempt($key, $limit, fn () => true, 60)) {
            return [$this->apiError('Too many messages. Please wait a moment.', ['retry_after' => RateLimiter::availableIn($key)], 429), null, ''];
        }
        if (in_array($request->input('language'), ['ar', 'en'], true) && !$session->wasRecentlyCreated) {
            $session->language = (string) $request->input('language');
        }

        return [null, $session, $message];
    }

    /** @param array<string,mixed> $res @return array<string,mixed> */
    private function payload(BotSession $session, array $res): array
    {
        return [
            'session_id'  => $session->uuid,
            'reply'       => $res['text'],
            'language'    => $res['language'],
            'source'      => $res['source'],
            'confidence'  => $res['confidence'],
            'message_id'  => $res['message_id'],
            'suggestions' => $res['suggestions'],
            'links'       => $res['links'],
        ];
    }

    /** POST /api/v1/bot/chat  { message, session_id?, language? } */
    public function chat(Request $request)
    {
        [$err, $session, $message] = $this->prepare($request);
        if ($err !== null) {
            return $err;
        }

        try {
            $res = $this->brain->reply($message, $session);
        } catch (\Throwable $e) {
            report($e);

            return $this->apiError('The assistant had a problem. Please try again.', null, 500);
        }

        return $this->apiSuccess($this->payload($session, $res), 'OK');
    }

    /**
     * POST /api/v1/bot/chat/stream — نفس /chat بس SSE (data: {json}\n\n):
     *   {type:"token", delta}  أجزاء رد الـ LLM أول بأول (مش بتتبعت لو الرد جاهز من القاعدة)
     *   {type:"done", data}    نفس data بتاعة /chat بالظبط (الرد النهائي المنضّف)
     *   {type:"error", message}
     * فحوصات الخطأ قبل البدء بترجّع JSON عادي بنفس أكواد /chat.
     */
    public function chatStream(Request $request)
    {
        [$err, $session, $message] = $this->prepare($request);
        if ($err !== null) {
            return $err;
        }
        $brain = $this->brain;

        return response()->stream(function () use ($brain, $session, $message) {
            @set_time_limit(0);
            while (ob_get_level() > 0) {
                @ob_end_flush(); // أي output buffering بيمنع الـ flush لحظة بلحظة
            }
            $send = function (array $payload): void {
                echo 'data: ' . json_encode($payload, JSON_UNESCAPED_UNICODE) . "\n\n";
                @flush();
            };
            try {
                $res = $brain->reply($message, $session, fn (string $delta) => $send(['type' => 'token', 'delta' => $delta]));
                $send(['type' => 'done', 'data' => $this->payload($session, $res)]);
            } catch (\Throwable $e) {
                report($e);
                $send(['type' => 'error', 'message' => 'The assistant had a problem. Please try again.']);
            }
        }, 200, [
            'Content-Type'      => 'text/event-stream; charset=UTF-8',
            'Cache-Control'     => 'no-cache',
            'X-Accel-Buffering' => 'no',
            'Connection'        => 'keep-alive',
        ]);
    }

    /** GET /api/v1/bot/welcome?lang=ar|en */
    public function welcome(Request $request)
    {
        $lang = $request->query('lang') === 'en' ? 'en' : 'ar';
        $name = (string) config('bot.name', 'UIPE Assistant');

        return $this->apiSuccess([
            'name'        => $name,
            'language'    => $lang,
            'greeting'    => $lang === 'ar'
                ? "أهلًا بك! 👋 أنا {$name}. اسألني عن المنصة أو المشاريع أو الامتحانات أو حسابك أو أي شيء آخر — بالعربية أو الإنجليزية."
                : "Hi! 👋 I'm {$name}. Ask me about the platform, projects, exams, your account — anything, in Arabic or English.",
            'suggestions' => $this->brain->defaultSuggestions($lang),
            'enabled'     => (bool) config('bot.enabled', true),
        ], 'OK');
    }

    /** GET /api/v1/bot/topics?lang=ar|en[&category=key&page=0] — تصنيفات المواضيع، أو مواضيع تصنيف (مفلترة بدور المستخدم). */
    public function topics(Request $request, BotTopicCatalog $catalog)
    {
        $lang = $request->query('lang') === 'en' ? 'en' : 'ar';
        $role = $request->attributes->get('uip_role') ?: null;
        $cat = (string) $request->query('category', '');
        if ($cat === '') {
            $out = array_map(fn ($c) => ['key' => $c['key'], 'label' => $lang === 'ar' ? $c['label_ar'] : $c['label_en'], 'count' => $c['count']], $catalog->categories($role));

            return $this->apiSuccess(['categories' => $out], 'OK');
        }
        if (!BotTopicCatalog::knownCategory($cat)) {
            return $this->apiError('Unknown category.', null, 404);
        }
        $t = $catalog->topics($cat, $role, max(0, (int) $request->query('page', 0)), 12);
        $items = array_map(fn ($i) => ['id' => $i['id'], 'title' => $lang === 'ar' ? $i['title_ar'] : $i['title_en']], $t['items']);

        return $this->apiSuccess(['category' => $cat, 'label' => $catalog->label($cat, $lang), 'items' => $items, 'total' => $t['total'], 'pages' => $t['pages']], 'OK');
    }

    /** GET /api/v1/bot/history?session_id=... */
    public function history(Request $request)
    {
        $session = $this->resolveSession($request, false);
        if (!$session) {
            return $this->apiSuccess(['session_id' => null, 'messages' => []], 'OK');
        }
        $rows = BotMessage::where('session_id', $session->id)->orderByDesc('id')->limit(60)->get(['id', 'role', 'content', 'feedback', 'created_at'])->reverse()->values();

        return $this->apiSuccess(['session_id' => $session->uuid, 'messages' => $rows], 'OK');
    }

    /** POST /api/v1/bot/feedback { session_id, message_id, value: 1|-1 } */
    public function feedback(Request $request)
    {
        $session = $this->resolveSession($request, false);
        $value = (int) $request->input('value');
        if (!$session || !in_array($value, [1, -1], true)) {
            return $this->apiError('Invalid feedback.', null, 422);
        }
        $msg = BotMessage::where('id', (int) $request->input('message_id'))->where('session_id', $session->id)->where('role', 'bot')->first();
        if (!$msg) {
            return $this->apiError('Message not found.', null, 404);
        }
        $msg->update(['feedback' => $value]);
        if ($msg->intent && $msg->source === 'kb') {
            DB::table('bot_knowledge')->where('slug', $msg->intent)->increment($value === 1 ? 'helpful_count' : 'unhelpful_count');
        }

        return $this->apiSuccess(null, 'Thanks for your feedback.');
    }

    /** POST /api/v1/bot/reset { session_id } — يبدأ محادثة جديدة (بيمسح تاريخ الجلسة دي). */
    public function reset(Request $request)
    {
        $session = $this->resolveSession($request, false);
        if ($session) {
            BotMessage::where('session_id', $session->id)->delete();
        }

        return $this->apiSuccess(null, 'Conversation cleared.');
    }

    // ─────────────────────────

    private function resolveSession(Request $request, bool $create): ?BotSession
    {
        $uuid = (string) $request->input('session_id', $request->query('session_id', ''));
        $uid = $request->attributes->get('uip_user_id');
        $role = $request->attributes->get('uip_role');
        $session = null;

        if (preg_match('/^[A-Za-z0-9-]{16,64}$/', $uuid)) {
            $session = BotSession::where('uuid', $uuid)->where('channel', 'web')->first();
            // جلسة مربوطة بمستخدم تانٍ؟ ماتتشاركش.
            if ($session && $session->user_id && $uid && (int) $session->user_id !== (int) $uid) {
                $session = null;
            }
            if ($session && $session->user_id && !$uid) {
                $session = null; // جلسة مسجّلين مايفتحهاش زائر
            }
        }
        if (!$session && $create) {
            $session = BotSession::create([
                'uuid' => (string) Str::uuid(), 'channel' => 'web', 'language' => $request->input('language') === 'en' ? 'en' : 'ar',
            ]);
        }
        if ($session && $uid) {
            $dirty = false;
            if ((int) $session->user_id !== (int) $uid) {
                $session->user_id = (int) $uid;
                $dirty = true;
            }
            if ($role && $session->role !== $role) {
                $session->role = (string) $role;
                $dirty = true;
            }
            $dirty && $session->save();
        }

        return $session;
    }
}
