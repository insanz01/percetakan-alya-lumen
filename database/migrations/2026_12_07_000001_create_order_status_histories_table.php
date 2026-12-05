<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Riwayat perubahan status pesanan (untuk timeline pelanggan & audit admin). */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('order_status_histories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('pesanan_id');
            $table->string('status');
            $table->text('catatan')->nullable();
            $table->string('user_nama')->nullable(); // pelaku (null = sistem/pelanggan sendiri)
            $table->timestamps();

            $table->index(['pesanan_id', 'created_at']);
            $table->foreign('pesanan_id')->references('id')->on('orders')->onDelete('cascade');
        });

        // Pesanan lama: satu entri berisi status terakhirnya, agar timeline tidak kosong.
        foreach (DB::table('orders')->get(['id', 'status', 'created_at']) as $o) {
            DB::table('order_status_histories')->insert([
                'id' => (string) \Illuminate\Support\Str::uuid(), 'pesanan_id' => $o->id, 'status' => $o->status,
                'created_at' => $o->created_at, 'updated_at' => $o->created_at,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('order_status_histories');
    }
};
