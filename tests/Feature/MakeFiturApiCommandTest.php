<?php

use App\Support\FeatureApiGenerator;

test('it offers a concise manual mode and prints the generated endpoint summary', function () {
    $definition = null;
    $generator = Mockery::mock(FeatureApiGenerator::class);
    $generator->shouldReceive('generate')
        ->once()
        ->andReturnUsing(function (array $input) use (&$definition): array {
            $definition = $input;

            return [
                'created' => ['app/Http/Controllers/Api/LaporanC.php'],
                'updated' => ['routes/api.php'],
                'endpoints' => [[
                    'method' => 'GET',
                    'uri' => '/api/reports/{report_id}/periods/{period_id}',
                    'controller' => 'LaporanC@downloadReport',
                    'middleware' => 'auth:sanctum',
                ]],
            ];
        });
    app()->instance(FeatureApiGenerator::class, $generator);

    $this->artisan('make:fitur-api')
        ->expectsQuestion('Nama fitur dalam PascalCase', 'Laporan')
        ->expectsConfirmation('Apakah fitur ini digunakan untuk login?', 'no')
        ->expectsChoice('Pilih mode fitur Non-Login', 'manual', [
            'crud' => 'CRUD (model, migration, dan endpoint standar)',
            'manual' => 'Non-CRUD / Manual Method',
        ])
        ->expectsQuestion('Nama method Controller', 'DownloadReport')
        ->expectsChoice('Pilih HTTP method', 'GET', [
            'GET' => 'GET',
            'POST' => 'POST',
            'PUT' => 'PUT',
            'PATCH' => 'PATCH',
            'DELETE' => 'DELETE',
        ])
        ->expectsQuestion('URI endpoint tanpa awalan /api', 'reports/{Report ID}/periods/{Period ID}')
        ->expectsChoice('Pilih jenis controller', 'new', [
            'new' => 'Buat controller baru',
            'existing' => 'Sisipkan method ke controller API yang sudah ada',
        ])
        ->expectsChoice('Pilih perilaku GET', 'list', [
            'detail' => 'Ambil 1 data (detail)',
            'list' => 'Ambil banyak data (list)',
        ])
        ->expectsConfirmation('Perlu validasi input atau parameter?', 'no')
        ->expectsChoice('Pilih Model untuk data GET', 'App\\Models\\PegawaiM', [
            'App\\Models\\PegawaiM' => 'App\\Models\\PegawaiM',
            'App\\Models\\User' => 'App\\Models\\User',
        ])
        ->expectsChoice('Pilih atribut Model untuk response data', ['nama_pegawai'], [
            'idpegawai' => 'idpegawai',
            'nama_pegawai' => 'nama_pegawai',
        ])
        ->expectsOutputToContain('app/Http/Controllers/Api/LaporanC.php')
        ->expectsOutputToContain('routes/api.php')
        ->expectsOutputToContain('GET /api/reports/{report_id}/periods/{period_id} -> LaporanC@downloadReport [auth:sanctum]')
        ->assertExitCode(0);

    expect($definition)
        ->toMatchArray([
            'name' => 'Laporan',
            'is_login' => false,
            'mode' => 'manual',
            'manual_method' => 'downloadReport',
            'http_method' => 'GET',
            'uri' => 'reports/{Report ID}/periods/{Period ID}',
            'manual_behavior' => [
                'operation' => 'list',
                'model_class' => 'App\\Models\\PegawaiM',
                'primary_key' => 'idpegawai',
                'available_columns' => ['nama_pegawai', 'idpegawai'],
                'columns' => ['nama_pegawai'],
                'validate' => false,
            ],
            'controller_choice' => 'new',
            'existing_controller' => null,
        ])
        ->not->toHaveKey('fields');
});

test('it selects model fields and prepares validation rules for a manual POST create', function () {
    $definition = null;
    $generator = Mockery::mock(FeatureApiGenerator::class);
    $generator->shouldReceive('generate')
        ->once()
        ->andReturnUsing(function (array $input) use (&$definition): array {
            $definition = $input;

            return ['created' => [], 'updated' => [], 'endpoints' => []];
        });
    app()->instance(FeatureApiGenerator::class, $generator);

    $controllerChoices = [
        'new' => 'Buat controller baru',
        'existing' => 'Sisipkan method ke controller API yang sudah ada',
    ];
    $modelChoices = [
        'App\\Models\\PegawaiM' => 'App\\Models\\PegawaiM',
        'App\\Models\\User' => 'App\\Models\\User',
    ];

    $this->artisan('make:fitur-api')
        ->expectsQuestion('Nama fitur dalam PascalCase', 'PegawaiApi')
        ->expectsConfirmation('Apakah fitur ini digunakan untuk login?', 'no')
        ->expectsChoice('Pilih mode fitur Non-Login', 'manual', [
            'crud' => 'CRUD (model, migration, dan endpoint standar)',
            'manual' => 'Non-CRUD / Manual Method',
        ])
        ->expectsQuestion('Nama method Controller', 'SimpanPegawai')
        ->expectsChoice('Pilih HTTP method', 'POST', [
            'GET' => 'GET',
            'POST' => 'POST',
            'PUT' => 'PUT',
            'PATCH' => 'PATCH',
            'DELETE' => 'DELETE',
        ])
        ->expectsQuestion('URI endpoint tanpa awalan /api', 'pegawai')
        ->expectsChoice('Pilih jenis controller', 'new', $controllerChoices)
        ->expectsChoice('Pilih perilaku POST', 'create', [
            'create' => 'Create data baru',
            'action' => 'Proses / aksi khusus',
        ])
        ->expectsChoice('Pilih Model untuk create data', 'App\\Models\\PegawaiM', $modelChoices)
        ->expectsChoice('Pilih field yang akan divalidasi dan disimpan', ['nama_pegawai'], [
            'nama_pegawai' => 'nama_pegawai',
        ])
        ->assertExitCode(0);

    expect($definition['manual_method'])->toBe('simpanPegawai')
        ->and($definition['manual_behavior']['operation'])->toBe('create')
        ->and($definition['manual_behavior']['model_class'])->toBe('App\\Models\\PegawaiM')
        ->and($definition['manual_behavior']['columns'])->toBe(['nama_pegawai'])
        ->and($definition['manual_behavior']['validation_rules']['nama_pegawai'])->toContain('required');
});

test('it asks for the primary key before columns and passes it to the generator', function () {
    $definition = null;
    $generator = Mockery::mock(FeatureApiGenerator::class);
    $generator->shouldReceive('generate')
        ->once()
        ->andReturnUsing(function (array $input) use (&$definition): array {
            $definition = $input;

            return ['created' => [], 'updated' => [], 'endpoints' => []];
        });
    app()->instance(FeatureApiGenerator::class, $generator);

    $this->artisan('make:fitur-api')
        ->expectsQuestion('Nama fitur dalam PascalCase', 'Pelanggan')
        ->expectsConfirmation('Apakah fitur ini digunakan untuk login?', 'no')
        ->expectsChoice('Pilih mode fitur Non-Login', 'crud', [
            'crud' => 'CRUD (model, migration, dan endpoint standar)',
            'manual' => 'Non-CRUD / Manual Method',
        ])
        ->expectsQuestion('Nama kolom primary key', 'iduser')
        ->expectsQuestion('Nama kolom database', 'nama')
        ->expectsChoice('Pilih tipe data untuk nama', 'integer', [
            'string' => 'String (maksimal 255 karakter)',
            'text' => 'Text',
            'integer' => 'Integer',
            'bigInteger' => 'Big integer',
            'boolean' => 'Boolean',
            'date' => 'Date',
            'dateTime' => 'Date time',
            'decimal' => 'Decimal (10, 2)',
            'enum' => 'Enum (pilihan dipisahkan koma)',
        ])
        ->expectsConfirmation('Tambahkan kolom lainnya?', 'no')
        ->expectsChoice('Pilih kolom yang wajib diisi dan divalidasi', [], ['nama' => 'nama'])
        ->expectsChoice('Pilih jenis controller', 'new', [
            'new' => 'Buat controller baru',
            'existing' => 'Sisipkan method ke controller API yang sudah ada',
        ])
        ->assertExitCode(0);

    expect($definition)->toMatchArray([
        'name' => 'Pelanggan',
        'primary_key' => 'iduser',
        'fields' => [['name' => 'nama', 'type' => 'integer', 'enum_values' => []]],
    ]);
});

test('it can delete a feature while keeping its model', function () {
    $generator = Mockery::mock(FeatureApiGenerator::class);
    $generator->shouldReceive('availableFeatures')->once()->andReturn([
        'Pegawai' => ['model_only' => false, 'has_model' => true, 'has_routes' => true, 'table_name' => 'pegawai'],
    ]);
    $generator->shouldReceive('deleteFeature')->once()->with('Pegawai', false, true)->andReturn([
        'deleted' => ['app/Http/Requests/PegawaiRequest.php'],
        'updated' => ['routes/api.php'],
        'dropped_tables' => ['pegawai'],
        'remaining_model' => true,
        'model_only' => false,
    ]);
    app()->instance(FeatureApiGenerator::class, $generator);

    $this->artisan('make:fitur-api --delete')
        ->expectsChoice('Pilih fitur yang akan dihapus', 'Pegawai', [
            'Pegawai' => 'Pegawai (route tersedia)',
        ])
        ->expectsConfirmation('Hapus juga Model PegawaiM?', 'no')
        ->expectsConfirmation('Hapus tabel database pegawai beserta seluruh datanya?', 'yes')
        ->expectsOutputToContain('Tabel dihapus: pegawai')
        ->expectsOutputToContain('Model dipertahankan. Jalankan kembali --delete')
        ->assertExitCode(0);
});

test('it automatically removes a model left after the feature was already deleted', function () {
    $generator = Mockery::mock(FeatureApiGenerator::class);
    $generator->shouldReceive('availableFeatures')->once()->andReturn([
        'Orphan' => ['model_only' => true, 'has_model' => true, 'has_routes' => false, 'table_name' => null],
    ]);
    $generator->shouldReceive('deleteFeature')->once()->with('Orphan', true, false)->andReturn([
        'deleted' => ['app/Models/OrphanM.php'],
        'updated' => [],
        'dropped_tables' => [],
        'remaining_model' => false,
        'model_only' => true,
    ]);
    app()->instance(FeatureApiGenerator::class, $generator);

    $this->artisan('make:fitur-api --delete')
        ->expectsChoice('Pilih fitur yang akan dihapus', 'Orphan', [
            'Orphan' => 'Orphan (model saja; akan dihapus)',
        ])
        ->expectsOutputToContain('model yang tersisa akan dihapus saja')
        ->expectsOutputToContain('app/Models/OrphanM.php')
        ->assertExitCode(0);
});
