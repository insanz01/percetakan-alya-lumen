<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\StockMovement;
use App\Services\StockService;
use App\Support\StockException;
use Illuminate\Http\Request;

/** Stok produk retail: daftar, ringkasan, riwayat mutasi, penyesuaian manual, dan stok minimum. */
class StockController extends Controller
{
    private StockService $stock;

    public function __construct(StockService $stock)
    {
        $this->stock = $stock;
    }

    /** GET /admin/stock?search=&status=habis|menipis|aman&page= */
    public function index(Request $request)
    {
        $query = Product::where('produk_retail', true);

        if ($search = $request->input('search')) {
            $query->where('nama', 'like', "%{$search}%");
        }
        match ($request->input('status')) {
            'habis' => $query->where('stok', '<=', 0),
            'menipis' => $query->where('stok', '>', 0)->whereColumn('stok', '<=', 'stok_minimum'),
            'aman' => $query->whereColumn('stok', '>', 'stok_minimum')->where('stok', '>', 0),
            default => null,
        };

        $page = $query->orderBy('nama')->paginate((int) $request->input('per_page', 15));
        $page->setCollection($page->getCollection()->map(fn (Product $p) => $this->row($p))->values());

        return $this->paginatedResponse($page);
    }

    /** GET /admin/stock/summary */
    public function summary()
    {
        return $this->successResponse($this->stock->summary());
    }

    /** GET /admin/stock/movements?produk_id=&tipe=&page= - jejak audit perubahan stok. */
    public function movements(Request $request)
    {
        $query = StockMovement::query()->orderByDesc('created_at');
        foreach (['produk_id', 'tipe'] as $filter) {
            if ($request->filled($filter)) {
                $query->where($filter, $request->input($filter));
            }
        }

        return $this->paginatedResponse($query->paginate((int) $request->input('per_page', 15)));
    }

    /** POST /admin/stock/{produkId}/adjust { jumlah (+/-), catatan } - stok masuk/keluar manual. */
    public function adjust(Request $request, $produkId)
    {
        $this->validate($request, [
            'jumlah' => 'required|integer',
            'catatan' => 'required|string|min:3|max:500',
        ]);

        $product = Product::find($produkId);
        if (!$product) {
            return $this->errorResponse('Produk tidak ditemukan', 404);
        }

        try {
            $movement = $this->stock->manualAdjust($product, (int) $request->input('jumlah'), $request->input('catatan'), $request->auth);
        } catch (StockException $e) {
            return $this->errorResponse($e->getMessage(), $e->status);
        }

        return $this->successResponse(['movement' => $movement, 'stok' => $movement->stok_sesudah], 'Stok diperbarui');
    }

    /** PUT /admin/stock/{produkId}/settings { stok_minimum } */
    public function settings(Request $request, $produkId)
    {
        $this->validate($request, ['stok_minimum' => 'required|integer|min:0']);

        $product = Product::where('produk_retail', true)->find($produkId);
        if (!$product) {
            return $this->errorResponse('Produk retail tidak ditemukan', 404);
        }

        $product->stok_minimum = (int) $request->input('stok_minimum');
        $product->save();

        return $this->successResponse($this->row($product->fresh()), 'Stok minimum diperbarui');
    }

    private function row(Product $p): array
    {
        $p->makeVisible(['stok', 'stok_minimum']);

        return [
            'id' => $p->id,
            'nama' => $p->nama,
            'gambar' => $p->gambar,
            'aktif' => $p->aktif,
            'stok' => (int) $p->stok,
            'stok_minimum' => (int) $p->stok_minimum,
            'stok_status' => StockService::statusOf((int) $p->stok, (int) $p->stok_minimum),
        ];
    }
}
