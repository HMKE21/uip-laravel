<?php

namespace App\Services\Atlas;

/** One-line, never-throwing helpers to drop a Span from anywhere in the code. They do nothing when tracing is off. */
final class Atlas
{
    /** A notification leaving through one of the doors: inapp | push | email | comms | telegram | webhook | escalation | sms. */
    public static function notify(string $door, ?string $type = null, ?string $via = null): void
    {
        self::span('notify', array_filter(['door' => $door, 'type' => $type, 'via' => $via], fn ($v) => $v !== null));
    }

    public static function span(string $kind, array $attrs, float $ms = 0.0): void
    {
        try {
            app(AtlasTracer::class)->add($kind, $attrs, $ms);
        } catch (\Throwable) {
        }
    }

    public static function error(\Throwable $e): void
    {
        try {
            app(AtlasTracer::class)->error($e);
        } catch (\Throwable) {
        }
    }
}
