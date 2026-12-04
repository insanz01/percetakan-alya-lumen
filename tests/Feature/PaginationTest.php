<?php

namespace Tests\Feature;

/** Paginasi dikendalikan backend: ukuran halaman default dari server, per_page dibatasi, tanpa `page` klien lama tetap dapat semua. */
class PaginationTest extends StockTestCase
{
    public function test_daftar_produk_berhalaman_dengan_ukuran_default_dari_backend(): void
    {
        foreach (range(1, 17) as $i) {
            $this->makeProduct(sprintf('Produk %02d', $i), false);
        }

        [, $p1] = $this->api('GET', '/products?page=1');
        [, $p2] = $this->api('GET', '/products?page=2');

        $this->assertCount(15, $p1['data']);
        $this->assertCount(2, $p2['data']);
        $this->assertSame(17, $p1['meta']['total']);
        $this->assertSame(15, $p1['meta']['per_page']);
        $this->assertSame(2, $p1['meta']['last_page']);
    }

    public function test_per_page_dibatasi_maksimum_100_dan_nilai_tidak_valid_memakai_default(): void
    {
        $this->makeProduct('A', false);

        [, $big] = $this->api('GET', '/products?per_page=100000');
        [, $zero] = $this->api('GET', '/products?per_page=0');
        [, $neg] = $this->api('GET', '/products?per_page=-5');
        [, $text] = $this->api('GET', '/products?per_page=abc');

        $this->assertSame(100, $big['meta']['per_page']);
        $this->assertSame(15, $zero['meta']['per_page']);
        $this->assertSame(1, $neg['meta']['per_page']);
        $this->assertSame(15, $text['meta']['per_page']);
    }

    public function test_tanpa_page_dan_per_page_klien_lama_tetap_menerima_semua_data(): void
    {
        foreach (range(1, 17) as $i) {
            $this->makeProduct("P{$i}", false);
        }

        [, $res] = $this->api('GET', '/products');

        $this->assertCount(17, $res['data']);
        $this->assertArrayNotHasKey('meta', $res);
    }

    public function test_pelanggan_admin_berhalaman(): void
    {
        $token = $this->tokenOf($this->makeUser());
        foreach (range(1, 16) as $i) {
            $this->makeUser('customer', "cust{$i}@x.id");
        }

        [, $res] = $this->api('GET', '/admin/customers?page=2', [], $token);

        $this->assertSame(15, $res['meta']['per_page']);
        $this->assertSame(16, $res['meta']['total']); // akun admin tidak termasuk daftar pelanggan
        $this->assertCount(1, $res['data']);
    }
}
