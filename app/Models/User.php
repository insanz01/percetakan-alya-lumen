<?php

namespace App\Models;

use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Access\Authorizable as AuthorizableContract;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Laravel\Lumen\Auth\Authorizable;

/**
 * Model User: akun pengguna (pelanggan dan admin).
 *
 * Tabel: users. Primary key UUID. Implements Authenticatable & Authorizable agar
 * kompatibel dengan sistem auth Lumen. Kolom peran: customer / admin / super_admin.
 */
class User extends Model implements AuthenticatableContract, AuthorizableContract
{
    use Authenticatable, Authorizable, HasUuids;

    // Kolom yang boleh diisi massal
    protected $fillable = [
        'nama',
        'email',
        'password',
        'telepon',
        'foto_profil',
        'peran',
        'aktif',
    ];

    // Disembunyikan dari output JSON agar password tidak bocor ke client
    protected $hidden = [
        'password',
        'token_ingat_saya',
        // Rahasia verifikasi dua langkah tidak boleh pernah keluar lewat API
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_last_step',
        'two_factor_failed_attempts',
        'two_factor_locked_until',
    ];

    // Konversi tipe: tanggal verifikasi email -> Carbon, aktif -> true/false
    protected $casts = [
        'email_diverifikasi_pada' => 'datetime',
        'aktif' => 'boolean',
        'two_factor_enabled' => 'boolean',
        'two_factor_confirmed_at' => 'datetime',
        'two_factor_locked_until' => 'datetime',
    ];

    /**
     * Relasi hasMany: daftar alamat pengiriman milik user (FK pengguna_id).
     */
    public function addresses()
    {
        return $this->hasMany(ShippingAddress::class, 'pengguna_id');
    }

    /**
     * Relasi hasMany: pesanan-pesanan yang dibuat user (FK pengguna_id).
     */
    public function orders()
    {
        return $this->hasMany(Order::class, 'pengguna_id');
    }

    /**
     * Cek apakah user berperan admin atau super_admin.
     *
     * @return bool  true jika admin
     */
    public function isAdmin()
    {
        return in_array($this->peran, ['admin', 'super_admin']);
    }
}
