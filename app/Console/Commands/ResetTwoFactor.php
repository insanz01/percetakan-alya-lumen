<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\TwoFactorService;
use Illuminate\Console\Command;

/** Pemulihan terakhir: php artisan admin:2fa-reset email@admin.id (mis. satu-satunya super admin kehilangan ponsel). */
class ResetTwoFactor extends Command
{
    protected $signature = 'admin:2fa-reset {email : Email akun admin}';
    protected $description = 'Menonaktifkan verifikasi dua langkah sebuah akun admin';

    public function handle(TwoFactorService $twoFactor): int
    {
        $user = User::where('email', $this->argument('email'))->first();
        if (!$user) {
            $this->error('Akun tidak ditemukan.');

            return 1;
        }

        $twoFactor->reset($user);
        $this->info("Verifikasi dua langkah untuk {$user->email} dinonaktifkan.");

        return 0;
    }
}
