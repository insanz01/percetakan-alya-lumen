<?php

namespace App\Http\Middleware;

use Closure;

/**
 * Middleware khusus super admin (alias 'superadmin').
 * Dipakai untuk route sensitif: pengaturan website dan manajemen akun admin/staff.
 * Harus berjalan setelah middleware 'auth' agar $request->auth sudah terisi.
 */
class EnsureUserIsSuperAdmin
{
    public function handle($request, Closure $next)
    {
        if (!$request->auth || $request->auth->peran !== 'super_admin') {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak. Khusus super admin.'
            ], 403);
        }

        return $next($request);
    }
}
