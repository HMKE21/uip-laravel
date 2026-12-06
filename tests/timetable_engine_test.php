<?php
// تشغيل: php tests/timetable_engine_test.php  (من جذر المشروع) — اختبار نقي من غير DB/Laravel
spl_autoload_register(function ($c) { $f = __DIR__ . '/../app/Support/Timetable/' . substr($c, strrpos($c, '\\') + 1) . '.php'; if (is_file($f)) require $f; });
use App\Support\Timetable\{TtSession as S, TtRoom, TtContext, TtRuleSet, TtEngine, TtScheduler};

$fail = 0;
function ok($c, $m) { global $fail; echo ($c ? 'PASS ' : 'FAIL ') . $m . "\n"; if (!$c) $fail++; }
function mk($id, $o = []) { return S::fromArray($o + ['id' => $id, 'course_id' => 1, 'day' => 6, 'start' => '09:00', 'end' => '10:00', 'room_id' => 1, 'staff_id' => 1, 'faculty_id' => 1, 'year' => 1, 'semester' => 1, 'kind' => 'lecture', 'size' => 40]); }
$rooms = [1 => new TtRoom(1, 'A1', 'A1', null, 'classroom', 50), 2 => new TtRoom(2, 'A2', 'A2', null, 'classroom', 30), 3 => new TtRoom(3, 'L1', 'L1', null, 'lab', 40)];
$ctx = new TtContext(new TtRuleSet(), $rooms);
$e = new TtEngine($ctx);
$rules = fn ($vs) => array_map(fn ($v) => $v->rule . ':' . $v->severity, $vs);

$vs = $e->evaluate([mk('a'), mk('b', ['course_id' => 2, 'start' => '09:30', 'end' => '10:30'])]);
ok(in_array('room_conflict:block', $rules($vs)), 'room conflict');
ok(in_array('staff_conflict:block', $rules($vs)), 'staff conflict');
ok(in_array('cohort_conflict:block', $rules($vs)), 'cohort conflict');

$vs = $e->evaluate([mk('a'), mk('b', ['course_id' => 2, 'start' => '10:00', 'end' => '11:00'])]);
ok(!array_filter($rules($vs), fn ($x) => str_contains($x, 'conflict')), 'back-to-back is not a conflict');

$vs = $e->evaluate([mk('a', ['joint' => 'J']), mk('b', ['course_id' => 2, 'joint' => 'J', 'department_id' => 5])]);
ok(!array_filter($rules($vs), fn ($x) => str_contains($x, 'conflict')), 'joint lecture shares room/staff/cohort');

$vs = $e->evaluate([mk('a', ['acks' => ['cohort_conflict']]), mk('b', ['course_id' => 2, 'room_id' => 2, 'staff_id' => 2, 'acks' => ['cohort_conflict']])]);
$c = array_values(array_filter($vs, fn ($v) => $v->rule === 'cohort_conflict'));
ok($c && $c[0]->severity === 'info' && $c[0]->acknowledged, 'acknowledged cohort conflict downgraded');

$vs = $e->evaluate([mk('a', ['group_key' => 'n1']), mk('b', ['course_id' => 2, 'room_id' => 2, 'staff_id' => 2, 'group_key' => 'n2'])]);
ok(!array_filter($rules($vs), fn ($x) => str_starts_with($x, 'cohort_conflict')), 'different groups do not clash');

$vs = $e->evaluate([mk('a', ['room_id' => 2, 'size' => 45])]);
ok(in_array('room_capacity:warn', $rules($vs)), 'capacity warn');
$vs = $e->evaluate([mk('a', ['kind' => 'lab', 'room_id' => 1])]);
ok(in_array('room_kind:warn', $rules($vs)), 'lab in classroom warns');
$vs = $e->evaluate([mk('a', ['start' => '08:00', 'end' => '09:00'])]);
ok(in_array('outside_window:block', $rules($vs)), 'outside window');
$vs = $e->evaluate([mk('a', ['day' => 5])]);
ok(in_array('outside_window:block', $rules($vs)), 'friday not a study day');

$ctx2 = new TtContext(new TtRuleSet(), $rooms, [['scope_type' => 'university', 'label' => 'Friday prayer', 'day' => 6, 'start' => 12 * 60, 'end' => 13 * 60]]);
$vs = (new TtEngine($ctx2))->evaluate([mk('a', ['start' => '12:00', 'end' => '13:00'])]);
ok(in_array('blackout:block', $rules($vs)), 'blackout');
$ctx3 = new TtContext(new TtRuleSet(), $rooms, [], [1 => [['kind' => 'unavailable', 'day' => 6, 'start' => 540, 'end' => 600]]]);
ok(in_array('staff_unavailable:block', $rules((new TtEngine($ctx3))->evaluate([mk('a')]))), 'staff unavailable');

$rs = (new TtRuleSet())->apply([['code' => 'room_capacity', 'enabled' => false], ['code' => 'cohort_conflict', 'severity' => 'warn'], ['code' => 'nope', 'enabled' => false]]);
$e2 = new TtEngine(new TtContext($rs, $rooms));
$vs = $e2->evaluate([mk('a', ['room_id' => 2, 'size' => 45]), mk('b', ['course_id' => 2, 'room_id' => 3, 'staff_id' => 2, 'start' => '09:30', 'end' => '10:30'])]);
ok(!in_array('room_capacity:warn', $rules($vs)) && in_array('cohort_conflict:warn', $rules($vs)), 'rule overrides (disable/severity)');

// scheduler
$reqs = [];
for ($i = 1; $i <= 12; $i++) $reqs[] = mk("a$i", ['course_id' => $i, 'room_id' => null, 'staff_id' => (($i - 1) % 4) + 1, 'day' => 0, 'start' => 0, 'end' => 90, 'year' => 1 + ($i % 2), 'size' => 40]);
$r = (new TtScheduler($ctx))->run([], $reqs);
ok(count($r['placed']) === 12 && !$r['unplaced'], 'scheduler places all 12');
ok(!$e->blocking($e->evaluate($r['placed'])), 'scheduler result has no blocking violations');
$r2 = (new TtScheduler($ctx))->run([], $reqs);
ok(array_map(fn ($s) => $s->toArray(), $r['placed']) == array_map(fn ($s) => $s->toArray(), $r2['placed']), 'scheduler deterministic');

// scale: 10 faculties x 4 years x 20 groups x 6 sessions = 4800
$big = []; $roomsBig = []; for ($i = 1; $i <= 120; $i++) $roomsBig[$i] = new TtRoom($i, "R$i", "R$i", null, 'classroom', 60);
$n = 0; for ($f = 1; $f <= 10; $f++) for ($y = 1; $y <= 4; $y++) for ($g = 1; $g <= 20; $g++) for ($k = 0; $k < 6; $k++) { $n++;
  $big[] = new S("s$n", $f * 100 + $y * 10 + $k, null, "n$g", 'lecture', [6, 7, 1][intdiv($k, 2)], 540 + ($k % 2) * 120, 600 + ($k % 2) * 120, ($n % 120) + 1, null, 100 + $n % 90, null, null, [], null, 50, $f, null, $y, 1, "c$n"); }
$t = microtime(true); $vs = (new TtEngine(new TtContext(new TtRuleSet(), $roomsBig)))->evaluate($big); $dt = microtime(true) - $t;
printf("INFO %d sessions evaluated in %.2fs, %d violations\n", count($big), $dt, count($vs));
ok($dt < 5, 'engine scales to ~4800 sessions under 5s');
exit($fail ? 1 : 0);
