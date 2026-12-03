<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

/**
 * Model ContactMessage: satu pesan dari formulir "Hubungi Kami".
 *
 * Tabel: contact_messages. Primary key UUID (HasUuids). Tidak ada relasi maupun $hidden.
 * Status: new (baru) -> read (dibaca) -> replied (dibalas) -> archived (diarsipkan).
 */
class ContactMessage extends Model
{
    use HasUuids;

    /**
     * $fillable: kolom yang boleh diisi massal.
     * nama/email/telepon/subjek/pesan = isi dari pengirim;
     * status, catatan_admin, dibalas_pada = diisi admin/sistem.
     */
    protected $fillable = [
        'nama',
        'email',
        'telepon',
        'subjek',
        'pesan',
        'status',
        'catatan_admin',
        'dibalas_pada',
    ];

    /**
     * $casts: dibalas_pada otomatis menjadi objek Carbon (tanggal-waktu).
     */
    protected $casts = [
        'dibalas_pada' => 'datetime',
    ];

    /**
     * Cakupan untuk pesan baru
     *
     * Pemakaian: ContactMessage::new()->get() -> hanya status 'new'.
     */
    public function scopeNew($query)
    {
        return $query->where('status', 'new');
    }

    /**
     * Cakupan untuk pesan yang belum dibaca
     *
     * Pemakaian: ContactMessage::unread()->get().
     * Catatan: mencakup status 'new' dan 'read', yaitu pesan yang belum dibalas.
     */
    public function scopeUnread($query)
    {
        return $query->whereIn('status', ['new', 'read']);
    }

    /**
     * Tandai sebagai telah dibaca
     *
     * Hanya mengubah status 'new' -> 'read'; status lain (mis. replied) tidak diturunkan.
     * Dipanggil otomatis saat admin membuka detail pesan (ContactController::show).
     */
    public function markAsRead(): void
    {
        if ($this->status === 'new') {
            $this->update(['status' => 'read']);
        }
    }

    /**
     * Tandai sebagai telah dibalas
     *
     * Set status 'replied' dan catat waktu balasan (dibalas_pada) saat ini.
     */
    public function markAsReplied(): void
    {
        $this->update([
            'status' => 'replied',
            'dibalas_pada' => Carbon::now(),
        ]);
    }
}
