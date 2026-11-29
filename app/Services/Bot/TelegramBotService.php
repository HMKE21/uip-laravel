<?php

namespace App\Services\Bot;

use App\Models\BotMessage;
use App\Models\BotSession;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * معالج تحديثات Telegram لبوت UIPE Security: أوامر عامة + أوامر أمان (للأدمن المصرّح لهم بس) + محادثة حرة ذكية.
 * الترجمة عربي/إنجليزي على حسب لغة المستخدم (/language أو اكتشاف تلقائي من رسالته).
 */
class TelegramBotService
{
    public const SECURITY_ROLES = ['security_admin', 'security_officer', 'admin'];

    /** أوامر عامة + أوامر الأمان — تُستخدم في setMyCommands. [command => [en, ar]] */
    public const COMMANDS = [
        'start'      => ['Start the security assistant', 'ابدأ مساعد الأمان'],
        'help'       => ['View all available commands', 'عرض كل الأوامر'],
        'about'      => ['About UIPE Security', 'عن UIPE Security'],
        'ask'        => ['Ask anything about UIPE', 'اسأل أي سؤال عن المنصة'],
        'status'     => ['Platform security status', 'حالة أمان المنصة'],
        'security'   => ['Security overview', 'نظرة عامة على الأمان'],
        'threats'    => ['View detected threats', 'التهديدات المكتشفة'],
        'alerts'     => ['Recent security alerts', 'آخر تنبيهات الأمان'],
        'ipcheck'    => ['Check IP security information', 'فحص أمان عنوان IP'],
        'reports'    => ['Security monitoring reports', 'تقارير مراقبة الأمان'],
        'activity'   => ['Recent security activity', 'آخر النشاطات الأمنية'],
        'protection' => ['View protection status', 'حالة الحماية'],
        'summary'    => ['Daily security summary', 'الملخص الأمني اليومي'],
        'language'   => ['Change language (Arabic/English)', 'تغيير اللغة (عربي/English)'],
        'link'       => ['Link your admin account', 'ربط حسابك كأدمن'],
        'contact'    => ['Contact the security administrator', 'التواصل مع مسؤول الأمان'],
    ];

    private const ADMIN_ONLY = ['status', 'security', 'threats', 'alerts', 'ipcheck', 'reports', 'activity', 'protection', 'summary', 'mute', 'unmute'];

    public function __construct(
        private TelegramApi $api,
        private BotBrainService $brain,
        private SecurityBotData $sec,
        private BotAlertFormatter $fmt,
    ) {
    }

    // ───────────────────────── entry ─────────────────────────

    /** @param array<string,mixed> $update */
    public function handleUpdate(array $update): void
    {
        if (isset($update['callback_query'])) {
            $this->handleCallback($update['callback_query']);

            return;
        }
        $msg = $update['message'] ?? null;
        if (!is_array($msg) || !isset($msg['chat']['id'])) {
            return;
        }
        $text = trim((string) ($msg['text'] ?? ''));
        if ($text === '') {
            return; // ملفات/صور/ستيكر: مش مدعومة حاليًا
        }
        $chatId = (int) $msg['chat']['id'];
        $isPrivate = ($msg['chat']['type'] ?? 'private') === 'private';
        $session = $this->session($chatId, $msg);

        if (!$this->allowRate($session)) {
            return;
        }

        // أمر؟
        if (str_starts_with($text, '/') && preg_match('#^/([A-Za-z_]+)(?:@[A-Za-z0-9_]+)?(?:\s+(.*))?$#su', $text, $m)) {
            $this->command(strtolower($m[1]), trim($m[2] ?? ''), $session, $chatId);

            return;
        }
        if (!$isPrivate) {
            return; // في الجروبات: أوامر بس، من غير ما البوت يتدخل في كل كلام
        }

        // حالة انتظار (مثلاً بعد /ipcheck من غير IP)
        $await = $session->state['await'] ?? null;
        if ($await === 'ipcheck') {
            $this->setState($session, []);
            $this->command('ipcheck', $text, $session, $chatId);

            return;
        }
        if ($await === 'ask') {
            $this->setState($session, []);
        }

        $this->converse($text, $session, $chatId);
    }

    // ───────────────────────── commands ─────────────────────────

    private function command(string $cmd, string $args, BotSession $s, int $chatId): void
    {
        $lang = $s->language;
        if (in_array($cmd, self::ADMIN_ONLY, true) && !$this->authorized($s)) {
            $this->api->send($chatId, $this->tr($lang,
                "🔒 <b>الأمر ده للأدمن المصرّح لهم بس.</b>\nلو إنت من فريق الأمان: افتح بورتال الأمان في الموقع ← \"ربط تليجرام\" وخد كود، وبعدين ابعت /link ومعاه الكود.",
                "🔒 <b>This command is for authorized administrators only.</b>\nIf you're on the security team: open the Security Portal → \"Link Telegram\", get a code, then send /link followed by the code."));

            return;
        }

        switch ($cmd) {
            case 'start':
                $this->api->send($chatId, $this->tr($lang,
                    "🛡️ <b>أهلاً بيك في مركز أمان UIPE!</b>\n\nأنا بوت UIPE الرسمي للتنبيهات الأمنية والمساعدة. بتابع الأحداث الأمنية والأنشطة المشبوهة والتهديدات في منظومة UIPE، وكمان أقدر أجاوب على أي سؤال عن المنصة بالعربي أو الإنجليزي.\n\n🔐 <b>أمانك أولويتنا.</b>\n\nاكتب سؤالك مباشرة، أو استخدم /help لعرض الأوامر.\n\n<i>Powered by UIPE.</i>",
                    "🛡️ <b>Welcome to UIPE Security Center!</b>\n\nHello! I'm your official UIPE Security Alerts Bot.\n\nI keep you informed about security events, suspicious activities, detected threats and important incidents across the UIPE ecosystem — and I can answer any question about the platform in Arabic or English.\n\n🔐 <b>Your security is our priority.</b>\n\nJust type your question, or use /help to explore the commands.\n\n<i>Powered by UIPE.</i>"),
                    $this->menu($lang));
                break;

            case 'help':
                $this->api->send($chatId, $this->help($lang, $this->authorized($s)));
                break;

            case 'about':
                $this->api->send($chatId, $this->tr($lang,
                    "🛡️ <b>عن UIPE Security</b>\n\nUIPE Security هو نظام المراقبة وكشف التهديدات اللي بيحمي منظومة UIPE.\n\nمهمته مراقبة نشاط المنصة، وتحديد السلوك المشبوه، وكشف التهديدات المحتملة، وتنبيه الأدمن المصرّح لهم بالحوادث الأمنية.\n\n<b>القدرات:</b>\n• كشف ومراقبة التهديدات\n• تتبع نشاط عناوين IP المشبوهة\n• مراقبة المخالفات الأمنية\n• إشعارات أمنية تلقائية\n• تقارير الأحداث الأمنية\n• مساعد ذكي بيجاوب عن المنصة\n\nPowered by UIPE — Unified Integrated Platform Ecosystem.\n\n🔐 <i>One Platform. Endless Connections. Protected.</i>",
                    "🛡️ <b>About UIPE Security</b>\n\nUIPE Security is the security monitoring and threat detection system protecting the UIPE ecosystem.\n\nIts mission is to monitor platform activity, identify suspicious behavior, detect potential threats, and notify authorized administrators about security incidents.\n\n<b>Key capabilities:</b>\n• Threat detection and monitoring\n• Suspicious IP activity tracking\n• Security violation monitoring\n• Automated security notifications\n• Security event reporting\n• A smart assistant that answers questions about the platform\n\nPowered by UIPE — Unified Integrated Platform Ecosystem.\n\n🔐 <i>One Platform. Endless Connections. Protected.</i>"));
                break;

            case 'ask':
                if ($args === '') {
                    $this->setState($s, ['await' => 'ask']);
                    $this->api->send($chatId, $this->tr($lang, '💬 اتفضل اكتب سؤالك عن UIPE:', '💬 Go ahead — type your question about UIPE:'));
                } else {
                    $this->converse($args, $s, $chatId);
                }
                break;

            case 'contact':
                $f = (array) config('ai.founder', []);
                $lines = array_filter([
                    !empty($f['email']) ? '✉️ ' . TelegramApi::esc((string) $f['email']) : null,
                    !empty($f['phone']) ? '📞 ' . TelegramApi::esc((string) $f['phone']) : null,
                    !empty($f['linkedin']) ? '🔗 ' . TelegramApi::esc((string) $f['linkedin']) : null,
                ]);
                $this->api->send($chatId, $this->tr($lang, "📬 <b>التواصل مع مسؤول الأمان / فريق UIPE</b>\n\n", "📬 <b>Contact the security administrator / UIPE team</b>\n\n") . implode("\n", $lines));
                break;

            case 'language':
            case 'lang':
                $want = strtolower($args);
                if (in_array($want, ['ar', 'arabic', 'عربي', 'عربى'], true)) {
                    $this->setLang($s, 'ar');
                    $this->api->send($chatId, '✅ تم تغيير اللغة للعربية.');
                } elseif (in_array($want, ['en', 'english', 'انجليزي', 'إنجليزي'], true)) {
                    $this->setLang($s, 'en');
                    $this->api->send($chatId, '✅ Language set to English.');
                } else {
                    $this->api->send($chatId, '🌐 اختار اللغة / Choose language:', ['inline_keyboard' => [[['text' => 'العربية 🇪🇬', 'callback_data' => 'lang:ar'], ['text' => 'English 🇬🇧', 'callback_data' => 'lang:en']]]]);
                }
                break;

            case 'link':
                $this->link($args, $s, $chatId);
                break;

            case 'unlink':
                $s->forceFill(['user_id' => null, 'role' => null, 'is_security_admin' => false])->save();
                $this->api->send($chatId, $this->tr($lang, '🔓 تم فك ربط حسابك.', '🔓 Your account was unlinked.'));
                break;

            case 'mute':
            case 'unmute':
                $s->forceFill(['push_enabled' => $cmd === 'unmute'])->save();
                $this->api->send($chatId, $cmd === 'mute'
                    ? $this->tr($lang, '🔕 اتوقفت التنبيهات التلقائية. استخدم /unmute لتشغيلها.', '🔕 Automatic alerts muted. Use /unmute to turn them back on.')
                    : $this->tr($lang, '🔔 التنبيهات التلقائية شغّالة.', '🔔 Automatic alerts are on.'));
                break;

            case 'status':
            case 'security':
                $this->api->send($chatId, $this->fmt->status($this->sec->status(), $lang));
                break;

            case 'threats':
                $this->api->send($chatId, $this->fmt->threats($this->sec->threats(6), $lang));
                break;

            case 'alerts':
                $this->api->send($chatId, $this->fmt->alertsList($this->sec->alerts(6), $lang));
                break;

            case 'ipcheck':
                $ip = trim(explode(' ', $args)[0] ?? '');
                if ($ip === '') {
                    $this->setState($s, ['await' => 'ipcheck']);
                    $this->api->send($chatId, $this->tr($lang, "🔎 ابعت عنوان الـ IP اللي عايز تفحصه (مثال: <code>203.0.113.7</code>):", "🔎 Send the IP address you want to check (e.g. <code>203.0.113.7</code>):"));
                    break;
                }
                $this->api->typing($chatId);
                $this->api->send($chatId, $this->fmt->ipInfo($this->sec->ipInfo($ip), $lang));
                break;

            case 'reports':
                $this->api->send($chatId, $this->fmt->reports($this->sec->reports(), $lang));
                break;

            case 'activity':
                $this->api->send($chatId, $this->fmt->activity($this->sec->activity(8), $lang));
                break;

            case 'protection':
                $this->api->send($chatId, $this->fmt->protection($this->sec->protection(), $lang));
                break;

            case 'summary':
                $this->api->send($chatId, $this->fmt->dailySummary($this->sec->dailySummary(), $lang));
                break;

            default:
                $this->api->send($chatId, $this->tr($lang, "❓ أمر غير معروف. استخدم /help لعرض الأوامر.", "❓ Unknown command. Use /help to see what's available."));
        }
    }

    private function help(string $lang, bool $isAdmin): string
    {
        $pub = [['start', '/start'], ['help', '/help'], ['about', '/about'], ['ask', '/ask'], ['language', '/language'], ['contact', '/contact']];
        $adm = ['status', 'security', 'threats', 'alerts', 'ipcheck', 'reports', 'activity', 'protection', 'summary'];
        $i = $lang === 'ar' ? 1 : 0;
        $out = $this->tr($lang, "🤖 <b>مساعد UIPE Security — مركز المساعدة</b>\n\n<b>الأوامر العامة:</b>\n", "🤖 <b>UIPE Security Assistant — Help Center</b>\n\n<b>General commands:</b>\n");
        foreach ($pub as [$k]) {
            $out .= '🔹 /' . $k . ' — ' . self::COMMANDS[$k][$i] . "\n";
        }
        $out .= $this->tr($lang, "\n<b>أوامر الأمان</b> " . ($isAdmin ? '✅' : '🔒 (للأدمن بعد /link)') . ":\n", "\n<b>Security commands</b> " . ($isAdmin ? '✅' : '🔒 (admins after /link)') . ":\n");
        foreach ($adm as $k) {
            $out .= '🔹 /' . $k . ' — ' . self::COMMANDS[$k][$i] . "\n";
        }
        $out .= $this->tr($lang, "\n💬 وتقدر تكتب أي سؤال عادي بالعربي أو الإنجليزي وأنا أرد عليك.\n\n🛡️ <i>خليك آمن. خليك على اطلاع.</i>", "\n💬 You can also just type any question in Arabic or English.\n\n🛡️ <i>Stay Secure. Stay Informed.</i>");

        return $out;
    }

    private function link(string $code, BotSession $s, int $chatId): void
    {
        $lang = $s->language;
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
        if ($code === '') {
            $this->api->send($chatId, $this->tr($lang, "🔗 ابعت الكود كده: <code>/link ABCD1234</code>\nتجيب الكود من بورتال الأمان في الموقع.", "🔗 Send the code like this: <code>/link ABCD1234</code>\nGet the code from the Security Portal on the website."));

            return;
        }
        $key = 'uipe_bot:link_try:' . $s->id;
        $tries = (int) Cache::get($key, 0);
        if ($tries >= 5) {
            $this->api->send($chatId, $this->tr($lang, '⏳ محاولات كتير. جرّب بعد 10 دقايق.', '⏳ Too many attempts. Try again in 10 minutes.'));

            return;
        }
        Cache::put($key, $tries + 1, now()->addMinutes(10));

        $row = DB::table('bot_link_codes')->where('code_hash', hash('sha256', $code))->where('purpose', 'security')->whereNull('used_at')->where('expires_at', '>', now())->first();
        $role = $row ? $this->securityRole((int) $row->user_id) : null;
        if (!$row || !$role) {
            $this->api->send($chatId, $this->tr($lang, '❌ الكود غلط أو منتهي، أو الحساب مش مصرّح له بصلاحيات الأمان.', '❌ The code is invalid or expired, or the account has no security permissions.'));

            return;
        }
        DB::table('bot_link_codes')->where('id', $row->id)->update(['used_at' => now()]);
        $s->forceFill(['user_id' => (int) $row->user_id, 'role' => $role, 'is_security_admin' => true, 'push_enabled' => true])->save();
        Cache::forget($key);
        $this->api->send($chatId, $this->tr($lang, "✅ <b>تم ربط حسابك.</b> دلوقتي تقدر تستخدم أوامر الأمان وتستقبل التنبيهات التلقائية.\nاستخدم /help للتفاصيل، و/mute لإيقاف التنبيهات.", "✅ <b>Account linked.</b> You can now use the security commands and receive automatic alerts.\nUse /help for details, /mute to pause alerts."));
    }

    // ───────────────────────── conversation ─────────────────────────

    private function converse(string $text, BotSession $s, int $chatId): void
    {
        $this->api->typing($chatId);
        $res = $this->brain->reply($text, $s);
        $lang = $res['language'];

        $html = TelegramApi::toHtml($res['text']);
        foreach ($res['links'] as $l) {
            $html .= "\n🔗 <a href=\"" . htmlspecialchars($l['url'], ENT_QUOTES) . '">' . TelegramApi::esc($l['label']) . '</a>';
        }

        $rows = [];
        $sug = array_slice($res['suggestions'], 0, 3);
        foreach ($sug as $i => $q) {
            $rows[] = [['text' => mb_substr($q['label'], 0, 40), 'callback_data' => 'sg:' . $i]];
        }
        if ($res['message_id'] && in_array($res['source'], ['kb', 'llm', 'faq'], true)) {
            $rows[] = [['text' => '👍', 'callback_data' => 'fb:1:' . $res['message_id']], ['text' => '👎', 'callback_data' => 'fb:-1:' . $res['message_id']]];
        }
        $this->setState($s, ['sug' => array_map(fn ($q) => $q['query'], $sug)]);
        $this->api->send($chatId, $html, $rows ? ['inline_keyboard' => $rows] : null);
    }

    /** @param array<string,mixed> $cb */
    private function handleCallback(array $cb): void
    {
        $chatId = (int) ($cb['message']['chat']['id'] ?? 0);
        $data = (string) ($cb['data'] ?? '');
        if (!$chatId || $data === '') {
            return;
        }
        $session = $this->session($chatId, $cb['message'] ?? []);
        $this->api->answerCallback((string) ($cb['id'] ?? ''));
        if (!$this->allowRate($session)) {
            return;
        }

        if (preg_match('/^lang:(ar|en)$/', $data, $m)) {
            $this->setLang($session, $m[1]);
            $this->api->send($chatId, $m[1] === 'ar' ? '✅ تم تغيير اللغة للعربية.' : '✅ Language set to English.');
        } elseif (preg_match('/^sg:(\d)$/', $data, $m)) {
            $q = $session->state['sug'][(int) $m[1]] ?? null;
            if ($q) {
                $this->converse((string) $q, $session, $chatId);
            }
        } elseif (preg_match('/^fb:(1|-1):(\d+)$/', $data, $m)) {
            BotMessage::where('id', (int) $m[2])->where('session_id', $session->id)->update(['feedback' => (int) $m[1]]);
            $this->api->send($chatId, $this->tr($session->language, '🙏 شكرًا على رأيك!', '🙏 Thanks for the feedback!'));
        } elseif (preg_match('/^q:([a-z_]+)$/', $data, $m)) {
            $map = ['about_uipe' => ['إيه هي منصة UIPE؟', 'What is UIPE?'], 'submit_project' => ['إزاي أرفع مشروع التخرج؟', 'How do I submit my graduation project?'],
                'contact' => ['إزاي أتواصل مع فريق UIPE؟', 'How can I contact the UIPE team?'], 'security_tips' => ['إزاي أحمي حسابي؟', 'How do I keep my account secure?']];
            if (isset($map[$m[1]])) {
                $this->converse($map[$m[1]][$session->language === 'ar' ? 0 : 1], $session, $chatId);
            }
        }
    }

    /** @return array<string,mixed> */
    private function menu(string $lang): array
    {
        return ['inline_keyboard' => [
            [['text' => $this->tr($lang, '🏫 إيه هي UIPE؟', '🏫 What is UIPE?'), 'callback_data' => 'q:about_uipe'], ['text' => $this->tr($lang, '🎓 رفع مشروع', '🎓 Submit a project'), 'callback_data' => 'q:submit_project']],
            [['text' => $this->tr($lang, '🔐 حماية حسابي', '🔐 Secure my account'), 'callback_data' => 'q:security_tips'], ['text' => $this->tr($lang, '📬 تواصل', '📬 Contact'), 'callback_data' => 'q:contact']],
            [['text' => '🌐 العربية / English', 'callback_data' => 'lang:' . ($lang === 'ar' ? 'en' : 'ar')]],
        ]];
    }

    // ───────────────────────── auth / sessions ─────────────────────────

    public function authorized(BotSession $s): bool
    {
        if (in_array((string) $s->external_id, array_map('strval', (array) config('bot.telegram.admin_chat_ids', [])), true)) {
            return true;
        }
        if (!$s->is_security_admin || !$s->user_id) {
            return false;
        }
        // اتأكد تاني في كل مرة إن الحساب لسه فعّال وعنده دور أمان (لو اتسحبت منه الصلاحية البوت يقفل فورًا).
        $role = $this->securityRole((int) $s->user_id);
        if (!$role) {
            $s->forceFill(['is_security_admin' => false])->save();

            return false;
        }

        return true;
    }

    private function securityRole(int $userId): ?string
    {
        $row = DB::table('users')->where('id', $userId)->where('status', 'active')->first(['id']);
        if (!$row) {
            return null;
        }
        $slugs = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_roles.user_id', $userId)->pluck('roles.slug')->all();
        foreach (self::SECURITY_ROLES as $r) {
            if (in_array($r, $slugs, true)) {
                return $r;
            }
        }

        return null;
    }

    /** @param array<string,mixed> $msg */
    private function session(int $chatId, array $msg): BotSession
    {
        $from = $msg['from'] ?? [];
        $detected = (string) ($from['language_code'] ?? '');
        $s = BotSession::firstOrCreate(
            ['channel' => 'telegram', 'external_id' => (string) $chatId],
            ['uuid' => (string) Str::uuid(), 'language' => str_starts_with($detected, 'ar') ? 'ar' : (str_starts_with($detected, 'en') ? 'en' : 'ar')]
        );
        $name = trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? ''));
        $s->forceFill(['telegram_username' => $from['username'] ?? $s->telegram_username, 'display_name' => $name !== '' ? mb_substr($name, 0, 120) : $s->display_name, 'last_seen_at' => now()])->save();

        return $s;
    }

    private function setLang(BotSession $s, string $lang): void
    {
        $s->forceFill(['language' => $lang])->save();
    }

    /** @param array<string,mixed> $state */
    private function setState(BotSession $s, array $state): void
    {
        $s->forceFill(['state' => $state ?: null])->save();
    }

    private function allowRate(BotSession $s): bool
    {
        $key = 'uipe_bot:tg_rate:' . $s->id . ':' . now()->format('YmdHi');
        $n = Cache::increment($key);
        if ($n === 1) {
            Cache::put($key, 1, 90);
        }

        return $n <= (int) config('bot.rate_limit_telegram', 25);
    }

    private function tr(string $lang, string $ar, string $en): string
    {
        return $lang === 'ar' ? $ar : $en;
    }
}
