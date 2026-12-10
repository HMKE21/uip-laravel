<?php

namespace App\Services\Bot;

use App\Models\BotKnowledge;
use App\Models\BotMessage;
use App\Models\BotSession;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * بوت المحادثة العام على Telegram (منفصل عن بوت الأمان): أي حد يكلمه بالعربي أو الإنجليزي ويجاوب من قاعدة المعرفة + الـ LLM.
 * من غير أوامر أمان ولا تنبيهات. لو المستخدم ربط حسابه (/link CODE من الموقع) بيرد حسب دوره (بوابته).
 * جلساته channel = telegram_chat.
 */
class TelegramChatBotService
{
    /** [command => [en, ar]] — بتتسجّل في setMyCommands. */
    public const COMMANDS = [
        'start'    => ['Start the UIPE assistant', 'ابدأ مساعد UIPE'],
        'help'     => ['What I can do', 'ما الذي يمكنني فعله'],
        'ask'      => ['Ask anything about UIPE', 'اسأل أي سؤال عن UIPE'],
        'topics'   => ['Browse help topics', 'تصفّح مواضيع المساعدة'],
        'language' => ['Change language (Arabic/English)', 'تغيير اللغة (عربي/English)'],
        'link'     => ['Link your UIPE account', 'اربط حسابك في UIPE'],
        'me'       => ['My link status', 'حالة ربط حسابي'],
        'unlink'   => ['Unlink your account', 'فك ربط حسابك'],
        'reset'    => ['Clear this conversation', 'مسح المحادثة'],
        'privacy'  => ['How your data is handled', 'كيف نتعامل مع بياناتك'],
        'contact'  => ['Contact the UIPE team', 'التواصل مع فريق UIPE'],
        'about'    => ['About this assistant', 'عن المساعد'],
    ];

    private const ROLE_LABELS = [
        'student' => ['طالب', 'Student'], 'university' => ['جامعة', 'University'], 'faculty' => ['كلية', 'Faculty'],
        'academic_staff' => ['هيئة تدريس', 'Academic staff'], 'supervisor' => ['مشرف', 'Supervisor'], 'admin' => ['أدمن', 'Admin'],
        'security_admin' => ['أدمن أمان', 'Security admin'], 'security_officer' => ['مسؤول أمان', 'Security officer'], 'data_analyst' => ['محلل بيانات', 'Data analyst'],
    ];

    public function __construct(
        private BotBrainService $brain,
        private BotAccountLinker $linker,
        private BotTopicCatalog $catalog,
    ) {
    }

    private function api(): TelegramApi
    {
        return TelegramApi::forChat();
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
        $chatId = (int) $msg['chat']['id'];
        $isPrivate = ($msg['chat']['type'] ?? 'private') === 'private';
        $text = trim((string) ($msg['text'] ?? ''));
        $session = $this->session($chatId, $msg);

        if ($text === '') {
            if ($isPrivate) { // صور/صوت/ملفات: مش مدعومة حاليًا
                $this->api()->send($chatId, $this->tr($session->language, 'أنا أفهم الرسائل النصية فقط حاليًا. 🙏 اكتب سؤالك.', "I only understand text messages for now. 🙏 Please type your question."));
            }

            return;
        }
        if (!$this->allowRate($session)) {
            return;
        }
        $this->linker->refresh($session);

        $username = strtolower((string) config('bot.chat_bot.username', ''));
        if (str_starts_with($text, '/') && preg_match('#^/([A-Za-z_]+)(?:@([A-Za-z0-9_]+))?(?:\s+(.*))?$#su', $text, $m)) {
            if (!empty($m[2]) && $username !== '' && strtolower($m[2]) !== $username) {
                return; // أمر موجّه لبوت تاني في الجروب
            }
            $this->command(strtolower($m[1]), trim($m[3] ?? ''), $session, $chatId, $isPrivate);

            return;
        }
        if (!$isPrivate) {
            // في الجروبات: بس لو اتعمل للبوت منشن.
            if ($username === '' || !str_contains(strtolower($text), '@' . $username)) {
                return;
            }
            $text = trim(str_ireplace('@' . $username, '', $text));
            if ($text === '') {
                return;
            }
        }

        $await = $session->state['await'] ?? null;
        if ($await === 'ask') {
            $this->mergeState($session, ['await' => null]);
        }
        $this->converse($text, $session, $chatId);
    }

    // ───────────────────────── commands ─────────────────────────

    private function command(string $cmd, string $args, BotSession $s, int $chatId, bool $isPrivate): void
    {
        $l = $s->language;

        switch ($cmd) {
            case 'start':
                if ($args !== '' && preg_match('/^[A-Za-z0-9]{8}$/', $args)) { // deep link: t.me/bot?start=CODE
                    $this->link($args, $s, $chatId, $isPrivate);
                    break;
                }
                $this->api()->send($chatId, $this->tr($l,
                    "👋 <b>أهلًا بك في مساعد UIPE!</b>\n\nأنا المساعد الرسمي لمنصة UIPE. أفهم العربية والإنجليزية، وأجيب من قاعدة معرفة المنصة: المشاريع، الامتحانات، الحساب، الاجتماعات، التخرج وغيرها.\n\n💬 اكتب سؤالك مباشرة، أو استخدم /topics لتصفّح المواضيع.\n🔗 اربط حسابك بـ /link لأرد عليك حسب بوابتك.\n\n<i>Powered by UIPE.</i>",
                    "👋 <b>Welcome to the UIPE assistant!</b>\n\nI'm the official assistant of the UIPE platform. I understand Arabic and English and answer from the platform's knowledge base: projects, exams, your account, meetings, graduation and more.\n\n💬 Just type your question, or use /topics to browse.\n🔗 Link your account with /link so I can answer based on your portal.\n\n<i>Powered by UIPE.</i>"),
                    $this->menu($l));
                break;

            case 'help':
                $this->api()->send($chatId, $this->help($l));
                break;

            case 'about':
                $this->api()->send($chatId, $this->tr($l,
                    "🤖 <b>عن مساعد UIPE</b>\n\nمساعد ذكي يجيب عن أسئلة منصة UIPE بالعربية والإنجليزية من قاعدة معرفة منظّمة، ويفهم أسئلتك ولو بصياغات مختلفة أو بالفرانكو.\nلا ينفّذ إجراءات على حسابك — يشرح ويوجّه فقط.\n\nبناه هيثم محمد.",
                    "🤖 <b>About the UIPE assistant</b>\n\nA smart assistant that answers questions about the UIPE platform in Arabic and English from an organised knowledge base, and understands different phrasings and Arabizi.\nIt never performs actions on your account — it only explains and guides.\n\nBuilt by Haitham Mohamed."));
                break;

            case 'ask':
                if ($args === '') {
                    $this->mergeState($s, ['await' => 'ask']);
                    $this->api()->send($chatId, $this->tr($l, '💬 اتفضل اكتب سؤالك عن UIPE:', '💬 Go ahead — type your question about UIPE:'));
                } else {
                    $this->converse($args, $s, $chatId);
                }
                break;

            case 'topics':
                $this->sendCategories($s, $chatId);
                break;

            case 'contact':
                $f = (array) config('ai.founder', []);
                $lines = array_filter([
                    !empty($f['email']) ? '✉️ ' . TelegramApi::esc((string) $f['email']) : null,
                    !empty($f['phone']) ? '📞 ' . TelegramApi::esc((string) $f['phone']) : null,
                    !empty($f['linkedin']) ? '🔗 ' . TelegramApi::esc((string) $f['linkedin']) : null,
                ]);
                $this->api()->send($chatId, $this->tr($l, "📬 <b>التواصل مع فريق UIPE</b>\n\n", "📬 <b>Contact the UIPE team</b>\n\n") . implode("\n", $lines));
                break;

            case 'language':
            case 'lang':
                $want = strtolower($args);
                if (in_array($want, ['ar', 'arabic', 'عربي', 'عربى'], true)) {
                    $this->setLang($s, 'ar');
                    $this->api()->send($chatId, '✅ تم تغيير اللغة للعربية.');
                } elseif (in_array($want, ['en', 'english', 'انجليزي', 'إنجليزي'], true)) {
                    $this->setLang($s, 'en');
                    $this->api()->send($chatId, '✅ Language set to English.');
                } else {
                    $this->api()->send($chatId, '🌐 اختار اللغة / Choose language:', ['inline_keyboard' => [[['text' => 'العربية 🇪🇬', 'callback_data' => 'lang:ar'], ['text' => 'English 🇬🇧', 'callback_data' => 'lang:en']]]]);
                }
                break;

            case 'link':
                $this->link($args, $s, $chatId, $isPrivate);
                break;

            case 'me':
                $this->me($s, $chatId);
                break;

            case 'unlink':
                if ($s->user_id) {
                    $s->forceFill(['user_id' => null, 'role' => null])->save();
                    $this->api()->send($chatId, $this->tr($l, '🔓 تم فك ربط حسابك. هكمّل أرد عليك كزائر.', '🔓 Your account was unlinked. I will keep answering you as a guest.'));
                } else {
                    $this->api()->send($chatId, $this->tr($l, 'لا يوجد حساب مربوط.', 'No account is linked.'));
                }
                break;

            case 'reset':
                BotMessage::where('session_id', $s->id)->delete();
                $this->mergeState($s, ['sug' => null, 'await' => null]);
                $this->api()->send($chatId, $this->tr($l, '🧹 اتمسحت المحادثة. نبدأ من جديد!', '🧹 Conversation cleared. Fresh start!'));
                break;

            case 'privacy':
                $this->api()->send($chatId, $this->tr($l,
                    "🔐 <b>بياناتك</b>\n\n• نحتفظ برسائلك هنا ليفهم البوت سياق المحادثة ولنحسّن الإجابات.\n• /reset يمسح سجل المحادثة.\n• /unlink يفك ربط حسابك.\n• لا يطلب البوت كلمة السر ولا رموز التحقق أبدًا — لا ترسلها لأي أحد.\n• إذا كان حسابك مربوطًا، يعرف البوت دورك فقط ليرد عليك حسب بوابتك.",
                    "🔐 <b>Your data</b>\n\n• Your messages are kept here so the bot can follow the conversation and improve answers.\n• /reset clears the conversation history.\n• /unlink removes the account link.\n• The bot never asks for your password or verification codes — never send them to anyone.\n• If your account is linked, the bot only knows your role so it can answer for your portal."));
                break;

            default:
                $this->api()->send($chatId, $this->tr($l, '❓ أمر غير معروف. استخدم /help لعرض الأوامر.', "❓ Unknown command. Use /help to see what's available."));
        }
    }

    private function help(string $l): string
    {
        $i = $l === 'ar' ? 1 : 0;
        $out = $this->tr($l, "🤖 <b>مساعد UIPE — مركز المساعدة</b>\n\n<b>الأوامر:</b>\n", "🤖 <b>UIPE Assistant — Help Center</b>\n\n<b>Commands:</b>\n");
        foreach (self::COMMANDS as $k => $d) {
            if ($k === 'start') {
                continue;
            }
            $out .= '🔹 /' . $k . ' — ' . $d[$i] . "\n";
        }
        $out .= $this->tr($l, "\n💬 وتقدر تكتب أي سؤال عادي بالعربي أو الإنجليزي، أو بالفرانكو، وأنا أفهمك.", "\n💬 You can also just type any question in Arabic, English or Arabizi.");

        return $out;
    }

    private function me(BotSession $s, int $chatId): void
    {
        $l = $s->language;
        if (!$s->user_id) {
            $this->api()->send($chatId, $this->tr($l,
                "👤 لا يوجد حساب مربوط (أنت تتحدث كزائر).\nإذا أردت ردودًا حسب بوابتك: افتح الموقع ← إعدادات حسابك ← ربط بوت تليجرام، واحصل على رمز، ثم أرسل هنا <code>/link CODE</code>.",
                "👤 No account linked (you're chatting as a guest).\nFor answers tailored to your portal: open the website → your account settings → Link Telegram bot, get a code, then send <code>/link CODE</code> here."));

            return;
        }
        $role = (string) $s->role;
        $label = self::ROLE_LABELS[$role][$l === 'ar' ? 0 : 1] ?? $role;
        $this->api()->send($chatId, $this->tr($l, "✅ حسابك مربوط. دورك: <b>" . TelegramApi::esc($label) . "</b>", "✅ Your account is linked. Role: <b>" . TelegramApi::esc($label) . "</b>"));
    }

    private function link(string $code, BotSession $s, int $chatId, bool $isPrivate): void
    {
        $l = $s->language;
        if (!$isPrivate) {
            $this->api()->send($chatId, $this->tr($l, '🔒 استخدم /link في محادثة خاصة مع البوت، وليس في المجموعة.', '🔒 Use /link in a private chat with the bot, not in a group.'));

            return;
        }
        if (trim($code) === '') {
            $this->api()->send($chatId, $this->tr($l,
                "🔗 أرسل الرمز بهذه الصيغة: <code>/link ABCD1234</code>\nتحصل على الرمز من الموقع: إعدادات حسابك ← ربط بوت تليجرام.",
                "🔗 Send the code like this: <code>/link ABCD1234</code>\nGet the code on the website: your account settings → Link Telegram bot."));

            return;
        }
        $r = $this->linker->redeem($code, $s, BotAccountLinker::PURPOSE_CHAT);
        if ($r === 'throttled') {
            $this->api()->send($chatId, $this->tr($l, '⏳ محاولات كثيرة. حاول بعد 10 دقائق.', '⏳ Too many attempts. Try again in 10 minutes.'));

            return;
        }
        if (!is_array($r)) {
            $this->api()->send($chatId, $this->tr($l, '❌ الكود غلط أو منتهي. اطلب كود جديد من الموقع.', '❌ The code is invalid or expired. Request a new one from the website.'));

            return;
        }
        $label = self::ROLE_LABELS[(string) $r['role']][$l === 'ar' ? 0 : 1] ?? (string) $r['role'];
        $this->api()->send($chatId, $this->tr($l,
            "✅ <b>تم ربط حسابك.</b> دورك: <b>" . TelegramApi::esc($label) . "</b>\nسأرد عليك الآن حسب بوابتك. /unlink لفك الربط.",
            "✅ <b>Account linked.</b> Role: <b>" . TelegramApi::esc($label) . "</b>\nI'll now answer for your portal. /unlink to remove the link."));
    }

    // ───────────────────────── topics browser ─────────────────────────

    private function sendCategories(BotSession $s, int $chatId): void
    {
        $l = $s->language;
        $cats = $this->catalog->categories($s->role ?: null);
        $rows = [];
        $pair = [];
        foreach ($cats as $c) {
            $pair[] = ['text' => mb_substr(($l === 'ar' ? $c['label_ar'] : $c['label_en']) . ' (' . $c['count'] . ')', 0, 40), 'callback_data' => 'tc:' . $c['key'] . ':0'];
            if (count($pair) === 2) {
                $rows[] = $pair;
                $pair = [];
            }
        }
        if ($pair) {
            $rows[] = $pair;
        }
        $this->api()->send($chatId, $this->tr($l, '📚 <b>اختار تصنيف:</b>', '📚 <b>Pick a category:</b>'), $rows ? ['inline_keyboard' => $rows] : null);
    }

    private function sendCategoryTopics(BotSession $s, int $chatId, string $cat, int $page): void
    {
        $l = $s->language;
        if (!BotTopicCatalog::knownCategory($cat)) {
            return;
        }
        $t = $this->catalog->topics($cat, $s->role ?: null, $page);
        if (!$t['items']) {
            $this->sendCategories($s, $chatId);

            return;
        }
        $rows = [];
        foreach ($t['items'] as $it) {
            $rows[] = [['text' => mb_substr($l === 'ar' ? $it['title_ar'] : $it['title_en'], 0, 60), 'callback_data' => 'tp:' . $it['id']]];
        }
        $nav = [];
        if ($page > 0) {
            $nav[] = ['text' => '‹', 'callback_data' => 'tc:' . $cat . ':' . ($page - 1)];
        }
        $nav[] = ['text' => '📚', 'callback_data' => 'tb'];
        if ($page + 1 < $t['pages']) {
            $nav[] = ['text' => '›', 'callback_data' => 'tc:' . $cat . ':' . ($page + 1)];
        }
        $rows[] = $nav;
        $this->api()->send($chatId, '<b>' . TelegramApi::esc($this->catalog->label($cat, $l)) . '</b> — ' . ($page + 1) . '/' . $t['pages'], ['inline_keyboard' => $rows]);
    }

    // ───────────────────────── conversation ─────────────────────────

    private function converse(string $text, BotSession $s, int $chatId): void
    {
        $this->api()->typing($chatId);
        $this->sendReply($this->brain->reply($text, $s), $s, $chatId);
    }

    /** @param array<string,mixed> $res */
    private function sendReply(array $res, BotSession $s, int $chatId): void
    {
        $html = TelegramApi::toHtml($res['text']);
        foreach ($res['links'] as $lk) {
            $html .= "\n🔗 <a href=\"" . htmlspecialchars($lk['url'], ENT_QUOTES) . '">' . TelegramApi::esc($lk['label']) . '</a>';
        }
        $rows = [];
        $sug = array_slice($res['suggestions'], 0, 3);
        foreach ($sug as $i => $q) {
            $rows[] = [['text' => mb_substr($q['label'], 0, 40), 'callback_data' => 'sg:' . $i]];
        }
        if (($res['source'] ?? '') === 'fallback') { // مفهمناش: نعرض كمان تصفّح المواضيع كقايمة اقتراحات
            $rows[] = [['text' => $this->tr($s->language, '📚 تصفّح المواضيع', '📚 Browse topics'), 'callback_data' => 'tb']];
        }
        if ($res['message_id'] && in_array($res['source'], ['kb', 'llm', 'faq'], true)) {
            $rows[] = [['text' => '👍', 'callback_data' => 'fb:1:' . $res['message_id']], ['text' => '👎', 'callback_data' => 'fb:-1:' . $res['message_id']]];
        }
        $this->mergeState($s, ['sug' => array_map(fn ($q) => $q['query'], $sug)]);
        $this->api()->send($chatId, $html, $rows ? ['inline_keyboard' => $rows] : null);
    }

    /** @param array<string,mixed> $cb */
    private function handleCallback(array $cb): void
    {
        $chatId = (int) ($cb['message']['chat']['id'] ?? 0);
        $data = (string) ($cb['data'] ?? '');
        if (!$chatId || $data === '') {
            return;
        }
        $session = $this->session($chatId, ['from' => $cb['from'] ?? [], 'chat' => $cb['message']['chat'] ?? []]);
        $this->api()->answerCallback((string) ($cb['id'] ?? ''));
        if (!$this->allowRate($session)) {
            return;
        }
        $this->linker->refresh($session);

        if (preg_match('/^lang:(ar|en)$/', $data, $m)) {
            $this->setLang($session, $m[1]);
            $this->api()->send($chatId, $m[1] === 'ar' ? '✅ تم تغيير اللغة للعربية.' : '✅ Language set to English.');
        } elseif (preg_match('/^sg:(\d)$/', $data, $m)) {
            $q = $session->state['sug'][(int) $m[1]] ?? null;
            if ($q) {
                $this->converse((string) $q, $session, $chatId);
            }
        } elseif (preg_match('/^fb:(1|-1):(\d+)$/', $data, $m)) {
            $msg = BotMessage::where('id', (int) $m[2])->where('session_id', $session->id)->where('role', 'bot')->first();
            if ($msg) {
                $msg->update(['feedback' => (int) $m[1]]);
                if ($msg->intent && $msg->source === 'kb') {
                    DB::table('bot_knowledge')->where('slug', $msg->intent)->increment((int) $m[1] === 1 ? 'helpful_count' : 'unhelpful_count');
                }
                $this->api()->send($chatId, $this->tr($session->language, '🙏 شكرًا على رأيك!', '🙏 Thanks for the feedback!'));
            }
        } elseif ($data === 'tb') {
            $this->sendCategories($session, $chatId);
        } elseif (preg_match('/^tc:([a-z0-9-]+):(\d{1,3})$/', $data, $m)) {
            $this->sendCategoryTopics($session, $chatId, $m[1], (int) $m[2]);
        } elseif (preg_match('/^tp:(\d+)$/', $data, $m)) {
            $e = BotKnowledge::where('id', (int) $m[1])->where('is_active', true)->first();
            $res = $e ? $this->brain->replyTopic($e, $session) : null;
            if ($res) {
                $this->sendReply($res, $session, $chatId);
            }
        } elseif (preg_match('/^q:([a-z_]+)$/', $data, $m)) {
            $map = [
                'about_uipe' => ['ما هي منصة UIPE؟', 'What is UIPE?'],
                'submit_project' => ['كيف أرفع مشروع التخرج؟', 'How do I submit my graduation project?'],
                'forgot_password' => ['نسيت كلمة السر', 'I forgot my password'],
                'contact' => ['كيف أتواصل مع فريق UIPE؟', 'How can I contact the UIPE team?'],
            ];
            if (isset($map[$m[1]])) {
                $this->converse($map[$m[1]][$session->language === 'ar' ? 0 : 1], $session, $chatId);
            }
        }
    }

    /** @return array<string,mixed> */
    private function menu(string $l): array
    {
        return ['inline_keyboard' => [
            [['text' => $this->tr($l, '🏫 ما هي UIPE؟', '🏫 What is UIPE?'), 'callback_data' => 'q:about_uipe'], ['text' => $this->tr($l, '🎓 رفع مشروع', '🎓 Submit a project'), 'callback_data' => 'q:submit_project']],
            [['text' => $this->tr($l, '🔑 نسيت كلمة السر', '🔑 Forgot password'), 'callback_data' => 'q:forgot_password'], ['text' => $this->tr($l, '📬 تواصل', '📬 Contact'), 'callback_data' => 'q:contact']],
            [['text' => $this->tr($l, '📚 تصفّح المواضيع', '📚 Browse topics'), 'callback_data' => 'tb'], ['text' => '🌐 العربية / English', 'callback_data' => 'lang:' . ($l === 'ar' ? 'en' : 'ar')]],
        ]];
    }

    // ───────────────────────── sessions ─────────────────────────

    /** @param array<string,mixed> $msg */
    private function session(int $chatId, array $msg): BotSession
    {
        $from = $msg['from'] ?? [];
        $detected = (string) ($from['language_code'] ?? '');
        $s = BotSession::firstOrCreate(
            ['channel' => 'telegram_chat', 'external_id' => (string) $chatId],
            ['uuid' => (string) Str::uuid(), 'language' => str_starts_with($detected, 'en') ? 'en' : 'ar']
        );
        $name = trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? ''));
        $s->forceFill([
            'telegram_username' => $from['username'] ?? $s->telegram_username,
            'display_name' => $name !== '' ? mb_substr($name, 0, 120) : $s->display_name,
            'last_seen_at' => now(),
        ])->save();

        return $s;
    }

    private function setLang(BotSession $s, string $lang): void
    {
        $st = (array) ($s->state ?? []);
        $st['lang_lock'] = $lang; // اختيار صريح: البوت يلتزم بيه
        $s->forceFill(['language' => $lang, 'state' => $st])->save();
    }

    /** بيدمج في state من غير ما يمسح lang_lock. @param array<string,mixed> $patch */
    private function mergeState(BotSession $s, array $patch): void
    {
        $st = array_merge((array) ($s->state ?? []), $patch);
        $st = array_filter($st, fn ($v) => $v !== null);
        $s->forceFill(['state' => $st ?: null])->save();
    }

    private function allowRate(BotSession $s): bool
    {
        $key = 'uipe_bot:tgc_rate:' . $s->id . ':' . now()->format('YmdHi');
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
