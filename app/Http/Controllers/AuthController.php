<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\LoginRateLimiter;
use App\Services\TwoFactorService;
use App\Support\JwtSecret;
use App\Support\TwoFactorChallenge;
use App\Support\TwoFactorException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;

/**
 * AuthController
 *
 * Mengurus autentikasi: registrasi, login (pelanggan & admin), profil, ganti/reset password,
 * dan pembuatan token JWT. Token dikirim client pada header Authorization: Bearer <token>
 * lalu diverifikasi oleh middleware 'auth' yang mengisi $request->auth.
 */
class AuthController extends Controller
{
    /**
     * Mendaftarkan akun pelanggan baru.
     *
     * Endpoint: POST /api/v1/auth/register (publik)
     * Body: nama, email (unik), password (min 6, + password_confirmation), telepon (opsional).
     *
     * Alur: validasi -> simpan user (password di-hash, peran 'customer', aktif) -> buat token JWT.
     *
     * @param  Request $request
     * @return \Illuminate\Http\JsonResponse  user + token (201), atau 422 jika validasi gagal
     */
    public function register(Request $request)
    {
        $this->validate($request, [
            'nama' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'password' => 'required|string|min:6|confirmed',
            'telepon' => 'nullable|string',
        ], [
            'nama.required' => 'Nama wajib diisi',
            'email.required' => 'Email wajib diisi',
            'email.email' => 'Format email tidak valid',
            'email.unique' => 'Email sudah terdaftar',
            'password.required' => 'Password wajib diisi',
            'password.min' => 'Password minimal 6 karakter',
            'password.confirmed' => 'Konfirmasi password tidak cocok',
        ]);

        // Password tidak pernah disimpan polos, selalu di-hash (bcrypt)
        $user = User::create([
            'nama' => $request->input('nama'),
            'email' => $request->input('email'),
            'password' => Hash::make($request->input('password')),
            'telepon' => $request->input('telepon'),
            'peran' => 'customer',
            'aktif' => true,
        ]);

        $token = $this->generateToken($user);

        return $this->successResponse([
            'user' => $user,
            'token' => $token,
        ], 'Registrasi berhasil', 201);
    }

    /**
     * Login pelanggan.
     *
     * Endpoint: POST /api/v1/auth/login (publik)
     * Body: email, password.
     *
     * Alur: validasi -> cari user by email -> cocokkan password dengan hash -> pastikan akun aktif
     * -> buat token JWT.
     *
     * @param  Request $request
     * @return \Illuminate\Http\JsonResponse  user + token; 401 jika email/password salah, 403 jika nonaktif
     */
    public function login(Request $request, LoginRateLimiter $limiter)
    {
        $this->validate($request, [
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        [$user, $blocked] = $this->authenticate($request, $limiter);
        if ($blocked) {
            return $blocked;
        }

        if (!$user->aktif) {
            return $this->errorResponse('Akun Anda tidak aktif', 403);
        }

        // Login toko hanya untuk pelanggan; akun staf (admin/super admin) masuk lewat aplikasi admin.
        if ($user->isAdmin()) {
            return $this->errorResponse('Akun staf tidak dapat masuk dari toko. Gunakan aplikasi admin.', 403);
        }

        // Akun dengan verifikasi dua langkah wajib lewat login admin (yang meminta kode);
        // jika tidak, jalur ini akan melewati 2FA.
        if ($user->two_factor_enabled) {
            return $this->errorResponse('Akun ini dilindungi verifikasi dua langkah. Masuk melalui halaman login admin.', 403);
        }

        $token = $this->generateToken($user);

        return $this->successResponse([
            'user' => $user,
            'token' => $token,
        ], 'Login berhasil');
    }

    /**
     * Login khusus admin.
     *
     * Endpoint: POST /api/v1/auth/admin/login (publik)
     * Body: email, password.
     *
     * Alur: sama dengan login(), ditambah cek peran admin/super_admin lewat isAdmin().
     *
     * @param  Request $request
     * @return \Illuminate\Http\JsonResponse  user + token; 401 salah kredensial, 403 bukan admin / nonaktif
     */
    public function adminLogin(Request $request, LoginRateLimiter $limiter)
    {
        $this->validate($request, [
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        [$user, $blocked] = $this->authenticate($request, $limiter);
        if ($blocked) {
            return $blocked;
        }

        // Cek role: hanya admin/super_admin yang boleh masuk panel admin
        if (!$user->isAdmin()) {
            return $this->errorResponse('Anda tidak memiliki akses admin', 403);
        }

        if (!$user->aktif) {
            return $this->errorResponse('Akun Anda tidak aktif', 403);
        }

        // Password benar tetapi 2FA aktif: belum ada token akses, hanya tantangan berumur 5 menit
        if ($user->two_factor_enabled) {
            return $this->successResponse([
                'two_factor_required' => true,
                'challenge_token' => TwoFactorChallenge::issue($user->id),
            ], 'Verifikasi dua langkah diperlukan');
        }

        $token = $this->generateToken($user);

        return $this->successResponse([
            'user' => $user,
            'token' => $token,
        ], 'Login berhasil');
    }

    /**
     * Langkah kedua login admin: tukar token tantangan + kode (TOTP 6 digit atau kode pemulihan) dengan token akses.
     *
     * Endpoint: POST /api/v1/auth/admin/login/two-factor
     * Body: challenge_token, code
     */
    public function adminLoginTwoFactor(Request $request, TwoFactorService $twoFactor)
    {
        $this->validate($request, [
            'challenge_token' => 'required|string',
            'code' => 'required|string|max:32',
        ]);

        try {
            $user = User::find(TwoFactorChallenge::userId($request->input('challenge_token')));

            if (!$user || !$user->isAdmin() || !$user->aktif || !$user->two_factor_enabled) {
                throw new TwoFactorException('Sesi verifikasi tidak valid.', 401);
            }

            $twoFactor->verifyLogin($user, $request->input('code'));
        } catch (TwoFactorException $e) {
            return $e->retryAfter ? $this->tooManyAttempts($e->retryAfter, $e->getMessage()) : $this->errorResponse($e->getMessage(), $e->status);
        }

        return $this->successResponse([
            'user' => $user,
            'token' => $this->generateToken($user),
        ], 'Login berhasil');
    }

    /**
     * Mengambil data user yang sedang login beserta daftar alamatnya.
     *
     * Endpoint: GET /api/v1/auth/me (middleware: auth)
     *
     * Alur: ambil user dari $request->auth (diisi middleware dari token) -> load relasi addresses.
     *
     * @param  Request $request
     * @return \Illuminate\Http\JsonResponse  data user, atau 401
     */
    public function me(Request $request)
    {
        $user = $request->auth;

        if (!$user) {
            return $this->errorResponse('Unauthorized', 401);
        }

        return $this->successResponse($user->load('addresses'));
    }

    /**
     * Memperbarui profil user yang login.
     *
     * Endpoint: PUT /api/v1/auth/profile (middleware: auth)
     * Body: nama, telepon, foto_profil (semua opsional).
     *
     * Alur: validasi -> update hanya field yang diizinkan (only) agar peran/email tidak bisa diubah.
     *
     * @param  Request $request
     * @return \Illuminate\Http\JsonResponse  user terbaru, atau 401
     */
    public function updateProfile(Request $request)
    {
        $user = $request->auth;

        if (!$user) {
            return $this->errorResponse('Unauthorized', 401);
        }

        $this->validate($request, [
            'nama' => 'sometimes|required|string|max:255',
            'telepon' => 'nullable|string',
            'foto_profil' => 'nullable|string',
        ]);

        $user->update($request->only(['nama', 'telepon', 'foto_profil']));

        return $this->successResponse($user, 'Profil berhasil diupdate');
    }

    /**
     * Mengganti password user yang login.
     *
     * Endpoint: PUT /api/v1/auth/password (middleware: auth)
     * Body: current_password, password (min 6), password_confirmation.
     *
     * Alur: validasi -> cek password lama cocok -> simpan hash password baru.
     *
     * @param  Request $request
     * @return \Illuminate\Http\JsonResponse  pesan sukses, 400 jika password lama salah
     */
    public function changePassword(Request $request)
    {
        $user = $request->auth;

        if (!$user) {
            return $this->errorResponse('Unauthorized', 401);
        }

        $this->validate($request, [
            'current_password' => 'required|string',
            'password' => 'required|string|min:6|confirmed',
        ]);

        if (!Hash::check($request->input('current_password'), $user->password)) {
            return $this->errorResponse('Password saat ini salah', 400);
        }

        $user->password = Hash::make($request->input('password'));
        $user->save();

        return $this->successResponse(null, 'Password berhasil diubah');
    }

    /**
     * Reset password lupa password (tanpa verifikasi email, sesuai keputusan produk).
     *
     * Endpoint: POST /api/v1/auth/reset-password (publik)
     * Body: email (harus terdaftar), password (min 6), password_confirmation.
     *
     * Alur: validasi (email harus ada di tabel users) -> ganti password dengan hash baru.
     *
     * @param  Request $request
     * @return \Illuminate\Http\JsonResponse  pesan sukses
     */
    public function resetPassword(Request $request)
    {
        $this->validate($request, [
            'email' => 'required|email|exists:users,email',
            'password' => 'required|string|min:6|confirmed',
        ]);

        $user = User::where('email', $request->input('email'))->first();

        // Endpoint ini tidak memakai token/OTP: akun admin TIDAK boleh direset lewat sini
        // (siapa pun yang tahu emailnya bisa mengambil alih). Admin mengganti password lewat menu akun.
        if ($user->isAdmin()) {
            return $this->errorResponse('Akun admin tidak dapat direset lewat fitur ini. Hubungi super admin.', 403);
        }

        $user->password = Hash::make($request->input('password'));
        $user->save();

        return $this->successResponse(null, 'Password berhasil direset');
    }

    /**
     * Logout.
     *
     * Endpoint: POST /api/v1/auth/logout (middleware: auth)
     *
     * JWT bersifat stateless, jadi server tidak menyimpan sesi; client cukup menghapus token.
     * Method ini hanya mengembalikan respons agar API konsisten.
     *
     * @return \Illuminate\Http\JsonResponse  pesan sukses
     */
    public function logout()
    {
        return $this->successResponse(null, 'Logout berhasil');
    }

    /**
     * Membuat token JWT untuk user (method internal/private).
     *
     * Payload: iss (penerbit), sub (id user), iat (waktu dibuat), exp (kedaluwarsa 7 hari),
     * dan data user (id, email, peran). Ditandatangani HS256 dengan JWT_SECRET dari file .env.
     *
     * @param  \App\Models\User $user
     * @return string  token JWT
     */
    private function generateToken($user)
    {
        $payload = [
            'iss' => 'percetakan-api',
            'sub' => $user->id,
            'iat' => time(),
            'exp' => time() + (60 * 60 * 24 * 7), // 7 days
            'user' => [
                'id' => $user->id,
                'email' => $user->email,
                'peran' => $user->peran,
            ]
        ];

        return JWT::encode($payload, JwtSecret::get(), 'HS256');
    }

    /**
     * Verifikasi email + password dengan pembatasan percobaan (anti brute force).
     * Dipakai kedua endpoint login agar hitungan gagal digabung dan jalur lain tidak jadi celah.
     *
     * @return array{0:?User,1:?\Illuminate\Http\JsonResponse} [user, null] bila cocok, [null, respons] bila terkunci/salah
     */
    private function authenticate(Request $request, LoginRateLimiter $limiter): array
    {
        $email = (string) $request->input('email');
        $ip = (string) $request->ip();

        // Sedang terkunci: tolak tanpa memeriksa password (password benar pun tidak boleh jadi petunjuk)
        if ($wait = $limiter->retryAfter($email, $ip)) {
            return [null, $this->tooManyAttempts($wait)];
        }

        $user = User::where('email', $email)->first();
        // Hash bcrypt valid tetapi tak dikenal: agar waktu respons email tak terdaftar mirip email terdaftar (tidak membocorkan akun)
        $hash = $user ? $user->password : '$2y$10$qjd/75YeUh4ceS5rdlUxMuDGbLwVjtEcoO5yRdZXx901MNC3fYGyC';

        if (!Hash::check((string) $request->input('password'), $hash) || !$user) {
            $wait = $limiter->registerFailure($email, $ip);

            return [null, $wait ? $this->tooManyAttempts($wait) : $this->errorResponse('Email atau password salah', 401)];
        }

        $limiter->clear($email, $ip);

        return [$user, null];
    }
}
