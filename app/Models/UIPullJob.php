<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** طلب تحميل واحد من UIPull (لينك -> فيديو/صوت/صورة -> ملف في "جهازي"). راجع database/migrations/2029_06_01_100000_create_uipull_jobs_table.php */
class UIPullJob extends Model
{
    public const ACTIVE = ['queued', 'running'];

    protected $table = 'uipull_jobs';

    protected $fillable = [
        'user_id', 'url', 'host', 'title', 'thumbnail', 'kind', 'quality', 'format', 'status', 'progress',
        'size_bytes', 'duration_sec', 'node_id', 'error_code', 'error', 'started_at', 'finished_at',
    ];

    protected $casts = [
        'user_id'      => 'integer',
        'quality'      => 'integer',
        'progress'     => 'integer',
        'size_bytes'   => 'integer',
        'duration_sec' => 'integer',
        'node_id'      => 'integer',
        'started_at'   => 'datetime',
        'finished_at'  => 'datetime',
    ];
}
