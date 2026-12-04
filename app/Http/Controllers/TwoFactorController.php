<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\TwoFactorService;
use App\Support\TwoFactorException;
use Illuminate\Http\Request;

/**
 * Pengelolaan verifikasi dua langkah (authenticator app) untuk akun admin.
 * Seluruh logika ada di TwoFactorService; controller hanya validasi input & bentuk respons.
 */
class TwoFactorController extends Controller
{
    private TwoFactorService $twoFactor;

    public function __construct(TwoFactorService $twoFactor)
    {
        $this->twoFactor = $twoFactor;
    }

    /** POST /auth/two-factor/setup - mulai: rahasia + URI otpauth (untuk QR). */
    public function setup(Request $request)
    {
        return $this->run(fn () => $this->successResponse($this->twoFactor->beginSetup($request->auth), 'Pindai kode QR lalu masukkan kode 6 digit untuk mengaktifkan.'));
    }

    /** POST /auth/two-factor/enable { code } - konfirmasi & aktifkan; mengembalikan kode pemulihan (sekali tampil). */
    public function enable(Request $request)
    {
        $this->validate($request, ['code' => 'required|string|max:32']);

        return $this->run(function () use ($request) {
            $codes = $this->twoFactor->enable($request->auth, $request->input('code'));

            return $this->successResponse(['recovery_codes' => $codes], 'Verifikasi dua langkah aktif. Simpan kode pemulihan Anda.');
        });
    }

    /** POST /auth/two-factor/disable { password, code } */
    public function disable(Request $request)
    {
        $this->validate($request, ['password' => 'required|string', 'code' => 'required|string|max:32']);

        return $this->run(function () use ($request) {
            $this->twoFactor->disable($request->auth, $request->input('password'), $request->input('code'));

            return $this->successResponse(null, 'Verifikasi dua langkah dinonaktifkan.');
        });
    }

    /** POST /auth/two-factor/recovery-codes { password, code } - buat ulang kode pemulihan. */
    public function recoveryCodes(Request $request)
    {
        $this->validate($request, ['password' => 'required|string', 'code' => 'required|string|max:32']);

        return $this->run(function () use ($request) {
            $codes = $this->twoFactor->regenerateRecoveryCodes($request->auth, $request->input('password'), $request->input('code'));

            return $this->successResponse(['recovery_codes' => $codes], 'Kode pemulihan baru dibuat. Kode lama tidak berlaku lagi.');
        });
    }

    /**
     * POST /admin/customers/{id}/two-factor/reset (khusus super admin).
     * Pemulihan bila admin lain kehilangan perangkat authenticator-nya.
     */
    public function reset(Request $request, $id)
    {
        $user = User::find($id);
        if (!$user) {
            return $this->errorResponse('User tidak ditemukan', 404);
        }
        if ($user->id === $request->auth->id) {
            return $this->errorResponse('Untuk akun Anda sendiri gunakan menu Keamanan.', 422);
        }

        $this->twoFactor->reset($user);

        return $this->successResponse($user, 'Verifikasi dua langkah akun tersebut direset.');
    }

    private function run(callable $action)
    {
        try {
            return $action();
        } catch (TwoFactorException $e) {
            return $e->retryAfter ? $this->tooManyAttempts($e->retryAfter, $e->getMessage()) : $this->errorResponse($e->getMessage(), $e->status);
        }
    }
}
