<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockOpname;

class StockOpnameTest extends StockTestCase
{
    /** Buat opname lewat API; mengembalikan [opname(array), token]. */
    private function startOpname(string $token, array $body = []): array
    {
        [$status, $res] = $this->api('POST', '/admin/stock-opnames', $body, $token);
        $this->assertSame(201, $status, json_encode($res));
        $this->assertArrayNotHasKey('items', $res['data'], 'baris tidak dimuat sekaligus; ambil lewat /items berhalaman');

        $res['data']['items'] = $this->itemsOf($res['data']['id'], $token); // kemudahan untuk tes

        return $res['data'];
    }

    /** Semua baris opname lewat endpoint berhalaman (menelusuri halaman). */
    private function itemsOf(string $id, string $token, string $query = ''): array
    {
        $all = [];
        $page = 1;
        do {
            [, $res] = $this->api('GET', "/admin/stock-opnames/{$id}/items?page={$page}&per_page=100{$query}", [], $token);
            $all = array_merge($all, $res['data']);
        } while ($page++ < $res['meta']['last_page']);

        return $all;
    }

    /** Isi hasil hitung: ['Nama Produk' => jumlah]. */
    private function hitung(array $opname, array $counts, string $token): array
    {
        $rows = [];
        foreach ($opname['items'] as $item) {
            if (array_key_exists($item['produk_nama'], $counts)) {
                $rows[] = ['id' => $item['id'], 'stok_fisik' => $counts[$item['produk_nama']]];
            }
        }

        return $this->api('PUT', "/admin/stock-opnames/{$opname['id']}/items", ['items' => $rows], $token);
    }

    // ------------------------------------------------------------ membuat sesi

    public function test_membuat_opname_mengambil_snapshot_semua_produk_retail(): void
    {
        $admin = $this->makeUser();
        $token = $this->tokenOf($admin);
        $this->makeProduct('Pulpen', true, 12);
        $this->makeProduct('Buku', true, 7);
        $this->makeProduct('Banner', false, 99);

        $op = $this->startOpname($token, ['catatan' => 'Opname akhir bulan']);

        $this->assertSame('draft', $op['status']);
        $this->assertMatchesRegularExpression('/^OP-\d{8}-[0-9A-F]{4}$/', $op['nomor']);
        $this->assertSame($admin->nama, $op['dibuat_oleh_nama']);
        $this->assertSame('Opname akhir bulan', $op['catatan']);
        $items = collect($op['items'])->keyBy('produk_nama');
        $this->assertCount(2, $items, 'produk non-retail tidak ikut');
        $this->assertSame(12, $items['Pulpen']['stok_sistem']);
        $this->assertSame(7, $items['Buku']['stok_sistem']);
        $this->assertNull($items['Pulpen']['stok_fisik']);
        $this->assertNull($items['Pulpen']['selisih']);
    }

    public function test_membuat_opname_untuk_produk_tertentu_saja(): void
    {
        $token = $this->tokenOf($this->makeUser());
        $a = $this->makeProduct('A', true, 1);
        $this->makeProduct('B', true, 2);

        $op = $this->startOpname($token, ['produk_ids' => [$a->id]]);

        $this->assertSame(['A'], collect($op['items'])->pluck('produk_nama')->all());
    }

    public function test_hanya_satu_opname_terbuka_pada_satu_waktu(): void
    {
        $token = $this->tokenOf($this->makeUser());
        $this->makeProduct('A', true, 1);
        $first = $this->startOpname($token);

        [$status, $body] = $this->api('POST', '/admin/stock-opnames', [], $token);

        $this->assertSame(409, $status);
        $this->assertStringContainsString('belum selesai', $body['message']);
        // setelah dibatalkan boleh membuat yang baru
        $this->api('POST', "/admin/stock-opnames/{$first['id']}/cancel", [], $token);
        $this->assertSame(201, $this->api('POST', '/admin/stock-opnames', [], $token)[0]);
    }

    public function test_tanpa_produk_retail_tidak_bisa_membuat_opname(): void
    {
        $token = $this->tokenOf($this->makeUser());
        $this->makeProduct('Banner', false, 5);
        [$status] = $this->api('POST', '/admin/stock-opnames', [], $token);
        $this->assertSame(422, $status);
        $this->assertSame(0, StockOpname::count());
    }

    // ------------------------------------------------------------ menghitung & mengajukan

    public function test_menyimpan_hasil_hitung_dan_selisih(): void
    {
        $token = $this->tokenOf($this->makeUser());
        $this->makeProduct('Pulpen', true, 12);
        $this->makeProduct('Buku', true, 7);
        $op = $this->startOpname($token);

        [$status, $body] = $this->hitung($op, ['Pulpen' => 10, 'Buku' => 9], $token);

        $this->assertSame(200, $status);
        $this->assertArrayNotHasKey('items', $body['data']);
        $this->assertSame(2, $body['data']['terhitung']);
        $this->assertSame(2, $body['data']['berselisih']);
        $items = collect($this->itemsOf($op['id'], $token))->keyBy('produk_nama');
        $this->assertSame(-2, $items['Pulpen']['selisih']);
        $this->assertSame(2, $items['Buku']['selisih']);
        $this->assertSame(10, $items['Pulpen']['stok_fisik']);
    }

    public function test_validasi_hasil_hitung(): void
    {
        $token = $this->tokenOf($this->makeUser());
        $this->makeProduct('Pulpen', true, 12);
        $op = $this->startOpname($token);
        $id = $op['items'][0]['id'];
        $put = fn (array $row) => $this->api('PUT', "/admin/stock-opnames/{$op['id']}/items", ['items' => [$row]], $token)[0];

        $this->assertSame(422, $put(['id' => $id, 'stok_fisik' => -1]), 'tidak boleh negatif');
        $this->assertSame(422, $put(['id' => $id, 'stok_fisik' => 1.5]), 'harus bilangan bulat');
        $this->assertSame(422, $put(['id' => $id, 'stok_fisik' => 'banyak']));
        $this->assertSame(422, $put(['id' => 'baris-lain', 'stok_fisik' => 1]), 'baris harus milik sesi ini');
        $this->assertSame(200, $put(['id' => $id, 'stok_fisik' => 0]), 'nol adalah hitung yang sah');
        $this->assertSame(200, $put(['id' => $id, 'stok_fisik' => null]), 'null mengosongkan hitungan');
        $this->assertNull(\App\Models\StockOpnameItem::find($id)->stok_fisik);
    }

    public function test_hasil_hitung_dari_baris_sesi_lain_ditolak(): void
    {
        $token = $this->tokenOf($this->makeUser());
        $this->makeProduct('A', true, 1);
        $old = $this->startOpname($token);
        $this->api('POST', "/admin/stock-opnames/{$old['id']}/cancel", [], $token);
        $new = $this->startOpname($token);

        [$status] = $this->api('PUT', "/admin/stock-opnames/{$new['id']}/items", ['items' => [['id' => $old['items'][0]['id'], 'stok_fisik' => 5]]], $token);

        $this->assertSame(422, $status);
    }

    public function test_mengajukan_butuh_semua_baris_terhitung(): void
    {
        $token = $this->tokenOf($this->makeUser());
        $this->makeProduct('Pulpen', true, 12);
        $this->makeProduct('Buku', true, 7);
        $op = $this->startOpname($token);
        $this->hitung($op, ['Pulpen' => 12], $token);

        [$status, $body] = $this->api('POST', "/admin/stock-opnames/{$op['id']}/submit", [], $token);

        $this->assertSame(422, $status);
        $this->assertSame(['Buku'], $body['errors']['detail']);
        $this->assertSame('draft', StockOpname::find($op['id'])->status);
    }

    public function test_mengajukan_mengubah_status_dan_mengunci_hasil_hitung(): void
    {
        $admin = $this->makeUser();
        $token = $this->tokenOf($admin);
        $this->makeProduct('Pulpen', true, 12);
        $op = $this->startOpname($token);
        $this->hitung($op, ['Pulpen' => 12], $token);

        [$status, $body] = $this->api('POST', "/admin/stock-opnames/{$op['id']}/submit", [], $token);

        $this->assertSame(200, $status);
        $this->assertSame('submitted', $body['data']['status']);
        $this->assertSame($admin->nama, $body['data']['diajukan_oleh_nama']);
        $this->assertNotNull($body['data']['diajukan_pada']);
        [$edit] = $this->hitung($op, ['Pulpen' => 1], $token);
        $this->assertSame(409, $edit, 'setelah diajukan hasil hitung tidak boleh diubah');
    }

    // ------------------------------------------------------------ mengesahkan

    private function readyToApprove(array $products, array $counts, string $adminToken): array
    {
        foreach ($products as $name => $stok) {
            $this->makeProduct($name, true, $stok);
        }
        $op = $this->startOpname($adminToken);
        $this->hitung($op, $counts, $adminToken);
        $this->assertSame(200, $this->api('POST', "/admin/stock-opnames/{$op['id']}/submit", [], $adminToken)[0]);

        return $op;
    }

    public function test_hanya_super_admin_yang_boleh_mengesahkan_dan_menolak(): void
    {
        $adminToken = $this->tokenOf($this->makeUser('admin'));
        $op = $this->readyToApprove(['Pulpen' => 12], ['Pulpen' => 10], $adminToken);

        $this->assertSame(403, $this->api('POST', "/admin/stock-opnames/{$op['id']}/approve", [], $adminToken)[0]);
        $this->assertSame(403, $this->api('POST', "/admin/stock-opnames/{$op['id']}/reject", ['alasan' => 'hitung ulang'], $adminToken)[0]);
        $this->assertSame(401, $this->api('POST', "/admin/stock-opnames/{$op['id']}/approve")[0]);
        $this->assertSame('submitted', StockOpname::find($op['id'])->status);
        $this->assertSame(12, (int) Product::first()->makeVisible('stok')->stok, 'stok tidak berubah');
    }

    public function test_pengesahan_menerapkan_selisih_dan_mencatat_mutasi(): void
    {
        $adminToken = $this->tokenOf($this->makeUser('admin'));
        $super = $this->makeUser('super_admin');
        $superToken = $this->tokenOf($super);
        $op = $this->readyToApprove(['Pulpen' => 12, 'Buku' => 7, 'Pensil' => 5], ['Pulpen' => 10, 'Buku' => 9, 'Pensil' => 5], $adminToken);

        [$status, $body] = $this->api('POST', "/admin/stock-opnames/{$op['id']}/approve", [], $superToken);

        $this->assertSame(200, $status, json_encode($body));
        $stok = fn (string $n) => (int) Product::where('nama', $n)->first()->makeVisible('stok')->stok;
        $this->assertSame(10, $stok('Pulpen'));
        $this->assertSame(9, $stok('Buku'));
        $this->assertSame(5, $stok('Pensil'));
        $this->assertSame('approved', $body['data']['status']);
        $this->assertSame($super->nama, $body['data']['disahkan_oleh_nama']);
        $this->assertNotNull($body['data']['disahkan_pada']);

        $movements = StockMovement::where('tipe', 'opname')->get()->keyBy('produk_nama');
        $this->assertCount(2, $movements, 'selisih 0 (Pensil) tidak membuat mutasi');
        $this->assertSame(-2, $movements['Pulpen']->jumlah);
        $this->assertSame(12, $movements['Pulpen']->stok_sebelum);
        $this->assertSame(10, $movements['Pulpen']->stok_sesudah);
        $this->assertSame(2, $movements['Buku']->jumlah);
        $this->assertSame('opname', $movements['Buku']->referensi_tipe);
        $this->assertSame($op['id'], $movements['Buku']->referensi_id);
        $this->assertSame($super->id, $movements['Buku']->user_id);
        $this->assertStringContainsString($op['nomor'], $movements['Buku']->catatan);
    }

    public function test_pengesahan_hanya_sekali(): void
    {
        $adminToken = $this->tokenOf($this->makeUser('admin'));
        $superToken = $this->tokenOf($this->makeUser('super_admin'));
        $op = $this->readyToApprove(['Pulpen' => 12], ['Pulpen' => 10], $adminToken);

        $this->assertSame(200, $this->api('POST', "/admin/stock-opnames/{$op['id']}/approve", [], $superToken)[0]);
        $this->assertSame(409, $this->api('POST', "/admin/stock-opnames/{$op['id']}/approve", [], $superToken)[0]);

        $this->assertSame(10, (int) Product::first()->makeVisible('stok')->stok, 'tidak diterapkan dua kali');
        $this->assertSame(1, StockMovement::where('tipe', 'opname')->count());
    }

    public function test_belum_diajukan_tidak_bisa_disahkan(): void
    {
        $adminToken = $this->tokenOf($this->makeUser('admin'));
        $superToken = $this->tokenOf($this->makeUser('super_admin'));
        $this->makeProduct('A', true, 1);
        $op = $this->startOpname($adminToken);

        $this->assertSame(409, $this->api('POST', "/admin/stock-opnames/{$op['id']}/approve", [], $superToken)[0]);
    }

    public function test_selisih_diterapkan_sebagai_delta_sehingga_pesanan_selama_hitung_tidak_tertimpa(): void
    {
        $adminToken = $this->tokenOf($this->makeUser('admin'));
        $superToken = $this->tokenOf($this->makeUser('super_admin'));
        $pulpen = $this->makeProduct('Pulpen', true, 10);
        $op = $this->startOpname($adminToken);                       // snapshot sistem = 10
        $order = $this->makeOrder([[$pulpen, 3]]);
        $this->setStatus($order, 'in_production', $adminToken);     // selama hitung: stok jadi 7
        $this->hitung($op, ['Pulpen' => 8], $adminToken);             // hitung fisik 8 -> selisih -2 terhadap snapshot
        $this->api('POST', "/admin/stock-opnames/{$op['id']}/submit", [], $adminToken);

        $this->api('POST', "/admin/stock-opnames/{$op['id']}/approve", [], $superToken);

        $this->assertSame(5, $this->stokOf($pulpen), '7 (terkini) + (-2 selisih) = 5, bukan menimpa jadi 8');
    }

    public function test_pengesahan_semua_atau_tidak_sama_sekali_bila_ada_yang_akan_minus(): void
    {
        $adminToken = $this->tokenOf($this->makeUser('admin'));
        $superToken = $this->tokenOf($this->makeUser('super_admin'));
        $a = $this->makeProduct('A', true, 10);
        $b = $this->makeProduct('B', true, 10);
        $op = $this->startOpname($adminToken);
        $this->hitung($op, ['A' => 9, 'B' => 0], $adminToken);        // A -1, B -10
        $this->api('POST', "/admin/stock-opnames/{$op['id']}/submit", [], $adminToken);
        // selama menunggu pengesahan, B terjual habis -> selisih -10 akan membuat B minus
        $this->api('POST', "/admin/stock/{$b->id}/adjust", ['jumlah' => -10, 'catatan' => 'terjual habis'], $adminToken);

        [$status, $body] = $this->api('POST', "/admin/stock-opnames/{$op['id']}/approve", [], $superToken);

        $this->assertSame(422, $status);
        $this->assertStringContainsString('minus', $body['message']);
        $this->assertStringContainsString('B', $body['errors']['detail'][0]);
        $this->assertSame(10, $this->stokOf($a), 'A tidak ikut berubah (transaksi dibatalkan)');
        $this->assertSame(0, $this->stokOf($b));
        $this->assertSame('submitted', StockOpname::find($op['id'])->status);
        $this->assertSame(0, StockMovement::where('tipe', 'opname')->count());
    }

    // ------------------------------------------------------------ menolak & membatalkan

    public function test_penolakan_mengembalikan_ke_draft_dengan_alasan_lalu_bisa_dihitung_ulang(): void
    {
        $adminToken = $this->tokenOf($this->makeUser('admin'));
        $super = $this->makeUser('super_admin');
        $superToken = $this->tokenOf($super);
        $op = $this->readyToApprove(['Pulpen' => 12], ['Pulpen' => 3], $adminToken);

        $this->assertSame(422, $this->api('POST', "/admin/stock-opnames/{$op['id']}/reject", [], $superToken)[0], 'alasan wajib');
        [$status, $body] = $this->api('POST', "/admin/stock-opnames/{$op['id']}/reject", ['alasan' => 'Selisih terlalu besar, hitung ulang rak B'], $superToken);

        $this->assertSame(200, $status);
        $this->assertSame('draft', $body['data']['status']);
        $this->assertSame('Selisih terlalu besar, hitung ulang rak B', $body['data']['ditolak_alasan']);
        $this->assertSame($super->nama, $body['data']['ditolak_oleh_nama']);
        $this->assertNull($body['data']['diajukan_pada']);
        $this->assertSame(12, (int) Product::first()->makeVisible('stok')->stok, 'stok tidak berubah');

        // hitung ulang -> ajukan -> sahkan
        $this->assertSame(200, $this->hitung($op, ['Pulpen' => 11], $adminToken)[0]);
        $this->assertSame(200, $this->api('POST', "/admin/stock-opnames/{$op['id']}/submit", [], $adminToken)[0]);
        $this->assertSame(200, $this->api('POST', "/admin/stock-opnames/{$op['id']}/approve", [], $superToken)[0]);
        $this->assertSame(11, (int) Product::first()->makeVisible('stok')->stok);
    }

    public function test_pembatalan_hanya_oleh_pembuat_atau_super_admin_dan_tidak_mengubah_stok(): void
    {
        $creator = $this->makeUser('admin');
        $other = $this->makeUser('admin');
        $super = $this->makeUser('super_admin');
        $creatorToken = $this->tokenOf($creator);
        $this->makeProduct('A', true, 5);
        $op = $this->startOpname($creatorToken);

        $this->assertSame(403, $this->api('POST', "/admin/stock-opnames/{$op['id']}/cancel", [], $this->tokenOf($other))[0]);
        $this->assertSame(200, $this->api('POST', "/admin/stock-opnames/{$op['id']}/cancel", [], $this->tokenOf($super))[0]);
        $this->assertSame('cancelled', StockOpname::find($op['id'])->status);
        $this->assertSame(409, $this->api('POST', "/admin/stock-opnames/{$op['id']}/cancel", [], $creatorToken)[0], 'sudah dibatalkan');
        $this->assertSame(0, StockMovement::count());
    }

    public function test_pembuat_dapat_membatalkan_dan_opname_batal_tidak_bisa_disahkan(): void
    {
        $adminToken = $this->tokenOf($this->makeUser('admin'));
        $superToken = $this->tokenOf($this->makeUser('super_admin'));
        $op = $this->readyToApprove(['A' => 5], ['A' => 1], $adminToken);

        $this->assertSame(200, $this->api('POST', "/admin/stock-opnames/{$op['id']}/cancel", [], $adminToken)[0]);
        $this->assertSame(409, $this->api('POST', "/admin/stock-opnames/{$op['id']}/approve", [], $superToken)[0]);
    }

    public function test_opname_yang_sudah_disahkan_tidak_bisa_dibatalkan(): void
    {
        $adminToken = $this->tokenOf($this->makeUser('admin'));
        $superToken = $this->tokenOf($this->makeUser('super_admin'));
        $op = $this->readyToApprove(['A' => 5], ['A' => 1], $adminToken);
        $this->api('POST', "/admin/stock-opnames/{$op['id']}/approve", [], $superToken);

        $this->assertSame(409, $this->api('POST', "/admin/stock-opnames/{$op['id']}/cancel", [], $superToken)[0]);
    }

    // ------------------------------------------------------------ daftar & detail

    public function test_daftar_dan_detail_opname(): void
    {
        $token = $this->tokenOf($this->makeUser());
        $this->makeProduct('Pulpen', true, 12);
        $this->makeProduct('Buku', true, 7);
        $op = $this->startOpname($token);
        $this->hitung($op, ['Pulpen' => 12], $token);

        [, $list] = $this->api('GET', '/admin/stock-opnames', [], $token);
        [, $filtered] = $this->api('GET', '/admin/stock-opnames?status=approved', [], $token);
        [$found, $detail] = $this->api('GET', "/admin/stock-opnames/{$op['id']}", [], $token);

        $this->assertCount(1, $list['data']);
        $this->assertSame(2, $list['data'][0]['items_count']);
        $this->assertSame(1, $list['data'][0]['terhitung']);
        $this->assertArrayHasKey('meta', $list);
        $this->assertCount(0, $filtered['data']);
        $this->assertSame(200, $found);
        $this->assertSame(2, $detail['data']['items_count']);
        $this->assertSame(1, $detail['data']['terhitung']);
        $this->assertSame(0, $detail['data']['berselisih']);
        $this->assertArrayNotHasKey('items', $detail['data']);
        $this->assertSame(404, $this->api('GET', '/admin/stock-opnames/tidak-ada', [], $token)[0]);
    }

    public function test_produk_dihapus_setelah_snapshot_tidak_menggagalkan_pengesahan(): void
    {
        $adminToken = $this->tokenOf($this->makeUser('admin'));
        $superToken = $this->tokenOf($this->makeUser('super_admin'));
        $op = $this->readyToApprove(['A' => 5, 'B' => 5], ['A' => 3, 'B' => 4], $adminToken);
        Product::where('nama', 'B')->first()->delete();

        [$status] = $this->api('POST', "/admin/stock-opnames/{$op['id']}/approve", [], $superToken);

        $this->assertSame(200, $status);
        $this->assertSame(3, (int) Product::where('nama', 'A')->first()->makeVisible('stok')->stok);
        $this->assertSame(1, StockMovement::where('tipe', 'opname')->count());
    }

    public function test_baris_opname_dipaginasi_backend_dan_bisa_dicari(): void
    {
        $token = $this->tokenOf($this->makeUser());
        foreach (range(1, 25) as $i) {
            $this->makeProduct(sprintf('Barang %02d', $i), true, 5);
        }
        $op = $this->startOpname($token);

        [, $p1] = $this->api('GET', "/admin/stock-opnames/{$op['id']}/items", [], $token);
        [, $p2] = $this->api('GET', "/admin/stock-opnames/{$op['id']}/items?page=2", [], $token);
        [, $big] = $this->api('GET', "/admin/stock-opnames/{$op['id']}/items?per_page=100000", [], $token);
        [, $found] = $this->api('GET', "/admin/stock-opnames/{$op['id']}/items?search=Barang 07", [], $token);

        $this->assertCount(20, $p1['data'], 'ukuran halaman default ditentukan backend');
        $this->assertSame(25, $p1['meta']['total']);
        $this->assertSame(2, $p1['meta']['last_page']);
        $this->assertCount(5, $p2['data']);
        $this->assertSame('Barang 01', $p1['data'][0]['produk_nama']);
        $this->assertSame(100, $big['meta']['per_page'], 'per_page dibatasi backend');
        $this->assertCount(1, $found['data']);
        $this->assertSame(404, $this->api('GET', '/admin/stock-opnames/tidak-ada/items', [], $token)[0]);
    }
}
