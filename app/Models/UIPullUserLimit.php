<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** تخصيص UIPull لمستخدم واحد (حصة يومية / منع). راجع UIPullAdminSettings::limitsFor. */
class UIPullUserLimit extends Model
{
    protected $table = 'uipull_user_limits';

    protected $fillable = ['user_id', 'daily_limit', 'blocked', 'reason', 'note', 'updated_by'];

    protected $casts = [
        'user_id'     => 'integer',
        'daily_limit' => 'integer',
        'blocked'     => 'boolean',
    ];
}
