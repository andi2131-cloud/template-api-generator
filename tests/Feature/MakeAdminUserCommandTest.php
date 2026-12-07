<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

test('it creates an admin user without changing the existing API routes', function () {
    $routesBefore = File::get(base_path('routes/api.php'));

    $this->artisan('make:admin-user')
        ->expectsConfirmation('Buat akun uji admin (nama: admin, password: admin, email acak)?', 'yes')
        ->expectsOutputToContain('Akun uji berhasil dibuat')
        ->assertExitCode(0);

    $user = User::query()->sole();

    expect($user->name)->toBe('admin')
        ->and($user->email)->toMatch('/^admin\+[a-f0-9-]+@example\.test$/')
        ->and(Hash::check('admin', $user->password))->toBeTrue()
        ->and($user->email)->not->toBe('admin@example.test')
        ->and(File::get(base_path('routes/api.php')))->toBe($routesBefore);
});

test('it does not create an admin user when the prompt is declined', function () {
    $this->artisan('make:admin-user')
        ->expectsConfirmation('Buat akun uji admin (nama: admin, password: admin, email acak)?', 'no')
        ->doesntExpectOutputToContain('Akun uji berhasil dibuat')
        ->assertExitCode(0);

    expect(User::query()->count())->toBe(0);
});

test('it prevents creating an admin user in production', function () {
    app()->instance('env', 'production');

    $this->artisan('make:admin-user')
        ->expectsOutputToContain('tidak diizinkan di environment production')
        ->assertExitCode(1);

    expect(User::query()->count())->toBe(0);
});
