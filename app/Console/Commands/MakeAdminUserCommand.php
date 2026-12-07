<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Throwable;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\intro;
use function Laravel\Prompts\outro;

class MakeAdminUserCommand extends Command
{
    protected $signature = 'make:admin-user';

    protected $description = 'Buat akun admin uji menggunakan model User yang sudah ada.';

    public function handle(): int
    {
        intro('Membuat akun admin untuk uji login');

        if (app()->environment('production')) {
            error('Pembuatan akun admin uji tidak diizinkan di environment production.');

            return self::FAILURE;
        }

        if (! confirm('Buat akun uji admin (nama: admin, password: admin, email acak)?', default: false)) {
            outro('Pembuatan user dibatalkan.');

            return self::SUCCESS;
        }

        $email = 'admin+'.Str::uuid().'@example.test';

        try {
            User::query()->create([
                'name' => 'admin',
                'email' => $email,
                'password' => Hash::make('admin'),
            ]);
        } catch (Throwable) {
            error('Akun uji admin tidak dapat dibuat. Pastikan tabel users sudah tersedia dan migrasinya telah dijalankan.');

            return self::FAILURE;
        }

        info("Akun uji berhasil dibuat: email {$email}, password admin.");
        outro('Selesai. Route dan berkas fitur yang sudah ada tidak diubah.');

        return self::SUCCESS;
    }
}
