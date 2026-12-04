<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kolom verifikasi dua langkah (TOTP) pada tabel users.
 *  - two_factor_secret          : rahasia TOTP, TERENKRIPSI (APP_KEY)
 *  - two_factor_recovery_codes  : JSON daftar hash kode pemulihan sekali pakai
 *  - two_factor_last_step       : langkah waktu terakhir yang dipakai (cegah kode dipakai ulang)
 *  - two_factor_failed_attempts / two_factor_locked_until : pembatasan percobaan salah
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('two_factor_enabled')->default(false);
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->unsignedBigInteger('two_factor_last_step')->nullable();
            $table->unsignedSmallInteger('two_factor_failed_attempts')->default(0);
            $table->timestamp('two_factor_locked_until')->nullable();
        });
    }

    public function down(): void
    {
        $this->dropColumns('users', [
            'two_factor_enabled', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at',
            'two_factor_last_step', 'two_factor_failed_attempts', 'two_factor_locked_until',
        ]);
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
