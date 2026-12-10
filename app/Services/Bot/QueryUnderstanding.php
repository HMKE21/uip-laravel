<?php

namespace App\Services\Bot;

/**
 * فهم اللغة للبوت (دون أي خدمة خارجية):
 *   1) مرادفات: كل مجموعة كلمات (عربي/إنجليزي/فرانكو/أخطاء شائعة) تعني الشيء نفسه، فـ "نسيت الباسورد" تطابق "forgot password" و"استرجاع كلمة المرور".
 *   2) نوايا الرسالة (intent): تغيير لغة الرد، طلب موظف بشري، "اشرح أكثر"، شكر/موافقة/مجاملة، شتيمة/إحباط، وأسئلة عن البوت نفسه.
 * تُطبَّع الكلمات وتُجذَّع بالطريقة نفسها في BotText حتى تتطابق المقارنة مع فهرس القاعدة.
 */
class QueryUnderstanding
{
    /** كل مجموعة = كلمات مترادفة (كلمة واحدة لكل عنصر). تُطبَّع وتُجذَّع تلقائيًا. */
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
        'report'    => ['تقرير', 'تقارير', 'report', 'reports'],
        'analysis'  => ['تحليل', 'تحليلات', 'analysis', 'analytics', 'analyze'],
        'image'     => ['صوره', 'صور', 'image', 'images', 'photo', 'picture', 'pic'],
        'dashboard' => ['داشبورد', 'dashboard', 'لوحه'],
        'search'    => ['بحث', 'ابحث', 'search', 'find', 'دور'],
        'publish'   => ['نشر', 'انشر', 'publish', 'post', 'بوست'],
        'approve'   => ['اعتماد', 'اعتمد', 'موافقه', 'approve', 'approval', 'accept', 'قبول'],
        'reject'    => ['رفض', 'ارفض', 'reject', 'decline', 'مرفوض', 'rejected'],
        'settings'  => ['اعدادات', 'settings', 'setting', 'ضبط', 'خيارات', 'options', 'preferences', 'تفضيلات'],
        'permission' => ['صلاحيه', 'صلاحيات', 'permission', 'permissions', 'access', 'وصول', 'اذن'],
        'phone'     => ['موبايل', 'رقم', 'تليفون', 'phone', 'number', 'mobile', 'هاتف'],
    ];

    /**
     * فرانكو-آراب (عربي بحروف لاتينية): الشكل اللاتيني الشائع => الكلمة العربية المكافئة.
     * الهدف: أن تُفهم "ezay arfa3 mashro3 el tkharog" كما تُفهم "ازاي ارفع مشروع التخرج".
     * الكلمات الإنجليزية الأصلية (upload/project/login…) ليست هنا لأنها تتطابق بنفسها؛ وكلمات اللغة العامة (ازاي/عايز/ده) تُعامَل كـ stopwords.
     */
    private const FRANCO = [
        'arfa3' => 'ارفع', 'arfaa' => 'ارفع', 'raf3' => 'رفع', 'rf3' => 'رفع',
        'a3mel' => 'اعمل', 'a3ml' => 'اعمل', 'a3mal' => 'اعمل', 'amel' => 'اعمل',
        'mashro3' => 'مشروع', 'mashroa' => 'مشروع', 'mashrou3' => 'مشروع', 'mashrooa' => 'مشروع',
        'mashari3' => 'مشروع', 'tkharog' => 'تخرج', 'takharog' => 'تخرج', 'tkharrog' => 'تخرج',
        'takharoj' => 'تخرج', 'tkhrg' => 'تخرج', 'nasit' => 'نسيت', 'nesit' => 'نسيت',
        'nseet' => 'نسيت', 'nesyt' => 'نسيت', 'nsyt' => 'نسيت', 'nsit' => 'نسيت',
        'bassword' => 'باسورد', 'basword' => 'باسورد', 'bassord' => 'باسورد', 'emtehan' => 'امتحان',
        'imtihan' => 'امتحان', 'emtihan' => 'امتحان', 'emtehanat' => 'امتحانات', 'imtihanat' => 'امتحانات',
        'darga' => 'درجه', 'daraga' => 'درجه', 'dargat' => 'درجات', 'daragat' => 'درجات',
        'natega' => 'نتيجه', 'nateega' => 'نتيجه', 'shahada' => 'شهاده', 'shehada' => 'شهاده',
        'sahada' => 'شهاده', 'shahadat' => 'شهادات', 'moshrf' => 'مشرف', 'moshref' => 'مشرف',
        'mushrif' => 'مشرف', 'doktor' => 'دكتور', 'dktor' => 'دكتور', 'taleb' => 'طالب',
        'talib' => 'طالب', 'talab' => 'طلاب', 'tolab' => 'طلاب', 'gam3a' => 'جامعه',
        'gam3ah' => 'جامعه', 'game3a' => 'جامعه', 'gamea' => 'جامعه', 'gam3ya' => 'جامعه',
        'gamaa' => 'جامعه', 'koleya' => 'كليه', 'kolia' => 'كليه', 'kolya' => 'كليه',
        'koliya' => 'كليه', 'mohadra' => 'محاضره', 'mohadara' => 'محاضره', 'mohadrat' => 'محاضرات',
        'gadwal' => 'جدول', 'gedwel' => 'جدول', 'gadual' => 'جدول', 'maw3ed' => 'موعد',
        'maawed' => 'موعد', 'mi3ad' => 'ميعاد', 'mee3ad' => 'ميعاد', 'taslim' => 'تسليم',
        'taslem' => 'تسليم', 'tasleem' => 'تسليم', 'hesab' => 'حساب', 'hisab' => 'حساب',
        'hesabi' => 'حساب', 'daf3' => 'دفع', 'dafa' => 'دفع', 'masrofat' => 'مصاريف',
        'masareef' => 'مصاريف', 'masarif' => 'مصاريف', 'mosa3da' => 'مساعده', 'mosaada' => 'مساعده',
        'musa3ada' => 'مساعده', 'sa3edny' => 'ساعدني', 'sa3dny' => 'ساعدني', 'eshtrak' => 'اشتراك',
        'ishtirak' => 'اشتراك', 'tasgeel' => 'تسجيل', 'tasjeel' => 'تسجيل', 'tasgil' => 'تسجيل',
        'sagel' => 'سجل', 'saggel' => 'سجل', 'dokhool' => 'دخول', 'dokhol' => 'دخول',
        'dukhool' => 'دخول', 'khorog' => 'خروج', 'khoroj' => 'خروج', 'moshkela' => 'مشكله',
        'mushkila' => 'مشكله', 'moshkla' => 'مشكله', 'mashakel' => 'مشكله', 'ghalat' => 'خطا',
        'ghlt' => 'خطا', 'sha8al' => 'شغال', 'shaghal' => 'شغال', 'ft7' => 'فتح',
        'efta7' => 'افتح', 'tahmeel' => 'تحميل', 'tahmil' => 'تحميل', 'nazzel' => 'نزل',
        'tanzeel' => 'تنزيل', 'e3dadat' => 'اعدادات', 'i3dadat' => 'اعدادات', 'lo8a' => 'لغه',
        'logha' => 'لغه', 'lugha' => 'لغه', 'ra2m' => 'رقم', 'raqm' => 'رقم',
        'telefon' => 'تليفون', 'ersal' => 'ارسال', 'ib3at' => 'ابعت', 'ab3at' => 'ابعت',
        'b3at' => 'ابعت', 'ba3at' => 'ابعت', 'rasayel' => 'رسائل', 'resala' => 'رساله',
        'resalah' => 'رساله', 'shat' => 'شات', 'e3lan' => 'اعلان', 'eshaar' => 'اشعار',
        'ish3ar' => 'اشعار', 'eshaarat' => 'اشعارات', 'ta3del' => 'تعديل', 'ta3deel' => 'تعديل',
        'eddel' => 'عدل', 'a3del' => 'عدل', 'ghayar' => 'غير', 'ghyr' => 'غير',
        'ems7' => 'امسح', 'emsa7' => 'امسح', 'ams7' => 'امسح', 'mas7' => 'مسح',
        'hazf' => 'حذف', 'ahzef' => 'احذف', 'amaan' => 'امان', 'aman' => 'امان',
        'ekhtraq' => 'اختراق', 'ikhtiraq' => 'اختراق', 'ektrak' => 'اختراق', 'ma7zoor' => 'محظور',
        'mahzoor' => 'محظور', 'bloked' => 'محظور', 'ha4r' => 'حظر', 'hazr' => 'حظر',
        'tafeel' => 'تفعيل', 'taf3eel' => 'تفعيل', 'tafeal' => 'تفعيل', 'ta2keed' => 'تاكيد',
        'takeed' => 'تاكيد', 'kod' => 'كود', 'ostaz' => 'استاذ', 'ostaaz' => 'استاذ',
        'm3eed' => 'معيد', 'ma3eed' => 'معيد', 'ajtema3' => 'اجتماع', 'egtema3' => 'اجتماع',
        'igtimaa' => 'اجتماع', 'mekalma' => 'مكالمه', 'mokalma' => 'مكالمه', 'sora' => 'صوره',
        'sorah' => 'صوره', 'suwar' => 'صور', 'malaf' => 'ملف', 'malafat' => 'ملفات',
        'fidyo' => 'فيديو', 'ta2deem' => 'تقديم', 'taqdeem' => 'تقديم', 'ba2dem' => 'قدم',
        'a2dem' => 'قدم', 'qadem' => 'قدم', 'e3tmad' => 'اعتماد', 'i3timad' => 'اعتماد',
        'mwafaqa' => 'موافقه', 'mowafa2a' => 'موافقه', 'rafd' => 'رفض', 'marfood' => 'مرفوض',
        'taqrir' => 'تقرير', 'ta2rir' => 'تقرير', 'taqarir' => 'تقارير', 'ta2areer' => 'تقارير',
        'tahlil' => 'تحليل', 'ta7lil' => 'تحليل', 'sal7ya' => 'صلاحيه', 'salahiya' => 'صلاحيه',
        'salahyat' => 'صلاحيات', 'sla7yat' => 'صلاحيات', 'sal7yat' => 'صلاحيات', 'bayanat' => 'بيانات',
        'khososeya' => 'خصوصيه', 'khususiya' => 'خصوصيه', 'jehaz' => 'جهاز', 'gehaz' => 'جهاز',
        'agheza' => 'اجهزه', 'ta6bee2' => 'تطبيق', 'tatbeeq' => 'تطبيق', 'tatbiq' => 'تطبيق',
        'mawqe3' => 'موقع', 'mow2e3' => 'موقع', 'talab3' => 'طلب', 'gdid' => 'جديد',
        'gedeed' => 'جديد', 'gdeed' => 'جديد', 'tawasol' => 'تواصل', 'tawasal' => 'تواصل',
        'twasl' => 'تواصل', 'dawra' => 'دوره', 'kors' => 'كورس', 'mada' => 'ماده',
        'mawad' => 'مواد', 'maqarrar' => 'مقرر', 'hodor' => 'حضور', 'hudoor' => 'حضور',
        'ghiab' => 'غياب', 'ghyab' => 'غياب', 'ghesh' => 'غش', 'gheshsh' => 'غش',
        'maktaba' => 'مكتبه', 'maktabty' => 'مكتبه', 'nemoza' => 'نموذج', 'namozag' => 'نموذج',
        'bost' => 'بوست',
    ];

    /** @var array<string,string>|null شكل لاتيني مطبّع => عربي */
    private ?array $francoMap = null;

    /**
     * كلمات الاستعلام اللاتينية (فرانكو) => توكنز عربية مكافئة (مطبّعة ومجذّعة) كي تتطابق مع فهرس القاعدة.
     *
     * @return list<string>
     */
    public function francoTokens(string $norm): array
    {
        if (!config('bot.nlu.franco', true) || $norm === '' || !preg_match('/[a-z]/', $norm)) {
            return [];
        }
        if ($this->francoMap === null) {
            $this->francoMap = [];
            foreach (self::FRANCO as $k => $v) {
                $this->francoMap[$this->text->normalize((string) $k)] = (string) $v;
            }
        }
        $out = [];
        foreach (preg_split('/\s+/u', $norm, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w) {
            if (!isset($this->francoMap[$w])) {
                continue;
            }
            foreach ($this->text->tokens($this->francoMap[$w], false) as $t) {
                $out[$t] = true;
            }
        }

        return array_keys($out);
    }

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
     * مرادفات كل كلمة في الاستعلام (دون الكلمة نفسها).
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
     * نية الرسالة إن لم تكن سؤالًا عن محتوى. تُرجع null إذا كانت الرسالة سؤالًا عاديًا.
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
        // طلب موظف بشري / دعم مباشر
        if ($has(['عايز اكلم حد', 'عاوز اكلم حد', 'اكلم حد', 'كلم حد', 'اتواصل مع حد', 'عايز دعم', 'دعم فني', 'خدمه العملاء', 'مسؤول حقيقي', 'شخص حقيقي', 'talk to a human', 'talk to human', 'human please', 'real person', 'speak to someone', 'customer support', 'live agent', 'contact support', 'human agent', 'agent'])) {
            return ['kind' => 'human'];
        }
        // اشرح أكثر
        if ($has(['اكتر', 'تفاصيل اكتر', 'اشرح اكتر', 'وضح اكتر', 'كمل', 'كمّل', 'وبعدين', 'اشرحلي اكتر', 'more', 'more details', 'tell me more', 'explain more', 'elaborate', 'go on', 'continue', 'details'])) {
            return ['kind' => 'more'];
        }
        // "ليس هذا" / "خطأ" / "لم أفهم": الإجابة السابقة لم تكن المقصودة
        if (in_array($norm, ['مش ده', 'مش دي', 'مش كده', 'غلط', 'لا غلط', 'wrong', 'no', 'nope', 'مش فاهم', 'مفهمتش', 'مش واضح', 'i dont understand', 'not clear'], true)
            || ($words <= 6 && $has(['مش ده قصدي', 'مش اللي قصدته', 'مش اللي عايزه', 'اجابه غلط', 'مش قصدي', 'not what i asked', 'wrong answer', 'thats wrong', 'not what i meant', 'no not that']))) {
            return ['kind' => 'wrong'];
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
        // من صنع البوت / بماذا يعمل (نردّ بسياسة الـ small talk نفسها في العقل، لكن نعلّم النية)
        if ($has(['مين صنعك', 'مين عملك', 'مين طورك', 'who made you', 'who built you', 'who created you', 'who developed you'])) {
            return ['kind' => 'maker'];
        }

        return null;
    }
}
