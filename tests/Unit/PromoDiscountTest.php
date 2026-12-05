<?php

namespace Tests\Unit;

use App\Models\Promo;
use PHPUnit\Framework\TestCase;

/** Perhitungan diskon promo: syarat minimal, plafon, dan batas nilai belanja. */
class PromoDiscountTest extends TestCase
{
    private function promo(string $tipe, float $diskon, float $min = 0, ?float $maks = null): Promo
    {
        return new Promo(['tipe' => $tipe, 'diskon' => $diskon, 'min_beli' => $min, 'maks_diskon' => $maks]);
    }

    public function test_persen_dengan_plafon(): void
    {
        $this->assertEquals(50000, $this->promo('percentage', 10, 100000, 50000)->calculateDiscount(650000));
    }

    public function test_di_bawah_minimal_belanja_tidak_ada_diskon(): void
    {
        $this->assertEquals(0, $this->promo('percentage', 15, 1000000, 200000)->calculateDiscount(650000));
    }

    public function test_nominal_lebih_besar_dari_belanja_dibatasi_agar_total_tidak_negatif(): void
    {
        $this->assertEquals(85000, $this->promo('fixed', 5000000)->calculateDiscount(85000));
    }
}
