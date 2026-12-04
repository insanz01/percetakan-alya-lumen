<?php

namespace App\Http\Controllers;

use Laravel\Lumen\Routing\Controller as BaseController;

/**
 * Controller (base class)
 *
 * Kelas induk semua controller. Menyediakan helper format respons JSON yang seragam:
 * { success, message, data } untuk sukses dan { success, message, errors } untuk gagal.
 */
class Controller extends BaseController
{
    /**
     * Alias singkat dari successResponse().
     *
     * @param  mixed  $data     data yang dikirim
     * @param  string $message  pesan
     * @param  int    $code     kode HTTP (default 200)
     * @return \Illuminate\Http\JsonResponse
     */
    protected function success($data, $message = 'Success', $code = 200)
    {
        return $this->successResponse($data, $message, $code);
    }

    /**
     * Alias singkat dari errorResponse().
     *
     * @param  string     $message  pesan error
     * @param  int        $code     kode HTTP (default 400)
     * @param  array|null $errors   detail error (opsional)
     * @return \Illuminate\Http\JsonResponse
     */
    protected function error($message, $code = 400, $errors = null)
    {
        return $this->errorResponse($message, $code, $errors);
    }

    /**
     * Respons JSON sukses: success=true, message, dan data.
     *
     * @param  mixed  $data     data yang dikirim
     * @param  string $message  pesan
     * @param  int    $code     kode HTTP (default 200)
     * @return \Illuminate\Http\JsonResponse
     */
    protected function successResponse($data, $message = 'Success', $code = 200)
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $data
        ], $code);
    }

    /**
     * Respons JSON gagal: success=false, message, dan (opsional) errors.
     *
     * @param  string     $message  pesan error
     * @param  int        $code     kode HTTP (default 400)
     * @param  array|null $errors   detail error; hanya disertakan jika ada
     * @return \Illuminate\Http\JsonResponse
     */
    protected function errorResponse($message, $code = 400, $errors = null)
    {
        $response = [
            'success' => false,
            'message' => $message,
        ];

        if ($errors) {
            $response['errors'] = $errors;
        }

        return response()->json($response, $code);
    }

    /**
     * Respons 429 (terlalu banyak percobaan) dengan sisa waktu tunggu.
     * Body memuat `retry_after` (detik) dan header standar `Retry-After`.
     */
    protected function tooManyAttempts(int $seconds, ?string $message = null)
    {
        $minutes = max(1, (int) ceil($seconds / 60));

        return response()->json([
            'success' => false,
            'message' => $message ?? "Terlalu banyak percobaan login. Coba lagi dalam {$minutes} menit.",
            'retry_after' => $seconds,
        ], 429)->header('Retry-After', (string) $seconds);
    }

    /**
     * Respons JSON untuk data berpaginasi: data (isi halaman) + meta (halaman, total, dll).
     *
     * @param  \Illuminate\Pagination\LengthAwarePaginator $paginator  hasil paginate()
     * @param  string $message  pesan
     * @return \Illuminate\Http\JsonResponse
     */
    protected function paginatedResponse($paginator, $message = 'Success')
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ]
        ]);
    }

    /** Batas atas ukuran halaman; klien tidak bisa meminta lebih banyak dari ini. */
    const MAX_PER_PAGE = 100;

    /**
     * Ukuran halaman ditentukan backend: default dari server, per_page dari klien hanya
     * boleh mengecilkan/mengubah dalam rentang 1..MAX_PER_PAGE (tidak bisa memuat semua data).
     */
    protected function pageSize($request, $default = 15)
    {
        $size = (int) $request->input('per_page', $default);
        return max(1, min(self::MAX_PER_PAGE, $size ?: $default));
    }

    /** Daftar berhalaman bila klien mengirim `page` atau `per_page` (klien lama tanpa keduanya tetap dapat semua). */
    protected function wantsPagination($request)
    {
        return $request->has('page') || $request->has('per_page');
    }
}
