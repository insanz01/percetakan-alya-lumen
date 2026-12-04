<?php

namespace App\Support;

use RuntimeException;

/** Kesalahan alur verifikasi dua langkah yang aman ditampilkan ke pengguna; $status = kode HTTP. */
class TwoFactorException extends RuntimeException
{
    public int $status;
    /** Detik menunggu (hanya untuk 429). */
    public ?int $retryAfter;

    public function __construct(string $message, int $status = 422, ?int $retryAfter = null)
    {
        parent::__construct($message);
        $this->status = $status;
        $this->retryAfter = $retryAfter;
    }
}
