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
}
