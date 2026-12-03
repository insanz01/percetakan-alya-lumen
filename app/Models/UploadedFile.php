<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Model UploadedFile: tabel `uploaded_files`, mencatat metadata setiap file
 * yang diunggah (file desain pelanggan, bukti pembayaran). File fisiknya ada
 * di storage, tabel ini hanya menyimpan nama, lokasi, tipe, dan ukurannya.
 * Primary key UUID.
 */
class UploadedFile extends Model
{
    use HasUuids;

    /**
     * Kolom yang boleh diisi massal. pengguna_id = pengunggah, nama_asli = nama
     * file dari pengguna, nama_disimpan = nama acak (UUID) di storage, jalur =
     * path relatif di disk, penyimpanan = nama disk (local/public), jenis_mime,
     * ukuran (byte), tipe = design/payment_proof, terkait_id + terkait_tipe =
     * relasi polimorfik ke data lain (mis. pesanan).
     */
    protected $fillable = [
        'pengguna_id',
        'nama_asli',
        'nama_disimpan',
        'jalur',
        'penyimpanan',
        'jenis_mime',
        'ukuran',
        'tipe',
        'terkait_id',
        'terkait_tipe',
    ];

    /**
     * Kolom `ukuran` dipastikan bertipe integer (jumlah byte).
     */
    protected $casts = [
        'ukuran' => 'integer',
    ];

    /**
     * Relasi belongsTo: pengguna (User) yang mengunggah file,
     * foreign key `pengguna_id`.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pengguna_id');
    }

    /**
     * Relasi polimorfik (morphTo): file bisa terkait ke berbagai model (mis.
     * Order) lewat pasangan kolom terkait_id dan terkait_tipe.
     * Catatan: morphTo biasanya mencari kolom `related_id`/`related_type`.
     */
    public function related()
    {
        return $this->morphTo();
    }

    /**
     * Accessor atribut virtual `url`. Disk 'public' bisa diakses langsung lewat
     * /uploads/..., sedangkan file privat (disk 'local') diakses lewat endpoint
     * API /api/v1/files/{id} yang butuh login.
     */
    public function getUrlAttribute(): string
    {
        if ($this->penyimpanan === 'public') {
            return url('uploads/' . $this->jalur);
        }

        return url('api/v1/files/' . $this->id);
    }

    /**
     * Accessor `human_size`: mengubah ukuran byte menjadi teks mudah dibaca
     * (bytes, KB, MB, GB). Contoh: 1048576 menjadi "1.00 MB".
     */
    public function getHumanSizeAttribute(): string
    {
        $bytes = $this->ukuran;

        if ($bytes >= 1073741824) {
            return number_format($bytes / 1073741824, 2) . ' GB';
        } elseif ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 2) . ' MB';
        } elseif ($bytes >= 1024) {
            return number_format($bytes / 1024, 2) . ' KB';
        } else {
            return $bytes . ' bytes';
        }
    }

    /**
     * True jika file berupa gambar (MIME diawali "image/").
     */
    public function isImage(): bool
    {
        return str_starts_with($this->jenis_mime, 'image/');
    }

    /**
     * True jika file berupa PDF (MIME application/pdf).
     */
    public function isPdf(): bool
    {
        return $this->jenis_mime === 'application/pdf';
    }

    /**
     * Local scope: filter berdasarkan kolom `tipe`.
     * Contoh: UploadedFile::ofType('design')->get().
     */
    public function scopeOfType($query, string $type)
    {
        return $query->where('tipe', $type);
    }

    /**
     * Local scope: ambil file yang terkait ke satu data tertentu
     * (berdasarkan terkait_tipe dan terkait_id).
     */
    public function scopeForRelated($query, string $relatedType, string $relatedId)
    {
        return $query->where('terkait_tipe', $relatedType)
            ->where('terkait_id', $relatedId);
    }
}
