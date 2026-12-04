<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

/**
 * Model Product: representasi tabel `products` (produk cetak yang dijual).
 * Satu produk milik satu kategori, punya banyak template desain, dan
 * muncul di banyak item pesanan. Primary key berupa UUID (trait HasUuids).
 */
class Product extends Model
{
    use HasUuids;

    /**
     * Kolom yang boleh diisi massal lewat create()/update() (mass assignment).
     * Kolom di luar daftar ini diabaikan Eloquent, sehingga aman dari input liar.
     * Catatan nama kolom: nama = nama produk, harga_dasar = harga satuan awal,
     * tier_jumlah = tingkat harga per jumlah, terlaris = penanda produk terlaris,
     * persen_promo = diskon (0-100), min_pesan = minimal order,
     * berat_per_pcs = berat per pcs (gram), aktif = tampil/tidak di toko.
     */
    protected $fillable = [
        'kategori_id',
        'nama',
        'slug',
        'deskripsi',
        'deskripsi_singkat',
        'gambar',
        'harga_dasar',
        'ukuran',
        'bahan',
        'sisi_cetak',
        'finishing',
        'tier_jumlah',
        'terlaris',
        'promo',
        'persen_promo',
        'min_pesan',
        'estimasi_hari',
        'berat_per_pcs',
        'produk_retail',
        'butuh_file_desain',
        'tipe_file_diperbolehkan',
        'ukuran_file_maks',
        'aktif',
    ];

    /**
     * Konversi tipe data otomatis. Kolom bertipe JSON di database (gambar,
     * ukuran, bahan, dst.) diubah menjadi array PHP, kolom 0/1 menjadi boolean,
     * dan harga_dasar selalu tampil dengan 2 desimal. (Model ini tidak memiliki
     * $hidden, jadi semua kolom ikut tampil di respons JSON.)
     */
    // Stok bukan data publik & tidak boleh diubah lewat form produk: hanya lewat StockService (stock_movements).
    // Endpoint admin stok memakai makeVisible().
    protected $hidden = ['stok', 'stok_minimum'];

    protected $casts = [
        'stok' => 'integer',
        'stok_minimum' => 'integer',
        'gambar' => 'array',
        'ukuran' => 'array',
        'bahan' => 'array',
        'sisi_cetak' => 'array',
        'finishing' => 'array',
        'tier_jumlah' => 'array',
        'tipe_file_diperbolehkan' => 'array',
        'terlaris' => 'boolean',
        'promo' => 'boolean',
        'produk_retail' => 'boolean',
        'butuh_file_desain' => 'boolean',
        'aktif' => 'boolean',
        'harga_dasar' => 'decimal:2',
    ];

    /**
     * Relasi belongsTo: setiap produk milik satu Category.
     * Foreign key-nya kolom `kategori_id` di tabel products.
     * Contoh pakai: $product->category->nama.
     */
    public function category()
    {
        return $this->belongsTo(Category::class, 'kategori_id');
    }

    /**
     * Relasi hasMany: satu produk punya banyak ProductDesignTemplate
     * (pilihan template desain). Foreign key `produk_id`, hasilnya otomatis
     * diurutkan berdasarkan kolom `urutan` (kecil ke besar).
     */
    public function designTemplates()
    {
        return $this->hasMany(ProductDesignTemplate::class, 'produk_id')->orderBy('urutan');
    }

    /**
     * Relasi hasMany: satu produk bisa ada di banyak OrderItem (item pesanan).
     * Foreign key `produk_id`. Dipakai untuk statistik penjualan.
     */
    public function orderItems()
    {
        return $this->hasMany(OrderItem::class, 'produk_id');
    }
}
