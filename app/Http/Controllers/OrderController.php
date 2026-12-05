<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\StockService;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Promo;
use App\Models\ShippingAddress;
use App\Models\UploadedFile;
use App\Services\ShippingCalculator;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * OrderController
 *
 * Mengelola pesanan (order) percetakan: pelanggan membuat & melihat pesanan,
 * admin melihat daftar, mengubah status pesanan/pembayaran, dan statistik dashboard.
 * Model terkait: Order, OrderItem, Product, Promo, ShippingAddress, UploadedFile.
 */
class OrderController extends Controller
{
    /**
     * Daftar semua pesanan (khusus admin), dengan filter, pencarian, sorting, dan paginasi.
     *
     * Endpoint: GET /api/v1/admin/orders (middleware: auth + admin)
     * Query opsional: status, status_bayar, pengguna_id, search (nomor pesanan / nama / email),
     * start_date, end_date, sort_by (default created_at), sort_dir (default desc), per_page (default 15).
     *
     * Alur: bangun query dasar -> tambahkan filter yang dikirim -> urutkan -> paginasi.
     *
     * @param  Request $request
     * @return \Illuminate\Http\JsonResponse  JSON data + meta paginasi
     */
    public function index(Request $request)
    {
        // Eager loading: ambil relasi user & item+produk sekaligus agar tidak N+1 query
        $query = Order::with(['user', 'items.product']);

        // Filter by status
        if ($request->has('status')) {
            $query->where('status', $request->input('status'));
        }

        // Filter by payment status
        if ($request->has('status_bayar')) {
            $query->where('status_bayar', $request->input('status_bayar'));
        }

        // Filter by user
        if ($request->has('pengguna_id')) {
            $query->where('pengguna_id', $request->input('pengguna_id'));
        }

        // Search by order number (atau nama/email pelanggan lewat relasi user)
        if ($request->has('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('nomor_pesanan', 'like', "%{$search}%")
                    ->orWhereHas('user', function ($q2) use ($search) {
                        $q2->where('nama', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    });
            });
        }

        // Date range (berdasarkan tanggal pesanan dibuat)
        if ($request->has('start_date')) {
            $query->whereDate('created_at', '>=', $request->input('start_date'));
        }
        if ($request->has('end_date')) {
            $query->whereDate('created_at', '<=', $request->input('end_date'));
        }

        // Sort
        $sortBy = $request->input('sort_by', 'created_at');
        $sortDir = $request->input('sort_dir', 'desc');
        $query->orderBy($sortBy, $sortDir);

        // Pagination
        $perPage = $this->pageSize($request, 15);
        $orders = $query->paginate($perPage);

        return $this->paginatedResponse($orders);
    }

    /**
     * Detail satu pesanan berdasarkan ID.
     *
     * Endpoint: GET /api/v1/orders/{id} (middleware: auth)
     *
     * Alur: cari pesanan beserta user, item+produk, dan alamat kirim; jika tidak ada balas 404.
     *
     * @param  string $id  ID (UUID) pesanan
     * @return \Illuminate\Http\JsonResponse  data pesanan, atau 404 bila tidak ditemukan
     */
    public function show(Request $request, $id)
    {
        $order = Order::with(['user', 'items.product', 'shippingAddress', 'riwayatStatus'])->find($id);

        // Hanya pemilik pesanan atau admin yang boleh melihat (cegah akses pesanan milik orang lain lewat id)
        if (!$order || (!$request->auth->isAdmin() && $order->pengguna_id !== $request->auth->id)) {
            return $this->errorResponse('Pesanan tidak ditemukan', 404);
        }

        return $this->successResponse($order);
    }

    /**
     * Detail pesanan berdasarkan nomor pesanan (mis. ORD-20260101-AB12).
     *
     * Endpoint: GET /api/v1/orders/number/{orderNumber} (middleware: auth)
     *
     * Alur: sama seperti show(), tetapi mencari pada kolom nomor_pesanan.
     *
     * @param  string $orderNumber  nomor pesanan
     * @return \Illuminate\Http\JsonResponse  data pesanan, atau 404 bila tidak ditemukan
     */
    public function showByOrderNumber(Request $request, $orderNumber)
    {
        $order = Order::with(['user', 'items.product', 'shippingAddress', 'riwayatStatus'])
            ->where('nomor_pesanan', $orderNumber)
            ->first();

        // Hanya pemilik pesanan atau admin yang boleh melihat (cegah akses pesanan milik orang lain lewat id)
        if (!$order || (!$request->auth->isAdmin() && $order->pengguna_id !== $request->auth->id)) {
            return $this->errorResponse('Pesanan tidak ditemukan', 404);
        }

        return $this->successResponse($order);
    }

    /**
     * Membuat pesanan baru (checkout) oleh pelanggan yang login.
     *
     * Endpoint: POST /api/v1/orders (middleware: auth)
     * Body: alamat_pengiriman_id, metode_pengiriman_id (mis. "jne_reg"), metode_pembayaran,
     * tipe_pembayaran, kode_promo, bukti_transfer_file_id, items[] (produk_id, jumlah, ukuran_id,
     * bahan_id, sisi_cetak_id, finishing_ids, lebar_kustom, tinggi_kustom).
     *
     * Alur:
     * 1. Validasi input.
     * 2. Pastikan alamat milik user yang login.
     * 3. Untuk tiap item: hitung harga satuan di server (harga tier jumlah x ukuran x sisi cetak
     *    + bahan + finishing, lalu kurangi promo produk), akumulasi subtotal dan berat.
     * 4. Hitung ongkir dari penyedia/layanan, berat (kg), dan provinsi tujuan.
     * 5. Validasi kode promo & hitung diskon.
     * 6. total = subtotal + ongkir - diskon; simpan Order, tautkan bukti transfer, simpan OrderItem,
     *    tambah pemakaian promo.
     *
     * Catatan: harga dari client TIDAK dipercaya, semua dihitung ulang di server (anti manipulasi harga).
     *
     * @param  Request $request
     * @return \Illuminate\Http\JsonResponse  pesanan + item + alamat (201), atau error 422
     */
    public function store(Request $request)
    {
        $this->validate($request, [
            'alamat_pengiriman_id' => 'required|exists:shipping_addresses,id',
            'metode_pengiriman_id' => 'required|string',
            'metode_pembayaran' => 'required|string',
            'tipe_pembayaran' => 'nullable|string',
            'kode_promo' => 'nullable|string',
            'bukti_transfer_file_id' => 'nullable|exists:uploaded_files,id',
            'items' => 'required|array|min:1',
            'items.*.produk_id' => 'required|exists:products,id',
            'items.*.jumlah' => 'required|integer|min:1',
            'items.*.ukuran_id' => 'nullable|string',
            'items.*.bahan_id' => 'nullable|string',
            'items.*.sisi_cetak_id' => 'nullable|string',
            'items.*.finishing_ids' => 'nullable|array',
            'items.*.lebar_kustom' => 'nullable|integer|min:1',
            'items.*.tinggi_kustom' => 'nullable|integer|min:1',
        ]);

        // Cek kepemilikan alamat.
        // The address must belong to the authenticated user — never trust it
        // just because the id exists in the table.
        $address = ShippingAddress::where('pengguna_id', $request->auth->id)
            ->find($request->input('alamat_pengiriman_id'));

        if (!$address) {
            return $this->errorResponse('Alamat pengiriman tidak ditemukan', 422);
        }

        // Never trust client-supplied prices, shipping cost, promo discount,
        // or user id — recompute everything server-side from the actual
        // product/promo/shipping-rate records.
        $subtotal = 0;
        $totalWeightGrams = 0;
        $itemsData = [];

        foreach ($request->input('items') as $item) {
            $product = Product::find($item['produk_id']);
            if (!$product || !$product->aktif) {
                return $this->errorResponse('Produk tidak ditemukan: ' . $item['produk_id'], 422);
            }

            $jumlah = (int) $item['jumlah'];

            // Harga dasar per unit: pilih tier harga yang sesuai jumlah (grosir semakin banyak semakin murah)
            $tiers = $product->tier_jumlah ?? [];
            $tier = collect($tiers)->first(
                fn ($t) => $jumlah >= $t['minQty'] && $jumlah <= $t['maxQty']
            );
            $baseUnitPrice = $tier['pricePerUnit'] ?? ($tiers[0]['pricePerUnit'] ?? $product->harga_dasar);

            // Pengali harga berdasarkan ukuran yang dipilih
            $sizes = $product->ukuran ?? [];
            $size = collect($sizes)->firstWhere('id', $item['ukuran_id'] ?? null);
            $sizeMultiplier = $size['priceMultiplier'] ?? 1;

            // Ukuran kustom: pengali = luas kustom / luas ukuran dasar (minimal 1)
            if (
                $size && str_contains(strtolower($size['name'] ?? ''), 'custom')
                && !empty($item['lebar_kustom']) && !empty($item['tinggi_kustom'])
            ) {
                $baseSize = $sizes[0] ?? null;
                $baseArea = ($baseSize['width'] ?? 148) * ($baseSize['height'] ?? 210);
                $customArea = $item['lebar_kustom'] * $item['tinggi_kustom'];
                $sizeMultiplier = max(1, $customArea / $baseArea);
            }

            // Bahan: harga tambahan per unit
            $materials = $product->bahan ?? [];
            $material = collect($materials)->firstWhere('id', $item['bahan_id'] ?? null);
            $materialPrice = $material['pricePerUnit'] ?? 0;

            // Sisi cetak (satu/dua sisi): pengali harga
            $printSides = $product->sisi_cetak ?? [];
            $printSide = collect($printSides)->firstWhere('id', $item['sisi_cetak_id'] ?? null);
            $printSideMultiplier = $printSide['priceMultiplier'] ?? 1;

            // Finishing: jumlahkan harga semua finishing yang dipilih
            $finishingIds = $item['finishing_ids'] ?? [];
            $finishingTotal = 0;
            $finishingNames = [];
            foreach ($product->finishing ?? [] as $f) {
                if (in_array($f['id'], $finishingIds)) {
                    $finishingTotal += $f['price'];
                    $finishingNames[] = $f['name'];
                }
            }

            // Rumus harga satuan
            $unitPrice = ($baseUnitPrice * $sizeMultiplier * $printSideMultiplier) + $materialPrice + $finishingTotal;

            // Potongan promo bawaan produk (persen)
            if ($product->promo && $product->persen_promo) {
                $unitPrice -= $unitPrice * ($product->persen_promo / 100);
            }

            $totalPrice = $unitPrice * $jumlah;
            $subtotal += $totalPrice;
            $totalWeightGrams += ($product->berat_per_pcs ?? 0) * $jumlah;

            // Simpan data item (termasuk snapshot nama ukuran/bahan) untuk dibuat setelah Order ada
            $itemsData[] = [
                'produk_id' => $product->id,
                'ukuran_id' => $item['ukuran_id'] ?? null,
                'nama_ukuran' => $size['name'] ?? null,
                'bahan_id' => $item['bahan_id'] ?? null,
                'nama_bahan' => $material['name'] ?? null,
                'sisi_cetak_id' => $item['sisi_cetak_id'] ?? null,
                'nama_sisi_cetak' => $printSide['name'] ?? null,
                'finishing_ids' => $finishingIds,
                'nama_finishing' => $finishingNames,
                'lebar_kustom' => $item['lebar_kustom'] ?? null,
                'tinggi_kustom' => $item['tinggi_kustom'] ?? null,
                'jumlah' => $jumlah,
                'harga_satuan' => round($unitPrice, 2),
                'harga_total' => round($totalPrice, 2),
                'nama_file_diunggah' => $item['nama_file_diunggah'] ?? null,
                'tautan_file_diunggah' => $item['tautan_file_diunggah'] ?? null,
            ];
        }

        // Re-quote the shipping cost server-side from the id the client picked
        // (e.g. "jne_reg") — never trust a client-supplied amount.
        // Berat dibulatkan ke atas dalam kg, minimal 1 kg
        $weightKg = max(1, ceil($totalWeightGrams / 1000));
        [$providerCode, $serviceCode] = array_pad(
            explode('_', $request->input('metode_pengiriman_id'), 2),
            2,
            null
        );
        $shippingOption = ShippingCalculator::calculate($providerCode, $serviceCode, $weightKg, $address->provinsi);

        if (!$shippingOption) {
            return $this->errorResponse('Metode pengiriman tidak valid', 422);
        }

        $biayaKirim = $shippingOption['cost'];

        // Re-validate the promo code server-side and recompute its discount —
        // never trust a client-supplied discount amount.
        $diskon = 0;
        $promo = null;

        if ($request->filled('kode_promo')) {
            $promo = Promo::where('kode', strtoupper($request->input('kode_promo')))->first();

            if (!$promo || !$promo->isValid()) {
                return $this->errorResponse('Kode promo tidak valid atau sudah kadaluarsa', 422);
            }

            if ($subtotal < $promo->min_beli) {
                return $this->errorResponse(
                    'Minimal pembelian Rp ' . number_format($promo->min_beli, 0, ',', '.') . ' untuk kode promo ini',
                    422
                );
            }

            $diskon = $promo->calculateDiscount($subtotal);
        }

        // Total akhir yang harus dibayar
        $total = $subtotal + $biayaKirim - $diskon;

        // Simpan pesanan; status awal menunggu pembayaran, batas bayar 24 jam
        $order = Order::create([
            'nomor_pesanan' => Order::generateOrderNumber(),
            'pengguna_id' => $request->auth->id,
            'alamat_pengiriman_id' => $address->id,
            'metode_pengiriman' => $shippingOption['service'],
            'kurir' => $shippingOption['provider'],
            'metode_pembayaran' => $request->input('metode_pembayaran'),
            'tipe_pembayaran' => $request->input('tipe_pembayaran'),
            'subtotal' => $subtotal,
            'biaya_kirim' => $biayaKirim,
            'diskon' => $diskon,
            'total' => $total,
            'status' => 'pending_payment',
            'status_bayar' => 'pending',
            'batas_bayar' => Carbon::now()->addHours(24),
            'catatan' => $request->input('catatan'),
        ]);

        $order->catatRiwayat();

        // Tautkan file bukti transfer (hanya milik user ini) ke pesanan
        if ($request->filled('bukti_transfer_file_id')) {
            UploadedFile::where('id', $request->input('bukti_transfer_file_id'))
                ->where('pengguna_id', $request->auth->id)
                ->update(['terkait_id' => $order->id, 'terkait_tipe' => 'order']);
        }

        // Simpan tiap item pesanan
        foreach ($itemsData as $data) {
            OrderItem::create(array_merge($data, [
                'pesanan_id' => $order->id,
                'status' => 'pending_payment',
            ]));
        }

        // Catat pemakaian promo
        if ($promo) {
            $promo->increment('jumlah_penggunaan');
        }

        return $this->successResponse(
            $order->load(['items.product', 'shippingAddress']),
            'Pesanan berhasil dibuat',
            201
        );
    }

    /**
     * Mengubah status alur pesanan (admin), sekaligus status semua item-nya.
     *
     * Endpoint: PUT /api/v1/admin/orders/{id}/status (middleware: auth + admin)
     * Body: status (pending_payment, payment_verified, file_verification, file_rejected,
     * in_production, finishing, shipped, delivered, cancelled), nomor_resi (opsional).
     *
     * Alur: cari pesanan -> validasi status -> set status order & item -> simpan nomor resi bila ada.
     *
     * @param  Request $request
     * @param  string  $id  ID pesanan
     * @return \Illuminate\Http\JsonResponse  pesanan + item terbaru, atau 404
     */
    public function updateStatus(Request $request, $id, StockService $stock)
    {
        $order = Order::find($id);

        if (!$order) {
            return $this->errorResponse('Pesanan tidak ditemukan', 404);
        }

        $this->validate($request, [
            'status' => 'required|in:pending_payment,payment_verified,file_verification,file_rejected,in_production,finishing,shipped,delivered,cancelled',
        ]);

        $berubah = $order->status !== $request->input('status');
        $order->status = $request->input('status');

        // Update items status too (status item mengikuti status pesanan)
        $order->items()->update(['status' => $request->input('status')]);

        if ($request->has('nomor_resi')) {
            $order->nomor_resi = $request->input('nomor_resi');
        }

        // Simpan status + selaraskan stok produk retail dalam satu transaksi (stok berkurang saat produksi, kembali bila batal)
        DB::transaction(function () use ($order, $stock, $request, $berubah) {
            $order->save();
            if ($berubah) $order->catatRiwayat($request->auth, $request->input('catatan_status'));
            $stock->syncOrder($order, $request->auth);
        });

        return $this->successResponse($order->load('items'), 'Status pesanan berhasil diupdate');
    }

    /**
     * Mengubah status pembayaran (admin).
     *
     * Endpoint: PUT /api/v1/admin/orders/{id}/payment-status (middleware: auth + admin)
     * Body: status_bayar (pending, paid, expired, refunded).
     *
     * Alur: cari pesanan -> validasi -> set status_bayar. Jika "paid", catat waktu bayar dan
     * otomatis ubah status pesanan menjadi payment_verified.
     *
     * @param  Request $request
     * @param  string  $id  ID pesanan
     * @return \Illuminate\Http\JsonResponse  pesanan terbaru, atau 404
     */
    public function updatePaymentStatus(Request $request, $id, StockService $stock)
    {
        $order = Order::find($id);

        if (!$order) {
            return $this->errorResponse('Pesanan tidak ditemukan', 404);
        }

        $this->validate($request, [
            'status_bayar' => 'required|in:pending,paid,expired,refunded',
        ]);

        $order->status_bayar = $request->input('status_bayar');
        $statusLama = $order->status;

        if ($request->input('status_bayar') === 'paid') {
            $order->dibayar_pada = Carbon::now();
            $order->status = 'payment_verified';
        }

        // Pembayaran 'paid' mengembalikan status ke payment_verified: stok yang sudah dikurangi ikut dikembalikan
        DB::transaction(function () use ($order, $stock, $request, $statusLama) {
            $order->save();
            if ($order->status !== $statusLama) $order->catatRiwayat($request->auth, 'Pembayaran terverifikasi');
            $stock->syncOrder($order, $request->auth);
        });

        return $this->successResponse($order, 'Status pembayaran berhasil diupdate');
    }

    /**
     * Riwayat pesanan milik user yang sedang login.
     *
     * Endpoint: GET /api/v1/my-orders (middleware: auth)
     *
     * Alur: ambil pesanan dengan pengguna_id = id user login (dari token JWT), terbaru lebih dulu.
     *
     * @param  Request $request
     * @return \Illuminate\Http\JsonResponse  daftar pesanan beserta item & produk
     */
    public function userOrders(Request $request)
    {
        $orders = Order::with(['items.product'])
            ->where('pengguna_id', $request->auth->id)
            ->orderBy('created_at', 'desc')
            ->get();

        return $this->successResponse($orders);
    }

    /**
     * Data grafik dashboard: omzet harian dan jumlah pesanan per status.
     *
     * Endpoint: GET /api/v1/admin/dashboard/charts?days=30 (middleware: auth + admin)
     *
     * Alur: batasi days 1..365 -> ambil pesanan sejak (hari ini - days + 1) ->
     * omzet = total pesanan berstatus_bayar 'paid' dikelompokkan per tanggal (hari tanpa data diisi 0) ->
     * by_status = jumlah semua pesanan dalam rentang per status.
     *
     * @param  Request $request  query: days (default 30)
     * @return \Illuminate\Http\JsonResponse  { days, revenue: [{date,total,orders}], by_status: [{status,count}] }
     */
    public function charts(Request $request)
    {
        $days = max(1, min(365, (int) $request->input('days', 30)));
        $start = Carbon::now()->startOfDay()->subDays($days - 1);

        // Omzet (pesanan lunas) per tanggal
        $paid = Order::where('status_bayar', 'paid')
            ->where('created_at', '>=', $start)
            ->selectRaw('DATE(created_at) as d, SUM(total) as total, COUNT(*) as n')
            ->groupBy('d')
            ->get()
            ->keyBy('d');

        // Isi hari yang kosong dengan 0 agar sumbu-X lengkap
        $revenue = [];
        for ($i = 0; $i < $days; $i++) {
            $date = $start->copy()->addDays($i)->toDateString();
            $row = $paid->get($date);
            $revenue[] = [
                'date' => $date,
                'total' => $row ? (float) $row->total : 0,
                'orders' => $row ? (int) $row->n : 0,
            ];
        }

        $byStatus = Order::where('created_at', '>=', $start)
            ->selectRaw('status, COUNT(*) as count')
            ->groupBy('status')
            ->orderByDesc('count')
            ->get()
            ->map(fn ($r) => ['status' => $r->status, 'count' => (int) $r->count]);

        return $this->successResponse(['days' => $days, 'revenue' => $revenue, 'by_status' => $byStatus]);
    }

    /**
     * Statistik pesanan & pendapatan untuk dashboard admin.
     *
     * Endpoint: GET /api/v1/admin/dashboard/stats (middleware: auth + admin)
     *
     * Alur: hitung jumlah pesanan (total, hari ini, bulan ini, per status) dan
     * pendapatan (hanya pesanan status_bayar "paid") menggunakan count() dan sum().
     *
     * @return \Illuminate\Http\JsonResponse  array statistik
     */
    public function statistics()
    {
        $today = Carbon::now()->startOfDay();
        $thisMonth = Carbon::now()->startOfMonth();

        $stats = [
            'total_orders' => Order::count(),
            'orders_today' => Order::whereDate('created_at', $today)->count(),
            'orders_this_month' => Order::where('created_at', '>=', $thisMonth)->count(),
            'pending_orders' => Order::where('status', 'pending_payment')->count(),
            'processing_orders' => Order::whereIn('status', ['payment_verified', 'file_verification', 'in_production', 'finishing'])->count(),
            'completed_orders' => Order::where('status', 'delivered')->count(),
            'total_revenue' => Order::where('status_bayar', 'paid')->sum('total'),
            'revenue_today' => Order::where('status_bayar', 'paid')->whereDate('created_at', $today)->sum('total'),
            'revenue_this_month' => Order::where('status_bayar', 'paid')->where('created_at', '>=', $thisMonth)->sum('total'),
        ];

        return $this->successResponse($stats);
    }

    /**
     * Daftar pesanan terbaru untuk dashboard admin (versi ringkas).
     *
     * Endpoint: GET /api/v1/admin/dashboard/recent-orders (middleware: auth + admin)
     * Query opsional: limit (default 10).
     *
     * Alur: ambil pesanan terbaru -> ubah (map) tiap pesanan menjadi array ringkas
     * (pelanggan, produk item pertama, jumlah item, total, status).
     *
     * @param  Request $request
     * @return \Illuminate\Http\JsonResponse  daftar ringkasan pesanan
     */
    public function recentOrders(Request $request)
    {
        $limit = $request->input('limit', 10);

        $orders = Order::with(['user', 'items.product'])
            ->orderBy('created_at', 'desc')
            ->limit($limit)
            ->get()
            ->map(function ($order) {
                $firstItem = $order->items->first();
                return [
                    'id' => $order->id,
                    'nomor_pesanan' => $order->nomor_pesanan,
                    'customer' => $order->user ? $order->user->nama : 'Guest',
                    'customer_email' => $order->user ? $order->user->email : null,
                    'product' => $firstItem ? $firstItem->product->nama : 'N/A',
                    'items_count' => $order->items->count(),
                    'quantity' => $order->items->sum('jumlah'),
                    'total_amount' => $order->total,
                    'status' => $order->status,
                    'payment_status' => $order->status_bayar,
                    'created_at' => $order->created_at,
                ];
            });

        return $this->successResponse($orders);
    }
}
