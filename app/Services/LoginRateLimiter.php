<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Pembatas percobaan login (anti brute force).
 *
 *  - 5 kali gagal autentikasi (email/password tidak cocok) untuk kombinasi email + IP -> terkunci.
 *  - Lama kunci bertingkat: 2, lalu 3, lalu 4 menit (maks. 4) bila terkunci berulang dalam 1 jam.
 *  - Pembatas kedua per IP (20 kegagalan lintas email) menahan penebakan banyak akun dari satu sumber.
 *  - Berhasil login menghapus hitungan gagal email+IP tersebut.
 *
 * Kunci memuat email (huruf kecil) + IP, sehingga penyerang dari IP lain tidak bisa mengunci admin sungguhan.
 * Email yang tidak terdaftar dihitung sama seperti yang terdaftar (tidak membocorkan keberadaan akun).
 * Status disimpan di cache (CACHE_DRIVER); gunakan driver yang dibagi bila server lebih dari satu.
 */
class LoginRateLimiter
{
    public const MAX_ATTEMPTS = 5;
    public const IP_MAX_ATTEMPTS = 20;
    /** Gagal dihitung dalam jendela ini sejak kegagalan pertama. */
    public const WINDOW_SECONDS = 900;
    /** Riwayat kunci (untuk tingkat durasi) diingat selama ini setelah kunci berakhir. */
    public const STRIKE_MEMORY_SECONDS = 3600;
    /** Menit kunci per tingkat; tingkat terakhir dipakai seterusnya. */
    public const LOCK_MINUTES = [2, 3, 4];

    /** Sisa detik terkunci untuk email+IP ini (0 bila boleh mencoba). */
    public function retryAfter(string $email, string $ip): int
    {
        return max($this->remaining($this->emailKey($email, $ip)), $this->remaining($this->ipKey($ip)));
    }

    /**
     * Catat satu kegagalan autentikasi.
     *
     * @return int detik kunci bila kegagalan ini memicu kunci, selain itu 0
     */
    public function registerFailure(string $email, string $ip): int
    {
        return max(
            $this->hit($this->emailKey($email, $ip), self::MAX_ATTEMPTS),
            $this->hit($this->ipKey($ip), self::IP_MAX_ATTEMPTS)
        );
    }

    /** Login berhasil: hapus hitungan & riwayat kunci untuk email+IP (hitungan per-IP sengaja dibiarkan). */
    public function clear(string $email, string $ip): void
    {
        Cache::forget($this->emailKey($email, $ip));
    }

    // ---------------------------------------------------------------- internal

    private function hit(string $key, int $max): int
    {
        $now = Carbon::now()->timestamp;
        $state = Cache::get($key) ?: ['attempts' => 0, 'window_start' => $now, 'strikes' => 0, 'locked_until' => 0];

        // Kegagalan lama di luar jendela tidak ikut dihitung
        if ($now - $state['window_start'] > self::WINDOW_SECONDS) {
            $state['attempts'] = 0;
            $state['window_start'] = $now;
        }

        $state['attempts']++;

        if ($state['attempts'] >= $max) {
            $minutes = self::LOCK_MINUTES[min($state['strikes'], count(self::LOCK_MINUTES) - 1)];
            $state['strikes']++;
            $state['attempts'] = 0;
            $state['window_start'] = $now;
            $state['locked_until'] = $now + $minutes * 60;
            Cache::put($key, $state, $minutes * 60 + self::STRIKE_MEMORY_SECONDS);

            return $minutes * 60;
        }

        Cache::put($key, $state, self::WINDOW_SECONDS + ($state['strikes'] > 0 ? self::STRIKE_MEMORY_SECONDS : 0));

        return 0;
    }

    private function remaining(string $key): int
    {
        $state = Cache::get($key);

        return $state ? max(0, $state['locked_until'] - Carbon::now()->timestamp) : 0;
    }

    private function emailKey(string $email, string $ip): string
    {
        return 'login-throttle:' . sha1(strtolower(trim($email)) . '|' . $ip);
    }

    private function ipKey(string $ip): string
    {
        return 'login-throttle-ip:' . sha1($ip);
    }
}
