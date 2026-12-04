<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Satu baris opname: snapshot stok sistem vs hasil hitung fisik. */
class StockOpnameItem extends Model
{
    use HasUuids;

    protected $fillable = ['opname_id', 'produk_id', 'produk_nama', 'stok_sistem', 'stok_fisik', 'catatan'];

    protected $casts = ['stok_sistem' => 'integer', 'stok_fisik' => 'integer'];

    protected $appends = ['selisih'];

    /** Selisih = fisik - sistem (null bila belum dihitung). Negatif = kurang dari catatan sistem. */
    public function getSelisihAttribute(): ?int
    {
        return $this->stok_fisik === null ? null : $this->stok_fisik - $this->stok_sistem;
    }
}
