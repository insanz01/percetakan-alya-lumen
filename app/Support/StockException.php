<?php

namespace App\Support;

use RuntimeException;

/** Pelanggaran aturan stok/opname yang aman ditampilkan ke pengguna; $status = kode HTTP. */
class StockException extends RuntimeException
{
    public int $status;
    /** Rincian per baris (mis. daftar produk yang stoknya akan minus). */
    public array $details;

    public function __construct(string $message, int $status = 422, array $details = [])
    {
        parent::__construct($message);
        $this->status = $status;
        $this->details = $details;
    }
}
