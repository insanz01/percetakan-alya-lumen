<?php

namespace App\Http\Controllers;

use App\Models\NewsletterSubscriber;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

/**
 * Controller untuk langganan newsletter (email).
 * - Publik : subscribe dan unsubscribe (lewat token unik di link email).
 * - Admin  : daftar pelanggan, hapus, statistik, dan export (prefix /admin, middleware auth + admin).
 * Logika aktif/nonaktif ada di model NewsletterSubscriber.
 */
class NewsletterController extends Controller
{
    /**
     * Mendaftarkan email ke newsletter (Publik).
     *
     * Endpoint: POST /newsletter/subscribe
     * Request body: email (wajib, format email valid).
     *
     * Alur:
     * 1. Validasi, lalu ubah email ke huruf kecil agar tidak terjadi duplikat beda kapitalisasi.
     * 2. Cek apakah email sudah ada:
     *    - sudah ada & aktif   -> beri pesan "sudah terdaftar".
     *    - sudah ada & nonaktif -> langganan diaktifkan kembali (resubscribe).
     * 3. Jika belum ada -> buat pelanggan baru (token berhenti & tanggal diisi otomatis oleh model).
     *
     * Return: JSON sukses dengan pesan sesuai kondisi (data null).
     */
    public function subscribe(Request $request): JsonResponse
    {
        $this->validate($request, [
            'email' => 'required|email|max:255',
        ]);

        $email = strtolower($request->input('email'));

        // Check if already subscribed
        $existing = NewsletterSubscriber::where('email', $email)->first();

        if ($existing) {
            if ($existing->aktif) {
                return $this->success(null, 'Email sudah terdaftar di newsletter kami.');
            } else {
                // Resubscribe
                $existing->resubscribe();
                return $this->success(null, 'Berhasil berlangganan kembali newsletter kami!');
            }
        }

        // Create new subscriber
        NewsletterSubscriber::create([
            'email' => $email,
            'aktif' => true,
        ]);

        return $this->success(null, 'Terima kasih! Email Anda berhasil didaftarkan untuk newsletter.');
    }

    /**
     * Berhenti berlangganan lewat link di email (Publik).
     *
     * Endpoint: GET /newsletter/unsubscribe/{token}
     * Parameter: $token = token_berhenti unik milik pelanggan (64 karakter acak).
     *
     * Alur:
     * 1. Cari pelanggan berdasarkan token (404 jika tidak valid).
     * 2. Jika sudah nonaktif, beri pesan informasi.
     * 3. Jika masih aktif, panggil unsubscribe() (aktif=false, catat waktunya).
     *
     * Return: JSON sukses atau error 404.
     */
    public function unsubscribe(Request $request, string $token): JsonResponse
    {
        // Token acak dipakai (bukan email) agar orang lain tidak bisa menebak link berhenti
        $subscriber = NewsletterSubscriber::where('token_berhenti', $token)->first();

        if (!$subscriber) {
            return $this->error('Link unsubscribe tidak valid.', 404);
        }

        if (!$subscriber->aktif) {
            return $this->success(null, 'Email sudah tidak berlangganan newsletter.');
        }

        $subscriber->unsubscribe();

        return $this->success(null, 'Email berhasil dihapus dari newsletter.');
    }

    /**
     * Menampilkan daftar pelanggan newsletter (Admin).
     *
     * Endpoint: GET /admin/newsletter
     * Query opsional: active (true/false), search (email), sort_by (default berlangganan_pada),
     *   sort_dir, per_page (default 20).
     *
     * Alur: bangun query -> filter aktif -> cari email -> urutkan -> paginasi -> susun respons.
     *
     * Return: JSON berisi data (array pelanggan) dan meta halaman.
     */
    public function index(Request $request): JsonResponse
    {
        $query = NewsletterSubscriber::query();

        // Filter by active status
        // (FILTER_VALIDATE_BOOLEAN mengubah "true"/"1"/"false"/"0" menjadi boolean)
        if ($request->has('active')) {
            $isActive = filter_var($request->input('active'), FILTER_VALIDATE_BOOLEAN);
            $query->where('aktif', $isActive);
        }

        // Search
        if ($request->has('search')) {
            $query->where('email', 'like', '%' . $request->input('search') . '%');
        }

        // Sort
        $sortBy = $request->input('sort_by', 'berlangganan_pada');
        $sortDir = $request->input('sort_dir', 'desc');
        $query->orderBy($sortBy, $sortDir);

        // Paginate
        $perPage = $request->input('per_page', 20);
        $subscribers = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $subscribers->items(),
            'meta' => [
                'current_page' => $subscribers->currentPage(),
                'last_page' => $subscribers->lastPage(),
                'per_page' => $subscribers->perPage(),
                'total' => $subscribers->total(),
            ],
        ]);
    }

    /**
     * Menghapus pelanggan newsletter (Admin).
     *
     * Endpoint: DELETE /admin/newsletter/{id}
     * Parameter: $id = UUID pelanggan.
     *
     * Alur: cari pelanggan (404 jika tidak ada) -> hapus.
     *
     * Return: JSON sukses (data null) atau error 404.
     */
    public function destroy(string $id): JsonResponse
    {
        $subscriber = NewsletterSubscriber::find($id);

        if (!$subscriber) {
            return $this->error('Subscriber not found', 404);
        }

        $subscriber->delete();

        return $this->success(null, 'Subscriber deleted successfully');
    }

    /**
     * Menampilkan statistik pelanggan newsletter (Admin).
     *
     * Endpoint: GET /admin/newsletter/stats
     * Request: tidak ada parameter.
     *
     * Alur: hitung total, aktif (scope active), berhenti, yang daftar hari ini,
     * dan yang daftar bulan ini.
     *
     * Return: JSON berisi total, active, unsubscribed, today, this_month.
     */
    public function statistics(): JsonResponse
    {
        $stats = [
            'total' => NewsletterSubscriber::count(),
            'active' => NewsletterSubscriber::active()->count(),
            'unsubscribed' => NewsletterSubscriber::where('aktif', false)->count(),
            'today' => NewsletterSubscriber::whereDate('berlangganan_pada', Carbon::today())->count(),
            'this_month' => NewsletterSubscriber::whereBetween('berlangganan_pada', [
                Carbon::now()->startOfMonth(),
                Carbon::now()->endOfMonth(),
            ])->count(),
        ];

        return $this->success($stats);
    }

    /**
     * Mengekspor daftar email pelanggan aktif (Admin).
     *
     * Endpoint: GET /admin/newsletter/export
     * Request: tidak ada parameter.
     *
     * Alur: ambil hanya pelanggan aktif, hanya kolom email dan berlangganan_pada,
     * urut dari yang terbaru, lalu sertakan jumlah dan waktu export (format ISO 8601).
     *
     * Return: JSON berisi subscribers, count, exported_at.
     */
    public function export(): JsonResponse
    {
        $subscribers = NewsletterSubscriber::active()
            ->select('email', 'berlangganan_pada')
            ->orderBy('berlangganan_pada', 'desc')
            ->get();

        return $this->success([
            'subscribers' => $subscribers,
            'count' => $subscribers->count(),
            'exported_at' => Carbon::now()->toIso8601String(),
        ]);
    }
}
