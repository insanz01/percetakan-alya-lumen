<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Sesi stock opname: draft (menghitung) -> submitted (diajukan) -> approved (disahkan, stok berubah) | cancelled. */
class StockOpname extends Model
{
    use HasUuids;

    public const DRAFT = 'draft';
    public const SUBMITTED = 'submitted';
    public const APPROVED = 'approved';
    public const CANCELLED = 'cancelled';

    protected $fillable = ['nomor', 'status', 'catatan', 'dibuat_oleh', 'dibuat_oleh_nama'];

    protected $casts = [
        'diajukan_pada' => 'datetime',
        'disahkan_pada' => 'datetime',
        'ditolak_pada' => 'datetime',
    ];

    public function items()
    {
        return $this->hasMany(StockOpnameItem::class, 'opname_id')->orderBy('produk_nama');
    }

    /** Opname yang masih berjalan (belum disahkan/dibatalkan). */
    public function isOpen(): bool
    {
        return in_array($this->status, [self::DRAFT, self::SUBMITTED], true);
    }
}
