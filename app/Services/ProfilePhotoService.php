<?php

namespace App\Services;

use App\Support\UploadMirror;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * الصورة الشخصية المحمية.
 *  - الأصل (الحجم الكامل) بيتخزّن خاص تحت storage/app/private (فئة avatar_originals) — مفيش رابط مباشر ليه.
 *  - اللي في users.avatar_path (والظاهر في كل حتة) نسخة مصغّرة public (حد أقصى THUMB px) — مش بتنفع للتنزيل بجودة.
 *  - الصورة الكبيرة بتتسلّم عبر ProfilePhotoApiController بعد فحص الصلاحية + علامة مائية باسم/رقم المشاهد داخل البكسلات.
 *  - الصورة الشخصية لازم تكون 4×6 (طولية بنسبة 2:3) — assertIdPhoto() بتتنادى من كل أماكن الرفع. وبنولّد منها نسخة 400×600
 *    (id_photo_path) هي اللي بتظهر على كارت الهوية وفي صفحة التحقق.
 */
class ProfilePhotoService
{
    public const THUMB = 256;
    /** صورة الكارت 4×6 = نسبة عرض/ارتفاع 2:3. المسموح ±4% عشان تقريب البكسل في الاقتصاص. */
    public const ID_W = 400;
    public const ID_H = 600;
    public const RATIO_MIN = 0.640;
    public const RATIO_MAX = 0.693;
    public const MIN_W = 300;
    public const MIN_H = 450;
    private const MAX_KB = 5120;
    private const EXT = ['jpg', 'jpeg', 'png', 'webp'];

    public function __construct(private FileUploadService $uploads)
    {
    }

    /**
     * شرط الصورة الشخصية: طولية 4×6 (نسبة 2:3) وبحد أدنى للوضوح. بترمي RuntimeException برسالة تتعرض للمستخدم.
     * @param \Illuminate\Http\UploadedFile|string|null $file
     */
    public static function assertIdPhoto($file): void
    {
        $path = is_object($file) && method_exists($file, 'getRealPath') ? $file->getRealPath() : (is_string($file) ? $file : null);
        $info = $path ? @getimagesize($path) : false;
        if (!$info || empty($info[0]) || empty($info[1])) {
            throw new \App\Exceptions\InvalidIdPhotoException('تعذّر قراءة الصورة. Could not read the image.');
        }
        $w = (int) $info[0];
        $h = (int) $info[1];
        $ratio = $w / $h;
        if ($ratio < self::RATIO_MIN || $ratio > self::RATIO_MAX) {
            throw new \App\Exceptions\InvalidIdPhotoException(sprintf(
                'الصورة الشخصية لازم تكون 4×6 (طولية بنسبة 2:3) — صورتك %d×%d. اقتصّها بالمقاس ده قبل الرفع. / The profile photo must be portrait 4×6 (2:3 ratio); yours is %d×%d px.',
                $w,
                $h,
                $w,
                $h
            ));
        }
        if ($w < self::MIN_W || $h < self::MIN_H) {
            throw new \App\Exceptions\InvalidIdPhotoException(sprintf(
                'الصورة صغيرة (%d×%d) — الحد الأدنى %d×%d بكسل عشان تطلع واضحة على الكارت. / Photo too small; minimum %d×%d px.',
                $w,
                $h,
                self::MIN_W,
                self::MIN_H,
                self::MIN_W,
                self::MIN_H
            ));
        }
    }

    private static ?bool $idCols = null;

    private static function hasIdCols(): bool
    {
        return self::$idCols ??= (Schema::hasTable('user_profile_photos')
            && Schema::hasColumn('user_profile_photos', 'id_photo_path')
            && Schema::hasColumn('user_profile_photos', 'id_photo_src'));
    }

    /**
     * مسار صورة الكارت 4×6 (public) لمستخدم: النسخة 400×600 لو لسه مطابقة للصورة الحالية، وإلا users.avatar_path.
     * (الصور اللي اترفعت من الشاشات القديمة بتفضل full-size في avatar_path فبتتعرض زي ما هي.)
     */
    public function idPhotoFor(int $userId): ?string
    {
        $avatar = DB::table('users')->where('id', $userId)->value('avatar_path');
        if (!$avatar) {
            return null;
        }
        if (self::hasIdCols()) {
            $row = DB::table('user_profile_photos')->where('user_id', $userId)->first(['id_photo_path', 'id_photo_src']);
            if ($row && $row->id_photo_path && $row->id_photo_src === $avatar) {
                return (string) $row->id_photo_path;
            }
        }
        return (string) $avatar;
    }

    /** هل صورة المستخدم الحالية مطابقة لشرط 4×6؟ null = مفيش صورة. */
    public function isIdPhotoCompliant(int $userId): ?bool
    {
        $avatar = DB::table('users')->where('id', $userId)->value('avatar_path');
        if (!$avatar) {
            return null;
        }
        if (self::hasIdCols()) {
            $row = DB::table('user_profile_photos')->where('user_id', $userId)->first(['id_photo_path', 'id_photo_src']);
            if ($row && $row->id_photo_path && $row->id_photo_src === $avatar) {
                return true;
            }
        }
        $abs = FileUploadService::absolutePath((string) $avatar);
        $info = is_file($abs) ? @getimagesize($abs) : false;
        if (!$info || empty($info[0]) || empty($info[1])) {
            return false;
        }
        $ratio = $info[0] / $info[1];
        return $ratio >= self::RATIO_MIN && $ratio <= self::RATIO_MAX;
    }

    /** يخزّن الأصل خاص ويعمل المصغّرة + نسخة الكارت 4×6. @return string مسار المصغّرة النسبي (يتحط في users.avatar_path) */
    public function storeFor(int $userId, $file): string
    {
        self::assertIdPhoto($file);
        $stored = $this->uploads->store($file, 'avatar_originals', (string) $userId, self::MAX_KB, self::EXT);
        $abs = FileUploadService::absolutePath($stored['stored_path']);
        $thumb = $this->makeThumb($abs, $userId);
        $idPhoto = $this->makeIdPhoto($abs, $userId);
        $row = DB::table('user_profile_photos')->where('user_id', $userId)->first();
        $old = $row->original_path ?? null;
        $oldId = ($row && self::hasIdCols()) ? ($row->id_photo_path ?? null) : null;
        $data = ['original_path' => $stored['stored_path'], 'updated_at' => now()];
        if (self::hasIdCols()) {
            $data['id_photo_path'] = $idPhoto;
            $data['id_photo_src'] = $idPhoto ? $thumb : null;
        }
        DB::table('user_profile_photos')->updateOrInsert(['user_id' => $userId], $data);
        if ($old && $old !== $stored['stored_path']) {
            $this->uploads->delete($old);
        }
        if ($oldId && $oldId !== $idPhoto) {
            $this->uploads->delete($oldId);
        }
        return $thumb;
    }

    /** يحمي صورة قديمة (full-size public): ينقلها خاص ويستبدل العام بمصغّرة. @return ?string المسار الجديد لـ avatar_path */
    public function protectExisting(int $userId, string $publicRel): ?string
    {
        $src = \App\Support\SafePath::publicPath($publicRel);
        if (!is_file($src)) {
            UploadMirror::restore(ltrim($publicRel, '/'), $src);
        }
        if (!is_file($src)) {
            return null;
        }
        $ext = strtolower(pathinfo($src, PATHINFO_EXTENSION)) ?: 'jpg';
        $rel = rtrim((string) config('upload.paths.avatar_originals', 'uploads/avatar-originals'), '/') . '/' . $userId . '/' . bin2hex(random_bytes(16)) . '.' . $ext;
        $dst = FileUploadService::privateRoot() . '/' . $rel;
        if (!is_dir(dirname($dst)) && !@mkdir(dirname($dst), 0775, true) && !is_dir(dirname($dst))) {
            return null;
        }
        if (!@copy($src, $dst)) {
            return null;
        }
        UploadMirror::push($rel, $dst);
        $thumb = $this->makeThumb($dst, $userId);
        DB::table('user_profile_photos')->updateOrInsert(['user_id' => $userId], ['original_path' => $rel, 'updated_at' => now()]);
        $this->uploads->delete($publicRel); // الأصل العام يتشال
        return $thumb;
    }

    public function deleteFor(int $userId): void
    {
        $row = DB::table('user_profile_photos')->where('user_id', $userId)->first();
        DB::table('user_profile_photos')->where('user_id', $userId)->delete();
        if ($row && !empty($row->original_path)) {
            $this->uploads->delete($row->original_path);
        }
        if ($row && self::hasIdCols() && !empty($row->id_photo_path)) {
            $this->uploads->delete($row->id_photo_path);
        }
    }

    /** مسار الأصل المطلق (أو null). لو مفيش أصل محمي بيرجع لملف avatar_path القديم. */
    public function originalFile(int $userId): ?string
    {
        $rel = DB::table('user_profile_photos')->where('user_id', $userId)->value('original_path');
        if (!$rel) {
            $rel = DB::table('users')->where('id', $userId)->value('avatar_path');
        }
        if (!$rel) {
            return null;
        }
        $abs = FileUploadService::absolutePath((string) $rel);
        return is_file($abs) ? $abs : null;
    }

    /** يرجّع [bytes, mime] لعرض الصورة للمشاهد مع علامة مائية مدمجة (بدون علامة لو صاحبها). */
    public function renderWatermarked(string $file, string $label): array
    {
        $img = $this->load($file);
        if (!$img) {
            return [file_get_contents($file), mime_content_type($file) ?: 'image/jpeg'];
        }
        $w = imagesx($img);
        $h = imagesy($img);
        $max = 1600; // العرض مايزيدش عن كده — لقطة الشاشة أصلًا مش هتحتاج أكتر
        if (max($w, $h) > $max) {
            $r = $max / max($w, $h);
            $n = imagescale($img, (int) round($w * $r), (int) round($h * $r));
            if ($n) {
                imagedestroy($img);
                $img = $n;
                $w = imagesx($img);
                $h = imagesy($img);
            }
        }
        $this->stamp($img, $label, $w, $h);
        ob_start();
        imagejpeg($img, null, 86);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);
        return [$bytes, 'image/jpeg'];
    }

    // ------------------------------------------------------------------ internals

    private function load(string $file)
    {
        $data = @file_get_contents($file);
        if ($data === false || !function_exists('imagecreatefromstring')) {
            return null;
        }
        $img = @imagecreatefromstring($data);
        if (!$img) {
            return null;
        }
        imagepalettetotruecolor($img);
        return $img;
    }

    /** نسخة 400×600 (4×6) public من الأصل — الاقتصاص هنا بس بيصلّح فروق التقريب لأن الصورة أصلًا اتفحصت 2:3. */
    private function makeIdPhoto(string $abs, int $userId): ?string
    {
        if (!self::hasIdCols()) {
            return null;
        }
        $img = $this->load($abs);
        if (!$img) {
            return null;
        }
        $w = imagesx($img);
        $h = imagesy($img);
        $target = self::ID_W / self::ID_H;
        if ($w / $h > $target) {
            $ch = $h;
            $cw = (int) round($h * $target);
            $cx = (int) (($w - $cw) / 2);
            $cy = 0;
        } else {
            $cw = $w;
            $ch = (int) round($w / $target);
            $cx = 0;
            $cy = (int) (($h - $ch) / 2);
        }
        $dst = imagecreatetruecolor(self::ID_W, self::ID_H);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $img, 0, 0, $cx, $cy, self::ID_W, self::ID_H, $cw, $ch);
        imagedestroy($img);
        $rel = rtrim((string) config('upload.paths.avatars', 'uploads/avatars'), '/') . '/' . $userId . '/idp_' . bin2hex(random_bytes(10)) . '.jpg';
        $dir = FileUploadService::diskDir(dirname($rel));
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            imagedestroy($dst);
            return null;
        }
        imagejpeg($dst, $dir . '/' . basename($rel), 88);
        imagedestroy($dst);
        UploadMirror::push($rel, $dir . '/' . basename($rel));
        return $rel;
    }

    private function makeThumb(string $abs, int $userId): string
    {
        $rel = rtrim((string) config('upload.paths.avatars', 'uploads/avatars'), '/') . '/' . $userId . '/' . bin2hex(random_bytes(12)) . '.jpg';
        $dir = FileUploadService::diskDir(dirname($rel));
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Could not prepare the upload destination.');
        }
        $img = $this->load($abs);
        if (!$img) {
            Log::warning('ProfilePhoto: GD unavailable, thumbnail not generated', ['user' => $userId]);
            throw new \RuntimeException('Could not process the image.');
        }
        $w = imagesx($img);
        $h = imagesy($img);
        $side = min($w, $h); // مربع من النص
        // الصورة الطولية 4×6: الوش في الجزء الأعلى فبنقص المربع من فوق مش من النص بالظبط.
        $sq = imagecrop($img, ['x' => (int) (($w - $side) / 2), 'y' => (int) (($h - $side) * 0.2), 'width' => $side, 'height' => $side]);
        imagedestroy($img);
        if (!$sq) {
            throw new \RuntimeException('Could not process the image.');
        }
        $t = imagescale($sq, self::THUMB, self::THUMB);
        imagedestroy($sq);
        imagejpeg($t, $dir . '/' . basename($rel), 82);
        imagedestroy($t);
        UploadMirror::push($rel, $dir . '/' . basename($rel));
        return $rel;
    }

    /** علامة مائية متكررة مائلة: "UIP #<id>" — بتظهر في أي لقطة شاشة وبتدل على مين صوّرها. */
    private function stamp($img, string $label, int $w, int $h): void
    {
        imagealphablending($img, true);
        $font = null;
        foreach ([config('upload.watermark_font'), '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf', '/usr/share/fonts/dejavu/DejaVuSans-Bold.ttf', base_path('resources/fonts/watermark.ttf')] as $f) {
            if ($f && is_file($f)) {
                $font = $f;
                break;
            }
        }
        $size = max(14, (int) round(min($w, $h) / 22));
        $white = imagecolorallocatealpha($img, 255, 255, 255, 88);
        $dark = imagecolorallocatealpha($img, 0, 0, 0, 100);
        $stepX = (int) max(180, $w / 2.2);
        $stepY = (int) max(120, $h / 4);
        for ($y = (int) ($stepY / 2); $y < $h + $stepY; $y += $stepY) {
            for ($x = -$stepX / 2; $x < $w; $x += $stepX) {
                $xx = (int) ($x + (($y / $stepY) % 2 ? $stepX / 2 : 0));
                if ($font) {
                    imagettftext($img, $size, 28, $xx + 1, $y + 1, $dark, $font, $label);
                    imagettftext($img, $size, 28, $xx, $y, $white, $font, $label);
                } else {
                    imagestring($img, 5, $xx, $y, $label, $white);
                }
            }
        }
    }
}
