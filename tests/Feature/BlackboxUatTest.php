<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ShippingAddress;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\User;
use App\Support\Totp;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Unit test skenario blackbox UAT Semanggi Print (sisi backend/API).
 *
 * Satu metode = satu nomor pertanyaan di dokumen "UAT Semanggi Print - Pertanyaan Blackbox" (nama: test_uat_NN_...).
 * Pertanyaan yang murni tampilan (#11 keranjang, #12 alur halaman checkout, #14 halaman admin, #16 halaman Best Seller)
 * dilengkapi tes frontend: percetakan-alya-react/src/blackbox.uat.test.tsx dan percetakan-alya-admin/src/blackbox.uat.test.tsx.
 *
 * Jalankan verbose:  vendor/bin/phpunit tests/Feature/BlackboxUatTest.php --testdox
 */
class BlackboxUatTest extends StockTestCase
{
    // ------------------------------------------------------------ helper

    private function customerToken(User $u): string
    {
        $this->api('POST', '/auth/login', ['email' => $u->email, 'password' => self::PASSWORD]);

        return json_decode($this->response->getContent(), true)['data']['token'];
    }

    private function alamat(User $u): ShippingAddress
    {
        return ShippingAddress::create(['pengguna_id' => $u->id, 'label' => 'Rumah', 'nama_penerima' => $u->nama, 'telepon' => '0811',
            'alamat' => 'Jl. Uji 1', 'kota' => 'Jakarta Barat', 'provinsi' => 'DKI Jakarta', 'kode_pos' => '11000', 'utama' => true]);
    }

    /** Produk cetak berharga bertingkat: 1-100 pcs @1000, 101-500 pcs @800; A4 = 2x; 2 sisi = 1,5x; bahan +200; finishing +300. */
    private function produkCetak(): Product
    {
        $p = $this->makeProduct('Brosur Uji', false);
        $p->fill([
            'tier_jumlah' => [['minQty' => 1, 'maxQty' => 100, 'pricePerUnit' => 1000], ['minQty' => 101, 'maxQty' => 500, 'pricePerUnit' => 800]],
            'ukuran' => [['id' => 'a5', 'name' => 'A5', 'width' => 148, 'height' => 210, 'priceMultiplier' => 1], ['id' => 'a4', 'name' => 'A4', 'width' => 210, 'height' => 297, 'priceMultiplier' => 2]],
            'bahan' => [['id' => 'm1', 'name' => 'Art Paper', 'pricePerUnit' => 200]],
            'sisi_cetak' => [['id' => 's1', 'name' => '1 Sisi', 'priceMultiplier' => 1], ['id' => 's2', 'name' => '2 Sisi', 'priceMultiplier' => 1.5]],
            'finishing' => [['id' => 'f1', 'name' => 'Laminasi', 'price' => 300]],
        ])->save();

        return $p;
    }

    private function pesan(string $token, ShippingAddress $a, array $items, ?string $promo = null): array
    {
        return $this->api('POST', '/orders', array_filter([
            'alamat_pengiriman_id' => $a->id, 'metode_pengiriman_id' => 'jne_reg', 'metode_pembayaran' => 'bank_transfer',
            'items' => $items, 'kode_promo' => $promo,
        ]), $token);
    }

    private function buatPromo(string $token, array $data): array
    {
        return $this->api('POST', '/admin/promos', $data + ['tipe' => 'fixed', 'diskon' => 1000, 'min_beli' => 0], $token);
    }

    private function stokHarus(Product $p, int $by): void
    {
        $this->assertSame($by, $this->stokOf($p));
    }

    // ------------------------------------------------------------ KATALOG & PELANGGAN

    #[TestDox('UAT-01 Harga total dihitung ulang konsisten untuk kombinasi opsi cetak dan jumlah (termasuk batas tier 100/101)')]
    public function test_uat_01_harga_dihitung_konsisten_per_kombinasi_opsi(): void
    {
        $p = $this->produkCetak();
        $c = $this->makeUser('customer');
        $a = $this->alamat($c);
        $t = $this->customerToken($c);
        $item = fn (int $q, string $ukuran, string $sisi, array $fin) => ['produk_id' => $p->id, 'jumlah' => $q, 'ukuran_id' => $ukuran,
            'bahan_id' => 'm1', 'sisi_cetak_id' => $sisi, 'finishing_ids' => $fin];

        // satuan = dasar x ukuran x sisi + bahan + finishing
        $kasus = [
            [100, 'a5', 's1', [], 1000 * 1 * 1 + 200, 'tier 1-100, polos'],
            [101, 'a5', 's1', [], 800 * 1 * 1 + 200, 'tepat melewati batas tier'],
            [100, 'a4', 's2', ['f1'], 1000 * 2 * 1.5 + 200 + 300, 'semua opsi, tier 1'],
            [101, 'a4', 's2', ['f1'], 800 * 2 * 1.5 + 200 + 300, 'semua opsi, tier 2'],
            [500, 'a4', 's1', ['f1'], 800 * 2 * 1 + 200 + 300, 'batas atas tier 2'],
        ];
        foreach ($kasus as [$qty, $ukuran, $sisi, $fin, $satuan, $ket]) {
            [$status, $body] = $this->pesan($t, $a, [$item($qty, $ukuran, $sisi, $fin)]);
            $this->assertSame(201, $status, $ket);
            $this->assertEquals($satuan * $qty, $body['data']['subtotal'], "subtotal {$ket}");
            $this->assertEquals($satuan, $body['data']['items'][0]['harga_satuan'], "harga satuan {$ket}");
        }
    }

    #[TestDox('UAT-02 Pendaftaran dengan email yang sudah terdaftar ditolak dan tidak membuat akun baru')]
    public function test_uat_02_registrasi_email_duplikat_ditolak(): void
    {
        $this->makeUser('customer', 'budi@email.com');
        $jumlah = User::count();

        [$status, $body] = $this->api('POST', '/auth/register', ['nama' => 'Budi 2', 'email' => 'budi@email.com', 'password' => 'abcdef', 'password_confirmation' => 'abcdef']);

        $this->assertSame(422, $status);
        $this->assertSame('Email sudah terdaftar', $body['errors']['email'][0]);
        $this->assertSame($jumlah, User::count());
    }

    // ------------------------------------------------------------ KERANJANG & CHECKOUT

    #[TestDox('UAT-03 Kode promo: batas minimal belanja, plafon diskon, dan total tidak pernah negatif')]
    public function test_uat_03_promo_batas_minimal_plafon_dan_tidak_negatif(): void
    {
        $admin = $this->tokenOf($this->makeUser('admin'));
        $t = $this->customerToken($this->makeUser('customer'));
        $this->buatPromo($admin, ['kode' => 'WELCOME10', 'tipe' => 'percentage', 'diskon' => 10, 'min_beli' => 100000, 'maks_diskon' => 50000]);
        $this->buatPromo($admin, ['kode' => 'BISNIS100K', 'diskon' => 100000, 'min_beli' => 2000000]);
        $this->buatPromo($admin, ['kode' => 'GEDE', 'diskon' => 5000000]);
        $cek = fn (string $kode, int $amount) => $this->api('POST', '/promos/validate', ['kode' => $kode, 'amount' => $amount], $t);

        $this->assertSame(400, $cek('WELCOME10', 99999)[0], 'tepat di bawah minimal ditolak');
        $this->assertSame(200, $cek('WELCOME10', 100000)[0], 'tepat di minimal diterima');
        $this->assertEquals(10000, $cek('WELCOME10', 100000)[1]['data']['diskon']);
        $this->assertEquals(50000, $cek('WELCOME10', 2000000)[1]['data']['diskon'], 'diskon dibatasi plafon');
        $this->assertSame(400, $cek('BISNIS100K', 1999999)[0]);
        $this->assertSame(200, $cek('BISNIS100K', 2000000)[0]);
        $this->assertSame(404, $cek('NGAWUR', 1000)[0], 'kode tidak dikenal');
        $this->assertEquals(0, $cek('GEDE', 85000)[1]['data']['final_amount'], 'potongan lebih besar dari belanja: total 0, bukan negatif');

        // sama di checkout (server menghitung ulang, tidak percaya klien)
        $produk = $this->produkCetak();
        $c = $this->makeUser('customer');
        $a = $this->alamat($c);
        [$s, $b] = $this->pesan($this->customerToken($c), $a, [['produk_id' => $produk->id, 'jumlah' => 1]], 'BISNIS100K');
        $this->assertSame(422, $s);
        $this->assertStringContainsString('Minimal pembelian', $b['message']);
        [$s, $b] = $this->pesan($this->customerToken($c), $a, [['produk_id' => $produk->id, 'jumlah' => 1]], 'GEDE');
        $this->assertSame(201, $s);
        $this->assertEquals($b['data']['subtotal'], $b['data']['diskon'], 'diskon dipotong sebesar subtotal');
        $this->assertGreaterThanOrEqual(0, $b['data']['total']);
    }

    #[TestDox('UAT-04 Pelanggan tidak dapat membuka detail pesanan milik pelanggan lain lewat id maupun nomor')]
    public function test_uat_04_pesanan_orang_lain_tidak_bisa_dibuka(): void
    {
        $pemilik = $this->makeUser('customer');
        $lain = $this->makeUser('customer');
        $produk = $this->produkCetak();
        [, $b] = $this->pesan($this->customerToken($pemilik), $this->alamat($pemilik), [['produk_id' => $produk->id, 'jumlah' => 5]]);
        $id = $b['data']['id'];
        $nomor = $b['data']['nomor_pesanan'];
        $tl = $this->customerToken($lain);

        $this->assertSame(404, $this->api('GET', "/orders/{$id}", [], $tl)[0]);
        $this->assertSame(404, $this->api('GET', "/orders/number/{$nomor}", [], $tl)[0]);
        $this->assertSame(401, $this->api('GET', "/orders/{$id}")[0], 'tanpa token');
        $this->assertSame(200, $this->api('GET', "/orders/{$id}", [], $this->customerToken($pemilik))[0], 'pemilik tetap bisa');
        $ids = array_column($this->api('GET', '/my-orders', [], $tl)[1]['data'], 'id');
        $this->assertNotContains($id, $ids);
    }

    // ------------------------------------------------------------ LOGIN & KEAMANAN

    #[TestDox('UAT-05 Lima kali password salah di login admin mengunci sementara (2 menit), password benar pun ditolak')]
    public function test_uat_05_rate_limit_login_admin(): void
    {
        $admin = $this->makeUser('admin', 'admin-uji@test.id');

        for ($i = 1; $i <= 4; $i++) {
            $this->assertSame(401, $this->api('POST', '/auth/admin/login', ['email' => $admin->email, 'password' => 'salah' . $i])[0], "gagal ke-{$i}");
        }
        [$s5, $b5] = $this->api('POST', '/auth/admin/login', ['email' => $admin->email, 'password' => 'salah5']);
        $this->assertSame(429, $s5);
        $this->assertStringContainsString('2 menit', $b5['message']);

        [$benar, $b] = $this->api('POST', '/auth/admin/login', ['email' => $admin->email, 'password' => self::PASSWORD]);
        $this->assertSame(429, $benar, 'password benar saat terkunci tetap ditolak');
        $this->assertArrayNotHasKey('token', $b['data'] ?? []);
    }

    #[TestDox('UAT-06 2FA: kode TOTP 6 digit berfungsi, kode pemulihan hanya valid satu kali')]
    public function test_uat_06_dua_faktor_dan_kode_pemulihan_sekali_pakai(): void
    {
        $admin = $this->makeUser('admin');
        $tok = $this->tokenOf($admin);
        [, $setup] = $this->api('POST', '/auth/two-factor/setup', [], $tok);
        $secret = $setup['data']['secret'];
        [$s, $enable] = $this->api('POST', '/auth/two-factor/enable', ['code' => Totp::code($secret, Totp::stepAt())], $tok);
        $this->assertSame(200, $s);
        $kodePulih = $enable['data']['recovery_codes'];
        $tantangan = function () use ($admin) {
            [, $b] = $this->api('POST', '/auth/admin/login', ['email' => $admin->email, 'password' => self::PASSWORD]);
            $this->assertTrue($b['data']['two_factor_required'], 'password benar + 2FA aktif: belum ada token akses');

            return $b['data']['challenge_token'];
        };

        $this->assertSame(422, $this->api('POST', '/auth/admin/login/two-factor', ['challenge_token' => $tantangan(), 'code' => '000000'])[0], 'kode salah');
        $this->assertSame(200, $this->api('POST', '/auth/admin/login/two-factor', ['challenge_token' => $tantangan(), 'code' => Totp::code($secret, Totp::stepAt() + 1)])[0], 'TOTP benar');
        $this->assertSame(200, $this->api('POST', '/auth/admin/login/two-factor', ['challenge_token' => $tantangan(), 'code' => $kodePulih[0]])[0], 'kode pemulihan pertama kali');
        $this->assertSame(422, $this->api('POST', '/auth/admin/login/two-factor', ['challenge_token' => $tantangan(), 'code' => $kodePulih[0]])[0], 'kode pemulihan yang sama ke-2 kali ditolak');
    }

    // ------------------------------------------------------------ PESANAN & STOK

    #[TestDox('UAT-07 Stok produk retail berkurang sekali saat Dalam Produksi dan kembali saat pesanan dibatalkan')]
    public function test_uat_07_stok_berkurang_saat_produksi_dan_kembali_saat_batal(): void
    {
        $token = $this->tokenOf($this->makeUser('admin'));
        $retail = $this->makeProduct('Pulpen', true, 20);
        $o = $this->makeOrder([[$retail, 6]], 'pending_payment');

        $this->setStatus($o, 'payment_verified', $token);
        $this->stokHarus($retail, 20);
        $this->setStatus($o, 'in_production', $token);
        $this->stokHarus($retail, 14);
        $this->setStatus($o, 'shipped', $token);
        $this->setStatus($o, 'shipped', $token);
        $this->stokHarus($retail, 14);
        $this->setStatus($o, 'cancelled', $token);
        $this->stokHarus($retail, 20);
        $this->setStatus($o, 'cancelled', $token);
        $this->stokHarus($retail, 20);
    }

    #[TestDox('UAT-08 Penyesuaian stok keluar 10 saat stok 3 ditolak dan stok tetap 3')]
    public function test_uat_08_stok_tidak_boleh_minus_lewat_penyesuaian_manual(): void
    {
        $token = $this->tokenOf($this->makeUser('admin'));
        $p = $this->makeProduct('Stapler', true, 3);

        [$status, $body] = $this->api('POST', "/admin/stock/{$p->id}/adjust", ['jumlah' => -10, 'catatan' => 'uji keluar 10'], $token);

        $this->assertSame(422, $status);
        $this->assertStringContainsString('minus', $body['message']);
        $this->assertSame(3, $this->stokOf($p));
        $this->assertSame(0, StockMovement::count(), 'penolakan tidak meninggalkan mutasi');
    }

    #[TestDox('UAT-09 Alur opname: hanya Super Admin yang dapat mengesahkan/menolak, admin biasa 403')]
    public function test_uat_09_hak_akses_pengesahan_opname(): void
    {
        $admin = $this->tokenOf($this->makeUser('admin'));
        $super = $this->tokenOf($this->makeUser('super_admin'));
        $p = $this->makeProduct('Pulpen', true, 12);
        $op = $this->opnameDiajukan($admin, [$p->nama => 10]);

        $this->assertSame(403, $this->api('POST', "/admin/stock-opnames/{$op}/approve", [], $admin)[0]);
        $this->assertSame(403, $this->api('POST', "/admin/stock-opnames/{$op}/reject", ['alasan' => 'x'], $admin)[0]);
        $this->assertSame(12, $this->stokOf($p), 'stok belum berubah');
        $this->assertSame(200, $this->api('POST', "/admin/stock-opnames/{$op}/approve", [], $super)[0]);
        $this->assertSame(10, $this->stokOf($p));
    }

    #[TestDox('UAT-10 API admin butuh token+peran; per_page berlebihan dibatasi maksimum 100')]
    public function test_uat_10_otorisasi_api_dan_batas_paginasi(): void
    {
        $admin = $this->tokenOf($this->makeUser('admin'));
        $pelanggan = $this->customerToken($this->makeUser('customer'));

        $this->assertSame(401, $this->api('GET', '/admin/orders')[0], 'tanpa token');
        $this->assertSame(403, $this->api('GET', '/admin/orders', [], $pelanggan)[0], 'token pelanggan');
        $this->assertSame(200, $this->api('GET', '/admin/orders', [], $admin)[0]);
        $this->assertSame(403, $this->api('GET', '/admin/settings', [], $admin)[0], 'admin non-super');
        $this->makeProduct('A', false);
        [$s, $b] = $this->api('GET', '/products?per_page=100000');
        $this->assertSame(200, $s);
        $this->assertSame(100, $b['meta']['per_page']);
    }

    // ------------------------------------------------------------ KERANJANG, CHECKOUT, NEWSLETTER

    #[TestDox('UAT-11/12 Checkout butuh login; pesanan terbentuk berstatus Menunggu Pembayaran; alamat orang lain & keranjang kosong ditolak')]
    public function test_uat_11_12_checkout_wajib_login_dan_status_awal(): void
    {
        $c = $this->makeUser('customer');
        $lain = $this->makeUser('customer');
        $a = $this->alamat($c);
        $p = $this->produkCetak();
        $item = [['produk_id' => $p->id, 'jumlah' => 3]];

        $this->assertSame(401, $this->api('POST', '/orders', ['items' => $item])[0], 'tanpa login ditolak');
        $t = $this->customerToken($c);
        $this->assertSame(422, $this->pesan($t, $this->alamat($lain), $item)[0], 'alamat milik orang lain');
        $this->assertSame(422, $this->api('POST', '/orders', ['alamat_pengiriman_id' => $a->id, 'metode_pengiriman_id' => 'jne_reg', 'metode_pembayaran' => 'bank_transfer', 'items' => []], $t)[0], 'keranjang kosong');

        [$s, $b] = $this->pesan($t, $a, $item);
        $this->assertSame(201, $s);
        $this->assertSame('pending_payment', $b['data']['status']);
        $this->assertSame('pending', $b['data']['status_bayar']);
        $this->assertEquals($b['data']['subtotal'] + $b['data']['biaya_kirim'] - $b['data']['diskon'], $b['data']['total'], 'total = subtotal + ongkir - diskon');
    }

    #[TestDox('UAT-13 Newsletter: email yang sama (beda huruf besar) hanya tersimpan sekali dan tampil sekali di ekspor')]
    public function test_uat_13_newsletter_tanpa_duplikat(): void
    {
        $admin = $this->tokenOf($this->makeUser('admin'));

        [, $pertama] = $this->api('POST', '/newsletter/subscribe', ['email' => 'Baru@Contoh.com']);
        [$s, $kedua] = $this->api('POST', '/newsletter/subscribe', ['email' => 'baru@contoh.com']);

        $this->assertStringContainsString('berhasil', $pertama['message']);
        $this->assertSame(200, $s);
        $this->assertStringContainsString('sudah terdaftar', $kedua['message']);
        $emails = array_column($this->api('GET', '/admin/newsletter/export', [], $admin)[1]['data']['subscribers'], 'email');
        $this->assertSame(['baru@contoh.com'], $emails);
    }

    // ------------------------------------------------------------ LOGIN ADMIN & PERAN

    #[TestDox('UAT-14 Pelanggan tidak dapat login admin maupun memakai token pelanggan di API admin; staf ditolak di login toko')]
    public function test_uat_14_isolasi_peran(): void
    {
        $c = $this->makeUser('customer', 'budi@email.com');
        $staf = $this->makeUser('admin');

        [$s, $b] = $this->api('POST', '/auth/admin/login', ['email' => $c->email, 'password' => self::PASSWORD]);
        $this->assertSame(403, $s);
        $this->assertSame('Anda tidak memiliki akses admin', $b['message']);
        $this->assertSame(403, $this->api('GET', '/admin/customers', [], $this->customerToken($c))[0]);
        $this->assertSame(403, $this->api('POST', '/auth/login', ['email' => $staf->email, 'password' => self::PASSWORD])[0], 'staf tak boleh masuk lewat toko');
    }

    #[TestDox('UAT-15 Lima kode OTP salah mengunci akun 15 menit walau kode berikutnya benar')]
    public function test_uat_15_kunci_sementara_otp_salah(): void
    {
        $admin = $this->makeUser('admin');
        $tok = $this->tokenOf($admin);
        $secret = $this->api('POST', '/auth/two-factor/setup', [], $tok)[1]['data']['secret'];
        $this->api('POST', '/auth/two-factor/enable', ['code' => Totp::code($secret, Totp::stepAt())], $tok);
        [, $b] = $this->api('POST', '/auth/admin/login', ['email' => $admin->email, 'password' => self::PASSWORD]);
        $tantangan = $b['data']['challenge_token'];

        for ($i = 1; $i <= 5; $i++) {
            $this->assertSame(422, $this->api('POST', '/auth/admin/login/two-factor', ['challenge_token' => $tantangan, 'code' => '000000'])[0], "OTP salah ke-{$i}");
        }
        [$s, $body] = $this->api('POST', '/auth/admin/login/two-factor', ['challenge_token' => $tantangan, 'code' => Totp::code($secret, Totp::stepAt() + 1)]);

        $this->assertSame(429, $s);
        $this->assertStringContainsString('Terlalu banyak percobaan', $body['message']);
        $this->assertStringContainsString('15 menit', $body['message']);
    }

    // ------------------------------------------------------------ PRODUK & PROMO

    #[TestDox('UAT-16 Produk nonaktif hilang dari katalog publik (termasuk filter terlaris), tak bisa dipesan, tetap ada di menu Stok')]
    public function test_uat_16_produk_nonaktif_tersinkron(): void
    {
        $admin = $this->tokenOf($this->makeUser('admin'));
        $p = $this->makeProduct('Pulpen Terlaris', true, 8);
        $p->terlaris = true;
        $p->save();
        $c = $this->makeUser('customer');
        $katalog = fn (string $q) => array_column($this->api('GET', '/products?' . $q . '&per_page=100')[1]['data'], 'id');
        $this->assertContains($p->id, $katalog('active=true&best_seller=1'), 'aktif: tampil');

        $this->assertSame(200, $this->api('PUT', "/admin/products/{$p->id}", ['aktif' => false], $admin)[0]);

        $this->assertNotContains($p->id, $katalog('active=true'));
        $this->assertNotContains($p->id, $katalog('active=true&best_seller=1'));
        $this->assertSame(404, $this->api('GET', "/products/{$p->id}")[0]);
        $this->assertSame(422, $this->pesan($this->customerToken($c), $this->alamat($c), [['produk_id' => $p->id, 'jumlah' => 1]])[0]);
        $stok = collect($this->api('GET', '/admin/stock?per_page=100', [], $admin)[1]['data'])->firstWhere('id', $p->id);
        $this->assertNotNull($stok, 'produk nonaktif tetap muncul di menu Stok');
        $this->assertSame(8, $stok['stok']);
    }

    #[TestDox('UAT-17 Kode promo duplikat (juga beda huruf besar/kecil) ditolak 422; promo nonaktif/kuota habis ditolak di checkout')]
    public function test_uat_17_promo_duplikat_nonaktif_dan_kuota(): void
    {
        $admin = $this->tokenOf($this->makeUser('admin'));
        $c = $this->makeUser('customer');
        $t = $this->customerToken($c);
        $a = $this->alamat($c);
        $item = [['produk_id' => $this->produkCetak()->id, 'jumlah' => 100]];
        [, $w] = $this->buatPromo($admin, ['kode' => 'WELCOME10']);

        $this->assertSame(422, $this->buatPromo($admin, ['kode' => 'WELCOME10'])[0], 'kode sama persis');
        $this->assertSame(422, $this->buatPromo($admin, ['kode' => 'welcome10'])[0], 'beda huruf besar/kecil (sebelumnya error 500)');
        $this->assertSame(422, $this->buatPromo($admin, ['kode' => ' WelCome10 '])[0], 'dengan spasi di tepi');

        $this->api('PUT', "/admin/promos/{$w['data']['id']}", ['aktif' => false], $admin);
        [$s, $b] = $this->pesan($t, $a, $item, 'WELCOME10');
        $this->assertSame(422, $s, 'promo nonaktif');
        $this->assertStringContainsString('tidak valid', $b['message']);

        $this->buatPromo($admin, ['kode' => 'KUOTA1', 'batas_penggunaan' => 1]);
        $this->assertSame(201, $this->pesan($t, $a, $item, 'KUOTA1')[0], 'pemakaian ke-1');
        $this->assertSame(422, $this->pesan($t, $a, $item, 'KUOTA1')[0], 'kuota habis');
    }

    // ------------------------------------------------------------ STOCK OPNAME

    #[TestDox('UAT-18 Opname: tidak boleh ada dua sesi terbuka, hasil hitung negatif/pecahan ditolak, ajukan butuh semua baris terhitung')]
    public function test_uat_18_validasi_opname(): void
    {
        $token = $this->tokenOf($this->makeUser('admin'));
        $this->makeProduct('Pulpen', true, 12);
        $this->makeProduct('Buku', true, 7);

        [$s, $op] = $this->api('POST', '/admin/stock-opnames', [], $token);
        $this->assertSame(201, $s);
        $this->assertSame(409, $this->api('POST', '/admin/stock-opnames', [], $token)[0], 'sesi kedua saat draft terbuka');
        $baris = $this->api('GET', "/admin/stock-opnames/{$op['data']['id']}/items", [], $token)[1]['data'];
        $put = fn (array $row) => $this->api('PUT', "/admin/stock-opnames/{$op['data']['id']}/items", ['items' => [$row]], $token)[0];

        $this->assertSame(422, $put(['id' => $baris[0]['id'], 'stok_fisik' => -1]), 'negatif');
        $this->assertSame(422, $put(['id' => $baris[0]['id'], 'stok_fisik' => 2.5]), 'pecahan');
        $this->assertSame(200, $put(['id' => $baris[0]['id'], 'stok_fisik' => 5]));
        $this->assertSame(422, $this->api('POST', "/admin/stock-opnames/{$op['data']['id']}/submit", [], $token)[0], 'masih ada baris belum dihitung');
    }

    #[TestDox('UAT-19 Pengesahan opname menerapkan selisih sebagai delta; bila ada produk jadi minus, seluruhnya dibatalkan')]
    public function test_uat_19_pengesahan_opname_delta_dan_atomik(): void
    {
        $admin = $this->tokenOf($this->makeUser('admin'));
        $super = $this->tokenOf($this->makeUser('super_admin'));
        $a = $this->makeProduct('Produk A', true, 5);
        $b = $this->makeProduct('Produk B', true, 5);

        // kasus normal: dihitung 7 dari 5 (+2); sementara ada pesanan yang memotong 1 -> hasil 4 + 2 = 6
        $op1 = $this->opnameDiajukan($admin, ['Produk A' => 7, 'Produk B' => 5]);
        $o = $this->makeOrder([[$a, 1]]);
        $this->setStatus($o, 'in_production', $admin);
        $this->assertSame(200, $this->api('POST', "/admin/stock-opnames/{$op1}/approve", [], $super)[0]);
        $this->assertSame(6, $this->stokOf($a), 'delta +2 diterapkan ke stok terkini, pesanan tidak tertimpa');
        $this->assertSame(409, $this->api('POST', "/admin/stock-opnames/{$op1}/approve", [], $super)[0], 'pengesahan hanya sekali');

        // kasus gagal: A dihitung 0 (-6) tetapi pesanan memotong 4 saat menunggu -> A akan -4; B (+3) tidak boleh ikut berubah
        $op2 = $this->opnameDiajukan($admin, ['Produk A' => 0, 'Produk B' => 8]);
        $o2 = $this->makeOrder([[$a, 4]]);
        $this->setStatus($o2, 'in_production', $admin);
        $this->assertSame(2, $this->stokOf($a));
        [$s] = $this->api('POST', "/admin/stock-opnames/{$op2}/approve", [], $super);

        $this->assertNotSame(200, $s);
        $this->assertSame(2, $this->stokOf($a), 'A tidak berubah');
        $this->assertSame(5, $this->stokOf($b), 'B tidak ikut berubah (semua-atau-tidak-sama-sekali)');
        $this->assertSame('submitted', StockOpname::find($op2)->status);
    }

    // ------------------------------------------------------------ BACKEND & API

    #[TestDox('UAT-20 Reset password publik tak boleh menyentuh akun admin; stok akhir = stok awal + total seluruh mutasi')]
    public function test_uat_20_reset_publik_dan_saldo_stok_konsisten(): void
    {
        $adminUser = $this->makeUser('admin', 'admin-uji@test.id');
        $admin = $this->tokenOf($adminUser);
        $super = $this->tokenOf($this->makeUser('super_admin'));

        [$s, $b] = $this->api('POST', '/auth/reset-password', ['email' => $adminUser->email, 'password' => 'hack1234', 'password_confirmation' => 'hack1234']);
        $this->assertSame(403, $s);
        $this->assertTrue(Hash::check(self::PASSWORD, $adminUser->fresh()->password), 'password admin tidak berubah');

        $p = $this->makeProduct('Pulpen', true, 20);                       // stok awal 20 (tanpa mutasi)
        $this->api('POST', "/admin/stock/{$p->id}/adjust", ['jumlah' => 10, 'catatan' => 'barang masuk'], $admin);       // 30
        $o = $this->makeOrder([[$p, 7]]);
        $this->setStatus($o, 'in_production', $admin);                    // 23
        $this->setStatus($o, 'cancelled', $admin);                         // 30
        $this->setStatus($o, 'in_production', $admin);                    // 23
        $op = $this->opnameDiajukan($admin, ['Pulpen' => 20]);             // selisih -3
        $this->api('POST', "/admin/stock-opnames/{$op}/approve", [], $super);   // 20

        $totalMutasi = (int) StockMovement::where('produk_id', $p->id)->sum('jumlah');
        $this->assertSame(20, $this->stokOf($p));
        $this->assertSame($this->stokOf($p), 20 + $totalMutasi, 'stok akhir = stok awal (20) + jumlah seluruh mutasi');
    }

    // ------------------------------------------------------------ helper opname

    /** Membuat sesi opname, mengisi hasil hitung per nama produk, lalu mengajukan. Mengembalikan id opname. */
    private function opnameDiajukan(string $token, array $hitung): string
    {
        $op = $this->api('POST', '/admin/stock-opnames', [], $token)[1]['data'];
        $rows = [];
        foreach ($this->api('GET', "/admin/stock-opnames/{$op['id']}/items", [], $token)[1]['data'] as $i) {
            $rows[] = ['id' => $i['id'], 'stok_fisik' => $hitung[$i['produk_nama']] ?? $i['stok_sistem']];
        }
        $this->assertSame(200, $this->api('PUT', "/admin/stock-opnames/{$op['id']}/items", ['items' => $rows], $token)[0]);
        $this->assertSame(200, $this->api('POST', "/admin/stock-opnames/{$op['id']}/submit", [], $token)[0]);

        return $op['id'];
    }
}
