<?php

namespace App\Support;

use Carbon\Carbon;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;

/**
 * Token tantangan: bukti singkat (5 menit) bahwa password sudah benar dan tinggal kode 2FA.
 *
 * Ditandatangani dengan kunci TURUNAN yang berbeda dari token akses. Akibatnya token ini
 * TIDAK PERNAH diterima middleware Authenticate sebagai token login (mencegah bypass 2FA).
 */
class TwoFactorChallenge
{
    private const TTL_SECONDS = 300;
    private const PURPOSE = '2fa_challenge';

    public static function issue(string $userId): string
    {
        $now = Carbon::now()->timestamp;

        return JWT::encode([
            'purpose' => self::PURPOSE,
            'sub' => $userId,
            'iat' => $now,
            'exp' => $now + self::TTL_SECONDS,
        ], self::key(), 'HS256');
    }

    /** @throws TwoFactorException bila token tidak valid/kedaluwarsa */
    public static function userId(string $token): string
    {
        try {
            $payload = JWT::decode($token, new Key(self::key(), 'HS256'));
        } catch (\Exception $e) {
            throw new TwoFactorException('Sesi verifikasi sudah berakhir. Silakan login ulang.', 401);
        }

        if (($payload->purpose ?? null) !== self::PURPOSE || empty($payload->sub)) {
            throw new TwoFactorException('Sesi verifikasi tidak valid.', 401);
        }

        return (string) $payload->sub;
    }

    private static function key(): string
    {
        return hash_hmac('sha256', '2fa-challenge', JwtSecret::get());
    }
}
