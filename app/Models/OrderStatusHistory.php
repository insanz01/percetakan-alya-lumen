<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Satu entri riwayat status pesanan: status yang dicapai, kapan, dan siapa pelakunya. */
class OrderStatusHistory extends Model
{
    use HasUuids;

    protected $fillable = ['pesanan_id', 'status', 'catatan', 'user_nama'];
    protected $hidden = ['updated_at'];
}
