<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Model Setting: penyimpanan pengaturan toko/situs dengan pola key-value.
 *
 * Tabel: settings. Satu baris = satu pengaturan.
 * Kolom: kunci (nama unik, mis. 'store_name'), nilai (selalu disimpan sebagai teks),
 * tipe (string/boolean/json/integer, menentukan cara membaca nilai), grup (pengelompokan, mis. 'content').
 * Tidak memakai UUID; tidak ada relasi, $hidden, atau $casts (konversi tipe dilakukan manual di getValue).
 */
class Setting extends Model
{
    /**
     * $fillable: kolom yang boleh diisi massal (dipakai updateOrCreate di setValue).
     */
    protected $fillable = [
        'kunci',
        'nilai',
        'tipe',
        'grup',
    ];

    /**
     * Ambil nilai pengaturan berdasarkan kunci
     *
     * Alur: cari baris berdasarkan kunci -> jika tidak ada kembalikan $default
     * -> ubah teks di kolom nilai ke tipe aslinya sesuai kolom tipe.
     *
     * @param  string $key     Kunci pengaturan.
     * @param  mixed  $default Nilai bawaan jika kunci tidak ditemukan.
     * @return mixed boolean / array (json) / int / string sesuai tipe.
     */
    public static function getValue(string $key, $default = null)
    {
        $setting = self::where('kunci', $key)->first();

        if (!$setting) {
            return $default;
        }

        // Konversi nilai berdasarkan tipe
        return match ($setting->tipe) {
            'boolean' => filter_var($setting->nilai, FILTER_VALIDATE_BOOLEAN),
            'json' => json_decode($setting->nilai, true),
            'integer' => (int) $setting->nilai,
            default => $setting->nilai,
        };
    }

    /**
     * Simpan nilai pengaturan
     *
     * Kebalikan getValue: nilai diubah ke teks sebelum disimpan
     * (boolean -> 'true'/'false', json -> string JSON, lainnya -> string).
     * Memakai updateOrCreate: jika kunci sudah ada diperbarui, jika belum dibuat baru.
     *
     * @param  string $key   Kunci pengaturan.
     * @param  mixed  $value Nilai yang disimpan.
     * @param  string $type  Tipe data (string/boolean/json/integer).
     * @param  string $group Nama grup (default 'general').
     * @return self Model Setting yang tersimpan.
     */
    public static function setValue(string $key, $value, string $type = 'string', string $group = 'general'): self
    {
        // Konversi nilai ke string untuk penyimpanan
        $storedValue = match ($type) {
            'boolean' => $value ? 'true' : 'false',
            'json' => json_encode($value),
            default => (string) $value,
        };

        return self::updateOrCreate(
            ['kunci' => $key],
            ['nilai' => $storedValue, 'tipe' => $type, 'grup' => $group]
        );
    }

    /**
     * Ambil semua pengaturan berdasarkan grup
     *
     * @param  string $group Nama grup.
     * @return array Pasangan kunci => nilai (nilai sudah dikonversi tipenya).
     */
    public static function getByGroup(string $group): array
    {
        $settings = self::where('grup', $group)->get();

        $result = [];
        foreach ($settings as $setting) {
            $result[$setting->kunci] = self::getValue($setting->kunci);
        }

        return $result;
    }

    /**
     * Ambil semua pengaturan sebagai pasangan kunci-nilai
     *
     * @return array Semua setting: kunci => nilai (sudah dikonversi tipenya).
     */
    public static function getAllAsArray(): array
    {
        $settings = self::all();

        $result = [];
        foreach ($settings as $setting) {
            $result[$setting->kunci] = self::getValue($setting->kunci);
        }

        return $result;
    }
}
