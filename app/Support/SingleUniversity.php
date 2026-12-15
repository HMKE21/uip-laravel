<?php

namespace App\Support;

use App\Models\University;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Resolves "the" university when the platform runs in single-university mode (config/university.php).
 * Everything that used to ask the user which university (sign-up, Google sign-up, hierarchy lookups) asks this instead.
 */
class SingleUniversity
{
    private const CACHE_KEY = 'single_university:id';

    public static function enabled(): bool
    {
        return (bool) config('university.single', true);
    }

    /** Id of the one university, or null when none exists yet (or the mode is off). */
    public static function id(): ?int
    {
        if (!self::enabled()) {
            return null;
        }

        try {
            $cached = Cache::get(self::CACHE_KEY);
            if ($cached && DB::table('universities')->where('id', $cached)->whereNull('deleted_at')->exists()) {
                return (int) $cached;
            }

            $id = self::resolve();
            if ($id) {
                Cache::put(self::CACHE_KEY, $id, 300);
            }

            return $id;
        } catch (Throwable $e) {
            return null;
        }
    }

    /** The live university owned by the university account with this e-mail (users.email -> universities.user_id). */
    public static function idByEmail(string $email): ?int
    {
        $id = DB::table('universities')
            ->join('users', 'users.id', '=', 'universities.user_id')
            ->whereRaw('LOWER(users.email) = ?', [strtolower(trim($email))])
            ->whereNull('universities.deleted_at')
            ->value('universities.id');

        return $id ? (int) $id : null;
    }

    public static function forget(): void
    {
        try {
            Cache::forget(self::CACHE_KEY);
        } catch (Throwable $e) {
            // cache is best-effort
        }
    }

    private static function resolve(): ?int
    {
        $configured = config('university.primary_id');
        if ($configured && DB::table('universities')->where('id', $configured)->whereNull('deleted_at')->exists()) {
            return (int) $configured;
        }

        // The primary university is the one that belongs to the configured university account (default university@uip.demo).
        if ($email = config('university.primary_email')) {
            if ($byEmail = self::idByEmail((string) $email)) {
                return $byEmail;
            }
        }

        // No explicit choice: the listable, verified university with the most students, then the oldest.
        $rows = University::applyListable(DB::table('universities'))
            ->select('universities.id', 'universities.verification_status')
            ->get();
        if ($rows->isEmpty()) {
            $rows = DB::table('universities')->whereNull('deleted_at')->select('id', 'verification_status')->get();
        }
        if ($rows->isEmpty()) {
            return null;
        }

        $students = DB::table('students')->whereIn('university_id', $rows->pluck('id'))
            ->selectRaw('university_id, COUNT(*) as c')->groupBy('university_id')->pluck('c', 'university_id');

        return (int) $rows->sort(fn ($a, $b) => [
            ($b->verification_status === 'verified') <=> ($a->verification_status === 'verified'),
            (int) ($students[$b->id] ?? 0) <=> (int) ($students[$a->id] ?? 0),
            $a->id <=> $b->id,
        ])->values()->first()->id;
    }
}
