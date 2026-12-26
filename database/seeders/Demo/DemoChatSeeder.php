<?php

namespace Database\Seeders\Demo;

use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * الشات كامل:
 *  - محادثات خاصة (طالب/طالب، طالب/دكتور، طالب/معيد، دكتور/دكتور، عضو/كلية) + "الرسائل المحفوظة".
 *  - جروب لكل مجموعة طلابية + جروبات مخصصة (أدمن، روابط دعوة، طلبات انضمام، رسائل نظام).
 *  - رسائل: نص، رد، تحويل، تعديل (بالنسخ القديمة)، حذف للكل، إخفاء، تثبيت، نجمة، تفاعل، منشن، وسوم،
 *    استفتاءات وأصواتها، موقع، موقع مباشر منتهي، صور/PDF/رسائل صوتية، سجل مكالمات.
 *  - إيصالات القراءة + غير المقروء + مفضلة/تثبيت/كتم/أرشيف + حظر وبلاغات.
 * آمن للإعادة (بيتخطّى لو الداتا موجودة).
 */
class DemoChatSeeder extends Seeder
{
    private const DIRECT = 2200;
    private const CUSTOM_GROUPS = 120;
    private const SAVED = 200;
    private const MARK_GROUP = 'إعلانات الجامعة - UIPE';

    private const TABLES = ['conversations', 'conversation_participants', 'messages', 'message_attachments', 'message_versions',
        'message_reactions', 'message_mentions', 'message_hashtags', 'message_read_receipts', 'message_poll_votes',
        'message_stars', 'message_hidden_for_user', 'calls', 'conversation_join_requests', 'user_blocks', 'chat_reports'];

    private Carbon $now;
    private array $A = [];
    private array $names = [];
    private array $buf = [];
    private int $conv = 0;
    private int $msg = 0;
    private int $call = 0;
    private bool $media = false;
    private array $reportable = [];   // [cid, mid, sender, other, body]
    private array $st = ['conv' => 0, 'groups' => 0, 'msg' => 0, 'att' => 0, 'calls' => 0];

    public function run(): void
    {
        DemoKit::seed(20262102);
        DemoKit::flush();
        $this->command?->info('▶ Demo Chat: المحادثات + الجروبات + الرسائل + المكالمات');

        foreach (['conversations', 'conversation_participants', 'messages'] as $t) {
            if (!DemoKit::has($t)) {
                $this->command?->error("جدول {$t} غير موجود — شغّل php artisan migrate الأول.");

                return;
            }
        }
        $this->A = DemoSocialKit::actors();
        if (!$this->A['students'] || !$this->A['doctors']) {
            $this->command?->error('مفيش طلاب/دكاترة — شغّل DemoCoreSeeder الأول.');

            return;
        }
        if (DB::table('conversations')->where('group_name', self::MARK_GROUP)->exists()) {
            $this->command?->warn('الشات الوهمي موجود بالفعل — تم التخطي.');

            return;
        }

        $this->now = Carbon::now();
        $this->media = DemoSocialKit::mediaReady();
        $all = array_merge($this->A['students'], $this->A['doctors'], $this->A['tas'], $this->A['members'], array_values($this->A['faculties']));
        $this->names = DemoSocialKit::names(array_merge(array_column($all, 'uid'), [$this->A['uni_user']]));
        $this->conv = DemoKit::nextId('conversations');
        $this->msg = DemoKit::nextId('messages');
        $this->call = DemoKit::has('calls') ? DemoKit::nextId('calls') : 1;

        DB::transaction(function () {
            $this->seedDirect();
            $this->seedStudentGroups();
            $this->seedCustomGroups();
            $this->seedSaved();
            $this->seedSafety();
            $this->flush();
        });

        $s = $this->st;
        $this->command?->info(sprintf('✓ محادثات: %d (جروبات %d) | رسائل: %d | مرفقات: %d | مكالمات: %d',
            $s['conv'], $s['groups'], $s['msg'], $s['att'], $s['calls']));
    }

    // ───────────────────────────── buffers ─────────────────────────────

    private function put(string $table, array $row): void
    {
        $this->buf[$table][] = $row;
    }

    private function flush(): void
    {
        foreach (self::TABLES as $t) {
            if (!empty($this->buf[$t])) {
                DemoKit::insertMany($t, $this->buf[$t], 300);
                $this->buf[$t] = [];
            }
        }
    }

    private function ts(Carbon $c): string
    {
        return $c->format('Y-m-d H:i:s');
    }

    private function json(array $a): string
    {
        return json_encode($a, JSON_UNESCAPED_UNICODE);
    }

    private function name(int $uid): string
    {
        return $this->names[$uid] ?? 'مستخدم';
    }

    // ───────────────────────────── direct ─────────────────────────────

    private function seedDirect(): void
    {
        $students = $this->A['students'];
        $byFac = [];
        foreach ($students as $s) {
            $byFac[$s['fid']][] = $s['uid'];
        }
        $seen = [];
        for ($i = 0; $i < self::DIRECT; $i++) {
            $kind = DemoKit::weighted(['ss' => 60, 'sd' => 18, 'st' => 10, 'dd' => 6, 'mf' => 6]);
            $s = DemoKit::pick($students);
            [$a, $b] = [$s['uid'], 0];
            if ($kind === 'sd') {
                $b = DemoKit::pick($this->A['doctors'])['uid'];
            } elseif ($kind === 'st' && $this->A['tas']) {
                $b = DemoKit::pick($this->A['tas'])['uid'];
            } elseif ($kind === 'dd') {
                $a = DemoKit::pick($this->A['doctors'])['uid'];
                $b = DemoKit::pick($this->A['doctors'])['uid'];
            } elseif ($kind === 'mf' && $this->A['members'] && $this->A['faculties']) {
                $a = DemoKit::pick($this->A['members'])['uid'];
                $b = DemoKit::pick(array_values($this->A['faculties']))['uid'];
            } else {
                $b = DemoKit::pick($byFac[$s['fid']]);
            }
            $key = min($a, $b) . ':' . max($a, $b);
            if (!$b || $a === $b || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = 1;
            $this->directThread($a, $b);
            if (($i + 1) % 150 === 0) {
                $this->flush();
            }
        }
        $this->flush();
    }

    private function directThread(int $a, int $b): void
    {
        $cid = $this->conv++;
        $this->st['conv']++;
        $start = $this->now->copy()->subDays(mt_rand(1, 120))->subMinutes(mt_rand(0, 1400));
        $count = DemoKit::chance(8) ? mt_rand(30, 60) : mt_rand(3, 18);
        $lines = [DemoKit::pick(DemoSocialKit::CHAT_OPEN), DemoKit::pick(DemoSocialKit::CHAT_REPLY)];
        for ($i = 2; $i < $count - 1; $i++) {
            $lines[] = DemoKit::pick(DemoSocialKit::CHAT_MID);
        }
        $lines[] = DemoKit::pick(DemoSocialKit::CHAT_CLOSE);
        $last = $this->thread($cid, [$a, $b], $lines, $start, false);

        $this->put('conversations', ['id' => $cid, 'subject' => null, 'is_group' => 0, 'group_name' => null,
            'created_at' => $this->ts($start), 'updated_at' => $this->ts($last)]);
        $unread = DemoKit::chance(15);
        foreach ([$a, $b] as $i => $u) {
            $this->participant($cid, $u, 'member', $start, $unread && $i === 1 ? $start : $last->copy()->addMinute()->min($this->now));
        }
    }

    private function participant(int $cid, int $uid, string $role, Carbon $joined, Carbon $lastRead, ?string $source = null, ?int $addedBy = null): void
    {
        $this->put('conversation_participants', [
            'conversation_id' => $cid, 'user_id' => $uid, 'joined_at' => $this->ts($joined), 'last_read_at' => $this->ts($lastRead), 'role' => $role,
            'is_favorite' => DemoKit::chance(6) ? 1 : 0, 'is_pinned' => DemoKit::chance(5) ? 1 : 0, 'is_muted' => DemoKit::chance(6) ? 1 : 0,
            'is_archived' => DemoKit::chance(3) ? 1 : 0, 'join_source' => $source, 'added_by' => $addedBy,
        ]);
    }

    // ───────────────────────────── messages ─────────────────────────────

    /** يكتب خيط رسائل كامل ويرجع وقت آخر رسالة. */
    private function thread(int $cid, array $users, array $lines, Carbon $start, bool $group): Carbon
    {
        $at = $start->copy();
        $prev = [];   // [id, sender, body]
        $sender = $users[0];
        $total = count($lines);
        $gap = max(2, (int) min(600, ($this->now->getTimestamp() - $start->getTimestamp()) / 60 / max(1, $total)));

        foreach ($lines as $i => $body) {
            $at->addMinutes(mt_rand(1, $gap));
            if ($at->gt($this->now)) {
                $at = $this->now->copy();
            }
            if ($group) {
                $sender = DemoKit::pick($users);
            } elseif ($i > 0 && DemoKit::chance(75)) {
                $sender = $sender === $users[0] ? $users[1] : $users[0];
            }
            $other = $sender === $users[0] ? $users[1 % count($users)] : $users[0];
            $id = $this->msg++;
            $type = 'text';
            $meta = null;
            $att = null;
            $extra = [];

            $r = mt_rand(1, 1000);
            if ($i > 1 && $r <= 45 && $this->media) {
                $att = DemoKit::weighted(['image' => 50, 'audio' => 30, 'pdf' => 20]);
                $body = $att === 'image' && DemoKit::chance(40) ? 'شوف الصورة دي' : '';
            } elseif ($i > 1 && $r <= 55) {
                $loc = DemoKit::pick(DemoSocialKit::LOCATIONS);
                $type = 'location';
                $meta = ['lat' => $loc['lat'], 'lng' => $loc['lng'], 'accuracy' => mt_rand(5, 40)];
                $body = "📍 https://www.google.com/maps?q={$loc['lat']},{$loc['lng']}";
            } elseif ($i > 1 && $r <= 59) {
                $loc = DemoKit::pick(DemoSocialKit::LOCATIONS);
                $type = 'live_location';
                $t = $at->getTimestamp();
                $meta = ['lat' => $loc['lat'], 'lng' => $loc['lng'], 'accuracy' => 12, 'started_ts' => $t, 'expires_ts' => $t + 900,
                    'updated_ts' => $t + 600, 'duration_min' => 15, 'ended' => true, 'ended_ts' => $t + 900];
                $body = '📍 Live location';
            } elseif ($group && $i > 1 && $r <= 80) {
                [$q, $opts] = DemoKit::pick(DemoSocialKit::POLLS);
                $type = 'poll';
                $meta = ['question' => $q, 'options' => $opts];
                $body = '';
                foreach (DemoSocialKit::sample($users, mt_rand(2, 18)) as $voter) {
                    $this->put('message_poll_votes', ['message_id' => $id, 'user_id' => $voter, 'option_index' => mt_rand(0, count($opts) - 1),
                        'created_at' => $this->ts($at->copy()->addMinutes(mt_rand(1, 300))->min($this->now))]);
                }
            } elseif (!$group && $i > 1 && $r <= 80 && DemoKit::has('calls')) {
                $type = 'call';
                [$body, $meta] = $this->makeCall($cid, $id, $sender, $other, $at);
            }

            $parent = $prev && DemoKit::chance(8) ? DemoKit::pick(array_slice($prev, -6))[0] : null;
            if ($prev && $type === 'text' && DemoKit::chance(1)) {
                $extra['forwarded_from_id'] = DemoKit::pick($prev)[0];
            }
            if ($group && $type === 'text' && DemoKit::chance(4) && $other !== $sender) {
                $body = '@' . $this->name($other) . ' ' . $body;
                $this->put('message_mentions', ['message_id' => $id, 'mentioned_user_id' => $other, 'created_at' => $this->ts($at)]);
            }
            if ($group && $type === 'text' && !$att && DemoKit::chance(3)) {
                $tag = DemoKit::pick(DemoSocialKit::HASHTAGS);
                $body .= ' #' . $tag;
                $this->put('message_hashtags', ['message_id' => $id, 'tag' => mb_strtolower($tag)]);
            }

            // تعديل / حذف / تثبيت
            $edited = $type === 'text' && !$att && DemoKit::chance(3);
            $deleted = $type === 'text' && !$att && !$edited && DemoKit::chance(2);
            if ($edited) {
                $this->put('message_versions', ['message_id' => $id, 'body' => $body, 'edited_at' => $this->ts($at->copy()->addMinutes(2)->min($this->now))]);
                $body .= ' (للتوضيح)';
            }
            $pinned = !$deleted && $type === 'text' && DemoKit::chance($group ? 2 : 1);

            $this->put('messages', [
                'id' => $id, 'conversation_id' => $cid, 'sender_id' => $sender, 'body' => $deleted ? '' : $body,
                'parent_message_id' => $parent, 'forwarded_from_id' => $extra['forwarded_from_id'] ?? null, 'message_type' => $type,
                'metadata' => $meta ? $this->json($meta) : null, 'created_at' => $this->ts($at),
                'is_edited' => $edited ? 1 : 0, 'edited_at' => $edited ? $this->ts($at->copy()->addMinutes(2)->min($this->now)) : null,
                'is_pinned' => $pinned ? 1 : 0, 'pinned_at' => $pinned ? $this->ts($at) : null, 'pinned_by' => $pinned ? $sender : null, 'pinned_until' => null,
                'is_deleted' => $deleted ? 1 : 0, 'deleted_at' => $deleted ? $this->ts($at->copy()->addMinutes(3)->min($this->now)) : null,
                'deleted_by' => $deleted ? $sender : null, 'original_body' => $deleted ? $body : null,
            ]);
            $this->st['msg']++;

            if ($att) {
                $this->attachment($cid, $id, $sender, $att, $at);
            }
            if (!$deleted) {
                if (DemoKit::chance($group ? 12 : 8)) {
                    foreach (DemoSocialKit::sample($users, $group ? mt_rand(1, 6) : 1) as $u) {
                        $this->put('message_reactions', ['message_id' => $id, 'user_id' => $u, 'emoji' => DemoKit::pick(DemoSocialKit::EMOJIS),
                            'created_at' => $this->ts($at->copy()->addMinutes(1)->min($this->now))]);
                    }
                }
                if (DemoKit::chance(1)) {
                    $this->put('message_stars', ['user_id' => DemoKit::pick($users), 'message_id' => $id, 'created_at' => $this->ts($at)]);
                }
                if (!$group && $type === 'text' && $body !== '' && DemoKit::chance(1)) {
                    $this->reportable[] = [$cid, $id, $sender, $other, $body];
                }
            }
            if (DemoKit::chance(1)) {
                $this->put('message_hidden_for_user', ['message_id' => $id, 'user_id' => DemoKit::pick($users), 'hidden_at' => $this->ts($at)]);
            }
            // إيصالات القراءة لآخر الرسائل بس
            if ($i >= $total - ($group ? 2 : 4)) {
                $readers = $group ? DemoSocialKit::sample($users, mt_rand(2, 20)) : [$other];
                foreach ($readers as $u) {
                    if ($u !== $sender) {
                        $this->put('message_read_receipts', ['message_id' => $id, 'user_id' => $u,
                            'delivered_at' => $this->ts($at), 'read_at' => DemoKit::chance(85) ? $this->ts($at->copy()->addMinutes(2)->min($this->now)) : null]);
                    }
                }
            }
            $prev[] = [$id, $sender, $body];
        }

        return $at;
    }

    private function attachment(int $cid, int $mid, int $uid, string $type, Carbon $at): void
    {
        if ($type === 'image') {
            $src = sprintf('img_%02d.jpg', mt_rand(1, DemoSocialKit::IMAGES));
            [$kind, $mime, $ext, $orig, $w, $h, $dur] = ['image', 'image/jpeg', 'jpg', 'photo.jpg', 1200, 675, null];
        } elseif ($type === 'audio') {
            $v = mt_rand(1, count(DemoSocialKit::VOICES));
            $src = sprintf('voice_%02d.m4a', $v);
            [$kind, $mime, $ext, $orig, $w, $h, $dur] = ['audio', 'audio/mp4', 'm4a', 'voice-message-' . $mid . '.m4a', null, null, DemoSocialKit::VOICES[$v - 1]];
        } else {
            $src = sprintf('doc_%02d.pdf', mt_rand(1, DemoSocialKit::DOCS));
            [$kind, $mime, $ext, $orig, $w, $h, $dur] = ['pdf', 'application/pdf', 'pdf', 'lecture.pdf', null, null, null];
        }
        $f = DemoSocialKit::copyTo($src, "uploads/messages/conv_{$cid}/{$mid}_{$src}");
        if (!$f) {
            return;
        }
        $this->put('message_attachments', [
            'message_id' => $mid, 'uploader_id' => $uid, 'kind' => $kind, 'stored_path' => $f['path'], 'thumbnail_path' => null,
            'original_name' => $orig, 'mime_type' => $mime, 'extension' => $ext, 'size_bytes' => $f['size'],
            'width' => $w, 'height' => $h, 'duration_seconds' => $dur, 'created_at' => $this->ts($at),
        ]);
        $this->st['att']++;
    }

    /** صف في calls + نص/metadata رسالة السجل. @return array{0:string,1:array} */
    private function makeCall(int $cid, int $mid, int $caller, int $callee, Carbon $at): array
    {
        $id = $this->call++;
        $type = DemoKit::chance(70) ? 'audio' : 'video';
        $status = DemoKit::weighted(['ended' => 65, 'missed' => 18, 'declined' => 10, 'cancelled' => 7]);
        $dur = $status === 'ended' ? mt_rand(15, 1500) : null;
        $outcome = $status === 'ended' ? 'completed' : $status;
        $label = $type === 'video' ? 'video' : 'voice';
        $clock = $dur ? sprintf('%d:%02d', intdiv($dur, 60), $dur % 60) : '';
        $body = match ($outcome) {
            'completed' => ucfirst($label) . " call ({$clock})",
            'declined'  => "Declined {$label} call",
            'cancelled' => "Cancelled {$label} call",
            default     => "Missed {$label} call",
        };
        $this->put('calls', [
            'id' => $id, 'conversation_id' => $cid, 'caller_id' => $caller, 'callee_id' => $callee, 'type' => $type, 'status' => $status,
            'end_reason' => ['ended' => 'hangup', 'missed' => 'timeout', 'declined' => 'declined', 'cancelled' => 'cancelled'][$status],
            'created_at' => $this->ts($at), 'answered_at' => $dur ? $this->ts($at->copy()->addSeconds(6)) : null,
            'ended_at' => $this->ts($at->copy()->addSeconds(($dur ?? 20) + 6)), 'duration_seconds' => $dur, 'log_message_id' => $mid,
        ]);
        $this->st['calls']++;

        return [$body, ['call_id' => $id, 'call_type' => $type, 'outcome' => $outcome, 'duration' => $dur, 'caller_id' => $caller, 'callee_id' => $callee]];
    }

    private function system(int $cid, int $actor, string $event, string $fallback, Carbon $at, array $meta = []): void
    {
        $meta = array_merge(['event' => $event], $meta, ['actor_id' => $actor, 'actor_name' => $this->name($actor)]);
        $this->put('messages', [
            'id' => $this->msg++, 'conversation_id' => $cid, 'sender_id' => $actor, 'body' => $this->name($actor) . ' ' . $fallback,
            'message_type' => 'system', 'metadata' => $this->json($meta), 'created_at' => $this->ts($at),
        ]);
        $this->st['msg']++;
    }

    // ───────────────────────────── groups ─────────────────────────────

    private function groupLines(int $n): array
    {
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = DemoKit::pick(DemoSocialKit::GROUP_LINES);
        }

        return $out;
    }

    private function seedStudentGroups(): void
    {
        $byGroup = [];
        foreach ($this->A['students'] as $s) {
            if ($s['gid']) {
                $byGroup[$s['gid']][] = $s['uid'];
            }
        }
        if (!$byGroup) {
            return;
        }
        $rows = DB::table('student_groups')->whereIn('id', array_keys($byGroup))->pluck('name', 'id');
        $taken = DB::table('conversations')->whereNotNull('student_group_id')->pluck('student_group_id')->flip();
        foreach ($byGroup as $gid => $users) {
            if (!isset($rows[$gid]) || isset($taken[$gid]) || count($users) < 2) {
                continue;
            }
            $cid = $this->conv++;
            $this->st['conv']++;
            $this->st['groups']++;
            $name = $rows[$gid] . ' — Group Chat';
            $start = $this->now->copy()->subDays(mt_rand(60, 130));
            $last = $this->thread($cid, $users, $this->groupLines(mt_rand(60, 120)), $start, true);
            $this->put('conversations', ['id' => $cid, 'subject' => $name, 'is_group' => 1, 'group_name' => $name, 'student_group_id' => $gid,
                'created_at' => $this->ts($start), 'updated_at' => $this->ts($last)]);
            foreach ($users as $u) {
                $read = DemoKit::chance(70) ? $last->copy()->addMinute()->min($this->now) : $last->copy()->subDays(mt_rand(1, 20));
                $this->participant($cid, $u, 'member', $start, $read);
            }
            $this->flush();
        }
    }

    private function seedCustomGroups(): void
    {
        $byFac = [];
        foreach ($this->A['students'] as $s) {
            $byFac[$s['fid']][] = $s['uid'];
        }

        // جروب الإعلانات الرسمي (الأدمنز بس اللي يبعتوا) — وهو كمان علامة إن الـ seeder اشتغل
        $official = array_merge(
            array_column(array_values($this->A['faculties']), 'uid'),
            array_column(DemoSocialKit::sample($this->A['students'], 300), 'uid')
        );
        $this->customGroup(self::MARK_GROUP, 'القناة الرسمية لإعلانات الجامعة.', $this->A['uni_user'], $official, true);

        for ($i = 0; $i < self::CUSTOM_GROUPS; $i++) {
            $fid = (int) DemoKit::pick(array_keys($byFac));
            $members = DemoSocialKit::sample($byFac[$fid], mt_rand(5, 28));
            $owner = $members[0];
            $fac = $this->A['faculties'][$fid]['name'] ?? 'الجامعة';
            $name = sprintf(DemoKit::pick(DemoSocialKit::GROUP_NAMES), $fac) . ' ' . ($i + 1);
            $this->customGroup($name, DemoKit::pick(DemoSocialKit::GROUP_DESC), $owner, array_slice($members, 1), false);
            if (($i + 1) % 20 === 0) {
                $this->flush();
            }
        }
        $this->flush();
    }

    private function customGroup(string $name, string $desc, int $owner, array $others, bool $adminsOnly): void
    {
        $cid = $this->conv++;
        $this->st['conv']++;
        $this->st['groups']++;
        $others = array_values(array_diff(array_unique($others), [$owner]));
        $users = array_merge([$owner], $others);
        $admins = $others ? array_slice($others, 0, $adminsOnly ? 5 : mt_rand(0, 2)) : [];
        $start = $this->now->copy()->subDays(mt_rand(10, 110));

        $this->system($cid, $owner, 'created', 'created the group', $start);
        foreach (array_slice($others, 0, 3) as $u) {
            $this->system($cid, $owner, 'added', 'added ' . $this->name($u), $start->copy()->addMinute(), ['target_id' => $u, 'target_name' => $this->name($u)]);
        }
        foreach ($admins as $u) {
            $this->system($cid, $owner, 'promoted', 'made ' . $this->name($u) . ' an admin', $start->copy()->addMinutes(2), ['target_id' => $u, 'target_name' => $this->name($u)]);
        }
        $writers = $adminsOnly ? array_merge([$owner], $admins) : $users;
        if (count($writers) < 2) {
            $writers[] = $writers[0];
        }
        $last = $this->thread($cid, array_values($writers), $this->groupLines(mt_rand(15, 60)), $start->copy()->addMinutes(5), true);

        $this->put('conversations', [
            'id' => $cid, 'subject' => $name, 'is_group' => 1, 'group_name' => $name, 'description' => $desc, 'created_by' => $owner,
            'invite_token' => bin2hex(random_bytes(16)), 'invite_enabled' => 1, 'only_admins_send' => $adminsOnly ? 1 : 0,
            'members_can_edit_info' => 0, 'members_can_add' => !$adminsOnly && DemoKit::chance(40) ? 1 : 0,
            'join_approval' => !$adminsOnly && DemoKit::chance(25) ? 1 : 0, 'created_at' => $this->ts($start), 'updated_at' => $this->ts($last),
        ]);
        foreach ($users as $u) {
            $role = $u === $owner ? 'owner' : (in_array($u, $admins, true) ? 'admin' : 'member');
            $read = DemoKit::chance(75) ? $last->copy()->addMinute()->min($this->now) : $last->copy()->subDays(mt_rand(1, 10));
            $this->participant($cid, $u, $role, $start, $read, $u === $owner ? 'created' : 'added', $u === $owner ? null : $owner);
        }
        if (!$adminsOnly && DemoKit::chance(35)) {
            foreach (DemoSocialKit::sample($this->A['students'], mt_rand(1, 4)) as $s) {
                if (!in_array($s['uid'], $users, true)) {
                    $status = DemoKit::weighted(['pending' => 60, 'rejected' => 40]);
                    $this->put('conversation_join_requests', [
                        'conversation_id' => $cid, 'user_id' => $s['uid'], 'status' => $status, 'created_at' => $this->ts($this->now->copy()->subDays(mt_rand(1, 9))),
                        'decided_by' => $status === 'pending' ? null : $owner, 'decided_at' => $status === 'pending' ? null : $this->ts($this->now),
                    ]);
                }
            }
        }
    }

    // ───────────────────────────── saved / safety ─────────────────────────────

    private function seedSaved(): void
    {
        if (!in_array('saved_for_user_id', DemoKit::columns('conversations'), true)) {
            return;
        }
        $taken = DB::table('conversations')->whereNotNull('saved_for_user_id')->pluck('saved_for_user_id')->flip();
        $notes = ['ملاحظة: مراجعة الفصل الثالث قبل الخميس', 'رقم القاعة: 204', 'قائمة المراجع المطلوبة', 'موعد تسليم المشروع آخر الشهر', 'https://laravel.com/docs'];
        foreach (DemoSocialKit::sample($this->A['students'], self::SAVED) as $s) {
            if (isset($taken[$s['uid']])) {
                continue;
            }
            $cid = $this->conv++;
            $this->st['conv']++;
            $at = $this->now->copy()->subDays(mt_rand(1, 60));
            $start = $at->copy();
            foreach (DemoSocialKit::sample($notes, mt_rand(1, 4)) as $n) {
                $at->addMinutes(mt_rand(5, 600))->min($this->now);
                $this->put('messages', ['id' => $this->msg++, 'conversation_id' => $cid, 'sender_id' => $s['uid'], 'body' => $n,
                    'message_type' => 'text', 'created_at' => $this->ts($at->copy()->min($this->now))]);
                $this->st['msg']++;
            }
            $this->put('conversations', ['id' => $cid, 'is_group' => 0, 'saved_for_user_id' => $s['uid'],
                'created_at' => $this->ts($start), 'updated_at' => $this->ts($at->copy()->min($this->now))]);
            $this->put('conversation_participants', ['conversation_id' => $cid, 'user_id' => $s['uid'], 'joined_at' => $this->ts($start),
                'last_read_at' => $this->ts($this->now), 'role' => 'owner', 'is_pinned' => 1]);
        }
        $this->flush();
    }

    private function seedSafety(): void
    {
        $this->flush();
        if (DemoKit::has('user_blocks')) {
            $seen = DB::table('user_blocks')->get(['blocker_user_id', 'blocked_user_id'])
                ->mapWithKeys(fn ($r) => [$r->blocker_user_id . ':' . $r->blocked_user_id => 1])->all();
            for ($i = 0; $i < 60; $i++) {
                $a = DemoKit::pick($this->A['students'])['uid'];
                $b = DemoKit::pick($this->A['students'])['uid'];
                if ($a !== $b && !isset($seen[$a . ':' . $b])) {
                    $seen[$a . ':' . $b] = 1;
                    $this->put('user_blocks', ['blocker_user_id' => $a, 'blocked_user_id' => $b, 'created_at' => $this->ts($this->now->copy()->subDays(mt_rand(1, 60)))]);
                }
            }
        }
        if (DemoKit::has('chat_reports')) {
            $facOf = array_column($this->A['students'], 'fid', 'uid');
            foreach (array_slice($this->reportable, 0, 40) as [$cid, $mid, $sender, $other, $body]) {
                $status = DemoKit::weighted(['pending' => 45, 'reviewing' => 15, 'resolved' => 25, 'dismissed' => 15]);
                $at = $this->now->copy()->subDays(mt_rand(0, 30));
                $done = in_array($status, ['resolved', 'dismissed'], true);
                $this->put('chat_reports', [
                    'reporter_user_id' => $other, 'reported_user_id' => $sender, 'conversation_id' => $cid, 'message_id' => $mid,
                    'reason' => DemoKit::pick(['harassment', 'spam', 'inappropriate', 'other']), 'details' => 'برجاء مراجعة هذه الرسالة.',
                    'message_snapshot' => $body, 'university_id' => $this->A['uni_id'], 'faculty_id' => $facOf[$sender] ?? null, 'status' => $status,
                    'reviewed_by' => $done ? $this->A['uni_user'] : null, 'reviewed_at' => $done ? $this->ts($this->now) : null,
                    'resolution_notes' => $done ? 'تمت المراجعة.' : null, 'created_at' => $this->ts($at), 'updated_at' => $this->ts($at),
                ]);
            }
        }
        $this->flush();
    }
}
