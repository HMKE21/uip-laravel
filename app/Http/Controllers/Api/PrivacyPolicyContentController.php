<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\AuditLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * محتوى صفحة سياسة الخصوصية (/privacy-policy) قابل للتعديل من لوحة الأدمن بدل الكود.
 *  - عام:  GET /api/v1/public/privacy-policy        → { content|null, updated_at }   (content = null يعني الصفحة بتعرض النص الافتراضي اللي في الفرونت)
 *  - أدمن: GET/PUT/DELETE /api/v1/admin/privacy-policy   (uip.auth + uip.admin)
 * بيتخزّن كـ JSON واحد في جدول settings (scope=global, key=privacy_policy.content). الـ PUT بينضّف الشكل كله (قائمة بيضا للحقول، من غير HTML)،
 * والـ DELETE بيرجّع الصفحة للنص الافتراضي. كل تعديل بيتسجّل في audit_logs.
 * الشكل: { hero, contact, updated_at, sections[], strings{key:{en,ar}} } — strings = النصوص الصغيرة حوالين السياسة (شريط المحتويات، نموذج التواصل، صندوق المتابعة).
 * جوّه أي نص: **غامق** و {{s14}} (رقم قسم) و [نص](https://...) بس — HTML بيتشال.
 */
class PrivacyPolicyContentController extends Controller
{
    private const KEY = 'privacy_policy.content';
    private const CACHE = 'privacy_policy:content';
    private const MAX_BYTES = 400000;
    private const ICONS = ['info', 'eye', 'lock', 'shield', 'alert-triangle', 'check-circle', 'mail', 'users'];
    private const MAX_STRINGS = 80;

    public function __construct(private AuditLogService $audit)
    {
    }

    private function load(): ?array
    {
        return Cache::remember(self::CACHE, 60, function () {
            $row = Setting::where('scope', 'global')->whereNull('user_id')->where('key', self::KEY)->first();
            $j = $row && $row->value ? json_decode($row->value, true) : null;

            return is_array($j) ? $j : null;
        });
    }

    /** GET /public/privacy-policy */
    public function publicShow(): JsonResponse
    {
        $c = $this->load();

        return $this->apiSuccess(['content' => $c, 'updated_at' => $c['updated_at'] ?? null], 'OK');
    }

    /** GET /admin/privacy-policy */
    public function show(): JsonResponse
    {
        $row = Setting::where('scope', 'global')->whereNull('user_id')->where('key', self::KEY)->first();
        $j = $row && $row->value ? json_decode($row->value, true) : null;

        return $this->apiSuccess(['content' => is_array($j) ? $j : null, 'saved_at' => $row?->updated_at], 'OK');
    }

    /** PUT /admin/privacy-policy  body: { content: {...} } */
    public function update(Request $request): JsonResponse
    {
        $in = $request->input('content');
        if (!is_array($in)) {
            return $this->apiError('محتوى غير صالح.', ['content' => ['required']], 422);
        }
        $clean = $this->cleanContent($in);
        if (!$clean['sections']) {
            return $this->apiError('يجب أن يبقى قسم واحد على الأقل.', ['sections' => ['required']], 422);
        }
        $json = json_encode($clean, JSON_UNESCAPED_UNICODE);
        if ($json === false || strlen($json) > self::MAX_BYTES) {
            return $this->apiError('المحتوى كبير جدًا.', ['content' => ['too_large']], 422);
        }
        $old = Setting::where('scope', 'global')->whereNull('user_id')->where('key', self::KEY)->first();
        Setting::updateOrCreate(['scope' => 'global', 'user_id' => null, 'key' => self::KEY], ['value' => $json]);
        Cache::forget(self::CACHE);
        $this->audit->record((int) $request->attributes->get('uip_user_id'), 'privacy_policy.update', 'settings', null, ['bytes' => $old ? strlen((string) $old->value) : 0], ['bytes' => strlen($json), 'sections' => count($clean['sections'])], $request->ip());

        return $this->apiSuccess(['content' => $clean], 'تم حفظ صفحة الخصوصية.');
    }

    /** DELETE /admin/privacy-policy — يرجّع الصفحة للنص الافتراضي. */
    public function reset(Request $request): JsonResponse
    {
        Setting::where('scope', 'global')->whereNull('user_id')->where('key', self::KEY)->delete();
        Cache::forget(self::CACHE);
        $this->audit->record((int) $request->attributes->get('uip_user_id'), 'privacy_policy.reset', 'settings', null, null, null, $request->ip());

        return $this->apiSuccess(['content' => null], 'اتّرجع النص الافتراضي.');
    }

    // ------------------------------------------------------------------ تنضيف

    private function s($v, int $max, bool $multiline = true): string
    {
        $v = is_string($v) ? $v : '';
        $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', strip_tags($v)) ?? '';
        $v = str_replace(["\r\n", "\r"], "\n", $v);
        if (!$multiline) {
            $v = preg_replace('/\s+/u', ' ', $v) ?? '';
        }

        return mb_substr(trim($v), 0, $max);
    }

    /** @return array{en:string,ar:string} */
    private function pair($v, int $max, bool $multiline = true): array
    {
        $v = is_array($v) ? $v : [];

        return ['en' => $this->s($v['en'] ?? '', $max, $multiline), 'ar' => $this->s($v['ar'] ?? '', $max, $multiline)];
    }

    private function cleanBlocks($blocks, int $depth = 0): array
    {
        $out = [];
        foreach (array_slice(is_array($blocks) ? $blocks : [], 0, 60) as $b) {
            if (!is_array($b)) {
                continue;
            }
            $type = $b['type'] ?? '';
            if ($type === 'p') {
                $out[] = ['type' => 'p'] + $this->pair($b, 4000);
            } elseif ($type === 'ul') {
                $items = [];
                foreach (array_slice(is_array($b['items'] ?? null) ? $b['items'] : [], 0, 80) as $it) {
                    $items[] = $this->pair($it, 2500);
                }
                $out[] = ['type' => 'ul', 'items' => $items];
            } elseif ($type === 'note' && $depth === 0) {
                $icon = in_array($b['icon'] ?? '', self::ICONS, true) ? $b['icon'] : 'info';
                $out[] = ['type' => 'note', 'icon' => $icon, 'list' => !empty($b['list']), 'blocks' => $this->cleanBlocks($b['blocks'] ?? [], 1)];
            }
        }

        return $out;
    }

    private function cleanContent(array $in): array
    {
        $hero = is_array($in['hero'] ?? null) ? $in['hero'] : [];
        $contact = is_array($in['contact'] ?? null) ? $in['contact'] : [];
        $url = $this->s($contact['linkedin_url'] ?? '', 300, false);
        $email = $this->s($contact['email'] ?? '', 160, false);
        $date = $this->s($in['updated_at'] ?? '', 10, false);
        $sections = [];
        $seen = [];
        foreach (array_slice(is_array($in['sections'] ?? null) ? $in['sections'] : [], 0, 60) as $sec) {
            if (!is_array($sec)) {
                continue;
            }
            $id = strtolower($this->s($sec['id'] ?? '', 24, false));
            if (!preg_match('/^[a-z][a-z0-9_-]{0,23}$/', $id) || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $sections[] = ['id' => $id, 'hidden' => !empty($sec['hidden']), 'title' => $this->pair($sec['title'] ?? [], 200, false), 'blocks' => $this->cleanBlocks($sec['blocks'] ?? [])];
        }

        $strings = [];
        $rawStrings = is_array($in['strings'] ?? null) ? $in['strings'] : [];
        foreach (array_slice($rawStrings, 0, self::MAX_STRINGS, true) as $k => $v) {
            $k = is_string($k) ? strtolower($k) : '';
            if (!preg_match('/^[a-z][a-z0-9_]{0,39}$/', $k)) {
                continue;
            }
            $p = $this->pair($v, 1200, false);
            // نص فاضي في اللغتين = مفيش تخصيص، الصفحة تستخدم الافتراضي
            if ($p['en'] === '' && $p['ar'] === '') {
                continue;
            }
            $strings[$k] = $p;
        }

        return [
            'hero' => ['title' => $this->pair($hero['title'] ?? [], 200, false), 'intro' => $this->pair($hero['intro'] ?? [], 3000)],
            'contact' => [
                'email' => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '',
                'linkedin_url' => preg_match('#^https://#i', $url) ? $url : '',
                'linkedin_name' => $this->pair($contact['linkedin_name'] ?? [], 120, false),
            ],
            'updated_at' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : '',
            'sections' => $sections,
            'strings' => (object) $strings,
        ];
    }
}
