<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/**
 * Report / export files used to live in public/uploads/reports, so anyone with the URL could open them without signing in.
 * They now live in storage/app/private/uploads/reports and are only served by GET /api/v1/stored-files/reports/{name}
 * (signed-in owner or admin). This moves the files that already exist, and drops a deny-all .htaccess behind in the old
 * public folder (Apache; on nginx also add `location ^~ /uploads/reports/ { return 404; }`).
 *
 * Safe to run more than once: only moves what is still in the old folder; a failure on one file is logged, never fatal.
 */
return new class extends Migration
{
    public function up(): void
    {
        $rel = trim((string) config('upload.paths.reports', 'uploads/reports'), '/');
        $old = public_path($rel);
        $new = storage_path('app/private/' . $rel);

        try {
            if (!is_dir($new) && !@mkdir($new, 0775, true) && !is_dir($new)) {
                Log::warning('privatize_report_files: could not create ' . $new);
                return;
            }
            if (is_dir($old)) {
                foreach (scandir($old) ?: [] as $f) {
                    $src = $old . '/' . $f;
                    if ($f === '.' || $f === '..' || $f === '.htaccess' || !is_file($src)) {
                        continue;
                    }
                    try {
                        $dst = $new . '/' . $f;
                        if (!@rename($src, $dst)) { // different filesystems (volume): copy then delete
                            if (@copy($src, $dst)) {
                                @unlink($src);
                            } else {
                                Log::warning('privatize_report_files: could not move ' . $f);
                            }
                        }
                    } catch (\Throwable $e) {
                        Log::warning('privatize_report_files: ' . $f . ': ' . $e->getMessage());
                    }
                }
                @file_put_contents($old . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
            }
        } catch (\Throwable $e) {
            Log::warning('privatize_report_files skipped: ' . $e->getMessage());
        }
    }

    public function down(): void
    {
        // Intentionally empty: files stay private.
    }
};
