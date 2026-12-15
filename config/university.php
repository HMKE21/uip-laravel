<?php

/**
 * Single-university mode.
 *
 * The platform was first built for many universities. It now serves ONE university: the database keeps
 * its `universities` table (one live row), every account that belongs to a university is tied to that row
 * automatically, and the UIs no longer let anyone pick / filter / list universities.
 *
 *   UNIVERSITY_SINGLE=true        turn the mode on (default) — false restores the old multi-university behaviour
 *   UNIVERSITY_PRIMARY_EMAIL=     e-mail of the university ACCOUNT whose university stays (e.g. university@uip.demo)
 *   UNIVERSITY_PRIMARY_ID=        or the id of the university that stays (empty = the verified one with most students)
 *
 * Merge the old universities into the primary one with:  php artisan university:consolidate university@uip.demo
 */
return [
    'single'     => (bool) env('UNIVERSITY_SINGLE', true),
    'primary_email' => env('UNIVERSITY_PRIMARY_EMAIL') ?: 'university@uip.demo',
    'primary_id' => env('UNIVERSITY_PRIMARY_ID') !== null && env('UNIVERSITY_PRIMARY_ID') !== '' ? (int) env('UNIVERSITY_PRIMARY_ID') : null,
];
