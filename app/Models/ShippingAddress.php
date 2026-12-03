<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

/**
 * Model ShippingAddress: alamat pengiriman milik pelanggan.
 *
 * Tabel: shipping_addresses. Primary key UUID. Satu user bisa punya banyak alamat;
 * kolom 'utama' menandai alamat utama.
 */
class ShippingAddress extends Model
{
    use HasUuids;

    // Kolom yang boleh diisi massal
    protected $fillable = [
        'pengguna_id',
        'label',
        'nama_penerima',
        'telepon',
        'alamat',
        'kota',
        'provinsi',
        'kode_pos',
        'utama',
    ];

    // utama disimpan sebagai angka di DB, dibaca sebagai true/false
    protected $casts = [
        'utama' => 'boolean',
    ];

    /**
     * Relasi belongsTo: pemilik alamat (FK pengguna_id -> users).
     */
    public function user()
    {
        return $this->belongsTo(User::class, 'pengguna_id');
    }
}
