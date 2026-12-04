<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Jejak audit satu perubahan stok produk (jumlah bertanda: + masuk, - keluar). */
class StockMovement extends Model
{
    use HasUuids;

    public const TIPE_PESANAN_KURANG = 'order_deduct';
    public const TIPE_PESANAN_KEMBALI = 'order_restock';
    public const TIPE_MANUAL = 'manual';
    public const TIPE_OPNAME = 'opname';

    protected $fillable = [
        'produk_id', 'produk_nama', 'tipe', 'jumlah', 'stok_sebelum', 'stok_sesudah',
        'referensi_tipe', 'referensi_id', 'catatan', 'user_id', 'user_nama',
    ];

    protected $casts = ['jumlah' => 'integer', 'stok_sebelum' => 'integer', 'stok_sesudah' => 'integer'];
}
