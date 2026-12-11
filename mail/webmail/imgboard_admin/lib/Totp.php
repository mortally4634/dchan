<?php
/** Authenticator-app codes (RFC 6238: SHA-1, 6 digits, 30 seconds). */
class Totp
{
    const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function secret()
    {
        $s = '';
        for ($i = 0; $i < 32; $i++) {
            $s .= self::ALPHABET[random_int(0, 31)];
        }

        return $s;
    }

    public static function code($secret, $step)
    {
        $bits = '';
        foreach (str_split($secret) as $c) {
            $bits .= str_pad(decbin(strpos(self::ALPHABET, $c)), 5, '0', STR_PAD_LEFT);
        }
        $key = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $key .= chr(bindec($byte));
            }
        }
        $h = hash_hmac('sha1', pack('J', $step), $key, true);
        $o = ord($h[19]) & 0xf;
        $n = unpack('N', substr($h, $o, 4))[1] & 0x7fffffff;

        return str_pad((string) ($n % 1000000), 6, '0', STR_PAD_LEFT);
    }

    /** The step the code belongs to (30 seconds of clock drift allowed), or null. */
    public static function match($secret, $code, $time)
    {
        $code = preg_replace('/\s+/', '', (string) $code);
        $now = intdiv($time, 30);
        foreach ([$now, $now - 1, $now + 1] as $step) {
            if (hash_equals(self::code($secret, $step), $code)) {
                return $step;
            }
        }

        return null;
    }
}
