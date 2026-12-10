<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Support\SecurityLog;
use App\Support\StaffGate;
use Illuminate\Http\Request;

/**
 * GET  /api/v1/auth/staff-gate           -> { required, locked, retry_after, attempts_left, max_attempts, pow }
 * POST /api/v1/auth/staff-gate { code, pow_token, pow_counter } -> { gate_token, expires_in }
 *
 * The lock belongs to the DEVICE: it is counted on the network address and on a signed device cookie together,
 * so a second browser / profile / incognito window on the same machine sees the same lock (GET reports it before
 * a single code is typed) and cannot start a fresh set of attempts. Before a code is even looked at, the browser
 * must solve a small proof-of-work puzzle whose price grows with every wrong code.
 *
 * The answer never says which group a code belongs to; a wrong code only says "wrong", and repeated wrong codes
 * lock the device out (escalating). The ticket (AES-256-GCM sealed) is what LoginController demands for portal=staff.
 */
class StaffGateController extends Controller
{
    public function status(Request $request)
    {
        $ip = (string) $request->ip();
        $keys = StaffGate::keys($ip, StaffGate::deviceId($request, true));
        $max = max(1, (int) config('staff_gate.max_attempts', 4));
        $wait = StaffGate::enabled() ? StaffGate::retryAfter($keys) : 0;
        $fails = StaffGate::enabled() ? StaffGate::failures($keys) : 0;

        $response = $this->apiSuccess([
            'required'      => StaffGate::enabled(),
            'locked'        => $wait > 0,
            'retry_after'   => $wait,
            'attempts_left' => ($wait === 0 && $fails > 0) ? max(0, $max - $fails) : null,
            'max_attempts'  => $max,
            'pow'           => (StaffGate::enabled() && $wait === 0) ? StaffGate::powChallenge($keys, $ip) : null,
        ], 'OK')->header('Cache-Control', 'no-store');

        return $this->withDevice($response, $request);
    }

    public function submit(Request $request)
    {
        $ar = $request->header('X-Locale', 'en') === 'ar';
        $ip = (string) $request->ip();
        $ua = (string) $request->userAgent();
        $deviceId = StaffGate::deviceId($request, true);
        $keys = StaffGate::keys($ip, $deviceId);

        if (!StaffGate::enabled()) {
            return $this->withDevice($this->apiSuccess(['gate_token' => null, 'expires_in' => 0], 'Gate disabled.'), $request);
        }

        // A locked device gets no further look at all: no puzzle, no code check.
        if ($wait = StaffGate::retryAfter($keys)) {
            SecurityLog::write('Staff gate - attempt while locked', ['ip' => $ip]);

            return $this->withDevice($this->lockedResponse($ar, $wait), $request);
        }

        // Proof of work first: a request without a solved puzzle costs the caller work and is NOT counted as a guess.
        if (!StaffGate::powValid($request->input('pow_token'), $request->input('pow_counter'), $ip)) {
            SecurityLog::write('Staff gate - missing or invalid proof of work', ['ip' => $ip]);

            return $this->withDevice($this->gateError(
                $ar ? 'حدث خطأ في التحقق الأمني. حاول مرة أخرى.' : 'Security check failed. Try again.',
                'staff_gate_pow', ['pow' => StaffGate::powChallenge($keys, $ip)], 422
            ), $request);
        }

        // Lock check + code check + failure count happen as ONE step per request (see StaffGate::exclusive):
        // parallel guessing cannot slip extra attempts past the limit.
        $outcome = StaffGate::exclusive(function () use ($request, $keys) {
            if ($wait = StaffGate::retryAfter($keys)) {
                return ['locked', $wait];
            }
            $raw = $request->input('code', '');
            $code = is_string($raw) ? trim($raw) : '';
            $group = ($code !== '' && strlen($code) <= 64) ? StaffGate::groupFor($code) : null;
            if ($group === null) {
                $left = StaffGate::registerFailure($keys);

                return ['wrong', $left, StaffGate::retryAfter($keys)];
            }
            StaffGate::clearFailures($keys);

            return ['ok', $group];
        });

        if ($outcome === null) {
            return $this->withDevice($this->gateError($ar ? 'الخدمة مشغولة. حاول مرة أخرى بعد ثوانٍ.' : 'Busy. Try again in a few seconds.', 'staff_gate_busy', ['retry_after' => 5], 429)->header('Retry-After', '5'), $request);
        }

        if ($outcome[0] === 'locked') {
            SecurityLog::write('Staff gate - attempt while locked', ['ip' => $ip]);

            return $this->withDevice($this->lockedResponse($ar, (int) $outcome[1]), $request);
        }

        if ($outcome[0] === 'wrong') {
            SecurityLog::write('Staff gate - wrong code', ['ip' => $ip, 'attempts_left' => $outcome[1]]);
            StaffGate::failureDelay(StaffGate::failures($keys));
            $locked = $outcome[1] === 0 && (int) $outcome[2] > 0;

            return $this->withDevice($this->gateError($ar ? 'الكود غير صحيح.' : 'Incorrect code.', 'staff_gate_invalid', [
                'attempts_left' => $outcome[1],
                'max_attempts'  => max(1, (int) config('staff_gate.max_attempts', 4)),
                'retry_after'   => $locked ? (int) $outcome[2] : 0,
                'pow'           => $locked ? null : StaffGate::powChallenge($keys, $ip), // a harder puzzle for the next guess
            ], 422), $request);
        }

        SecurityLog::write('Staff gate - passed', ['ip' => $ip, 'group' => $outcome[1]]);

        return $this->withDevice($this->apiSuccess([
            'gate_token' => StaffGate::issue($outcome[1], $ip, $ua, $deviceId),
            'expires_in' => (int) config('staff_gate.ttl', 300),
        ], 'OK')->header('Cache-Control', 'no-store'), $request);
    }

    private function lockedResponse(bool $ar, int $wait)
    {
        return $this->gateError($ar ? 'محاولات كثيرة. حاول مرة أخرى بعد قليل.' : 'Too many attempts. Try again later.', 'staff_gate_locked', ['retry_after' => $wait], 429)
            ->header('Retry-After', (string) $wait);
    }

    /** Hands the browser its signed device cookie when it has none yet. */
    private function withDevice($response, Request $request)
    {
        if (StaffGate::needsCookie($request)) {
            $response->headers->setCookie(StaffGate::deviceCookie(StaffGate::deviceId($request), $request));
        }

        return $response;
    }

    private function gateError(string $message, string $code, array $data, int $status)
    {
        return response()->json([
            'success' => false, 'message' => $message, 'data' => $data, 'errors' => ['code' => $code], 'meta' => (object) [],
        ], $status)->header('Cache-Control', 'no-store');
    }
}
