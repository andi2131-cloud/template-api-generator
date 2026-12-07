<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

test('it renames generated feature tables to singular names', function () {
    expect(Schema::hasTable('pegawai'))->toBeTrue()
        ->and(Schema::hasTable('siswa'))->toBeTrue()
        ->and(Schema::hasTable('pegawais'))->toBeFalse()
        ->and(Schema::hasTable('siswas'))->toBeFalse();
});
