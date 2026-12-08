<?php

/**
 * Developer-tools lock — who gets the unlock shortcut, and which one.
 * The shortcut is served by AdminDevLockApiController ONLY to a signed-in account that matches the allow-list below;
 * everybody else gets "off" (nothing to unlock with, nothing in the public bundle).
 *
 *   DEVTOOLS_SHORTCUT=ctrl+y            ctrl / shift / alt / meta + one key (e.g. ctrl+y, ctrl+alt+9, ctrl+shift+f2). "off" = nobody gets one.
 *   DEVTOOLS_UNLOCK_MIN=10              minutes a tab stays unlocked before it locks itself again.
 *
 *   Who may unlock (an account that matches ANY of the three lists is allowed):
 *   DEVTOOLS_ROLES=admin                comma list of roles, e.g. admin,student,doctor. "*" = every signed-in account. Default: admin.
 *   DEVTOOLS_USER_IDS=1,15              comma list of account ids (the `id` in the users table).
 *   DEVTOOLS_EMAILS=me@uni.edu          comma list of account e-mails.
 *
 * Every name is also accepted with a VITE_ prefix (VITE_DEVTOOLS_SHORTCUT, VITE_DEVTOOLS_ROLES …); DEVTOOLS_* wins when both are set.
 * After editing .env run `bash deploy.sh` (it clears the config cache). Nobody has to rebuild the front-end.
 */
$list = static fn ($v) => array_values(array_filter(array_map(
    static fn ($x) => strtolower(trim($x, " \t\n\r\0\x0B\"'")),
    explode(',', (string) $v)
), static fn ($x) => $x !== ''));

return [
    'shortcut'    => env('DEVTOOLS_SHORTCUT', env('VITE_DEVTOOLS_SHORTCUT', 'ctrl+shift+2')),
    'unlock_min'  => (int) env('DEVTOOLS_UNLOCK_MIN', env('VITE_DEVTOOLS_UNLOCK_MIN', 10)),
    'roles'       => $list(env('DEVTOOLS_ROLES', env('VITE_DEVTOOLS_ROLES', 'admin'))),
    'user_ids'    => $list(env('DEVTOOLS_USER_IDS', env('VITE_DEVTOOLS_USER_IDS', ''))),
    'emails'      => $list(env('DEVTOOLS_EMAILS', env('VITE_DEVTOOLS_EMAILS', ''))),
];
