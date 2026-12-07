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
 * A group may have several codes. Prefer 8+ letters and digits (or set the code from Admin → Platform Policy,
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

    'ttl'          => (int) env('STAFF_GATE_TTL', 600),         // seconds a passed gate stays valid (the sign-in must follow within this)
    'max_attempts' => (int) env('STAFF_GATE_MAX_ATTEMPTS', 5),  // wrong codes per IP before it is locked out
    'lock_minutes' => (int) env('STAFF_GATE_LOCK_MINUTES', 15), // first lock; doubles on every repeat (max 24h)
    'global_limit' => (int) env('STAFF_GATE_GLOBAL_LIMIT', 30), // wrong codes from ALL IPs per 10 min before the gate pauses for everyone
    'global_lock_minutes' => (int) env('STAFF_GATE_GLOBAL_LOCK_MINUTES', 10), // first pause; doubles on every repeat (max 24h)
    'failure_delay_ms'    => (int) env('STAFF_GATE_FAILURE_DELAY_MS', 700),    // pause after each wrong code (+ up to 300 ms random)
    'bind_ip'  => (bool) env('STAFF_GATE_BIND_IP', true),  // a ticket only works from the IP that passed the gate
    'bind_ua'  => (bool) env('STAFF_GATE_BIND_UA', true),  // …and the same browser (User-Agent)
];
