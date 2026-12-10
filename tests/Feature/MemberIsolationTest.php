<?php

namespace Tests\Feature;

use App\Services\MemberAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route as RouteFacade;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * العضو العام (الخطوة 6): عزل كامل عن أي حاجة تعليمية. فحص ثابت على الـ router (مفيش داتا بيز):
 * كل مسار API متسجّل لازم يكون مقفول على role=member، إلا بادئات config/member.php الحرة،
 * والخدمات بالطلب (منشورات/شات/مكالمات/اجتماعات) اللي بتتفتح بطلب موافَق عليه (بتتفحص في الداتا بيز، فمتستثناش من التصنيف بس).
 */
class MemberIsolationTest extends TestCase
{
    /** مسارات خدماتها بالطلب (نفس أنماط MemberAccess::blocks). */
    private const SERVICE_PATHS = '#^(messaging|meetings|posts)(/|$)#';

    /** أي بادئة من دي مينفعش تتفتح للعضو أبدًا لأنها تعليم أو إدارة. */
    private const FORBIDDEN_FREE = ['students', 'student', 'courses', 'exams', 'exam-system', 'grades', 'projects', 'universities', 'faculty',
        'faculties', 'supervisor', 'academic-staff', 'staff', 'admin', 'security', 'data-analysis', 'university', 'groups', 'forms', 'mail', 'drive', 'id-cards'];

    private function apiPaths(): array
    {
        $out = [];
        foreach (RouteFacade::getRoutes()->getRoutes() as $r) {
            $uri = $r->uri();
            if (str_starts_with($uri, 'api/')) {
                $out[$uri] = preg_replace('/\{[^}]+\??\}/', '1', $uri);
            }
        }

        return $out;
    }

    private function blocks(string $path): bool
    {
        $req = Request::create('/' . $path, 'GET');
        $req->attributes->set('uip_user_id', 0);

        return MemberAccess::blocks($req, 'member');
    }

    private function relative(string $path): string
    {
        return (string) preg_replace('#^api/(v1/)?#', '', $path);
    }

    #[Test]
    public function free_sections_are_never_educational_or_admin(): void
    {
        foreach ((array) config('member.free_sections') as $prefix) {
            $root = explode('/', (string) $prefix)[0];
            $this->assertNotContains($root, self::FORBIDDEN_FREE, "config/member.php فاتح '$prefix' للعضو وده قسم تعليمي/إداري.");
        }
    }

    #[Test]
    public function every_non_free_api_route_is_blocked_for_a_member(): void
    {
        $free = array_map(fn ($p) => preg_quote($p, '#'), (array) config('member.free_sections'));
        $freeRe = '#^(' . implode('|', $free) . ')(/|$)#';
        $open = [];
        foreach ($this->apiPaths() as $uri => $path) {
            $rel = $this->relative($path);
            if (preg_match(self::SERVICE_PATHS, $rel) || preg_match($freeRe, $rel)) {
                continue; // بالطلب أو مجاني: بيتفحص في الاختبارين التانيين
            }
            if (!$this->blocks($path)) {
                $open[] = $uri;
            }
        }
        $this->assertSame([], $open, "مسارات مفتوحة للعضو وهي مش في القايمة المجانية:\n" . implode("\n", $open));
    }

    #[Test]
    public function every_route_a_member_can_reach_for_free_is_in_the_allowed_list(): void
    {
        $free = array_map(fn ($p) => preg_quote($p, '#'), (array) config('member.free_sections'));
        $freeRe = '#^(' . implode('|', $free) . ')(/|$)#';
        $bad = [];
        foreach ($this->apiPaths() as $uri => $path) {
            $rel = $this->relative($path);
            if (preg_match(self::SERVICE_PATHS, $rel) && !preg_match($freeRe, $rel)) {
                continue;
            }
            if (!$this->blocks($path) && !preg_match($freeRe, $rel)) {
                $bad[] = $uri;
            }
        }
        $this->assertSame([], $bad, "مسارات مفتوحة غلط:\n" . implode("\n", $bad));
    }

    #[Test]
    public function educational_and_admin_paths_are_blocked_even_if_unregistered(): void
    {
        foreach (['students/me', 'courses', 'exam-system/my-exams', 'projects', 'universities/me', 'faculty/me', 'admin/users', 'admin/member-requests',
            'admin/member-billing/payments', 'admin/members', 'groups/1/members', 'drive/files', 'forms', 'mail/inbox', 'staff/me/profile', 'supervisor/projects'] as $p) {
            $this->assertTrue($this->blocks('api/v1/' . $p), "المسار $p لازم يكون مقفول على العضو.");
        }
    }

    #[Test]
    public function members_can_reach_their_own_account_and_free_sections(): void
    {
        foreach (['account/services', 'account/billing/catalog', 'account/billing/payments', 'notifications', 'deen/surahs', 'reels', 'network/connections', 'uipull/info'] as $p) {
            $this->assertFalse($this->blocks('api/v1/' . $p), "المسار $p لازم يفضل مفتوح للعضو.");
        }
    }

    #[Test]
    public function member_admin_routes_require_admin(): void
    {
        $adminOnly = ['api/v1/admin/members', 'api/v1/admin/member-requests', 'api/v1/admin/member-billing'];
        foreach (RouteFacade::getRoutes()->getRoutes() as $r) {
            foreach ($adminOnly as $prefix) {
                if (str_starts_with($r->uri(), $prefix)) {
                    $this->assertContains('uip.admin', $r->gatherMiddleware(), $r->methods()[0] . ' ' . $r->uri() . ' لازم يكون عليه uip.admin.');
                }
            }
        }
    }
}
