<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * تسجيل دخول لموقع (cookies و/أو username+password) بيستخدمه UIPull للمواقع اللي بتطلب كده.
 * cookies و password مشفّرين بـ APP_KEY، ومخبّيين من أي toArray()/JSON فمستحيل يتسرّبوا بالغلط.
 * راجع App\Services\UIPullLogins.
 */
class UIPullSiteLogin extends Model
{
    protected $table = 'uipull_site_logins';

    protected $fillable = [
        'name', 'domains', 'extractor', 'cookies', 'username', 'password', 'enabled',
        'last_ok_at', 'last_fail_at', 'last_error', 'updated_by',
    ];

    protected $hidden = ['cookies', 'password'];

    protected $casts = [
        'cookies'      => 'encrypted',
        'password'     => 'encrypted',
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
