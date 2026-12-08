<?php

/**
 * Developer-tools lock — the owner's unlock shortcut (served ONLY to signed-in admins; see AdminDevLockApiController).
 *
 *   DEVTOOLS_SHORTCUT=ctrl+shift+2     ctrl / shift / alt / meta + one key (e.g. ctrl+alt+9, ctrl+shift+f2). "off" = no unlock shortcut.
 *   DEVTOOLS_UNLOCK_MIN=10             minutes a tab stays unlocked before it locks itself again.
 */
return [
    'shortcut'    => env('DEVTOOLS_SHORTCUT', 'ctrl+shift+2'),
    'unlock_min'  => (int) env('DEVTOOLS_UNLOCK_MIN', 10),
];
