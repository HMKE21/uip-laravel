<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Support\SecurityLog;
use App\Support\StaffGate;
use Illuminate\Http\Request;

/**
 * POST /api/v1/auth/staff-gate { code } -> { gate_token, expires_in }
 * GET  /api/v1/auth/staff-gate           -> { required }   (lets the SPA skip the gate when it is switched off)
 *
 * The answer never says which group a code belongs to; a wrong code only says "wrong", and repeated
 * wrong codes lock the caller out (escalating). The ticket is what LoginController demands for portal=staff.
 */
class StaffGateController extends Controller
{
    public function status()
    {
        return $this->apiSuccess(['required' => StaffGate::enabled()], 'OK')->header('Cache-Control', 'no-store');
    }

    public function submit(Request $request)
    {
        $ar = $request->header('X-Locale', 'en') === 'ar';
        $ip = (string) $request->ip();
        $ua = (string) $request->userAgent();

        if (!StaffGate::enabled()) {
            return $this->apiSuccess(['gate_token' => null, 'expires_in' => 0], 'Gate disabled.');
        }

        // Lock check + code check + failure count happen as ONE step per request (see StaffGate::exclusive):
        // parallel guessing cannot slip extra attempts past the limit.
        $outcome = StaffGate::exclusive(function () use ($request, $ip) {
            if ($wait = StaffGate::retryAfter($ip)) {
                return ['locked', $wait];
            }
            $raw = $request->input('code', '');
            $code = is_string($raw) ? trim($raw) : '';
            $group = ($code !== '' && strlen($code) <= 64) ? StaffGate::groupFor($code) : null;
            if ($group === null) {
                $left = StaffGate::registerFailure($ip);

                return ['wrong', $left, StaffGate::retryAfter($ip)];
            }
            StaffGate::clearFailures($ip);

            return ['ok', $group];
        });

        if ($outcome === null) {
            return $this->gateError($ar ? 'الخدمة مشغولة. حاول تاني بعد ثواني.' : 'Busy. Try again in a few seconds.', 'staff_gate_busy', ['retry_after' => 5], 429)->header('Retry-After', '5');
        }

        if ($outcome[0] === 'locked') {
            SecurityLog::write('Staff gate - attempt while locked', ['ip' => $ip]);

            return $this->gateError($ar ? 'محاولات كتيرة. حاول تاني بعد شوية.' : 'Too many attempts. Try again later.', 'staff_gate_locked', ['retry_after' => $outcome[1]], 429)->header('Retry-After', (string) $outcome[1]);
        }

        if ($outcome[0] === 'wrong') {
            SecurityLog::write('Staff gate - wrong code', ['ip' => $ip, 'attempts_left' => $outcome[1]]);
            StaffGate::failureDelay();

            return $this->gateError($ar ? 'الكود غير صحيح.' : 'Incorrect code.', 'staff_gate_invalid', ['attempts_left' => $outcome[1], 'max_attempts' => max(1, (int) config('staff_gate.max_attempts', 5)), 'retry_after' => $outcome[1] === 0 ? $outcome[2] : 0], 422);
        }

        SecurityLog::write('Staff gate - passed', ['ip' => $ip, 'group' => $outcome[1]]);

        return $this->apiSuccess([
            'gate_token' => StaffGate::issue($outcome[1], $ip, $ua),
            'expires_in' => (int) config('staff_gate.ttl', 600),
        ], 'OK')->header('Cache-Control', 'no-store');
    }

    private function gateError(string $message, string $code, array $data, int $status)
    {
        return response()->json([
            'success' => false, 'message' => $message, 'data' => $data, 'errors' => ['code' => $code], 'meta' => (object) [],
        ], $status)->header('Cache-Control', 'no-store');
    }
}
