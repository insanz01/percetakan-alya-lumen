<?php

namespace Database\Seeders;

use App\Models\StockOpname;
use App\Models\User;
use App\Services\StockOpnameService;
use Illuminate\Database\Seeder;

/**
 * Satu stock opname contoh yang SUDAH disahkan (lewat service yang sama dengan aplikasi), agar riwayat opname
 * dan mutasi bertipe "opname" ada. Sengaja tidak menyisakan opname terbuka: hanya satu yang boleh berjalan,
 * sehingga admin bebas membuat opname baru saat mencoba.
 * Dijalankan SETELAH OrderSeeder supaya selisih dihitung dari stok terkini.
 */
class StockOpnameSeeder extends Seeder
{
    public function run(): void
    {
        if (StockOpname::exists()) {
            echo "Stock opname already seeded, skipping.\n";
            return;
        }
        $admin = User::where('peran', 'admin')->first();
        $boss = User::where('peran', 'super_admin')->first();
        if (!$admin || !$boss) {
            return;
        }

        $svc = app(StockOpnameService::class);
        try {
            $opname = $svc->create($admin, null, 'Opname contoh (seed)');
        } catch (\App\Support\StockException $e) {
            echo "  Tidak ada produk retail, opname dilewati.\n";
            return;
        }

        // Hitung fisik: kurang 2 pada produk pertama, sisanya sama dengan sistem.
        $rows = [];
        foreach ($opname->items()->get() as $i => $item) {
            $rows[] = ['id' => $item->id, 'stok_fisik' => max(0, $item->stok_sistem - ($i === 0 ? 2 : 0)), 'catatan' => $i === 0 ? 'Selisih: barang rusak' : null];
        }
        $svc->saveCounts($opname, $rows);
        $svc->submit($opname, $admin);
        $svc->approve($opname->fresh(), $boss);
        echo "  - {$opname->nomor} disahkan.\n";
    }
}
