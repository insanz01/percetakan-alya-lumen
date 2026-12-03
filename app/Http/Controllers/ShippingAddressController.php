<?php

namespace App\Http\Controllers;

use App\Models\ShippingAddress;
use Illuminate\Http\Request;

/**
 * Controller untuk buku alamat pengiriman milik pelanggan yang sedang login.
 * Semua endpoint ada di grup middleware 'auth'. Setiap query selalu dibatasi
 * dengan pengguna_id = user login, sehingga user tidak bisa melihat/mengubah alamat orang lain.
 * Kolom 'utama' menandai alamat default (hanya boleh satu per user).
 */
class ShippingAddressController extends Controller
{
    /**
     * Menampilkan semua alamat milik user yang login.
     *
     * Endpoint: GET /addresses
     * Request: tidak ada parameter (user diambil dari token: $request->auth).
     *
     * Alur: ambil alamat milik user, alamat utama tampil paling atas, lalu urut terbaru.
     *
     * Return: JSON sukses berisi array alamat.
     */
    public function index(Request $request)
    {
        // $request->auth diisi oleh middleware auth (data user dari token)
        $user = $request->auth;

        $addresses = ShippingAddress::where('pengguna_id', $user->id)
            ->orderBy('utama', 'desc')
            ->orderBy('created_at', 'desc')
            ->get();

        return $this->successResponse($addresses);
    }

    /**
     * Menambah alamat baru untuk user yang login.
     *
     * Endpoint: POST /addresses
     * Request body: nama_penerima, telepon, alamat, kota, provinsi, kode_pos (semua wajib),
     *   utama (opsional, true = jadikan alamat default).
     *
     * Alur:
     * 1. Validasi input.
     * 2. Jika utama = true, semua alamat lain milik user di-set utama = false.
     * 3. Simpan alamat baru dengan pengguna_id = user login.
     *
     * Return: JSON sukses berisi alamat baru, status 201 (Created).
     */
    public function store(Request $request)
    {
        $user = $request->auth;

        $this->validate($request, [
            'nama_penerima' => 'required|string|max:255',
            'telepon' => 'required|string|max:20',
            'alamat' => 'required|string',
            'kota' => 'required|string|max:100',
            'provinsi' => 'required|string|max:100',
            'kode_pos' => 'required|string|max:10',
            'utama' => 'nullable|boolean',
        ]);

        // If this is set as default, remove default from others
        // (agar hanya ada satu alamat utama per user)
        if ($request->boolean('utama')) {
            ShippingAddress::where('pengguna_id', $user->id)
                ->update(['utama' => false]);
        }

        $address = ShippingAddress::create([
            'pengguna_id' => $user->id,
            'nama_penerima' => $request->input('nama_penerima'),
            'telepon' => $request->input('telepon'),
            'alamat' => $request->input('alamat'),
            'kota' => $request->input('kota'),
            'provinsi' => $request->input('provinsi'),
            'kode_pos' => $request->input('kode_pos'),
            'utama' => $request->boolean('utama'),
        ]);

        return $this->successResponse($address, 'Alamat berhasil ditambahkan', 201);
    }

    /**
     * Mengubah alamat milik user yang login.
     *
     * Endpoint: PUT /addresses/{id}
     * Parameter: $id = ID alamat. Request body: field alamat yang ingin diubah (opsional semua).
     *
     * Alur:
     * 1. Cari alamat dengan id tersebut DAN milik user login (cek kepemilikan). Tidak ada -> 404.
     * 2. Validasi; 'sometimes' = hanya divalidasi jika field dikirim.
     * 3. Jika utama = true, alamat lain milik user (selain ini) di-set utama = false.
     * 4. Update alamat.
     *
     * Return: JSON sukses berisi alamat terbaru, atau error 404.
     */
    public function update(Request $request, $id)
    {
        $user = $request->auth;

        // Filter pengguna_id mencegah user mengubah alamat milik orang lain
        $address = ShippingAddress::where('id', $id)
            ->where('pengguna_id', $user->id)
            ->first();

        if (!$address) {
            return $this->errorResponse('Alamat tidak ditemukan', 404);
        }

        $this->validate($request, [
            'nama_penerima' => 'sometimes|required|string|max:255',
            'telepon' => 'sometimes|required|string|max:20',
            'alamat' => 'sometimes|required|string',
            'kota' => 'sometimes|required|string|max:100',
            'provinsi' => 'sometimes|required|string|max:100',
            'kode_pos' => 'sometimes|required|string|max:10',
            'utama' => 'nullable|boolean',
        ]);

        // If this is set as default, remove default from others
        if ($request->boolean('utama')) {
            ShippingAddress::where('pengguna_id', $user->id)
                ->where('id', '!=', $id)
                ->update(['utama' => false]);
        }

        $address->update($request->all());

        return $this->successResponse($address, 'Alamat berhasil diupdate');
    }

    /**
     * Menghapus alamat milik user yang login.
     *
     * Endpoint: DELETE /addresses/{id}
     * Parameter: $id = ID alamat.
     *
     * Alur: cari alamat milik user (404 jika tidak ada) -> hapus.
     *
     * Return: JSON sukses (data null) atau error 404.
     */
    public function destroy(Request $request, $id)
    {
        $user = $request->auth;

        $address = ShippingAddress::where('id', $id)
            ->where('pengguna_id', $user->id)
            ->first();

        if (!$address) {
            return $this->errorResponse('Alamat tidak ditemukan', 404);
        }

        $address->delete();

        return $this->successResponse(null, 'Alamat berhasil dihapus');
    }

    /**
     * Menjadikan sebuah alamat sebagai alamat utama (default).
     *
     * Endpoint: belum didaftarkan di routes/web.php (method ini belum bisa diakses lewat HTTP).
     * Parameter: $id = ID alamat.
     *
     * Alur:
     * 1. Cari alamat milik user (404 jika tidak ada).
     * 2. Set utama = false untuk semua alamat user.
     * 3. Set utama = true pada alamat ini lalu simpan.
     *
     * Return: JSON sukses berisi alamat yang menjadi default.
     */
    public function setDefault(Request $request, $id)
    {
        $user = $request->auth;

        $address = ShippingAddress::where('id', $id)
            ->where('pengguna_id', $user->id)
            ->first();

        if (!$address) {
            return $this->errorResponse('Alamat tidak ditemukan', 404);
        }

        // Remove default from all other addresses
        ShippingAddress::where('pengguna_id', $user->id)
            ->update(['utama' => false]);

        // Set this one as default
        $address->utama = true;
        $address->save();

        return $this->successResponse($address, 'Alamat default berhasil diubah');
    }
}
