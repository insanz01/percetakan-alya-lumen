<?php

namespace App\Support;

use RuntimeException;

/**
 * Sumber tunggal rahasia penandatangan JWT.
 *
 * Tidak ada rahasia bawaan di kode: tanpa JWT_SECRET yang aman, siapa pun yang tahu
 * rahasia bawaan (tertulis di repo) bisa memalsukan token dan masuk sebagai user mana pun.
 *
 * Aturan:
 *  - kosong/tidak ada            -> selalu ditolak
 *  - rahasia contoh atau < 32 karakter -> ditolak, kecuali APP_ENV = local/testing
 */
class JwtSecret
{
    /** Nilai contoh yang pernah/masih tertulis di repo & dokumentasi. */
    private const KNOWN_PLACEHOLDERS = [
        'your-secret-key',
        'your-super-secret-jwt-key',
        'your-super-secret-jwt-key-change-this-in-production',
    ];

    /**
     * @return string rahasia yang valid
     * @throws RuntimeException bila belum dikonfigurasi dengan aman
     */
    public static function get(): string
    {
        $secret = (string) env('JWT_SECRET', '');

        if ($secret === '') {
            throw new RuntimeException(self::message('JWT_SECRET belum diisi di file .env.'));
        }

        $relaxed = in_array(env('APP_ENV', 'production'), ['local', 'testing'], true);
        if (!$relaxed && (strlen($secret) < 32 || in_array($secret, self::KNOWN_PLACEHOLDERS, true))) {
            throw new RuntimeException(self::message('JWT_SECRET masih nilai contoh atau terlalu pendek (minimal 32 karakter).'));
        }

        return $secret;
    }

    private static function message(string $reason): string
    {
        return $reason . ' Buat rahasia acak: php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"';
    }
}
