<?php

namespace App\Support;

/**
 * TOTP (RFC 6238) berbasis HMAC-SHA1, 6 digit, periode 30 detik - format yang dipakai
 * Google Authenticator, Authy, Microsoft Authenticator, 1Password, dsb.
 * Murni fungsi (tanpa database/framework) sehingga mudah diuji dengan vektor uji RFC.
 */
class Totp
{
    public const PERIOD = 30;
    public const DIGITS = 6;

    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** Rahasia acak 160-bit dalam Base32 (32 karakter) - ukuran yang disarankan RFC 4226. */
    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    /** Kode untuk satu langkah waktu. */
    public static function code(string $secret, int $step, int $digits = self::DIGITS): string
    {
        $key = self::base32Decode($secret);
        $counter = pack('N2', $step >> 32, $step & 0xFFFFFFFF); // 8 byte big-endian
        $hash = hash_hmac('sha1', $counter, $key, true);
        $offset = ord($hash[19]) & 0x0F;                         // dynamic truncation (RFC 4226)
        $value = unpack('N', substr($hash, $offset, 4))[1] & 0x7FFFFFFF;

        return str_pad((string) ($value % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    public static function stepAt(?int $time = null): int
    {
        return intdiv($time ?? time(), self::PERIOD);
    }

    /**
     * Cocokkan kode dengan langkah waktu sekarang +- $window (toleransi selisih jam perangkat).
     *
     * @param  int|null $afterStep  langkah yang sudah dipakai sebelumnya; kode untuk langkah <= ini ditolak (anti pakai-ulang)
     * @return int|null langkah yang cocok, atau null bila tidak ada yang cocok
     */
    public static function verify(string $secret, string $code, ?int $afterStep = null, int $window = 1, ?int $time = null): ?int
    {
        if (!preg_match('/^\d{' . self::DIGITS . '}$/', $code)) {
            return null;
        }

        $now = self::stepAt($time);
        $matched = null;
        for ($offset = -$window; $offset <= $window; $offset++) {
            $step = $now + $offset;
            if ($afterStep !== null && $step <= $afterStep) {
                continue;
            }
            // hash_equals: perbandingan waktu-konstan; semua langkah tetap diperiksa
            if (hash_equals(self::code($secret, $step), $code) && $matched === null) {
                $matched = $step;
            }
        }

        return $matched;
    }

    /** URI otpauth:// untuk kode QR / tautan impor ke aplikasi authenticator. */
    public static function uri(string $secret, string $account, string $issuer): string
    {
        return sprintf(
            'otpauth://totp/%s:%s?secret=%s&issuer=%s&algorithm=SHA1&digits=%d&period=%d',
            rawurlencode($issuer), rawurlencode($account), $secret, rawurlencode($issuer), self::DIGITS, self::PERIOD
        );
    }

    public static function base32Encode(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;
    }

    public static function base32Decode(string $text): string
    {
        $bits = '';
        foreach (str_split(strtoupper(rtrim($text, '='))) as $char) {
            $pos = strpos(self::ALPHABET, $char);
            if ($pos === false) {
                throw new \InvalidArgumentException('Karakter Base32 tidak valid.');
            }
            $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }
        $bytes = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $bytes .= chr(bindec($byte));
            }
        }

        return $bytes;
    }
}
