<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\StockService;
use Illuminate\Database\Seeder;

/**
 * Produk retail (ATK) beserta stok awal. Dijalankan SEBELUM OrderSeeder agar pesanan contoh
 * bisa memuat produk retail dan mengurangi stok lewat StockService (jejak mutasi terbentuk).
 * Stok tidak diisi lewat create(): kolom stok bukan fillable, perubahannya wajib tercatat di stock_movements.
 */
class StockSeeder extends Seeder
{
    /** [nama, slug, harga, stok awal, stok minimum] - satu produk sengaja menipis agar peringatan stok terlihat. */
    private const PRODUCTS = [
        ['Pulpen Gel Hitam 0.5mm', 'pulpen-gel-hitam', 3500, 200, 50],
        ['Buku Tulis Sidu 38 Lembar', 'buku-tulis-sidu-38', 4500, 120, 40],
        ['Map Folder Plastik', 'map-folder-plastik', 2500, 80, 30],
        ['Lakban Bening 48mm', 'lakban-bening-48', 9000, 25, 20],
        ['Stapler Kecil', 'stapler-kecil', 12000, 6, 10],
    ];

    public function run(): void
    {
        if (StockMovement::exists()) {
            echo "Stock already seeded, skipping.\n";
            return;
        }
        $category = Category::where('slug', 'atk-perlengkapan')->first();
        $actor = User::where('peran', 'super_admin')->first();
        if (!$category || !$actor) {
            echo "Kategori ATK / super admin tidak ada. Skipping stock seeder.\n";
            return;
        }

        $stock = app(StockService::class);
        foreach (self::PRODUCTS as [$nama, $slug, $harga, $stok, $minimum]) {
            $product = Product::where('slug', $slug)->first() ?? new Product();
            $product->fill([
                'kategori_id' => $category->id, 'nama' => $nama, 'slug' => $slug, 'harga_dasar' => $harga,
                'deskripsi_singkat' => $nama, 'produk_retail' => true, 'aktif' => true,
            ]);
            $product->stok = 0;
            $product->stok_minimum = $minimum;
            $product->save();

            $stock->adjust($product, $stok, StockMovement::TIPE_MANUAL, $actor, 'Stok awal (seed)');
            echo "  - {$nama}: stok {$stok} (minimum {$minimum})\n";
        }
    }
}
