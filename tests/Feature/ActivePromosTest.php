<?php

namespace Tests\Feature;

use App\Models\Promo;
use Carbon\Carbon;

/** GET /promos/active (publik): hanya promo yang bisa dipakai sekarang, tanpa data internal. */
class ActivePromosTest extends StockTestCase
{
    private function promo(string $kode, array $over = []): Promo
    {
        return Promo::create($over + ['kode' => $kode, 'tipe' => 'percentage', 'diskon' => 10, 'min_beli' => 0, 'aktif' => true]);
    }

    public function test_hanya_promo_aktif_berlaku_dan_berkuota_yang_tampil(): void
    {
        $this->promo('BERLAKU', ['tanggal_berakhir' => Carbon::now()->addDays(5)]);
        $this->promo('TANPABATAS');
        $this->promo('KEDALUWARSA', ['tanggal_berakhir' => Carbon::now()->subDay()]);
        $this->promo('BELUMMULAI', ['tanggal_mulai' => Carbon::now()->addDay()]);
        $this->promo('NONAKTIF', ['aktif' => false]);
        $this->promo('KUOTAHABIS', ['batas_penggunaan' => 5, 'jumlah_penggunaan' => 5]);

        [$status, $body] = $this->api('GET', '/promos/active');

        $this->assertSame(200, $status);
        $this->assertEqualsCanonicalizing(['BERLAKU', 'TANPABATAS'], array_column($body['data'], 'kode'));
    }

    public function test_tidak_membocorkan_kuota_dan_pemakaian(): void
    {
        $this->promo('A', ['batas_penggunaan' => 10]);

        [, $body] = $this->api('GET', '/promos/active');

        $this->assertArrayNotHasKey('batas_penggunaan', $body['data'][0]);
        $this->assertArrayNotHasKey('jumlah_penggunaan', $body['data'][0]);
    }
}
