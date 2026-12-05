<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\OrderItem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Controller produk: CRUD produk, pencarian, filter per kategori, dan
 * statistik produk terlaris. Endpoint baca (GET) bersifat publik, sedangkan
 * tulis (POST/PUT/DELETE) dan statistik berada di grup /api/v1/admin
 * (butuh login dengan middleware auth + admin).
 */
class ProductController extends Controller
{
    /**
     * Menampilkan daftar produk (dengan kategori).
     * Endpoint: GET /api/v1/products (publik).
     * Query opsional: kategori_id, active, best_seller, promo, retail (filter),
     * search (cari nama/deskripsi), sort_by & sort_dir (urutan), per_page (paginasi).
     * Alur: bangun query -> terapkan filter yang dikirim -> urutkan -> bila ada
     * per_page kembalikan hasil berhalaman, jika tidak kembalikan semua data.
     * Return: JSON sukses berisi daftar produk.
     */
    public function index(Request $request)
    {
        // Eager loading kategori agar tidak N+1 query
        $query = Product::with('category');

        // Filter by category
        if ($request->has('kategori_id')) {
            $query->where('kategori_id', $request->input('kategori_id'));
        }

        // Filter by active status
        if ($request->has('active')) {
            $query->where('aktif', $request->boolean('active'));
        }

        // Filter by best seller
        if ($request->has('best_seller')) {
            $query->where('terlaris', $request->boolean('best_seller'));
        }

        // Filter by promo
        if ($request->has('promo')) {
            $query->where('promo', $request->boolean('promo'));
        }

        // Filter by retail product
        if ($request->has('retail')) {
            $query->where('produk_retail', $request->boolean('retail'));
        }

        // Search
        if ($request->has('search')) {
            $search = $request->input('search');
            // Dikelompokkan dalam closure agar OR tidak merusak filter lain
            $query->where(function ($q) use ($search) {
                $q->where('nama', 'like', "%{$search}%")
                    ->orWhere('deskripsi_singkat', 'like', "%{$search}%")
                    ->orWhere('deskripsi', 'like', "%{$search}%");
            });
        }

        // Sort
        $sortBy = $request->input('sort_by', 'created_at');
        $sortDir = $request->input('sort_dir', 'desc');
        // Catatan: sort_by dari user dipakai langsung sebagai nama kolom
        $query->orderBy($sortBy, $sortDir);

        // Pagination
        if ($this->wantsPagination($request)) {
            $products = $query->paginate($this->pageSize($request));
            return $this->paginatedResponse($products);
        }

        return $this->successResponse($query->get());
    }

    /**
     * Menampilkan satu produk berdasarkan ID, lengkap dengan kategori dan
     * template desainnya.
     * Endpoint: GET /api/v1/products/{id} (publik).
     * Return: data produk, atau 404 "Produk tidak ditemukan".
     */
    public function show($id)
    {
        $product = Product::with(['category', 'designTemplates'])->find($id);

        // Produk nonaktif tidak boleh terlihat/dipesan publik (admin memakai showAdmin)
        if (!$product || !$product->aktif) {
            return $this->errorResponse('Produk tidak ditemukan', 404);
        }

        return $this->successResponse($product);
    }

    /**
     * Detail produk untuk admin (termasuk yang nonaktif, agar bisa diedit/diaktifkan kembali).
     * Endpoint: GET /api/v1/admin/products/{id}
     */
    public function showAdmin($id)
    {
        $product = Product::with(['category', 'designTemplates'])->find($id);

        if (!$product) {
            return $this->errorResponse('Produk tidak ditemukan', 404);
        }

        return $this->successResponse($product);
    }

    /**
     * Menampilkan satu produk berdasarkan slug (URL ramah SEO).
     * Endpoint: GET /api/v1/products/slug/{slug} (publik).
     * Return: data produk + kategori + template desain, atau 404.
     */
    public function showBySlug($slug)
    {
        $product = Product::with(['category', 'designTemplates'])->where('slug', $slug)->first();

        if (!$product || !$product->aktif) {
            return $this->errorResponse('Produk tidak ditemukan', 404);
        }

        return $this->successResponse($product);
    }

    /**
     * Membuat produk baru.
     * Endpoint: POST /api/v1/admin/products (khusus admin).
     * Request: kategori_id, nama, harga_dasar (wajib) dan field opsional lain
     * (deskripsi, gambar, ukuran, bahan, tier_jumlah, dst.).
     * Alur: validasi input -> buat slug unik dari nama -> set aktif = true ->
     * simpan ke database.
     * Return: produk baru beserta kategorinya, HTTP 201.
     */
    public function store(Request $request)
    {
        // Validasi input; jika gagal otomatis respons 422
        $this->validate($request, [
            'kategori_id' => 'required|exists:categories,id',
            'nama' => 'required|string|max:255',
            'deskripsi' => 'nullable|string',
            'deskripsi_singkat' => 'nullable|string|max:500',
            'gambar' => 'nullable|array',
            'harga_dasar' => 'required|numeric|min:0',
            'ukuran' => 'nullable|array',
            'bahan' => 'nullable|array',
            'sisi_cetak' => 'nullable|array',
            'finishing' => 'nullable|array',
            'tier_jumlah' => 'nullable|array',
            'min_pesan' => 'nullable|integer|min:1',
            'estimasi_hari' => 'nullable|integer|min:1',
            'berat_per_pcs' => 'nullable|integer|min:0',
            'tipe_file_diperbolehkan' => 'nullable|array',
            'ukuran_file_maks' => 'nullable|integer|min:1',
        ]);

        // Ambil semua input (hanya kolom $fillable yang tersimpan)
        $data = $request->all();
        $data['slug'] = $this->generateUniqueSlug(Product::class, $request->input('nama'));
        $data['aktif'] = true;

        $product = Product::create($data);

        return $this->successResponse($product->load('category'), 'Produk berhasil dibuat', 201);
    }

    /**
     * Mengubah data produk.
     * Endpoint: PUT /api/v1/admin/products/{id} (khusus admin).
     * Request: field produk yang ingin diubah (aturan "sometimes" = hanya
     * divalidasi bila dikirim).
     * Alur: cari produk (404 bila tidak ada) -> validasi -> jika nama diubah,
     * buat ulang slug unik (produk ini dikecualikan dari pengecekan) -> update.
     * Return: produk terbaru beserta kategorinya.
     */
    public function update(Request $request, $id)
    {
        $product = Product::find($id);

        if (!$product) {
            return $this->errorResponse('Produk tidak ditemukan', 404);
        }

        // Validasi input; jika gagal otomatis respons 422
        $this->validate($request, [
            'kategori_id' => 'sometimes|exists:categories,id',
            'nama' => 'sometimes|required|string|max:255',
            'deskripsi' => 'nullable|string',
            'deskripsi_singkat' => 'nullable|string|max:500',
            'gambar' => 'nullable|array',
            'harga_dasar' => 'sometimes|numeric|min:0',
            'ukuran' => 'nullable|array',
            'bahan' => 'nullable|array',
            'sisi_cetak' => 'nullable|array',
            'finishing' => 'nullable|array',
            'tier_jumlah' => 'nullable|array',
            'terlaris' => 'nullable|boolean',
            'promo' => 'nullable|boolean',
            'persen_promo' => 'nullable|integer|min:0|max:100',
            'min_pesan' => 'nullable|integer|min:1',
            'estimasi_hari' => 'nullable|integer|min:1',
            'produk_retail' => 'nullable|boolean',
            'butuh_file_desain' => 'nullable|boolean',
            'aktif' => 'nullable|boolean',
        ]);

        // Ambil semua input (hanya kolom $fillable yang tersimpan)
        $data = $request->all();

        if ($request->has('nama')) {
            $data['slug'] = $this->generateUniqueSlug(Product::class, $request->input('nama'), $id);
        }

        $product->update($data);

        return $this->successResponse($product->load('category'), 'Produk berhasil diupdate');
    }

    /**
     * Menghapus produk.
     * Endpoint: DELETE /api/v1/admin/products/{id} (khusus admin).
     * Alur: cari produk (404 bila tidak ada) -> hapus dari database.
     * Return: JSON sukses tanpa data.
     */
    public function destroy($id)
    {
        $product = Product::find($id);

        if (!$product) {
            return $this->errorResponse('Produk tidak ditemukan', 404);
        }

        $product->delete();

        return $this->successResponse(null, 'Produk berhasil dihapus');
    }

    /**
     * Menampilkan produk aktif dalam satu kategori.
     * Endpoint: GET /api/v1/products/category/{categorySlug} (publik).
     * Alur: ambil produk yang kategorinya berslug tersebut (whereHas) dan
     * aktif = true.
     * Return: daftar produk (bisa kosong).
     */
    public function byCategory($categorySlug)
    {
        $products = Product::with('category')
            ->whereHas('category', function ($q) use ($categorySlug) {
                $q->where('slug', $categorySlug);
            })
            ->where('aktif', true)
            ->get();

        return $this->successResponse($products);
    }

    /**
     * Pencarian cepat produk (untuk kotak search / autocomplete).
     * Endpoint: GET /api/v1/products/search?q=kata (publik).
     * Alur: bila kata kunci kurang dari 2 karakter, langsung kembalikan hasil
     * kosong -> cari produk aktif yang nama/deskripsi singkatnya mengandung
     * kata kunci -> batasi 10 hasil.
     * Return: {products, total}.
     */
    public function search(Request $request)
    {
        $query = $request->input('q', '');

        if (strlen($query) < 2) {
            return $this->successResponse([
                'products' => [],
                'categories' => [],
                'total' => 0
            ]);
        }

        $products = Product::with('category')
            ->where('aktif', true)
            ->where(function ($q) use ($query) {
                $q->where('nama', 'like', "%{$query}%")
                    ->orWhere('deskripsi_singkat', 'like', "%{$query}%");
            })
            ->limit(10)
            ->get();

        return $this->successResponse([
            'products' => $products,
            'total' => $products->count()
        ]);
    }

    /**
     * Daftar produk terlaris untuk dashboard admin.
     * Endpoint: GET /api/v1/admin/dashboard/popular-products (khusus admin).
     * Query opsional: limit (default 5).
     * Alur: hitung penjualan per produk dari tabel order_items (jumlah order dan
     * total qty), urutkan dari terbanyak -> bila belum ada pesanan sama sekali,
     * pakai produk bertanda "terlaris" sebagai cadangan -> bila ada, ambil data
     * produknya lalu gabungkan dengan angka penjualan.
     * Return: daftar {id, nama, slug, gambar pertama, harga_dasar, kategori,
     * sales_count, total_sold}.
     */
    public function popularProducts(Request $request)
    {
        $limit = $request->input('limit', 5);

        // Get product sales count from order_items
        // Agregasi: jumlah order & total qty terjual per produk
        $productSales = OrderItem::select('produk_id', DB::raw('COUNT(*) as order_count'), DB::raw('SUM(jumlah) as total_sold'))
            ->groupBy('produk_id')
            ->orderBy('total_sold', 'desc')
            ->limit($limit)
            ->get()
            // Jadikan produk_id sebagai kunci agar mudah dicari
            ->keyBy('produk_id');

        if ($productSales->isEmpty()) {
            // Fallback: get best seller products if no orders yet
            $products = Product::with('category')
                ->where('aktif', true)
                ->where('terlaris', true)
                ->limit($limit)
                ->get()
                ->map(function ($product) {
                    return [
                        'id' => $product->id,
                        'nama' => $product->nama,
                        'slug' => $product->slug,
                        'gambar' => $product->gambar[0] ?? null,
                        'harga_dasar' => $product->harga_dasar,
                        'kategori' => $product->category ? $product->category->nama : null,
                        'sales_count' => 0,
                        'total_sold' => 0,
                    ];
                });

            return $this->successResponse($products);
        }

        // Get products with sales data
        // Ambil data produk hanya untuk ID yang ada di ranking
        $productIds = $productSales->keys()->toArray();
        $products = Product::with('category')
            ->whereIn('id', $productIds)
            ->get()
            ->map(function ($product) use ($productSales) {
                $sales = $productSales->get($product->id);
                return [
                    'id' => $product->id,
                    'nama' => $product->nama,
                    'slug' => $product->slug,
                    'gambar' => $product->gambar[0] ?? null,
                    'harga_dasar' => $product->harga_dasar,
                    'kategori' => $product->category ? $product->category->nama : null,
                    'sales_count' => $sales ? $sales->order_count : 0,
                    'total_sold' => $sales ? $sales->total_sold : 0,
                ];
            })
            // Urutkan ulang karena whereIn tidak menjaga urutan ranking
            ->sortByDesc('total_sold')
            // Reset indeks array agar JSON berupa list
            ->values();

        return $this->successResponse($products);
    }

    /**
     * Membuat slug unik dari nama (mis. "Kartu Nama" menjadi "kartu-nama").
     * Parameter: $model = class model yang dicek, $nama = teks sumber,
     * $excludeId = ID yang diabaikan (dipakai saat update agar tidak bentrok
     * dengan dirinya sendiri).
     * Alur: ubah nama menjadi slug -> selama slug sudah dipakai, tambahkan
     * akhiran acak 8 karakter -> kembalikan slug yang belum terpakai.
     */
    private function generateUniqueSlug(string $model, string $nama, $excludeId = null): string
    {
        $base = Str::slug($nama);
        $slug = $base;

        // Ulangi sampai slug belum dipakai produk lain
        while ($model::where('slug', $slug)->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))->exists()) {
            $slug = $base . '-' . Str::lower(Str::random(8));
        }

        return $slug;
    }
}
