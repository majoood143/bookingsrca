<?php

namespace App\Support;

/** How an SMS is counted: operators bill per part, and one character outside the GSM alphabet shrinks every part. */
final class SmsText
{
    private const GSM = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";

    /** These take two places each. */
    private const GSM_EXTENDED = '^{}\\[~]|€';

    /** @return array{length: int, parts: int} */
    public static function measure(string $text): array
    {
        $length = 0;

        foreach (mb_str_split($text) as $character) {
            if (mb_strpos(self::GSM_EXTENDED, $character) !== false) {
                $length += 2;
            } elseif (mb_strpos(self::GSM, $character) !== false) {
                $length++;
            } else {
                $length = intdiv(strlen(mb_convert_encoding($text, 'UTF-16BE', 'UTF-8')), 2);

                return ['length' => $length, 'parts' => $length <= 70 ? 1 : (int) ceil($length / 67)];
            }
        }

        return ['length' => $length, 'parts' => $length <= 160 ? 1 : (int) ceil($length / 153)];
    }
}
