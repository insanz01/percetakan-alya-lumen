<?php

namespace Tests\Feature;

/** Login toko (/auth/login) hanya untuk pelanggan; staf masuk lewat /auth/admin/login. */
class StoreLoginTest extends StockTestCase
{
    public function test_pelanggan_dapat_masuk_lewat_login_toko(): void
    {
        $this->makeUser('customer', 'cust@test.id');

        [$status, $body] = $this->api('POST', '/auth/login', ['email' => 'cust@test.id', 'password' => self::PASSWORD]);

        $this->assertSame(200, $status);
        $this->assertNotEmpty($body['data']['token']);
    }

    public function test_staf_ditolak_di_login_toko_dan_tidak_menerima_token(): void
    {
        foreach (['admin', 'super_admin'] as $peran) {
            $this->makeUser($peran, "{$peran}@test.id");

            [$status, $body] = $this->api('POST', '/auth/login', ['email' => "{$peran}@test.id", 'password' => self::PASSWORD]);

            $this->assertSame(403, $status, $peran);
            $this->assertArrayNotHasKey('token', $body['data'] ?? [], $peran);
        }
    }

    public function test_staf_tetap_dapat_masuk_lewat_login_admin(): void
    {
        $this->makeUser('admin', 'staf@test.id');

        [$status, $body] = $this->api('POST', '/auth/admin/login', ['email' => 'staf@test.id', 'password' => self::PASSWORD]);

        $this->assertSame(200, $status);
        $this->assertNotEmpty($body['data']['token']);
    }
}
