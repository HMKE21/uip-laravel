<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MemberServicesApiController extends Controller
{
    private const SERVICES = ['posts' => 'المنشورات', 'chat' => 'الشات', 'calls' => 'المكالمات', 'meetings' => 'الاجتماعات'];

    public function __construct(private NotificationService $notifier) {}

    public function mine(Request $r)
    {
        return $this->apiSuccess(DB::table('member_service_requests')->where('user_id', (int) $r->attributes->get('uip_user_id'))->get(), 'OK');
    }

    public function request(Request $r)
    {
        $uid = (int) $r->attributes->get('uip_user_id');
        if ($r->attributes->get('uip_role') !== 'member') return $this->apiError('Members only.', null, 403);
        $service = $r->validate(['service' => 'required|in:posts,chat,calls,meetings'])['service'];
        $q = DB::table('member_service_requests')->where(['user_id' => $uid, 'service' => $service]);
        $old = $q->first();
        if ($old && $old->status !== 'rejected') return $this->apiError('لديك طلب بالفعل لهذه الخدمة.', null, 422);
        $row = ['status' => 'pending', 'price' => null, 'note' => null, 'updated_at' => now()];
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
            'price' => 'required_if:action,price|nullable|numeric|min:1']);
        $row = DB::table('member_service_requests')->where('id', $id)->first();
        if (!$row) return $this->apiError('Not found.', null, 404);
        $status = ['approve' => 'approved', 'reject' => 'rejected', 'price' => 'awaiting_payment'][$d['action']];
        DB::table('member_service_requests')->where('id', $id)->update(['status' => $status, 'note' => $d['note'] ?? null,
            'price' => $d['action'] === 'price' ? $d['price'] : $row->price, 'updated_at' => now()]);
        $text = ['approved' => 'تمت الموافقة على', 'rejected' => 'تم رفض', 'awaiting_payment' => 'مطلوب الدفع لتفعيل'][$status];
        $this->notifier->notify($row->user_id, 'member_request', $text . ' ' . self::SERVICES[$row->service], $d['note'] ?? null, '/member/services');
        return $this->apiSuccess(null, 'تم');
    }
}
