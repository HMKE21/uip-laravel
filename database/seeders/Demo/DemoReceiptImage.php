<?php

namespace Database\Seeders\Demo;

use App\Services\FileUploadService;

/**
 * بيولّد صور إيصالات دفع وهمية (PNG) بـ GD من غير أي خط خارجي — نصوص لاتينية وأرقام بس
 * (تحويل بنكي / إنستاباي / محفظة / بطاقة) بنفس شكل لقطات شاشة التحويل.
 *
 * الصور بتتخزّن في نفس مكان إثباتات الدفع الحقيقية (التخزين الخاص — فئة fee_proofs)
 * عشان صفحة المصاريف (للطالب والإدارة) تعرضها بنفس الصلاحيات:
 *     uploads/fee-proofs/demo/<اسم الملف>.png
 *
 * لو ext-gd مش متاح: بيرجّع null (الدفعة بتتسجّل من غير صورة).
 */
final class DemoReceiptImage
{
    private const THEMES = [
        'bank_transfer' => ['BANK TRANSFER RECEIPT', [153, 27, 27]],
        'instapay'      => ['INSTAPAY TRANSFER', [91, 33, 182]],
        'wallet'        => ['MOBILE WALLET TRANSFER', [220, 38, 38]],
        'card'          => ['CARD PAYMENT SLIP', [3, 105, 161]],
        'other'         => ['PAYMENT RECEIPT', [55, 65, 81]],
    ];

    private static ?string $dir = null;

    /**
     * @param array{method:string,amount:float|int|string,reference:string,date:string,student:string,to:string} $d
     * @return array{path:string,name:string,mime:string,size:int}|null
     */
    public static function make(array $d, int $n): ?array
    {
        if (!function_exists('imagecreatetruecolor')) {
            return null;
        }
        self::$dir ??= self::prepareDir();
        if (self::$dir === null) {
            return null;
        }

        [$title, $rgb] = self::THEMES[$d['method']] ?? self::THEMES['other'];
        $w = 420;
        $h = 560;
        $im = imagecreatetruecolor($w, $h);
        $white = imagecolorallocate($im, 255, 255, 255);
        $ink = imagecolorallocate($im, 31, 41, 55);
        $grey = imagecolorallocate($im, 107, 114, 128);
        $line = imagecolorallocate($im, 229, 231, 235);
        $brand = imagecolorallocate($im, $rgb[0], $rgb[1], $rgb[2]);
        $ok = imagecolorallocate($im, 22, 163, 74);

        imagefilledrectangle($im, 0, 0, $w, $h, imagecolorallocate($im, 243, 244, 246));
        imagefilledrectangle($im, 14, 14, $w - 15, $h - 15, $white);
        imagefilledrectangle($im, 14, 14, $w - 15, 74, $brand);
        imagestring($im, 5, 30, 36, $title, $white);

        // علامة نجاح
        imagefilledellipse($im, (int) ($w / 2), 130, 56, 56, $ok);
        imagesetthickness($im, 4);
        imageline($im, (int) ($w / 2) - 12, 130, (int) ($w / 2) - 3, 140, $white);
        imageline($im, (int) ($w / 2) - 3, 140, (int) ($w / 2) + 14, 120, $white);
        imagesetthickness($im, 1);
        $ts = 'TRANSACTION SUCCESSFUL';
        imagestring($im, 4, (int) (($w - strlen($ts) * 9) / 2), 172, $ts, $ok);

        $amount = number_format((float) $d['amount'], 2, '.', ',') . ' EGP';
        imagestring($im, 5, (int) (($w - strlen($amount) * 9) / 2), 204, $amount, $ink);
        imageline($im, 30, 238, $w - 30, 238, $line);

        $rows = [
            ['REFERENCE NO.', (string) $d['reference']],
            ['DATE / TIME', (string) $d['date']],
            ['FROM (STUDENT ID)', (string) $d['student']],
            ['TO', (string) $d['to']],
            ['FEE TYPE', 'UNIVERSITY FEES'],
            ['STATUS', 'COMPLETED'],
        ];
        $y = 256;
        foreach ($rows as [$k, $v]) {
            imagestring($im, 2, 30, $y, $k, $grey);
            imagestring($im, 4, 30, $y + 14, substr($v, 0, 40), $ink);
            $y += 46;
        }
        imageline($im, 30, $y + 2, $w - 30, $y + 2, $line);
        imagestring($im, 2, 30, $y + 14, 'DEMO DATA - NOT A REAL TRANSACTION', $grey);

        $name = sprintf('demo-%05d-%s.png', $n, substr(md5($d['reference'] . $n), 0, 8));
        $file = self::$dir . '/' . $name;
        imagepng($im, $file, 7);
        imagedestroy($im);

        return [
            'path' => 'uploads/fee-proofs/demo/' . $name,
            'name' => 'receipt-' . $d['reference'] . '.png',
            'mime' => 'image/png',
            'size' => (int) @filesize($file),
        ];
    }

    private static function prepareDir(): ?string
    {
        $dir = FileUploadService::diskDir('uploads/fee-proofs/demo');
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return null;
        }

        return $dir;
    }
}
