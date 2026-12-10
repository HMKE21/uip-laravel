<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * الوظائف (قوالب الصلاحيات) المخصّصة: الجامعة تعمل وظائفها (مثلًا "موظف كروت الفرع التاني")، والأدمن/الأمن يعملوا وظائف المنصة.
 * قوالب النظام (is_system) للقراءة والاستخدام بس — مفيش تعديل ولا حذف.
 *
 * تعديل صلاحيات وظيفة بيسري فورًا على كل موظفيها (الصلاحيات بتتحسب لحظيًا)، علشان كده كل صلاحية في الوظيفة لازم
 * تكون ضمن سقف اللي بيعدّل ومناسبة لنطاق الوظيفة (جامعة/أمن).
 */
class StaffJobTemplateService
{
    public function __construct(private StaffAccountService $accounts, private AuditLogService $audit)
    {
    }

    /** @param array<string,mixed> $in name_ar, name_en, description?, permissions[] */
    public function create(array $actor, array $in, string $locale = 'ar', ?string $ip = null): array
    {
        $ar = $locale === 'ar';
        if (!in_array($actor['kind'], ['admin', 'security_admin', 'university'], true)) {
            return $this->fail($ar ? 'غير مسموح لك بإنشاء وظائف.' : 'You cannot create jobs.', 403);
        }
        $v = $this->validate($actor, $in, $locale);
        if (!$v['success']) {
            return $v;
        }
        $d = $v['data'];
        $universityId = $actor['kind'] === 'university' ? (int) $actor['universityId'] : null;

        $slug = $this->uniqueSlug($universityId, (string) ($in['slug'] ?? $d['name_en']));
        $id = DB::transaction(function () use ($universityId, $slug, $d, $actor) {
            $id = DB::table('staff_job_templates')->insertGetId([
                'university_id' => $universityId, 'slug' => $slug, 'name_ar' => $d['name_ar'], 'name_en' => $d['name_en'],
                'description' => $d['description'], 'is_system' => 0, 'is_active' => 1, 'created_by' => $actor['userId'],
            ]);
            $this->syncPermissions($id, $d['permission_ids']);
            return $id;
        });
        $this->audit->record($actor['userId'], 'staff.job_create', 'StaffJobTemplate', $id, null, ['slug' => $slug, 'permissions' => $d['permissions']], $ip);
        return ['success' => true, 'message' => $ar ? 'تم إنشاء الوظيفة.' : 'Job created.', 'data' => $this->find($actor, $id)];
    }

    public function update(array $actor, int $id, array $in, string $locale = 'ar', ?string $ip = null): array
    {
        $ar = $locale === 'ar';
        $t = $this->owned($actor, $id, $locale);
        if (is_array($t)) {
            return $t;
        }
        $merged = [
            'name_ar' => $in['name_ar'] ?? $t->name_ar, 'name_en' => $in['name_en'] ?? $t->name_en,
            'description' => array_key_exists('description', $in) ? $in['description'] : $t->description,
            'permissions' => $in['permissions'] ?? DB::table('staff_job_template_permissions as tp')->join('permissions as p', 'p.id', '=', 'tp.permission_id')->where('tp.template_id', $id)->pluck('p.slug')->all(),
        ];
        $v = $this->validate($actor, $merged, $locale, (int) $t->university_id ?: null);
        if (!$v['success']) {
            return $v;
        }
        $d = $v['data'];
        $before = DB::table('staff_job_template_permissions as tp')->join('permissions as p', 'p.id', '=', 'tp.permission_id')->where('tp.template_id', $id)->pluck('p.slug')->all();
        DB::transaction(function () use ($id, $d, $in, $t) {
            DB::table('staff_job_templates')->where('id', $id)->update([
                'name_ar' => $d['name_ar'], 'name_en' => $d['name_en'], 'description' => $d['description'],
                'is_active' => array_key_exists('is_active', $in) ? (int) (bool) $in['is_active'] : $t->is_active,
            ]);
            $this->syncPermissions($id, $d['permission_ids']);
        });
        $this->audit->record($actor['userId'], 'staff.job_update', 'StaffJobTemplate', $id, ['permissions' => $before], ['permissions' => $d['permissions']], $ip);
        return ['success' => true, 'message' => $ar ? 'تم حفظ الوظيفة. التغيير سرى على كل موظفيها.' : 'Job saved. The change applies to all its employees.', 'data' => $this->find($actor, $id)];
    }

    public function delete(array $actor, int $id, string $locale = 'ar', ?string $ip = null): array
    {
        $ar = $locale === 'ar';
        $t = $this->owned($actor, $id, $locale);
        if (is_array($t)) {
            return $t;
        }
        $used = DB::table('staff_accounts')->where('job_template_id', $id)->count();
        if ($used > 0) {
            return $this->fail($ar ? "هذه الوظيفة مرتبطة بـ $used موظف. انقلهم إلى وظيفة أخرى أو عطّلها بدلًا من حذفها." : "This job is used by $used employees. Move them to another job or deactivate it instead.", 409);
        }
        DB::table('staff_job_templates')->where('id', $id)->delete();
        $this->audit->record($actor['userId'], 'staff.job_delete', 'StaffJobTemplate', $id, ['slug' => $t->slug], null, $ip);
        return ['success' => true, 'message' => $ar ? 'تم حذف الوظيفة.' : 'Job deleted.'];
    }

    // ------------------------------------------------------------------

    private function find(array $actor, int $id): ?array
    {
        foreach ($this->accounts->visibleTemplates($actor) as $t) {
            if ($t['id'] === $id) {
                return $t;
            }
        }
        // وظيفة معطّلة مش بتظهر في القايمة العادية.
        $row = DB::table('staff_job_templates')->where('id', $id)->first();
        return $row ? ['id' => (int) $row->id, 'slug' => $row->slug, 'name' => ['ar' => $row->name_ar, 'en' => $row->name_en], 'is_active' => (bool) $row->is_active] : null;
    }

    /** وظيفة مخصّصة بتاعة الـ actor (مش system، ونفس الجامعة؛ الأدمن أي واحدة). @return object|array */
    private function owned(array $actor, int $id, string $locale)
    {
        $ar = $locale === 'ar';
        $t = DB::table('staff_job_templates')->where('id', $id)->first();
        if (!$t) {
            return $this->fail($ar ? 'الوظيفة غير موجودة.' : 'Job not found.', 404);
        }
        if ($t->is_system) {
            return $this->fail($ar ? 'لا يمكن تعديل وظائف النظام. أنشئ منها نسخة مخصّصة.' : 'System jobs cannot be changed. Create a custom copy instead.', 403);
        }
        $mine = $actor['kind'] === 'admin'
            || ($actor['kind'] === 'university' && (int) $t->university_id === (int) $actor['universityId'])
            || ($actor['kind'] === 'security_admin' && $t->university_id === null && (int) $t->created_by === (int) $actor['userId']);
        return $mine ? $t : $this->fail($ar ? 'هذه الوظيفة غير تابعة لك.' : 'This job is not yours.', 403);
    }

    private function validate(array $actor, array $in, string $locale, ?int $universityId = null): array
    {
        $ar = $locale === 'ar';
        $nameAr = trim((string) ($in['name_ar'] ?? ''));
        $nameEn = trim((string) ($in['name_en'] ?? ''));
        if (mb_strlen($nameAr) < 2 || mb_strlen($nameEn) < 2) {
            return $this->fail($ar ? 'اسم الوظيفة مطلوب بالعربي والإنجليزي.' : 'The job name is required in Arabic and English.', 422);
        }
        $slugs = array_values(array_unique(array_map('strval', (array) ($in['permissions'] ?? []))));
        if (!$slugs) {
            return $this->fail($ar ? 'اختار صلاحية واحدة على الأقل للوظيفة.' : 'Select at least one permission for the job.', 422, ['permissions' => 'required']);
        }
        $ceiling = $this->accounts->ceilingFor($actor);
        $catalog = DB::table('permissions')->whereIn('slug', $slugs)->get(['id', 'slug', 'module'])->keyBy('slug');
        // وظيفة الجامعة = نطاق جامعة (من غير صلاحيات المنصة/الأمن)؛ وظيفة الأمن = موديول security بس؛ الأدمن: أي حاجة.
        $scopeType = $actor['kind'] === 'security_admin' ? 'security' : ($actor['kind'] === 'admin' && !$universityId ? 'platform' : 'university');
        $bad = [];
        foreach ($slugs as $s) {
            if (!isset($catalog[$s]) || !$this->accounts->scopeAllows($scopeType, $catalog[$s]->module, $s) || ($ceiling !== null && !in_array($s, $ceiling, true))) {
                $bad[] = $s;
            }
        }
        if ($bad) {
            return $this->fail(($ar ? 'صلاحيات غير مسموحة لك أو غير معروفة: ' : 'Permissions not allowed or unknown: ') . implode(', ', $bad), 403, ['permissions' => $bad]);
        }
        return ['success' => true, 'message' => 'OK', 'data' => [
            'name_ar' => mb_substr($nameAr, 0, 120), 'name_en' => mb_substr($nameEn, 0, 120),
            'description' => ($desc = trim((string) ($in['description'] ?? ''))) === '' ? null : mb_substr($desc, 0, 255),
            'permissions' => $slugs, 'permission_ids' => $catalog->pluck('id')->all(),
        ]];
    }

    private function syncPermissions(int $templateId, array $permissionIds): void
    {
        DB::table('staff_job_template_permissions')->where('template_id', $templateId)->delete();
        $rows = array_map(fn ($pid) => ['template_id' => $templateId, 'permission_id' => (int) $pid], $permissionIds);
        if ($rows) {
            DB::table('staff_job_template_permissions')->insert($rows);
        }
    }

    private function uniqueSlug(?int $universityId, string $seed): string
    {
        $base = Str::slug($seed) ?: 'job';
        $base = mb_substr($base, 0, 50);
        $slug = $base;
        $i = 2;
        while (DB::table('staff_job_templates')->where('slug', $slug)->where(fn ($q) => $universityId ? $q->where('university_id', $universityId) : $q->whereNull('university_id'))->exists()) {
            $slug = $base . '-' . $i++;
        }
        return $slug;
    }

    private function fail(string $message, int $code = 400, array $errors = []): array
    {
        return ['success' => false, 'message' => $message, 'code' => $code, 'errors' => $errors];
    }
}
