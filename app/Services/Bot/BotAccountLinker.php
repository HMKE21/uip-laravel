<?php

namespace App\Services\Bot;

use App\Models\BotSession;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * ربط حساب الموقع بمحادثة Telegram (بوت المحادثة العام):
 *   الموقع بيصدر كود لمرة واحدة (8 حروف، بيتخزّن هاش بس، صالح TELEGRAM_LINK_TTL_MIN دقيقة) ← المستخدم يبعت /link CODE للبوت
 *   ← الجلسة بتتربط بالمستخدم وبدوره، فالبوت يرد بمحتوى بوابته (وأدلة بوابات الأدوار المقيّدة بتفضل محصورة على أدوارها).
 * بوت الأمان ليه مسار تاني (purpose=security) ومحتاج دور أمان.
 */
class BotAccountLinker
{
    public const PURPOSE_CHAT = 'chat';
    public const PURPOSE_SECURITY = 'security';

    /** أعلى دور أولًا — بيحدد أي أدلة تتفضّل للمستخدم لو عنده أكتر من دور. */
    private const ROLE_PRIORITY = [
        'admin', 'security_admin', 'security_officer', 'data_analyst', 'university', 'faculty', 'academic_staff', 'supervisor', 'student',
    ];

    /** @return array{code:string,expires_in_minutes:int} */
    public function issueCode(int $userId, string $purpose = self::PURPOSE_CHAT): array
    {
        DB::table('bot_link_codes')->where('user_id', $userId)->where('purpose', $purpose)->whereNull('used_at')->delete();
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $ttl = max(2, (int) config('bot.telegram.link_code_ttl_minutes', 10));
        DB::table('bot_link_codes')->insert([
            'user_id' => $userId, 'purpose' => $purpose, 'code_hash' => hash('sha256', $code), 'expires_at' => now()->addMinutes($ttl),
        ]);

        return ['code' => $code, 'expires_in_minutes' => $ttl];
    }

    /**
     * يستهلك الكود ويربط الجلسة. بيرجّع null لو الكود غلط/منتهي/الحساب مش فعّال، أو 'throttled' لو محاولات كتير.
     *
     * @return array{user_id:int,role:?string}|string|null
     */
    public function redeem(string $code, BotSession $session, string $purpose = self::PURPOSE_CHAT): array|string|null
    {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
        if ($code === '') {
            return null;
        }
        $key = 'uipe_bot:link_try:' . $session->id;
        $tries = (int) Cache::get($key, 0);
        if ($tries >= 5) {
            return 'throttled';
        }
        Cache::put($key, $tries + 1, now()->addMinutes(10));

        $row = DB::table('bot_link_codes')->where('code_hash', hash('sha256', $code))->where('purpose', $purpose)->whereNull('used_at')->where('expires_at', '>', now())->first();
        if (!$row) {
            return null;
        }
        $active = DB::table('users')->where('id', (int) $row->user_id)->where('status', 'active')->exists();
        if (!$active) {
            return null;
        }
        DB::table('bot_link_codes')->where('id', $row->id)->update(['used_at' => now()]);
        $role = $this->primaryRole((int) $row->user_id);
        $session->forceFill(['user_id' => (int) $row->user_id, 'role' => $role])->save();
        Cache::forget($key);

        return ['user_id' => (int) $row->user_id, 'role' => $role];
    }

    public function primaryRole(int $userId): ?string
    {
        $slugs = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('user_roles.user_id', $userId)->pluck('roles.slug')->all();
        foreach (self::ROLE_PRIORITY as $r) {
            if (in_array($r, $slugs, true)) {
                return $r;
            }
        }

        return $slugs[0] ?? null;
    }

    /** يتأكد إن الحساب لسه فعّال ويحدّث الدور (لو الدور اتغيّر في الموقع). لو الحساب اتقفل: بيفك الربط. */
    public function refresh(BotSession $s): void
    {
        if (!$s->user_id) {
            return;
        }
        $active = DB::table('users')->where('id', (int) $s->user_id)->where('status', 'active')->exists();
        if (!$active) {
            $s->forceFill(['user_id' => null, 'role' => null, 'is_security_admin' => false])->save();

            return;
        }
        $role = $this->primaryRole((int) $s->user_id);
        if ($role !== $s->role) {
            $s->forceFill(['role' => $role])->save();
        }
    }

    /** محادثات تليجرام (بوت المحادثة) المربوطة بالمستخدم. @return list<array<string,mixed>> */
    public function linkedChats(int $userId): array
    {
        return BotSession::where('channel', 'telegram_chat')->where('user_id', $userId)->orderByDesc('last_seen_at')->get()
            ->map(fn ($s) => [
                'id' => (int) $s->id, 'telegram_username' => $s->telegram_username, 'display_name' => $s->display_name,
                'language' => $s->language, 'last_seen_at' => optional($s->last_seen_at)->toIso8601String(),
            ])->all();
    }

    /** يفك ربط كل محادثات بوت المحادثة لمستخدم (أو محادثة واحدة بالـ id). @return int عدد المحادثات */
    public function unlinkUser(int $userId, ?int $sessionId = null): int
    {
        $q = BotSession::where('channel', 'telegram_chat')->where('user_id', $userId);
        if ($sessionId) {
            $q->where('id', $sessionId);
        }
        $n = 0;
        foreach ($q->get() as $s) {
            $s->forceFill(['user_id' => null, 'role' => null, 'state' => null])->save();
            $n++;
        }

        return $n;
    }
}
