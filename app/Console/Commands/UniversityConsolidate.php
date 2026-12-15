<?php

namespace App\Console\Commands;

use App\Services\UniversityMergeService;
use App\Support\SingleUniversity;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Single-university mode: merge every other live university into the primary one.
 * Reuses UniversityMergeService (rows are MOVED, the emptied universities are soft-deleted and restorable).
 */
class UniversityConsolidate extends Command
{
    protected $signature = 'university:consolidate {primary? : e-mail of the university account (e.g. university@uip.demo) or the university id; default: UNIVERSITY_PRIMARY_EMAIL / UNIVERSITY_PRIMARY_ID} {--dry-run : show what would move, change nothing}';
    protected $description = 'Merge all universities into ONE (single-university mode)';

    public function handle(UniversityMergeService $merge): int
    {
        $dry = (bool) $this->option('dry-run');
        $arg = $this->argument('primary');
        if ($arg && str_contains((string) $arg, '@')) {
            $primary = SingleUniversity::idByEmail((string) $arg);
            if (!$primary) {
                $this->error("No live university belongs to the account {$arg}.");
                return self::FAILURE;
            }
        } else {
            $primary = $arg ? (int) $arg : SingleUniversity::id();
        }

        $live = DB::table('universities')->whereNull('deleted_at')->get(['id', 'official_name_ar', 'official_name_en']);
        if ($live->isEmpty()) {
            $this->warn('No live universities.');
            return self::SUCCESS;
        }
        if (!$primary || !$live->contains('id', $primary)) {
            $this->error('Primary university not found among live universities. Live ones:');
            foreach ($live as $u) {
                $this->line("  #{$u->id}  {$u->official_name_ar} / {$u->official_name_en}");
            }
            return self::FAILURE;
        }

        $this->info(($dry ? '[dry-run] ' : '') . "Primary university: #{$primary}");
        $failed = 0;
        foreach ($live as $u) {
            if ((int) $u->id === $primary) {
                continue;
            }
            $r = $merge->merge($primary, (int) $u->id, $dry);
            $label = "#{$u->id} {$u->official_name_ar}";
            if ($r['ok']) {
                $this->line("  merged {$label}: " . (array_sum($r['moved']) ?: 0) . ' rows moved');
            } else {
                $failed++;
                $this->error("  FAILED {$label}: " . ($r['error'] ?? 'unknown'));
            }
        }

        if (!$dry) {
            SingleUniversity::forget();
            $this->comment("Pin it in .env:  UNIVERSITY_PRIMARY_EMAIL=" . (config('university.primary_email') ?: 'university@uip.demo') . "  (or UNIVERSITY_PRIMARY_ID={$primary})");
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
