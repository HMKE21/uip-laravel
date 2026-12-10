<?php

namespace App\Services\Bot;

use App\Models\BotSession;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * UIPE Security Alerts Bot — قناة إشعارات وتقارير أمنية بس (مش شات).
 *
 * - الإرسال التلقائي (تنبيهات / حظر IP / حوادث / ملخصات) بيتم من BotAlertBroadcaster عبر الجدولة.
 * - هنا بس: ربط حساب الأمان (/link)، تقارير عند الطلب لأدمن الأمان المصرّح لهم (/status /alerts /threats ...)، /mute و/language.
 * - أي كلام حر (غير أوامر) مبيتجاوبش: مفيش LLM ولا قاعدة معرفة ولا أي رد ذكي. بنرد بتنبيه قصير إن البوت للتنبيهات بس.
 * - كل أوامر البيانات للأدمن المصرّح لهم بس (الصلاحية بتتأكد من الحساب في كل مرة).
 */
class TelegramBotService
{
    public const SECURITY_ROLES = ['security_admin', 'security_officer', 'admin'];

    /** قايمة الأوامر في Telegram (setMyCommands). [command => [en, ar]] */
    public const COMMANDS = [
        'start'      => ['About this alerts bot', 'عن بوت التنبيهات'],
        'help'       => ['Available commands', 'الأوامر المتاحة'],
        'status'     => ['Platform security status', 'حالة أمان المنصة'],
        'threats'    => ['Active threats and incidents', 'التهديدات والحوادث النشطة'],
        'alerts'     => ['Latest security alerts', 'آخر التنبيهات الأمنية'],
        'blocked'    => ['Recently blocked IP addresses', 'آخر عناوين IP المحظورة'],
        'ipcheck'    => ['Check an IP address: /ipcheck <ip>', 'فحص عنوان IP: /ipcheck <ip>'],
        'reports'    => ['Security reports', 'التقارير الأمنية'],
        'activity'   => ['Recent security activity', 'آخر النشاطات الأمنية'],
        'protection' => ['Protection status', 'حالة الحماية'],
        'summary'    => ['Daily security summary', 'الملخص الأمني اليومي'],
        'weekly'     => ['Weekly security report', 'التقرير الأمني الأسبوعي'],
        'mute'       => ['Pause automatic alerts', 'إيقاف التنبيهات التلقائية'],
        'unmute'     => ['Resume automatic alerts', 'تشغيل التنبيهات التلقائية'],
        'language'   => ['Change language (Arabic/English)', 'تغيير اللغة (عربي/English)'],
        'link'       => ['Link your security account: /link <code>', 'ربط حساب الأمان: /link <code>'],
        'mynumber'   => ['Share your phone number to receive reports sent to you', 'شارك رقمك لتستقبل التقارير والملفات المرسلة إليك'],
    ];

    /** أوامر بتعرض بيانات أمنية: للأدمن المصرّح لهم بس. */
    private const ADMIN_ONLY = ['status', 'security', 'threats', 'alerts', 'blocked', 'ipcheck', 'reports', 'activity', 'protection', 'summary', 'weekly', 'mute', 'unmute'];

    public function __construct(
        private TelegramApi $api,
        private SecurityBotData $sec,
        private BotAlertFormatter $fmt,
        private BotReportDelivery $delivery,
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
        if (isset($msg['contact']) && is_array($msg['contact'])) {
            $this->handleContact($msg); // صاحب رقم شارك جهة اتصاله → تأكيد استلام التقارير

            return;
        }
        $text = trim((string) ($msg['text'] ?? ''));
        if ($text === '') {
            return; // ملفات/صور/ستيكر واردة: متجاهلة (البوت بيبعت بس)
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
            return; // في الجروبات: أوامر بس
        }

        // كلام حر: مفيش محادثة، بس منرُدّش بالسكوت — بنوضّح إننا مفهمناش ونقترح أوامر كأزرار.
        $this->notUnderstoodReply($session, $chatId);
    }

    // ───────────────────────── commands ─────────────────────────

    private function command(string $cmd, string $args, BotSession $s, int $chatId): void
    {
        $lang = $s->language;
        if (in_array($cmd, self::ADMIN_ONLY, true) && !$this->authorized($s)) {
            $this->api->send($chatId, $this->tr($lang,
                "🔒 <b>هذا الأمر لفريق الأمان والمسؤولين المصرّح لهم فقط.</b>\nإذا كنت منهم: افتح بورتال الأمان في الموقع ← \"تنبيهات تليجرام\" واحصل على رمز، ثم أرسل /link ومعه الرمز.",
                "🔒 <b>This command is for the security team and authorized administrators only.</b>\nIf that's you: open the Security Portal → \"Telegram alerts\", get a code, then send /link followed by the code."));

            return;
        }

        switch ($cmd) {
            case 'start':
                if (strtolower($args) === 'deliver') {
                    $this->askForNumber($s, $chatId); // رابط التسجيل من الموقع: t.me/<bot>?start=deliver

                    break;
                }
                $this->api->send($chatId, $this->startMessage($lang, $this->authorized($s)));
                break;

            case 'mynumber':
            case 'share':
            case 'phone':
                $this->askForNumber($s, $chatId);
                break;

            case 'help':
                $this->api->send($chatId, $this->help($lang, $this->authorized($s)));
                break;

            case 'ask':
            case 'about':
            case 'contact':
                $this->notificationsOnlyNotice($s, $chatId, false);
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
                $this->api->send($chatId, $this->tr($lang, '🔓 تم فك ربط حسابك. لن تصلك تنبيهات بعد الآن في هذه المحادثة.', '🔓 Your account was unlinked. You will no longer receive alerts in this chat.'));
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
                $this->api->send($chatId, $this->fmt->status($this->sec->status(), $lang), $this->fmt->portalButton('/security', $lang));
                break;

            case 'threats':
                $this->api->send($chatId, $this->fmt->threats($this->sec->threats(6), $lang), $this->fmt->portalButton('/security/incidents', $lang));
                break;

            case 'alerts':
                $this->api->send($chatId, $this->fmt->alertsList($this->sec->alerts(6), $lang), $this->fmt->portalButton('/security/alerts', $lang));
                break;

            case 'blocked':
                $this->api->send($chatId, $this->fmt->blockedList($this->sec->recentBlocks(8), $lang));
                break;

            case 'ipcheck':
                $ip = trim(explode(' ', $args)[0] ?? '');
                if ($ip === '') {
                    $this->api->send($chatId, $this->tr($lang, "🔎 أرسل الأمر بهذه الصيغة: <code>/ipcheck 203.0.113.7</code>", "🔎 Send the command like this: <code>/ipcheck 203.0.113.7</code>"));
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
                $this->api->send($chatId, $this->fmt->periodSummary($this->sec->periodSummary(1), $lang));
                break;

            case 'weekly':
                $this->api->send($chatId, $this->fmt->periodSummary($this->sec->periodSummary(7), $lang));
                break;

            default:
                $this->api->send($chatId, $this->tr($lang, "❓ أمر غير معروف. استخدم /help لعرض الأوامر.", "❓ Unknown command. Use /help to see what's available."));
        }
    }

    /** بيطلب من المستخدم يشارك رقمه بزرار تليجرام (request_contact). ده الطريقة الوحيدة اللي تليجرام بيأكد بيها إن الرقم رقمه. */
    private function askForNumber(BotSession $s, int $chatId): void
    {
        $lang = $s->language;
        $btn = $this->tr($lang, '📱 مشاركة رقمي', '📱 Share my number');
        $this->api->send($chatId, $this->tr($lang,
            "📱 <b>استقبال التقارير والملفات</b>\n\nإذا سجّل أحد رقمك في UIPE ليرسل إليك تقارير أو ملفات، فاضغط الزر أدناه لمشاركة رقمك. يتأكد تليجرام من أن الرقم رقمك، ولا نشاركه مع أحد.",
            "📱 <b>Receive reports and files</b>\n\nIf someone registered your number in UIPE to send you reports or files, tap the button below to share your number. Telegram verifies that it is yours, and we do not share it with anyone."),
            ['keyboard' => [[['text' => $btn, 'request_contact' => true]]], 'resize_keyboard' => true, 'one_time_keyboard' => true]);
    }

    /** @param array<string,mixed> $msg */
    private function handleContact(array $msg): void
    {
        if (!isset($msg['chat']['id'])) {
            return;
        }
        $chatId = (int) $msg['chat']['id'];
        if (($msg['chat']['type'] ?? 'private') !== 'private') {
            return;
        }
        $session = $this->session($chatId, $msg);
        if (!$this->allowRate($session)) {
            return;
        }
        $lang = $session->language;
        $n = $this->delivery->claimContact((array) $msg['contact'], (array) ($msg['from'] ?? []), $chatId);
        $remove = ['remove_keyboard' => true];
        if ($n < 0) {
            $this->api->send($chatId, $this->tr($lang, '⚠️ يجب أن تشارك رقمك أنت من الزر (وليس جهة اتصال شخص آخر).', '⚠️ Please share your own number using the button (not someone else\'s contact).'), $remove);
        } elseif ($n === 0) {
            $this->api->send($chatId, $this->tr($lang, 'ℹ️ استلمت رقمك، لكن لم يسجّله أحد لاستقبال التقارير بعد. عندما يسجّله أحد ستتمكن من الاستلام هنا.', 'ℹ️ Got your number, but nobody has registered it to send you reports yet. Once someone does, you will receive them here.'), $remove);
        } else {
            $this->api->send($chatId, $this->tr($lang, '✅ <b>تم تأكيد رقمك.</b> ستستلم هنا التقارير والملفات والصور المرسلة إليك من UIPE.', '✅ <b>Your number is confirmed.</b> Reports, files and images sent to you from UIPE will arrive here.'), $remove);
        }
    }

    private function startMessage(string $lang, bool $isAdmin): string
    {
        $head = $this->tr($lang,
            "🛡️ <b>UIPE Security Alerts Bot</b>\n\nقناة إشعارات وتقارير أمنية من نظام الحماية في UIPE. ليست محادثة، ولا تجيب عن الأسئلة العامة.\n\n<b>ترسل إليك:</b>\n• 🚨 تنبيه فوري عند اكتشاف تهديد أو نشاط مشبوه\n• 🔎 محاولات الاختراق وفحص المسارات غير المعتاد\n• 🚫 حظر عناوين IP ومصادر الهجمات\n• 🧯 الحوادث التي تحتاج إلى تدخل\n• 📅 ملخص يومي وتقرير أسبوعي\n\n<b>مستويات الخطورة:</b> 🔵 منخفض · 🟡 متوسط · 🟠 مرتفع · 🔴 حرج\n\n",
            "🛡️ <b>UIPE Security Alerts Bot</b>\n\nA security notification and reporting channel fed by the UIPE protection system. It is not a chat and does not answer general questions.\n\n<b>You will receive:</b>\n• 🚨 Instant alerts on threats and suspicious activity\n• 🔎 Intrusion attempts and unusual path scanning\n• 🚫 IP blocks and attack sources\n• 🧯 Incidents that need your intervention\n• 📅 A daily summary and a weekly report\n\n<b>Severity levels:</b> 🔵 Low · 🟡 Medium · 🟠 High · 🔴 Critical\n\n");

        if ($isAdmin) {
            return $head . $this->tr($lang, "✅ حسابك مربوط. التنبيهات التلقائية شغّالة — /help للأوامر، و/mute لإيقافها.", "✅ Your account is linked. Automatic alerts are on — /help for commands, /mute to pause them.");
        }

        return $head . $this->tr($lang,
            "🔒 هذا البوت لفريق الأمان والمسؤولين المصرّح لهم فقط.\nإذا كنت منهم: افتح بورتال الأمان ← \"تنبيهات تليجرام\" واحصل على رمز، ثم أرسل <code>/link CODE</code>.",
            "🔒 This bot is for the security team and authorized administrators only.\nIf that's you: open the Security Portal → \"Telegram alerts\", get a code, then send <code>/link CODE</code>.");
    }

    private function help(string $lang, bool $isAdmin): string
    {
        $i = $lang === 'ar' ? 1 : 0;
        $out = $this->tr($lang, "🛡️ <b>UIPE Security Alerts Bot — الأوامر</b>\n\n<b>عامة:</b>\n", "🛡️ <b>UIPE Security Alerts Bot — Commands</b>\n\n<b>General:</b>\n");
        foreach (['start', 'help', 'language', 'link', 'mynumber'] as $k) {
            $out .= '🔹 /' . $k . ' — ' . self::COMMANDS[$k][$i] . "\n";
        }
        $out .= $this->tr($lang, "\n<b>تقارير وإعدادات الأمان</b> " . ($isAdmin ? '✅' : '🔒 (للمصرّح لهم بعد /link)') . ":\n", "\n<b>Security reports & settings</b> " . ($isAdmin ? '✅' : '🔒 (authorized users after /link)') . ":\n");
        foreach (['status', 'threats', 'alerts', 'blocked', 'ipcheck', 'reports', 'activity', 'protection', 'summary', 'weekly', 'mute', 'unmute'] as $k) {
            $out .= '🔹 /' . $k . ' — ' . self::COMMANDS[$k][$i] . "\n";
        }
        $out .= $this->tr($lang, "\nتصلك التنبيهات تلقائيًا — لا توجد محادثة مع البوت.", "\nAlerts arrive automatically — there is no conversation with this bot.");

        return $out;
    }

    private function link(string $code, BotSession $s, int $chatId): void
    {
        $lang = $s->language;
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
        if ($code === '') {
            $this->api->send($chatId, $this->tr($lang, "🔗 أرسل الرمز بهذه الصيغة: <code>/link ABCD1234</code>\nتحصل على الرمز من بورتال الأمان في الموقع.", "🔗 Send the code like this: <code>/link ABCD1234</code>\nGet the code from the Security Portal on the website."));

            return;
        }
        $key = 'uipe_bot:link_try:' . $s->id;
        $tries = (int) Cache::get($key, 0);
        if ($tries >= 5) {
            $this->api->send($chatId, $this->tr($lang, '⏳ محاولات كثيرة. حاول بعد 10 دقائق.', '⏳ Too many attempts. Try again in 10 minutes.'));

            return;
        }
        Cache::put($key, $tries + 1, now()->addMinutes(10));

        $row = DB::table('bot_link_codes')->where('code_hash', hash('sha256', $code))->where('purpose', 'security')->whereNull('used_at')->where('expires_at', '>', now())->first();
        $role = $row ? self::securityRole((int) $row->user_id) : null;
        if (!$row || !$role) {
            $this->api->send($chatId, $this->tr($lang, '❌ الرمز خاطئ أو منتهٍ، أو الحساب غير مصرّح له بصلاحيات الأمان.', '❌ The code is invalid or expired, or the account has no security permissions.'));

            return;
        }
        DB::table('bot_link_codes')->where('id', $row->id)->update(['used_at' => now()]);
        $s->forceFill(['user_id' => (int) $row->user_id, 'role' => $role, 'is_security_admin' => true, 'push_enabled' => true])->save();
        Cache::forget($key);
        $this->api->send($chatId, $this->tr($lang, "✅ <b>تم ربط حسابك.</b> هتستقبل التنبيهات الأمنية التلقائية هنا، وتقدر تستخدم أوامر التقارير.\n/help للتفاصيل، و/mute لإيقاف التنبيهات.", "✅ <b>Account linked.</b> You will receive automatic security alerts here and can use the report commands.\n/help for details, /mute to pause alerts."));
    }

    /**
     * رد على أي كلام حر مش أمر ("ازيك عامل اي" مثلًا): بنقول إننا مفهمناش، نوضّح إن البوت للتنبيهات والتقارير بالأوامر،
     * ونقترح أوامر جاهزة كأزرار (callback `cmd:*`). المصرّح لهم يشوفوا أوامر التقارير، والباقي يشوفوا التعريف والمساعدة.
     */
    private function notUnderstoodReply(BotSession $s, int $chatId): void
    {
        $lang = $s->language;
        $isAdmin = $this->authorized($s);
        $text = $this->tr($lang,
            "🤔 <b>لم أفهم رسالتك.</b>\nأنا بوت تنبيهات وتقارير أمنية، لا أفهم الكلام العادي — أفهم الأوامر فقط.\nاختر من الأوامر المقترحة أدناه، أو أرسل /help لعرض كل الأوامر.",
            "🤔 <b>I didn't understand your message.</b>\nI'm a security alerts and reports bot, I don't handle normal conversation — I only understand commands.\nPick one of the suggested commands below, or send /help to see them all.");

        $b = fn (string $ar, string $en, string $cmd) => ['text' => $this->tr($lang, $ar, $en), 'callback_data' => 'cmd:' . $cmd];
        if ($isAdmin) {
            $rows = [
                [$b('📊 حالة الأمان', '📊 Security status', 'status'), $b('🧯 التهديدات', '🧯 Threats', 'threats')],
                [$b('🚨 آخر التنبيهات', '🚨 Latest alerts', 'alerts'), $b('📅 الملخص اليومي', '📅 Daily summary', 'summary')],
                [$b('❓ كل الأوامر', '❓ All commands', 'help'), $b('🌐 اللغة / Language', '🌐 Language / اللغة', 'language')],
            ];
        } else {
            $rows = [
                [$b('🛡️ عن البوت', '🛡️ About this bot', 'start'), $b('❓ الأوامر', '❓ Commands', 'help')],
                [$b('📱 استقبال التقارير', '📱 Receive reports', 'mynumber'), $b('🌐 اللغة / Language', '🌐 Language / اللغة', 'language')],
            ];
        }
        $u = ltrim((string) config('bot.chat_bot.username', ''), '@');
        if ($u !== '' && trim((string) config('bot.chat_bot.token', '')) !== '') {
            $rows[] = [['text' => $this->tr($lang, '💬 اسأل المساعد عن المنصة', '💬 Ask the assistant about the platform'), 'url' => 'https://t.me/' . $u]];
        }
        $this->api->send($chatId, $text, ['inline_keyboard' => $rows]);
    }

    /**
     * البوت للتنبيهات بس: بنوضّح ده من غير ما نعالج الكلام. $throttle=true → مرة كل 10 دقايق للشات (عشان مانرُدّش على كل رسالة).
     */
    private function notificationsOnlyNotice(BotSession $s, int $chatId, bool $throttle): void
    {
        if ($throttle && !Cache::add('uipe_bot:tg_notice:' . $s->id, 1, now()->addMinutes(10))) {
            return;
        }
        $lang = $s->language;
        $assistant = '';
        $u = ltrim((string) config('bot.chat_bot.username', ''), '@');
        if ($u !== '' && trim((string) config('bot.chat_bot.token', '')) !== '') {
            $assistant = $this->tr($lang, "\nللأسئلة عن المنصة: @{$u}", "\nFor questions about the platform: @{$u}");
        }
        $this->api->send($chatId, $this->tr($lang,
            "🛡️ هذا البوت قناة تنبيهات وتقارير أمنية فقط، وليس محادثة للأسئلة.\nاستخدم /help لعرض الأوامر المتاحة." . $assistant,
            "🛡️ This bot is a security alerts and reporting channel only — not a chat.\nUse /help to see the available commands." . $assistant));
    }

    /** @param array<string,mixed> $cb */
    private function handleCallback(array $cb): void
    {
        $chatId = (int) ($cb['message']['chat']['id'] ?? 0);
        $data = (string) ($cb['data'] ?? '');
        if (!$chatId || $data === '') {
            return;
        }
        // from = الشخص اللي داس الزرار (مش البوت صاحب الرسالة)، عشان الجلسة ماتتسجّلش باسم البوت.
        $session = $this->session($chatId, ['from' => $cb['from'] ?? [], 'chat' => $cb['message']['chat'] ?? []]);
        $this->api->answerCallback((string) ($cb['id'] ?? ''));
        if (!$this->allowRate($session)) {
            return;
        }
        $isPrivate = ($cb['message']['chat']['type'] ?? 'private') === 'private';

        // الأزرار المعالَجة: اختيار اللغة + أزرار الأوامر المقترحة (whitelist؛ الصلاحية بتتأكد جوّه command()).
        if (preg_match('/^lang:(ar|en)$/', $data, $m)) {
            $this->setLang($session, $m[1]);
            $this->api->send($chatId, $m[1] === 'ar' ? '✅ تم تغيير اللغة للعربية.' : '✅ Language set to English.');
        } elseif (preg_match('/^cmd:(start|help|status|threats|alerts|summary|language|mynumber)$/', $data, $m)) {
            if ($m[1] === 'mynumber' && !$isPrivate) {
                return;
            }
            $this->command($m[1], '', $session, $chatId);
        }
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
        $role = self::securityRole((int) $s->user_id);
        if (!$role) {
            $s->forceFill(['is_security_admin' => false])->save();

            return false;
        }

        return true;
    }

    /** دور الأمان للمستخدم لو حسابه فعّال، غير كده null. بيتستخدم كمان من BotAlertBroadcaster قبل أي إرسال تلقائي. */
    public static function securityRole(int $userId): ?string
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
