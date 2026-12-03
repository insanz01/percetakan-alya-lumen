<?php

namespace App\Http\Controllers;

use App\Models\ContactMessage;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

/**
 * Controller untuk pesan dari formulir "Hubungi Kami".
 * - Publik : pengunjung mengirim pesan (submit).
 * - Admin  : melihat, mencari, mengubah status, menghapus, dan melihat statistik pesan
 *            (prefix /admin, middleware auth + admin).
 * Status pesan: new -> read -> replied -> archived.
 */
class ContactController extends Controller
{
    /**
     * Menerima pesan dari formulir kontak (Publik).
     *
     * Endpoint: POST /contact
     * Request body: nama, email, subjek, pesan (wajib; pesan 20-5000 karakter), telepon (opsional).
     *
     * Alur:
     * 1. Validasi input.
     * 2. Simpan ke tabel contact_messages dengan status awal 'new'.
     * 3. Kembalikan ID pesan (notifikasi email ke admin belum dibuat, lihat TODO).
     *
     * Return: JSON sukses berisi id pesan.
     */
    public function submit(Request $request): JsonResponse
    {
        $this->validate($request, [
            'nama' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'telepon' => 'nullable|string|max:20',
            'subjek' => 'required|string|max:255',
            // min 20 karakter mencegah pesan asal-asalan/spam
            'pesan' => 'required|string|min:20|max:5000',
        ]);

        $message = ContactMessage::create([
            'nama' => $request->input('nama'),
            'email' => $request->input('email'),
            'telepon' => $request->input('telepon'),
            'subjek' => $request->input('subjek'),
            'pesan' => $request->input('pesan'),
            'status' => 'new',
        ]);

        // TODO: Send email notification to admin

        return $this->success([
            'id' => $message->id,
        ], 'Pesan berhasil dikirim. Kami akan merespons dalam 24 jam kerja.');
    }

    /**
     * Menampilkan daftar pesan masuk (Admin).
     *
     * Endpoint: GET /admin/contact-messages
     * Query opsional: status (new/read/replied/archived), search (nama/email/subjek),
     *   sort_by, sort_dir, per_page (default 15).
     *
     * Alur: bangun query -> filter status -> pencarian -> urutkan (default terbaru)
     * -> paginasi -> susun respons data + meta halaman.
     *
     * Return: JSON berisi data (array pesan) dan meta (current_page, last_page, per_page, total).
     */
    public function index(Request $request): JsonResponse
    {
        $query = ContactMessage::query();

        // Filter by status
        if ($request->has('status')) {
            $query->where('status', $request->input('status'));
        }

        // Search (nama, email, atau subjek mengandung kata kunci)
        if ($request->has('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('nama', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('subjek', 'like', "%{$search}%");
            });
        }

        // Sort
        $sortBy = $request->input('sort_by', 'created_at');
        $sortDir = $request->input('sort_dir', 'desc');
        $query->orderBy($sortBy, $sortDir);

        // Paginate
        $perPage = $request->input('per_page', 15);
        $messages = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $messages->items(),
            'meta' => [
                'current_page' => $messages->currentPage(),
                'last_page' => $messages->lastPage(),
                'per_page' => $messages->perPage(),
                'total' => $messages->total(),
            ],
        ]);
    }

    /**
     * Menampilkan detail satu pesan (Admin).
     *
     * Endpoint: GET /admin/contact-messages/{id}
     * Parameter: $id = UUID pesan.
     *
     * Alur: cari pesan (404 jika tidak ada) -> otomatis tandai 'read' bila masih 'new'
     * -> kirim datanya.
     *
     * Return: JSON sukses berisi pesan, atau error 404.
     */
    public function show(string $id): JsonResponse
    {
        $message = ContactMessage::find($id);

        if (!$message) {
            return $this->error('Message not found', 404);
        }

        // Mark as read (hanya mengubah jika status masih 'new')
        $message->markAsRead();

        return $this->success($message);
    }

    /**
     * Mengubah status pesan dan catatan admin (Admin).
     *
     * Endpoint: PUT /admin/contact-messages/{id}/status
     * Parameter: $id = UUID pesan. Request body: status (new/read/replied/archived),
     *   catatan_admin (opsional, maks 1000 karakter).
     *
     * Alur:
     * 1. Validasi (status harus salah satu dari 4 nilai yang diizinkan).
     * 2. Cari pesan, 404 jika tidak ada.
     * 3. Siapkan data update: status, plus catatan_admin bila dikirim.
     * 4. Jika status 'replied', isi dibalas_pada dengan waktu sekarang.
     * 5. Simpan.
     *
     * Return: JSON sukses berisi pesan terbaru.
     */
    public function updateStatus(Request $request, string $id): JsonResponse
    {
        $this->validate($request, [
            'status' => 'required|in:new,read,replied,archived',
            'catatan_admin' => 'nullable|string|max:1000',
        ]);

        $message = ContactMessage::find($id);

        if (!$message) {
            return $this->error('Message not found', 404);
        }

        $updateData = ['status' => $request->input('status')];

        if ($request->has('catatan_admin')) {
            $updateData['catatan_admin'] = $request->input('catatan_admin');
        }

        // Catat waktu balasan hanya saat status diubah menjadi 'replied'
        if ($request->input('status') === 'replied') {
            $updateData['dibalas_pada'] = Carbon::now();
        }

        $message->update($updateData);

        return $this->success($message, 'Status updated successfully');
    }

    /**
     * Menghapus pesan (Admin).
     *
     * Endpoint: DELETE /admin/contact-messages/{id}
     * Parameter: $id = UUID pesan.
     *
     * Alur: cari pesan (404 jika tidak ada) -> hapus.
     *
     * Return: JSON sukses (data null) atau error 404.
     */
    public function destroy(string $id): JsonResponse
    {
        $message = ContactMessage::find($id);

        if (!$message) {
            return $this->error('Message not found', 404);
        }

        $message->delete();

        return $this->success(null, 'Message deleted successfully');
    }

    /**
     * Menampilkan statistik jumlah pesan (Admin, untuk dashboard).
     *
     * Endpoint: GET /admin/contact-messages/stats
     * Request: tidak ada parameter.
     *
     * Alur: hitung total, jumlah per status, pesan hari ini, dan pesan minggu ini
     * (dari awal sampai akhir minggu berjalan).
     *
     * Return: JSON berisi total, new, read, replied, archived, today, this_week.
     */
    public function statistics(): JsonResponse
    {
        $stats = [
            'total' => ContactMessage::count(),
            'new' => ContactMessage::where('status', 'new')->count(),
            'read' => ContactMessage::where('status', 'read')->count(),
            'replied' => ContactMessage::where('status', 'replied')->count(),
            'archived' => ContactMessage::where('status', 'archived')->count(),
            // whereDate membandingkan tanggalnya saja (jam diabaikan)
            'today' => ContactMessage::whereDate('created_at', Carbon::today())->count(),
            'this_week' => ContactMessage::whereBetween('created_at', [
                Carbon::now()->startOfWeek(),
                Carbon::now()->endOfWeek(),
            ])->count(),
        ];

        return $this->success($stats);
    }
}
