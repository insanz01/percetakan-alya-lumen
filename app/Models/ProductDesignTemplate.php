<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

/**
 * Model ProductDesignTemplate: tabel `product_design_templates`, berisi
 * pilihan template desain (nama + gambar) yang bisa dipilih pelanggan untuk
 * sebuah produk. Primary key UUID.
 */
class ProductDesignTemplate extends Model
{
    use HasUuids;

    /**
     * Kolom yang boleh diisi massal: produk_id (produk pemilik), nama template,
     * gambar (URL gambar), urutan (urutan tampil).
     */
    protected $fillable = [
        'produk_id',
        'nama',
        'gambar',
        'urutan',
    ];

    /**
     * Relasi belongsTo: template ini milik satu Product (foreign key `produk_id`).
     */
    public function product()
    {
        return $this->belongsTo(Product::class, 'produk_id');
    }
}
