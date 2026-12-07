<?php

/**
 * Access-code gate in front of the hidden staff sign-in (/staff-access).
 *
 * Nobody reaches the staff login (front end) or is accepted by it (back end) without first sending a valid
 * code to POST /api/v1/auth/staff-gate. The code also decides WHICH staff accounts may sign in afterwards:
 *   admin         -> admin
 *   security      -> security_admin, security_officer
 *   data_analyst  -> data_analyst
 * so a "security" code can never open an admin account, even with the admin's correct e-mail + password.
 *
 * STAFF_GATE_CODES (comma separated  code:group  pairs) MUST be set in the hosting environment — there are
 * deliberately NO codes in the repository (it is public / shared), so with nothing set nobody can pass:
 *   STAFF_GATE_CODES=<code>:admin,<code>:security,<code>:data_analyst
 * A group may have several codes. Prefer 10+ letters and digits (or set the code from Admin → Platform Policy,
 * where it is stored only as a bcrypt hash): a 4-digit code has just 10,000 possibilities.
 * STAFF_GATE_ENABLED=false removes the gate entirely.
 */
return [
    'enabled' => (bool) env('STAFF_GATE_ENABLED', true),
    'codes'   => (string) env('STAFF_GATE_CODES', ''),

    'groups' => [
        'admin'        => ['admin'],
        'security'     => ['security_admin', 'security_officer'],
        'data_analyst' => ['data_analyst'],
    ],

    'ttl'          => (int) env('STAFF_GATE_TTL', 300),         // seconds a passed gate stays valid (the sign-in must follow within this)
    'max_attempts' => (int) env('STAFF_GATE_MAX_ATTEMPTS', 4),  // wrong codes per DEVICE before it is locked out
    'lock_minutes' => (int) env('STAFF_GATE_LOCK_MINUTES', 30), // first lock; doubles on every repeat
    'max_lock_minutes' => (int) env('STAFF_GATE_MAX_LOCK_MINUTES', 4320), // ceiling for the doubling (3 days)
    'strike_memory_hours' => (int) env('STAFF_GATE_STRIKE_MEMORY_HOURS', 168), // repeat offenders are remembered this long (7 days)
    'global_limit' => (int) env('STAFF_GATE_GLOBAL_LIMIT', 20), // wrong codes from ALL devices per 10 min before the gate pauses for everyone
    'global_lock_minutes' => (int) env('STAFF_GATE_GLOBAL_LOCK_MINUTES', 15), // first pause; doubles on every repeat (max 24h)
    'failure_delay_ms'    => (int) env('STAFF_GATE_FAILURE_DELAY_MS', 900),    // pause after each wrong code (+ up to 400 ms random, + 350 ms per earlier miss)

    // The lock belongs to the DEVICE, not to one browser: it is keyed on the network address (an IPv6 address is cut to its /64,
    // so privacy-address rotation does not dodge it) AND on a signed device cookie. A lock on either one blocks the caller, so
    // switching to another browser / profile / incognito on the same machine does NOT give a fresh set of attempts, and
    // clearing cookies does not help either, because the address is still locked.
    'device_cookie' => (string) env('STAFF_GATE_DEVICE_COOKIE', 'uip_sgd'),

    'bind_ip'  => (bool) env('STAFF_GATE_BIND_IP', true),  // a ticket only works from the network that passed the gate
    'bind_ua'  => (bool) env('STAFF_GATE_BIND_UA', true),  // …and the same browser (User-Agent)
    'ticket_uses' => (int) env('STAFF_GATE_TICKET_USES', 3), // sign-in attempts one ticket opens before the code is asked again (0 = no limit)

    // Proof of work: the browser must solve a small SHA-256 puzzle before the server even looks at a code.
    // A person never notices it (about a second); a guessing tool pays for every single guess, and the price grows with every miss.
    'pow' => [
        'enabled'  => (bool) env('STAFF_GATE_POW', true),
        'bits'     => (int) env('STAFF_GATE_POW_BITS', 14),       // leading zero bits required (each +1 doubles the work)
        'step'     => (int) env('STAFF_GATE_POW_STEP', 2),        // extra bits per recent wrong code from this device
        'max_bits' => (int) env('STAFF_GATE_POW_MAX_BITS', 20),
        'ttl'      => (int) env('STAFF_GATE_POW_TTL', 120),       // seconds a puzzle stays valid (single use)
    ],

    // New codes set from Admin → Platform Policy must be at least this long, and contain letters AND digits.
    'min_code_length' => (int) env('STAFF_GATE_MIN_CODE_LENGTH', 10),
];
