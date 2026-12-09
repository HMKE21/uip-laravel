<?php

namespace App\Support;

/**
 * المنصات اللي المستخدم يقدر يربط حسابه بيها من تطبيق الأندرويد (UIPull ▸ الحسابات المربوطة).
 * مصدر واحد للتطبيق والسيرفر:
 *   login_url    الصفحة اللي تفتح في نافذة تسجيل الدخول.
 *   cookie_urls  العناوين اللي التطبيق بيقرا منها الـ cookies بعد الدخول (السيرفر بيقبل بس العناوين دي بالظبط).
 *   domains      دومينات الروابط اللي الحساب ده بيتستخدم معاها.
 *   cookie_domains دومينات الـ cookies المسموح بيها (يوتيوب بيعتمد على cookies جوجل كمان).
 */
final class UIPullPlatforms
{
    public const ALL = [
        'youtube' => [
            'label'          => 'YouTube',
            'login_url'      => 'https://accounts.google.com/ServiceLogin?service=youtube&continue=https%3A%2F%2Fwww.youtube.com%2F',
            'cookie_urls'    => ['https://www.youtube.com', 'https://accounts.google.com', 'https://www.google.com'],
            'domains'        => ['youtube.com', 'youtu.be'],
            'cookie_domains' => ['youtube.com', 'google.com'],
        ],
        'facebook' => [
            'label'          => 'Facebook',
            'login_url'      => 'https://m.facebook.com/login/',
            'cookie_urls'    => ['https://www.facebook.com', 'https://m.facebook.com'],
            'domains'        => ['facebook.com', 'fb.watch'],
            'cookie_domains' => ['facebook.com'],
        ],
        'instagram' => [
            'label'          => 'Instagram',
            'login_url'      => 'https://www.instagram.com/accounts/login/',
            'cookie_urls'    => ['https://www.instagram.com'],
            'domains'        => ['instagram.com'],
            'cookie_domains' => ['instagram.com'],
        ],
        'tiktok' => [
            'label'          => 'TikTok',
            'login_url'      => 'https://www.tiktok.com/login',
            'cookie_urls'    => ['https://www.tiktok.com'],
            'domains'        => ['tiktok.com'],
            'cookie_domains' => ['tiktok.com'],
        ],
        'x' => [
            'label'          => 'X (Twitter)',
            'login_url'      => 'https://x.com/i/flow/login',
            'cookie_urls'    => ['https://x.com', 'https://twitter.com'],
            'domains'        => ['x.com', 'twitter.com'],
            'cookie_domains' => ['x.com', 'twitter.com'],
        ],
    ];

    /** @return array<string,mixed>|null */
    public static function find(string $key): ?array
    {
        return self::ALL[$key] ?? null;
    }

    /** الدومين الأساسي لـ host (آخر جزئين) — كفاية للمنصات اللي فوق. */
    public static function baseDomain(string $host): string
    {
        $parts = explode('.', strtolower(trim($host, '.')));

        return implode('.', array_slice($parts, -2));
    }
}
