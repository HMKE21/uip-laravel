<?php

namespace App\Services\Deen;

use App\Services\AuditLogService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * قسم الدين — F6: الخصوصية. ملخص اللي متخزّن، تصدير بيانات المستخدم، وحذفها.
 *
 * المبادئ:
 *  - كل حاجة مقصورة على صاحب الحساب (user_id من uip.auth). مفيش endpoint لأدمن يقرأ أو يصدّر بيانات مستخدم.
 *  - سجل العبادات (المجموعات الحساسة) مخزّن مشفّر، ومحتاج موافقة منفصلة، ومتخفي من: سجل النشاط، الـ audit، مدير الداتا بيز، التصدير العام.
 *  - الـ audit بيسجّل "حصل تصدير/حذف" بس، من غير أي محتوى.
 *  - حذف سجل العبادات (scope=worship): المستندات بتتحوّل tombstones (إلا مع revoke أو لو المزامنة مقفولة فبيتمسح نهائي) عشان باقي الأجهزة تعرف وتمسح عندها، والـ tombstone الحساس بيتشال بعد
 *    deen_sync.limits.sensitive_tombstone_days (الافتراضي 14 يوم). لو المزامنة مقفولة بيتمسح فورًا نهائيًا.
 *  - حذف الكل (scope=all): نفس DeenSyncService::wipe (مسح نهائي + epoch) + مسح أي أحداث نشاط قديمة عن القسم الديني.
 */
class DeenPrivacyService
{
    public function __construct(private DeenSyncService $sync, private AuditLogService $audit, private DeenHalaqatService $halaqat)
    {
    }

    /** @return list<string> أسماء المجموعات الحساسة (سجل العبادات والأهداف والختمات). */
    public function sensitiveCollections(): array
    {
        return array_keys(array_filter($this->sync->collections(), fn ($c) => $c['sensitive']));
    }

    /** ملخص شفاف لصاحب الحساب: إيه متخزّن، إيه الحساس، مين يقدر يشوفه، وإمتى بيتمسح. */
    public function overview(int $userId): array
    {
        $st = $this->sync->status($userId);
        $sens = array_flip($this->sensitiveCollections());
        $worshipDocs = 0;
        $collections = [];
        foreach ($st['collections'] as $c) {
            $isSens = isset($sens[$c['name']]);
            $worshipDocs += $isSens ? $c['docs'] : 0;
            $collections[] = ['name' => $c['name'], 'sensitive' => $isSens, 'active' => $c['active'], 'docs' => $c['docs']];
        }
        $lim = $this->sync->limits();

        return [
            'sync_available'      => $st['available'],
            'sync_enabled'        => $st['enabled'],
            'sensitive_consent'   => $st['sensitive'],
            'last_sync_at'        => $st['last_sync_at'],
            'server_docs'         => $st['docs'],
            'worship_docs'        => $worshipDocs,
            'collections'         => $collections,
            'guarantees'          => [
                'server_stores_nothing_until_opt_in' => true,
                'encrypted_at_rest'                  => true,
                'visible_to_admins'                  => false,
                'in_activity_log'                    => false,
                'audit_log_has_content'              => false,
                'reminders_on_server'                => false,
                // بند 13: مساعد التسميع والحفظ — الصوت بيتعالج على الجهاز بس. مفيش endpoint على السيرفر بيستقبل صوت، ومفيش تسجيل بيتخزّن (لا هنا ولا على الجهاز).
                'audio_recordings_stored'            => false,
                'audio_sent_to_server'               => false,
                'recitation_processed_on_device'     => true,
            ],
            'recitation'          => $this->recitationSummary(),
            'retention'           => ['tombstone_days' => $lim['tombstone_days'], 'sensitive_tombstone_days' => $lim['sensitive_tombstone_days']],
            'halaqat'             => $this->halaqatSummary($userId),
        ];
    }

    /**
     * بند 13: ملخص شفاف لمساعد التسميع. بيتقال للمستخدم: الصوت مبيسيبش الجهاز ومبيتسجّلش، وسجل الحفظ (لو اتزامن) في مجموعة مشفّرة باسم المستخدم.
     * "available" = فيه موديل معتمد متاح للتنزيل. مفيش أي رقم أو محتوى هنا عن استخدام المستخدم.
     *
     * @return array<string,mixed>
     */
    private function recitationSummary(): array
    {
        $available = false;
        if (config('deen_recitation.enabled')) {
            $store = app(DeenStore::class);
            foreach ((array) ($store->manifestOf(DeenDomains::RECITATION)['sources'] ?? []) as $s) {
                $k = (string) ($s['key'] ?? '');
                if ($k !== '' && $store->sourceServable($k)) {
                    $available = true;
                    break;
                }
            }
        }

        return [
            'available'            => $available,
            'runs_on_device'       => true,
            'audio_stored'         => false,
            'audio_sent_to_server' => false,
            'results_are_suggestions' => true,
        ];
    }

    /** الحلقات المسجّلة: تقدّم مشاهدة المستخدم (آخر نقطة + اكتمل ولا لأ) لتصدير بياناته. */
    private function recordedExport(int $userId): array
    {
        if (!DeenRecorded::tablesReady()) {
            return ['progress' => []];
        }
        $rows = DB::table('deen_recorded_progress')->where('user_id', $userId)->orderBy('id')->limit(5000)
            ->get(['series_id', 'lesson_id', 'position_seconds', 'completed_at', 'last_watched_at'])->all();

        return ['progress' => array_map(fn ($r) => (array) $r, $rows)];
    }

    /** الحلقات المسجّلة: يمسح تقدّم المشاهدة بتاع المستخدم. بيرجّع عدد الصفوف. */
    private function recordedErase(int $userId): int
    {
        return DeenRecorded::tablesReady() ? (int) DB::table('deen_recorded_progress')->where('user_id', $userId)->delete() : 0;
    }

    /** بند 14: عدد الحلقات اللي المستخدم مسجّل فيها / بلاغاته / هل هو معلّم (أرقام بس، من غير محتوى). */
    private function halaqatSummary(int $userId): array
    {
        if (!DeenHalaqat::tablesReady()) {
            return ['enrollments' => 0, 'reports' => 0, 'is_teacher' => false];
        }

        return [
            'enrollments' => (int) DB::table('deen_halaqat_members')->where('user_id', $userId)->where('status', 'active')->count(),
            'reports'     => (int) DB::table('deen_halaqat_reports')->where('reporter_id', $userId)->count(),
            'is_teacher'  => DB::table('deen_halaqat_teachers')->where('user_id', $userId)->exists(),
        ];
    }

    /**
     * تصدير كل بيانات المستخدم اللي على السيرفر (متفكّة التشفير) بصيغة JSON. المجموعات الحساسة بتتضمّن بس لو الموافقة شغّالة.
     * بيقرأ على دفعات عشان الذاكرة. المستندات اللي مبقتش قابلة للفك (APP_KEY اتغيّر) بتتعدّ في unreadable.
     */
    public function export(int $userId, ?string $ip = null): array
    {
        $st = DB::table('deen_sync_state')->where('user_id', $userId)->first();
        $enabled = (bool) ($st->enabled ?? false);
        $sensitiveOk = $enabled && (bool) ($st->sensitive ?? false);
        $defs = $this->sync->collections();
        $allowed = array_keys(array_filter($defs, fn ($c) => !$c['sensitive'] || $sensitiveOk));

        $data = [];
        $counts = [];
        $unreadable = 0;
        foreach ($allowed as $name) {
            $data[$name] = [];
        }
        if ($allowed !== []) {
            DB::table('deen_sync_docs')->where('user_id', $userId)->where('deleted', false)->whereIn('collection', $allowed)
                ->orderBy('id')->select(['id', 'collection', 'doc_key', 'payload', 'rev', 'client_updated_at'])
                ->chunkById(500, function ($rows) use (&$data, &$unreadable) {
                    foreach ($rows as $r) {
                        $payload = $this->decode($r->payload);
                        if ($payload === null) {
                            $unreadable++;
                            continue;
                        }
                        $data[$r->collection][] = ['key' => $r->doc_key, 'rev' => (int) $r->rev, 'client_updated_at' => (int) $r->client_updated_at, 'payload' => $payload];
                    }
                });
        }
        foreach ($data as $name => $docs) {
            $counts[$name] = count($docs);
        }
        $this->audit->record($userId, 'deen.privacy.export', 'deen_sync', $userId, null, ['docs' => array_sum($counts)], $ip);

        return [
            'format'      => 'uipe-deen-export',
            'version'     => 1,
            'exported_at' => now()->toIso8601String(),
            'sync'        => ['enabled' => $enabled, 'sensitive_consent' => $sensitiveOk, 'last_sync_at' => $st->last_sync_at ?? null],
            'counts'      => $counts,
            'unreadable'  => $unreadable,
            'collections' => $data,
            'halaqat'     => $this->halaqat->exportForUser($userId),
            'recorded'    => $this->recordedExport($userId),
            'note'        => 'Reminders are scheduled on your device only and are not stored on the server. Data saved only on your devices is not included here.',
        ];
    }

    /**
     * حذف سجل العبادات (المجموعات الحساسة) من السيرفر. $revoke=true بيلغي موافقة الحساس كمان ويمسح نهائي فورًا (يمنع رفع جديد).
     *
     * @return array{scope:string,deleted:int,revoked:bool}
     */
    public function eraseWorship(int $userId, bool $revoke = false, ?string $ip = null): array
    {
        $names = $this->sensitiveCollections();
        $deleted = 0;
        DB::transaction(function () use ($userId, $names, $revoke, &$deleted) {
            $st = DB::table('deen_sync_state')->where('user_id', $userId)->lockForUpdate()->first();
            if (!$st || $names === []) {
                return;
            }
            $q = DB::table('deen_sync_docs')->where('user_id', $userId)->whereIn('collection', $names);
            if (!$st->enabled || $revoke) {
                // المزامنة مقفولة، أو المستخدم بيلغي الموافقة الحساسة: مسح نهائي فورًا (نفس سلوك DeenSyncService::settings).
                $deleted = (int) (clone $q)->where('deleted', false)->count();
                $q->delete();
                if ($revoke) {
                    DB::table('deen_sync_state')->where('user_id', $userId)->update(['sensitive' => false, 'updated_at' => now()]);
                }

                return;
            }
            $seq = (int) $st->seq;
            foreach ((clone $q)->where('deleted', false)->orderBy('id')->get(['id', 'rev']) as $r) {
                $seq++;
                DB::table('deen_sync_docs')->where('id', $r->id)->update([
                    'payload' => null, 'deleted' => true, 'rev' => (int) $r->rev + 1, 'seq' => $seq, 'device_id' => null, 'updated_at' => now(),
                ]);
                $deleted++;
            }
            DB::table('deen_sync_state')->where('user_id', $userId)->update(['seq' => $seq, 'updated_at' => now()]);
        });
        $this->audit->record($userId, 'deen.privacy.erase', 'deen_sync', $userId, null, ['scope' => 'worship', 'docs' => $deleted, 'revoked' => $revoke], $ip);

        return ['scope' => 'worship', 'deleted' => $deleted, 'revoked' => $revoke];
    }

    /**
     * حذف كل بيانات القسم الديني من السيرفر: مسح نهائي لكل المستندات + قفل المزامنة + epoch، ومسح أحداث النشاط القديمة عن القسم.
     *
     * @return array{scope:string,deleted:int,activity_events:int,halaqat:array<string,int>}
     */
    public function eraseAll(int $userId, ?string $ip = null): array
    {
        $docs = (int) DB::table('deen_sync_docs')->where('user_id', $userId)->count();
        $this->sync->wipe($userId, $ip);
        $events = $this->purgeActivity($userId);
        // بند 14: تسجيلات الحلقات وبلاغات المستخدم بتتمسح (ملف المعلّم وحلقاته محتوى عام، بيتأرشف بس مع حذف الحساب).
        $halaqat = $this->halaqat->eraseForUser($userId, false);
        $recorded = $this->recordedErase($userId); // الحلقات المسجّلة: تقدّم المشاهدة خاص بالمستخدم فبيتمسح
        $this->audit->record($userId, 'deen.privacy.erase', 'deen_sync', $userId, null, ['scope' => 'all', 'docs' => $docs, 'halaqat_enrollments' => $halaqat['enrollments'], 'recorded_progress' => $recorded], $ip);

        return ['scope' => 'all', 'deleted' => $docs, 'activity_events' => $events, 'halaqat' => $halaqat, 'recorded_progress' => $recorded];
    }

    /** يُنادى من AccountLifecycleService::delete — مسح صامت (من غير audit بمحتوى) لما الحساب يتحذف. */
    public function eraseForDeletedAccount(int $userId): void
    {
        // بند 14: الحلقات (تسجيلات وبلاغات، وحلقات المعلّم بتتأرشف وجلساتها الجاية بتتلغي) — قبل ما نتأكد من وجود جداول المزامنة.
        try {
            $this->halaqat->eraseForUser($userId, true);
        } catch (\Throwable $e) {
            report($e);
        }
        try {
            $this->recordedErase($userId);
        } catch (\Throwable $e) {
            report($e);
        }
        if (!Schema::hasTable('deen_sync_docs')) {
            return;
        }
        DB::transaction(function () use ($userId) {
            DB::table('deen_sync_docs')->where('user_id', $userId)->delete();
            DB::table('deen_sync_state')->where('user_id', $userId)->delete();
        });
        $this->purgeActivity($userId);
    }

    /** أحداث النشاط القديمة (قبل F6) اللي بتخص القسم الديني. */
    private function purgeActivity(int $userId): int
    {
        try {
            if (!Schema::hasTable('user_activity_events')) {
                return 0;
            }

            return (int) DB::table('user_activity_events')->where('user_id', $userId)->where(function ($w) {
                $w->where('endpoint', 'like', '%/deen/%')->orWhere('endpoint', 'like', '%/deen')
                    ->orWhere('url', 'like', '%/deen/%')->orWhere('url', 'like', '%/deen')
                    ->orWhere('path', 'like', '%/deen/%')->orWhere('path', 'like', '%/deen');
            })->delete();
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    private function decode(?string $enc): ?array
    {
        if ($enc === null || $enc === '') {
            return null;
        }
        try {
            $d = json_decode(Crypt::decryptString($enc), true);

            return is_array($d) ? $d : null;
        } catch (DecryptException) {
            return null;
        }
    }
}
