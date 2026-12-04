<?php

namespace App\Http\Controllers;

use App\Models\StockOpname;
use App\Services\StockOpnameService;
use App\Support\StockException;
use Illuminate\Http\Request;

/**
 * Stock opname. Admin membuat, menghitung, dan mengajukan; hanya super admin yang mengesahkan/menolak
 * (rute approve & reject dijaga middleware 'superadmin').
 */
class StockOpnameController extends Controller
{
    private StockOpnameService $opnames;

    public function __construct(StockOpnameService $opnames)
    {
        $this->opnames = $opnames;
    }

    /** GET /admin/stock-opnames?status= */
    public function index(Request $request)
    {
        $query = StockOpname::query()
            ->withCount(['items', 'items as terhitung' => fn ($q) => $q->whereNotNull('stok_fisik')])
            ->orderByDesc('created_at');
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        return $this->paginatedResponse($query->paginate((int) $request->input('per_page', 15)));
    }

    /** GET /admin/stock-opnames/{id} - sesi beserta baris (stok sistem, fisik, selisih). */
    public function show($id)
    {
        $opname = StockOpname::with('items')->find($id);

        return $opname ? $this->successResponse($opname) : $this->errorResponse('Stock opname tidak ditemukan', 404);
    }

    /** POST /admin/stock-opnames { produk_ids?, catatan? } */
    public function store(Request $request)
    {
        $this->validate($request, [
            'produk_ids' => 'nullable|array',
            'produk_ids.*' => 'string',
            'catatan' => 'nullable|string|max:500',
        ]);

        return $this->run(function () use ($request) {
            $opname = $this->opnames->create($request->auth, $request->input('produk_ids'), $request->input('catatan'));

            return $this->successResponse($opname->load('items'), 'Stock opname dibuat', 201);
        });
    }

    /** PUT /admin/stock-opnames/{id}/items { items: [{ id, stok_fisik, catatan? }] } */
    public function saveItems(Request $request, $id)
    {
        $this->validate($request, ['items' => 'required|array|min:1', 'items.*.id' => 'required|string']);

        return $this->withOpname($id, function (StockOpname $opname) use ($request) {
            $this->opnames->saveCounts($opname, $request->input('items'));

            return $this->successResponse($opname->load('items'), 'Hasil hitung disimpan');
        });
    }

    /** POST /admin/stock-opnames/{id}/submit */
    public function submit(Request $request, $id)
    {
        return $this->withOpname($id, function (StockOpname $opname) use ($request) {
            $this->opnames->submit($opname, $request->auth);

            return $this->successResponse($opname->load('items'), 'Diajukan untuk disahkan');
        });
    }

    /** POST /admin/stock-opnames/{id}/approve (khusus super admin) - stok berubah. */
    public function approve(Request $request, $id)
    {
        return $this->withOpname($id, function (StockOpname $opname) use ($request) {
            $this->opnames->approve($opname, $request->auth);

            return $this->successResponse($opname->fresh('items'), 'Stock opname disahkan, stok diperbarui');
        });
    }

    /** POST /admin/stock-opnames/{id}/reject { alasan } (khusus super admin) */
    public function reject(Request $request, $id)
    {
        $this->validate($request, ['alasan' => 'required|string|min:3|max:500']);

        return $this->withOpname($id, function (StockOpname $opname) use ($request) {
            $this->opnames->reject($opname, $request->auth, $request->input('alasan'));

            return $this->successResponse($opname->load('items'), 'Dikembalikan untuk dihitung ulang');
        });
    }

    /** POST /admin/stock-opnames/{id}/cancel - pembuat atau super admin. */
    public function cancel(Request $request, $id)
    {
        return $this->withOpname($id, function (StockOpname $opname) use ($request) {
            $user = $request->auth;
            if ($user->peran !== 'super_admin' && $opname->dibuat_oleh !== $user->id) {
                return $this->errorResponse('Hanya pembuat atau super admin yang dapat membatalkan.', 403);
            }
            $this->opnames->cancel($opname);

            return $this->successResponse($opname->load('items'), 'Stock opname dibatalkan');
        });
    }

    private function withOpname($id, callable $action)
    {
        $opname = StockOpname::find($id);
        if (!$opname) {
            return $this->errorResponse('Stock opname tidak ditemukan', 404);
        }

        return $this->run(fn () => $action($opname));
    }

    private function run(callable $action)
    {
        try {
            return $action();
        } catch (StockException $e) {
            return $this->errorResponse($e->getMessage(), $e->status, $e->details ? ['detail' => $e->details] : null);
        }
    }
}
