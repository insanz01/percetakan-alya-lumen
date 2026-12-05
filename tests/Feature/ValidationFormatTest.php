<?php

namespace Tests\Feature;

/** Format respons gagal validasi: {success:false, message, errors} dengan pesan Indonesia untuk registrasi. */
class ValidationFormatTest extends StockTestCase
{
    public function test_email_duplikat_menghasilkan_pesan_jelas_dan_format_standar(): void
    {
        $this->makeUser('customer', 'budi@email.com');

        [$status, $body] = $this->api('POST', '/auth/register', [
            'nama' => 'X', 'email' => 'budi@email.com', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ]);

        $this->assertSame(422, $status);
        $this->assertFalse($body['success']);
        $this->assertSame('Email sudah terdaftar', $body['message']);
        $this->assertSame(['Email sudah terdaftar'], $body['errors']['email']);
        $this->assertSame(1, \App\Models\User::where('email', 'budi@email.com')->count());
    }

    public function test_pesan_pertama_dipakai_untuk_kesalahan_lain(): void
    {
        [, $body] = $this->api('POST', '/auth/register', ['nama' => 'X', 'email' => 'a@b.id', 'password' => '123', 'password_confirmation' => '123']);

        $this->assertSame('Password minimal 6 karakter', $body['message']);
    }
}
