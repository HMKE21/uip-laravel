<?php

namespace App\Services\Bot;

use Illuminate\Support\Facades\DB;

/**
 * إرسال التقارير/الملفات/الصور لرقم موبايل عبر بوت الأمان.
 *
 * قيد Telegram: البوت مينفعش يبعت لرقم لوحده. فالمسار:
 *   1) المستخدم بيسجّل الرقم في الموقع (register) → حالة "مستني التأكيد".
 *   2) صاحب الرقم يفتح البوت ويدوس "مشاركة رقمي" (Telegram نفسه بيأكد إن الرقم رقمه) → claimContact() بيربط الرقم بالـ chat_id.
 *   3) بعد كده أي مكان في المنصة يقدر يبعت لحد المستلم ده (send).
 * كل مستخدم بيشوف ويبعت لمستلميه هو بس.
 */
class BotReportDelivery
{
    public function __construct(private TelegramApi $api)
    {
    }

    public static function enabled(): bool
    {
        return (bool) config('bot.delivery.enabled', true);
    }

    /** رقم بصيغة دولية (أرقام بس) أو null لو شكله مش رقم. 01012345678 → 201012345678 (حسب BOT_DELIVERY_COUNTRY_CODE). */
    public static function normalizePhone(string $raw): ?string
    {
        $raw = trim($raw);
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if ($digits === '') {
            return null;
        }
        if (str_starts_with($raw, '+')) {
            // دولي أصلًا
        } elseif (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        } elseif (str_starts_with($digits, '0')) {
            $cc = preg_replace('/\D+/', '', (string) config('bot.delivery.default_country_code', '20')) ?: '20';
            $digits = $cc . ltrim($digits, '0');
        }
        $len = strlen($digits);

        return ($len >= 8 && $len <= 15) ? $digits : null;
    }

    /** @return array<string,mixed> */
    public function present(object $r): array
    {
        $p = $r->phone_norm;

        return [
            'id'          => (int) $r->id,
            'label'       => $r->label,
            'phone'       => $r->phone,
            'phone_intl'  => '+' . $p,
            'verified'    => !empty($r->verified_at) && !empty($r->chat_id),
            'verified_at' => $r->verified_at,
            'telegram_username' => $r->telegram_username,
            'last_sent_at' => $r->last_sent_at,
            'send_count'  => (int) $r->send_count,
        ];
    }

    /** @return list<array<string,mixed>> */
    public function list(int $ownerId): array
    {
        return DB::table('bot_report_recipients')->where('owner_user_id', $ownerId)->orderByDesc('verified_at')->orderByDesc('id')->get()
            ->map(fn ($r) => $this->present($r))->all();
    }

    /** @return array{ok:bool,error:?string,recipient:?array<string,mixed>} */
    public function register(int $ownerId, string $phone, ?string $label): array
    {
        $norm = self::normalizePhone($phone);
        if (!$norm) {
            return ['ok' => false, 'error' => 'invalid_phone', 'recipient' => null];
        }
        $exists = DB::table('bot_report_recipients')->where('owner_user_id', $ownerId)->where('phone_norm', $norm)->first();
        $label = $label !== null && trim($label) !== '' ? mb_substr(trim($label), 0, 120) : null;
        if ($exists) {
            if ($label !== null) {
                DB::table('bot_report_recipients')->where('id', $exists->id)->update(['label' => $label, 'updated_at' => now()]);
                $exists = DB::table('bot_report_recipients')->where('id', $exists->id)->first();
            }

            return ['ok' => true, 'error' => null, 'recipient' => $this->present($exists)];
        }
        if (DB::table('bot_report_recipients')->where('owner_user_id', $ownerId)->count() >= (int) config('bot.delivery.max_recipients_per_user', 30)) {
            return ['ok' => false, 'error' => 'too_many', 'recipient' => null];
        }
        // لو الرقم ده اتأكَّد قبل كده (حد تاني سجّله وصاحبه شاركه مع البوت) نعدّي على نفس الـ chat بدل ما نطلب مشاركة تاني.
        $known = DB::table('bot_report_recipients')->where('phone_norm', $norm)->whereNotNull('chat_id')->whereNotNull('verified_at')->orderByDesc('verified_at')->first();
        $id = DB::table('bot_report_recipients')->insertGetId([
            'owner_user_id' => $ownerId, 'label' => $label, 'phone' => mb_substr(trim($phone), 0, 32), 'phone_norm' => $norm,
            'chat_id' => $known->chat_id ?? null, 'telegram_username' => $known->telegram_username ?? null, 'verified_at' => $known->verified_at ?? null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['ok' => true, 'error' => null, 'recipient' => $this->present(DB::table('bot_report_recipients')->where('id', $id)->first())];
    }

    public function remove(int $ownerId, int $id): bool
    {
        return DB::table('bot_report_recipients')->where('owner_user_id', $ownerId)->where('id', $id)->delete() > 0;
    }

    /**
     * صاحب رقم شارك جهة اتصاله مع البوت. بنربط كل التسجيلات اللي بنفس الرقم بالـ chat ده.
     * الشرط الأمني: جهة الاتصال لازم تكون بتاعة المرسل نفسه (contact.user_id == from.id) — عشان محدش يحوّل رقم حد تاني.
     *
     * @param array<string,mixed> $contact  message.contact
     * @param array<string,mixed> $from     message.from
     * @return int عدد التسجيلات اللي اتأكدت (0 = الرقم مش مسجّل عند حد، أو جهة الاتصال مش بتاعته)
     */
    public function claimContact(array $contact, array $from, int|string $chatId): int
    {
        if (!isset($contact['user_id'], $from['id']) || (int) $contact['user_id'] !== (int) $from['id']) {
            return -1;
        }
        $norm = self::normalizePhone('+' . ltrim((string) ($contact['phone_number'] ?? ''), '+'));
        if (!$norm) {
            return 0;
        }

        return DB::table('bot_report_recipients')->where('phone_norm', $norm)->update([
            'chat_id' => (string) $chatId, 'telegram_username' => isset($from['username']) ? mb_substr((string) $from['username'], 0, 80) : null,
            'verified_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * يبعت رسالة و/أو ملفات لمستلم متأكَّد.
     *
     * @param list<array{path:string,name:string,mime:?string}> $files
     * @return array{ok:bool,error:?string,sent_files:int,failed:list<string>,text_sent:bool}
     */
    public function send(int $ownerId, int $recipientId, ?string $text, array $files, string $senderName, string $lang = 'ar'): array
    {
        $out = ['ok' => false, 'error' => null, 'sent_files' => 0, 'failed' => [], 'text_sent' => false];
        $r = DB::table('bot_report_recipients')->where('owner_user_id', $ownerId)->where('id', $recipientId)->first();
        if (!$r) {
            $out['error'] = 'recipient_not_found';

            return $out;
        }
        if (empty($r->chat_id) || empty($r->verified_at)) {
            $out['error'] = 'not_verified';

            return $out;
        }
        if (!$this->api->configured()) {
            $out['error'] = 'bot_unavailable';

            return $out;
        }
        $chat = (string) $r->chat_id;
        $text = $text !== null ? trim($text) : '';
        $from = TelegramApi::esc($senderName);
        $head = $lang === 'ar' ? "📎 <b>من {$from}</b> عبر UIPE" : "📎 <b>From {$from}</b> via UIPE";
        $body = $text !== '' ? "\n\n" . TelegramApi::esc(mb_substr($text, 0, 700)) : '';
        $blocked = false;

        if (!$files) {
            $out['text_sent'] = $this->api->send($chat, $head . ($text !== '' ? "\n\n" . TelegramApi::esc(mb_substr($text, 0, 3500)) : ''));
            $out['ok'] = $out['text_sent'];
            $out['error'] = $out['ok'] ? null : 'send_failed';
        } else {
            foreach ($files as $i => $f) {
                // الكابشن على أول ملف بس (الرسالة + المرسل)، والباقي بأسمائهم.
                $cap = $i === 0 ? $head . $body : null;
                $res = $this->api->sendFile($chat, $f['path'], $f['name'], $cap, $f['mime'] ?? null);
                if ($res['ok']) {
                    $out['sent_files']++;
                } else {
                    $out['failed'][] = $f['name'];
                    $d = strtolower((string) $res['description']);
                    if (str_contains($d, 'blocked') || str_contains($d, 'chat not found') || str_contains($d, 'deactivated')) {
                        $blocked = true;
                        break;
                    }
                }
            }
            $out['ok'] = $out['sent_files'] > 0 && !$out['failed'];
            if (!$out['ok']) {
                $out['error'] = $blocked ? 'recipient_blocked_bot' : 'send_failed';
            }
        }

        if ($blocked) {
            // المستلم قفل/حظر البوت: نرجّعه "مستني التأكيد" عشان يشارك رقمه من جديد.
            DB::table('bot_report_recipients')->where('id', $r->id)->update(['chat_id' => null, 'verified_at' => null, 'updated_at' => now()]);
        } elseif ($out['sent_files'] > 0 || $out['text_sent']) {
            DB::table('bot_report_recipients')->where('id', $r->id)->update(['last_sent_at' => now(), 'send_count' => DB::raw('send_count + 1'), 'updated_at' => now()]);
        }

        return $out;
    }
}
