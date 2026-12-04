<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Laravel\Lumen\Testing\DatabaseMigrations;
use Tests\TestCase;

/** Dasar tes stok/opname: helper membuat user, produk, pesanan, dan memanggil API. */
abstract class StockTestCase extends TestCase
{
    use DatabaseMigrations;

    protected const PASSWORD = 'rahasia123';
    private string $hash = '';
    private int $seq = 0;
    protected ?Category $category = null;

    protected function setUp(): void
    {
        parent::setUp();
        Hash::driver('bcrypt')->setRounds(4);
        $this->hash = Hash::make(self::PASSWORD);
    }

    protected function makeUser(string $peran = 'admin', ?string $email = null): User
    {
        $u = new User();
        $u->nama = ucfirst($peran) . ' ' . (++$this->seq);
        $u->email = $email ?? "{$peran}{$this->seq}@test.id";
        $u->password = $this->hash;
        $u->peran = $peran;
        $u->aktif = true;
        $u->save();

        return $u;
    }

    protected function tokenOf(User $user): string
    {
        $this->json('POST', '/api/v1/auth/admin/login', ['email' => $user->email, 'password' => self::PASSWORD]);

        return json_decode($this->response->getContent(), true)['data']['token'];
    }

    /** @return array{0:int,1:array} */
    protected function api(string $method, string $uri, array $data = [], ?string $token = null): array
    {
        $this->json($method, '/api/v1' . $uri, $data, $token ? ['Authorization' => 'Bearer ' . $token] : []);

        return [$this->response->getStatusCode(), json_decode($this->response->getContent(), true) ?? []];
    }

    protected function makeProduct(string $nama = 'Produk', bool $retail = true, int $stok = 0, int $minimum = 0): Product
    {
        $this->category ??= Category::create(['nama' => 'Kat', 'slug' => 'kat', 'aktif' => true, 'urutan' => 1]);
        $p = new Product();
        $p->fill(['kategori_id' => $this->category->id, 'nama' => $nama, 'slug' => strtolower(str_replace(' ', '-', $nama)) . '-' . (++$this->seq),
            'harga_dasar' => 1000, 'produk_retail' => $retail, 'aktif' => true]);
        $p->stok = $stok;          // stok bukan fillable: hanya bisa di-set langsung (seperti StockService)
        $p->stok_minimum = $minimum;
        $p->save();

        return $p;
    }

    /** @param array<array{0:Product,1:int}> $lines [[produk, jumlah], ...] */
    protected function makeOrder(array $lines, string $status = 'payment_verified'): Order
    {
        $customer = $this->makeUser('customer');
        $o = new Order();
        $o->nomor_pesanan = 'PM' . (++$this->seq) . 'TEST';
        $o->pengguna_id = $customer->id;
        $o->status = $status;
        $o->save();
        foreach ($lines as [$product, $qty]) {
            OrderItem::create(['pesanan_id' => $o->id, 'produk_id' => $product->id, 'jumlah' => $qty, 'harga_satuan' => 1000, 'harga_total' => 1000 * $qty]);
        }

        return $o;
    }

    protected function stokOf(Product $p): int
    {
        return (int) Product::find($p->id)->makeVisible('stok')->stok;
    }

    protected function setStatus(Order $o, string $status, string $token): array
    {
        return $this->api('PUT', "/admin/orders/{$o->id}/status", ['status' => $status], $token);
    }
}
