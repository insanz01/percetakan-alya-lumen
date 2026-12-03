<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Controller upload gambar (khusus admin, /api/v1/admin): gambar produk,
 * gambar kategori, dan gambar umum. File disimpan di disk 'public'
 * (public/uploads) sehingga bisa diakses langsung lewat URL /uploads/...
 * Hanya menerima JPEG, PNG, GIF, WebP dengan ukuran maksimal 5 MB.
 */
class ImageUploadController extends Controller
{
    /**
     * Daftar MIME type gambar yang diizinkan.
     */
    protected $allowedTypes = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
    ];

    /**
     * Ukuran maksimal file dalam byte (5 MB).
     */
    protected $maxSize = 5 * 1024 * 1024;

    /**
     * Mengunggah gambar produk (satu produk bisa punya banyak gambar).
     * Endpoint: POST /api/v1/admin/products/{id}/images (multipart/form-data).
     * Request: image (file, wajib), replace_index (opsional, posisi gambar yang
     * ingin diganti).
     * Alur: cari produk (404) -> validasi -> cek tipe MIME dan ukuran (422 bila
     * salah) -> buat nama file unik -> simpan ke storage -> bila replace_index
     * valid, hapus file lama lalu ganti URL-nya, jika tidak tambahkan di akhir
     * array -> simpan kolom `gambar` produk.
     * Return: {url, gambar (array terbaru), index}.
     */
    public function uploadProductImage(Request $request, string $productId): JsonResponse
    {
        $product = Product::find($productId);

        if (!$product) {
            return $this->error('Product not found', 404);
        }

        // Validasi input; jika gagal otomatis respons 422
        $this->validate($request, [
            'image' => 'required|file',
            'replace_index' => 'nullable|integer|min:0',
        ]);

        $file = $request->file('image');

        // Validate file type
        // Cek isi file (MIME), bukan hanya ekstensi
        if (!in_array($file->getMimeType(), $this->allowedTypes)) {
            return $this->error('Tipe file tidak diizinkan. Gunakan: JPEG, PNG, GIF, atau WebP', 422);
        }

        // Validate file size
        if ($file->getSize() > $this->maxSize) {
            return $this->error('Ukuran file maksimal 5 MB', 422);
        }

        // Generate unique filename
        // Nama asli tidak dipakai agar tidak bentrok/berbahaya; ekstensi default jpg
        $extension = $file->getClientOriginalExtension() ?: 'jpg';
        $filename = 'product-' . $productId . '-' . Str::random(8) . '.' . $extension;

        // Store file in public disk
        $path = 'products/' . date('Y/m');
        // Simpan fisik file; hasilnya path relatif di disk public
        $fullPath = $file->storeAs($path, $filename, 'public');

        // Generate URL
        $imageUrl = url('uploads/' . $fullPath);

        // Update product images array
        // Kolom gambar bertipe array (cast JSON)
        $images = $product->gambar ?? [];
        $replaceIndex = $request->input('replace_index');

        if ($replaceIndex !== null && isset($images[$replaceIndex])) {
            // Replace existing image
            $oldImage = $images[$replaceIndex];
            $this->deleteOldImage($oldImage);
            $images[$replaceIndex] = $imageUrl;
        } else {
            // Add new image
            $images[] = $imageUrl;
        }

        $product->gambar = $images;
        $product->save();

        return $this->success([
            'url' => $imageUrl,
            'gambar' => $images,
            'index' => $replaceIndex ?? (count($images) - 1),
        ], 'Gambar produk berhasil diupload');
    }

    /**
     * Menghapus satu gambar produk.
     * Endpoint: DELETE /api/v1/admin/products/{id}/images.
     * Request: index (posisi gambar di array, wajib).
     * Alur: cari produk (404) -> validasi -> cek index ada (404) -> hapus file
     * fisik -> buang dari array dan rapikan indeksnya -> simpan.
     * Return: {gambar} berisi array terbaru.
     */
    public function deleteProductImage(Request $request, string $productId): JsonResponse
    {
        $product = Product::find($productId);

        if (!$product) {
            return $this->error('Product not found', 404);
        }

        // Validasi input; jika gagal otomatis respons 422
        $this->validate($request, [
            'index' => 'required|integer|min:0',
        ]);

        // Kolom gambar bertipe array (cast JSON)
        $images = $product->gambar ?? [];
        $index = $request->input('index');

        if (!isset($images[$index])) {
            return $this->error('Image index not found', 404);
        }

        // Delete file from storage
        $this->deleteOldImage($images[$index]);

        // Remove from array
        // Buang elemen pada posisi index
        array_splice($images, $index, 1);

        // Reset indeks array setelah penghapusan
        $product->gambar = array_values($images);
        $product->save();

        return $this->success([
            'gambar' => $product->gambar,
        ], 'Gambar produk berhasil dihapus');
    }

    /**
     * Mengunggah gambar kategori (satu gambar per kategori).
     * Endpoint: POST /api/v1/admin/categories/{id}/image (multipart/form-data).
     * Request: image (file, wajib).
     * Alur: cari kategori (404) -> validasi -> cek tipe MIME dan ukuran ->
     * hapus gambar lama (bila ada) -> simpan file baru -> simpan URL ke kolom
     * `gambar` kategori.
     * Return: {url}.
     */
    public function uploadCategoryImage(Request $request, string $categoryId): JsonResponse
    {
        $category = Category::find($categoryId);

        if (!$category) {
            return $this->error('Category not found', 404);
        }

        // Validasi input; jika gagal otomatis respons 422
        $this->validate($request, [
            'image' => 'required|file',
        ]);

        $file = $request->file('image');

        // Validate file type
        // Cek isi file (MIME), bukan hanya ekstensi
        if (!in_array($file->getMimeType(), $this->allowedTypes)) {
            return $this->error('Tipe file tidak diizinkan. Gunakan: JPEG, PNG, GIF, atau WebP', 422);
        }

        // Validate file size
        if ($file->getSize() > $this->maxSize) {
            return $this->error('Ukuran file maksimal 5 MB', 422);
        }

        // Delete old image if exists and is local
        if ($category->gambar) {
            $this->deleteOldImage($category->gambar);
        }

        // Generate unique filename
        // Nama asli tidak dipakai agar tidak bentrok/berbahaya; ekstensi default jpg
        $extension = $file->getClientOriginalExtension() ?: 'jpg';
        $filename = 'category-' . $categoryId . '-' . Str::random(8) . '.' . $extension;

        // Store file in public disk
        $path = 'categories';
        // Simpan fisik file; hasilnya path relatif di disk public
        $fullPath = $file->storeAs($path, $filename, 'public');

        // Generate URL
        $imageUrl = url('uploads/' . $fullPath);

        // Update category
        $category->gambar = $imageUrl;
        $category->save();

        return $this->success([
            'url' => $imageUrl,
        ], 'Gambar kategori berhasil diupload');
    }

    /**
     * Menghapus gambar kategori.
     * Endpoint: DELETE /api/v1/admin/categories/{id}/image.
     * Alur: cari kategori (404) -> bila punya gambar, hapus file fisik lalu
     * kosongkan kolom `gambar`.
     * Return: JSON sukses tanpa data.
     */
    public function deleteCategoryImage(string $categoryId): JsonResponse
    {
        $category = Category::find($categoryId);

        if (!$category) {
            return $this->error('Category not found', 404);
        }

        if ($category->gambar) {
            $this->deleteOldImage($category->gambar);
            $category->gambar = null;
            $category->save();
        }

        return $this->success(null, 'Gambar kategori berhasil dihapus');
    }

    /**
     * Mengunggah gambar umum (editor, konten, template desain, dll.),
     * tidak terikat ke produk/kategori tertentu.
     * Endpoint: POST /api/v1/admin/images/upload (multipart/form-data).
     * Request: image (file, wajib), folder (opsional, maks 50 karakter).
     * Alur: validasi -> cek tipe MIME dan ukuran -> nama file UUID -> bersihkan
     * nama folder dari karakter berbahaya -> simpan di folder/tahun/bulan.
     * Return: {url, path, size, mime_type}.
     */
    public function uploadImage(Request $request): JsonResponse
    {
        // Validasi input; jika gagal otomatis respons 422
        $this->validate($request, [
            'image' => 'required|file',
            'folder' => 'nullable|string|max:50',
        ]);

        $file = $request->file('image');

        // Validate file type
        // Cek isi file (MIME), bukan hanya ekstensi
        if (!in_array($file->getMimeType(), $this->allowedTypes)) {
            return $this->error('Tipe file tidak diizinkan. Gunakan: JPEG, PNG, GIF, atau WebP', 422);
        }

        // Validate file size
        if ($file->getSize() > $this->maxSize) {
            return $this->error('Ukuran file maksimal 5 MB', 422);
        }

        // Generate unique filename
        // Nama asli tidak dipakai agar tidak bentrok/berbahaya; ekstensi default jpg
        $extension = $file->getClientOriginalExtension() ?: 'jpg';
        $filename = Str::uuid() . '.' . $extension;

        // Determine folder
        $folder = $request->input('folder', 'uploads');
        // Whitelist karakter: mencegah path traversal (../)
        $folder = preg_replace('/[^a-zA-Z0-9_-]/', '', $folder); // Sanitize

        // Store file in public disk
        $path = $folder . '/' . date('Y/m');
        // Simpan fisik file; hasilnya path relatif di disk public
        $fullPath = $file->storeAs($path, $filename, 'public');

        // Generate URL
        $imageUrl = url('uploads/' . $fullPath);

        return $this->success([
            'url' => $imageUrl,
            'path' => $fullPath,
            'size' => $file->getSize(),
            'mime_type' => $file->getMimeType(),
        ], 'Gambar berhasil diupload');
    }

    /**
     * Helper: menghapus file gambar lama dari storage berdasarkan URL-nya.
     * Hanya file lokal (URL berisi /uploads/ atau /storage/ untuk data lama)
     * yang dihapus; URL eksternal diabaikan. Alur: ubah URL menjadi path relatif
     * -> hapus bila filenya ada.
     */
    protected function deleteOldImage(string $imageUrl): void
    {
        // Only delete if it's a local storage file (old /storage/ URLs kept for backward compat)
        if (strpos($imageUrl, '/uploads/') !== false) {
            // Ubah URL penuh menjadi path relatif di disk
            $path = str_replace(url('uploads/'), '', $imageUrl);
        } elseif (strpos($imageUrl, '/storage/') !== false) {
            $path = str_replace(url('storage/'), '', $imageUrl);
        } else {
            return;
        }

        if (Storage::disk('public')->exists($path)) {
            Storage::disk('public')->delete($path);
        }
    }
}
