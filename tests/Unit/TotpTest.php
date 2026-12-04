<?php

namespace Tests\Unit;

use App\Support\Totp;
use PHPUnit\Framework\TestCase;

class TotpTest extends TestCase
{
    /** Rahasia uji resmi RFC 6238 (ASCII "12345678901234567890", HMAC-SHA1). */
    private function rfcSecret(): string
    {
        return Totp::base32Encode('12345678901234567890');
    }

    public function test_cocok_dengan_vektor_uji_rfc_6238(): void
    {
        $vectors = [59 => '94287082', 1111111109 => '07081804', 1111111111 => '14050471',
                    1234567890 => '89005924', 2000000000 => '69279037', 20000000000 => '65353130'];

        foreach ($vectors as $time => $expected) {
            $this->assertSame($expected, Totp::code($this->rfcSecret(), Totp::stepAt($time), 8), "t=$time");
        }
    }

    public function test_kode_6_digit_adalah_6_digit_terakhir_dari_kode_8_digit(): void
    {
        $this->assertSame('287082', Totp::code($this->rfcSecret(), Totp::stepAt(59)));
    }

    public function test_base32_bolak_balik_dan_menolak_karakter_tidak_valid(): void
    {
        $raw = "halo dunia\x00\xff\x10";
        $this->assertSame($raw, Totp::base32Decode(Totp::base32Encode($raw)));
        $this->assertSame(32, strlen(Totp::generateSecret()));
        $this->expectException(\InvalidArgumentException::class);
        Totp::base32Decode('ABC1!');
    }

    public function test_verifikasi_menerima_toleransi_satu_langkah_tetapi_tidak_lebih(): void
    {
        $secret = $this->rfcSecret();
        $now = 1_700_000_000;
        $step = Totp::stepAt($now);

        $this->assertSame($step, Totp::verify($secret, Totp::code($secret, $step), null, 1, $now));
        $this->assertSame($step - 1, Totp::verify($secret, Totp::code($secret, $step - 1), null, 1, $now));
        $this->assertSame($step + 1, Totp::verify($secret, Totp::code($secret, $step + 1), null, 1, $now));
        $this->assertNull(Totp::verify($secret, Totp::code($secret, $step - 2), null, 1, $now));
        $this->assertNull(Totp::verify($secret, Totp::code($secret, $step + 2), null, 1, $now));
    }

    public function test_kode_yang_sudah_dipakai_tidak_bisa_dipakai_ulang(): void
    {
        $secret = $this->rfcSecret();
        $now = 1_700_000_000;
        $step = Totp::stepAt($now);
        $code = Totp::code($secret, $step);

        $this->assertSame($step, Totp::verify($secret, $code, null, 1, $now));
        $this->assertNull(Totp::verify($secret, $code, $step, 1, $now), 'kode langkah yang sama harus ditolak setelah dipakai');
        $this->assertSame($step + 1, Totp::verify($secret, Totp::code($secret, $step + 1), $step, 1, $now), 'langkah berikutnya tetap sah');
    }

    public function test_format_kode_tidak_valid_ditolak_tanpa_error(): void
    {
        $secret = $this->rfcSecret();
        foreach (['', '12345', '1234567', 'abcdef', '12 3456', '١٢٣٤٥٦'] as $bad) {
            $this->assertNull(Totp::verify($secret, $bad), "'$bad'");
        }
    }

    public function test_uri_otpauth_memuat_issuer_akun_dan_parameter(): void
    {
        $uri = Totp::uri('ABCDEFGH', 'admin@printmaster.id', 'Alya Admin');
        $this->assertSame('otpauth://totp/Alya%20Admin:admin%40printmaster.id?secret=ABCDEFGH&issuer=Alya%20Admin&algorithm=SHA1&digits=6&period=30', $uri);
    }
}
