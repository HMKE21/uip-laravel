<?php

namespace App\Services\Deen;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * قسم الدين — بند 4: إعادة استيراد مصدر من صفحة الأدمن.
 *
 * بنشغّل أوامر artisan الموجودة أصلًا (نفس اللي بتتشغّل من الطرفية)، من قائمة مسموحة ثابتة:
 * مفتاح المصدر هو الوحيد اللي بيجي من المستخدم، وبيتحقق منه (DeenContentVersions::validKey)، وأي باراميتر بيتبني من الـ plan بس.
 * مفيش مسار ولا رابط ولا اسم أمر بييجي من الطلب.
 *
 * ملاحظات مهمة:
 *  - استيراد المصحف بيبني مجلد quran كله من جديد ويبدّله ذريًا (نص + فهرس + كل الترجمات + كل التفاسير)، فمينفعش إعادة استيراد مصدر واحد منه:
 *    أي مصدر من quran-* بيعيد استيراد المجال كله، وبينزّل من النت (114 طلب لكل تفسير). بيتحط في الـ plan بـ scope = domain.
 *  - الاستيرادات اللي بتنزّل من النت (المصحف، الحديث، الأذكار) بتتقفل لو deen_admin.reimport.network=false.
 *  - لو بصمة المحتوى اتغيّرت بعد الاستيراد، حالة المصدر بترجع مسودة والاعتماد بيتمسح (قاعدة F3) — ده بيتسجّل في المهمة (status_after).
 *  - مهمة واحدة بس في نفس الوقت (قفل في الكاش) عشان استيرادين ما يكتبوش على نفس المجلد.
 */
final class DeenReimport
{
    public const T = 'deen_admin_tasks';
    private const LOCK = 'deen:admin:reimport';

    public static function tableReady(): bool
    {
        return Schema::hasTable(self::T);
    }

    /**
     * خطة إعادة الاستيراد لمصدر، أو null لو المصدر مش معروف / ملوش أمر.
     *
     * @return array{command:string,params:array<string,mixed>,network:bool,scope:string,domain:string,label:string}|null
     */
    public static function plan(string $key): ?array
    {
        if (!DeenContentVersions::validKey($key)) {
            return null;
        }
        $domain = DeenDomains::ofKey($key) ?? (DeenQuranKeys::describe($key) ? DeenDomains::QURAN : null);
        if ($domain === null) {
            return null;
        }
        $code = static fn (string $prefix): string => substr($key, strlen($prefix));

        switch ($domain) {
            case DeenDomains::QURAN:
                if (!DeenQuranKeys::describe($key)) {
                    return null;
                }

                return self::p('deen:import-quran', [], true, 'domain', $domain, 'import-quran');
            case DeenDomains::HADITH:
                return self::coded($code('hadith-'), 'deen:import-hadith', '--code', true, $domain);
            case DeenDomains::ADHKAR:
                return self::coded($code('adhkar-'), 'deen:import-adhkar', '--code', true, $domain);
            case DeenDomains::KNOWLEDGE:
                return self::coded($code('knowledge-'), 'deen:import-knowledge', '--section', false, $domain);
            case DeenDomains::SEASONS:
            case DeenDomains::LEARN:
                $c = $code($domain . '-');

                return DeenDomains::validCode($c) ? self::p('deen:build-guides', ['--domain' => $domain, '--code' => $c], false, 'source', $domain, 'build-guides') : null;
            case DeenDomains::QUIZ:
                return self::coded($code('quiz-'), 'deen:build-quiz', '--set', false, $domain);
            case DeenDomains::LIBRARY:
                $shelf = $code('library-');

                return in_array($shelf, DeenDomains::SHELVES, true) ? self::p('deen:build-library', ['--shelf' => $shelf], false, 'source', $domain, 'build-library') : null;
            case DeenDomains::RECITATION:
                return self::coded($code('recitation-'), 'deen:build-recitation', '--model', false, $domain);
            case DeenDomains::TOOLS:
                return self::p('deen:build-content', ['--only' => 'tools'], false, 'domain', $domain, 'build-content');
            case DeenDomains::AUDIO:
                return self::p('deen:build-content', ['--only' => 'audio'], false, 'domain', $domain, 'build-content');
        }

        return null;
    }

    /** @return array<string,mixed>|null */
    private static function coded(string $code, string $cmd, string $opt, bool $network, string $domain): ?array
    {
        if (!DeenDomains::validCode($code)) {
            return null;
        }

        return self::p($cmd, [$opt => $code], $network, 'source', $domain, ltrim(substr($cmd, 5), '-'));
    }

    /** @param array<string,mixed> $params @return array<string,mixed> */
    private static function p(string $cmd, array $params, bool $network, string $scope, string $domain, string $label): array
    {
        return ['command' => $cmd, 'params' => $params, 'network' => $network, 'scope' => $scope, 'domain' => $domain, 'label' => $label];
    }

    /** الأمر كنص للعرض والسجل (من غير تنفيذ). */
    public static function commandLine(array $plan): string
    {
        $s = (string) $plan['command'];
        foreach ((array) $plan['params'] as $k => $v) {
            $s .= ' ' . $k . '=' . (is_bool($v) ? '1' : (string) $v);
        }

        return mb_substr($s, 0, 250);
    }

    // ------------------------------------------------------------------ queue

    /**
     * ينشئ مهمة queued ويرجّعها. بيرمي DeenReviewException لو المصدر مش معروف أو الشبكة مقفولة أو فيه مهمة شغّالة.
     *
     * @return array<string,mixed>
     * @throws DeenReviewException
     */
    public function enqueue(string $key, ?int $actorId, ?string $ip): array
    {
        if (!self::tableReady()) {
            throw new DeenReviewException('tasks_not_ready', 'Tasks table is missing. Run php artisan migrate.', 503);
        }
        $plan = self::plan($key);
        if (!$plan) {
            throw new DeenReviewException('reimport_unsupported', 'This source cannot be re-imported from the admin page.', 422);
        }
        if ($plan['network'] && !config('deen_admin.reimport.network', true)) {
            throw new DeenReviewException('network_import_disabled', 'Network imports are disabled (DEEN_ADMIN_NETWORK_IMPORT=false). Run the command from the server instead.', 403);
        }
        if (!DB::table('deen_content_sources')->where('source_key', $key)->exists()) {
            throw new DeenReviewException('source_not_found', 'Content source not found.', 404);
        }
        $this->recoverStale();
        if (DB::table(self::T)->whereIn('status', ['queued', 'running'])->exists()) {
            throw new DeenReviewException('task_in_progress', 'Another re-import is still running. Wait for it to finish.', 409);
        }
        $sha = DB::table('deen_content_sources')->where('source_key', $key)->value('sha256');
        $id = (int) DB::table(self::T)->insertGetId([
            'kind' => 'reimport', 'source_key' => $key, 'domain' => $plan['domain'], 'command' => self::commandLine($plan),
            'status' => 'queued', 'before_sha' => $sha, 'actor_id' => $actorId, 'ip_address' => $ip, 'created_at' => now(),
        ]);

        return $this->task($id) ?? [];
    }

    /** مهمة فضلت queued/running أكتر من مدة القفل (العملية وقعت) → failed، عشان متقفلش الباب على طول. */
    public function recoverStale(): void
    {
        $limit = max(60, (int) config('deen_admin.reimport.lock_seconds', 3600));
        DB::table(self::T)->whereIn('status', ['queued', 'running'])
            ->where('created_at', '<', now()->subSeconds($limit))
            ->update(['status' => 'failed', 'error' => 'Timed out or the worker stopped before finishing.', 'finished_at' => now()]);
    }

    // ------------------------------------------------------------------ run

    /** بينفّذ مهمة (بيتنادى من DeenReimportJob). مبيرميش استثناء: أي خطأ بيتسجّل في المهمة. */
    public function run(int $taskId): void
    {
        $row = DB::table(self::T)->where('id', $taskId)->first();
        if (!$row || $row->status !== 'queued') {
            return;
        }
        $key = (string) $row->source_key;
        $plan = self::plan($key);
        $lock = Cache::lock(self::LOCK, max(60, (int) config('deen_admin.reimport.lock_seconds', 3600)));
        if (!$plan || !$lock->get()) {
            $this->finish($taskId, 'failed', $plan ? 'Another re-import holds the lock.' : 'Source is no longer supported.');

            return;
        }
        try {
            DB::table(self::T)->where('id', $taskId)->update(['status' => 'running', 'started_at' => now()]);
            @set_time_limit((int) config('deen_admin.reimport.timeout', 1800));
            $versions = app(DeenContentVersions::class);
            $actor = $row->actor_id ? (int) $row->actor_id : null;

            // نسخة من المحتوى الحالي قبل ما يتبدّل (عشان المقارنة تعرض الفرق الفعلي).
            $versions->capture($key, 'before_reimport', $actor);

            $out = new BufferedOutput();
            $code = Artisan::call($plan['command'], $plan['params'], $out);
            $text = $this->trim($out->fetch());

            app(DeenStore::class)->forget();
            $after = DB::table('deen_content_sources')->where('source_key', $key)->first();
            $afterSha = $after->sha256 ?? null;
            $versions->capture($key, 'after_reimport', $actor);

            DB::table(self::T)->where('id', $taskId)->update([
                'status' => $code === 0 ? 'done' : 'failed',
                'after_sha' => $afterSha,
                'changed' => $row->before_sha !== null && $afterSha !== null ? $row->before_sha !== $afterSha : null,
                'status_after' => $after->status ?? null,
                'output' => $text,
                'error' => $code === 0 ? null : mb_substr('Command exited with code ' . $code, 0, 500),
                'finished_at' => now(),
            ]);
            $this->audit($row, $code === 0 ? 'done' : 'failed', $row->before_sha, $afterSha, $after->status ?? null);
        } catch (\Throwable $e) {
            report($e);
            $this->finish($taskId, 'failed', mb_substr($e->getMessage(), 0, 500));
        } finally {
            optional($lock)->release();
        }
    }

    private function finish(int $id, string $status, ?string $error): void
    {
        DB::table(self::T)->where('id', $id)->update(['status' => $status, 'error' => $error, 'finished_at' => now()]);
    }

    private function trim(string $s): string
    {
        $max = (int) config('deen_admin.reimport.output_bytes', 20000);

        return strlen($s) > $max ? '…' . substr($s, -$max) : $s;
    }

    private function audit(object $row, string $result, ?string $before, ?string $after, ?string $statusAfter): void
    {
        try {
            app(\App\Services\AuditLogService::class)->record(
                $row->actor_id ? (int) $row->actor_id : null, 'deen.source.reimport', 'deen_source', null,
                ['sha256' => $before],
                ['source' => $row->source_key, 'result' => $result, 'sha256' => $after, 'status' => $statusAfter, 'task' => (int) $row->id],
                $row->ip_address
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }

    // ------------------------------------------------------------------ reads

    /** @return array<string,mixed>|null */
    public function task(int $id): ?array
    {
        $r = DB::table(self::T . ' as t')->leftJoin('users as u', 'u.id', '=', 't.actor_id')
            ->where('t.id', $id)->select('t.*', 'u.full_name as actor_name')->first();

        return $r ? $this->format($r, true) : null;
    }

    /** @return list<array<string,mixed>> */
    public function tasks(?string $key = null, int $limit = 30): array
    {
        $q = DB::table(self::T . ' as t')->leftJoin('users as u', 'u.id', '=', 't.actor_id');
        if ($key !== null && $key !== '') {
            $q->where('t.source_key', $key);
        }

        return $q->orderByDesc('t.id')->limit(max(1, min(100, $limit)))->select('t.*', 'u.full_name as actor_name')->get()
            ->map(fn ($r) => $this->format($r, false))->all();
    }

    /** @return array<string,mixed> */
    private function format(object $r, bool $withOutput): array
    {
        $out = [
            'id' => (int) $r->id, 'kind' => $r->kind, 'source' => $r->source_key, 'domain' => $r->domain, 'command' => $r->command,
            'status' => $r->status, 'before_sha256' => $r->before_sha, 'after_sha256' => $r->after_sha,
            'changed' => $r->changed === null ? null : (bool) $r->changed, 'status_after' => $r->status_after, 'error' => $r->error,
            'actor' => $r->actor_id ? ['id' => (int) $r->actor_id, 'name' => $r->actor_name ?? null] : null,
            'created_at' => $r->created_at, 'started_at' => $r->started_at, 'finished_at' => $r->finished_at,
        ];
        if ($withOutput) {
            $out['output'] = $r->output;
        }

        return $out;
    }
}
