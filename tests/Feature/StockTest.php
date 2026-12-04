<?php

namespace Tests\Feature;

use App\Models\StockMovement;

class StockTest extends StockTestCase
{
    // ------------------------------------------------------------ daftar & ringkasan

    public function test_daftar_stok_hanya_memuat_produk_retail_dengan_status(): void
    {
        $token = $this->tokenOf($this->makeUser());
        $this->makeProduct('Pulpen', true, 50, 10);
        $this->makeProduct('Buku', true, 5, 10);
        $this->makeProduct('Penghapus', true, 0, 10);
        $this->makeProduct('Banner Cetak', false, 0);

        [$status, $body] = $this->api('GET', '/admin/stock?per_page=50', [], $token);

        $this->assertSame(200, $status);
        $byName = collect($body['data'])->keyBy('nama');
        $this->assertEqualsCanonicalizing(['Buku', 'Pulpen', 'Penghapus'], collect($body['data'])->pluck('nama')->all());
        $this->assertCount(3, $body['data'], 'produk non-retail tidak ikut');
        $this->assertSame('aman', $byName['Pulpen']['stok_status']);
        $this->assertSame('menipis', $byName['Buku']['stok_status']);
        $this->assertSame('habis', $byName['Penghapus']['stok_status']);
        $this->assertSame(50, $byName['Pulpen']['stok']);
        $this->assertSame(10, $byName['Pulpen']['stok_minimum']);
    }

    public function test_filter_status_dan_pencarian(): void
    {
        $token = $this->tokenOf($this->makeUser());
        $this->makeProduct('Pulpen Biru', true, 50, 10);
        $this->makeProduct('Buku Tulis', true, 5, 10);
        $this->makeProduct('Penghapus', true, 0, 10);

        $names = fn (string $q) => collect($this->api('GET', "/admin/stock?{$q}", [], $token)[1]['data'])->pluck('nama')->all();

        $this->assertSame(['Penghapus'], $names('status=habis'));
        $this->assertSame(['Buku Tulis'], $names('status=menipis'));
        $this->assertSame(['Pulpen Biru'], $names('status=aman'));
        $this->assertSame(['Pulpen Biru'], $names('search=pulpen'));
    }

    public function test_ringkasan(): void
    {
        $token = $this->tokenOf($this->makeUser());
        $this->makeProduct('A', true, 50, 10);
        $this->makeProduct('B', true, 5, 10);
        $this->makeProduct('C', true, 0, 10);
        $this->makeProduct('D', false, 99);

        [, $body] = $this->api('GET', '/admin/stock/summary', [], $token);

        $this->assertSame(['total' => 3, 'habis' => 1, 'menipis' => 1, 'total_unit' => 55], $body['data']);
    }

    // ------------------------------------------------------------ hak akses & kebocoran

    public function test_hanya_admin_yang_boleh_mengakses_stok(): void
    {
        $product = $this->makeProduct('A', true, 5);
        $customer = $this->makeUser('customer', 'c@test.id');
        $this->json('POST', '/api/v1/auth/login', ['email' => 'c@test.id', 'password' => self::PASSWORD]);
        $custToken = json_decode($this->response->getContent(), true)['data']['token'];

        $this->assertSame(401, $this->api('GET', '/admin/stock')[0]);
        $this->assertSame(403, $this->api('GET', '/admin/stock', [], $custToken)[0]);
        $this->assertSame(403, $this->api('POST', "/admin/stock/{$product->id}/adjust", ['jumlah' => 5, 'catatan' => 'x y z'], $custToken)[0]);
        unset($customer);
    }

    public function test_stok_tidak_bocor_di_api_publik_dan_tidak_bisa_diubah_lewat_form_produk(): void
    {
        $token = $this->tokenOf($this->makeUser());
        $product = $this->makeProduct('A', true, 5, 2);

        [, $public] = $this->api('GET', "/products/{$product->id}");
        $this->assertArrayNotHasKey('stok', $public['data']);
        $this->assertArrayNotHasKey('stok_minimum', $public['data']);

        // mass assignment lewat update produk diabaikan
        $this->api('PUT', "/admin/products/{$product->id}", ['stok' => 999, 'stok_minimum' => 888, 'nama' => 'A baru'], $token);
        $this->assertSame(5, $this->stokOf($product));
        $this->assertSame(2, (int) \App\Models\Product::find($product->id)->makeVisible('stok_minimum')->stok_minimum);
        $this->assertSame('A baru', \App\Models\Product::find($product->id)->nama, 'field lain tetap bisa diubah');
    }

    // ------------------------------------------------------------ penyesuaian manual

    public function test_penyesuaian_manual_mengubah_stok_dan_mencatat_mutasi(): void
    {
        $admin = $this->makeUser();
        $token = $this->tokenOf($admin);
        $product = $this->makeProduct('A', true, 10);

        [$status, $body] = $this->api('POST', "/admin/stock/{$product->id}/adjust", ['jumlah' => 15, 'catatan' => 'Penerimaan barang dari supplier'], $token);

        $this->assertSame(200, $status);
        $this->assertSame(25, $body['data']['stok']);
        $this->assertSame(25, $this->stokOf($product));
        $m = StockMovement::first();
        $this->assertSame('manual', $m->tipe);
        $this->assertSame(15, $m->jumlah);
        $this->assertSame(10, $m->stok_sebelum);
        $this->assertSame(25, $m->stok_sesudah);
        $this->assertSame($admin->id, $m->user_id);
        $this->assertSame($admin->nama, $m->user_nama);
        $this->assertSame('Penerimaan barang dari supplier', $m->catatan);
        $this->assertSame('A', $m->produk_nama);
    }

    public function test_penyesuaian_manual_aturan_validasi(): void
    {
        $token = $this->tokenOf($this->makeUser());
        $retail = $this->makeProduct('A', true, 3);
        $nonRetail = $this->makeProduct('B', false, 0);

        $this->assertSame(422, $this->api('POST', "/admin/stock/{$retail->id}/adjust", ['jumlah' => 5], $token)[0], 'catatan wajib');
        $this->assertSame(422, $this->api('POST', "/admin/stock/{$retail->id}/adjust", ['jumlah' => 5, 'catatan' => 'ab'], $token)[0], 'catatan terlalu pendek');
        $this->assertSame(422, $this->api('POST', "/admin/stock/{$retail->id}/adjust", ['jumlah' => 0, 'catatan' => 'tidak ada perubahan'], $token)[0], 'jumlah 0 ditolak');
        $this->assertSame(422, $this->api('POST', "/admin/stock/{$retail->id}/adjust", ['jumlah' => 1.5, 'catatan' => 'pecahan tidak boleh'], $token)[0]);
        [$minus, $body] = $this->api('POST', "/admin/stock/{$retail->id}/adjust", ['jumlah' => -4, 'catatan' => 'melebihi stok yang ada'], $token);
        $this->assertSame(422, $minus, 'penyesuaian manual tidak boleh membuat stok minus');
        $this->assertStringContainsString('minus', $body['message']);
        $this->assertSame(422, $this->api('POST', "/admin/stock/{$nonRetail->id}/adjust", ['jumlah' => 5, 'catatan' => 'bukan produk retail'], $token)[0]);
        $this->assertSame(404, $this->api('POST', '/admin/stock/tidak-ada/adjust', ['jumlah' => 5, 'catatan' => 'produk tak ada'], $token)[0]);

        $this->assertSame(3, $this->stokOf($retail), 'semua penolakan tidak mengubah stok');
        $this->assertSame(0, StockMovement::count());
    }

    public function test_penyesuaian_keluar_sampai_nol_diperbolehkan(): void
    {
        $token = $this->tokenOf($this->makeUser());
        $p = $this->makeProduct('A', true, 4);
        $this->assertSame(200, $this->api('POST', "/admin/stock/{$p->id}/adjust", ['jumlah' => -4, 'catatan' => 'barang rusak semua'], $token)[0]);
        $this->assertSame(0, $this->stokOf($p));
    }

    public function test_stok_minimum(): void
    {
        $token = $this->tokenOf($this->makeUser());
        $p = $this->makeProduct('A', true, 5, 0);

        [$ok, $body] = $this->api('PUT', "/admin/stock/{$p->id}/settings", ['stok_minimum' => 8], $token);

        $this->assertSame(200, $ok);
        $this->assertSame('menipis', $body['data']['stok_status']);
        $this->assertSame(422, $this->api('PUT', "/admin/stock/{$p->id}/settings", ['stok_minimum' => -1], $token)[0]);
        $this->assertSame(422, $this->api('PUT', "/admin/stock/{$p->id}/settings", [], $token)[0]);
    }

    public function test_riwayat_mutasi_dengan_filter(): void
    {
        $token = $this->tokenOf($this->makeUser());
        $a = $this->makeProduct('A', true, 10);
        $b = $this->makeProduct('B', true, 10);
        $this->api('POST', "/admin/stock/{$a->id}/adjust", ['jumlah' => 1, 'catatan' => 'satu satu'], $token);
        $this->api('POST', "/admin/stock/{$a->id}/adjust", ['jumlah' => 2, 'catatan' => 'dua dua'], $token);
        $this->api('POST', "/admin/stock/{$b->id}/adjust", ['jumlah' => 3, 'catatan' => 'tiga tiga'], $token);

        [, $all] = $this->api('GET', '/admin/stock/movements', [], $token);
        [, $onlyA] = $this->api('GET', "/admin/stock/movements?produk_id={$a->id}", [], $token);

        $this->assertCount(3, $all['data']);
        $this->assertCount(2, $onlyA['data']);
        $this->assertSame(['A'], collect($onlyA['data'])->pluck('produk_nama')->unique()->values()->all());
        $this->assertArrayHasKey('meta', $all);
    }

    // ------------------------------------------------------------ pesanan mengurangi stok

    public function test_status_produksi_mengurangi_stok_hanya_produk_retail(): void
    {
        $admin = $this->makeUser();
        $token = $this->tokenOf($admin);
        $retail = $this->makeProduct('Pulpen', true, 20);
        $custom = $this->makeProduct('Banner', false, 7); // non-retail: stok diabaikan
        $order = $this->makeOrder([[$retail, 6], [$custom, 2]]);

        [$status] = $this->setStatus($order, 'in_production', $token);

        $this->assertSame(200, $status);
        $this->assertSame(14, $this->stokOf($retail));
        $this->assertSame(7, $this->stokOf($custom), 'produk non-retail tidak disentuh');
        $m = StockMovement::first();
        $this->assertSame('order_deduct', $m->tipe);
        $this->assertSame(-6, $m->jumlah);
        $this->assertSame('pesanan', $m->referensi_tipe);
        $this->assertSame($order->id, $m->referensi_id);
        $this->assertStringContainsString($order->nomor_pesanan, $m->catatan);
        $this->assertSame($admin->id, $m->user_id);
        $this->assertNotNull(\App\Models\Order::find($order->id)->stok_dikurangi_pada);
    }

    public function test_pengurangan_hanya_sekali_walau_status_berlanjut_atau_diulang(): void
    {
        $token = $this->tokenOf($this->makeUser());
        $p = $this->makeProduct('A', true, 20);
        $order = $this->makeOrder([[$p, 5]]);

        foreach (['in_production', 'in_production', 'finishing', 'shipped', 'delivered', 'delivered'] as $s) {
            $this->setStatus($order, $s, $token);
        }

        $this->assertSame(15, $this->stokOf($p), 'dikurangi tepat satu kali');
        $this->assertSame(1, StockMovement::where('tipe', 'order_deduct')->count());
    }

    public function test_status_sebelum_produksi_tidak_mengurangi_stok(): void
    {
        $token = $this->tokenOf($this->makeUser());
        $p = $this->makeProduct('A', true, 20);
        $order = $this->makeOrder([[$p, 5]]);

        foreach (['pending_payment', 'payment_verified', 'file_verification', 'file_rejected'] as $s) {
            $this->setStatus($order, $s, $token);
        }

        $this->assertSame(20, $this->stokOf($p));
        $this->assertSame(0, StockMovement::count());
    }

    public function test_pembatalan_mengembalikan_stok_persis_dan_hanya_sekali(): void
    {
        $token = $this->tokenOf($this->makeUser());
        $p = $this->makeProduct('A', true, 20);
        $order = $this->makeOrder([[$p, 5]]);
        $this->setStatus($order, 'shipped', $token);
        $this->assertSame(15, $this->stokOf($p));

        $this->setStatus($order, 'cancelled', $token);
        $this->setStatus($order, 'cancelled', $token);

        $this->assertSame(20, $this->stokOf($p));
        $restock = StockMovement::where('tipe', 'order_restock')->get();
        $this->assertCount(1, $restock);
        $this->assertSame(5, $restock[0]->jumlah);
        $this->assertNull(\App\Models\Order::find($order->id)->stok_dikurangi_pada);
    }

    public function test_dibatalkan_sebelum_produksi_tidak_menambah_stok(): void
    {
        $token = $this->tokenOf($this->makeUser());
        $p = $this->makeProduct('A', true, 20);
        $order = $this->makeOrder([[$p, 5]]);

        $this->setStatus($order, 'cancelled', $token);

        $this->assertSame(20, $this->stokOf($p), 'tidak pernah dikurangi, jadi tidak ada yang dikembalikan');
        $this->assertSame(0, StockMovement::count());
    }

    public function test_diproduksi_lagi_setelah_batal_mengurangi_ulang(): void
    {
        $token = $this->tokenOf($this->makeUser());
        $p = $this->makeProduct('A', true, 20);
        $order = $this->makeOrder([[$p, 5]]);

        $this->setStatus($order, 'in_production', $token);
        $this->setStatus($order, 'cancelled', $token);
        $this->setStatus($order, 'in_production', $token);

        $this->assertSame(15, $this->stokOf($p));
        $this->assertSame(1, StockMovement::where('tipe', 'order_restock')->count());
        $this->assertSame(2, StockMovement::where('tipe', 'order_deduct')->count());
    }

    public function test_pengembalian_memakai_mutasi_asli_walau_item_atau_produk_berubah(): void
    {
        $token = $this->tokenOf($this->makeUser());
        $p = $this->makeProduct('A', true, 20);
        $order = $this->makeOrder([[$p, 5]]);
        $this->setStatus($order, 'in_production', $token);
        // produk tidak lagi retail setelah dikurangi: pengembalian tetap persis sebesar yang pernah dikurangi
        $p->produk_retail = false;
        $p->save();

        $this->setStatus($order, 'cancelled', $token);

        $this->assertSame(20, $this->stokOf($p));
    }

    public function test_stok_boleh_minus_saat_pesanan_diproduksi_dan_ditandai_habis(): void
    {
        $token = $this->tokenOf($this->makeUser());
        $p = $this->makeProduct('A', true, 2);
        $order = $this->makeOrder([[$p, 5]]);

        [$status] = $this->setStatus($order, 'in_production', $token);

        $this->assertSame(200, $status, 'alur produksi tidak diblokir');
        $this->assertSame(-3, $this->stokOf($p));
        [, $list] = $this->api('GET', '/admin/stock', [], $token);
        $this->assertSame('habis', $list['data'][0]['stok_status']);
    }

    public function test_pembayaran_lunas_setelah_produksi_mengembalikan_stok_karena_status_mundur(): void
    {
        $token = $this->tokenOf($this->makeUser());
        $p = $this->makeProduct('A', true, 20);
        $order = $this->makeOrder([[$p, 5]]);
        $this->setStatus($order, 'in_production', $token);
        $this->assertSame(15, $this->stokOf($p));

        // endpoint pembayaran memaksa status kembali ke payment_verified -> stok ikut dikembalikan
        $this->api('PUT', "/admin/orders/{$order->id}/payment-status", ['status_bayar' => 'paid'], $token);

        $this->assertSame('payment_verified', \App\Models\Order::find($order->id)->status);
        $this->assertSame(20, $this->stokOf($p));
    }

    public function test_beberapa_item_dan_produk_yang_sama_pada_satu_pesanan(): void
    {
        $token = $this->tokenOf($this->makeUser());
        $a = $this->makeProduct('A', true, 30);
        $b = $this->makeProduct('B', true, 30);
        $order = $this->makeOrder([[$a, 4], [$b, 7], [$a, 1]]);

        $this->setStatus($order, 'in_production', $token);
        $this->assertSame(25, $this->stokOf($a));
        $this->assertSame(23, $this->stokOf($b));

        $this->setStatus($order, 'cancelled', $token);
        $this->assertSame(30, $this->stokOf($a));
        $this->assertSame(30, $this->stokOf($b));
    }

    public function test_status_yang_gagal_disimpan_tidak_meninggalkan_perubahan_stok(): void
    {
        $token = $this->tokenOf($this->makeUser());
        $p = $this->makeProduct('A', true, 20);
        $order = $this->makeOrder([[$p, 5]]);

        [$status] = $this->setStatus($order, 'status-ngawur', $token);

        $this->assertSame(422, $status);
        $this->assertSame(20, $this->stokOf($p));
    }

    // ------------------------------------------------------------ migrasi

    public function test_migrasi_menandai_pesanan_yang_sudah_produksi_agar_tidak_dikurangi_ulang(): void
    {
        $this->artisan('migrate:rollback', ['--step' => 1]); // kembali ke kondisi SEBELUM fitur stok
        $customer = $this->makeUser('customer');
        $make = fn (string $status) => \Illuminate\Support\Facades\DB::table('orders')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(), 'nomor_pesanan' => 'PM-' . $status, 'pengguna_id' => $customer->id,
            'status' => $status, 'created_at' => \Carbon\Carbon::now(), 'updated_at' => \Carbon\Carbon::now(),
        ]);
        foreach (['pending_payment', 'payment_verified', 'file_verification', 'in_production', 'finishing', 'shipped', 'delivered', 'cancelled'] as $status) {
            $make($status);
        }

        $this->artisan('migrate');

        $flagged = \App\Models\Order::whereNotNull('stok_dikurangi_pada')->orderBy('nomor_pesanan')->pluck('status')->all();
        $this->assertEqualsCanonicalizing(['in_production', 'finishing', 'shipped', 'delivered'], $flagged);
    }

    public function test_rollback_migrasi_tidak_menghapus_data_pesanan(): void
    {
        $p = $this->makeProduct('A', true, 5);
        $order = $this->makeOrder([[$p, 2]]);
        $this->assertSame(1, \App\Models\OrderItem::count());

        // Dulu Schema::dropColumn (Doctrine) membangun ulang tabel di SQLite dan foreign key cascade menghapus item pesanan
        $this->artisan('migrate:rollback', ['--step' => 1]);

        $this->assertSame(1, \App\Models\Order::count(), 'pesanan tetap ada');
        $this->assertSame(1, \App\Models\OrderItem::count(), 'item pesanan tetap ada');
        $this->assertSame(1, \App\Models\User::where('id', $order->pengguna_id)->count());
    }
}
