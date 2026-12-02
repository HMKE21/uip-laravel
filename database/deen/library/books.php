<?php

/**
 * المكتبة الإسلامية — رف الكتب (بند 12). الملف ده للكتب اللي بتضيفها بإيدك.
 * الكتب النصية (بخاري، مسلم، …) بتتولّد بـ: php artisan deen:import-library-books
 * وكتب الروابط في books-sunnah.php. ما تكرّرش نفس الـ id في الملفات دي.
 *
 * مثال:
 *   [
 *       'id' => 'example-book', 'title_ar' => '…', 'author_ar' => '…', 'category' => 'fiqh', 'kind' => 'link',
 *       'summary' => '…', 'license' => '…',
 *       'links' => [['label' => 'نسخة PDF', 'url' => 'https://…', 'format' => 'pdf']],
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
