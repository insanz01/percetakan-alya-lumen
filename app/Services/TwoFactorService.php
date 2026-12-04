<?php

namespace App\Services;

use App\Models\User;
use App\Support\Totp;
use App\Support\TwoFactorException;
use Carbon\Carbon;
use Illuminate\Support\Facades\Hash;

/**
 * Seluruh aturan verifikasi dua langkah (TOTP + kode pemulihan) ada di sini,
 * terpisah dari controller (HTTP) dan dari Totp (matematika).
 */
class TwoFactorService
{
    public const ISSUER = 'Alya Admin';
    public const MAX_ATTEMPTS = 5;
    public const LOCK_MINUTES = 15;
    public const RECOVERY_CODE_COUNT = 8;

    /** Nilai contoh APP_KEY yang tertulis di repo/.env.example lama: tidak boleh dipakai di produksi. */
    private const KNOWN_APP_KEYS = ['base64:T6jN0PqZCu+JTAqV5CtHsDb3A3gVqYrIB9OzMJdHJvY='];

    /**
     * Langkah 1 pendaftaran: buat rahasia baru (belum aktif) untuk dipindai ke aplikasi authenticator.
     * Memanggil ulang membuat rahasia baru (pendaftaran yang belum selesai ditimpa).
     *
     * @return array{secret:string, otpauth_uri:string}
     */
    public function beginSetup(User $user): array
    {
        $this->assertAdmin($user);
        if ($user->two_factor_enabled) {
            throw new TwoFactorException('Verifikasi dua langkah sudah aktif.', 409);
        }

        $secret = Totp::generateSecret();
        $user->two_factor_secret = $this->encrypt($secret);
        $user->two_factor_recovery_codes = null;
        $user->two_factor_last_step = null;
        $user->save();

        return ['secret' => $secret, 'otpauth_uri' => Totp::uri($secret, $user->email, self::ISSUER)];
    }

    /**
     * Langkah 2: konfirmasi dengan kode pertama dari aplikasi. Mengaktifkan 2FA dan mengembalikan
     * kode pemulihan (teks asli HANYA ditampilkan sekali).
     *
     * @return string[]
     */
    public function enable(User $user, string $code): array
    {
        $this->assertAdmin($user);
        $this->assertNotLocked($user);
        if ($user->two_factor_enabled) {
            throw new TwoFactorException('Verifikasi dua langkah sudah aktif.', 409);
        }
        if (!$user->two_factor_secret) {
            throw new TwoFactorException('Mulai pengaturan verifikasi dua langkah terlebih dahulu.', 409);
        }

        $step = Totp::verify($this->secretOf($user), $this->compact($code));
        if ($step === null) {
            $this->registerFailure($user);
            throw new TwoFactorException('Kode verifikasi tidak valid.', 422);
        }

        $plain = $this->newRecoveryCodes($user);
        $user->two_factor_enabled = true;
        $user->two_factor_confirmed_at = Carbon::now();
        $user->two_factor_last_step = $step;
        $this->clearFailures($user);
        $user->save();

        return $plain;
    }

    /**
     * Verifikasi kode saat login: 6 digit TOTP atau kode pemulihan (sekali pakai).
     * Kegagalan beruntun mengunci akun sementara.
     *
     * @throws TwoFactorException 422 kode salah, 429 sedang terkunci
     */
    public function verifyLogin(User $user, string $input): void
    {
        $this->assertNotLocked($user);

        if (!$this->consumeCode($user, $input)) {
            $this->registerFailure($user);
            throw new TwoFactorException('Kode verifikasi tidak valid.', 422);
        }

        $this->clearFailures($user);
        $user->save();
    }

    /** Matikan 2FA sendiri: wajib password + kode saat ini. */
    public function disable(User $user, string $password, string $code): void
    {
        $this->assertReauthenticated($user, $password, $code);
        $this->wipe($user);
    }

    /** Buat ulang kode pemulihan (yang lama hangus): wajib password + kode saat ini. @return string[] */
    public function regenerateRecoveryCodes(User $user, string $password, string $code): array
    {
        $this->assertReauthenticated($user, $password, $code);
        $plain = $this->newRecoveryCodes($user);
        $user->save();

        return $plain;
    }

    /** Pemulihan oleh super admin / CLI saat perangkat hilang: nonaktifkan tanpa kode. */
    public function reset(User $user): void
    {
        $this->wipe($user);
    }

    // ---------------------------------------------------------------- internal

    private function assertAdmin(User $user): void
    {
        if (!$user->isAdmin()) {
            throw new TwoFactorException('Verifikasi dua langkah hanya tersedia untuk akun admin.', 403);
        }
    }

    private function assertReauthenticated(User $user, string $password, string $code): void
    {
        if (!$user->two_factor_enabled) {
            throw new TwoFactorException('Verifikasi dua langkah belum aktif.', 409);
        }
        $this->assertNotLocked($user);

        if (!Hash::check($password, $user->password)) {
            $this->registerFailure($user);
            throw new TwoFactorException('Password salah.', 422);
        }
        if (!$this->consumeCode($user, $code)) {
            $this->registerFailure($user);
            throw new TwoFactorException('Kode verifikasi tidak valid.', 422);
        }
        $this->clearFailures($user);
        $user->save();
    }

    /** Cocokkan TOTP (anti pakai-ulang) atau kode pemulihan (dihapus setelah dipakai). Tidak menyimpan perubahan. */
    private function consumeCode(User $user, string $input): bool
    {
        $input = trim($input);
        $digits = $this->compact($input); // aplikasi authenticator menampilkan "123 456": spasi diabaikan

        if (preg_match('/^\d{6}$/', $digits)) {
            $step = Totp::verify($this->secretOf($user), $digits, $user->two_factor_last_step);
            if ($step === null) {
                return false;
            }
            $user->two_factor_last_step = $step;

            return true;
        }

        $normalized = strtolower(str_replace([' ', '-'], '', $input));
        $hashes = json_decode($user->two_factor_recovery_codes ?: '[]', true) ?: [];
        foreach ($hashes as $i => $hash) {
            if ($normalized !== '' && Hash::check($normalized, $hash)) {
                unset($hashes[$i]);
                $user->two_factor_recovery_codes = json_encode(array_values($hashes));

                return true;
            }
        }

        return false;
    }

    /** @return string[] kode asli berformat xxxxx-xxxxx; yang disimpan hanya hash-nya */
    private function newRecoveryCodes(User $user): array
    {
        $plain = [];
        $hashes = [];
        for ($i = 0; $i < self::RECOVERY_CODE_COUNT; $i++) {
            $raw = strtolower(substr(bin2hex(random_bytes(6)), 0, 10));
            $plain[] = substr($raw, 0, 5) . '-' . substr($raw, 5);
            $hashes[] = Hash::make($raw);
        }
        $user->two_factor_recovery_codes = json_encode($hashes);

        return $plain;
    }

    /** Buang semua spasi/pemisah kosong dari kode yang diketik atau ditempel. */
    private function compact(string $code): string
    {
        return preg_replace('/\s+/', '', $code) ?? '';
    }

    private function wipe(User $user): void
    {
        $user->two_factor_enabled = false;
        $user->two_factor_secret = null;
        $user->two_factor_recovery_codes = null;
        $user->two_factor_confirmed_at = null;
        $user->two_factor_last_step = null;
        $this->clearFailures($user);
        $user->save();
    }

    private function assertNotLocked(User $user): void
    {
        $until = $user->two_factor_locked_until;
        if ($until && Carbon::now()->lt($until)) {
            $seconds = max(1, (int) Carbon::now()->diffInSeconds($until, false));
            $minutes = (int) ceil($seconds / 60);
            throw new TwoFactorException("Terlalu banyak percobaan. Coba lagi dalam {$minutes} menit.", 429, $seconds);
        }
    }

    private function registerFailure(User $user): void
    {
        $user->two_factor_failed_attempts = (int) $user->two_factor_failed_attempts + 1;
        if ($user->two_factor_failed_attempts >= self::MAX_ATTEMPTS) {
            $user->two_factor_locked_until = Carbon::now()->addMinutes(self::LOCK_MINUTES);
            $user->two_factor_failed_attempts = 0;
        }
        $user->save();
    }

    private function clearFailures(User $user): void
    {
        $user->two_factor_failed_attempts = 0;
        $user->two_factor_locked_until = null;
    }

    private function secretOf(User $user): string
    {
        return $this->crypter()->decryptString($user->two_factor_secret);
    }

    private function encrypt(string $secret): string
    {
        return $this->crypter()->encryptString($secret);
    }

    /** Enkripsi memakai APP_KEY; di luar local/testing, kunci contoh dari repo ditolak. */
    private function crypter()
    {
        $key = (string) env('APP_KEY', '');
        $relaxed = in_array(env('APP_ENV', 'production'), ['local', 'testing'], true);
        if ($key === '' || (!$relaxed && in_array($key, self::KNOWN_APP_KEYS, true))) {
            throw new \RuntimeException(
                'APP_KEY belum diisi dengan aman. Buat kunci: php -r "echo \'base64:\'.base64_encode(random_bytes(32)), PHP_EOL;"'
            );
        }

        return app('encrypter');
    }
}
