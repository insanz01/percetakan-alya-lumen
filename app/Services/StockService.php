<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\StockException;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Satu-satunya pintu perubahan stok produk retail. Setiap perubahan mencatat StockMovement (jejak audit).
 * Stok TIDAK diubah lewat form produk (kolom tidak ada di $fillable).
 */
class StockService
{
    /** Status pesanan yang berarti barang sudah dipakai/keluar -> stok dikurangi (sekali). */
    public const DEDUCT_STATUSES = ['in_production', 'finishing', 'shipped', 'delivered'];

    /**
     * Ubah stok sebesar $delta (bertanda) dan catat mutasinya.
     * Tidak memblokir stok minus: pemanggil yang perlu larangan memeriksa sendiri (penyesuaian manual & opname).
     */
    public function adjust(Product $product, int $delta, string $tipe, ?User $actor = null, ?string $note = null, ?array $reference = null): StockMovement
    {
        return DB::transaction(function () use ($product, $delta, $tipe, $actor, $note, $reference) {
            $fresh = Product::lockForUpdate()->findOrFail($product->id); // baca stok terkini (bukan salinan lama)
            $before = (int) $fresh->makeVisible('stok')->stok;
            $after = $before + $delta;

            $fresh->stok = $after;
            $fresh->save();
            $product->stok = $after;

            return StockMovement::create([
                'produk_id' => $fresh->id,
                'produk_nama' => $fresh->nama,
                'tipe' => $tipe,
                'jumlah' => $delta,
                'stok_sebelum' => $before,
                'stok_sesudah' => $after,
                'referensi_tipe' => $reference[0] ?? null,
                'referensi_id' => $reference[1] ?? null,
                'catatan' => $note,
                'user_id' => $actor?->id,
                'user_nama' => $actor?->nama,
            ]);
        });
    }

    /** Penyesuaian manual (stok masuk/keluar): wajib catatan; hasil tidak boleh minus. */
    public function manualAdjust(Product $product, int $delta, string $note, User $actor): StockMovement
    {
        $this->assertRetail($product);
        if ($delta === 0) {
            throw new StockException('Jumlah penyesuaian tidak boleh 0.', 422);
        }
        $current = (int) Product::findOrFail($product->id)->makeVisible('stok')->stok;
        if ($current + $delta < 0) {
            throw new StockException("Stok tidak boleh minus (stok saat ini {$current}).", 422);
        }

        return $this->adjust($product, $delta, StockMovement::TIPE_MANUAL, $actor, $note);
    }

    /**
     * Selaraskan stok dengan status pesanan (idempoten - aman dipanggil berulang):
     *  - status masuk DEDUCT_STATUSES & belum dikurangi  -> kurangi stok item retail
     *  - status keluar dari DEDUCT_STATUSES (mis. dibatalkan) & sudah dikurangi -> kembalikan persis yang pernah dikurangi
     */
    public function syncOrder(Order $order, ?User $actor = null): void
    {
        $shouldDeduct = in_array($order->status, self::DEDUCT_STATUSES, true);
        $deducted = $order->stok_dikurangi_pada !== null;
        if ($shouldDeduct === $deducted) {
            return;
        }

        DB::transaction(function () use ($order, $actor, $shouldDeduct) {
            $note = "Pesanan {$order->nomor_pesanan}";
            $ref = ['pesanan', $order->id];

            if ($shouldDeduct) {
                foreach ($order->items()->with('product')->get() as $item) {
                    if ($item->product && $item->product->produk_retail) {
                        $this->adjust($item->product, -(int) $item->jumlah, StockMovement::TIPE_PESANAN_KURANG, $actor, $note, $ref);
                    }
                }
                $order->stok_dikurangi_pada = Carbon::now();
            } else {
                // Kembalikan sebesar mutasi pesanan ini (bukan menghitung ulang dari item) agar tepat walau data produk berubah
                $net = StockMovement::where('referensi_tipe', 'pesanan')->where('referensi_id', $order->id)
                    ->whereNotNull('produk_id')->get()->groupBy('produk_id')
                    ->map(fn ($rows) => (int) $rows->sum('jumlah'));
                foreach ($net as $produkId => $sum) {
                    $product = Product::find($produkId);
                    if ($product && $sum < 0) {
                        $this->adjust($product, -$sum, StockMovement::TIPE_PESANAN_KEMBALI, $actor, $note, $ref);
                    }
                }
                $order->stok_dikurangi_pada = null;
            }
            $order->save();
        });
    }

    /** Ringkasan untuk strip statistik: total produk retail, habis (<=0), dan menipis (<= minimum). */
    public function summary(): array
    {
        $rows = Product::where('produk_retail', true)->get()->each->makeVisible(['stok', 'stok_minimum']);

        return [
            'total' => $rows->count(),
            'habis' => $rows->filter(fn ($p) => $p->stok <= 0)->count(),
            'menipis' => $rows->filter(fn ($p) => $p->stok > 0 && $p->stok <= $p->stok_minimum)->count(),
            'total_unit' => (int) $rows->sum('stok'),
        ];
    }

    /** Status stok untuk tampilan: habis | menipis | aman. */
    public static function statusOf(int $stok, int $minimum): string
    {
        return $stok <= 0 ? 'habis' : ($stok <= $minimum ? 'menipis' : 'aman');
    }

    private function assertRetail(Product $product): void
    {
        if (!$product->produk_retail) {
            throw new StockException('Stok hanya dikelola untuk produk retail.', 422);
        }
    }
}
