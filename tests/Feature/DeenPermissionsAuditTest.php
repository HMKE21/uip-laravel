<?php

namespace Tests\Feature;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * قسم الدين — بند 6: مراجعة الصلاحيات على مسارات الأدمن. فحص ثابت على الـ router (مفيش داتا بيز).
 * القاعدة: أي مسار كتابة تحت admin / halaqat-admin / recorded-admin لازم يكون عليه uip.can لصلاحية واحدة محدّدة
 * (deen.manage أو deen.review) — مش بس مجموعة "manage,review" بتاعة القراءة.
 */
class DeenPermissionsAuditTest extends TestCase
{
    private const ADMIN = '#^api/v1/deen/(admin|halaqat-admin|recorded-admin)(/|$)#';

    /** @return list<Route> */
    private function adminRoutes(): array
    {
        $out = [];
        foreach (RouteFacade::getRoutes()->getRoutes() as $r) {
            if (preg_match(self::ADMIN, $r->uri())) {
                $out[] = $r;
            }
        }

        return $out;
    }

    /** @return list<string> */
    private function can(Route $r): array
    {
        return array_values(array_filter($r->gatherMiddleware(), fn ($m) => is_string($m) && str_starts_with($m, 'uip.can:')));
    }

    #[Test]
    public function admin_routes_exist(): void
    {
        $this->assertGreaterThan(30, count($this->adminRoutes()));
    }

    #[Test]
    public function every_admin_route_requires_manage_or_review_and_login(): void
    {
        foreach ($this->adminRoutes() as $r) {
            $mw = $r->gatherMiddleware();
            $this->assertContains('uip.auth', $mw, $r->uri() . ' missing uip.auth');
            $this->assertContains('uip.can:deen.manage,deen.review', $mw, $r->uri() . ' missing the manage/review group gate');
        }
    }

    #[Test]
    public function every_admin_write_route_has_a_single_specific_permission(): void
    {
        $checked = 0;
        foreach ($this->adminRoutes() as $r) {
            if (array_diff($r->methods(), ['GET', 'HEAD']) === []) {
                continue;
            }
            $specific = array_filter($this->can($r), fn ($m) => in_array($m, ['uip.can:deen.manage', 'uip.can:deen.review'], true));
            $this->assertNotEmpty($specific, implode('|', $r->methods()) . ' ' . $r->uri() . ' has no specific write permission');
            $checked++;
        }
        $this->assertGreaterThan(20, $checked);
    }

    #[Test]
    public function review_decisions_need_review_and_setup_needs_manage(): void
    {
        $find = function (string $method, string $uri): Route {
            foreach ($this->adminRoutes() as $r) {
                if (in_array($method, $r->methods(), true) && $r->uri() === $uri) {
                    return $r;
                }
            }
            $this->fail("route not found: $method $uri");
        };

        foreach (['approve', 'reject', 'suspend'] as $a) {
            $this->assertContains('uip.can:deen.review', $this->can($find('POST', "api/v1/deen/admin/sources/{key}/$a")));
        }
        $this->assertContains('uip.can:deen.manage', $this->can($find('POST', 'api/v1/deen/admin/sources/{key}/submit')));
        $this->assertContains('uip.can:deen.manage', $this->can($find('PUT', 'api/v1/deen/admin/settings/general')));
        $this->assertContains('uip.can:deen.review', $this->can($find('PUT', 'api/v1/deen/admin/settings/review')));
        $this->assertContains('uip.can:deen.manage', $this->can($find('POST', 'api/v1/deen/admin/maintenance/clear-cache')));
        $this->assertContains('uip.can:deen.manage', $this->can($find('POST', 'api/v1/deen/admin/sources/{key}/reimport')));
    }

    #[Test]
    public function activity_log_is_read_only_for_manage_or_review(): void
    {
        $found = [];
        foreach ($this->adminRoutes() as $r) {
            if (str_ends_with($r->uri(), '/admin/activity')) {
                $found[] = $r;
            }
        }
        $this->assertCount(1, $found);
        $this->assertSame(['GET', 'HEAD'], $found[0]->methods());
        $this->assertContains('uip.can:deen.manage,deen.review', $found[0]->gatherMiddleware());
    }

    #[Test]
    public function user_details_are_read_only_and_manage_only(): void
    {
        $seen = 0;
        foreach ($this->adminRoutes() as $r) {
            if (preg_match('#/admin/users(/|$)#', $r->uri())) {
                $seen++;
                $this->assertSame(['GET', 'HEAD'], $r->methods());
                $this->assertContains('uip.can:deen.manage', $this->can($r), $r->uri() . ' must be deen.manage only (emails / IPs)');
            }
        }
        $this->assertSame(2, $seen);
    }
}
