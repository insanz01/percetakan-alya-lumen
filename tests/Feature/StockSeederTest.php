<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockOpname;
use Database\Seeders\CategorySeeder;
use Database\Seeders\OrderSeeder;
use Database\Seeders\ProductSeeder;
use Database\Seeders\StockOpnameSeeder;
use Database\Seeders\StockSeeder;
use Database\Seeders\UserSeeder;

/** Data contoh stok harus konsisten dengan aturan aplikasi (stok = total mutasi, tanpa minus, opname contoh sudah disahkan). */
class StockSeederTest extends StockTestCase
{
    private function seedAll(): void
    {
        foreach ([UserSeeder::class, CategorySeeder::class, ProductSeeder::class, StockSeeder::class, OrderSeeder::class, StockOpnameSeeder::class] as $s) {
            $this->artisan('db:seed', ['--class' => $s]);
        }
    }

    public function test_seeder_membuat_produk_retail_dengan_stok_sesuai_total_mutasi(): void
    {
        $this->seedAll();

        $retail = Product::where('produk_retail', true)->get()->each->makeVisible('stok');
        $this->assertGreaterThanOrEqual(5, $retail->count());
        foreach ($retail as $p) {
            $this->assertSame((int) StockMovement::where('produk_id', $p->id)->sum('jumlah'), (int) $p->stok, "stok {$p->nama} harus = jumlah mutasi");
            $this->assertGreaterThanOrEqual(0, (int) $p->stok);
        }
        $this->assertTrue($retail->contains(fn ($p) => $p->stok <= $p->stok_minimum), 'ada produk menipis untuk contoh peringatan');
    }

    public function test_pesanan_contoh_memotong_stok_dan_opname_contoh_sudah_disahkan(): void
    {
        $this->seedAll();

        $this->assertGreaterThan(0, StockMovement::where('tipe', 'order_deduct')->count());
        $this->assertSame(1, StockOpname::count());
        $this->assertSame(StockOpname::APPROVED, StockOpname::first()->status);
        $this->assertSame(0, StockOpname::whereIn('status', ['draft', 'submitted'])->count(), 'tidak menyisakan opname terbuka');
    }

    public function test_seeder_idempoten(): void
    {
        $this->seedAll();
        $before = StockMovement::count();

        $this->artisan('db:seed', ['--class' => StockSeeder::class]);
        $this->artisan('db:seed', ['--class' => StockOpnameSeeder::class]);

        $this->assertSame($before, StockMovement::count());
        $this->assertSame(1, StockOpname::count());
    }
}
