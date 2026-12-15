<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MemberServicesApiController extends Controller
{
    private const SERVICES = ['posts' => 'المنشورات', 'chat' => 'الشات', 'calls' => 'المكالمات', 'meetings' => 'الاجتماعات', 'devtools' => 'أدوات المطوّر', 'ai' => 'المساعد الذكي'];

    public function __construct(private NotificationService $notifier) {}

    public function mine(Request $r)
    {
        return $this->apiSuccess(DB::table('member_service_requests')->where('user_id', (int) $r->attributes->get('uip_user_id'))->get(), 'OK');
    }

    public function request(Request $r)
    {
        $uid = (int) $r->attributes->get('uip_user_id');
        if ($r->attributes->get('uip_role') !== 'member') return $this->apiError('Members only.', null, 403);
        $service = $r->validate(['service' => 'required|in:meetings,devtools,ai'])['service'];
        $q = DB::table('member_service_requests')->where(['user_id' => $uid, 'service' => $service]);
        $old = $q->first();
        if ($old && $old->status !== 'rejected') return $this->apiError('لديك طلب بالفعل لهذه الخدمة.', null, 422);
        $row = ['status' => 'pending', 'price' => null, 'plan_id' => null, 'billing' => null, 'duration_days' => null,
            'activated_at' => null, 'expires_at' => null, 'reminded_at' => null, 'note' => null, 'updated_at' => now()];
        $old ? $q->update($row) : DB::table('member_service_requests')->insert($row + ['user_id' => $uid, 'service' => $service, 'created_at' => now()]);
        $admins = DB::table('user_roles as u')->join('roles as r', 'r.id', '=', 'u.role_id')->whereIn('r.slug', ['admin', 'super_admin'])->distinct()->pluck('u.user_id');
        foreach ($admins as $admin) {
            $this->notifier->notify($admin, 'member_request', 'طلب خدمة جديد: ' . self::SERVICES[$service], null, '/admin/member-requests');
        }
        return $this->apiSuccess(null, 'تم إرسال الطلب');
    }

    public function index()
    {
        return $this->apiSuccess(DB::table('member_service_requests as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->orderByRaw("m.status = 'pending' desc")->orderByDesc('m.updated_at')->limit(200)
            ->get(['m.*', 'u.full_name', 'u.email']), 'OK');
    }

    public function decide(Request $r, $id)
    {
        $d = $r->validate(['action' => 'required|in:approve,reject,price', 'note' => 'required_if:action,reject|nullable|string|max:255',
            'price' => 'nullable|numeric|min:1|max:1000000', 'plan_id' => 'nullable|integer', 'billing' => 'nullable|in:once,monthly']);
        $row = DB::table('member_service_requests')->where('id', $id)->first();
        if (!$row) return $this->apiError('Not found.', null, 404);
        $status = ['approve' => 'approved', 'reject' => 'rejected', 'price' => 'awaiting_payment'][$d['action']];
        $upd = ['status' => $status, 'note' => $d['note'] ?? null, 'updated_at' => now()];

        if ($d['action'] === 'price') {
            if (!empty($d['plan_id'])) {
                // سعر ونوع ومدة الاشتراك من الخطة (لازم لنفس الخدمة وفعّالة).
                $plan = DB::table('member_plans')->where('id', (int) $d['plan_id'])->where('service', $row->service)->where('active', 1)->first();
                if (!$plan) return $this->apiError('الخطة غير صالحة لهذه الخدمة.', null, 422);
                $upd += ['price' => $plan->price, 'plan_id' => $plan->id, 'billing' => $plan->billing,
                    'duration_days' => $plan->billing === 'monthly' ? ($plan->duration_days ?: config('member.monthly_days', 30)) : null];
            } elseif (!empty($d['price'])) {
                $billing = $d['billing'] ?? 'once';
                $upd += ['price' => $d['price'], 'plan_id' => null, 'billing' => $billing,
                    'duration_days' => $billing === 'monthly' ? (int) config('member.monthly_days', 30) : null];
            } else {
                return $this->apiError('حدد خطة أو سعر.', ['price' => ['required']], 422);
            }
        } elseif ($d['action'] === 'approve') {
            // موافقة مجانية: من غير انتهاء.
            $upd += ['billing' => null, 'duration_days' => null, 'plan_id' => null, 'expires_at' => null, 'activated_at' => $row->activated_at ?: now(), 'reminded_at' => null];
        }
        DB::table('member_service_requests')->where('id', $id)->update($upd);
        $text = ['approved' => 'تمت الموافقة على', 'rejected' => 'تم رفض', 'awaiting_payment' => 'مطلوب الدفع لتفعيل'][$status];
        $this->notifier->notify($row->user_id, 'member_request', $text . ' ' . self::SERVICES[$row->service], $d['note'] ?? null, '/member/services');
        return $this->apiSuccess(null, 'تم');
    }
}
