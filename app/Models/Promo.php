<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

/**
 * Model Promo: mewakili satu kode promo/diskon.
 *
 * Tabel: promos (nama tabel mengikuti konvensi Laravel: bentuk jamak dari nama model).
 * Primary key berupa UUID (trait HasUuids), bukan angka auto-increment.
 */
class Promo extends Model
{
    use HasUuids;

    /**
     * $fillable: daftar kolom yang boleh diisi massal lewat create()/update().
     * Kolom di luar daftar ini diabaikan (perlindungan mass assignment).
     * Tidak ada $hidden karena semua kolom promo boleh tampil di respons JSON.
     */
    protected $fillable = [
        'kode',              // kode promo (uppercase, unik)
        'deskripsi',         // keterangan promo
        'tipe',              // 'percentage' (persen) atau 'fixed' (nominal rupiah)
        'diskon',            // besar diskon: persen atau rupiah, tergantung tipe
        'min_beli',          // minimal total belanja agar promo berlaku
        'maks_diskon',       // batas atas potongan (berguna untuk tipe persen)
        'batas_penggunaan',  // kuota maksimal pemakaian (null = tanpa batas)
        'jumlah_penggunaan', // sudah dipakai berapa kali
        'tanggal_mulai',     // awal masa berlaku (null = langsung)
        'tanggal_berakhir',  // akhir masa berlaku (null = tanpa batas)
        'aktif',             // saklar aktif/nonaktif
    ];

    /**
     * $casts: konversi otomatis tipe data saat dibaca dari database.
     * Angka uang -> desimal 2 digit, tanggal -> objek Carbon, aktif -> true/false.
     */
    protected $casts = [
        'diskon' => 'decimal:2',
        'min_beli' => 'decimal:2',
        'maks_diskon' => 'decimal:2',
        'tanggal_mulai' => 'datetime',
        'tanggal_berakhir' => 'datetime',
        'aktif' => 'boolean',
    ];

    /**
     * Mengecek apakah promo bisa dipakai saat ini.
     *
     * Promo valid bila SEMUA syarat terpenuhi:
     * 1. aktif = true.
     * 2. Sekarang tidak lebih awal dari tanggal_mulai (jika diisi).
     * 3. Sekarang tidak melewati tanggal_berakhir (jika diisi).
     * 4. jumlah_penggunaan belum mencapai batas_penggunaan (jika diisi).
     *
     * @return bool true jika valid, false jika salah satu syarat gagal.
     */
    public function isValid()
    {
        $now = Carbon::now();

        // Promo dimatikan manual oleh admin
        if (!$this->aktif) {
            return false;
        }

        // Belum masuk masa berlaku (lt = less than)
        if ($this->tanggal_mulai && $now->lt($this->tanggal_mulai)) {
            return false;
        }

        // Sudah lewat masa berlaku (gt = greater than)
        if ($this->tanggal_berakhir && $now->gt($this->tanggal_berakhir)) {
            return false;
        }

        // Kuota pemakaian sudah habis
        if ($this->batas_penggunaan && $this->jumlah_penggunaan >= $this->batas_penggunaan) {
            return false;
        }

        return true;
    }

    /**
     * Menghitung nominal diskon untuk total belanja tertentu.
     *
     * Rumus:
     * - Jika $amount < min_beli -> diskon 0.
     * - tipe 'percentage' : diskon = amount x (diskon / 100).
     * - tipe 'fixed'      : diskon = nilai kolom diskon (potongan rupiah tetap).
     * - Jika ada maks_diskon dan diskon melebihinya -> dibatasi sebesar maks_diskon.
     *
     * Contoh: belanja 200.000, diskon 10%, maks_diskon 15.000 -> 20.000 dipotong jadi 15.000.
     *
     * @param  float|int|string $amount Total belanja sebelum diskon.
     * @return float|int|string Nominal diskon (rupiah).
     */
    public function calculateDiscount($amount)
    {
        // Belanja belum memenuhi minimal pembelian
        if ($amount < $this->min_beli) {
            return 0;
        }

        if ($this->tipe === 'percentage') {
            $discount = $amount * ($this->diskon / 100);
        } else {
            $discount = $this->diskon;
        }

        // Batasi diskon agar tidak melebihi plafon maks_diskon
        if ($this->maks_diskon && $discount > $this->maks_diskon) {
            $discount = $this->maks_diskon;
        }

        // Diskon tidak pernah melebihi nilai belanja: total tidak boleh negatif (mis. potongan nominal Rp5 juta pada belanja Rp85 ribu)
        return min($discount, $amount);
    }
}
