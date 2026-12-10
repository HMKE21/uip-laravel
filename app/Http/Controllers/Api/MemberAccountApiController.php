<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Repositories\SettingRepository;
use App\Repositories\UserRepository;
use App\Services\AccountLifecycleService;
use App\Services\AccountRecoveryOtp;
use App\Services\AuditLogService;
use App\Services\Comms\OtpDelivery;
use App\Services\FileUploadService;
use App\Services\MailService;
use App\Services\NotificationPreferencesService;
use App\Services\PasswordPolicyService;
use App\Services\TwoFactorService;
use App\Support\BilingualName;
use App\Support\OtpGuard;
use App\Support\SecurityLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * حساب العضو العام: /api/v1/account/* (بروفايل، صورة، تفضيلات، كلمة سر، 2FA، حذف الحساب).
 * الجلسات وتغيير الإيميل بيستخدموا المسارات الموجودة auth/sessions و auth/email-change (مفتوحة للعضو أصلًا).
 * role=member بيتفحص جوه كل ميثود (القسم account كله مفتوح للعضو في config/member.php، فمفيش حماية تانية).
 */
class MemberAccountApiController extends Controller
{
    private const AVATAR_MAX_KB = 3072;

    public function __construct(
        private UserRepository $users,
        private SettingRepository $settings,
        private PasswordPolicyService $passwordPolicy,
        private AuditLogService $auditLog,
        private TwoFactorService $twoFactor,
        private NotificationPreferencesService $notifications,
        private AccountLifecycleService $lifecycle,
        private AccountRecoveryOtp $otp,
        private MailService $mail,
        private FileUploadService $uploads
    ) {
    }

    private function member(Request $r)
    {
        return $r->attributes->get('uip_role') === 'member' ? null : $this->apiError('Members only.', null, 403);
    }

    private function uid(Request $r): int
    {
        return (int) $r->attributes->get('uip_user_id');
    }

    private function isAr(Request $r): bool
    {
        return BilingualName::localeOf($r) === 'ar';
    }

    private function profile(User $u): array
    {
        return [
            'id' => (int) $u->id, 'uuid' => $u->uuid, 'full_name' => $u->full_name, 'name_ar' => $u->name_ar, 'name_en' => $u->name_en,
            'email' => $u->email, 'phone' => $u->phone, 'avatar_path' => $u->avatar_path, 'status' => $u->status,
            'email_verified' => $u->email_verified_at !== null, 'created_at' => (string) $u->created_at,
            'preferred_language' => $u->preferred_language, 'theme_preference' => $u->theme_preference,
        ];
    }

    private function passwordRequiredFor(int $userId): bool
    {
        $social = DB::table('user_social_accounts')->where('user_id', $userId)->exists();
        $setOwn = DB::table('password_history')->where('user_id', $userId)->exists();

        return !($social && !$setOwn);
    }

    /** GET /api/v1/account/profile: كل بيانات صفحة الإعدادات في طلب واحد. */
    public function show(Request $r)
    {
        if ($e = $this->member($r)) return $e;
        $id = $this->uid($r);
        $u = User::find($id);
        if (!$u) return $this->apiError('User not found.', null, 404);

        return $this->apiSuccess([
            'profile' => $this->profile($u),
            'email_notifications' => $this->settings->get('email_notifications', 'user', $id, '1') === '1',
            'two_factor' => $this->twoFactor->status($id),
            'account_deletion' => ['password_required' => $this->passwordRequiredFor($id)],
            'notification_categories' => $this->notifications->categoryLabels(),
            'muted_categories' => $this->notifications->mutedCategoriesFor($id),
            'digest_frequency' => $this->notifications->digestFrequencyFor($id),
            'quiet_hours' => $this->notifications->quietHoursFor($id),
        ], 'OK');
    }

    /** PATCH /api/v1/account/profile {name_ar, name_en}: الإيميل من auth/email-change، والموبايل مش بيتغيّر من هنا (محتاج تأكيد). */
    public function update(Request $r)
    {
        if ($e = $this->member($r)) return $e;
        $locale = BilingualName::localeOf($r);
        $names = BilingualName::resolve($r->input('name_ar'), $r->input('name_en'), $locale);
        if (!$names['ok']) return $this->apiError((string) reset($names['errors']), $names['errors'], 422);

        $id = $this->uid($r);
        $u = User::find($id);
        if (!$u) return $this->apiError('User not found.', null, 404);
        $old = ['name_ar' => $u->name_ar, 'name_en' => $u->name_en];
        $u->fill(['name_ar' => $names['name_ar'], 'name_en' => $names['name_en'], 'full_name' => $names['full_name']])->save();
        $this->auditLog->record($id, 'member.profile_update', 'User', $id, $old, ['name_ar' => $names['name_ar'], 'name_en' => $names['name_en']]);

        return $this->apiSuccess($this->profile($u->fresh()), $this->isAr($r) ? 'تم حفظ البيانات.' : 'Profile saved.');
    }

    /** POST /api/v1/account/avatar (multipart: avatar). صورة عادية، من غير شرط 4×6 بتاع صور الطلبة. */
    public function uploadAvatar(Request $r)
    {
        if ($e = $this->member($r)) return $e;
        $ar = $this->isAr($r);
        $file = $r->file('avatar');
        if (!$file) return $this->apiError($ar ? 'ارفع صورة.' : 'An image is required.', null, 422);
        $path = $file->getRealPath();
        $info = $path ? @getimagesize($path) : false;
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            return $this->apiError($ar ? 'يجب أن تكون الصورة بصيغة JPG أو PNG أو WebP.' : 'The photo must be JPG, PNG or WebP.', null, 422);
        }
        $id = $this->uid($r);
        $u = User::find($id);
        if (!$u) return $this->apiError('User not found.', null, 404);
        try {
            $stored = $this->uploads->store($file, 'avatars', (string) $id, self::AVATAR_MAX_KB, ['jpg', 'jpeg', 'png', 'webp']);
        } catch (\RuntimeException $ex) {
            return $this->apiError($ex->getMessage(), null, 422);
        }
        if ($u->avatar_path) $this->uploads->delete($u->avatar_path);
        $u->fill(['avatar_path' => $stored['stored_path']])->save();

        return $this->apiSuccess(['avatar_path' => $stored['stored_path']], $ar ? 'تم تحديث الصورة.' : 'Photo updated.');
    }

    /** DELETE /api/v1/account/avatar */
    public function removeAvatar(Request $r)
    {
        if ($e = $this->member($r)) return $e;
        $u = User::find($this->uid($r));
        if (!$u) return $this->apiError('User not found.', null, 404);
        if ($u->avatar_path) $this->uploads->delete($u->avatar_path);
        $u->fill(['avatar_path' => null])->save();

        return $this->apiSuccess(null, $this->isAr($r) ? 'تم حذف الصورة.' : 'Photo removed.');
    }

    /** PATCH /api/v1/account/preferences {preferred_language, theme_preference, email_notifications} */
    public function preferences(Request $r)
    {
        if ($e = $this->member($r)) return $e;
        $id = $this->uid($r);
        $u = User::find($id);
        if (!$u) return $this->apiError('User not found.', null, 404);
        $fill = [];
        if (in_array($r->input('preferred_language'), ['ar', 'en'], true)) $fill['preferred_language'] = $r->input('preferred_language');
        if (in_array($r->input('theme_preference'), ['light', 'dark'], true)) $fill['theme_preference'] = $r->input('theme_preference');
        if ($fill) $u->fill($fill)->save();
        if ($r->has('email_notifications')) $this->settings->set('email_notifications', $r->boolean('email_notifications') ? '1' : '0', 'user', $id);

        return $this->apiSuccess(['preferred_language' => $u->preferred_language, 'theme_preference' => $u->theme_preference,
            'email_notifications' => $this->settings->get('email_notifications', 'user', $id, '1') === '1'], $this->isAr($r) ? 'تم الحفظ.' : 'Saved.');
    }

    /** PATCH /api/v1/account/notification-preferences */
    public function notificationPreferences(Request $r)
    {
        if ($e = $this->member($r)) return $e;
        $id = $this->uid($r);
        $all = array_keys($this->notifications->categoryLabels());
        $muted = array_diff($all, array_map('strval', (array) $r->input('enabled_categories', [])));
        $this->notifications->setMutedCategories($id, $muted);
        $digest = (string) $r->input('digest_frequency', 'immediate');
        $this->notifications->setDigestFrequency($id, $digest);
        $qs = trim((string) $r->input('quiet_hours_start', ''));
        $qe = trim((string) $r->input('quiet_hours_end', ''));
        $this->notifications->setQuietHours($id, $qs ?: null, $qe ?: null);

        return $this->apiSuccess(['muted_categories' => array_values($muted), 'digest_frequency' => $digest,
            'quiet_hours' => ['start' => $qs ?: null, 'end' => $qe ?: null]], $this->isAr($r) ? 'تم الحفظ.' : 'Saved.');
    }

    /** PATCH /api/v1/account/password {current_password, new_password, new_password_confirmation} */
    public function password(Request $r)
    {
        if ($e = $this->member($r)) return $e;
        $ar = $this->isAr($r);
        $v = Validator::make($r->all(), ['current_password' => 'required|string', 'new_password' => 'required|string|min:8|confirmed']);
        if ($v->fails()) return $this->apiError($v->errors()->first(), $v->errors()->toArray(), 422);
        $d = $v->validated();
        $id = $this->uid($r);
        $u = User::find($id);
        if (!$u || !password_verify($d['current_password'], (string) $u->password_hash)) {
            return $this->apiError($ar ? 'كلمة السر الحالية غير صحيحة.' : 'Current password is incorrect.', null, 422);
        }
        try {
            $this->passwordPolicy->assertValid($d['new_password']);
            $this->passwordPolicy->assertNotReused($u->id, $d['new_password']);
        } catch (\InvalidArgumentException $ex) {
            return $this->apiError($ex->getMessage(), null, 422);
        }
        $hash = password_hash($d['new_password'], PASSWORD_BCRYPT);
        $this->users->updatePassword($u->id, $hash);
        $this->passwordPolicy->recordPasswordChange($u->id, $hash);
        $this->auditLog->record($id, 'member.password_change', 'User', $id);

        return $this->apiSuccess(null, $ar ? 'تم تغيير كلمة السر.' : 'Password changed.');
    }

    /** POST /api/v1/account/2fa/setup */
    public function twoFactorSetup(Request $r)
    {
        if ($e = $this->member($r)) return $e;
        $id = $this->uid($r);
        if ($this->twoFactor->status($id)['enabled']) return $this->apiError($this->isAr($r) ? 'التحقق بخطوتين مفعّل بالفعل.' : 'Two-factor authentication is already enabled.', null, 422);
        $u = User::find($id);

        return $this->apiSuccess($this->twoFactor->generateSetup($id, (string) $u->email), 'OK');
    }

    /** POST /api/v1/account/2fa/confirm {setup_token, code} */
    public function twoFactorConfirm(Request $r)
    {
        if ($e = $this->member($r)) return $e;
        $id = $this->uid($r);
        $codes = $this->twoFactor->confirmSetup($id, (string) $r->input('setup_token'), trim((string) $r->input('code')));
        if ($codes === null) return $this->apiError($this->isAr($r) ? 'الرمز غير صحيح أو انتهت صلاحية الطلب. حاول مرة أخرى.' : 'That code did not match, or the setup request expired.', null, 422);
        $this->auditLog->record($id, 'member.two_factor_enabled', 'User', $id);

        return $this->apiSuccess(['recovery_codes' => $codes], 'OK', 201);
    }

    /** POST /api/v1/account/2fa/disable {current_password} */
    public function twoFactorDisable(Request $r)
    {
        if ($e = $this->member($r)) return $e;
        $id = $this->uid($r);
        if (!$this->twoFactor->disable($id, (string) $r->input('current_password'))) {
            return $this->apiError($this->isAr($r) ? 'كلمة السر غير صحيحة، التحقق بخطوتين ما زال مفعّلًا.' : 'Incorrect password — two-factor authentication was not disabled.', null, 422);
        }
        $this->auditLog->record($id, 'member.two_factor_disabled', 'User', $id);

        return $this->apiSuccess(null, 'OK');
    }

    /** @return array{0:?User,1:?\Illuminate\Http\JsonResponse} */
    private function checkDeletionPassword(Request $r, int $id): array
    {
        $ar = $this->isAr($r);
        $user = User::find($id);
        if (!$user) return [null, $this->apiError('User not found.', null, 404)];
        if ($this->passwordRequiredFor($id)) {
            $scope = 'delete-pw:' . $id;
            if ($left = OtpGuard::blockedSeconds($scope)) return [null, $this->apiError(OtpGuard::message($ar, $left), null, 429)];
            if (!password_verify((string) $r->input('password', ''), (string) $user->password_hash)) {
                $blocked = OtpGuard::recordFailure($scope);
                return [null, $blocked ? $this->apiError(OtpGuard::message($ar, $blocked), null, 429)
                    : $this->apiError($ar ? 'كلمة السر غير صحيحة.' : 'Incorrect password.', null, 422)];
            }
            OtpGuard::recordSuccess($scope);
        }

        return [$user, null];
    }

    /** POST /api/v1/account/delete-account/send-otp {password}: بيتأكد من كلمة السر ويبعت كود على الإيميل. */
    public function deleteSendOtp(Request $r)
    {
        if ($e = $this->member($r)) return $e;
        $id = $this->uid($r);
        $ar = $this->isAr($r);
        [$user, $fail] = $this->checkDeletionPassword($r, $id);
        if ($fail) return $fail;
        $issued = $this->otp->issue('self-delete:' . $id);
        if ($issued['otp'] === null) {
            return $this->apiError($ar ? "استنى {$issued['retry_after']} ثانية قبل طلب كود جديد." : "Wait {$issued['retry_after']}s before requesting a new code.", ['retry_after' => $issued['retry_after']], 429);
        }
        $sent = app(OtpDelivery::class)->send(
            $user, 'self_delete', (string) $issued['otp'], $this->otp->ttl(), $ar ? 'ar' : 'en',
            fn () => $this->mail->sendAccountRecoveryOtp((string) $user->email, (string) $user->full_name, $issued['otp'], $this->otp->ttl(), 'delete', $r->ip(), $ar ? 'ar' : 'en'),
            $r->input('channel')
        )->ok;
        if (!$sent) {
            $this->otp->consume('self-delete:' . $id);
            return $this->apiError($ar ? 'تعذّر إرسال الكود. حاول بعد قليل.' : 'Could not send the code. Try again shortly.', null, 502);
        }

        return $this->apiSuccess([
            'email' => \App\Services\AccountRecoveryService::maskEmail((string) $user->email),
            'expires_in_minutes' => $this->otp->ttl(),
            'retry_after' => (int) config('account_recovery.otp.resend_seconds', 60),
        ], $ar ? 'تم إرسال الكود إلى إيميلك.' : 'A code was sent to your email.');
    }

    /** POST /api/v1/account/delete-account {password, otp, confirm}: حذف (soft) وقفل كل الجلسات. */
    public function deleteAccount(Request $r)
    {
        if ($e = $this->member($r)) return $e;
        $id = $this->uid($r);
        $ar = $this->isAr($r);
        $v = Validator::make($r->all(), ['otp' => 'required|string|max:20', 'confirm' => 'required|accepted']);
        if ($v->fails()) return $this->apiError($ar ? 'أدخل الكود وأكّد الحذف.' : 'Enter the code and confirm the deletion.', $v->errors()->toArray(), 422);
        [, $fail] = $this->checkDeletionPassword($r, $id);
        if ($fail) return $fail;

        $scope = 'self-delete:' . $id;
        $res = $this->otp->verify($scope, (string) $r->input('otp'));
        if ($res !== AccountRecoveryOtp::OK) {
            $msg = [
                AccountRecoveryOtp::EXPIRED => $ar ? 'انتهت صلاحية الكود. اطلب كود جديد.' : 'The code has expired. Request a new one.',
                AccountRecoveryOtp::LOCKED => $ar ? 'محاولات كثيرة. اطلب رمزًا جديدًا بعد قليل.' : 'Too many attempts. Request a new code in a moment.',
                AccountRecoveryOtp::INVALID => $ar ? 'الكود غير صحيح.' : 'The code is incorrect.',
            ][$res] ?? 'Invalid code.';
            return $this->apiError($msg, null, $res === AccountRecoveryOtp::LOCKED ? 429 : 422);
        }
        $result = $this->lifecycle->delete($id, $id);
        if (!$result['ok']) return $this->apiError((string) ($result['error'] ?? 'Could not delete the account.'), null, 422);
        $this->otp->consume($scope);
        $this->auditLog->record($id, 'member.self_delete', 'User', $id, null, null, $r->ip());
        SecurityLog::write('Member deleted own account', ['user_id' => $id, 'ip' => $r->ip()]);

        return $this->apiSuccess(null, $ar ? 'تم حذف حسابك.' : 'Your account was deleted.');
    }
}
