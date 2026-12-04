<?php

namespace App\Http\Controllers;

use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Controller kategori produk: daftar, detail, tambah, ubah, hapus.
 * GET bersifat publik; POST/PUT/DELETE ada di /api/v1/admin (khusus admin).
 */
class CategoryController extends Controller
{
    /**
     * Menampilkan daftar kategori.
     * Endpoint: GET /api/v1/categories (publik).
     * Query opsional: active (filter aktif), search (nama/deskripsi),
     * sort_by (default urutan), sort_dir (default asc), per_page (paginasi).
     * Return: semua kategori, atau hasil berhalaman bila per_page dikirim.
     */
    public function index(Request $request)
    {
        $query = Category::query();

        // Filter by active status
        if ($request->has('active')) {
            $query->where('aktif', $request->boolean('active'));
        }

        // Search
        if ($request->has('search')) {
            $search = $request->input('search');
            // Dikelompokkan dalam closure agar OR tidak merusak filter lain
            $query->where(function ($q) use ($search) {
                $q->where('nama', 'like', "%{$search}%")
                    ->orWhere('deskripsi', 'like', "%{$search}%");
            });
        }

        // Sort
        $sortBy = $request->input('sort_by', 'urutan');
        $sortDir = $request->input('sort_dir', 'asc');
        // Catatan: sort_by dari user dipakai langsung sebagai nama kolom
        $query->orderBy($sortBy, $sortDir);

        // Pagination or all
        if ($this->wantsPagination($request)) {
            $categories = $query->paginate($this->pageSize($request));
            return $this->paginatedResponse($categories);
        }

        return $this->successResponse($query->get());
    }

    /**
     * Menampilkan satu kategori beserta produk-produknya.
     * Endpoint: GET /api/v1/categories/{id} (publik).
     * Return: data kategori, atau 404 "Kategori tidak ditemukan".
     */
    public function show($id)
    {
        $category = Category::with('products')->find($id);

        if (!$category) {
            return $this->errorResponse('Kategori tidak ditemukan', 404);
        }

        return $this->successResponse($category);
    }

    /**
     * Menampilkan satu kategori berdasarkan slug, beserta produknya.
     * Endpoint: GET /api/v1/categories/slug/{slug} (publik).
     * Return: data kategori, atau 404.
     */
    public function showBySlug($slug)
    {
        $category = Category::with('products')->where('slug', $slug)->first();

        if (!$category) {
            return $this->errorResponse('Kategori tidak ditemukan', 404);
        }

        return $this->successResponse($category);
    }

    /**
     * Membuat kategori baru.
     * Endpoint: POST /api/v1/admin/categories (khusus admin).
     * Request: nama (wajib), deskripsi, ikon, gambar, urutan (opsional).
     * Alur: validasi -> buat slug unik -> simpan (urutan default 0, aktif true).
     * Return: kategori baru, HTTP 201.
     */
    public function store(Request $request)
    {
        // Validasi input; jika gagal otomatis respons 422
        $this->validate($request, [
            'nama' => 'required|string|max:255',
            'deskripsi' => 'nullable|string',
            'ikon' => 'nullable|string',
            'gambar' => 'nullable|string',
            'urutan' => 'nullable|integer',
        ]);

        $slug = $this->generateUniqueSlug($request->input('nama'));

        $category = Category::create([
            'nama' => $request->input('nama'),
            'slug' => $slug,
            'deskripsi' => $request->input('deskripsi'),
            'ikon' => $request->input('ikon'),
            'gambar' => $request->input('gambar'),
            'urutan' => $request->input('urutan', 0),
            'aktif' => true,
        ]);

        return $this->successResponse($category, 'Kategori berhasil dibuat', 201);
    }

    /**
     * Mengubah kategori.
     * Endpoint: PUT /api/v1/admin/categories/{id} (khusus admin).
     * Request: nama, deskripsi, ikon, gambar, urutan, aktif (semua opsional).
     * Alur: cari kategori (404 bila tidak ada) -> validasi -> ambil hanya field
     * yang diizinkan -> bila nama diubah, buat ulang slug -> update.
     * Return: kategori terbaru.
     */
    public function update(Request $request, $id)
    {
        $category = Category::find($id);

        if (!$category) {
            return $this->errorResponse('Kategori tidak ditemukan', 404);
        }

        // Validasi input; jika gagal otomatis respons 422
        $this->validate($request, [
            'nama' => 'sometimes|required|string|max:255',
            'deskripsi' => 'nullable|string',
            'ikon' => 'nullable|string',
            'gambar' => 'nullable|string',
            'urutan' => 'nullable|integer',
            'aktif' => 'nullable|boolean',
        ]);

        // Whitelist: hanya field ini yang boleh diubah
        $data = $request->only(['nama', 'deskripsi', 'ikon', 'gambar', 'urutan', 'aktif']);

        if ($request->has('nama')) {
            $data['slug'] = $this->generateUniqueSlug($request->input('nama'), $id);
        }

        $category->update($data);

        return $this->successResponse($category, 'Kategori berhasil diupdate');
    }

    /**
     * Menghapus kategori.
     * Endpoint: DELETE /api/v1/admin/categories/{id} (khusus admin).
     * Alur: cari kategori (404) -> tolak (400) bila masih punya produk,
     * supaya produk tidak menjadi yatim -> hapus.
     * Return: JSON sukses tanpa data.
     */
    public function destroy($id)
    {
        $category = Category::find($id);

        if (!$category) {
            return $this->errorResponse('Kategori tidak ditemukan', 404);
        }

        // Check if category has products
        // Aturan bisnis: kategori berisi produk tidak boleh dihapus
        if ($category->products()->count() > 0) {
            return $this->errorResponse('Tidak dapat menghapus kategori yang memiliki produk', 400);
        }

        $category->delete();

        return $this->successResponse(null, 'Kategori berhasil dihapus');
    }

    /**
     * Membuat slug unik dari nama kategori.
     * $excludeId = ID kategori yang diabaikan saat update.
     * Alur: nama menjadi slug -> bila sudah dipakai, tambah akhiran acak
     * 8 karakter -> ulangi sampai unik.
     */
    private function generateUniqueSlug(string $nama, $excludeId = null): string
    {
        $base = Str::slug($nama);
        $slug = $base;

        // Ulangi sampai slug belum dipakai kategori lain
        while (Category::where('slug', $slug)->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))->exists()) {
            $slug = $base . '-' . Str::lower(Str::random(8));
        }

        return $slug;
    }
}
