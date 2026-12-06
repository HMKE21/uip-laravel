<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RunsDomain;
use App\Http\Controllers\Controller;
use App\Services\Developer\DevSmsException;
use App\Services\Developer\DevSmsService;
use Illuminate\Http\Request;

/** /api/dev/v1/sms/* — البند 7. الاعتماد والـ scope في DevAuthMiddleware (sms.send / sms.read). */
class DevSmsController extends Controller
{
    use RunsDomain;

    public function __construct(private DevSmsService $sms)
    {
    }

    private function ctx(Request $r): array
    {
        return (array) $r->attributes->get('dev_ctx');
    }

    private function run(callable $fn, int $ok = 200)
    {
        try {
            return $this->apiSuccess($fn(), 'OK', $ok);
        } catch (\DomainException $e) {
            $status = $e->getCode() >= 400 && $e->getCode() < 600 ? (int) $e->getCode() : 422;

            return $this->apiError($e->getMessage(), ['code' => $e instanceof DevSmsException ? $e->devCode : 'error'], $status);
        }
    }

    public function send(Request $r)
    {
        $in = $r->validate(['to' => 'required|string|max:32', 'text' => 'required|string|max:1000', 'client_ref' => 'nullable|string|max:64', 'locale' => 'nullable|in:ar,en']);

        return $this->run(fn () => $this->sms->send($this->ctx($r), $in), 201);
    }

    public function show(Request $r, string $id)
    {
        return $this->run(fn () => $this->sms->show($this->ctx($r), $id));
    }

    public function index(Request $r)
    {
        $f = $r->validate(['status' => 'nullable|string|max:16', 'client_ref' => 'nullable|string|max:64', 'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:50']);

        return $this->run(fn () => $this->sms->list($this->ctx($r), $f));
    }

    /* ---- واجهة الـ Developer Center (جلسة المستخدم، /api/v1/developer/sandbox/sms) — دايمًا sandbox ---- */

    private function uiCtx(Request $r): array
    {
        $uid = (int) ($r->attributes->get('uip_user_id') ?: ($r->user()->id ?? 0));

        return ['user_id' => $uid, 'mode' => 'sandbox', 'app_id' => null, 'rate_key' => 'ui:' . $uid];
    }

    public function uiList(Request $r)
    {
        $f = $r->validate(['status' => 'nullable|string|max:16', 'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:50']);

        return $this->run(fn () => $this->sms->list($this->uiCtx($r), $f));
    }

    public function uiSend(Request $r)
    {
        $in = $r->validate(['to' => 'required|string|max:32', 'text' => 'required|string|max:1000', 'client_ref' => 'nullable|string|max:64']);

        return $this->run(fn () => $this->sms->send($this->uiCtx($r), $in), 201);
    }

    public function uiReset(Request $r)
    {
        $this->sms->resetSandbox($this->uiCtx($r)['user_id']);

        return $this->apiSuccess(null);
    }

    public function sandboxReset(Request $r)
    {
        $c = $this->ctx($r);
        if ($c['mode'] !== 'sandbox') {
            return $this->apiError('Only available with a sandbox key.', ['code' => 'sandbox_only'], 422);
        }
        $this->sms->resetSandbox((int) $c['user_id']);

        return $this->apiSuccess(null);
    }
}
