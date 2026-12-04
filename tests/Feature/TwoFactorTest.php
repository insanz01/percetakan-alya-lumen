<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Totp;
use App\Support\TwoFactorChallenge;
use Carbon\Carbon;
use Illuminate\Support\Facades\Hash;
use Laravel\Lumen\Testing\DatabaseMigrations;
use Tests\TestCase;

class TwoFactorTest extends TestCase
{
    use DatabaseMigrations;

    private const PASSWORD = 'rahasia123';

    protected function setUp(): void
    {
        parent::setUp();
        // bcrypt biaya rendah khusus tes (password & kode pemulihan di-hash belasan kali per kasus)
        Hash::driver('bcrypt')->setRounds(4);
    }

    // ------------------------------------------------------------ helper

    private function makeUser(string $peran = 'admin', ?string $email = null): User
    {
        $user = new User();
        $user->nama = ucfirst($peran);
        $user->email = $email ?? $peran . '@test.id';
        $user->password = Hash::make(self::PASSWORD);
        $user->peran = $peran;
        $user->aktif = true;
        $user->save();

        return $user;
    }

    /** @return array{0:int,1:array} */
    private function api(string $method, string $uri, array $data = [], ?string $token = null): array
    {
        $headers = $token ? ['Authorization' => 'Bearer ' . $token] : [];
        $this->json($method, '/api/v1' . $uri, $data, $headers);

        return [$this->response->getStatusCode(), json_decode($this->response->getContent(), true) ?? []];
    }

    private function loginAdmin(string $email): array
    {
        return $this->api('POST', '/auth/admin/login', ['email' => $email, 'password' => self::PASSWORD]);
    }

    private function tokenOf(User $user): string
    {
        [, $body] = $this->loginAdmin($user->email);

        return $body['data']['token'];
    }

    private function now(string $secret, int $offset = 0): string
    {
        return Totp::code($secret, Totp::stepAt() + $offset);
    }

    /** Aktifkan 2FA lewat API; mengembalikan [secret, recoveryCodes, accessToken]. */
    private function enrol(User $user): array
    {
        $token = $this->tokenOf($user);
        [, $setup] = $this->api('POST', '/auth/two-factor/setup', [], $token);
        $secret = $setup['data']['secret'];
        [$status, $body] = $this->api('POST', '/auth/two-factor/enable', ['code' => $this->now($secret)], $token);
        $this->assertSame(200, $status, json_encode($body));

        return [$secret, $body['data']['recovery_codes'], $token];
    }

    private function challengeFor(User $user): string
    {
        [$status, $body] = $this->loginAdmin($user->email);
        $this->assertSame(200, $status);
        $this->assertTrue($body['data']['two_factor_required']);
        $this->assertArrayNotHasKey('token', $body['data'], 'tanpa kode 2FA tidak boleh ada token akses');

        return $body['data']['challenge_token'];
    }

    // ------------------------------------------------------------ pendaftaran

    public function test_admin_tanpa_2fa_tetap_login_seperti_biasa(): void
    {
        $this->makeUser();
        [$status, $body] = $this->loginAdmin('admin@test.id');
        $this->assertSame(200, $status);
        $this->assertNotEmpty($body['data']['token']);
        $this->assertFalse($body['data']['user']['two_factor_enabled']);
    }

    public function test_setup_memberi_rahasia_dan_uri_tetapi_belum_mengaktifkan(): void
    {
        $user = $this->makeUser();
        [$status, $body] = $this->api('POST', '/auth/two-factor/setup', [], $this->tokenOf($user));

        $this->assertSame(200, $status);
        $this->assertSame(32, strlen($body['data']['secret']));
        $this->assertStringStartsWith('otpauth://totp/Alya%20Admin:admin%40test.id?secret=' . $body['data']['secret'], $body['data']['otpauth_uri']);
        $this->assertFalse((bool) $user->fresh()->two_factor_enabled);
        $this->assertNotSame($body['data']['secret'], $user->fresh()->getAttributes()['two_factor_secret'], 'rahasia harus terenkripsi di database');
        $this->assertStringNotContainsString($body['data']['secret'], $user->fresh()->getAttributes()['two_factor_secret']);
    }

    public function test_enable_dengan_kode_salah_ditolak_dan_dengan_kode_benar_mengaktifkan(): void
    {
        $user = $this->makeUser();
        $token = $this->tokenOf($user);
        [, $setup] = $this->api('POST', '/auth/two-factor/setup', [], $token);
        $secret = $setup['data']['secret'];

        [$bad] = $this->api('POST', '/auth/two-factor/enable', ['code' => '000000'], $token);
        $this->assertSame(422, $bad);
        $this->assertFalse((bool) $user->fresh()->two_factor_enabled);

        [$ok, $body] = $this->api('POST', '/auth/two-factor/enable', ['code' => $this->now($secret)], $token);
        $this->assertSame(200, $ok);
        $this->assertCount(8, $body['data']['recovery_codes']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{5}-[0-9a-f]{5}$/', $body['data']['recovery_codes'][0]);
        $this->assertTrue((bool) $user->fresh()->two_factor_enabled);
    }

    public function test_enable_tanpa_setup_ditolak_dan_setup_ulang_saat_aktif_ditolak(): void
    {
        $user = $this->makeUser();
        $token = $this->tokenOf($user);
        [$status] = $this->api('POST', '/auth/two-factor/enable', ['code' => '123456'], $token);
        $this->assertSame(409, $status);

        $this->enrol($user);
        [$again] = $this->api('POST', '/auth/two-factor/setup', [], $this->tokenOf2($user));
        $this->assertSame(409, $again);
    }

    /** Setelah 2FA aktif, login butuh kode: ambil token lewat alur dua langkah. */
    private function tokenOf2(User $user): string
    {
        $secret = $this->secretOf($user);
        [, $body] = $this->api('POST', '/auth/admin/login/two-factor', ['challenge_token' => $this->challengeFor($user), 'code' => $this->now($secret, 1)]);

        return $body['data']['token'];
    }

    private function secretOf(User $user): string
    {
        return app('encrypter')->decryptString($user->fresh()->two_factor_secret);
    }

    public function test_hanya_admin_yang_boleh_mengatur_2fa(): void
    {
        $customer = $this->makeUser('customer', 'cust@test.id');
        [$status, $body] = $this->api('POST', '/auth/login', ['email' => 'cust@test.id', 'password' => self::PASSWORD]);
        [$s] = $this->api('POST', '/auth/two-factor/setup', [], $body['data']['token']);
        $this->assertSame(403, $s);
        $this->assertSame(200, $status);
        $this->assertFalse((bool) $customer->fresh()->two_factor_enabled);
    }

    public function test_rahasia_dan_kode_pemulihan_tidak_pernah_bocor_di_json_user(): void
    {
        $user = $this->makeUser();
        [$secret, $codes, $token] = $this->enrol($user);

        [, $me] = $this->api('GET', '/auth/me', [], $token);
        $json = json_encode($me);
        $this->assertTrue($me['data']['two_factor_enabled']);
        foreach (['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_step', 'two_factor_failed_attempts', 'two_factor_locked_until'] as $key) {
            $this->assertStringNotContainsString($key, $json);
        }
        $this->assertStringNotContainsString($secret, $json);
        $this->assertStringNotContainsString($codes[0], $json);
    }

    // ------------------------------------------------------------ login dua langkah

    public function test_login_admin_dengan_2fa_meminta_kode_dan_menukar_tantangan_dengan_token(): void
    {
        $user = $this->makeUser();
        [$secret] = $this->enrol($user);

        $challenge = $this->challengeFor($user);
        [$status, $body] = $this->api('POST', '/auth/admin/login/two-factor', ['challenge_token' => $challenge, 'code' => $this->now($secret, 1)]);

        $this->assertSame(200, $status, json_encode($body));
        $this->assertNotEmpty($body['data']['token']);
        $this->assertSame('admin@test.id', $body['data']['user']['email']);
        [$stats] = $this->api('GET', '/admin/dashboard/stats', [], $body['data']['token']);
        $this->assertSame(200, $stats, 'token hasil 2FA harus berfungsi di API admin');
    }

    public function test_password_salah_tidak_pernah_menghasilkan_tantangan(): void
    {
        $user = $this->makeUser();
        $this->enrol($user);
        [$status, $body] = $this->api('POST', '/auth/admin/login', ['email' => 'admin@test.id', 'password' => 'salah-salah']);
        $this->assertSame(401, $status);
        $this->assertArrayNotHasKey('data', $body);
    }

    public function test_kode_dengan_spasi_seperti_ditampilkan_aplikasi_diterima(): void
    {
        $user = $this->makeUser();
        [$secret] = $this->enrol($user);
        $code = $this->now($secret, 1);
        $spaced = ' ' . substr($code, 0, 3) . ' ' . substr($code, 3) . ' '; // "123 456"

        [$status] = $this->api('POST', '/auth/admin/login/two-factor', ['challenge_token' => $this->challengeFor($user), 'code' => $spaced]);

        $this->assertSame(200, $status);
    }

    public function test_kode_salah_ditolak(): void
    {
        $user = $this->makeUser();
        $this->enrol($user);
        [$status, $body] = $this->api('POST', '/auth/admin/login/two-factor', ['challenge_token' => $this->challengeFor($user), 'code' => '000000']);
        $this->assertSame(422, $status);
        $this->assertArrayNotHasKey('token', $body['data'] ?? []);
    }

    public function test_kode_yang_sudah_dipakai_tidak_bisa_dipakai_ulang(): void
    {
        $user = $this->makeUser();
        [$secret] = $this->enrol($user);
        $code = $this->now($secret, 1); // langkah di depan enable agar sah dan belum terpakai

        [$first] = $this->api('POST', '/auth/admin/login/two-factor', ['challenge_token' => $this->challengeFor($user), 'code' => $code]);
        [$replay] = $this->api('POST', '/auth/admin/login/two-factor', ['challenge_token' => $this->challengeFor($user), 'code' => $code]);

        $this->assertSame(200, $first);
        $this->assertSame(422, $replay, 'kode yang sama tidak boleh berlaku dua kali');
    }

    public function test_token_tantangan_tidak_bisa_dipakai_sebagai_token_akses(): void
    {
        $user = $this->makeUser();
        $this->enrol($user);
        $challenge = $this->challengeFor($user);

        [$status] = $this->api('GET', '/admin/dashboard/stats', [], $challenge);
        $this->assertSame(401, $status, 'tantangan tidak boleh melewati middleware auth');
    }

    public function test_token_akses_biasa_tidak_diterima_sebagai_tantangan(): void
    {
        $this->makeUser();
        $user = User::first();
        $access = $this->tokenOf($user); // 2FA belum aktif -> token akses
        [$status] = $this->api('POST', '/auth/admin/login/two-factor', ['challenge_token' => $access, 'code' => '123456']);
        $this->assertSame(401, $status);
    }

    public function test_tantangan_kedaluwarsa_ditolak(): void
    {
        $user = $this->makeUser();
        [$secret] = $this->enrol($user);
        $challenge = $this->challengeFor($user);

        \Firebase\JWT\JWT::$timestamp = time() + 360; // library JWT memakai time(), bukan Carbon: majukan jam 6 menit
        try {
            [$status] = $this->api('POST', '/auth/admin/login/two-factor', ['challenge_token' => $challenge, 'code' => $this->now($secret, 1)]);
        } finally {
            \Firebase\JWT\JWT::$timestamp = null;
        }

        $this->assertSame(401, $status);
    }

    public function test_tantangan_untuk_akun_tanpa_2fa_atau_nonaktif_ditolak(): void
    {
        $user = $this->makeUser();
        $challenge = TwoFactorChallenge::issue($user->id); // dibuat manual untuk akun tanpa 2FA
        [$status] = $this->api('POST', '/auth/admin/login/two-factor', ['challenge_token' => $challenge, 'code' => '123456']);
        $this->assertSame(401, $status);
    }

    public function test_login_pelanggan_tidak_bisa_dipakai_untuk_melewati_2fa(): void
    {
        $user = $this->makeUser();
        $this->enrol($user);

        [$status, $body] = $this->api('POST', '/auth/login', ['email' => 'admin@test.id', 'password' => self::PASSWORD]);

        $this->assertSame(403, $status);
        $this->assertArrayNotHasKey('token', $body['data'] ?? []);
    }

    // ------------------------------------------------------------ pembatasan percobaan

    public function test_lima_kode_salah_mengunci_akun_sementara_walau_kode_berikutnya_benar(): void
    {
        $user = $this->makeUser();
        [$secret] = $this->enrol($user);
        $challenge = $this->challengeFor($user);

        for ($i = 0; $i < 5; $i++) {
            [$s] = $this->api('POST', '/auth/admin/login/two-factor', ['challenge_token' => $challenge, 'code' => '000000']);
            $this->assertSame(422, $s);
        }
        [$locked, $body] = $this->api('POST', '/auth/admin/login/two-factor', ['challenge_token' => $challenge, 'code' => $this->now($secret, 1)]);

        $this->assertSame(429, $locked);
        $this->assertStringContainsString('Terlalu banyak percobaan', $body['message']);

        // setelah masa kunci lewat, kode benar diterima lagi
        $user->fresh()->forceFill(['two_factor_locked_until' => Carbon::now()->subMinute()])->save();
        [$after] = $this->api('POST', '/auth/admin/login/two-factor', ['challenge_token' => $challenge, 'code' => $this->now($secret, 1)]);
        $this->assertSame(200, $after);
    }

    public function test_login_berhasil_menyetel_ulang_penghitung_gagal(): void
    {
        $user = $this->makeUser();
        [$secret] = $this->enrol($user);
        $challenge = $this->challengeFor($user);
        for ($i = 0; $i < 4; $i++) {
            $this->api('POST', '/auth/admin/login/two-factor', ['challenge_token' => $challenge, 'code' => '000000']);
        }
        [$ok] = $this->api('POST', '/auth/admin/login/two-factor', ['challenge_token' => $challenge, 'code' => $this->now($secret, 1)]);
        $this->assertSame(200, $ok);
        $this->assertSame(0, (int) $user->fresh()->two_factor_failed_attempts);
    }

    // ------------------------------------------------------------ kode pemulihan

    public function test_kode_pemulihan_dapat_dipakai_login_satu_kali_saja(): void
    {
        $user = $this->makeUser();
        [, $codes] = $this->enrol($user);

        [$first, $body] = $this->api('POST', '/auth/admin/login/two-factor', ['challenge_token' => $this->challengeFor($user), 'code' => strtoupper($codes[0])]);
        [$again] = $this->api('POST', '/auth/admin/login/two-factor', ['challenge_token' => $this->challengeFor($user), 'code' => $codes[0]]);
        [$other] = $this->api('POST', '/auth/admin/login/two-factor', ['challenge_token' => $this->challengeFor($user), 'code' => $codes[1]]);

        $this->assertSame(200, $first, json_encode($body));
        $this->assertSame(422, $again, 'kode pemulihan sekali pakai');
        $this->assertSame(200, $other, 'kode pemulihan lain tetap berlaku');
        $this->assertCount(6, json_decode($user->fresh()->two_factor_recovery_codes, true));
    }

    public function test_kode_pemulihan_disimpan_sebagai_hash(): void
    {
        $user = $this->makeUser();
        [, $codes] = $this->enrol($user);
        $stored = $user->fresh()->two_factor_recovery_codes;
        foreach ($codes as $code) {
            $this->assertStringNotContainsString(str_replace('-', '', $code), $stored);
        }
    }

    public function test_buat_ulang_kode_pemulihan_membuat_kode_lama_hangus(): void
    {
        $user = $this->makeUser();
        [$secret, $old, $token] = $this->enrol($user);

        [$status, $body] = $this->api('POST', '/auth/two-factor/recovery-codes', ['password' => self::PASSWORD, 'code' => $this->now($secret, 1)], $token);
        $this->assertSame(200, $status, json_encode($body));
        $this->assertCount(8, $body['data']['recovery_codes']);

        [$oldTry] = $this->api('POST', '/auth/admin/login/two-factor', ['challenge_token' => $this->challengeFor($user), 'code' => $old[0]]);
        [$newTry] = $this->api('POST', '/auth/admin/login/two-factor', ['challenge_token' => $this->challengeFor($user), 'code' => $body['data']['recovery_codes'][0]]);
        $this->assertSame(422, $oldTry);
        $this->assertSame(200, $newTry);
    }

    // ------------------------------------------------------------ menonaktifkan & reset

    public function test_nonaktifkan_butuh_password_dan_kode(): void
    {
        $user = $this->makeUser();
        [$secret, , $token] = $this->enrol($user);

        [$noPass] = $this->api('POST', '/auth/two-factor/disable', ['password' => 'salah-salah', 'code' => $this->now($secret, 1)], $token);
        [$noCode] = $this->api('POST', '/auth/two-factor/disable', ['password' => self::PASSWORD, 'code' => '000000'], $token);
        $this->assertSame(422, $noPass);
        $this->assertSame(422, $noCode);
        $this->assertTrue((bool) $user->fresh()->two_factor_enabled);

        [$ok] = $this->api('POST', '/auth/two-factor/disable', ['password' => self::PASSWORD, 'code' => $this->now($secret, 1)], $token);
        $this->assertSame(200, $ok);
        $fresh = $user->fresh();
        $this->assertFalse((bool) $fresh->two_factor_enabled);
        $this->assertNull($fresh->two_factor_secret);
        $this->assertNull($fresh->two_factor_recovery_codes);
        [, $login] = $this->loginAdmin('admin@test.id');
        $this->assertNotEmpty($login['data']['token'] ?? null, 'setelah dimatikan login kembali normal');
    }

    public function test_super_admin_dapat_mereset_2fa_admin_lain_tetapi_admin_biasa_tidak(): void
    {
        $super = $this->makeUser('super_admin');
        $staff = $this->makeUser('admin', 'staff@test.id');
        $this->enrol($staff);
        $superToken = $this->tokenOf($super);

        [$self] = $this->api('POST', "/admin/customers/{$super->id}/two-factor/reset", [], $superToken);
        $this->assertSame(422, $self, 'akun sendiri tidak lewat jalur ini');

        [$ok] = $this->api('POST', "/admin/customers/{$staff->id}/two-factor/reset", [], $superToken);
        $this->assertSame(200, $ok);
        $this->assertFalse((bool) $staff->fresh()->two_factor_enabled);

        // admin biasa tidak boleh mereset siapa pun
        $other = $this->makeUser('admin', 'other@test.id');
        $this->enrol($staff);
        $otherToken = $this->tokenOf($other);
        [$denied] = $this->api('POST', "/admin/customers/{$staff->id}/two-factor/reset", [], $otherToken);
        $this->assertSame(403, $denied);
        $this->assertTrue((bool) $staff->fresh()->two_factor_enabled);
    }

    public function test_perintah_cli_mereset_2fa(): void
    {
        $user = $this->makeUser();
        $this->enrol($user);

        $this->assertSame(0, $this->artisan('admin:2fa-reset', ['email' => 'admin@test.id']));
        $this->assertFalse((bool) $user->fresh()->two_factor_enabled);
    }

    // ------------------------------------------------------------ celah terkait

    public function test_reset_password_publik_tidak_boleh_menyentuh_akun_admin(): void
    {
        $this->makeUser();
        [$status] = $this->api('POST', '/auth/reset-password', ['email' => 'admin@test.id', 'password' => 'peretas123', 'password_confirmation' => 'peretas123']);
        $this->assertSame(403, $status);
        $this->assertTrue(Hash::check(self::PASSWORD, User::first()->password), 'password admin tidak boleh berubah');
    }
}
