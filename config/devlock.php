<?php

/**
 * Developer-tools lock — the owner's unlock shortcut (served ONLY to signed-in admins; see AdminDevLockApiController).
 *
 *   DEVTOOLS_SHORTCUT=ctrl+shift+2     ctrl / shift / alt / meta + one key (e.g. ctrl+y, ctrl+alt+9, ctrl+shift+f2). "off" = no unlock shortcut.
 *   DEVTOOLS_UNLOCK_MIN=10             minutes a tab stays unlocked before it locks itself again.
 *
 * The same values are also accepted with a VITE_ prefix (VITE_DEVTOOLS_SHORTCUT / VITE_DEVTOOLS_UNLOCK_MIN), because that is the
 * name people naturally reach for next to VITE_ANTI_INSPECT. DEVTOOLS_* wins when both are set.
 */
return [
    'shortcut'    => env('DEVTOOLS_SHORTCUT', env('VITE_DEVTOOLS_SHORTCUT', 'ctrl+shift+2')),
    'unlock_min'  => (int) env('DEVTOOLS_UNLOCK_MIN', env('VITE_DEVTOOLS_UNLOCK_MIN', 10)),
];
