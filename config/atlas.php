<?php

/**
 * Atlas Collector (step 6): بيبعت Metadata فقط (route، status، مدة، جداول وعملياتها، أسماء Events وJobs) للـ Collector اللي على نفس السيرفر.
 * مطفي افتراضيًا. مفيش Body ولا Header ولا SQL ولا IP ولا id خام بيتبعت. الشرح الكامل: ATLAS-COLLECTOR-README.md
 * ملاحظة: بنقرا من config() مش env() عشان يشتغل مع config:cache.
 */
return [
    'enabled' => (bool) env('ATLAS_COLLECTOR_ENABLED', false),
    // نفس السيرفر: localhost. لازم يطابق ATLAS_HOST/ATLAS_PORT في collector/.env
    'url'     => env('ATLAS_COLLECTOR_URL', 'http://127.0.0.1:8787'),
    // نفس ATLAS_INGEST_SECRET في collector/.env (32 حرف على الأقل). من غيره التتبع بيقف.
    'secret'  => env('ATLAS_COLLECTOR_SECRET'),
    // لازم يكون من ATLAS_ENVS في الـ Collector (افتراضيًا staging بس).
    'env'     => env('ATLAS_COLLECTOR_ENV', 'staging'),
    // ملح الـ pseudonym بتاع المستخدم (u_ + 12 hex). الـ id الحقيقي مبيسيبش Laravel أبدًا.
    'user_salt' => env('ATLAS_USER_SALT', env('APP_KEY')),
    // نسبة العيّنة 0..1
    'sample'  => (float) env('ATLAS_SAMPLE', 1.0),
    // سقف الـ Spans في الطلب الواحد
    'max_spans' => 400,
    // مسارات (Str::is) بتتجاهل بالكامل. قسم الدين (F6) مستثنى دايمًا في الكود نفسه.
    'skip' => ['api/v1/atlas/*', 'api/v1/activity/*', 'api/v1/presence/*', 'api/v1/app/summary'],
    // Jobs اللي اتبعتت من طلب متتبّع بس بتتسجّل افتراضيًا. true = كل الجوبز (حتى المجدولة).
    'trace_untraced_jobs' => (bool) env('ATLAS_TRACE_ALL_JOBS', false),
];
