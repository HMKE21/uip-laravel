<?php

namespace App\Services\Comms;

/** نتيجة طلب: ok = قناة واحدة على الأقل نجحت. attempts = كل محاولة (قناة، نجاح، سبب الفشل). */
final class CommResult
{
    /** @param array<int, array{channel:string,ok:bool,status:string,error_code:?string,error:?string,message_id:?string}> $attempts */
    public function __construct(public bool $ok, public array $attempts = [])
    {
    }

    /** @return string[] القنوات اللي نجحت. */
    public function channels(): array
    {
        return array_values(array_map(fn ($a) => $a['channel'], array_filter($this->attempts, fn ($a) => $a['ok'])));
    }

    public function firstError(): ?string
    {
        foreach ($this->attempts as $a) {
            if (!$a['ok']) {
                return $a['error'] ?: $a['error_code'];
            }
        }

        return null;
    }
}
