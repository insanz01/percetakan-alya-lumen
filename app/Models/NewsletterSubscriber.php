<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Support\Str;

/**
 * Model NewsletterSubscriber: satu email pelanggan newsletter.
 *
 * Tabel: newsletter_subscribers. Primary key UUID (HasUuids). Tidak ada relasi.
 * Pelanggan yang berhenti tidak dihapus, hanya aktif = false (riwayat tetap tersimpan).
 */
class NewsletterSubscriber extends Model
{
    use HasUuids;

    /**
     * $fillable: kolom yang boleh diisi massal.
     * email = alamat email; aktif = status langganan; token_berhenti = token rahasia untuk link
     * berhenti; berlangganan_pada / berhenti_langganan_pada = waktu mulai / berhenti.
     * Tidak ada $hidden (token ikut tampil di respons admin).
     */
    protected $fillable = [
        'email',
        'aktif',
        'token_berhenti',
        'berlangganan_pada',
        'berhenti_langganan_pada',
    ];

    /**
     * $casts: aktif -> boolean (true/false), kolom waktu -> objek Carbon.
     */
    protected $casts = [
        'aktif' => 'boolean',
        'berlangganan_pada' => 'datetime',
        'berhenti_langganan_pada' => 'datetime',
    ];

    /**
     * Inisialisasi model
     *
     * Mendaftarkan event 'creating' (berjalan tepat sebelum baris baru disimpan):
     * - token_berhenti kosong -> diisi string acak 64 karakter.
     * - berlangganan_pada kosong -> diisi waktu sekarang.
     * Jadi controller tidak perlu mengisi dua kolom ini sendiri.
     */
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($subscriber) {
            if (empty($subscriber->token_berhenti)) {
                $subscriber->token_berhenti = Str::random(64);
            }
            if (empty($subscriber->berlangganan_pada)) {
                $subscriber->berlangganan_pada = Carbon::now();
            }
        });
    }

    /**
     * Cakupan untuk pelanggan aktif
     *
     * Pemakaian: NewsletterSubscriber::active()->get() -> hanya aktif = true.
     */
    public function scopeActive($query)
    {
        return $query->where('aktif', true);
    }

    /**
     * Berhenti berlangganan
     *
     * Set aktif = false dan catat waktu berhenti (baris tidak dihapus).
     */
    public function unsubscribe(): void
    {
        $this->update([
            'aktif' => false,
            'berhenti_langganan_pada' => Carbon::now(),
        ]);
    }

    /**
     * Berlangganan kembali
     *
     * Set aktif = true, kosongkan waktu berhenti, perbarui waktu berlangganan,
     * dan buat token berhenti baru (token lama tidak berlaku lagi).
     */
    public function resubscribe(): void
    {
        $this->update([
            'aktif' => true,
            'berhenti_langganan_pada' => null,
            'berlangganan_pada' => Carbon::now(),
            'token_berhenti' => Str::random(64),
        ]);
    }
}
