<?php

/**
 * المكتبة الإسلامية — رف الإذاعات (بند 12). بيتبني بـ: php artisan deen:build-library --shelf=radio
 * بث مباشر https من الجهة المشغّلة نفسها (مش IP ولا localhost). لازم لكل إذاعة: name_ar + operator + stream_url.
 * القائمة فاضية عن قصد: الروابط ما بتتجرّب وقت البناء، فالمراجع لازم يفتحها ويتأكد إنها شغّالة قبل الاعتماد.
 *
 * مثال:
 *   [
 *       'id' => 'example-radio', 'name_ar' => '…', 'operator' => '…', 'category' => 'quran',
 *       'stream_url' => 'https://…', 'format' => 'mp3', 'country' => 'EG', 'website' => 'https://…',
 *   ],
 */
return [
    'license'     => '',
    'license_url' => '',
    'attribution' => '',
    'notice'      => '',
    'source_url'  => '',
    'stations'    => [
    ],
];
