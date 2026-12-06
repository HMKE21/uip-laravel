<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Comms\PhoneVerificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * /api/v1/account/phone — توثيق رقم موبايل الحساب (SMS OTP). أي دور مسجّل دخول.
 *   GET    /status    حالة الرقم (مقنّع) وهل متوثّق
 *   POST   /start     {phone, locale?}  يبعت كود SMS للرقم
 *   POST   /confirm   {code}            يؤكد الكود ويوثّق الرقم
 *   DELETE /          يشيل التوثيق (الـ OTP يرجع للإيميل بس)
 */
class PhoneVerificationApiController extends Controller
{
    public function __construct(private PhoneVerificationService $phones)
    {
    }

    private function user(Request $r): ?object
    {
        return DB::table('users')->where('id', (int) $r->attributes->get('uip_user_id'))->first();
    }

    private function respond(array $res)
    {
        return $res['ok']
            ? $this->apiSuccess($res['data'] ?? null, 'OK')
            : $this->apiError((string) $res['error'], ['code' => $res['code'], 'data' => $res['data'] ?? null], (int) $res['status']);
    }

    public function status(Request $r)
    {
        $u = $this->user($r);

        return $u ? $this->apiSuccess($this->phones->status($u)) : $this->apiError('Not found.', null, 404);
    }

    public function start(Request $r)
    {
        $u = $this->user($r);
        if (!$u) {
            return $this->apiError('Not found.', null, 404);
        }
        $r->validate(['phone' => 'required|string|max:30']);

        return $this->respond($this->phones->start($u, (string) $r->input('phone'), $r->input('locale') === 'en' ? 'en' : 'ar'));
    }

    public function confirm(Request $r)
    {
        $u = $this->user($r);
        if (!$u) {
            return $this->apiError('Not found.', null, 404);
        }
        $r->validate(['code' => 'required|string|max:12']);

        return $this->respond($this->phones->confirm($u, (string) $r->input('code')));
    }

    public function destroy(Request $r)
    {
        $u = $this->user($r);
        if (!$u) {
            return $this->apiError('Not found.', null, 404);
        }
        $this->phones->unverify((int) $u->id);

        return $this->apiSuccess($this->phones->status(DB::table('users')->where('id', $u->id)->first()), 'OK');
    }
}
