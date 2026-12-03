<?php

namespace App\Http\Controllers;

use App\Models\UploadedFile;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Controller upload file privat (file desain cetak dan bukti pembayaran).
 * File disimpan di disk 'local' (tidak bisa diakses publik) dan dicatat di
 * tabel uploaded_files (model UploadedFile). Rute /files/* butuh login (auth);
 * GET /files (per data terkait) khusus admin.
 */
class FileUploadController extends Controller
{
    /**
     * MIME type yang diizinkan untuk tiap jenis upload (design / payment_proof).
     */
    protected $allowedTypes = [
        'design' => [
            'application/pdf',
            'image/jpeg',
            'image/png',
            'image/gif',
            'application/postscript', // AI, EPS
            'image/vnd.adobe.photoshop', // PSD
            'application/x-coreldraw', // CDR
            'application/zip',
            'application/x-rar-compressed',
        ],
        'payment_proof' => [
            'image/jpeg',
            'image/png',
            'application/pdf',
        ],
    ];

    /**
     * Ukuran maksimal tiap jenis upload dalam byte (desain 50 MB, bukti bayar 5 MB).
     */
    protected $maxSizes = [
        'design' => 50 * 1024 * 1024, // 50 MB
        'payment_proof' => 5 * 1024 * 1024, // 5 MB
    ];

    /**
     * Mengunggah file desain atau bukti pembayaran.
     * Endpoint: POST /api/v1/files/upload (login wajib, multipart/form-data).
     * Request: file (wajib), tipe (design | payment_proof), terkait_id dan
     * terkait_tipe (opsional, penanda data yang berhubungan, mis. pesanan).
     * Alur: validasi -> cek MIME sesuai tipe -> cek ukuran maksimal sesuai tipe
     * -> buat nama UUID -> simpan di folder tipe/tahun/bulan pada disk local ->
     * catat metadata ke tabel uploaded_files.
     * Return: {id, nama_asli, ukuran, human_size, jenis_mime, url}.
     */
    public function upload(Request $request): JsonResponse
    {
        // Validasi input; jika gagal otomatis respons 422
        $this->validate($request, [
            'file' => 'required|file',
            'tipe' => 'required|in:design,payment_proof',
            'terkait_id' => 'nullable|string',
            'terkait_tipe' => 'nullable|string',
        ]);

        $file = $request->file('file');
        $type = $request->input('tipe');

        // Validate file type
        // Cek MIME sesuai jenis upload
        if (!in_array($file->getMimeType(), $this->allowedTypes[$type])) {
            return $this->error('Tipe file tidak diizinkan untuk ' . $type, 422);
        }

        // Validate file size
        // Cek ukuran sesuai jenis upload
        if ($file->getSize() > $this->maxSizes[$type]) {
            $maxMB = $this->maxSizes[$type] / 1024 / 1024;
            return $this->error("Ukuran file maksimal {$maxMB} MB", 422);
        }

        // Generate unique filename
        $extension = $file->getClientOriginalExtension();
        // Nama acak (UUID) agar unik dan tidak bisa ditebak
        $storedName = Str::uuid() . '.' . $extension;

        // Determine path
        $path = $type . '/' . date('Y/m');

        // Store file
        // Disk privat: file tidak bisa dibuka langsung lewat URL
        $disk = 'local';
        $fullPath = $file->storeAs($path, $storedName, $disk);

        // Create database record
        $uploadedFile = UploadedFile::create([
            // User login diisi oleh middleware auth
            'pengguna_id' => $request->auth->id ?? null,
            'nama_asli' => $file->getClientOriginalName(),
            'nama_disimpan' => $storedName,
            'jalur' => $fullPath,
            'penyimpanan' => $disk,
            'jenis_mime' => $file->getMimeType(),
            'ukuran' => $file->getSize(),
            'tipe' => $type,
            'terkait_id' => $request->input('terkait_id'),
            'terkait_tipe' => $request->input('terkait_tipe'),
        ]);

        return $this->success([
            'id' => $uploadedFile->id,
            'nama_asli' => $uploadedFile->nama_asli,
            'ukuran' => $uploadedFile->ukuran,
            'human_size' => $uploadedFile->human_size,
            'jenis_mime' => $uploadedFile->jenis_mime,
            'url' => $uploadedFile->url,
        ], 'File berhasil diupload');
    }

    /**
     * Menampilkan info (metadata) sebuah file, bukan isinya.
     * Endpoint: GET /api/v1/files/{id} (login wajib).
     * Return: id, nama_asli, ukuran, human_size, jenis_mime, tipe, url,
     * created_at; atau 404 bila tidak ditemukan.
     */
    public function show(string $id): JsonResponse
    {
        $file = UploadedFile::find($id);

        if (!$file) {
            return $this->error('File not found', 404);
        }

        return $this->success([
            'id' => $file->id,
            'nama_asli' => $file->nama_asli,
            'ukuran' => $file->ukuran,
            'human_size' => $file->human_size,
            'jenis_mime' => $file->jenis_mime,
            'tipe' => $file->tipe,
            'url' => $file->url,
            'created_at' => $file->created_at,
        ]);
    }

    /**
     * Mengunduh file.
     * Endpoint: GET /api/v1/files/{id}/download (login wajib).
     * Alur: cari record (404) -> cek file benar-benar ada di storage (404) ->
     * kirim sebagai download dengan nama asli dan Content-Type yang sesuai.
     * Return: file download, atau JSON 404.
     */
    public function download(string $id)
    {
        $file = UploadedFile::find($id);

        if (!$file) {
            return response()->json(['success' => false, 'message' => 'File not found'], 404);
        }

        // Pakai disk yang tercatat saat upload
        $storage = Storage::disk($file->penyimpanan);

        if (!$storage->exists($file->jalur)) {
            return response()->json(['success' => false, 'message' => 'File not found on storage'], 404);
        }

        // Get the full path to the file
        $fullPath = storage_path('app/' . $file->jalur);

        // Return download response with original filename and proper headers
        return response()->download($fullPath, $file->nama_asli, [
            'Content-Type' => $file->jenis_mime,
        ]);
    }

    /**
     * Menghapus file (fisik dan record database).
     * Endpoint: DELETE /api/v1/files/{id} (login wajib).
     * Alur: cari file (404) -> cek hak akses: pemilik boleh menghapus filenya
     * sendiri, admin/super_admin boleh menghapus semua (403 bila bukan) ->
     * hapus file dari storage -> hapus record.
     * Return: JSON sukses tanpa data.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $file = UploadedFile::find($id);

        if (!$file) {
            return $this->error('File not found', 404);
        }

        // Check ownership (if user is logged in)
        // Pemilik atau admin saja yang boleh menghapus
        $user = $request->auth;
        if ($user && $file->pengguna_id && $file->pengguna_id !== $user->id) {
            // Only allow delete own files unless admin
            // Pengecekan role: selain admin ditolak
            if ($user->peran !== 'admin' && $user->peran !== 'super_admin') {
                return $this->error('Unauthorized', 403);
            }
        }

        // Delete from storage
        if (Storage::disk($file->penyimpanan)->exists($file->jalur)) {
            Storage::disk($file->penyimpanan)->delete($file->jalur);
        }

        // Delete database record
        $file->delete();

        return $this->success(null, 'File deleted successfully');
    }

    /**
     * Mengambil semua file yang terkait ke satu data (mis. file desain milik
     * satu pesanan).
     * Endpoint: GET /api/v1/admin/files?terkait_tipe=...&terkait_id=... (admin).
     * Alur: validasi -> ambil file lewat scope forRelated -> ubah tiap file
     * menjadi array ringkas.
     * Return: daftar file {id, nama_asli, ukuran, human_size, jenis_mime, tipe,
     * url, created_at}.
     */
    public function forRelated(Request $request): JsonResponse
    {
        // Validasi input; jika gagal otomatis respons 422
        $this->validate($request, [
            'terkait_tipe' => 'required|string',
            'terkait_id' => 'required|string',
        ]);

        $files = UploadedFile::forRelated(
            $request->input('terkait_tipe'),
            $request->input('terkait_id')
        )->get();

        return $this->success($files->map(function ($file) {
            return [
                'id' => $file->id,
                'nama_asli' => $file->nama_asli,
                'ukuran' => $file->ukuran,
                'human_size' => $file->human_size,
                'jenis_mime' => $file->jenis_mime,
                'tipe' => $file->tipe,
                'url' => $file->url,
                'created_at' => $file->created_at,
            ];
        }));
    }
}
