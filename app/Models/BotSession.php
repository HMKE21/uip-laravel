<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BotSession extends Model
{
    protected $table = 'bot_sessions';

    protected $fillable = [
        'uuid', 'channel', 'external_id', 'user_id', 'role', 'language', 'telegram_username', 'display_name',
        'is_security_admin', 'push_enabled', 'state', 'last_seen_at',
    ];

    protected $casts = [
        'is_security_admin' => 'boolean', 'push_enabled' => 'boolean', 'state' => 'array', 'last_seen_at' => 'datetime',
    ];
}
