<?php

namespace App\Http\Controllers;

use App\Models\Promo;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Controller untuk fitur kode promo / diskon.
 *
 * - Publik   : validasi kode promo saat checkout (validateCode).
 * - Admin    : CRUD promo + menambah hitungan pemakaian (prefix /admin, middleware auth + admin).
 * Aturan hitung diskon sebenarnya ada di model Promo (isValid & calculateDiscount).
 */
class PromoController extends Controller
{
    /**
     * Menampilkan daftar promo (Admin).
     *
     * Endpoint: GET /admin/promos
     * Query opsional: active (true/false), valid_only (true = hanya yang bisa dipakai sekarang),
     *   search (cari di kode/deskripsi), sort_by, sort_dir, per_page.
     *
     * Alur:
     * 1. Mulai query dasar Promo.
     * 2. Terapkan filter aktif, valid_only, dan pencarian bila dikirim.
     * 3. Urutkan (default: terbaru dulu).
     * 4. Jika ada per_page -> hasil dipaginasi, jika tidak -> semua data.
     *
     * Return: JSON sukses berisi daftar promo (paginated atau biasa).
     */
    public function index(Request $request)
    {
        $query = Promo::query();

        // Filter berdasarkan status aktif
        if ($request->has('active')) {
            $query->where('aktif', $request->boolean('active'));
        }

        // Filter promo yang valid saat ini (aktif, dalam rentang tanggal, kuota belum habis)
        if ($request->boolean('valid_only')) {
            $now = Carbon::now();
            $query->where('aktif', true)
                // tanggal_mulai kosong = langsung berlaku; kalau terisi harus sudah lewat
                ->where(function ($q) use ($now) {
                    $q->whereNull('tanggal_mulai')
                        ->orWhere('tanggal_mulai', '<=', $now);
                })
                // tanggal_berakhir kosong = tanpa batas waktu; kalau terisi belum boleh lewat
                ->where(function ($q) use ($now) {
                    $q->whereNull('tanggal_berakhir')
                        ->orWhere('tanggal_berakhir', '>=', $now);
                })
                // batas_penggunaan kosong = tanpa batas kuota; kalau terisi pemakaian harus lebih kecil
                ->where(function ($q) {
                    $q->whereNull('batas_penggunaan')
                        ->orWhereRaw('jumlah_penggunaan < batas_penggunaan');
                });
        }

        // Pencarian pada kode atau deskripsi (LIKE)
        if ($request->has('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('kode', 'like', "%{$search}%")
                    ->orWhere('deskripsi', 'like', "%{$search}%");
            });
        }

        // Pengurutan (default: created_at terbaru)
        $sortBy = $request->input('sort_by', 'created_at');
        $sortDir = $request->input('sort_dir', 'desc');
        $query->orderBy($sortBy, $sortDir);

        // Paginasi hanya jika klien meminta per_page
        if ($this->wantsPagination($request)) {
            $promos = $query->paginate($this->pageSize($request));
            return $this->paginatedResponse($promos);
        }

        return $this->successResponse($query->get());
    }

    /**
     * Menampilkan satu promo berdasarkan ID (Admin).
     *
     * Endpoint: GET /admin/promos/{id}
     * Parameter: $id = UUID promo.
     *
     * Alur: cari promo -> jika tidak ada balas 404 -> jika ada kirim datanya.
     *
     * Return: JSON sukses berisi promo, atau error 404.
     */
    public function show($id)
    {
        $promo = Promo::find($id);

        if (!$promo) {
            return $this->errorResponse('Promo tidak ditemukan', 404);
        }

        return $this->successResponse($promo);
    }

    /**
     * Memvalidasi kode promo dan menghitung diskonnya (Publik, dipakai saat checkout).
     *
     * Endpoint: POST /promos/validate
     * Request body: kode (wajib), amount (wajib, total belanja >= 0).
     *
     * Alur:
     * 1. Validasi input.
     * 2. Cari promo berdasarkan kode (diubah ke huruf besar karena kode disimpan uppercase).
     * 3. Tidak ketemu -> 404.
     * 4. Cek isValid() (aktif, tanggal, kuota) -> jika gagal 400.
     * 5. Cek minimal pembelian (min_beli) -> jika kurang 400.
     * 6. Hitung diskon lewat calculateDiscount() dan total akhir = amount - diskon.
     *
     * Return: JSON berisi promo, diskon, dan final_amount.
     */
    /**
     * Daftar promo yang sedang bisa dipakai (Publik, untuk halaman Promo di web katalog).
     *
     * Endpoint: GET /api/v1/promos/active
     * Hanya promo aktif, dalam masa berlaku, dan kuota belum habis; yang kedaluwarsa tidak pernah ikut.
     * Hanya kolom yang aman ditampilkan (tanpa kuota/pemakaian).
     */
    public function active()
    {
        $now = Carbon::now();

        $promos = Promo::where('aktif', true)
            ->where(fn ($q) => $q->whereNull('tanggal_mulai')->orWhere('tanggal_mulai', '<=', $now))
            ->where(fn ($q) => $q->whereNull('tanggal_berakhir')->orWhere('tanggal_berakhir', '>=', $now))
            ->where(fn ($q) => $q->whereNull('batas_penggunaan')->orWhereRaw('jumlah_penggunaan < batas_penggunaan'))
            ->orderBy('tanggal_berakhir')
            ->get(['id', 'kode', 'deskripsi', 'tipe', 'diskon', 'min_beli', 'maks_diskon', 'tanggal_berakhir']);

        return $this->successResponse($promos);
    }

    public function validateCode(Request $request)
    {
        $this->validate($request, [
            'kode' => 'required|string',
            'amount' => 'required|numeric|min:0',
        ]);

        // Kode selalu disimpan uppercase, jadi input disamakan agar tidak case-sensitive
        $promo = Promo::where('kode', strtoupper($request->input('kode')))->first();

        if (!$promo) {
            return $this->errorResponse('Kode promo tidak ditemukan', 404);
        }

        // Cek status aktif, rentang tanggal, dan kuota pemakaian
        if (!$promo->isValid()) {
            return $this->errorResponse('Kode promo tidak valid atau sudah kadaluarsa', 400);
        }

        $amount = $request->input('amount');

        // Total belanja harus memenuhi minimal pembelian promo
        if ($amount < $promo->min_beli) {
            return $this->errorResponse("Minimal pembelian Rp " . number_format($promo->min_beli, 0, ',', '.'), 400);
        }

        $discount = $promo->calculateDiscount($amount);

        return $this->successResponse([
            'promo' => $promo,
            'diskon' => $discount,
            'final_amount' => $amount - $discount,
        ], 'Kode promo valid');
    }

    /**
     * Membuat promo baru (Admin).
     *
     * Endpoint: POST /admin/promos
     * Request body: kode (unik), deskripsi, tipe (percentage/fixed), diskon, min_beli,
     *   maks_diskon, batas_penggunaan, tanggal_mulai, tanggal_berakhir.
     *
     * Alur:
     * 1. Validasi (kode harus unik di tabel promos; tanggal_berakhir harus setelah tanggal_mulai).
     * 2. Simpan promo; kode diubah uppercase, jumlah_penggunaan mulai 0, aktif = true.
     *
     * Return: JSON sukses berisi promo baru dengan status 201 (Created).
     */
    public function store(Request $request)
    {
        // Kode selalu disimpan uppercase: samakan sebelum validasi agar 'welcome10' dikenali sebagai duplikat 'WELCOME10' (422, bukan error DB)
        if (is_string($request->input('kode'))) {
            $request->merge(['kode' => strtoupper(trim($request->input('kode')))]);
        }

        $this->validate($request, [
            'kode' => 'required|string|unique:promos,kode',
            'deskripsi' => 'nullable|string',
            // percentage = diskon persen, fixed = potongan nominal rupiah
            'tipe' => 'required|in:percentage,fixed',
            'diskon' => 'required|numeric|min:0',
            'min_beli' => 'nullable|numeric|min:0',
            'maks_diskon' => 'nullable|numeric|min:0',
            'batas_penggunaan' => 'nullable|integer|min:1',
            'tanggal_mulai' => 'nullable|date',
            'tanggal_berakhir' => 'nullable|date|after:tanggal_mulai',
        ]);

        $promo = Promo::create([
            'kode' => strtoupper($request->input('kode')),
            'deskripsi' => $request->input('deskripsi'),
            'tipe' => $request->input('tipe'),
            'diskon' => $request->input('diskon'),
            'min_beli' => $request->input('min_beli', 0),
            'maks_diskon' => $request->input('maks_diskon'),
            'batas_penggunaan' => $request->input('batas_penggunaan'),
            'jumlah_penggunaan' => 0,
            'tanggal_mulai' => $request->input('tanggal_mulai'),
            'tanggal_berakhir' => $request->input('tanggal_berakhir'),
            'aktif' => true,
        ]);

        return $this->successResponse($promo, 'Promo berhasil dibuat', 201);
    }

    /**
     * Mengubah data promo (Admin).
     *
     * Endpoint: PUT /admin/promos/{id}
     * Parameter: $id = UUID promo. Request body: field promo yang ingin diubah.
     *
     * Alur:
     * 1. Cari promo, jika tidak ada -> 404.
     * 2. Validasi; 'sometimes' = hanya divalidasi bila field dikirim.
     *    Aturan unique mengecualikan ID promo ini sendiri.
     * 3. Jika kode dikirim, ubah ke uppercase.
     * 4. Update promo (hanya field di $fillable yang diterima).
     *
     * Return: JSON sukses berisi promo terbaru.
     */
    public function update(Request $request, $id)
    {
        $promo = Promo::find($id);

        if (!$promo) {
            return $this->errorResponse('Promo tidak ditemukan', 404);
        }

        // Kode selalu disimpan uppercase: samakan sebelum validasi agar 'welcome10' dikenali sebagai duplikat 'WELCOME10' (422, bukan error DB)
        if (is_string($request->input('kode'))) {
            $request->merge(['kode' => strtoupper(trim($request->input('kode')))]);
        }

        $this->validate($request, [
            // unique mengabaikan baris dengan id promo ini agar kode lama tidak dianggap duplikat
            'kode' => 'sometimes|required|string|unique:promos,kode,' . $id,
            'deskripsi' => 'nullable|string',
            'tipe' => 'sometimes|in:percentage,fixed',
            'diskon' => 'sometimes|numeric|min:0',
            'min_beli' => 'nullable|numeric|min:0',
            'maks_diskon' => 'nullable|numeric|min:0',
            'batas_penggunaan' => 'nullable|integer|min:1',
            'tanggal_mulai' => 'nullable|date',
            'tanggal_berakhir' => 'nullable|date',
            'aktif' => 'nullable|boolean',
        ]);

        $data = $request->all();

        if ($request->has('kode')) {
            $data['kode'] = strtoupper($request->input('kode'));
        }

        $promo->update($data);

        return $this->successResponse($promo, 'Promo berhasil diupdate');
    }

    /**
     * Menghapus promo (Admin).
     *
     * Endpoint: DELETE /admin/promos/{id}
     * Parameter: $id = UUID promo.
     *
     * Alur: cari promo -> 404 jika tidak ada -> hapus.
     *
     * Return: JSON sukses (data null) atau error 404.
     */
    public function destroy($id)
    {
        $promo = Promo::find($id);

        if (!$promo) {
            return $this->errorResponse('Promo tidak ditemukan', 404);
        }

        $promo->delete();

        return $this->successResponse(null, 'Promo berhasil dihapus');
    }

    /**
     * Menambah hitungan pemakaian promo sebanyak 1 (Admin).
     *
     * Endpoint: POST /admin/promos/{id}/increment-usage
     * Parameter: $id = UUID promo.
     *
     * Alur: cari promo -> 404 jika tidak ada -> increment kolom jumlah_penggunaan
     * (increment() memakai query UPDATE ... SET x = x + 1 sehingga aman dari tabrakan data).
     *
     * Return: JSON sukses berisi promo.
     */
    public function incrementUsage($id)
    {
        $promo = Promo::find($id);

        if (!$promo) {
            return $this->errorResponse('Promo tidak ditemukan', 404);
        }

        $promo->increment('jumlah_penggunaan');

        return $this->successResponse($promo, 'Usage count berhasil diupdate');
    }
}
