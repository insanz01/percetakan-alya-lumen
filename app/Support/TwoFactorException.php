<?php

namespace App\Support;

use RuntimeException;

/** Kesalahan alur verifikasi dua langkah yang aman ditampilkan ke pengguna; $status = kode HTTP. */
class TwoFactorException extends RuntimeException
{
    public int $status;

    public function __construct(string $message, int $status = 422)
    {
        parent::__construct($message);
        $this->status = $status;
    }
}
