<?php

namespace App\Http\Controllers;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * UserController
 *
 * Manajemen data pelanggan/user oleh admin: daftar, detail, ubah, hapus, dan statistik dashboard.
 * Semua route-nya berada di grup /api/v1/admin/* (middleware auth + admin).
 */
class UserController extends Controller
{
    /**
     * Daftar user (default hanya pelanggan) dengan filter, pencarian, dan sorting.
     *
     * Endpoint: GET /api/v1/admin/customers
     * Query opsional: peran, active, search (nama/email/telepon), sort_by, sort_dir, per_page.
     *
     * Alur: query user + alamat + jumlah pesanan -> filter -> urutkan ->
     * jika ada per_page pakai paginasi, jika tidak kembalikan semua data.
     *
     * @param  Request $request
     * @return \Illuminate\Http\JsonResponse  daftar user (dengan meta bila dipaginasi)
     */
    public function index(Request $request)
    {
        // withCount('orders') menambah kolom orders_count (jumlah pesanan per user)
        $query = User::with('addresses')->withCount('orders');

        // Filter by role
        // Daftar admin/staff (?staff=1 atau ?peran=admin|super_admin) hanya boleh dilihat super admin
        if ($request->boolean('staff') || in_array($request->input('peran'), ['admin', 'super_admin'])) {
            if ($request->auth->peran !== 'super_admin') {
                return $this->errorResponse('Akses ditolak. Khusus super admin.', 403);
            }
            $request->boolean('staff')
                ? $query->whereIn('peran', ['admin', 'super_admin'])
                : $query->where('peran', $request->input('peran'));
        } elseif ($request->has('peran')) {
            $query->where('peran', $request->input('peran'));
        } else {
            // Default: only customers
            $query->where('peran', 'customer');
        }

        // Filter by active status
        if ($request->has('active')) {
            $query->where('aktif', $request->boolean('active'));
        }

        // Search
        if ($request->has('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('nama', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('telepon', 'like', "%{$search}%");
            });
        }

        // Sort
        $sortBy = $request->input('sort_by', 'created_at');
        $sortDir = $request->input('sort_dir', 'desc');
        $query->orderBy($sortBy, $sortDir);

        // Pagination
        if ($this->wantsPagination($request)) {
            $users = $query->paginate($this->pageSize($request));
            return $this->paginatedResponse($users);
        }

        return $this->successResponse($query->get());
    }

    /**
     * Detail satu user beserta alamat dan pesanannya.
     *
     * Endpoint: GET /api/v1/admin/customers/{id}
     *
     * @param  string $id  ID user
     * @return \Illuminate\Http\JsonResponse  data user, atau 404 bila tidak ada
     */
    public function show($id)
    {
        $user = User::with(['addresses', 'orders'])->find($id);

        if (!$user) {
            return $this->errorResponse('User tidak ditemukan', 404);
        }

        return $this->successResponse($user);
    }

    /**
     * Membuat user baru (oleh admin).
     *
     * Endpoint: belum didaftarkan di routes/web.php (saat ini tidak bisa diakses lewat API).
     * Body: nama, email (unik), password (min 6), telepon, peran (customer/admin/super_admin).
     *
     * Alur: validasi -> simpan user dengan password ter-hash, peran default 'customer'.
     *
     * @param  Request $request
     * @return \Illuminate\Http\JsonResponse  user baru (201)
     */
    public function store(Request $request)
    {
        $this->validate($request, [
            'nama' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'password' => 'required|string|min:6',
            'telepon' => 'nullable|string',
            'peran' => 'nullable|in:customer,admin,super_admin',
        ]);

        $user = User::create([
            'nama' => $request->input('nama'),
            'email' => $request->input('email'),
            'password' => Hash::make($request->input('password')),
            'telepon' => $request->input('telepon'),
            'peran' => $request->input('peran', 'customer'),
            'aktif' => true,
        ]);

        return $this->successResponse($user, 'User berhasil dibuat', 201);
    }

    /**
     * Memperbarui data user (oleh admin).
     *
     * Endpoint: PUT /api/v1/admin/customers/{id}
     * Body (opsional): nama, email, telepon, aktif, password.
     *
     * Alur: cari user -> validasi (email unik, kecuali milik user ini sendiri) ->
     * ambil field yang diizinkan -> hash password bila diisi -> update.
     *
     * @param  Request $request
     * @param  string  $id  ID user
     * @return \Illuminate\Http\JsonResponse  user terbaru, atau 404
     */
    public function update(Request $request, $id)
    {
        $user = User::find($id);

        if (!$user) {
            return $this->errorResponse('User tidak ditemukan', 404);
        }

        // Akun admin/staff hanya boleh diubah super admin (mencegah admin biasa mengambil alih akun super admin)
        if ($user->peran !== 'customer' && $request->auth->peran !== 'super_admin') {
            return $this->errorResponse('Akses ditolak. Khusus super admin.', 403);
        }

        $this->validate($request, [
            'nama' => 'sometimes|required|string|max:255',
            'email' => 'sometimes|required|email|unique:users,email,' . $id,
            'telepon' => 'nullable|string',
            'aktif' => 'nullable|boolean',
            'peran' => 'nullable|in:customer,admin,super_admin',
            'password' => 'nullable|string|min:6',
        ]);

        $data = $request->only(['nama', 'email', 'telepon', 'aktif']);

        // Ubah peran: hanya super admin, dan tidak boleh menurunkan/menonaktifkan akun sendiri
        if ($request->filled('peran') && $request->input('peran') !== $user->peran) {
            if ($request->auth->peran !== 'super_admin' || $user->id === $request->auth->id) {
                return $this->errorResponse('Peran tidak dapat diubah.', 403);
            }
            $data['peran'] = $request->input('peran');
        }
        if ($user->id === $request->auth->id && $request->has('aktif') && !$request->boolean('aktif')) {
            return $this->errorResponse('Tidak dapat menonaktifkan akun sendiri.', 422);
        }

        // Password hanya diganti jika diisi
        if ($request->has('password') && $request->input('password')) {
            $data['password'] = Hash::make($request->input('password'));
        }

        $user->update($data);

        return $this->successResponse($user, 'User berhasil diupdate');
    }

    /**
     * Menghapus user.
     *
     * Endpoint: DELETE /api/v1/admin/customers/{id}
     *
     * @param  string $id  ID user
     * @return \Illuminate\Http\JsonResponse  pesan sukses, atau 404
     */
    public function destroy(Request $request, $id)
    {
        $user = User::find($id);

        if (!$user) {
            return $this->errorResponse('User tidak ditemukan', 404);
        }

        if ($user->peran !== 'customer' && $request->auth->peran !== 'super_admin') {
            return $this->errorResponse('Akses ditolak. Khusus super admin.', 403);
        }
        if ($user->id === $request->auth->id) {
            return $this->errorResponse('Tidak dapat menghapus akun sendiri.', 422);
        }

        $user->delete();

        return $this->successResponse(null, 'User berhasil dihapus');
    }

    /**
     * Statistik pelanggan untuk dashboard admin.
     *
     * Endpoint: GET /api/v1/admin/dashboard/customers
     *
     * Alur: hitung total pelanggan, pelanggan aktif, dan pelanggan baru bulan ini.
     *
     * @return \Illuminate\Http\JsonResponse  array statistik
     */
    public function statistics()
    {
        $thisMonth = Carbon::now()->startOfMonth();

        $stats = [
            'total_customers' => User::where('peran', 'customer')->count(),
            'active_customers' => User::where('peran', 'customer')->where('aktif', true)->count(),
            'new_customers_this_month' => User::where('peran', 'customer')->where('created_at', '>=', $thisMonth)->count(),
        ];

        return $this->successResponse($stats);
    }
}
