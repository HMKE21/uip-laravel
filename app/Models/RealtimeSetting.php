<?php

namespace App\Models;

use App\Services\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;

/**
 * صف إعداد Realtime واحد (بند 3). على قاعدة المنصة الأم دايماً — حتى لو في tenant نشط —
 * لأن Reverb/Pusher مشتركين بين كل العملاء. الوصول من خلال App\Services\Realtime\RealtimeSettings بس.
 */
class RealtimeSetting extends Model
{
    protected $table = 'realtime_settings';

    protected $fillable = ['key', 'value', 'is_secret', 'updated_by'];

    protected $casts = ['is_secret' => 'boolean'];

    public function getConnectionName()
    {
        return TenantContext::centralConnection();
    }
}
