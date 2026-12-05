<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

/**
 * Model Order: satu pesanan pelanggan.
 *
 * Tabel: orders. Primary key UUID (trait HasUuids).
 * Relasi: milik satu User, punya banyak OrderItem, dan punya satu alamat kirim.
 */
class Order extends Model
{
    use HasUuids;

    // Kolom yang boleh diisi massal (Order::create / update)
    protected $fillable = [
        'nomor_pesanan',
        'pengguna_id',
        'alamat_pengiriman_id',
        'metode_pengiriman',
        'kurir',
        'nomor_resi',
        'metode_pembayaran',
        'tipe_pembayaran',
        'subtotal',
        'biaya_kirim',
        'diskon',
        'total',
        'status',
        'status_bayar',
        'batas_bayar',
        'dibayar_pada',
        'catatan',
    ];

    // Konversi tipe: uang sebagai desimal 2 digit, tanggal menjadi objek Carbon
    protected $hidden = ['stok_dikurangi_pada'];

    protected $casts = [
        'stok_dikurangi_pada' => 'datetime',
        'subtotal' => 'decimal:2',
        'biaya_kirim' => 'decimal:2',
        'diskon' => 'decimal:2',
        'total' => 'decimal:2',
        'batas_bayar' => 'datetime',
        'dibayar_pada' => 'datetime',
    ];

    /**
     * Relasi belongsTo: pelanggan pemilik pesanan (FK pengguna_id -> users).
     */
    public function user()
    {
        return $this->belongsTo(User::class, 'pengguna_id');
    }

    /**
     * Relasi hasMany: item-item dalam pesanan (FK pesanan_id di tabel order_items).
     */
    public function items()
    {
        return $this->hasMany(OrderItem::class, 'pesanan_id');
    }

    /**
     * Relasi belongsTo: alamat pengiriman pesanan (FK alamat_pengiriman_id -> shipping_addresses).
     */
    public function shippingAddress()
    {
        return $this->belongsTo(ShippingAddress::class, 'alamat_pengiriman_id');
    }

    /** Relasi hasMany: riwayat perubahan status, urut dari yang paling awal. */
    public function riwayatStatus()
    {
        return $this->hasMany(OrderStatusHistory::class, 'pesanan_id')->orderBy('created_at')->orderBy('id');
    }

    /** Mencatat status pesanan saat ini ke riwayat (dipanggil setiap status berubah). */
    public function catatRiwayat(?User $oleh = null, ?string $catatan = null): void
    {
        OrderStatusHistory::create([
            'pesanan_id' => $this->id, 'status' => $this->status,
            'catatan' => $catatan, 'user_nama' => $oleh?->nama,
        ]);
    }

    /**
     * Membuat nomor pesanan unik dengan format ORD-YYYYMMDD-XXXX
     * (tanggal hari ini + 4 karakter acak huruf besar dari uniqid).
     *
     * @return string  mis. "ORD-20260101-A1B2"
     */
    public static function generateOrderNumber()
    {
        $prefix = 'ORD';
        $date = Carbon::now()->format('Ymd');
        $random = strtoupper(substr(uniqid(), -4));
        return "{$prefix}-{$date}-{$random}";
    }
}
