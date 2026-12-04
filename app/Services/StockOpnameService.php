<?php

namespace App\Services;

use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use App\Models\User;
use App\Support\StockException;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Alur stock opname: admin membuat sesi (snapshot stok sistem) -> mengisi hitung fisik -> mengajukan ->
 * super admin mengesahkan (stok berubah) atau menolak (kembali ke draft).
 */
class StockOpnameService
{
    private StockService $stock;

    public function __construct(StockService $stock)
    {
        $this->stock = $stock;
    }

    /**
     * Buat sesi baru berisi snapshot stok produk retail (semua, atau hanya $produkIds).
     * Hanya boleh ada satu opname yang masih berjalan agar tidak saling tumpang tindih.
     */
    public function create(User $actor, ?array $produkIds = null, ?string $catatan = null): StockOpname
    {
        if (StockOpname::whereIn('status', [StockOpname::DRAFT, StockOpname::SUBMITTED])->exists()) {
            throw new StockException('Masih ada stock opname yang belum selesai. Sahkan atau batalkan dulu.', 409);
        }

        $query = Product::where('produk_retail', true)->orderBy('nama');
        if ($produkIds) {
            $query->whereIn('id', $produkIds);
        }
        $products = $query->get()->each->makeVisible('stok');
        if ($products->isEmpty()) {
            throw new StockException('Tidak ada produk retail untuk dihitung.', 422);
        }

        return DB::transaction(function () use ($actor, $products, $catatan) {
            $opname = StockOpname::create([
                'nomor' => $this->newNumber(),
                'status' => StockOpname::DRAFT,
                'catatan' => $catatan,
                'dibuat_oleh' => $actor->id,
                'dibuat_oleh_nama' => $actor->nama,
            ]);
            foreach ($products as $p) {
                StockOpnameItem::create([
                    'opname_id' => $opname->id, 'produk_id' => $p->id, 'produk_nama' => $p->nama, 'stok_sistem' => (int) $p->stok,
                ]);
            }

            return $opname;
        });
    }

    /**
     * Simpan hasil hitung. $rows: [['id' => itemId, 'stok_fisik' => int|null, 'catatan' => ?string], ...]
     */
    public function saveCounts(StockOpname $opname, array $rows): void
    {
        $this->assertStatus($opname, [StockOpname::DRAFT], 'Hasil hitung hanya dapat diubah saat opname berstatus draft.');

        $items = $opname->items()->get()->keyBy('id');
        foreach ($rows as $row) {
            $item = $items->get($row['id'] ?? null);
            if (!$item) {
                throw new StockException('Baris opname tidak ditemukan pada sesi ini.', 422);
            }
            $count = $row['stok_fisik'] ?? null;
            if ($count !== null && (!is_numeric($count) || (int) $count != $count || (int) $count < 0)) {
                throw new StockException("Hasil hitung '{$item->produk_nama}' harus bilangan bulat >= 0.", 422);
            }
            $item->stok_fisik = $count === null ? null : (int) $count;
            if (array_key_exists('catatan', $row)) {
                $item->catatan = $row['catatan'];
            }
            $item->save();
        }
    }

    /** Ajukan untuk disahkan: semua baris wajib sudah dihitung. */
    public function submit(StockOpname $opname, User $actor): void
    {
        $this->assertStatus($opname, [StockOpname::DRAFT], 'Hanya opname berstatus draft yang dapat diajukan.');

        $belum = $opname->items()->whereNull('stok_fisik')->pluck('produk_nama')->all();
        if ($belum) {
            throw new StockException(count($belum) . ' produk belum dihitung.', 422, $belum);
        }

        $opname->status = StockOpname::SUBMITTED;
        $opname->diajukan_oleh = $actor->id;
        $opname->diajukan_oleh_nama = $actor->nama;
        $opname->diajukan_pada = Carbon::now();
        $opname->save();
    }

    /**
     * Sahkan: terapkan selisih (fisik - snapshot) sebagai DELTA pada stok terkini, sehingga perubahan stok yang
     * terjadi selama penghitungan (mis. pesanan masuk) tidak tertimpa. Semua-atau-tidak-sama-sekali.
     */
    public function approve(StockOpname $opname, User $actor): void
    {
        $this->assertStatus($opname, [StockOpname::SUBMITTED], 'Hanya opname yang sudah diajukan yang dapat disahkan.');

        DB::transaction(function () use ($opname, $actor) {
            $plans = [];
            $minus = [];
            foreach ($opname->items()->get() as $item) {
                $selisih = (int) $item->selisih;
                $product = $item->produk_id ? Product::find($item->produk_id) : null;
                if ($selisih === 0 || !$product) {
                    continue; // tak ada selisih / produk sudah dihapus
                }
                $current = (int) $product->makeVisible('stok')->stok;
                if ($current + $selisih < 0) {
                    $minus[] = "{$item->produk_nama}: stok {$current}, selisih {$selisih}";
                }
                $plans[] = [$product, $selisih];
            }
            if ($minus) {
                throw new StockException('Pengesahan akan membuat stok minus; hitung ulang produk berikut.', 422, $minus);
            }

            foreach ($plans as [$product, $selisih]) {
                $this->stock->adjust($product, $selisih, StockMovement::TIPE_OPNAME, $actor, "Opname {$opname->nomor}", ['opname', $opname->id]);
            }

            $opname->status = StockOpname::APPROVED;
            $opname->disahkan_oleh = $actor->id;
            $opname->disahkan_oleh_nama = $actor->nama;
            $opname->disahkan_pada = Carbon::now();
            $opname->save();
        });
    }

    /** Tolak: kembali ke draft agar dihitung ulang; alasan dicatat. */
    public function reject(StockOpname $opname, User $actor, string $reason): void
    {
        $this->assertStatus($opname, [StockOpname::SUBMITTED], 'Hanya opname yang sudah diajukan yang dapat ditolak.');

        $opname->status = StockOpname::DRAFT;
        $opname->diajukan_oleh = null;
        $opname->diajukan_oleh_nama = null;
        $opname->diajukan_pada = null;
        $opname->ditolak_oleh = $actor->id;
        $opname->ditolak_oleh_nama = $actor->nama;
        $opname->ditolak_pada = Carbon::now();
        $opname->ditolak_alasan = $reason;
        $opname->save();
    }

    public function cancel(StockOpname $opname): void
    {
        $this->assertStatus($opname, [StockOpname::DRAFT, StockOpname::SUBMITTED], 'Opname yang sudah disahkan/dibatalkan tidak dapat dibatalkan.');
        $opname->status = StockOpname::CANCELLED;
        $opname->save();
    }

    private function assertStatus(StockOpname $opname, array $allowed, string $message): void
    {
        if (!in_array($opname->status, $allowed, true)) {
            throw new StockException($message, 409);
        }
    }

    private function newNumber(): string
    {
        do {
            $nomor = 'OP-' . Carbon::now()->format('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
        } while (StockOpname::where('nomor', $nomor)->exists());

        return $nomor;
    }
}
