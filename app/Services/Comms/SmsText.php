<?php

namespace App\Services\Comms;

/** عدّ شرايح الـ SMS: GSM-7 (160 / 153 للمتصلة) أو UCS-2 للعربي (70 / 67). */
final class SmsText
{
    private const GSM_BASIC = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";
    private const GSM_EXT = "^{}\\[~]|€\f";

    /** @return array{encoding:string,length:int,segments:int} */
    public static function measure(string $text): array
    {
        $len = 0;
        $gsm = true;
        foreach (mb_str_split($text) as $ch) {
            if (mb_strpos(self::GSM_BASIC, $ch) !== false) {
                $len++;
            } elseif (mb_strpos(self::GSM_EXT, $ch) !== false) {
                $len += 2;
            } else {
                $gsm = false;
                break;
            }
        }
        if ($gsm) {
            return ['encoding' => 'gsm7', 'length' => $len, 'segments' => $len <= 160 ? 1 : (int) ceil($len / 153)];
        }
        $units = (int) (strlen((string) mb_convert_encoding($text, 'UTF-16BE', 'UTF-8')) / 2);

        return ['encoding' => 'ucs2', 'length' => $units, 'segments' => $units <= 70 ? 1 : (int) ceil($units / 67)];
    }
}
