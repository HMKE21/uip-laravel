<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BotMessage extends Model
{
    protected $table = 'bot_messages';
    public $timestamps = false;

    protected $fillable = ['session_id', 'role', 'content', 'source', 'intent', 'confidence', 'language', 'latency_ms', 'feedback'];
}
