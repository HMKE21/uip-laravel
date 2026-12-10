<?php

namespace App\Console\Commands;

use App\Services\Deen\DeenReview;
use App\Services\Deen\DeenReviewException;
use App\Services\Deen\DeenReviewService;
use Illuminate\Console\Command;

/**
 * php artisan deen:review list
 * php artisan deen:review sync                         (يسجّل المحتوى الموجود في سجل المراجعة ويثبّت الحالات في manifest.json)
 * php artisan deen:review approve quran-text-uthmani --user=1 --note="تمت المراجعة"
 * php artisan deen:review approve-all --user=1         (يقدّم كل المسودات ويعتمدها — للتجربة أو لمحتوى راجعته فعلًا)
 * أفعال أخرى: submit | reject | suspend | reopen (reject و suspend لازم --note)
 */
class DeenReviewCommand extends Command
{
    protected $signature = 'deen:review
        {action : list | sync | submit | approve | reject | suspend | reopen | approve-all}
        {key? : مفتاح المصدر (مثال: quran-text-uthmani)}
        {--user= : رقم المستخدم الذي يُسجَّل الإجراء باسمه}
        {--note= : ملاحظة / سبب}';
    protected $description = 'Deen: Sharia review workflow for content sources (list, sync, submit, approve, reject, suspend, reopen).';

    public function handle(DeenReviewService $svc): int
    {
        if (!DeenReviewService::tablesReady()) {
            $this->error('Review tables are missing. Run php artisan migrate first.');

            return self::FAILURE;
        }
        $action = (string) $this->argument('action');
        $user = $this->option('user') !== null && $this->option('user') !== '' ? (int) $this->option('user') : null;
        $note = $this->option('note') !== null ? (string) $this->option('note') : null;

        try {
            if ($action === 'sync') {
                $svc->syncFromManifest($user);
                $this->info('Synced.');
            } elseif ($action === 'approve-all') {
                foreach ($svc->sources() as $s) {
                    if (!$s['in_manifest']) {
                        continue;
                    }
                    if ($s['status'] === DeenReview::DRAFT) {
                        $svc->transition($s['key'], 'submit', $user, $note);
                        $s['status'] = DeenReview::IN_REVIEW;
                    }
                    if ($s['status'] === DeenReview::IN_REVIEW) {
                        $svc->transition($s['key'], 'approve', $user, $note);
                        $this->line("approved: {$s['key']}");
                    }
                }
            } elseif ($action !== 'list') {
                if (!isset(DeenReview::ACTIONS[$action])) {
                    $this->error('Unknown action.');

                    return self::FAILURE;
                }
                $key = (string) $this->argument('key');
                if ($key === '') {
                    $this->error('Source key is required.');

                    return self::FAILURE;
                }
                $svc->transition($key, $action, $user, $note);
                $this->info("{$action}: {$key} OK");
            }
        } catch (DeenReviewException $e) {
            $this->error("[{$e->errorCode}] {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->table(['key', 'type', 'status', 'servable', 'license'], array_map(
            fn ($s) => [$s['key'], $s['type'], $s['status'], $s['servable'] ? 'yes' : 'no', (string) $s['license']],
            $svc->sources()
        ));

        return self::SUCCESS;
    }
}
