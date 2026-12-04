<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Totp;
use Carbon\Carbon;
use Illuminate\Support\Facades\Hash;
use Laravel\Lumen\Testing\DatabaseMigrations;
use Tests\TestCase;

/** Anti brute force login: 5 gagal -> tunggu 2/3/4 menit (bertingkat). */
class LoginRateLimitTest extends TestCase
{
    use DatabaseMigrations;

    private const PASSWORD = 'rahasia123';
    private const ADMIN_LOGIN = '/api/v1/auth/admin/login';
    private const USER_LOGIN = '/api/v1/auth/login';

    private string $hash = '';

    protected function setUp(): void
    {
        parent::setUp();
        Hash::driver('bcrypt')->setRounds(4); // biaya rendah khusus tes
        $this->hash = Hash::make(self::PASSWORD);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ------------------------------------------------------------ helper

    private function makeUser(string $email = 'admin@test.id', string $peran = 'admin'): User
    {
        $user = new User();
        $user->nama = 'Uji';
        $user->email = $email;
        $user->password = $this->hash;
        $user->peran = $peran;
        $user->aktif = true;
        $user->save();

        return $user;
    }

    /** @return array{0:int,1:array,2:?string} [status, body, header Retry-After] */
    private function attempt(string $email, string $password, string $uri = self::ADMIN_LOGIN, string $ip = '127.0.0.1'): array
    {
        $this->call('POST', $uri, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => $ip], json_encode(['email' => $email, 'password' => $password]));
        $response = $this->response;

        return [$response->getStatusCode(), json_decode($response->getContent(), true) ?? [], $response->headers->get('Retry-After')];
    }

    private function gagal(int $times, string $email = 'admin@test.id', string $uri = self::ADMIN_LOGIN, string $ip = '127.0.0.1'): array
    {
        $last = [];
        for ($i = 0; $i < $times; $i++) {
            $last = $this->attempt($email, 'password-salah', $uri, $ip);
        }

        return $last;
    }

    private function advance(int $seconds): void
    {
        Carbon::setTestNow(Carbon::now()->addSeconds($seconds));
    }

    // ------------------------------------------------------------ aturan dasar

    public function test_empat_gagal_masih_401_dan_kelima_memicu_kunci_2_menit(): void
    {
        $this->makeUser();

        for ($i = 1; $i <= 4; $i++) {
            [$status, $body] = $this->attempt('admin@test.id', 'salah');
            $this->assertSame(401, $status, "percobaan ke-$i");
            $this->assertSame('Email atau password salah', $body['message']);
        }

        [$status, $body, $retry] = $this->attempt('admin@test.id', 'salah');

        $this->assertSame(429, $status);
        $this->assertSame(120, $body['retry_after']);
        $this->assertSame('120', $retry, 'header Retry-After standar');
        $this->assertStringContainsString('2 menit', $body['message']);
        $this->assertFalse($body['success']);
    }

    public function test_password_benar_saat_terkunci_tetap_ditolak_dan_tidak_dicek(): void
    {
        $this->makeUser();
        $this->gagal(5);

        [$status, $body] = $this->attempt('admin@test.id', self::PASSWORD);

        $this->assertSame(429, $status);
        $this->assertArrayNotHasKey('token', $body['data'] ?? []);
        $this->assertGreaterThan(0, $body['retry_after']);
    }

    public function test_sisa_waktu_berkurang_selama_menunggu(): void
    {
        $this->makeUser();
        $this->gagal(5);
        $this->advance(50);

        [, $body] = $this->attempt('admin@test.id', 'salah');

        $this->assertSame(70, $body['retry_after']); // 120 - 50
    }

    public function test_setelah_kunci_berakhir_login_normal_dan_hitungan_bersih(): void
    {
        $this->makeUser();
        $this->gagal(5);
        $this->advance(121);

        [$status, $body] = $this->attempt('admin@test.id', self::PASSWORD);

        $this->assertSame(200, $status);
        $this->assertNotEmpty($body['data']['token']);
        // hitungan & tingkat kunci dihapus oleh login berhasil: 4 gagal berikutnya belum mengunci
        for ($i = 0; $i < 4; $i++) {
            [$s] = $this->attempt('admin@test.id', 'salah');
            $this->assertSame(401, $s);
        }
    }

    public function test_lama_kunci_bertingkat_2_3_4_lalu_tetap_4_menit(): void
    {
        $this->makeUser();
        $expected = [120, 180, 240, 240, 240];

        foreach ($expected as $round => $seconds) {
            [$status, $body] = $this->gagal(5);
            $this->assertSame(429, $status, "kunci ke-" . ($round + 1));
            $this->assertSame($seconds, $body['retry_after'], "kunci ke-" . ($round + 1));
            $this->advance($seconds + 1);
        }
    }

    public function test_kegagalan_setelah_kunci_berakhir_dihitung_dari_nol_tetapi_tingkat_diingat(): void
    {
        $this->makeUser();
        $this->gagal(5);
        $this->advance(121);

        for ($i = 0; $i < 4; $i++) {
            [$s] = $this->attempt('admin@test.id', 'salah');
            $this->assertSame(401, $s, 'empat gagal pertama setelah kunci berakhir belum mengunci');
        }
        [$status, $body] = $this->attempt('admin@test.id', 'salah');

        $this->assertSame(429, $status);
        $this->assertSame(180, $body['retry_after'], 'kunci kedua = 3 menit');
    }

    public function test_login_berhasil_menyetel_ulang_hitungan_gagal(): void
    {
        $this->makeUser();
        $this->gagal(4);
        [$ok] = $this->attempt('admin@test.id', self::PASSWORD);
        $this->assertSame(200, $ok);

        for ($i = 0; $i < 4; $i++) {
            [$s] = $this->attempt('admin@test.id', 'salah');
            $this->assertSame(401, $s, 'hitungan harus mulai dari nol setelah login berhasil');
        }
    }

    public function test_kegagalan_lama_di_luar_jendela_15_menit_tidak_dihitung(): void
    {
        $this->makeUser();
        $this->gagal(4);
        $this->advance(901);

        [$status] = $this->attempt('admin@test.id', 'salah');

        $this->assertSame(401, $status, 'jendela hitung sudah lewat');
    }

    public function test_jendela_hitung_juga_berlaku_untuk_akun_yang_pernah_terkunci(): void
    {
        $this->makeUser();
        $this->gagal(5);          // kunci pertama (riwayat kunci diingat 1 jam)
        $this->advance(121);
        $this->gagal(4);          // 4 gagal baru, belum mengunci
        $this->advance(901);      // lewat 15 menit: 4 kegagalan tadi sudah kedaluwarsa

        [$status] = $this->attempt('admin@test.id', 'salah');

        $this->assertSame(401, $status, 'kegagalan yang tersebar > 15 menit tidak boleh digabung menjadi kunci');
    }

    // ------------------------------------------------------------ tidak membocorkan / tidak bisa dilewati

    public function test_email_tidak_terdaftar_diperlakukan_persis_sama(): void
    {
        for ($i = 1; $i <= 4; $i++) {
            [$status, $body] = $this->attempt('hantu@test.id', 'apa-saja');
            $this->assertSame(401, $status);
            $this->assertSame('Email atau password salah', $body['message'], 'pesan sama dengan email terdaftar');
        }
        [$status, $body] = $this->attempt('hantu@test.id', 'apa-saja');

        $this->assertSame(429, $status);
        $this->assertSame(120, $body['retry_after']);
    }

    public function test_endpoint_login_pelanggan_tidak_menjadi_jalan_pintas_dan_hitungannya_digabung(): void
    {
        $this->makeUser();
        $this->gagal(3, 'admin@test.id', self::ADMIN_LOGIN);
        $this->gagal(1, 'admin@test.id', self::USER_LOGIN);

        [$status, $body] = $this->attempt('admin@test.id', 'salah', self::USER_LOGIN);

        $this->assertSame(429, $status, '3 di admin + 2 di pelanggan = 5');
        // dan jalur admin ikut terkunci
        [$adminStatus] = $this->attempt('admin@test.id', self::PASSWORD, self::ADMIN_LOGIN);
        $this->assertSame(429, $adminStatus);
        $this->assertSame(120, $body['retry_after']);
    }

    public function test_email_tidak_peka_huruf_besar_kecil(): void
    {
        $this->makeUser();
        $this->gagal(2, 'admin@test.id');
        $this->gagal(2, 'ADMIN@Test.ID');

        [$status] = $this->attempt('Admin@test.id', 'salah');

        $this->assertSame(429, $status);
    }

    // ------------------------------------------------------------ cakupan kunci

    public function test_kunci_per_email_dan_ip_tidak_mengunci_admin_dari_ip_atau_email_lain(): void
    {
        $this->makeUser('admin@test.id');
        $this->makeUser('lain@test.id');
        $this->gagal(5, 'admin@test.id', self::ADMIN_LOGIN, '10.0.0.1'); // penyerang dari IP 1

        [$sameIp] = $this->attempt('admin@test.id', self::PASSWORD, self::ADMIN_LOGIN, '10.0.0.1');
        [$otherIp, $body] = $this->attempt('admin@test.id', self::PASSWORD, self::ADMIN_LOGIN, '10.0.0.2'); // admin sungguhan
        [$otherEmail] = $this->attempt('lain@test.id', self::PASSWORD, self::ADMIN_LOGIN, '10.0.0.1');

        $this->assertSame(429, $sameIp);
        $this->assertSame(200, $otherIp, 'admin sungguhan dari IP lain tidak boleh ikut terkunci');
        $this->assertNotEmpty($body['data']['token']);
        $this->assertSame(200, $otherEmail, 'email lain dari IP yang sama belum mencapai batas per-IP');
    }

    public function test_batas_per_ip_menahan_penebakan_banyak_akun(): void
    {
        for ($i = 1; $i <= 21; $i++) {
            $this->makeUser("u{$i}@test.id");
        }
        // 20 kegagalan ke 20 email berbeda dari satu IP (masing-masing hanya 1x -> batas per-email tidak tercapai)
        for ($i = 1; $i <= 20; $i++) {
            $this->attempt("u{$i}@test.id", 'salah', self::ADMIN_LOGIN, '10.0.0.9');
        }

        [$blocked, $body] = $this->attempt('u21@test.id', self::PASSWORD, self::ADMIN_LOGIN, '10.0.0.9');
        [$otherIp] = $this->attempt('u21@test.id', self::PASSWORD, self::ADMIN_LOGIN, '10.0.0.10');

        $this->assertSame(429, $blocked, 'IP itu terkunci walau email ke-21 belum pernah dicoba');
        $this->assertSame(120, $body['retry_after']);
        $this->assertSame(200, $otherIp);
    }

    // ------------------------------------------------------------ verifikasi 2FA

    public function test_kunci_2fa_juga_menyertakan_retry_after(): void
    {
        $user = $this->makeUser();
        // aktifkan 2FA langsung lewat service agar tes fokus
        $secret = Totp::generateSecret();
        $user->forceFill(['two_factor_enabled' => true, 'two_factor_secret' => app('encrypter')->encryptString($secret)])->save();
        $this->call('POST', self::ADMIN_LOGIN, [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['email' => 'admin@test.id', 'password' => self::PASSWORD]));
        $challenge = json_decode($this->response->getContent(), true)['data']['challenge_token'];

        $last = null;
        for ($i = 0; $i < 5; $i++) {
            $this->json('POST', '/api/v1/auth/admin/login/two-factor', ['challenge_token' => $challenge, 'code' => '000000']);
        }
        $this->json('POST', '/api/v1/auth/admin/login/two-factor', ['challenge_token' => $challenge, 'code' => Totp::code($secret, Totp::stepAt())]);
        $body = json_decode($this->response->getContent(), true);

        $this->assertSame(429, $this->response->getStatusCode());
        $this->assertGreaterThan(0, $body['retry_after']);
        $this->assertLessThanOrEqual(900, $body['retry_after']);
        $this->assertSame((string) $body['retry_after'], $this->response->headers->get('Retry-After'));
        unset($last);
    }

    public function test_health_menolak_cache_array_di_produksi_karena_limiter_tidak_berfungsi(): void
    {
        // env() membaca $_ENV/$_SERVER (putenv dinonaktifkan di Laravel)
        $backup = ['_ENV' => $_ENV, '_SERVER' => $_SERVER];
        $set = function (string $env, string $driver): void {
            foreach (['_ENV', '_SERVER'] as $bag) {
                $GLOBALS[$bag]['APP_ENV'] = $env;
                $GLOBALS[$bag]['CACHE_DRIVER'] = $driver;
            }
        };
        try {
            $set('production', 'array');
            $this->json('GET', '/health');
            $bad = $this->response->getStatusCode();

            $set('production', 'file');
            $this->json('GET', '/health');
            $good = $this->response->getStatusCode();

            $set('testing', 'array'); // di lingkungan tes array diperbolehkan
            $this->json('GET', '/health');
            $testing = $this->response->getStatusCode();
        } finally {
            $_ENV = $backup['_ENV'];
            $_SERVER = $backup['_SERVER'];
        }

        $this->assertSame(503, $bad);
        $this->assertSame(200, $good);
        $this->assertSame(200, $testing);
    }

    public function test_login_admin_dengan_2fa_tidak_terganggu_selama_password_benar(): void
    {
        $user = $this->makeUser();
        $user->forceFill(['two_factor_enabled' => true, 'two_factor_secret' => app('encrypter')->encryptString(Totp::generateSecret())])->save();

        [$status, $body] = $this->attempt('admin@test.id', self::PASSWORD);

        $this->assertSame(200, $status);
        $this->assertTrue($body['data']['two_factor_required']);
    }
}
