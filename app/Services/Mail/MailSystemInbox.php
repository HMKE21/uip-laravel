<?php

namespace App\Services\Mail;

use App\Models\Mail\MailAccount;
use App\Support\MailHtmlSanitizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * نسخة داخل صندوق UIPE Mail من إيميلات النظام (جاهزية التصدير، التقارير المجدولة، الإشعارات، الاجتماعات).
 *
 * ليه؟ MailService بيبعت بـ SMTP/Brevo لعنوان المستخدم الحقيقي (Gmail مثلاً) — ده مبيعدّيش على UIPE Mail أبدًا، فالرسالة
 * كانت بتوصل برا بس ومش بتظهر في الوارد جوه المنصة. هنا بنحط نسخة في وارد صاحب العنوان (لو عنده حساب على المنصة)
 * بنفس طريقة الرسائل المستوردة (is_imported + ext_from_*) فمفيش حساب مرسل وهمي ولا تعديل على الجداول.
 *
 * مقصورة على أنواع غير حساسة: مفيش كلمات سر مؤقتة ولا أكواد تحقق ولا إعادة تعيين باسورد ولا تنبيهات أمنية.
 * تعطيلها: UIPE_MAIL_MIRROR_SYSTEM=false في .env.
 */
final class MailSystemInbox
{
    /** أنواع الإيميل (variant) المسموح تتنسخ. */
    private const VARIANTS = ['success', 'report', 'notification', 'meeting'];

    public static function enabled(string $variant): bool
    {
        return filter_var(env('UIPE_MAIL_MIRROR_SYSTEM', true), FILTER_VALIDATE_BOOLEAN) && in_array($variant, self::VARIANTS, true);
    }

    /**
     * @param array<int,array{label:string,url:string}>|array|null $button
     * @param array<int,array{name:string,format:string,view:string,download:string}> $fileLinks
     * @param array<int,array{path:string,name:string,mime?:?string}> $attachments
     */
    public static function deposit(string $toEmail, string $subject, string $heading, array $lines, ?array $button, array $fileLinks, array $attachments, string $locale, string $variant, array $meta = []): bool
    {
        if (!self::enabled($variant)) {
            return false;
        }
        try {
            $acc = self::accountFor($toEmail);
            if (!$acc || $acc->status !== 'active') {
                return false;
            }

            $html = self::renderBranded($subject, $heading, $lines, $button, $fileLinks, $locale, $variant, $meta);
            $text = trim(preg_replace('/\s+/u', ' ', $heading . ' ' . implode(' ', array_map('strval', $lines))));

            $appName = (string) \App\Support\PlatformPolicy::value('platform_name');
            $fromAddr = 'no-reply@' . strtolower((string) config('mailbox.domain', 'uipe.local'));
            $now = now();
            $disk = (string) (config('mailbox.attachments_disk') ?: config('filesystems.default', 'local'));
            $itemId = 0;

            DB::transaction(function () use ($acc, $subject, $html, $text, $appName, $fromAddr, $now, $disk, $attachments, $toEmail, &$itemId) {
                $tid = DB::table('mail_threads')->insertGetId(['subject_norm' => Str::limit(trim($subject), 240, ''), 'created_at' => $now, 'updated_at' => $now]);
                $mid = DB::table('mail_messages')->insertGetId([
                    'thread_id' => $tid, 'sender_account_id' => $acc->id, 'subject' => Str::limit($subject, 250, ''), 'body_html' => $html, 'body_text' => $text,
                    'snippet' => Str::limit($text, 180, ''), 'is_draft' => 0, 'sent_at' => $now, 'is_auto' => 1, 'is_imported' => 1,
                    'ext_from_address' => $fromAddr, 'ext_from_name' => Str::limit($appName ?: 'UIPE', 150, ''), 'created_at' => $now, 'updated_at' => $now,
                ]);
                DB::table('mail_recipients')->insert(['message_id' => $mid, 'kind' => 'to', 'address' => Str::limit(strtolower($toEmail), 190, ''), 'name' => null, 'account_id' => $acc->id]);
                $itemId = (int) DB::table('mail_items')->insertGetId(['account_id' => $acc->id, 'message_id' => $mid, 'folder' => 'inbox', 'is_read' => 0, 'is_starred' => 0,
                    'sort_at' => $now, 'created_at' => $now, 'updated_at' => $now]);

                foreach ($attachments as $a) {
                    $src = (string) ($a['path'] ?? '');
                    if ($src === '' || !is_file($src)) {
                        continue;
                    }
                    $path = 'mail/' . $acc->id . '/' . $now->format('Ym') . '/' . Str::uuid()->toString();
                    Storage::disk($disk)->put($path, (string) file_get_contents($src));
                    DB::table('mail_attachments')->insert(['account_id' => $acc->id, 'message_id' => $mid, 'disk' => $disk, 'path' => $path,
                        'name' => Str::limit(preg_replace('/[\x00-\x1f\/\\\\]/u', '_', (string) ($a['name'] ?? 'file')) ?: 'file', 190, ''),
                        'mime' => Str::limit((string) ($a['mime'] ?? ''), 110, ''), 'size' => (int) @filesize($src), 'created_at' => $now]);
                }
            });

            self::notify((int) $acc->user_id, $itemId, $appName ?: 'UIPE', $subject);

            return true;
        } catch (\Throwable $e) {
            Log::warning('UIPE Mail: could not copy a system e-mail into the inbox', ['to' => $toEmail, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * نفس قالب الإيميل اللي بيوصل على Gmail (emails.generic) متحفوظ كما هو جوه الوارد — بالألوان والهيدر والأزرار.
     * ده HTML بنبنيه إحنا (كل القيم متعمل لها escape في الـ Blade) فمش بنمرّره على MailHtmlSanitizer لأنه كان بيشيل
     * التصميم كله. الأمان على طبقتين: الفرونت بيعرضه جوه iframe sandbox + CSP (من غير سكريبتات). لو الرندر فشل
     * بنرجع للنسخة البسيطة المتنضّفة.
     */
    private static function renderBranded(string $subject, string $heading, array $lines, ?array $button, array $fileLinks, string $locale, string $variant, array $meta): string
    {
        try {
            $html = (new \App\Mail\GenericMail($subject, $heading, $lines, $button, $locale, $meta ?: null, $variant, null, null, [], $fileLinks))->render();
            if (trim($html) !== '') {
                return $html;
            }
        } catch (\Throwable $e) {
            Log::warning('UIPE Mail: branded render failed, using simple layout', ['error' => $e->getMessage()]);
        }

        $ar = $locale === 'ar';
        $html = '<div dir="' . ($ar ? 'rtl' : 'ltr') . '"><h2>' . e($heading) . '</h2>';
        foreach ($lines as $l) {
            $html .= '<p>' . e((string) $l) . '</p>';
        }
        foreach ($fileLinks as $f) {
            $html .= '<p><strong>' . e($f['name']) . '</strong> (' . e($f['format']) . ')<br>'
                . '<a href="' . e($f['view']) . '">' . ($ar ? 'عرض' : 'View') . '</a> &nbsp;|&nbsp; '
                . '<a href="' . e($f['download']) . '">' . ($ar ? 'تحميل' : 'Download') . '</a></p>';
        }
        if ($button && !empty($button['url'])) {
            $html .= '<p><a href="' . e($button['url']) . '">' . e((string) ($button['label'] ?? $button['url'])) . '</a></p>';
        }
        $html .= '</div>';

        return MailHtmlSanitizer::clean($html);
    }

    /** صندوق العنوان نفسه، أو صندوق المستخدم اللي إيميل دخوله هو العنوان (بيتعمله صندوق لو لسه ماعندوش). */
    private static function accountFor(string $email): ?MailAccount
    {
        $email = strtolower(trim($email));
        $acc = MailAccount::whereRaw('LOWER(address) = ?', [$email])->first();
        if ($acc) {
            return $acc;
        }
        $uid = DB::table('users')->whereRaw('LOWER(email) = ?', [$email])->value('id');

        return $uid ? app(MailboxService::class)->accountFor((int) $uid) : null;
    }

    private static function notify(int $userId, int $itemId, string $from, string $subject): void
    {
        if ($userId <= 0 || $itemId <= 0) {
            return;
        }
        try {
            $role = app(\App\Services\RoleService::class)->primaryRoleFor($userId);
            $prefix = ['data_analyst' => 'data-analysis', 'security_admin' => 'security', 'security_officer' => 'security', 'academic_staff' => 'academic-staff'][$role] ?? $role;
            app(\App\Services\NotificationService::class)->notify(
                $userId, 'mail_message_received', 'رسالة بريد جديدة من ' . $from, $subject, $prefix ? "/{$prefix}/mail/inbox/{$itemId}" : '/mail'
            );
        } catch (\Throwable $e) {
            Log::warning('UIPE Mail: system-mail notification failed', ['error' => $e->getMessage()]);
        }
    }
}
