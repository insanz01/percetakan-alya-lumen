<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

/**
 * Model Category: representasi tabel `categories` (kategori produk, mis.
 * Spanduk, Kartu Nama). Satu kategori punya banyak produk. Primary key UUID.
 */
class Category extends Model
{
    use HasUuids;

    /**
     * Kolom yang boleh diisi massal. ikon = nama ikon di frontend,
     * urutan = urutan tampil, aktif = kategori ditampilkan atau tidak.
     */
    protected $fillable = [
        'nama',
        'slug',
        'ikon',
        'deskripsi',
        'gambar',
        'aktif',
        'urutan',
    ];

    /**
     * Kolom `aktif` (0/1 di DB) dikonversi menjadi boolean true/false.
     */
    protected $casts = [
        'aktif' => 'boolean',
    ];

    /**
     * Atribut tambahan yang selalu ikut di hasil JSON. Di sini `product_count`
     * (jumlah produk) diambil dari accessor getProductCountAttribute().
     */
    protected $appends = ['product_count'];

    /**
     * Relasi hasMany: satu kategori punya banyak Product.
     * Foreign key di tabel products adalah `kategori_id`.
     */
    public function products()
    {
        return $this->hasMany(Product::class, 'kategori_id');
    }

    /**
     * Accessor untuk atribut virtual `product_count`: menghitung jumlah
     * produk dalam kategori ini dengan query COUNT.
     * Catatan: dijalankan per kategori (bisa menambah query bila list besar).
     */
    public function getProductCountAttribute()
    {
        return $this->products()->count();
    }
}
