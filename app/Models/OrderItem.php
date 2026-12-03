<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

/**
 * Model OrderItem: satu baris produk dalam sebuah pesanan.
 *
 * Tabel: order_items. Primary key UUID. Menyimpan snapshot pilihan (ukuran, bahan, finishing)
 * dan harga saat order dibuat, sehingga tidak berubah walau produk diedit kemudian.
 */
class OrderItem extends Model
{
    use HasUuids;

    // Kolom yang boleh diisi massal
    protected $fillable = [
        'pesanan_id',
        'produk_id',
        'ukuran_id',
        'nama_ukuran',
        'bahan_id',
        'nama_bahan',
        'sisi_cetak_id',
        'nama_sisi_cetak',
        'finishing_ids',
        'nama_finishing',
        'lebar_kustom',
        'tinggi_kustom',
        'jumlah',
        'harga_satuan',
        'harga_total',
        'nama_file_diunggah',
        'tautan_file_diunggah',
        'status_file_diunggah',
        'status',
        'catatan',
    ];

    // finishing_ids & nama_finishing disimpan sebagai JSON di database, dibaca sebagai array PHP
    protected $casts = [
        'finishing_ids' => 'array',
        'nama_finishing' => 'array',
        'harga_satuan' => 'decimal:2',
        'harga_total' => 'decimal:2',
    ];

    /**
     * Relasi belongsTo: pesanan induk item ini (FK pesanan_id).
     */
    public function order()
    {
        return $this->belongsTo(Order::class, 'pesanan_id');
    }

    /**
     * Relasi belongsTo: produk yang dipesan (FK produk_id).
     */
    public function product()
    {
        return $this->belongsTo(Product::class, 'produk_id');
    }
}
