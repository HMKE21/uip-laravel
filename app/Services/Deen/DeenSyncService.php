<?php

namespace App\Services\Deen;

use App\Services\AuditLogService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * قسم الدين — F5: مزامنة بيانات المستخدم بين أجهزته (إعدادات القراءة، آخر موضع، العلامات، اختيارات التذكيرات، وبعدين السبحة والعبادات).
 *
 * النموذج: مستندات JSON لكل (مستخدم، مجموعة، مفتاح) بنسخة rev لكل مستند + عدّاد seq لكل مستخدم.
 *  - push: كل تغيير بيبعت base_rev (النسخة اللي الجهاز بنى عليها). لو = نسخة السيرفر اتطبّق (rev+1)، غير كده conflict ومعاه نسخة السيرفر
 *    والجهاز يقرر (يدمج أو يعيد الرفع بـ base_rev الجديد). نفس المحتوى مرتين = ok من غير زيادة rev (إعادة المحاولة آمنة).
 *  - changes: كل المستندات اللي seq بتاعها أكبر من المؤشر، بالترتيب، على صفحات. seq بيتخصص تحت قفل صف حالة المستخدم، فهو متصل ومفيش تغيير بيفلت.
 *  - الحذف tombstone (deleted=true) عشان باقي الأجهزة تعرف؛ بيتشال نهائيًا بعد deen_sync.limits.tombstone_days.
 * الخصوصية: opt-in، المحتوى مشفّر (Crypt)، والمجموعات الحساسة محتاجة موافقة منفصلة ولو اتلغت بتتمسح من السيرفر، و wipe بيمسح كل حاجة.
 */
class DeenSyncService
{
    private const KEY_RE = '/^[A-Za-z0-9:._-]{1,80}$/';
    private const DEVICE_RE = '/^[A-Za-z0-9._-]{1,64}$/';

    public function __construct(private AuditLogService $audit)
    {
    }

    public function featureEnabled(): bool
    {
        return (bool) config('deen_sync.enabled', false);
    }

    /** @return array<string,array{keys:string,sensitive:bool,max_bytes:int}> */
    public function collections(): array
    {
        $out = [];
        foreach ((array) config('deen_sync.collections', []) as $name => $c) {
            if (!is_string($name) || !preg_match('/^[a-z][a-z0-9_]{1,23}$/', $name)) {
                continue;
            }
            $c = (array) $c;
            $out[$name] = [
                'keys'      => ($c['keys'] ?? 'many') === 'single' ? 'single' : 'many',
                'sensitive' => (bool) ($c['sensitive'] ?? false),
                'max_bytes' => max(256, min(65536, (int) ($c['max_bytes'] ?? 2048))),
            ];
        }

        return $out;
    }

    /** @return array{max_docs:int,max_push:int,page_size:int,tombstone_days:int,sensitive_tombstone_days:int} */
    public function limits(): array
    {
        $l = (array) config('deen_sync.limits', []);

        return [
            'max_docs'       => max(10, (int) ($l['max_docs'] ?? 3000)),
            'max_push'       => max(1, min(500, (int) ($l['max_push'] ?? 100))),
            'page_size'      => max(10, min(1000, (int) ($l['page_size'] ?? 200))),
            'tombstone_days' => max(1, (int) ($l['tombstone_days'] ?? 90)),
            'sensitive_tombstone_days' => max(1, (int) ($l['sensitive_tombstone_days'] ?? 14)),
        ];
    }

    // ------------------------------------------------------------------ status / settings

    public function status(int $userId): array
    {
        $st = DB::table('deen_sync_state')->where('user_id', $userId)->first();
        $enabled = (bool) ($st->enabled ?? false);
        $sensitive = $enabled && (bool) ($st->sensitive ?? false);
        $counts = DB::table('deen_sync_docs')->where('user_id', $userId)->where('deleted', false)
            ->selectRaw('collection, COUNT(*) as n')->groupBy('collection')->pluck('n', 'collection');
        $cols = [];
        foreach ($this->collections() as $name => $c) {
            $cols[] = [
                'name' => $name, 'keys' => $c['keys'], 'sensitive' => $c['sensitive'], 'max_bytes' => $c['max_bytes'],
                'active' => $enabled && (!$c['sensitive'] || $sensitive), 'docs' => (int) ($counts[$name] ?? 0),
            ];
        }

        return [
            'available'    => $this->featureEnabled(),
            'enabled'      => $enabled,
            'sensitive'    => $sensitive,
            'seq'          => (int) ($st->seq ?? 0),
            'epoch'        => (int) ($st->epoch ?? 1),
            'last_sync_at' => $st->last_sync_at ?? null,
            'docs'         => (int) $counts->sum(),
            'limits'       => $this->limits(),
            'collections'  => $cols,
        ];
    }

    /** تفعيل/إيقاف المزامنة وموافقة المجموعات الحساسة. إلغاء الموافقة الحساسة بيمسح المجموعات الحساسة من السيرفر. */
    public function settings(int $userId, bool $enabled, bool $sensitive, ?string $ip = null): array
    {
        $this->requireFeature();
        $sensitive = $enabled && $sensitive;
        DB::transaction(function () use ($userId, $enabled, $sensitive) {
            $this->ensureState($userId);
            DB::table('deen_sync_state')->where('user_id', $userId)->lockForUpdate()->first();
            DB::table('deen_sync_state')->where('user_id', $userId)->update(['enabled' => $enabled, 'sensitive' => $sensitive, 'updated_at' => now()]);
            if (!$sensitive) {
                $names = array_keys(array_filter($this->collections(), fn ($c) => $c['sensitive']));
                if ($names) {
                    DB::table('deen_sync_docs')->where('user_id', $userId)->whereIn('collection', $names)->delete();
                }
            }
        });
        // الـ audit بيسجّل التغيير بس، من غير أي محتوى.
        $this->audit->record($userId, 'deen.sync.settings', 'deen_sync', $userId, null, ['enabled' => $enabled, 'sensitive' => $sensitive], $ip);

        return $this->status($userId);
    }

    /** يمسح كل مستندات المستخدم من السيرفر ويقفل المزامنة ويزوّد epoch (الأجهزة تعرف إن النسخة اتمسحت). */
    public function wipe(int $userId, ?string $ip = null): array
    {
        DB::transaction(function () use ($userId) {
            $this->ensureState($userId);
            DB::table('deen_sync_state')->where('user_id', $userId)->lockForUpdate()->first();
            DB::table('deen_sync_docs')->where('user_id', $userId)->delete();
            DB::table('deen_sync_state')->where('user_id', $userId)->update([
                'enabled' => false, 'sensitive' => false, 'epoch' => DB::raw('epoch + 1'), 'updated_at' => now(),
            ]);
        });
        $this->audit->record($userId, 'deen.sync.wipe', 'deen_sync', $userId, null, null, $ip);

        return $this->status($userId);
    }

    // ------------------------------------------------------------------ push

    /**
     * @param list<mixed> $changes كل عنصر: {collection, key, base_rev, deleted?, payload?, client_updated_at?}
     * @return array{epoch:int,seq:int,results:list<array<string,mixed>>}
     */
    public function push(int $userId, ?string $deviceId, array $changes): array
    {
        $this->requireFeature();
        $lim = $this->limits();
        if ($changes === []) {
            throw new DeenSyncException('No changes.', 'no_changes', 422);
        }
        if (count($changes) > $lim['max_push']) {
            throw new DeenSyncException('Too many changes in one request.', 'too_many_changes', 422);
        }
        $device = $deviceId !== null && preg_match(self::DEVICE_RE, $deviceId) ? $deviceId : null;
        $cols = $this->collections();

        return DB::transaction(function () use ($userId, $device, $changes, $cols, $lim) {
            $st = $this->lockedEnabledState($userId);
            $seq = (int) $st->seq;
            $live = null;
            $results = [];
            foreach (array_values($changes) as $c) {
                $results[] = $this->applyOne($userId, $device, $c, $cols, (bool) $st->sensitive, $seq, $live, $lim['max_docs']);
            }
            DB::table('deen_sync_state')->where('user_id', $userId)->update(['seq' => $seq, 'last_sync_at' => now(), 'updated_at' => now()]);

            return ['epoch' => (int) $st->epoch, 'seq' => $seq, 'results' => $results];
        });
    }

    /** @param array<string,array{keys:string,sensitive:bool,max_bytes:int}> $cols */
    private function applyOne(int $userId, ?string $device, mixed $c, array $cols, bool $sensitiveOk, int &$seq, ?int &$live, int $maxDocs): array
    {
        $collection = is_array($c) ? (string) ($c['collection'] ?? '') : '';
        $key = is_array($c) ? (string) ($c['key'] ?? '') : '';
        $base = ['collection' => $collection, 'key' => $key];
        $reject = static fn (string $code) => $base + ['status' => 'rejected', 'code' => $code];

        if (!is_array($c) || !isset($cols[$collection])) {
            return $reject('unknown_collection');
        }
        $def = $cols[$collection];
        if ($def['sensitive'] && !$sensitiveOk) {
            return $reject('consent_required');
        }
        if ($def['keys'] === 'single' ? $key !== 'main' : !preg_match(self::KEY_RE, $key)) {
            return $reject('invalid_key');
        }
        $baseRev = $c['base_rev'] ?? 0;
        if (!is_int($baseRev) || $baseRev < 0) {
            return $reject('invalid_base_rev');
        }
        $deleted = (bool) ($c['deleted'] ?? false);
        $json = null;
        if (!$deleted) {
            $p = $c['payload'] ?? null;
            if (!is_array($p)) {
                return $reject('invalid_payload');
            }
            $json = json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json === false) {
                return $reject('invalid_payload');
            }
            if (strlen($json) > $def['max_bytes']) {
                return $reject('payload_too_large');
            }
        }
        $clientAt = $c['client_updated_at'] ?? 0;
        $clientAt = is_int($clientAt) ? max(0, min($clientAt, (int) (microtime(true) * 1000) + 86400000)) : 0;

        $row = DB::table('deen_sync_docs')->where(['user_id' => $userId, 'collection' => $collection, 'doc_key' => $key])->first();

        if ($row) {
            // نفس المحتوى بالظبط (إعادة محاولة أو جهازين وصلوا لنفس الحالة): نجاح من غير زيادة rev.
            if ((bool) $row->deleted === $deleted && ($deleted || $this->decode($row->payload) === json_decode((string) $json, true))) {
                return $base + ['status' => 'ok', 'rev' => (int) $row->rev, 'seq' => (int) $row->seq, 'unchanged' => true];
            }
            if ($baseRev !== (int) $row->rev) {
                return $base + ['status' => 'conflict', 'server' => $this->present($row)];
            }
            if (!$deleted && $row->deleted) {
                $live ??= $this->liveCount($userId);
                if ($live >= $maxDocs) {
                    return $reject('quota_exceeded');
                }
                $live++;
            } elseif ($deleted && !$row->deleted && $live !== null) {
                $live--;
            }
            $seq++;
            DB::table('deen_sync_docs')->where('id', $row->id)->update([
                'payload' => $deleted ? null : Crypt::encryptString((string) $json), 'deleted' => $deleted, 'rev' => (int) $row->rev + 1,
                'seq' => $seq, 'device_id' => $device, 'client_updated_at' => $clientAt, 'updated_at' => now(),
            ]);

            return $base + ['status' => 'ok', 'rev' => (int) $row->rev + 1, 'seq' => $seq];
        }

        // مفيش مستند على السيرفر (جديد، أو اتشال بعد التنضيف/المسح): الجهاز هو صاحب النسخة فبنقبلها بغض النظر عن base_rev.
        if ($deleted) {
            return $base + ['status' => 'ok', 'rev' => 0, 'seq' => $seq, 'unchanged' => true];
        }
        $live ??= $this->liveCount($userId);
        if ($live >= $maxDocs) {
            return $reject('quota_exceeded');
        }
        $live++;
        $seq++;
        DB::table('deen_sync_docs')->insert([
            'user_id' => $userId, 'collection' => $collection, 'doc_key' => $key, 'payload' => Crypt::encryptString((string) $json),
            'deleted' => false, 'rev' => 1, 'seq' => $seq, 'device_id' => $device, 'client_updated_at' => $clientAt,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $base + ['status' => 'ok', 'rev' => 1, 'seq' => $seq];
    }

    // ------------------------------------------------------------------ pull

    /**
     * @param list<string>|null $only مجموعات محددة (اختياري)
     * @return array{epoch:int,seq:int,next:int,has_more:bool,items:list<array<string,mixed>>}
     */
    public function changes(int $userId, int $since, ?int $limit = null, ?array $only = null): array
    {
        $this->requireFeature();
        $st = DB::table('deen_sync_state')->where('user_id', $userId)->first();
        if (!$st || !$st->enabled) {
            throw new DeenSyncException('Sync is turned off.', 'sync_disabled', 403);
        }
        $page = max(1, min($this->limits()['page_size'], $limit ?? $this->limits()['page_size']));
        $names = array_keys(array_filter($this->collections(), fn ($c) => !$c['sensitive'] || $st->sensitive));
        if ($only !== null) {
            $names = array_values(array_intersect($names, $only));
        }
        $top = (int) $st->seq;
        $rows = $names === [] ? collect() : DB::table('deen_sync_docs')
            ->where('user_id', $userId)->whereIn('collection', $names)->where('seq', '>', max(0, $since))->where('seq', '<=', $top)
            ->orderBy('seq')->limit($page + 1)->get();
        $more = $rows->count() > $page;
        $rows = $rows->take($page)->values();

        return [
            'epoch'    => (int) $st->epoch,
            'seq'      => $top,
            'next'     => $more ? (int) $rows->last()->seq : max($since, $top),
            'has_more' => $more,
            'items'    => $rows->map(fn ($r) => $this->present($r))->all(),
        ];
    }

    /** يشيل المستندات المحذوفة (tombstones) الأقدم من tombstone_days، والحساسة منها من sensitive_tombstone_days. بيرجّع عددها. */
    public function prune(): int
    {
        $lim = $this->limits();
        $sensitive = array_keys(array_filter($this->collections(), fn ($c) => $c['sensitive']));
        $n = 0;
        if ($sensitive !== []) {
            $n += DB::table('deen_sync_docs')->where('deleted', true)->whereIn('collection', $sensitive)
                ->where('updated_at', '<', Carbon::now()->subDays($lim['sensitive_tombstone_days']))->delete();
        }

        return $n + DB::table('deen_sync_docs')->where('deleted', true)
            ->where('updated_at', '<', Carbon::now()->subDays($lim['tombstone_days']))->delete();
    }

    // ------------------------------------------------------------------ internals

    private function requireFeature(): void
    {
        if (!$this->featureEnabled()) {
            throw new DeenSyncException('Sync is not available.', 'sync_unavailable', 503);
        }
    }

    private function ensureState(int $userId): void
    {
        DB::table('deen_sync_state')->insertOrIgnore(['user_id' => $userId, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function lockedEnabledState(int $userId): object
    {
        $st = DB::table('deen_sync_state')->where('user_id', $userId)->lockForUpdate()->first();
        if (!$st || !$st->enabled) {
            throw new DeenSyncException('Sync is turned off.', 'sync_disabled', 403);
        }

        return $st;
    }

    private function liveCount(int $userId): int
    {
        return (int) DB::table('deen_sync_docs')->where('user_id', $userId)->where('deleted', false)->count();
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
            return null; // APP_KEY اتغيّر: المستند غير قابل للقراءة؛ الجهاز هيرفع نسخته.
        }
    }

    /** @return array<string,mixed> */
    private function present(object $r): array
    {
        return [
            'collection' => $r->collection, 'key' => $r->doc_key, 'rev' => (int) $r->rev, 'seq' => (int) $r->seq,
            'deleted' => (bool) $r->deleted, 'payload' => $r->deleted ? null : $this->decode($r->payload),
            'client_updated_at' => (int) $r->client_updated_at, 'device_id' => $r->device_id,
        ];
    }
}
