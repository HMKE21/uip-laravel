<?php

namespace App\Services\Bot;

/**
 * فهم اللغة للبوت (من غير أي خدمة خارجية):
 *   1) مرادفات: كل مجموعة كلمات (عربي/إنجليزي/فرانكو/أخطاء شائعة) بتعني نفس الحاجة، فـ "نسيت الباسورد" بتطابق "forgot password" و"استرجاع كلمة المرور".
 *   2) نوايا الرسالة (intent): تغيير لغة الرد، طلب بشر، "اشرح أكتر"، شكر/موافقة/مجاملة، شتيمة/إحباط، وأسئلة عن البوت نفسه.
 * الكلمات بتتطبّع وتتجذّع بنفس BotText عشان المقارنة مع فهرس القاعدة تبقى متطابقة.
 */
class QueryUnderstanding
{
    /** كل مجموعة = كلمات مترادفة (كلمة واحدة لكل عنصر). بتتطبّع وتتجذّع تلقائيًا. */
    private const GROUPS = [
        'upload'    => ['رفع', 'ارفع', 'ارفعه', 'upload', 'submit', 'تقديم', 'قدم', 'ابعت', 'send'],
        'create'    => ['انشاء', 'انشئ', 'اعمل', 'عمل', 'create', 'new', 'جديد', 'add', 'اضافه', 'ضيف', 'make'],
        'password'  => ['باسورد', 'password', 'passwd', 'pwd', 'pass', 'سر', 'مرور', 'بسورد', 'passcode'],
        'forgot'    => ['نسيت', 'نسي', 'forgot', 'forget', 'forgotten', 'ضاع', 'ضيعت', 'lost', 'استرجاع', 'استعاده', 'recover', 'recovery', 'reset', 'ريسيت', 'استرداد'],
        'login'     => ['دخول', 'login', 'signin', 'ادخل', 'لوجين', 'لوجن', 'logon'],
        'register'  => ['register', 'signup', 'سجل', 'تسجيل', 'اشتراك', 'عضويه'],
        'logout'    => ['خروج', 'logout', 'signout', 'اخرج'],
        'project'   => ['مشروع', 'مشاريع', 'project', 'projects', 'بروجكت', 'برجكت', 'مشروعي'],
        'exam'      => ['امتحان', 'امتحانات', 'exam', 'exams', 'test', 'quiz', 'اختبار', 'كويز', 'midterm'],
        'grade'     => ['درجه', 'درجات', 'grade', 'grades', 'marks', 'score', 'نتيجه', 'result', 'results', 'علامات', 'نمره'],
        'certificate' => ['شهاده', 'شهادات', 'certificate', 'cert', 'diploma', 'سيرتيفيكت'],
        'graduation' => ['تخرج', 'graduation', 'graduate', 'graduating'],
        'meeting'   => ['اجتماع', 'اجتماعات', 'meeting', 'meetings', 'ميتنج', 'meet', 'لقاء'],
        'call'      => ['مكالمه', 'call', 'اتصال', 'voice', 'كول'],
        'message'   => ['رساله', 'رسائل', 'message', 'messages', 'chat', 'شات', 'محادثه', 'دردشه', 'msg'],
        'notification' => ['اشعار', 'اشعارات', 'notification', 'notifications', 'تنبيه', 'تنبيهات', 'notif'],
        'delete'    => ['حذف', 'احذف', 'امسح', 'مسح', 'delete', 'remove', 'ازاله', 'شيل'],
        'edit'      => ['تعديل', 'عدل', 'edit', 'modify', 'update', 'تحديث', 'غير', 'تغيير', 'change'],
        'error'     => ['خطا', 'مشكله', 'error', 'problem', 'issue', 'bug', 'عطل', 'عطلان', 'ايرور', 'fail', 'failed', 'فشل', 'معلق'],
        'slow'      => ['بطيء', 'بطيئ', 'slow', 'تقيل', 'lag', 'laggy', 'تهنيج', 'بيهنج', 'hang', 'freeze', 'بطء'],
        'help'      => ['مساعده', 'help', 'ساعدني', 'support', 'دعم', 'assistance'],
        'contact'   => ['تواصل', 'contact', 'كلم', 'reach', 'اتواصل'],
        'email'     => ['ايميل', 'email', 'بريد', 'mail', 'اميل', 'الكتروني'],
        'account'   => ['حساب', 'account', 'اكونت', 'حسابي'],
        'profile'   => ['بروفايل', 'profile', 'صفحتي'],
        'security'  => ['امان', 'امن', 'security', 'حمايه', 'protection', 'secure', 'تامين'],
        'hacked'    => ['اختراق', 'hack', 'hacked', 'مخترق', 'هاك', 'تهكير', 'compromised', 'سرقه', 'stolen'],
        'blocked'   => ['حظر', 'محظور', 'block', 'blocked', 'banned', 'ban', 'مقفول', 'قفل', 'locked', 'lock', 'suspended', 'موقوف'],
        'verify'    => ['تحقق', 'verify', 'verification', 'تفعيل', 'activate', 'activation', 'تاكيد', 'confirm', 'otp'],
        'file'      => ['ملف', 'ملفات', 'file', 'files', 'مرفق', 'attachment'],
        'video'     => ['فيديو', 'video', 'مقطع', 'فيديوهات', 'videos'],
        'play'      => ['تشغيل', 'play', 'شغل', 'playback'],
        'price'     => ['سعر', 'price', 'تكلفه', 'cost', 'فلوس', 'مجاني', 'free', 'مدفوع', 'paid', 'subscription', 'باقه'],
        'download'  => ['تنزيل', 'download', 'نزل', 'حمل', 'تحميل'],
        'university' => ['جامعه', 'university', 'uni'],
        'faculty'   => ['كليه', 'faculty', 'college'],
        'supervisor' => ['مشرف', 'supervisor', 'advisor'],
        'doctor'    => ['دكتور', 'doctor', 'استاذ', 'professor', 'مدرس', 'teacher', 'instructor', 'معيد'],
        'student'   => ['طالب', 'student', 'طلاب', 'students', 'طلبه'],
        'admin'     => ['ادمن', 'admin', 'مسؤول', 'administrator', 'مدير'],
        'language'  => ['لغه', 'language', 'عربي', 'arabic', 'انجليزي', 'english', 'لغات'],
        'theme'     => ['داكن', 'dark', 'مظلم', 'ليلي', 'theme', 'ثيم', 'مظهر'],
        'app'       => ['تطبيق', 'app', 'application', 'موبايل', 'mobile', 'ابلكيشن'],
        'platform'  => ['موقع', 'website', 'site', 'ويبسايت', 'منصه', 'platform'],
        'bot'       => ['بوت', 'bot', 'مساعد', 'assistant', 'روبوت'],
        'team'      => ['فريق', 'team', 'جروب', 'group', 'مجموعه', 'مجموعات', 'groups', 'تيم'],
        'deadline'  => ['موعد', 'deadline', 'ميعاد', 'تسليم', 'due'],
        'attendance' => ['حضور', 'attendance', 'غياب', 'absence'],
        'fees'      => ['مصاريف', 'fees', 'رسوم', 'tuition', 'دفع', 'payment', 'pay'],
        'timetable' => ['جدول', 'timetable', 'schedule', 'محاضرات', 'lectures'],
        'course'    => ['مقرر', 'مقررات', 'course', 'courses', 'ماده', 'مواد'],
        'join'      => ['انضمام', 'join', 'انضم'],
        'link'      => ['ربط', 'link', 'اربط', 'connect'],
        'telegram'  => ['تليجرام', 'telegram', 'تيليجرام', 'تلجرام', 'تلغرام'],
        'github'    => ['جيتهاب', 'github', 'جت', 'git'],
        'twofactor' => ['2fa', 'مصادقه', 'authenticator', 'ثنائي'],
        'device'    => ['جهاز', 'device', 'اجهزه', 'devices', 'جلسه', 'جلسات', 'session', 'sessions'],
        'privacy'   => ['خصوصيه', 'privacy', 'بيانات', 'data'],
        'cheat'     => ['غش', 'cheat', 'cheating'],
        'camera'    => ['كاميرا', 'camera', 'ميكروفون', 'mic', 'microphone'],
        'share'     => ['مشاركه', 'share', 'sharing', 'شاشه', 'screen'],
        'mypc'      => ['mypc', 'جهازي', 'سطح', 'desktop'],
        'ai'        => ['ذكاء', 'ai', 'اصطناعي', 'gemini'],
    ];

    /** @var array<string,list<string>>|null token => مرادفاته (مطبّعة ومجذّعة) */
    private ?array $map = null;

    public function __construct(private BotText $text)
    {
    }

    /** @return array<string,list<string>> */
    private function map(): array
    {
        if ($this->map !== null) {
            return $this->map;
        }
        $groups = [];
        foreach (self::GROUPS as $name => $words) {
            $stems = [];
            foreach ($words as $w) {
                $s = $this->text->stem($this->text->normalize($w));
                if ($s !== '') {
                    $stems[$s] = true;
                }
            }
            $groups[$name] = array_keys($stems);
        }
        $map = [];
        foreach ($groups as $stems) {
            foreach ($stems as $s) {
                foreach ($stems as $o) {
                    if ($o !== $s) {
                        $map[$s][$o] = true;
                    }
                }
            }
        }
        $this->map = array_map(fn ($v) => array_keys($v), $map);

        return $this->map;
    }

    /**
     * مرادفات كل كلمة في الاستعلام (من غير الكلمة نفسها).
     *
     * @param list<string> $tokens
     * @return array<string,list<string>>
     */
    public function synonymsFor(array $tokens): array
    {
        if (!config('bot.nlu.synonyms', true)) {
            return [];
        }
        $m = $this->map();
        $out = [];
        foreach ($tokens as $t) {
            if (isset($m[$t])) {
                $out[$t] = array_slice($m[$t], 0, 12);
            }
        }

        return $out;
    }

    /**
     * نية الرسالة لو كانت مش سؤال عن محتوى. بترجّع null لو الرسالة سؤال عادي.
     *
     * @return array{kind:string,lang?:string}|null
     */
    public function intent(string $norm): ?array
    {
        $words = $norm === '' ? 0 : substr_count($norm, ' ') + 1;
        if ($words > 9) {
            return null;
        }
        $has = fn (array $phrases) => (bool) array_filter($phrases, fn ($p) => $norm === $p || preg_match('/(^| )' . preg_quote($p, '/') . '( |$)/u', $norm));

        // تغيير لغة الرد
        if (($words <= 6 && $has(['رد بالانجليزي', 'رد بالانجليزيه', 'كلمني بالانجليزي', 'كلمني انجليزي', 'in english', 'speak english', 'answer in english', 'reply in english', 'english please', 'switch to english', 'change language to english']))
            || ($words <= 2 && $has(['بالانجليزي', 'بالانجليزيه', 'انجليزي', 'english']))) {
            return ['kind' => 'lang', 'lang' => 'en'];
        }
        if (($words <= 6 && $has(['رد بالعربي', 'كلمني بالعربي', 'كلمني عربي', 'in arabic', 'speak arabic', 'answer in arabic', 'reply in arabic', 'arabic please', 'switch to arabic', 'change language to arabic']))
            || ($words <= 2 && $has(['بالعربي', 'بالعربيه', 'عربي', 'arabic']))) {
            return ['kind' => 'lang', 'lang' => 'ar'];
        }
        // طلب بشر / دعم مباشر
        if ($has(['عايز اكلم حد', 'عاوز اكلم حد', 'اكلم حد', 'كلم حد', 'اتواصل مع حد', 'عايز دعم', 'دعم فني', 'خدمه العملاء', 'مسؤول حقيقي', 'شخص حقيقي', 'talk to a human', 'talk to human', 'human please', 'real person', 'speak to someone', 'customer support', 'live agent', 'contact support', 'human agent', 'agent'])) {
            return ['kind' => 'human'];
        }
        // اشرح أكتر
        if ($has(['اكتر', 'تفاصيل اكتر', 'اشرح اكتر', 'وضح اكتر', 'كمل', 'كمّل', 'وبعدين', 'اشرحلي اكتر', 'more', 'more details', 'tell me more', 'explain more', 'elaborate', 'go on', 'continue', 'details'])) {
            return ['kind' => 'more'];
        }
        // شتيمة / إحباط من البوت
        if ($has(['غبي', 'انت غبي', 'مش بتفهم', 'مبتفهمش', 'بتفهم ايه', 'استغفر الله', 'تافه', 'اسوا بوت', 'you are stupid', 'stupid bot', 'useless', 'you suck', 'dumb bot', 'you dont understand', 'worst bot', 'idiot'])) {
            return ['kind' => 'frustrated'];
        }
        // مجاملة
        if ($has(['انت جامد', 'انت رائع', 'ممتاز', 'برافو', 'احسنت', 'عبقري', 'great bot', 'good bot', 'you are great', 'awesome', 'nice bot', 'well done', 'perfect', 'amazing'])) {
            return ['kind' => 'compliment'];
        }
        // موافقة / إقرار
        if ($has(['تمام', 'اوكي', 'اوك', 'ok', 'okay', 'طيب', 'حاضر', 'فهمت', 'got it', 'understood', 'fine', 'alright', 'cool', 'حلو', 'ماشي', 'good'])
            && $words <= 3) {
            return ['kind' => 'ack'];
        }
        // مين عمل البوت / بيشتغل بإيه (بنرد بنفس سياسة الـ small talk في المخ، لكن نعلّم النية)
        if ($has(['مين صنعك', 'مين عملك', 'مين طورك', 'who made you', 'who built you', 'who created you', 'who developed you'])) {
            return ['kind' => 'maker'];
        }

        return null;
    }
}
