<?php

namespace App\Support;

/**
 * مولّد QR بسيط بدون مكتبات خارجية (PHP + GD بس): Byte mode، تصحيح أخطاء M، إصدارات 1–10 (لحد 213 بايت).
 * بيُستخدم لرمز التحقق على المستندات الرسمية، لأن mpdf/qrcode مش متسطّبة على السيرفر.
 *
 *   QrPng::png('https://...', 8, 2)  → بيانات PNG (string) أو null لو GD مش متاح / النص طويل
 *   QrPng::matrix('https://...')     → مصفوفة [صف][عمود] من 0/1
 */
final class QrPng
{
    /** @var array<int, array{0:int,1:array<int, array{0:int,1:int}>}> إصدار => [عدد بايتات التصحيح للبلوك، [[عدد البلوكات، بايتات البيانات للبلوك], ...]] (مستوى M) */
    private const VER = [
        1 => [10, [[1, 16]]],
        2 => [16, [[1, 28]]],
        3 => [26, [[1, 44]]],
        4 => [18, [[2, 32]]],
        5 => [24, [[2, 43]]],
        6 => [16, [[4, 27]]],
        7 => [18, [[4, 31]]],
        8 => [22, [[2, 38], [2, 39]]],
        9 => [22, [[3, 36], [2, 37]]],
        10 => [26, [[4, 43], [1, 44]]],
    ];

    private const ALIGN = [
        1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30],
        6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50],
    ];

    /** @var array<int,int>|null */
    private static ?array $exp = null;
    /** @var array<int,int>|null */
    private static ?array $log = null;

    private static function init(): void
    {
        if (self::$exp !== null) {
            return;
        }
        $exp = array_fill(0, 512, 0);
        $log = array_fill(0, 256, 0);
        $x = 1;
        for ($i = 0; $i < 255; $i++) {
            $exp[$i] = $x;
            $log[$x] = $i;
            $x <<= 1;
            if ($x & 0x100) {
                $x ^= 0x11d;
            }
        }
        for ($i = 255; $i < 512; $i++) {
            $exp[$i] = $exp[$i - 255];
        }
        self::$exp = $exp;
        self::$log = $log;
    }

    private static function gmul(int $a, int $b): int
    {
        if ($a === 0 || $b === 0) {
            return 0;
        }
        return self::$exp[self::$log[$a] + self::$log[$b]];
    }

    /** @return array<int,int> */
    private static function rsGen(int $n): array
    {
        $g = [1];
        for ($i = 0; $i < $n; $i++) {
            $ng = array_fill(0, count($g) + 1, 0);
            foreach ($g as $j => $c) {
                $ng[$j] ^= $c;
                $ng[$j + 1] ^= self::gmul($c, self::$exp[$i]);
            }
            $g = $ng;
        }
        return $g;
    }

    /**
     * @param array<int,int> $data
     * @return array<int,int>
     */
    private static function rsEc(array $data, int $n): array
    {
        $g = self::rsGen($n);
        $res = array_fill(0, $n, 0);
        foreach ($data as $b) {
            $f = $b ^ $res[0];
            array_shift($res);
            $res[] = 0;
            if ($f) {
                for ($i = 0; $i < $n; $i++) {
                    $res[$i] ^= self::gmul($g[$i + 1], $f);
                }
            }
        }
        return $res;
    }

    private static function capacity(int $v): int
    {
        $t = 0;
        foreach (self::VER[$v][1] as [$c, $d]) {
            $t += $c * $d;
        }
        return $t;
    }

    private static function maskHit(int $m, int $r, int $c): bool
    {
        return match ($m) {
            0 => ($r + $c) % 2 === 0,
            1 => $r % 2 === 0,
            2 => $c % 3 === 0,
            3 => ($r + $c) % 3 === 0,
            4 => (intdiv($r, 2) + intdiv($c, 3)) % 2 === 0,
            5 => (($r * $c) % 2) + (($r * $c) % 3) === 0,
            6 => ((($r * $c) % 2) + (($r * $c) % 3)) % 2 === 0,
            default => ((($r + $c) % 2) + (($r * $c) % 3)) % 2 === 0,
        };
    }

    private static function fmtBits(int $mask): int
    {
        $d = $mask;            // مستوى M = 00
        $r = $d << 10;
        for ($i = 14; $i > 9; $i--) {
            if (($r >> $i) & 1) {
                $r ^= 0x537 << ($i - 10);
            }
        }
        return (($d << 10) | $r) ^ 0x5412;
    }

    private static function verBits(int $ver): int
    {
        $r = $ver << 12;
        for ($i = 17; $i > 11; $i--) {
            if (($r >> $i) & 1) {
                $r ^= 0x1F25 << ($i - 12);
            }
        }
        return ($ver << 12) | $r;
    }

    /** @param array<int,array<int,int>> $G */
    private static function penalty(array $G, int $n): int
    {
        $p = 0;
        $cols = [];
        for ($c = 0; $c < $n; $c++) {
            $col = [];
            for ($r = 0; $r < $n; $r++) {
                $col[] = $G[$r][$c];
            }
            $cols[] = $col;
        }
        foreach ([$G, $cols] as $g) {
            foreach ($g as $row) {
                $run = 1;
                for ($i = 1; $i < $n; $i++) {
                    if ($row[$i] === $row[$i - 1]) {
                        $run++;
                    } else {
                        if ($run >= 5) {
                            $p += $run - 2;
                        }
                        $run = 1;
                    }
                }
                if ($run >= 5) {
                    $p += $run - 2;
                }
                $s = implode('', $row);
                $p += 40 * (substr_count($s, '10111010000') + substr_count($s, '00001011101'));
            }
        }
        for ($r = 0; $r < $n - 1; $r++) {
            for ($c = 0; $c < $n - 1; $c++) {
                if ($G[$r][$c] === $G[$r][$c + 1] && $G[$r][$c] === $G[$r + 1][$c] && $G[$r][$c] === $G[$r + 1][$c + 1]) {
                    $p += 3;
                }
            }
        }
        $dark = 0;
        foreach ($G as $row) {
            $dark += array_sum($row);
        }
        $p += 10 * intdiv(abs(intdiv($dark * 100, $n * $n) - 50), 5);
        return $p;
    }

    /**
     * @return array<int,array<int,int>>|null null لو النص أطول من سعة الإصدار 10
     */
    public static function matrix(string $text): ?array
    {
        self::init();
        $data = array_values(unpack('C*', $text) ?: []);
        $v = null;
        for ($ver = 1; $ver <= 10; $ver++) {
            $cc = $ver < 10 ? 8 : 16;
            if (4 + $cc + 8 * count($data) <= self::capacity($ver) * 8) {
                $v = $ver;
                break;
            }
        }
        if ($v === null || $data === []) {
            return null;
        }
        $cc = $v < 10 ? 8 : 16;

        // ---- البيانات + الحشو
        $bits = [];
        $put = function (int $val, int $n) use (&$bits): void {
            for ($i = $n - 1; $i >= 0; $i--) {
                $bits[] = ($val >> $i) & 1;
            }
        };
        $put(4, 4);
        $put(count($data), $cc);
        foreach ($data as $b) {
            $put($b, 8);
        }
        $total = self::capacity($v) * 8;
        $put(0, min(4, $total - count($bits)));
        while (count($bits) % 8) {
            $bits[] = 0;
        }
        $cw = [];
        for ($i = 0; $i < count($bits); $i += 8) {
            $byte = 0;
            for ($k = 0; $k < 8; $k++) {
                $byte = ($byte << 1) | $bits[$i + $k];
            }
            $cw[] = $byte;
        }
        $pad = [0xEC, 0x11];
        $pi = 0;
        while (count($cw) < self::capacity($v)) {
            $cw[] = $pad[$pi % 2];
            $pi++;
        }

        // ---- بلوكات + تصحيح أخطاء + تداخل
        [$ecn, $groups] = self::VER[$v];
        $blocks = [];
        $pos = 0;
        foreach ($groups as [$cnt, $dsz]) {
            for ($k = 0; $k < $cnt; $k++) {
                $blocks[] = array_slice($cw, $pos, $dsz);
                $pos += $dsz;
            }
        }
        $ecs = [];
        $maxLen = 0;
        foreach ($blocks as $b) {
            $ecs[] = self::rsEc($b, $ecn);
            $maxLen = max($maxLen, count($b));
        }
        $out = [];
        for ($i = 0; $i < $maxLen; $i++) {
            foreach ($blocks as $b) {
                if ($i < count($b)) {
                    $out[] = $b[$i];
                }
            }
        }
        for ($i = 0; $i < $ecn; $i++) {
            foreach ($ecs as $e) {
                $out[] = $e[$i];
            }
        }

        // ---- المصفوفة + الأنماط الثابتة
        $n = 17 + 4 * $v;
        $M = array_fill(0, $n, array_fill(0, $n, 0));
        $F = array_fill(0, $n, array_fill(0, $n, false));
        $setf = function (int $r, int $c, int $val) use (&$M, &$F): void {
            $M[$r][$c] = $val;
            $F[$r][$c] = true;
        };
        $finder = function (int $r0, int $c0) use ($n, $setf): void {
            for ($dr = -1; $dr < 8; $dr++) {
                for ($dc = -1; $dc < 8; $dc++) {
                    $r = $r0 + $dr;
                    $c = $c0 + $dc;
                    if ($r >= 0 && $r < $n && $c >= 0 && $c < $n) {
                        $on = $dr >= 0 && $dr <= 6 && $dc >= 0 && $dc <= 6
                            && ($dr === 0 || $dr === 6 || $dc === 0 || $dc === 6 || ($dr >= 2 && $dr <= 4 && $dc >= 2 && $dc <= 4));
                        $setf($r, $c, $on ? 1 : 0);
                    }
                }
            }
        };
        $finder(0, 0);
        $finder(0, $n - 7);
        $finder($n - 7, 0);
        for ($i = 8; $i < $n - 8; $i++) {
            $setf(6, $i, $i % 2 === 0 ? 1 : 0);
            $setf($i, 6, $i % 2 === 0 ? 1 : 0);
        }
        $ap = self::ALIGN[$v];
        foreach ($ap as $r) {
            foreach ($ap as $c) {
                if (($r <= 8 && $c <= 8) || ($r <= 8 && $c >= $n - 9) || ($r >= $n - 9 && $c <= 8)) {
                    continue;
                }
                for ($dr = -2; $dr <= 2; $dr++) {
                    for ($dc = -2; $dc <= 2; $dc++) {
                        $setf($r + $dr, $c + $dc, max(abs($dr), abs($dc)) !== 1 ? 1 : 0);
                    }
                }
            }
        }
        $setf($n - 8, 8, 1);
        for ($i = 0; $i < 9; $i++) {
            if (!$F[8][$i]) {
                $setf(8, $i, 0);
            }
            if (!$F[$i][8]) {
                $setf($i, 8, 0);
            }
        }
        for ($i = 0; $i < 8; $i++) {
            if (!$F[8][$n - 1 - $i]) {
                $setf(8, $n - 1 - $i, 0);
            }
            if (!$F[$n - 1 - $i][8]) {
                $setf($n - 1 - $i, 8, 0);
            }
        }
        if ($v >= 7) {
            for ($i = 0; $i < 6; $i++) {
                for ($j = 0; $j < 3; $j++) {
                    $setf($i, $n - 11 + $j, 0);
                    $setf($n - 11 + $j, $i, 0);
                }
            }
        }

        // ---- وضع البيانات (زجزاج من اليمين لليسار)
        $bitsd = [];
        foreach ($out as $b) {
            for ($i = 7; $i >= 0; $i--) {
                $bitsd[] = ($b >> $i) & 1;
            }
        }
        $idx = 0;
        $c = $n - 1;
        $up = true;
        while ($c > 0) {
            if ($c === 6) {
                $c--;
            }
            for ($k = 0; $k < $n; $k++) {
                $r = $up ? $n - 1 - $k : $k;
                foreach ([$c, $c - 1] as $cc2) {
                    if (!$F[$r][$cc2]) {
                        $M[$r][$cc2] = $idx < count($bitsd) ? $bitsd[$idx] : 0;
                        $idx++;
                    }
                }
            }
            $up = !$up;
            $c -= 2;
        }

        // ---- اختيار أفضل قناع
        $best = null;
        $bestP = PHP_INT_MAX;
        for ($m = 0; $m < 8; $m++) {
            $G = $M;
            for ($r = 0; $r < $n; $r++) {
                for ($cc3 = 0; $cc3 < $n; $cc3++) {
                    if (!$F[$r][$cc3] && self::maskHit($m, $r, $cc3)) {
                        $G[$r][$cc3] ^= 1;
                    }
                }
            }
            $fb = self::fmtBits($m);
            for ($i = 0; $i < 15; $i++) {
                $bit = ($fb >> $i) & 1;
                if ($i < 6) {
                    $G[$i][8] = $bit;
                } elseif ($i === 6) {
                    $G[7][8] = $bit;
                } elseif ($i === 7) {
                    $G[8][8] = $bit;
                } elseif ($i === 8) {
                    $G[8][7] = $bit;
                } else {
                    $G[8][14 - $i] = $bit;
                }
                if ($i < 8) {
                    $G[8][$n - 1 - $i] = $bit;
                } else {
                    $G[$n - 15 + $i][8] = $bit;
                }
            }
            if ($v >= 7) {
                $vb = self::verBits($v);
                for ($i = 0; $i < 18; $i++) {
                    $bit = ($vb >> $i) & 1;
                    $G[intdiv($i, 3)][$n - 11 + $i % 3] = $bit;
                    $G[$n - 11 + $i % 3][intdiv($i, 3)] = $bit;
                }
            }
            $p = self::penalty($G, $n);
            if ($p < $bestP) {
                $bestP = $p;
                $best = $G;
            }
        }
        return $best;
    }

    /** صورة PNG للـ QR (أسود على أبيض) — $scale بكسل للمربع، $quiet عدد مربعات الهامش الأبيض. */
    public static function png(string $text, int $scale = 8, int $quiet = 2): ?string
    {
        if (!function_exists('imagecreate')) {
            return null;
        }
        $G = self::matrix($text);
        if ($G === null) {
            return null;
        }
        $n = count($G);
        $size = ($n + 2 * $quiet) * $scale;
        $im = imagecreate($size, $size);
        imagecolorallocate($im, 255, 255, 255);
        $ink = imagecolorallocate($im, 10, 16, 40);
        for ($r = 0; $r < $n; $r++) {
            for ($c = 0; $c < $n; $c++) {
                if ($G[$r][$c]) {
                    $x = ($c + $quiet) * $scale;
                    $y = ($r + $quiet) * $scale;
                    imagefilledrectangle($im, $x, $y, $x + $scale - 1, $y + $scale - 1, $ink);
                }
            }
        }
        ob_start();
        imagepng($im);
        $png = (string) ob_get_clean();
        return $png !== '' ? $png : null;
    }
}
