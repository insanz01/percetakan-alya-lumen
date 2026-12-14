<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Laravel\Lumen\Testing\DatabaseMigrations;
use Tests\TestCase;

/** Admin mereset password pelanggan lewat PUT /admin/customers/{id} (field password). */
class AdminResetPasswordTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        Hash::driver('bcrypt')->setRounds(4);
    }

    private function makeUser(string $peran, string $email): User
    {
        $u = new User();
        $u->nama = ucfirst($peran);
        $u->email = $email;
        $u->password = Hash::make('lama123');
        $u->peran = $peran;
        $u->aktif = true;
        $u->save();

        return $u;
    }

    private function api(string $method, string $uri, array $data = [], ?string $token = null): array
    {
        $this->json($method, '/api/v1' . $uri, $data, $token ? ['Authorization' => 'Bearer ' . $token] : []);

        return [$this->response->getStatusCode(), json_decode($this->response->getContent(), true) ?? []];
    }

    private function token(string $email, string $password = 'lama123'): string
    {
        [, $b] = $this->api('POST', '/auth/admin/login', ['email' => $email, 'password' => $password]);

        return $b['data']['token'];
    }

    public function test_admin_mereset_password_pelanggan_lalu_pelanggan_bisa_login(): void
    {
        $this->makeUser('admin', 'admin@test.id');
        $cust = $this->makeUser('customer', 'cust@test.id');
        $token = $this->token('admin@test.id');

        [$status] = $this->api('PUT', "/admin/customers/{$cust->id}", ['password' => 'Baru12345'], $token);
        $this->assertSame(200, $status);

        [$lama] = $this->api('POST', '/auth/login', ['email' => 'cust@test.id', 'password' => 'lama123']);
        $this->assertSame(401, $lama);
        [$baru] = $this->api('POST', '/auth/login', ['email' => 'cust@test.id', 'password' => 'Baru12345']);
        $this->assertSame(200, $baru);
    }

    public function test_password_kosong_tidak_mengubah_password_dan_terlalu_pendek_ditolak(): void
    {
        $this->makeUser('admin', 'admin@test.id');
        $cust = $this->makeUser('customer', 'cust@test.id');
        $token = $this->token('admin@test.id');

        [$kosong] = $this->api('PUT', "/admin/customers/{$cust->id}", ['nama' => 'Budi', 'password' => null], $token);
        $this->assertSame(200, $kosong);
        [$pendek] = $this->api('PUT', "/admin/customers/{$cust->id}", ['password' => 'abc'], $token);
        $this->assertSame(422, $pendek);
        [$masih] = $this->api('POST', '/auth/login', ['email' => 'cust@test.id', 'password' => 'lama123']);
        $this->assertSame(200, $masih);
    }

    public function test_admin_biasa_tidak_boleh_mereset_password_akun_staf(): void
    {
        $this->makeUser('admin', 'admin@test.id');
        $super = $this->makeUser('super_admin', 'super@test.id');
        $token = $this->token('admin@test.id');

        [$status] = $this->api('PUT', "/admin/customers/{$super->id}", ['password' => 'Diambil123'], $token);
        $this->assertSame(403, $status);
        $this->assertTrue(Hash::check('lama123', $super->fresh()->password));
    }
}
