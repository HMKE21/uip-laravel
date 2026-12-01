<?php

/**
 * المكتبة الإسلامية — رف الصوتيات (بند 12). بيتبني بـ: php artisan deen:build-library --shelf=audio
 * سلاسل حلقات بروابط مباشرة لصاحب الحق (مفيش ملفات صوت بتتخزّن عندنا). لازم لكل سلسلة: license + source_url + حلقة واحدة على الأقل.
 * رابط الحلقة https وعلى مضيف من config/deen.php ← library.audio_hosts (archive.org / islamhouse.com / mp3quran.net).
 * القائمة فاضية عن قصد: أضف السلاسل بعد ما تتأكد من الترخيص وإن الروابط شغّالة.
 *
 * مثال:
 *   [
 *       'id' => 'example-series', 'title_ar' => '…', 'speaker_ar' => '…', 'category' => 'lectures',
 *       'summary' => '…', 'license' => '…', 'source_url' => 'https://…',
 *       'episodes' => [['title_ar' => 'الحلقة 1', 'url' => 'https://…/01.mp3', 'seconds' => 1800]],
 *   ],
 */
return [
    'license'     => '',
    'license_url' => '',
    'attribution' => '',
    'notice'      => '',
    'source_url'  => '',
    'series'      => [
    ],
];
