<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Comms\CommConfigService;
use App\Services\Comms\CommNotifier;
use App\Services\Comms\CommUserPreferences;
use App\Services\Comms\OtpDelivery;
use App\Services\Comms\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * /api/v1/account/comms-preferences — تفضيلات قناة الـ SMS للمستخدم الحالي (أي دور).
 *   GET  الحالة: التفضيلات + حالة الرقم + هل فيه مزوّد SMS + الفئات اللي الأدمن مفعّل ليها SMS إجباري
 *   PUT  {enabled?, categories?[], min_priority?, quiet_mode?: inherit|custom|off, quiet_start?, quiet_end?}
 *
 * الـ SMS محتاج رقم متوثّق (POST /v1/account/phone/start ثم /confirm). التفضيلات بتتحفظ حتى لو الرقم لسه مش متوثّق،
 * لكن مفيش SMS بيتبعت قبل التوثيق.
 */
class CommsPreferencesApiController extends Controller
{
    private const LABELS = [
        'security'   => ['ar' => 'الأمان وتسجيل الدخول', 'en' => 'Security & sign-in'],
        'exams'      => ['ar' => 'الامتحانات', 'en' => 'Exams'],
        'fees'       => ['ar' => 'المصروفات', 'en' => 'Fees'],
        'projects'   => ['ar' => 'مشاريع التخرج', 'en' => 'Graduation projects'],
        'university' => ['ar' => 'إعلانات الجامعة', 'en' => 'University announcements'],
        'system'     => ['ar' => 'النظام', 'en' => 'System'],
    ];

    public function __construct(
        private CommUserPreferences $prefs,
        private CommNotifier $notifier,
        private CommConfigService $config,
    ) {
    }

    private function user(Request $r): ?object
    {
        return DB::table('users')->where('id', (int) $r->attributes->get('uip_user_id'))->first();
    }

    private function payload(object $user): array
    {
        $uid = (int) $user->id;
        $verified = OtpDelivery::verifiedPhone($user);
        $uni = OtpDelivery::universityIdFor($uid);
        $forced = [];
        foreach (CommUserPreferences::CATEGORIES as $cat) {
            // البند 4: وضع الجامعة (لو اتظبط) بيغطّي على العام.
            if (CommNotifier::modeHasSms($this->notifier->adminMode(CommNotifier::purposeFor($cat), $uni))) {
                $forced[] = $cat;
            }
        }

        return [
            'preferences' => $this->prefs->get($uid),
            'categories' => array_map(fn ($c) => ['key' => $c, 'label' => self::LABELS[$c], 'forced_by_admin' => in_array($c, $forced, true)], CommUserPreferences::CATEGORIES),
            'priorities' => CommUserPreferences::PRIORITIES,
            'phone' => [
                'number' => $user->phone ? PhoneNumber::mask((string) (PhoneNumber::normalize((string) $user->phone) ?? $user->phone)) : null,
                'verified' => $verified !== null,
            ],
            'sms_available' => app(\App\Services\Comms\CommTenantService::class)->smsEnabled($uni) && $this->config->resolve($uni) !== null,
            'effective_quiet_hours' => $this->prefs->quietHours($uid),
        ];
    }

    public function show(Request $r)
    {
        $u = $this->user($r);

        return $u ? $this->apiSuccess($this->payload($u)) : $this->apiError('Not found.', null, 404);
    }

    public function update(Request $r)
    {
        $u = $this->user($r);
        if (!$u) {
            return $this->apiError('Not found.', null, 404);
        }
        $r->validate([
            'enabled' => 'sometimes|boolean',
            'categories' => 'sometimes|array|max:12',
            'categories.*' => 'string|in:' . implode(',', CommUserPreferences::CATEGORIES),
            'min_priority' => 'sometimes|string|in:' . implode(',', CommUserPreferences::PRIORITIES),
            'quiet_mode' => 'sometimes|string|in:inherit,custom,off',
            'quiet_start' => ['sometimes', 'nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'quiet_end' => ['sometimes', 'nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
        ]);
        $this->prefs->set((int) $u->id, $r->only(['enabled', 'categories', 'min_priority', 'quiet_mode', 'quiet_start', 'quiet_end']));

        return $this->apiSuccess($this->payload($u), 'Preferences updated successfully.');
    }
}
