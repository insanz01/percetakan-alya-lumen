<?php

namespace Tests\Feature;

/** Riwayat status pesanan: tercatat saat status berubah, tampil untuk pemilik, tidak untuk orang lain. */
class OrderStatusHistoryTest extends StockTestCase
{
    private function statuses(array $body): array
    {
        return array_column($body['data']['riwayat_status'], 'status');
    }

    public function test_perubahan_status_dicatat_berurutan_dengan_pelaku_dan_catatan(): void
    {
        $admin = $this->makeUser('admin');
        $token = $this->tokenOf($admin);
        $o = $this->makeOrder([[$this->makeProduct(), 1]], 'pending_payment');
        $o->catatRiwayat();

        $this->api('PUT', "/admin/orders/{$o->id}/status", ['status' => 'in_production', 'catatan_status' => 'Mulai cetak'], $token);
        $this->setStatus($o, 'shipped', $token);

        [, $body] = $this->api('GET', "/orders/{$o->id}", [], $this->tokenOfCustomer(\App\Models\User::find($o->pengguna_id)));
        $this->assertSame(['pending_payment', 'in_production', 'shipped'], $this->statuses($body));
        $this->assertSame('Mulai cetak', $body['data']['riwayat_status'][1]['catatan']);
        $this->assertSame($admin->nama, $body['data']['riwayat_status'][1]['user_nama']);
    }

    public function test_status_sama_tidak_menambah_riwayat(): void
    {
        $token = $this->tokenOf($this->makeUser('admin'));
        $o = $this->makeOrder([[$this->makeProduct(), 1]], 'pending_payment');
        $o->catatRiwayat();

        $this->setStatus($o, 'pending_payment', $token);

        $this->assertSame(1, $o->riwayatStatus()->count());
    }

    public function test_pembayaran_lunas_mencatat_payment_verified(): void
    {
        $token = $this->tokenOf($this->makeUser('admin'));
        $o = $this->makeOrder([[$this->makeProduct(), 1]], 'pending_payment');
        $o->catatRiwayat();

        $this->api('PUT', "/admin/orders/{$o->id}/payment-status", ['status_bayar' => 'paid'], $token);

        $this->assertSame(['pending_payment', 'payment_verified'], $o->riwayatStatus()->pluck('status')->all());
    }

    public function test_pesanan_orang_lain_tidak_bisa_dilihat_riwayatnya(): void
    {
        $o = $this->makeOrder([[$this->makeProduct(), 1]]);
        $other = $this->makeUser('customer');

        [$status] = $this->api('GET', "/orders/{$o->id}", [], $this->tokenOfCustomer($other));

        $this->assertSame(404, $status);
    }

    private function tokenOfCustomer($user): string
    {
        $this->json('POST', '/api/v1/auth/login', ['email' => $user->email, 'password' => self::PASSWORD]);

        return json_decode($this->response->getContent(), true)['data']['token'];
    }
}
