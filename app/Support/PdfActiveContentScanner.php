<?php

namespace App\Support;

/**
 * يفحص ملف PDF عن محتوى نشط (JavaScript، تشغيل برامج، ملفات مضمّنة، فورمات بتبعت بيانات...).
 * الأسماء المموّهة (/J#61vaScript) بتتفك، والـ streams المضغوطة (Flate) بتتفك وتتفحص كمان
 * (الـ ObjStm بيخبّي الكلمات دي جواه). PDF مشفّر = مينفعش يتفحص => بيتحسب مشبوه.
 */
class PdfActiveContentScanner
{
    private const MAX_SCAN_BYTES = 30 * 1024 * 1024;
    private const MAX_STREAMS = 400;
    private const MAX_INFLATED = 8 * 1024 * 1024;

    private const NAMES = ['JavaScript', 'JS', 'Launch', 'EmbeddedFile', 'EmbeddedFiles', 'RichMedia', 'SubmitForm', 'ImportData', 'XFA', 'GoToE'];

    /** @return array<int,string> أسماء المحتوى النشط اللي اتلقى (فاضي = نضيف) */
    public static function findings(string $path): array
    {
        $size = @filesize($path);
        if ($size === false || $size > self::MAX_SCAN_BYTES) {
            return $size === false ? [] : ['too_large_to_scan'];
        }
        $raw = (string) @file_get_contents($path);
        if ($raw === '' || !str_contains(substr($raw, 0, 1024), '%PDF')) {
            return [];
        }

        // بنفحص الأماكن اللي قارئ الـ PDF فعلًا بيدوّر فيها عن أكشنز: الـ dictionaries بتاعة الأوبجكتس + الـ ObjStm (اللي بيخبّي
        // الـ dictionaries مضغوطة). باقي الـ streams (صور / فونتات / محتوى الصفحة) بيانات عشوائية الشكل: فحصها كان بيطلّع
        // "/JS" أو "/GoToE" بالصدفة في الملفات الكبيرة النضيفة. والنصوص اللي بين أقواس "( … )" مش أكشنز كمان.
        $found = [];
        $outside = '';
        $cursor = 0;
        $pos = 0;
        $n = 0;
        $len = strlen($raw);
        while ($pos < $len && preg_match('/>>\s*stream\r?\n/', $raw, $m, PREG_OFFSET_CAPTURE, $pos) === 1) {
            $mStart = $m[0][1];
            $start = $mStart + strlen($m[0][0]);
            $outside .= substr($raw, $cursor, $mStart + 2 - $cursor) . "\n";
            $end = strpos($raw, 'endstream', $start);
            if ($end === false) {
                $cursor = $len;
                break;
            }
            $cursor = $end;
            $pos = $end + 9;
            $from = max(0, $mStart - 4000);
            $head = substr($raw, $from, $mStart + 2 - $from);
            $at = strrpos($head, ' obj');
            $dict = $at === false ? $head : substr($head, $at);
            $dict = preg_replace_callback('/#([0-9a-fA-F]{2})/', fn ($x) => chr(hexdec($x[1])), $dict) ?? $dict;
            if (!preg_match('/\/ObjStm(?![A-Za-z0-9])/', $dict) || $n >= self::MAX_STREAMS) {
                continue; // الـ ObjStm بس هو اللي ممكن يحتوي dictionaries
            }
            $n++;
            $chunk = rtrim(substr($raw, $start, $end - $start), "\r\n");
            $hasFilter = str_contains($dict, '/Filter');
            $body = self::inflate($chunk);
            if ($body === null && !$hasFilter) {
                $body = $chunk;
            }
            if ($body !== null) {
                $found = array_merge($found, self::scanText(self::stripStrings($body)));
            } elseif ($hasFilter && !preg_match('/\/(FlateDecode|Fl)(?![A-Za-z0-9])/', $dict)) {
                $found[] = 'unreadable_object_stream'; // فلتر مش Flate: مينفعش نفحصه فبنعتبره مشبوه
            }
        }
        $outside .= substr($raw, $cursor);
        $found = array_merge($found, self::scanText(self::stripStrings($outside)));

        return array_values(array_unique($found));
    }

    public static function isRisky(string $path): bool
    {
        return self::findings($path) !== [];
    }

    /**
     * بيشيل الـ literal strings بتاعة PDF "( … )" (أقواس متداخلة و \ متعامل معاهم). الكومنتات (% لآخر السطر) بتتخطّى زي القارئ
     * بالظبط علشان "(" جوّا كومنت متخبّيش أكشن حقيقي. string مش مقفول = بنفحص الباقي زي ما هو (أشد).
     */
    private static function stripStrings(string $t): string
    {
        if (!str_contains($t, '(')) {
            return $t;
        }
        $out = '';
        $n = strlen($t);
        $i = 0;
        $from = 0;
        $depth = 0;
        while ($i < $n) {
            if ($depth === 0) {
                $i += strcspn($t, '(%', $i);
                if ($i >= $n) {
                    break;
                }
                if ($t[$i] === '%') {
                    $i += strcspn($t, "\r\n", $i);
                    continue;
                }
                $out .= substr($t, $from, $i - $from) . ' ';
                $from = $i + 1;
                $depth = 1;
                $i++;
            } else {
                $i += strcspn($t, '()\\', $i);
                if ($i >= $n) {
                    break;
                }
                $c = $t[$i];
                if ($c === '\\') {
                    $i += 2;
                } elseif ($c === '(') {
                    $depth++;
                    $i++;
                } else {
                    $depth--;
                    $i++;
                    if ($depth === 0) {
                        $from = $i;
                    }
                }
            }
        }

        return $out . substr($t, $from);
    }

    /** @return array<int,string> */
    private static function scanText(string $text): array
    {
        // فك تمويه أسماء PDF: /J#61vaScript -> /JavaScript
        $text = preg_replace_callback('/#([0-9a-fA-F]{2})/', fn ($x) => chr(hexdec($x[1])), $text) ?? $text;
        $out = [];
        $names = implode('|', self::NAMES);
        if (preg_match_all('/\/(' . $names . ')(?![A-Za-z0-9])/', $text, $m)) {
            $out = array_merge($out, $m[1]);
        }
        if (preg_match('/\/Encrypt(?![A-Za-z0-9])/', $text)) {
            $out[] = 'Encrypted';
        }

        return $out;
    }

    private static function inflate(string $chunk): ?string
    {
        if (strlen($chunk) < 8) {
            return null;
        }
        $out = @zlib_decode(substr($chunk, 0, self::MAX_INFLATED), self::MAX_INFLATED);
        if ($out === false) {
            $out = @gzuncompress($chunk, self::MAX_INFLATED);
        }

        return $out === false ? null : $out;
    }
}
