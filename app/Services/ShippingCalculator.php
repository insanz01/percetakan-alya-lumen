<?php

namespace App\Services;

/**
 * Single source of truth for shipping providers/rates, shared by
 * ShippingController (quotes shown to the customer) and OrderController
 * (re-validates the quote server-side before accepting an order).
 *
 * Penjelasan: kelas ini menyimpan tarif ekspedisi dan menghitung ongkir.
 * Perhitungan juga diulang di server saat pesanan dibuat supaya pelanggan
 * tidak bisa memalsukan nilai ongkir dari sisi klien.
 *
 * RUMUS ONGKIR (per layanan):
 *   biaya_dasar = base_rate + per_kg x (berat_kg - 1)    // kg pertama = base_rate, kg berikutnya = per_kg
 *   biaya_zona  = biaya_dasar x pengali_zona             // makin jauh zona, makin mahal
 *   ongkir      = dibulatkan ke atas ke kelipatan Rp 500
 *
 * Contoh: JNE REG, 3 kg, tujuan Sumatera (pengali 1.8)
 *   (9000 + 9000 x (3-1)) x 1.8 = 27000 x 1.8 = 48600 -> dibulatkan 49000.
 */
class ShippingCalculator
{
    /**
     * Data tarif: [kode ekspedisi => nama + daftar layanan].
     * Tiap layanan: name (nama tampil), estimated_days (estimasi hari),
     * base_rate (tarif kg pertama, rupiah), per_kg (tambahan tiap kg berikutnya, rupiah).
     */
    protected static array $providers = [
        'jne' => [
            'name' => 'JNE',
            'services' => [
                'reg' => ['name' => 'JNE Regular', 'estimated_days' => '2-3', 'base_rate' => 9000, 'per_kg' => 9000],
                'oke' => ['name' => 'JNE OKE', 'estimated_days' => '3-5', 'base_rate' => 7000, 'per_kg' => 7000],
                'yes' => ['name' => 'JNE YES', 'estimated_days' => '1', 'base_rate' => 20000, 'per_kg' => 20000],
            ],
        ],
        'sicepat' => [
            'name' => 'SiCepat',
            'services' => [
                'reg' => ['name' => 'SiCepat Regular', 'estimated_days' => '2-3', 'base_rate' => 8500, 'per_kg' => 8500],
                'best' => ['name' => 'SiCepat BEST', 'estimated_days' => '1-2', 'base_rate' => 15000, 'per_kg' => 15000],
            ],
        ],
        'jnt' => [
            'name' => 'J&T Express',
            'services' => [
                'ez' => ['name' => 'J&T EZ', 'estimated_days' => '2-3', 'base_rate' => 9000, 'per_kg' => 9000],
            ],
        ],
        'anteraja' => [
            'name' => 'AnterAja',
            'services' => [
                'reg' => ['name' => 'AnterAja Regular', 'estimated_days' => '2-3', 'base_rate' => 8000, 'per_kg' => 8000],
                'sameday' => ['name' => 'AnterAja Same Day', 'estimated_days' => '0', 'base_rate' => 25000, 'per_kg' => 25000],
            ],
        ],
    ];

    /**
     * Pengali tarif per zona tujuan. Jakarta = 1.0 (tarif dasar),
     * makin jauh dari Jakarta pengalinya makin besar.
     */
    protected static array $zoneMultipliers = [
        'jakarta' => 1.0,
        'jabodetabek' => 1.1,
        'jawa' => 1.3,
        'sumatera' => 1.8,
        'kalimantan' => 2.0,
        'sulawesi' => 2.2,
        'bali_nusatenggara' => 2.0,
        'maluku_papua' => 2.5,
    ];

    /**
     * Mengambil seluruh data ekspedisi dan layanannya.
     * Dipakai ShippingController::getMethods untuk menampilkan pilihan pengiriman.
     *
     * @return array Data $providers.
     */
    public static function providers(): array
    {
        return self::$providers;
    }

    /**
     * Menentukan zona tarif dari nama provinsi/kota tujuan.
     *
     * Algoritma: nama diubah huruf kecil lalu dicocokkan dengan kata kunci
     * (str_contains) secara berurutan; yang cocok lebih dulu menang:
     * jakarta -> jabodetabek (bogor/depok/tangerang/bekasi) -> jawa -> sumatera
     * -> kalimantan -> sulawesi -> bali & nusa tenggara -> maluku & papua.
     * Jika tidak ada yang cocok, dianggap zona 'jawa' (default).
     *
     * Catatan: urutan penting. "Jakarta" dicek dulu supaya tidak masuk 'jawa';
     * kota Jabodetabek dicek sebelum 'jawa' agar mendapat tarif lebih murah.
     *
     * @param  string $province Nama provinsi (atau kota) tujuan.
     * @return string Kode zona, salah satu kunci di $zoneMultipliers.
     */
    public static function determineZone(string $province): string
    {
        // Huruf kecil agar pencocokan tidak peka huruf besar/kecil
        $province = strtolower($province);

        if (str_contains($province, 'jakarta')) {
            return 'jakarta';
        }

        $jabodetabek = ['bogor', 'depok', 'tangerang', 'bekasi'];
        foreach ($jabodetabek as $city) {
            if (str_contains($province, $city)) {
                return 'jabodetabek';
            }
        }

        $jawa = ['jawa', 'banten', 'yogyakarta'];
        foreach ($jawa as $keyword) {
            if (str_contains($province, $keyword)) {
                return 'jawa';
            }
        }

        if (
            str_contains($province, 'sumatera') || str_contains($province, 'sumatra') ||
            str_contains($province, 'riau') || str_contains($province, 'jambi') ||
            str_contains($province, 'lampung') || str_contains($province, 'aceh') ||
            str_contains($province, 'bangka') || str_contains($province, 'bengkulu')
        ) {
            return 'sumatera';
        }

        if (str_contains($province, 'kalimantan')) {
            return 'kalimantan';
        }

        if (str_contains($province, 'sulawesi') || str_contains($province, 'gorontalo')) {
            return 'sulawesi';
        }

        // ntb/ntt = singkatan Nusa Tenggara Barat/Timur
        if (
            str_contains($province, 'bali') || str_contains($province, 'nusa tenggara') ||
            str_contains($province, 'nusatenggara') || str_contains($province, 'ntb') ||
            str_contains($province, 'ntt')
        ) {
            return 'bali_nusatenggara';
        }

        if (str_contains($province, 'maluku') || str_contains($province, 'papua')) {
            return 'maluku_papua';
        }

        // Default bila tidak dikenali
        return 'jawa';
    }

    /**
     * Quote a single provider+service combo for a given weight/destination.
     * Returns null if the combo doesn't exist (invalid/tampered id).
     *
     * Penjelasan: menghitung ongkir SATU layanan.
     *
     * @param  string|null $providerCode Kode ekspedisi (mis. 'jne').
     * @param  string|null $serviceCode  Kode layanan (mis. 'reg').
     * @param  float       $weightKg     Berat dalam kg (sudah dibulatkan ke atas).
     * @param  string      $province     Provinsi tujuan (untuk menentukan zona).
     * @return array|null  Data penawaran (id, provider, service, estimasi, cost, zona),
     *                     atau null jika kode ekspedisi/layanan tidak ada.
     *
     * Langkah:
     * 1. Cari ekspedisi & layanan; jika tidak ada kembalikan null.
     * 2. Tentukan zona lalu ambil pengalinya (default 1.5 bila zona tak terdaftar).
     * 3. Hitung: (base_rate + per_kg x (berat - 1)) x pengali.
     *    max(0, ...) menjaga agar berat < 1 kg tidak membuat tambahan negatif.
     * 4. Bulatkan ke atas ke kelipatan 500, ubah ke integer.
     */
    public static function calculate(?string $providerCode, ?string $serviceCode, float $weightKg, string $province): ?array
    {
        // ?? null: bila kunci tidak ada, hasilnya null (tidak error)
        $provider = self::$providers[$providerCode] ?? null;
        $service = $provider['services'][$serviceCode] ?? null;

        if (!$provider || !$service) {
            return null;
        }

        $zone = self::determineZone($province);
        $multiplier = self::$zoneMultipliers[$zone] ?? 1.5;

        // Kg pertama = base_rate, kg selanjutnya = per_kg, lalu dikali pengali zona
        $cost = ($service['base_rate'] + ($service['per_kg'] * max(0, $weightKg - 1))) * $multiplier;
        // Pembulatan ke atas ke kelipatan 500 (mis. 48.600 -> 49.000)
        $cost = ceil($cost / 500) * 500;

        return [
            'id' => $providerCode . '_' . $serviceCode,
            'provider' => $provider['name'],
            'provider_code' => $providerCode,
            'service' => $service['name'],
            'service_code' => $serviceCode,
            'estimated_days' => $service['estimated_days'],
            'cost' => (int) $cost,
            'weight_kg' => $weightKg,
            'zone' => $zone,
        ];
    }

    /**
     * Quote every provider+service combo (optionally filtered to one provider)
     * for a given weight/destination, cheapest first.
     *
     * Penjelasan: menghitung ongkir SEMUA layanan lalu mengurutkan dari termurah.
     *
     * @param  float       $weightKg     Berat dalam kg.
     * @param  string      $province     Provinsi tujuan.
     * @param  string|null $onlyProvider Jika diisi, hanya ekspedisi ini yang dihitung.
     * @return array Daftar penawaran (hasil calculate()) terurut naik berdasarkan cost.
     */
    public static function calculateAll(float $weightKg, string $province, ?string $onlyProvider = null): array
    {
        $results = [];

        foreach (self::$providers as $providerCode => $provider) {
            // Lewati ekspedisi lain bila filter provider dipakai
            if ($onlyProvider && $providerCode !== $onlyProvider) {
                continue;
            }

            foreach ($provider['services'] as $serviceCode => $service) {
                $results[] = self::calculate($providerCode, $serviceCode, $weightKg, $province);
            }
        }

        // Urutkan dari ongkir termurah (<=> membandingkan dua angka)
        usort($results, fn ($a, $b) => $a['cost'] <=> $b['cost']);

        return $results;
    }
}
