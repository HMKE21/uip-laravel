<?php

/**
 * المكتبة الإسلامية — رف الكتب (بند 12). بيتبني بـ: php artisan deen:build-library --shelf=books
 * القائمة فاضية عن قصد: مفيش كتاب بيتنشر من غير ترخيص ومرجع/طبعة مؤكَّدين. أضف كتبك هنا بعد ما تتأكد من الترخيص.
 *
 * كتاب نصي (kind=text): نص كامل بفصول — لازم license + sources (مرجع/طبعة) واحد على الأقل. الفقرات بنفس أنواع الأدلة (p, h, list, note, ayah, hadith, table, ex).
 * كتاب مرجعي (kind=link): روابط https خارجية فقط، من غير ما نخزّن النص — لازم رابط واحد على الأقل.
 *
 * مثال (انسخه وعدّل — شوف LibraryNormalizer لشكل chapters/sources بالظبط):
 *   [
 *       'id' => 'example-book', 'title_ar' => '…', 'author_ar' => '…', 'category' => 'fiqh', 'kind' => 'link',
 *       'summary' => '…', 'license' => '…',
 *       'links' => [['title_ar' => 'نسخة PDF', 'url' => 'https://…', 'format' => 'pdf']],
 *   ],
 *
 * التصنيفات المسموحة: config/deen.php ← library.categories
 */
return [
    'license'     => '',
    'license_url' => '',
    'attribution' => '',
    'notice'      => '',
    'source_url'  => '',
    'books'       => [
    ],
];
