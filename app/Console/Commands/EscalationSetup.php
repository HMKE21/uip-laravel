<?php

namespace App\Console\Commands;

use App\Services\EscalationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Ready-made escalation setup (Security → Escalation & On-call): one email channel, one policy for important events,
 * one daily digest. Safe to run more than once — anything that already exists (by name) is left alone.
 *
 *   php artisan escalation:setup --email=you@example.com [--test]
 *
 * Phone numbers are not a supported channel (there is no SMS provider in the platform): email, Slack, Telegram and webhook only.
 */
class EscalationSetup extends Command
{
    protected $signature = 'escalation:setup {--email= : Address that receives the important warnings} {--hour=8 : Hour (server time) of the daily digest} {--test : Send a test message to the channel afterwards}';
    protected $description = 'Create a ready-to-use escalation channel, policy and daily digest that email important security warnings';

    public function handle(EscalationService $esc): int
    {
        $email = strtolower(trim((string) $this->option('email')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Pass a valid address, e.g. --email=you@example.com');
            return self::FAILURE;
        }

        $chName = 'Security email';
        $channelId = DB::table('escalation_channels')->where('name', $chName)->value('id');
        if ($channelId) {
            $this->line("Channel \"{$chName}\" already exists (#{$channelId}) — left as is.");
        } else {
            $ch = $esc->saveChannel(null, ['type' => 'email', 'name' => $chName, 'min_severity' => 'high', 'config' => ['recipients' => [$email]], 'is_active' => true], null, null);
            $channelId = (int) $ch['id'];
            $this->info("Created channel \"{$chName}\" → {$email}");
        }

        $polName = 'Important warnings → email';
        if (DB::table('escalation_policies')->where('name', $polName)->exists()) {
            $this->line("Policy \"{$polName}\" already exists — left as is.");
        } else {
            // alerts + incidents of high / critical severity; if nobody opens them within 30 minutes, every security admin gets them too.
            $esc->savePolicy(null, [
                'name' => $polName, 'source' => 'any', 'min_severity' => 'high', 'types' => [],
                'channel_ids' => [$channelId], 'notify_oncall' => false,
                'ack_timeout_minutes' => 30, 'level2_channel_ids' => [$channelId], 'level2_notify_admins' => true, 'is_active' => true,
            ], null, null);
            $this->info("Created policy \"{$polName}\" (high & critical, level 2 after 30 minutes).");
        }

        $digName = 'Daily security summary';
        if (DB::table('escalation_digests')->where('name', $digName)->exists()) {
            $this->line("Digest \"{$digName}\" already exists — left as is.");
        } else {
            $esc->saveDigest(null, [
                'name' => $digName, 'frequency' => 'daily', 'hour' => max(0, min(23, (int) $this->option('hour'))),
                'channel_ids' => [$channelId], 'sections' => EscalationService::SECTIONS, 'is_active' => true,
            ], null, null);
            $this->info("Created digest \"{$digName}\" (daily at " . (int) $this->option('hour') . ':00 server time).');
        }

        if ($this->option('test')) {
            $r = $esc->testChannel((int) $channelId, null, null);
            $r['ok'] ? $this->info('Test email sent.') : $this->error('Test failed: ' . ($r['error'] ?? 'unknown error'));
        }

        return self::SUCCESS;
    }
}
