<?php

namespace App\Console\Commands;

use App\Services\Realtime\RealtimeSettings;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * خطة Pusher الاحتياطي — بند 3: عرض/تعديل إعدادات الـ Realtime من الـ CLI (لحد لوحة الأدمن، بند 10).
 *
 *   php artisan realtime:settings
 *   php artisan realtime:settings --set=mode=auto --set=pusher.cluster=eu
 *   php artisan realtime:settings --secret          (بيسأل عن pusher.secret من غير ما يظهر)
 *   php artisan realtime:settings --unset=mode      (يرجع للـ ENV)
 */
class RealtimeSettingsCommand extends Command
{
    protected $signature = 'realtime:settings
        {--set=* : key=value}
        {--unset=* : key to remove (falls back to ENV)}
        {--secret : prompt (hidden) for pusher.secret}';

    protected $description = 'Show or change the realtime (Reverb/Pusher) settings stored in the database';

    public function handle(): int
    {
        $changes = [];

        foreach ((array) $this->option('set') as $pair) {
            if (!str_contains($pair, '=')) {
                $this->error("Expected key=value, got: {$pair}");

                return self::FAILURE;
            }
            [$key, $value] = explode('=', $pair, 2);
            if (RealtimeSettings::isSecret($key)) {
                $this->error("Use --secret for {$key} so it does not end up in shell history.");

                return self::FAILURE;
            }
            $changes[$key] = $value;
        }

        foreach ((array) $this->option('unset') as $key) {
            $changes[$key] = null;
        }

        if ($this->option('secret')) {
            $secret = (string) $this->secret('Pusher app secret');
            if (trim($secret) !== '') {
                $changes['pusher.secret'] = $secret;
            }
        }

        if ($changes !== []) {
            try {
                $changed = RealtimeSettings::set($changes);
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
            $this->info('Saved: ' . implode(', ', $changed));
        }

        $rows = [];
        foreach (RealtimeSettings::snapshot() as $key => $item) {
            $value = $item['secret']
                ? ($item['source'] === 'none' ? '-' : '********')
                : ($item['value'] ?? '-');
            $rows[] = [$key, $value, $item['source']];
        }
        $this->table(['key', 'value', 'source'], $rows);

        return self::SUCCESS;
    }
}
