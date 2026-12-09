<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        // "جهازي" — ملفات الطلاب الخاصة. مفيش URL عام أبدًا: الملف بيتقدّم من DriveApiController بعد فحص الملكية.
        'drive' => [
            'driver' => 'local',
            'root' => storage_path('app/drive'),
            'visibility' => 'private',
            // الافتراضي زي ما كان (ملفات 0600 / مجلدات 0700 لمستخدم العملية اللي كتبتها).
            // لو الـ queue worker (UIPull) شغّال بمستخدم غير مستخدم الويب، الويب مش هيعرف يقرا الملف ("The file is missing from storage").
            // الحل الأفضل: شغّل الـ worker بنفس مستخدم الويب. بديل: DRIVE_FILE_PERM=0664 و DRIVE_DIR_PERM=0775 في .env.
            'permissions' => [
                'file' => ['public' => 0664, 'private' => (int) octdec((string) env('DRIVE_FILE_PERM', '0600'))],
                'dir' => ['public' => 0755, 'private' => (int) octdec((string) env('DRIVE_DIR_PERM', '0700'))],
            ],
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
