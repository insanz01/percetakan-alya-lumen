<?php

namespace Tests\Feature;

use App\Models\Product;

/** Produk nonaktif: tidak terlihat/tidak bisa dipesan publik, tetap bisa dibuka & diaktifkan kembali oleh admin. */
class InactiveProductTest extends StockTestCase
{
    private function nonaktif(): Product
    {
        $p = $this->makeProduct('Produk Mati', false);
        $p->aktif = false;
        $p->save();

        return $p;
    }

    public function test_detail_publik_produk_nonaktif_404_baik_lewat_id_maupun_slug(): void
    {
        $p = $this->nonaktif();

        [$byId] = $this->api('GET', "/products/{$p->id}");
        [$bySlug] = $this->api('GET', "/products/slug/{$p->slug}");

        $this->assertSame(404, $byId);
        $this->assertSame(404, $bySlug);
    }

    public function test_produk_aktif_tetap_terbuka_untuk_publik(): void
    {
        $p = $this->makeProduct('Produk Hidup', false);

        [$status] = $this->api('GET', "/products/slug/{$p->slug}");

        $this->assertSame(200, $status);
    }

    public function test_admin_dapat_membuka_dan_mengaktifkan_kembali_produk_nonaktif(): void
    {
        $token = $this->tokenOf($this->makeUser('admin'));
        $p = $this->nonaktif();

        [$status, $body] = $this->api('GET', "/admin/products/{$p->id}", [], $token);
        $this->assertSame(200, $status);
        $this->assertFalse((bool) $body['data']['aktif']);

        [$put] = $this->api('PUT', "/admin/products/{$p->id}", ['aktif' => true], $token);
        $this->assertSame(200, $put);
        [$publik] = $this->api('GET', "/products/slug/{$p->slug}");
        $this->assertSame(200, $publik);
    }

    public function test_detail_admin_butuh_token_admin(): void
    {
        $p = $this->nonaktif();

        [$tanpaToken] = $this->api('GET', "/admin/products/{$p->id}");

        $this->assertSame(401, $tanpaToken);
    }
}
