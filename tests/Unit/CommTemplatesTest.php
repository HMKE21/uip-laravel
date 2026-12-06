<?php

namespace Tests\Unit;

use App\Services\Comms\CommTemplateCatalog;
use App\Services\Comms\CommTemplateService;
use App\Services\Comms\CommTenantService;
use Tests\TestCase;

/** البند 4 — صيغة القوالب والتحقق والكتالوج (من غير قاعدة بيانات). */
class CommTemplatesTest extends TestCase
{
    public function test_render_replaces_variables_and_drops_empty_optional_blocks(): void
    {
        $t = '{brand}: {title}[[ - {body}]]';
        $this->assertSame('UIPE: Hi - Body', CommTemplateService::render($t, ['brand' => 'UIPE', 'title' => 'Hi', 'body' => 'Body']));
        $this->assertSame('UIPE: Hi', CommTemplateService::render($t, ['brand' => 'UIPE', 'title' => 'Hi', 'body' => '']));
    }

    public function test_variable_values_are_not_reprocessed(): void
    {
        $out = CommTemplateService::render('{a} {b}', ['a' => '{b}', 'b' => 'X']);
        $this->assertSame('{b} X', $out);
    }

    public function test_validate_rejects_unknown_variable_and_missing_required(): void
    {
        $svc = app(CommTemplateService::class);
        $r = $svc->validate('otp.login', '{brand}: your code {nope}', null, null, 'en');
        $codes = array_column($r['errors'], 'code');
        $this->assertContains('unknown_variable', $codes);

        $r = $svc->validate('otp.login', '{brand}: no code here', null, null, 'en');
        $this->assertContains('missing_required_variable', array_column($r['errors'], 'code'));

        $r = $svc->validate('otp.login', '{brand}: code {code}', null, null, 'en');
        $this->assertSame([], $r['errors']);
    }

    public function test_validate_rejects_email_fields_for_sms_only_events_and_bad_blocks(): void
    {
        $svc = app(CommTemplateService::class);
        $r = $svc->validate('fees.issued', null, 'subject', null, 'ar');
        $this->assertContains('email_not_supported', array_column($r['errors'], 'code'));

        $r = $svc->validate('notify.generic', '{title}[[ {body}', null, null, 'ar');
        $this->assertContains('bad_optional_block', array_column($r['errors'], 'code'));
    }

    public function test_every_default_template_is_valid_in_both_locales(): void
    {
        $svc = app(CommTemplateService::class);
        foreach (CommTemplateCatalog::all() as $key => $ev) {
            foreach (CommTemplateCatalog::LOCALES as $loc) {
                $d = CommTemplateCatalog::defaults($key, $loc);
                $r = $svc->validate($key, $d['sms'], $d['email_subject'], $d['email_body'], $loc);
                $this->assertSame([], $r['errors'], "$key/$loc");
            }
        }
    }

    public function test_tenant_purposes_and_modes_are_consistent(): void
    {
        $this->assertContains('otp_login', CommTenantService::PURPOSES);
        $this->assertContains('email_then_sms', CommTenantService::MODES);
        $this->assertSame(['per_number_hour', 'per_number_day', 'per_scope_day'], CommTenantService::LIMIT_KEYS);
    }
}
