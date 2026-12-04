<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stok produk retail + stock opname.
 *  - products.stok / stok_minimum : stok terkini (HANYA berubah lewat stock_movements, bukan lewat form produk)
 *  - orders.stok_dikurangi_pada   : penanda pesanan sudah mengurangi stok (agar tidak ganda & bisa dikembalikan saat batal)
 *  - stock_movements              : jejak audit setiap perubahan stok
 *  - stock_opnames / items        : sesi penghitungan fisik (draft -> submitted -> approved) beserta snapshot stok sistem
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->integer('stok')->default(0);
            $table->integer('stok_minimum')->default(0);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('stok_dikurangi_pada')->nullable();
        });

        // Pesanan yang SUDAH berstatus produksi ke atas sebelum pelacakan stok ada dianggap sudah diperhitungkan.
        // Tanpa ini, perubahan status berikutnya (mis. in_production -> finishing) akan mengurangi stok untuk pesanan lama.
        DB::table('orders')
            ->whereIn('status', ['in_production', 'finishing', 'shipped', 'delivered'])
            ->update(['stok_dikurangi_pada' => Carbon::now()]);

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('produk_id')->nullable();          // null bila produk dihapus; nama tetap tersimpan
            $table->string('produk_nama');
            $table->string('tipe');                          // order_deduct | order_restock | manual | opname
            $table->integer('jumlah');                       // bertanda: + masuk, - keluar
            $table->integer('stok_sebelum');
            $table->integer('stok_sesudah');
            $table->string('referensi_tipe')->nullable();    // pesanan | opname
            $table->uuid('referensi_id')->nullable();
            $table->text('catatan')->nullable();
            $table->uuid('user_id')->nullable();             // pelaku (null = sistem)
            $table->string('user_nama')->nullable();
            $table->timestamps();

            $table->index(['produk_id', 'created_at']);
            $table->index(['referensi_tipe', 'referensi_id']);
            $table->foreign('produk_id')->references('id')->on('products')->nullOnDelete();
        });

        Schema::create('stock_opnames', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('nomor')->unique();
            $table->string('status')->default('draft');      // draft | submitted | approved | cancelled
            $table->text('catatan')->nullable();
            $table->uuid('dibuat_oleh')->nullable();
            $table->string('dibuat_oleh_nama')->nullable();
            $table->uuid('diajukan_oleh')->nullable();
            $table->string('diajukan_oleh_nama')->nullable();
            $table->timestamp('diajukan_pada')->nullable();
            $table->uuid('disahkan_oleh')->nullable();
            $table->string('disahkan_oleh_nama')->nullable();
            $table->timestamp('disahkan_pada')->nullable();
            $table->uuid('ditolak_oleh')->nullable();
            $table->string('ditolak_oleh_nama')->nullable();
            $table->timestamp('ditolak_pada')->nullable();
            $table->text('ditolak_alasan')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_opname_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('opname_id');
            $table->uuid('produk_id')->nullable();
            $table->string('produk_nama');
            $table->integer('stok_sistem');                  // snapshot saat opname dibuat
            $table->integer('stok_fisik')->nullable();       // hasil hitung; null = belum dihitung
            $table->text('catatan')->nullable();
            $table->timestamps();

            $table->unique(['opname_id', 'produk_id']);
            $table->foreign('opname_id')->references('id')->on('stock_opnames')->cascadeOnDelete();
            $table->foreign('produk_id')->references('id')->on('products')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_opname_items');
        Schema::dropIfExists('stock_opnames');
        Schema::dropIfExists('stock_movements');
        $this->dropColumns('orders', ['stok_dikurangi_pada']);
        $this->dropColumns('products', ['stok', 'stok_minimum']);
    }

    /**
     * Hapus kolom dengan aman. Di SQLite, Schema::dropColumn (Doctrine) MEMBANGUN ULANG tabel; dengan foreign key
     * cascade itu ikut menghapus data anak (pesanan, item pesanan, alamat). DROP COLUMN native (SQLite >= 3.35) tidak.
     */
    private function dropColumns(string $table, array $columns): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            foreach ($columns as $column) {
                DB::statement("ALTER TABLE \"{$table}\" DROP COLUMN \"{$column}\"");
            }

            return;
        }

        Schema::table($table, function (Blueprint $t) use ($columns) {
            $t->dropColumn($columns);
        });
    }
};
