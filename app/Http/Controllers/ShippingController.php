<?php

namespace App\Http\Controllers;

use App\Services\ShippingCalculator;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

/**
 * Controller untuk informasi dan perhitungan ongkos kirim (semua endpoint publik).
 * Data tarif tidak disimpan di sini, tetapi diambil dari App\Services\ShippingCalculator
 * agar satu sumber yang sama dipakai juga oleh OrderController.
 */
class ShippingController extends Controller
{
    /**
     * Menampilkan semua metode pengiriman yang tersedia (ekspedisi + layanan).
     *
     * Endpoint: GET /shipping/methods
     * Request: tidak ada parameter.
     *
     * Alur:
     * 1. Ambil daftar ekspedisi dari ShippingCalculator::providers().
     * 2. Untuk tiap ekspedisi, loop semua layanannya (mis. REG, OKE, YES).
     * 3. Susun satu entri per layanan dengan id gabungan "kodeProvider_kodeLayanan" (mis. jne_reg).
     *
     * Return: JSON sukses berisi array metode (id, provider, service, estimasi hari).
     */
    public function getMethods(): JsonResponse
    {
        $methods = [];

        foreach (ShippingCalculator::providers() as $code => $provider) {
            foreach ($provider['services'] as $serviceCode => $service) {
                $methods[] = [
                    'id' => $code . '_' . $serviceCode,
                    'provider' => $provider['name'],
                    'provider_code' => $code,
                    'service' => $service['name'],
                    'service_code' => $serviceCode,
                    'estimated_days' => $service['estimated_days'],
                ];
            }
        }

        return $this->success($methods);
    }

    /**
     * Menghitung ongkos kirim untuk semua layanan (atau satu ekspedisi saja).
     *
     * Endpoint: POST /shipping/calculate
     * Request body: destination_city (wajib), destination_province (wajib),
     *   weight (wajib, dalam GRAM, minimal 1), origin_city (opsional), provider (opsional,
     *   kode ekspedisi untuk memfilter, mis. "jne").
     *
     * Alur:
     * 1. Validasi input.
     * 2. Ubah berat gram -> kilogram dengan pembulatan ke atas (1.200 g = 2 kg).
     * 3. Panggil ShippingCalculator::calculateAll() (hitung tiap layanan sesuai zona provinsi tujuan).
     * 4. Kirim hasil + ringkasan berat dan tujuan (termasuk zona).
     *
     * Return: JSON berisi shipping_options (urut termurah), weight_grams, weight_kg, destination.
     */
    public function calculate(Request $request): JsonResponse
    {
        $this->validate($request, [
            'origin_city' => 'nullable|string',
            'destination_city' => 'required|string',
            'destination_province' => 'required|string',
            'weight' => 'required|numeric|min:1', // in grams
            'provider' => 'nullable|string',
        ]);

        $weight = $request->input('weight');
        // Ekspedisi menagih per kg penuh, jadi dibulatkan ke atas
        $weightKg = ceil($weight / 1000); // Round up to nearest kg
        $destination = $request->input('destination_province');
        $specificProvider = $request->input('provider');

        $results = ShippingCalculator::calculateAll($weightKg, $destination, $specificProvider);

        return $this->success([
            'shipping_options' => $results,
            'weight_grams' => $weight,
            'weight_kg' => $weightKg,
            'destination' => [
                'city' => $request->input('destination_city'),
                'province' => $request->input('destination_province'),
                'zone' => ShippingCalculator::determineZone($destination),
            ],
        ]);
    }

    /**
     * Menampilkan daftar 34 provinsi di Indonesia (untuk dropdown form alamat/ongkir).
     *
     * Endpoint: GET /shipping/provinces
     * Request: tidak ada parameter.
     *
     * Alur: daftar provinsi ditulis tetap (hardcode) di method ini lalu dikembalikan.
     *
     * Return: JSON sukses berisi array nama provinsi.
     */
    public function getProvinces(): JsonResponse
    {
        $provinces = [
            'Aceh',
            'Sumatera Utara',
            'Sumatera Barat',
            'Riau',
            'Jambi',
            'Sumatera Selatan',
            'Bengkulu',
            'Lampung',
            'Kepulauan Bangka Belitung',
            'Kepulauan Riau',
            'DKI Jakarta',
            'Jawa Barat',
            'Jawa Tengah',
            'DI Yogyakarta',
            'Jawa Timur',
            'Banten',
            'Bali',
            'Nusa Tenggara Barat',
            'Nusa Tenggara Timur',
            'Kalimantan Barat',
            'Kalimantan Tengah',
            'Kalimantan Selatan',
            'Kalimantan Timur',
            'Kalimantan Utara',
            'Sulawesi Utara',
            'Sulawesi Tengah',
            'Sulawesi Selatan',
            'Sulawesi Tenggara',
            'Gorontalo',
            'Sulawesi Barat',
            'Maluku',
            'Maluku Utara',
            'Papua Barat',
            'Papua',
        ];

        return $this->success($provinces);
    }
}
