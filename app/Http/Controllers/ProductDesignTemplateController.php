<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductDesignTemplate;
use Illuminate\Http\Request;

/**
 * Controller template desain produk: menambah/menghapus pilihan template
 * (nama + gambar) milik sebuah produk. Khusus admin (/api/v1/admin).
 */
class ProductDesignTemplateController extends Controller
{
    /**
     * Menambah template desain ke produk.
     * Endpoint: POST /api/v1/admin/products/{id}/design-templates.
     * Request: nama (wajib), gambar (wajib, URL hasil upload sebelumnya).
     * Alur: cari produk (404 bila tidak ada) -> validasi -> simpan template
     * dengan urutan = jumlah template yang sudah ada (ditaruh paling akhir).
     * Return: template baru, HTTP 201.
     *
     * Catatan: gambar diunggah lebih dulu lewat endpoint upload gambar umum,
     * di sini hanya pasangan (nama, URL) yang dicatat.
     */
    public function store(Request $request, string $productId)
    {
        $product = Product::find($productId);

        if (!$product) {
            return $this->errorResponse('Produk tidak ditemukan', 404);
        }

        // Validasi input; jika gagal otomatis respons 422
        $this->validate($request, [
            'nama' => 'required|string|max:255',
            'gambar' => 'required|string',
        ]);

        $template = ProductDesignTemplate::create([
            'produk_id' => $product->id,
            'nama' => $request->input('nama'),
            'gambar' => $request->input('gambar'),
            // Urutan otomatis = posisi terakhir
            'urutan' => $product->designTemplates()->count(),
        ]);

        return $this->successResponse($template, 'Template desain berhasil ditambahkan', 201);
    }

    /**
     * Menghapus template desain dari produk.
     * Endpoint: DELETE /api/v1/admin/products/{id}/design-templates/{templateId}.
     * Alur: cari template yang produk_id-nya cocok (agar tidak bisa menghapus
     * template milik produk lain) -> 404 bila tidak ada -> hapus.
     * Return: JSON sukses tanpa data.
     */
    public function destroy(string $productId, string $templateId)
    {
        // Cek kepemilikan: template harus milik produk di URL
        $template = ProductDesignTemplate::where('produk_id', $productId)->find($templateId);

        if (!$template) {
            return $this->errorResponse('Template desain tidak ditemukan', 404);
        }

        $template->delete();

        return $this->successResponse(null, 'Template desain berhasil dihapus');
    }
}
