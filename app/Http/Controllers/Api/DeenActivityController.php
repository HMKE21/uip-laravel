<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Deen\DeenActivityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * قسم الدين — بند 6: سجل نشاط الأدمن. GET /api/v1/deen/admin/activity
 *
 * القراءة بس: deen.manage أو deen.review (نفس مجموعة admin). مفيش كتابة هنا: السجل بيتكتب من الإجراءات نفسها.
 * الفلاتر: group (source|settings|maintenance|model|report|halaqat|recorded)، q (إجراء أو اسم فاعل)، actor (id)، date_from / date_to (YYYY-MM-DD).
 * بيرجّع إجراءات الأدمن بس؛ إجراءات المستخدمين على بياناتهم (الخصوصية والمزامنة) مش بتظهر هنا أبدًا.
 */
class DeenActivityController extends Controller
{
    public function __construct(private DeenActivityLog $log)
    {
    }

    public function index(Request $request): JsonResponse
    {
        if (!DeenActivityLog::ready()) {
            return $this->apiError('Audit log table is missing. Run php artisan migrate.', ['code' => 'audit_not_ready'], 503);
        }

        $s = fn (string $k) => is_string($request->query($k)) && $request->query($k) !== '' ? (string) $request->query($k) : null;
        $res = $this->log->list([
            'group'     => $s('group'),
            'q'         => $s('q'),
            'actor'     => $s('actor') !== null && ctype_digit($s('actor')) ? (int) $s('actor') : null,
            'date_from' => $s('date_from'),
            'date_to'   => $s('date_to'),
        ], (int) $request->query('page', 1), (int) $request->query('per_page', 30));

        return $this->apiSuccess(['items' => $res['items'], 'groups' => $res['groups']], 'OK', 200, ['total' => $res['total'], 'page' => $res['page'], 'per_page' => $res['per_page']])
            ->header('Cache-Control', 'no-store');
    }
}
