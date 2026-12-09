<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * حساب منصة (cookies) ربطه المستخدم بنفسه لتحميلاته هو بس. نفس شكل UIPullSiteLogin (domainList / matchesHost) عشان
 * App\Services\UIPullLogins يتعامل مع الاتنين بنفس الكود. cookies مشفّرة بـ APP_KEY ومخبّية من أي toArray()/JSON.
 */
class UIPullUserLogin extends Model
{
    protected $table = 'uipull_user_logins';

    protected $fillable = [
        'user_id', 'platform', 'domains', 'cookies', 'enabled', 'last_ok_at', 'last_fail_at', 'last_error',
    ];

    protected $hidden = ['cookies'];

    protected $casts = [
        'cookies'      => 'encrypted',
        'enabled'      => 'boolean',
        'last_ok_at'   => 'datetime',
        'last_fail_at' => 'datetime',
    ];

    /** @return list<string> */
    public function domainList(): array
    {
        return array_values(array_filter(array_map(
            static fn ($d) => strtolower(trim($d)),
            explode(',', (string) $this->domains)
        )));
    }

    public function matchesHost(string $host): bool
    {
        $host = strtolower($host);
        foreach ($this->domainList() as $d) {
            if ($host === $d || str_ends_with($host, '.' . $d)) {
                return true;
            }
        }

        return false;
    }
}
