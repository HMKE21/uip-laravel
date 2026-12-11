<?php

namespace Database\Seeders\Demo;

/**
 * بيولّد صور شخصية (PNG) ولوجوهات وهمية بـ GD (ext-gd موجود في composer.json)
 * من غير أي خط أو إنترنت: شكل شخص (راس + أكتاف + شعر/حجاب) بألوان وبشرات متنوّعة.
 *
 *   uploads/avatars/demo/m01.png ... m24.png / f01.png ... f24.png
 *   uploads/logos/demo/<key>.png
 *
 * الملفات بتتكتب في public/uploads (نفس مسار الرفع العادي في المشروع)،
 * والـ avatar_path المتخزّن في الداتابيز بيبقى مسار نسبي: uploads/avatars/demo/m01.png
 */
final class DemoAvatar
{
    private const SKINS = [[241, 205, 176], [228, 182, 146], [214, 164, 122], [190, 140, 100], [160, 112, 80]];
    private const BGS = [[52, 120, 246], [16, 163, 127], [239, 108, 0], [142, 68, 173], [231, 76, 60], [41, 128, 185], [22, 160, 133], [211, 84, 0]];
    private const HAIRS = [[30, 24, 20], [55, 38, 28], [88, 60, 40], [20, 20, 24]];
    private const HIJABS = [[236, 240, 241], [39, 60, 117], [120, 40, 90], [44, 130, 100], [60, 60, 70], [190, 120, 140]];

    /** @var array<string,array<int,string>> */
    private static array $paths = [];

    public static function dir(string $sub): string
    {
        $d = public_path('uploads/' . $sub);
        if (!is_dir($d)) {
            @mkdir($d, 0775, true);
        }

        return $d;
    }

    /** يبني مجموعة الصور مرة واحدة ويرجع المسارات النسبية. */
    public static function pool(string $gender): array
    {
        if (isset(self::$paths[$gender])) {
            return self::$paths[$gender];
        }
        $out = [];
        if (!function_exists('imagecreatetruecolor')) {
            return self::$paths[$gender] = [];   // GD مش متاح => من غير صور (avatar_path = null)
        }
        $dir = self::dir('avatars/demo');
        $prefix = $gender === 'female' ? 'f' : 'm';
        for ($i = 1; $i <= 24; $i++) {
            $name = sprintf('%s%02d.png', $prefix, $i);
            $file = $dir . '/' . $name;
            if (!is_file($file)) {
                self::drawPerson($file, $gender, $i);
            }
            $out[] = 'uploads/avatars/demo/' . $name;
        }

        return self::$paths[$gender] = $out;
    }

    public static function random(string $gender): ?string
    {
        $p = self::pool($gender);

        return $p ? $p[mt_rand(0, count($p) - 1)] : null;
    }

    private static function drawPerson(string $file, string $gender, int $i): void
    {
        $s = 256;
        $im = imagecreatetruecolor($s, $s);
        imagesavealpha($im, true);
        $bg = self::BGS[$i % count(self::BGS)];
        $skin = self::SKINS[($i * 3) % count(self::SKINS)];
        $cBg = imagecolorallocate($im, $bg[0], $bg[1], $bg[2]);
        $cBg2 = imagecolorallocate($im, max(0, $bg[0] - 30), max(0, $bg[1] - 30), max(0, $bg[2] - 30));
        $cSkin = imagecolorallocate($im, $skin[0], $skin[1], $skin[2]);
        $cSkinD = imagecolorallocate($im, max(0, $skin[0] - 25), max(0, $skin[1] - 25), max(0, $skin[2] - 25));
        imagefilledrectangle($im, 0, 0, $s, $s, $cBg);
        imagefilledellipse($im, 40, 40, 190, 190, $cBg2);

        $shirtColors = [[245, 245, 245], [44, 62, 80], [127, 140, 141], [192, 57, 43], [39, 174, 96], [243, 156, 18]];
        $sh = $shirtColors[($i * 5) % count($shirtColors)];
        $cShirt = imagecolorallocate($im, $sh[0], $sh[1], $sh[2]);

        if ($gender === 'female') {
            $hj = self::HIJABS[$i % count(self::HIJABS)];
            $cHair = imagecolorallocate($im, $hj[0], $hj[1], $hj[2]);
            $hairy = ($i % 3 === 0);
            if ($hairy) {                       // شعر طويل بدون حجاب
                $hr = self::HAIRS[$i % count(self::HAIRS)];
                $cHair = imagecolorallocate($im, $hr[0], $hr[1], $hr[2]);
                imagefilledellipse($im, 128, 112, 128, 150, $cHair);
                imagefilledrectangle($im, 64, 112, 192, 220, $cHair);
            } else {                            // حجاب
                imagefilledellipse($im, 128, 118, 140, 160, $cHair);
                imagefilledpolygon($im, [58, 256, 76, 170, 128, 150, 180, 170, 198, 256], 5, $cHair);
            }
            imagefilledellipse($im, 128, 232, 190, 130, $cShirt);
            if (!$hairy) {
                imagefilledpolygon($im, [70, 256, 90, 190, 128, 176, 166, 190, 186, 256], 5, $cHair);
            }
            imagefilledellipse($im, 128, 112, 88, 104, $cSkin);
            $cEye = imagecolorallocate($im, 40, 30, 30);
            imagefilledellipse($im, 108, 108, 9, 9, $cEye);
            imagefilledellipse($im, 148, 108, 9, 9, $cEye);
            imagearc($im, 128, 128, 34, 22, 20, 160, $cSkinD);
            if ($hairy) {
                imagefilledarc($im, 128, 88, 96, 66, 180, 360, $cHair, IMG_ARC_PIE);
            } else {
                imagefilledarc($im, 128, 84, 98, 56, 180, 360, $cHair, IMG_ARC_PIE);
            }
        } else {
            $hr = self::HAIRS[$i % count(self::HAIRS)];
            $cHair = imagecolorallocate($im, $hr[0], $hr[1], $hr[2]);
            imagefilledellipse($im, 128, 236, 200, 140, $cShirt);
            imagefilledrectangle($im, 112, 150, 144, 190, $cSkinD);
            imagefilledellipse($im, 128, 110, 92, 112, $cSkin);
            imagefilledarc($im, 128, 92, 100, 78, 180, 360, $cHair, IMG_ARC_PIE);
            $cEye = imagecolorallocate($im, 40, 30, 30);
            imagefilledellipse($im, 110, 110, 9, 9, $cEye);
            imagefilledellipse($im, 146, 110, 9, 9, $cEye);
            imagearc($im, 128, 132, 34, 20, 20, 160, $cSkinD);
            if ($i % 4 === 0) {                  // دقن خفيفة
                imagefilledarc($im, 128, 138, 70, 60, 0, 180, $cHair, IMG_ARC_PIE);
                imagefilledellipse($im, 128, 128, 30, 14, $cSkin);
            }
        }
        imagepng($im, $file, 6);
        imagedestroy($im);
    }

    /**
     * لوجو بسيط (دايرة ملونة + شكل هندسي أبيض) — بيرجع المسار النسبي.
     * $shape: shield | cross | tooth | gear | chip | book
     */
    public static function logo(string $key, string $shape, array $rgb): ?string
    {
        if (!function_exists('imagecreatetruecolor')) {
            return null;
        }
        $file = self::dir('logos/demo') . '/' . $key . '.png';
        if (!is_file($file)) {
            $s = 256;
            $im = imagecreatetruecolor($s, $s);
            imagesavealpha($im, true);
            imagealphablending($im, false);
            imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
            imagealphablending($im, true);
            $c = imagecolorallocate($im, $rgb[0], $rgb[1], $rgb[2]);
            $c2 = imagecolorallocate($im, max(0, $rgb[0] - 35), max(0, $rgb[1] - 35), max(0, $rgb[2] - 35));
            $w = imagecolorallocate($im, 255, 255, 255);
            imagefilledellipse($im, 128, 128, 248, 248, $c2);
            imagefilledellipse($im, 128, 128, 224, 224, $c);
            switch ($shape) {
                case 'cross':
                    imagefilledrectangle($im, 108, 52, 148, 204, $w);
                    imagefilledrectangle($im, 52, 108, 204, 148, $w);
                    break;
                case 'tooth':
                    imagefilledellipse($im, 100, 100, 70, 70, $w);
                    imagefilledellipse($im, 156, 100, 70, 70, $w);
                    imagefilledpolygon($im, [70, 110, 186, 110, 164, 205, 140, 205, 128, 150, 116, 205, 92, 205], 7, $w);
                    break;
                case 'gear':
                    imagefilledellipse($im, 128, 128, 120, 120, $w);
                    for ($a = 0; $a < 360; $a += 45) {
                        $x = 128 + cos(deg2rad($a)) * 74;
                        $y = 128 + sin(deg2rad($a)) * 74;
                        imagefilledellipse($im, (int) $x, (int) $y, 32, 32, $w);
                    }
                    imagefilledellipse($im, 128, 128, 52, 52, $c);
                    break;
                case 'chip':
                    imagefilledrectangle($im, 82, 82, 174, 174, $w);
                    imagefilledrectangle($im, 106, 106, 150, 150, $c);
                    foreach ([96, 122, 148] as $o) {
                        imagefilledrectangle($im, $o, 58, $o + 12, 80, $w);
                        imagefilledrectangle($im, $o, 176, $o + 12, 198, $w);
                        imagefilledrectangle($im, 58, $o, 80, $o + 12, $w);
                        imagefilledrectangle($im, 176, $o, 198, $o + 12, $w);
                    }
                    break;
                case 'book':
                    imagefilledpolygon($im, [58, 84, 124, 96, 124, 188, 58, 176], 4, $w);
                    imagefilledpolygon($im, [198, 84, 132, 96, 132, 188, 198, 176], 4, $w);
                    break;
                case 'shield':
                default:
                    imagefilledpolygon($im, [128, 50, 196, 78, 190, 150, 128, 206, 66, 150, 60, 78], 6, $w);
                    imagefilledpolygon($im, [128, 76, 170, 94, 166, 142, 128, 176, 90, 142, 86, 94], 6, $c);
                    break;
            }
            imagepng($im, $file, 6);
            imagedestroy($im);
        }

        return 'uploads/logos/demo/' . $key . '.png';
    }

    // ───────────────────────────── ختم / سيل / توقيع (للمستندات الصادرة) ─────────────────────────────

    /** يحوّل صورة GD لـ PNG شفاف ويكتبها لو مش موجودة. @return resource|\GdImage */
    private static function canvas(int $w, int $h)
    {
        $im = imagecreatetruecolor($w, $h);
        imagesavealpha($im, true);
        imagealphablending($im, false);
        imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
        imagealphablending($im, true);

        return $im;
    }

    /** حلقة سميكة (دايرة فاضية) بدون خطوط مسننة. */
    private static function ring($im, int $cx, int $cy, int $outer, int $inner, int $color): void
    {
        imagefilledellipse($im, $cx, $cy, $outer * 2, $outer * 2, $color);
        imagealphablending($im, false);
        imagefilledellipse($im, $cx, $cy, $inner * 2, $inner * 2, imagecolorallocatealpha($im, 0, 0, 0, 127));
        imagealphablending($im, true);
    }

    /** نجمة خماسية أو أكتر. */
    private static function star($im, int $cx, int $cy, float $r1, float $r2, int $points, int $color, float $rot = -90.0): void
    {
        $pts = [];
        for ($i = 0; $i < $points * 2; $i++) {
            $r = $i % 2 === 0 ? $r1 : $r2;
            $a = deg2rad($rot + $i * 180 / $points);
            $pts[] = (int) round($cx + cos($a) * $r);
            $pts[] = (int) round($cy + sin($a) * $r);
        }
        imagefilledpolygon($im, $pts, $points * 2, $color);
    }

    /**
     * ختم حبر دائري (حلقتين + نجمة + نقط حوالين الدايرة + شريط في النص) — شفاف الخلفية.
     * بيرجع المسار النسبي: uploads/branding/demo/stamp_<key>.png
     */
    public static function stamp(string $key, array $rgb): ?string
    {
        if (!function_exists('imagecreatetruecolor')) {
            return null;
        }
        $rel = 'uploads/branding/demo/stamp_' . $key . '.png';
        $file = self::dir('branding/demo') . '/stamp_' . $key . '.png';
        if (!is_file($file)) {
            $s = 360;
            $im = self::canvas($s, $s);
            $c = imagecolorallocatealpha($im, $rgb[0], $rgb[1], $rgb[2], 22);
            $c2 = imagecolorallocatealpha($im, $rgb[0], $rgb[1], $rgb[2], 40);
            self::ring($im, 180, 180, 170, 160, $c);
            self::ring($im, 180, 180, 150, 146, $c2);
            self::ring($im, 180, 180, 96, 90, $c);
            for ($a = 0; $a < 360; $a += 12) {          // نقط الدايرة بين الحلقتين
                $x = 180 + cos(deg2rad($a)) * 122;
                $y = 180 + sin(deg2rad($a)) * 122;
                imagefilledellipse($im, (int) $x, (int) $y, 9, 9, $c);
            }
            self::star($im, 180, 150, 44, 18, 5, $c);
            imagefilledrectangle($im, 108, 196, 252, 206, $c);       // شريطين تحت النجمة (مكان السطور)
            imagefilledrectangle($im, 128, 218, 232, 224, $c2);
            imagefilledrectangle($im, 142, 234, 218, 239, $c2);
            imagepng($im, $file, 6);
            imagedestroy($im);
        }

        return $rel;
    }

    /**
     * سيل رسمي (دايرة بحافة مسننة + حلقات + نجمة كبيرة) بلون مميز — uploads/branding/demo/seal_<key>.png
     */
    public static function seal(string $key, array $rgb): ?string
    {
        if (!function_exists('imagecreatetruecolor')) {
            return null;
        }
        $rel = 'uploads/branding/demo/seal_' . $key . '.png';
        $file = self::dir('branding/demo') . '/seal_' . $key . '.png';
        if (!is_file($file)) {
            $s = 360;
            $im = self::canvas($s, $s);
            $c = imagecolorallocate($im, $rgb[0], $rgb[1], $rgb[2]);
            $dark = imagecolorallocate($im, max(0, $rgb[0] - 45), max(0, $rgb[1] - 45), max(0, $rgb[2] - 45));
            $light = imagecolorallocate($im, min(255, $rgb[0] + 70), min(255, $rgb[1] + 70), min(255, $rgb[2] + 70));
            self::star($im, 180, 180, 172, 158, 36, $dark, 0.0);      // حافة مسننة
            imagefilledellipse($im, 180, 180, 310, 310, $c);
            self::ring($im, 180, 180, 148, 140, $light);
            self::ring($im, 180, 180, 112, 106, $light);
            self::star($im, 180, 180, 88, 36, 8, $light);
            imagefilledellipse($im, 180, 180, 40, 40, $c);
            imagefilledellipse($im, 180, 180, 22, 22, $light);
            imagepng($im, $file, 6);
            imagedestroy($im);
        }

        return $rel;
    }

    /**
     * توقيع بخط اليد (منحنى متعرّج بلفّات + خط تحت) بحبر أزرق غامق — شفاف الخلفية.
     * الشكل بيتحدد من $key (نفس المفتاح => نفس التوقيع) من غير ما نلمس mt_rand بتاع الـ seeders.
     * بيرجع: uploads/branding/demo/sign_<key>.png
     */
    public static function signature(string $key, array $rgb = [22, 38, 120]): ?string
    {
        if (!function_exists('imagecreatetruecolor')) {
            return null;
        }
        $rel = 'uploads/branding/demo/sign_' . $key . '.png';
        $file = self::dir('branding/demo') . '/sign_' . $key . '.png';
        if (!is_file($file)) {
            $state = crc32('sign|' . $key) ?: 12345;
            $rnd = static function (float $a, float $b) use (&$state): float {
                $state = ($state * 1103515245 + 12345) & 0x7fffffff;

                return $a + ($b - $a) * ($state / 0x7fffffff);
            };
            $w = 420;
            $h = 200;
            $im = self::canvas($w, $h);
            $ink = imagecolorallocatealpha($im, $rgb[0], $rgb[1], $rgb[2], 8);

            $loops = $rnd(5, 9);              // عدد اللفّات
            $loopW = $rnd(10, 22);            // عرض اللفّة
            $amp = $rnd(26, 52);              // ارتفاع الموجة
            $ph = $rnd(0, 6.28);
            $baseY = $rnd(100, 118);
            $pts = [];
            $n = 260;
            for ($i = 0; $i <= $n; $i++) {
                $t = $i / $n;
                $x = 30 + 330 * $t + $loopW * sin(6.2832 * $loops * $t + $ph);
                $env = sin(3.1416 * min(1, $t * 1.15)) * (1.0 - 0.45 * $t) + 0.18;    // بداية كبيرة وبعدين بتهدى
                $y = $baseY - $amp * $env * cos(6.2832 * $loops * $t + $ph) * 0.9 - 28 * $t;
                $pts[] = [$x, $y];
            }
            // الخط الرئيسي بسُمك متغيّر (أتخن في النص)
            foreach ($pts as $i => [$x, $y]) {
                $th = 2.2 + 1.6 * sin(3.1416 * $i / $n);
                imagefilledellipse($im, (int) round($x), (int) round($y), (int) round($th * 2), (int) round($th * 2), $ink);
            }
            // خط تحت التوقيع (underline بحركة سريعة)
            $y0 = $rnd(150, 170);
            $x0 = $rnd(40, 80);
            $x1 = $rnd(310, 380);
            for ($i = 0; $i <= 120; $i++) {
                $t = $i / 120;
                $x = $x0 + ($x1 - $x0) * $t;
                $y = $y0 - 22 * $t * $t + 5 * sin(6.2832 * 1.5 * $t);
                $th = 1.2 + 1.8 * (1 - $t);
                imagefilledellipse($im, (int) round($x), (int) round($y), (int) round($th * 2), (int) round($th * 2), $ink);
            }
            imagepng($im, $file, 6);
            imagedestroy($im);
        }

        return $rel;
    }

    /**
     * صورة الكارت 4×6 (400×600 JPEG، نسبة 2:3) متولّدة من الصورة الشخصية — زي اللي ProfilePhotoService بيعمله وقت الرفع.
     * $avatarRel مسار نسبي زي uploads/avatars/demo/m07.png => uploads/avatars/demo/idp_m07.jpg
     */
    public static function idPhoto(string $avatarRel): ?string
    {
        static $cache = [];
        if (isset($cache[$avatarRel])) {
            return $cache[$avatarRel];
        }
        if (!function_exists('imagecreatefrompng')) {
            return $cache[$avatarRel] = null;
        }
        $src = public_path($avatarRel);
        if (!is_file($src)) {
            return $cache[$avatarRel] = null;
        }
        $name = 'idp_' . pathinfo($avatarRel, PATHINFO_FILENAME) . '.jpg';
        $rel = 'uploads/avatars/demo/' . $name;
        $dst = self::dir('avatars/demo') . '/' . $name;
        if (!is_file($dst)) {
            $im = @imagecreatefrompng($src);
            if (!$im) {
                return $cache[$avatarRel] = null;
            }
            $w = imagesx($im);
            $h = imagesy($im);
            $cw = (int) round($h * 2 / 3);
            $cx = (int) (($w - $cw) / 2);
            $out = imagecreatetruecolor(400, 600);
            imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
            imagecopyresampled($out, $im, 0, 0, $cx, 0, 400, 600, $cw, $h);
            imagejpeg($out, $dst, 88);
            imagedestroy($im);
            imagedestroy($out);
        }

        return $cache[$avatarRel] = $rel;
    }
}
