<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BotKnowledge;
use App\Repositories\FaqIntentRepository;
use App\Services\AuditLogService;
use App\Services\Bot\BotText;
use App\Services\Bot\KnowledgeRetriever;
use App\Services\Bot\TelegramApi;
use App\Services\Bot\TelegramBotService;
use App\Services\Bot\TelegramChatBotService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * إدارة البوت: /api/v1/admin/bot/* (أدمن المنصة) + كود ربط Telegram لفريق الأمان: POST /api/v1/security/bot/link-code.
 */
class BotAdminController extends Controller
{
    public function __construct(private AuditLogService $audit, private FaqIntentRepository $faqRepo)
    {
    }

    private function uid(Request $r): int
    {
        return (int) $r->attributes->get('uip_user_id');
    }

    // ───────────── knowledge CRUD ─────────────

    /** GET /admin/bot/knowledge?q=&category=&page=&per_page= */
    public function index(Request $request)
    {
        $q = BotKnowledge::query();
        if ($cat = $request->query('category')) {
            $q->where('category', (string) $cat);
        }
        if ($s = trim((string) $request->query('q', ''))) {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $s) . '%';
            $q->where(fn ($w) => $w->where('title_ar', 'like', $like)->orWhere('title_en', 'like', $like)->orWhere('slug', 'like', $like));
        }
        $per = min(100, max(5, (int) $request->query('per_page', 25)));
        $p = $q->orderByDesc('priority')->orderBy('id')->paginate($per);

        return $this->apiSuccess($p->items(), 'OK', 200, [
            'page' => $p->currentPage(), 'per_page' => $p->perPage(), 'total' => $p->total(), 'last_page' => $p->lastPage(),
            'categories' => BotKnowledge::select('category')->distinct()->orderBy('category')->pluck('category'),
        ]);
    }

    public function show(Request $request, $id)
    {
        $e = BotKnowledge::find((int) $id);

        return $e ? $this->apiSuccess($e, 'OK') : $this->apiError('Entry not found.', null, 404);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request, null);
        if ($data instanceof \Illuminate\Http\JsonResponse) {
            return $data;
        }
        $e = BotKnowledge::create($data);
        KnowledgeRetriever::forget();
        $this->audit->record($this->uid($request), 'bot_knowledge.created', 'bot_knowledge', $e->id, null, ['slug' => $e->slug], $request->ip());

        return $this->apiSuccess($e, 'Created.', 201);
    }

    public function update(Request $request, $id)
    {
        $e = BotKnowledge::find((int) $id);
        if (!$e) {
            return $this->apiError('Entry not found.', null, 404);
        }
        $data = $this->validated($request, $e->id);
        if ($data instanceof \Illuminate\Http\JsonResponse) {
            return $data;
        }
        $e->update($data);
        KnowledgeRetriever::forget();
        $this->audit->record($this->uid($request), 'bot_knowledge.updated', 'bot_knowledge', $e->id, null, ['slug' => $e->slug], $request->ip());

        return $this->apiSuccess($e->fresh(), 'Updated.');
    }

    public function destroy(Request $request, $id)
    {
        $e = BotKnowledge::find((int) $id);
        if (!$e) {
            return $this->apiError('Entry not found.', null, 404);
        }
        $e->delete();
        KnowledgeRetriever::forget();
        $this->audit->record($this->uid($request), 'bot_knowledge.deleted', 'bot_knowledge', (int) $id, ['slug' => $e->slug], null, $request->ip());

        return $this->apiSuccess(null, 'Deleted.');
    }

    public function setActive(Request $request, $id)
    {
        $e = BotKnowledge::find((int) $id);
        if (!$e) {
            return $this->apiError('Entry not found.', null, 404);
        }
        $e->update(['is_active' => (bool) $request->input('active', true)]);
        KnowledgeRetriever::forget();

        return $this->apiSuccess($e, 'OK');
    }

    /** @return array<string,mixed>|\Illuminate\Http\JsonResponse */
    private function validated(Request $request, ?int $ignoreId)
    {
        $v = Validator::make($request->all(), [
            'slug'         => ['required', 'string', 'max:120', 'regex:/^[a-z0-9][a-z0-9_.-]*$/', 'unique:bot_knowledge,slug' . ($ignoreId ? ",{$ignoreId}" : '')],
            'category'     => ['required', 'string', 'max:60'],
            'audience'     => ['nullable', 'string', 'max:120'],
            'title_ar'     => ['required', 'string', 'max:200'],
            'title_en'     => ['required', 'string', 'max:200'],
            'answer_ar'    => ['required', 'string', 'max:6000'],
            'answer_en'    => ['required', 'string', 'max:6000'],
            'questions_ar' => ['nullable', 'array', 'max:40'], 'questions_ar.*' => ['string', 'max:300'],
            'questions_en' => ['nullable', 'array', 'max:40'], 'questions_en.*' => ['string', 'max:300'],
            'keywords'     => ['nullable', 'array', 'max:80'], 'keywords.*' => ['string', 'max:80'],
            'links'        => ['nullable', 'array', 'max:5'],
            'links.*.path' => ['required_with:links', 'string', 'max:200', 'starts_with:/'],
            'links.*.label_ar' => ['nullable', 'string', 'max:80'], 'links.*.label_en' => ['nullable', 'string', 'max:80'],
            'related'      => ['nullable', 'array', 'max:6'], 'related.*' => ['string', 'max:120'],
            'priority'     => ['nullable', 'integer', 'between:0,100'],
            'is_active'    => ['nullable', 'boolean'],
        ]);
        if ($v->fails()) {
            return $this->apiError('Validation failed.', $v->errors()->toArray(), 422);
        }
        $d = $v->validated();
        $d['priority'] = $d['priority'] ?? 50;
        $d['is_active'] = $d['is_active'] ?? true;

        return $d;
    }

    // ───────────── analytics ─────────────

    /** GET /admin/bot/stats?days=30 */
    public function stats(Request $request)
    {
        $days = min(180, max(1, (int) $request->query('days', 30)));
        $since = now()->subDays($days);
        $bot = DB::table('bot_messages')->where('role', 'bot')->where('created_at', '>=', $since);

        return $this->apiSuccess([
            'days'            => $days,
            'sessions'        => DB::table('bot_sessions')->where('last_seen_at', '>=', $since)->count(),
            'by_channel'      => DB::table('bot_sessions')->where('last_seen_at', '>=', $since)->select('channel', DB::raw('count(*) as c'))->groupBy('channel')->pluck('c', 'channel'),
            'user_messages'   => DB::table('bot_messages')->where('role', 'user')->where('created_at', '>=', $since)->count(),
            'answers_by_source' => (clone $bot)->select('source', DB::raw('count(*) as c'))->groupBy('source')->pluck('c', 'source'),
            'avg_latency_ms'  => (int) round((float) (clone $bot)->avg('latency_ms')),
            'feedback'        => ['up' => (clone $bot)->where('feedback', 1)->count(), 'down' => (clone $bot)->where('feedback', -1)->count()],
            'top_topics'      => (clone $bot)->whereNotNull('intent')->whereIn('source', ['kb', 'llm', 'faq'])->select('intent', DB::raw('count(*) as c'))->groupBy('intent')->orderByDesc('c')->limit(10)->get(),
            'knowledge_total' => BotKnowledge::count(),
            'knowledge_active' => BotKnowledge::where('is_active', true)->count(),
        ], 'OK');
    }

    /** GET /admin/bot/unmatched — أكتر الأسئلة اللي البوت ماعرفش يجاوب عليها (أضفها للقاعدة). */
    public function unmatched(Request $request)
    {
        return $this->apiSuccess($this->faqRepo->topUnmatched(min(200, max(1, (int) $request->query('limit', 50)))), 'OK');
    }

    /** POST /admin/bot/test { message, role? } — يوريك المطابقات ودرجاتها (من غير LLM) لضبط القاعدة. */
    public function test(Request $request, KnowledgeRetriever $retriever, BotText $text)
    {
        $m = trim((string) $request->input('message', ''));
        if ($m === '') {
            return $this->apiError('message is required.', null, 422);
        }
        $hits = $retriever->search($m, $request->input('role') ?: null, 8);
        $titles = BotKnowledge::whereIn('id', array_column($hits, 'id'))->get(['id', 'title_ar', 'title_en'])->keyBy('id');
        foreach ($hits as &$h) {
            $h['title_en'] = $titles[$h['id']]->title_en ?? null;
            $h['title_ar'] = $titles[$h['id']]->title_ar ?? null;
        }

        return $this->apiSuccess([
            'language' => $text->language($m), 'tokens' => $text->tokens($m), 'hits' => $hits,
            'direct_answer_score' => (float) config('bot.direct_answer_score'),
        ], 'OK');
    }

    // ───────────── Telegram ─────────────

    /** GET /admin/bot/telegram?bot=security|chat */
    public function telegramStatus(Request $request, TelegramApi $securityApi)
    {
        $chat = $request->query('bot') === 'chat';
        $api = $chat ? TelegramApi::forChat() : $securityApi;
        $me = $api->configured() ? $api->call('getMe') : null;
        $wh = $api->configured() ? $api->call('getWebhookInfo') : null;
        $channel = $chat ? 'telegram_chat' : 'telegram';

        // تليجرام بيسيب آخر خطأ تسليم ظاهر حتى بعد ما التسليم ينجح؛ لو البوت رد على أي رسالة بعد وقت الخطأ نعتبره قديم.
        $errAt = (int) ($wh['result']['last_error_date'] ?? 0);
        $lastReply = DB::table('bot_messages')->join('bot_sessions', 'bot_sessions.id', '=', 'bot_messages.session_id')
            ->where('bot_sessions.channel', $channel)->where('bot_messages.role', 'bot')->max('bot_messages.created_at');
        // بوت الأمان مبيخزّنش ردوده في bot_messages، فبنعتمد كمان على آخر نشاط جلسة (last_seen_at بيتحدّث بس لما الـ webhook يوصل ويتعالج).
        $lastSeen = DB::table('bot_sessions')->where('channel', $channel)->max('last_seen_at');
        $lastOk = max((int) ($lastReply ? strtotime((string) $lastReply) : 0), (int) ($lastSeen ? strtotime((string) $lastSeen) : 0));
        $errStale = $errAt > 0 && $lastOk > $errAt;

        return $this->apiSuccess([
            'bot_kind'          => $chat ? 'chat' : 'security',
            'token_configured'  => $api->configured(),
            'secret_configured' => (string) config($chat ? 'bot.chat_bot.webhook_secret' : 'bot.telegram.webhook_secret') !== '',
            'bot'               => $me['result'] ?? null,
            'webhook'           => isset($wh['result']) ? [
                'url' => $wh['result']['url'] ?? '', 'pending' => $wh['result']['pending_update_count'] ?? null,
                'last_error' => $wh['result']['last_error_message'] ?? null,
                'last_error_at' => $errAt > 0 ? gmdate('c', $errAt) : null, 'last_error_stale' => $errStale,
            ] : null,
            'linked_admins' => $chat ? null : DB::table('bot_sessions')->where('channel', 'telegram')->where('is_security_admin', true)->count(),
            'linked_users'  => $chat ? DB::table('bot_sessions')->where('channel', 'telegram_chat')->whereNotNull('user_id')->count() : null,
            'chats'         => DB::table('bot_sessions')->where('channel', $channel)->count(),
        ], 'OK');
    }

    /** POST /admin/bot/telegram/setup { bot?: security|chat, base_url? } — يسجّل الـ webhook + الأوامر (نفس php artisan bot:telegram-setup). */
    public function telegramSetup(Request $request, TelegramApi $securityApi)
    {
        $chat = $request->input('bot') === 'chat';
        $api = $chat ? TelegramApi::forChat() : $securityApi;
        $secret = (string) config($chat ? 'bot.chat_bot.webhook_secret' : 'bot.telegram.webhook_secret', '');
        if (!$api->configured() || $secret === '') {
            return $this->apiError($chat ? 'Set TELEGRAM_CHAT_BOT_TOKEN and TELEGRAM_CHAT_WEBHOOK_SECRET in .env first.' : 'Set TELEGRAM_BOT_TOKEN and TELEGRAM_WEBHOOK_SECRET in .env first.', null, 422);
        }
        $url = rtrim((string) ($request->input('base_url') ?: config('app.url')), '/') . ($chat ? '/api/v1/bot/telegram/chat-webhook' : '/api/v1/bot/telegram/webhook');
        if (!str_starts_with($url, 'https://')) {
            return $this->apiError('Telegram requires an https:// webhook URL.', null, 422);
        }
        $r = $api->call('setWebhook', ['url' => $url, 'secret_token' => $secret, 'allowed_updates' => ['message', 'callback_query'], 'drop_pending_updates' => false]);
        $this->registerCommands($api, $chat ? TelegramChatBotService::COMMANDS : null);
        if ($chat) {
            self::registerChatProfile($api);
        } else {
            self::registerSecurityProfile($api);
        }
        $this->audit->record($this->uid($request), 'bot.telegram_webhook_set', 'bot', null, null, ['url' => $url, 'bot' => $chat ? 'chat' : 'security'], $request->ip());

        return $r['ok'] ? $this->apiSuccess(['webhook' => $url], 'Webhook and commands registered.') : $this->apiError('Telegram refused: ' . ($r['description'] ?? 'unknown'), null, 502);
    }

    /** @param array<string,array{0:string,1:string}>|null $commands null = أوامر بوت الأمان */
    public static function registerCommands(TelegramApi $api, ?array $commands = null): void
    {
        $commands ??= TelegramBotService::COMMANDS;
        foreach ([['en', 0, null], ['ar', 1, 'ar']] as [$code, $i, $langCode]) {
            $cmds = [];
            foreach ($commands as $name => $desc) {
                $cmds[] = ['command' => $name, 'description' => mb_substr($desc[$i], 0, 256)];
            }
            $payload = ['commands' => $cmds];
            if ($langCode) {
                $payload['language_code'] = $langCode;
            }
            $api->call('setMyCommands', $payload);
        }
    }

    /** وصف بوت UIPE Security Alerts Bot (الوصف الطويل والقصير) بالإنجليزي (افتراضي) والعربي: قناة تنبيهات مش شات. */
    public static function registerSecurityProfile(TelegramApi $api): void
    {
        $en = ['d' => "UIPE Security Alerts Bot — security notifications and reports from the UIPE protection system, for the security team and authorized admins: instant threat alerts, intrusion attempts, IP blocks, incidents that need intervention, and daily/weekly summaries. This is not a chat bot.", 's' => 'UIPE security alerts & reports (notifications only)'];
        $ar = ['d' => 'UIPE Security Alerts Bot — إشعارات وتقارير أمنية من نظام الحماية في UIPE لفريق الأمان والمسؤولين المصرّح لهم: تنبيهات فورية بالتهديدات، محاولات الاختراق، حظر عناوين IP، الحوادث التي تحتاج إلى تدخل، وملخصات يومية وأسبوعية. هذا ليس بوت محادثة.', 's' => 'تنبيهات وتقارير UIPE الأمنية (إشعارات فقط)'];
        $api->call('setMyDescription', ['description' => mb_substr($en['d'], 0, 512)]);
        $api->call('setMyShortDescription', ['short_description' => mb_substr($en['s'], 0, 120)]);
        $api->call('setMyDescription', ['description' => mb_substr($ar['d'], 0, 512), 'language_code' => 'ar']);
        $api->call('setMyShortDescription', ['short_description' => mb_substr($ar['s'], 0, 120), 'language_code' => 'ar']);
    }

    /** وصف بوت المحادثة العام (الوصف الطويل والقصير) بالإنجليزي (افتراضي) والعربي. */
    public static function registerChatProfile(TelegramApi $api): void
    {
        $en = ['d' => "UIPE Assistant — ask anything about the UIPE platform in Arabic or English: projects, exams, your account, meetings, graduation and more. Link your account for answers tailored to your portal.", 's' => 'Your smart UIPE assistant (Arabic / English)'];
        $ar = ['d' => 'مساعد UIPE — اسأل أي سؤال عن منصة UIPE بالعربية أو الإنجليزية: المشاريع، الامتحانات، الحساب، الاجتماعات، التخرج وغيرها. اربط حسابك لأرد عليك حسب بوابتك.', 's' => 'مساعد UIPE الذكي (عربي / English)'];
        $api->call('setMyDescription', ['description' => mb_substr($en['d'], 0, 512)]);
        $api->call('setMyShortDescription', ['short_description' => mb_substr($en['s'], 0, 120)]);
        $api->call('setMyDescription', ['description' => mb_substr($ar['d'], 0, 512), 'language_code' => 'ar']);
        $api->call('setMyShortDescription', ['short_description' => mb_substr($ar['s'], 0, 120), 'language_code' => 'ar']);
    }

    /** POST /security/bot/link-code — فريق الأمان يجيب كود لمرة واحدة يربط بيه Telegram (صالح TELEGRAM_LINK_TTL_MIN دقيقة). */
    public function linkCode(Request $request)
    {
        $role = (string) $request->attributes->get('uip_role');
        if (!in_array($role, TelegramBotService::SECURITY_ROLES, true)) {
            return $this->apiError('Forbidden.', null, 403);
        }
        $uid = $this->uid($request);
        DB::table('bot_link_codes')->where('user_id', $uid)->where('purpose', 'security')->whereNull('used_at')->delete();
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $ttl = max(2, (int) config('bot.telegram.link_code_ttl_minutes', 10));
        DB::table('bot_link_codes')->insert(['user_id' => $uid, 'purpose' => 'security', 'code_hash' => hash('sha256', $code), 'expires_at' => now()->addMinutes($ttl)]);
        $this->audit->record($uid, 'bot.telegram_link_code_issued', 'bot', null, null, null, $request->ip());

        return $this->apiSuccess([
            'code' => $code, 'expires_in_minutes' => $ttl,
            'bot_username' => (string) config('bot.telegram.username'),
            'instruction' => 'Open the bot on Telegram and send: /link ' . $code,
        ], 'Link code created.');
    }
}
