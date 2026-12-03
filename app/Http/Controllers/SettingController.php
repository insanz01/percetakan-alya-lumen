<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

/**
 * Controller untuk pengaturan toko/situs (tabel settings, pola key-value).
 * - Publik : publicSettings (hanya data aman untuk pengunjung).
 * - Admin  : melihat dan mengubah pengaturan (prefix /admin, middleware auth + admin).
 * Konversi tipe data (boolean/json/integer) ditangani model Setting.
 */
class SettingController extends Controller
{
    /**
     * Menampilkan pengaturan yang boleh dilihat publik.
     *
     * Endpoint: GET /settings/public
     * Request: tidak ada parameter.
     *
     * Alur:
     * 1. Ambil hanya kunci pada daftar putih $publicKeys (info toko: nama, kontak, alamat).
     * 2. Ubah ke array kunci => nilai (nilai dikonversi sesuai tipe oleh Setting::getValue).
     * 3. Gabungkan seluruh grup 'content' (isi situs: hero, FAQ, footer, dll).
     *
     * Return: JSON sukses berisi array kunci => nilai.
     */
    public function publicSettings(): JsonResponse
    {
        // Only return public-safe settings
        // (daftar putih: kunci lain, mis. pengaturan internal, tidak ikut keluar)
        $publicKeys = [
            'store_name',
            'store_tagline',
            'store_description',
            'store_email',
            'store_phone',
            'store_whatsapp',
            'store_address',
        ];

        $settings = Setting::whereIn('kunci', $publicKeys)->get();

        $result = [];
        foreach ($settings as $setting) {
            $result[$setting->kunci] = Setting::getValue($setting->kunci);
        }

        // Editable site content (hero, features, about, faq, contact, footer)
        // is public marketing content — expose the whole `content` group.
        $result = array_merge($result, Setting::getByGroup('content'));

        return $this->success($result);
    }

    /**
     * Menampilkan semua pengaturan, dikelompokkan per grup (Admin).
     *
     * Endpoint: GET /admin/settings
     * Request: tidak ada parameter.
     *
     * Alur: ambil semua setting -> groupBy kolom 'grup' -> untuk tiap setting simpan
     * nilai (sudah dikonversi tipe) dan tipenya.
     *
     * Return: JSON berbentuk { grup: { kunci: { nilai, tipe } } }.
     */
    public function index(): JsonResponse
    {
        $settings = Setting::all()->groupBy('grup');

        $result = [];
        foreach ($settings as $group => $groupSettings) {
            $result[$group] = [];
            foreach ($groupSettings as $setting) {
                $result[$group][$setting->kunci] = [
                    'nilai' => Setting::getValue($setting->kunci),
                    'tipe' => $setting->tipe,
                ];
            }
        }

        return $this->success($result);
    }

    /**
     * Menampilkan pengaturan berdasarkan grup (Admin).
     *
     * Endpoint: GET /admin/settings/group/{group}
     * Parameter: $group = nama grup (mis. 'content', 'general').
     *
     * Alur: panggil Setting::getByGroup().
     *
     * Return: JSON sukses berisi array kunci => nilai.
     */
    public function byGroup(string $group): JsonResponse
    {
        $settings = Setting::getByGroup($group);
        return $this->success($settings);
    }

    /**
     * Menampilkan satu pengaturan berdasarkan kunci (Admin).
     *
     * Endpoint: GET /admin/settings/{key}
     * Parameter: $key = kunci pengaturan (mis. 'store_name').
     *
     * Alur: cari berdasarkan kolom kunci (404 jika tidak ada) -> kirim kunci, nilai, tipe, grup.
     *
     * Return: JSON sukses berisi detail setting, atau error 404.
     */
    public function show(string $key): JsonResponse
    {
        $setting = Setting::where('kunci', $key)->first();

        if (!$setting) {
            return $this->error('Setting not found', 404);
        }

        return $this->success([
            'kunci' => $setting->kunci,
            'nilai' => Setting::getValue($key),
            'tipe' => $setting->tipe,
            'grup' => $setting->grup,
        ]);
    }

    /**
     * Mengubah banyak pengaturan sekaligus (Admin).
     *
     * Endpoint: PUT /admin/settings
     * Request body: settings = array berisi item { kunci, nilai }.
     *
     * Alur:
     * 1. Validasi: settings harus array, tiap item wajib punya kunci dan 'nilai'
     *    ('present' = field harus ada, boleh kosong/false).
     * 2. Untuk tiap item, cari setting berdasarkan kunci; kunci yang tidak ada dilewati
     *    (tidak membuat setting baru).
     * 3. Simpan lewat Setting::setValue dengan tipe & grup lama tetap dipertahankan.
     *
     * Return: JSON berisi daftar kunci yang diupdate dan jumlahnya.
     */
    public function update(Request $request): JsonResponse
    {
        $this->validate($request, [
            'settings' => 'required|array',
            'settings.*.kunci' => 'required|string',
            'settings.*.nilai' => 'present',
        ]);

        $updated = [];

        foreach ($request->input('settings') as $item) {
            $setting = Setting::where('kunci', $item['kunci'])->first();

            // Hanya setting yang sudah ada yang boleh diubah
            if ($setting) {
                Setting::setValue(
                    $item['kunci'],
                    $item['nilai'],
                    $setting->tipe,
                    $setting->grup
                );
                $updated[] = $item['kunci'];
            }
        }

        return $this->success([
            'updated' => $updated,
            'count' => count($updated),
        ], 'Settings updated successfully');
    }

    /**
     * Mengubah satu pengaturan (Admin).
     *
     * Endpoint: PUT /admin/settings/{key}
     * Parameter: $key = kunci pengaturan. Request body: nilai (wajib ada).
     *
     * Alur: validasi -> cari setting (404 jika tidak ada) -> simpan lewat Setting::setValue
     * dengan tipe & grup lama -> baca ulang nilainya.
     *
     * Return: JSON berisi kunci dan nilai terbaru.
     */
    public function updateSingle(Request $request, string $key): JsonResponse
    {
        $this->validate($request, [
            'nilai' => 'present',
        ]);

        $setting = Setting::where('kunci', $key)->first();

        if (!$setting) {
            return $this->error('Setting not found', 404);
        }

        Setting::setValue($key, $request->input('nilai'), $setting->tipe, $setting->grup);

        return $this->success([
            'kunci' => $key,
            'nilai' => Setting::getValue($key),
        ], 'Setting updated successfully');
    }
}
