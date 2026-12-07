<?php

use App\Support\FeatureApiGenerator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->sandbox = storage_path('framework/testing/api-generator-'.Str::uuid());
    File::ensureDirectoryExists($this->sandbox.'/routes');
    File::copyDirectory(base_path('stubs/fitur-api'), $this->sandbox.'/stubs/fitur-api');
    File::put($this->sandbox.'/routes/api.php', "<?php\n\n");
    $this->generator = new FeatureApiGenerator($this->sandbox);
});

afterEach(function () {
    File::deleteDirectory($this->sandbox);
});

test('it generates protected resource routes and normalized route parameters', function () {
    $result = $this->generator->generate([
        'name' => 'OrderItem',
        'is_login' => false,
        'fields' => [
            ['name' => 'title', 'type' => 'string', 'enum_values' => []],
            ['name' => 'status', 'type' => 'enum', 'enum_values' => ['draft', 'published']],
        ],
        'hash_columns' => [],
        'required_columns' => ['title', 'status'],
        'controller_choice' => 'new',
    ]);

    $routes = File::get($this->sandbox.'/routes/api.php');
    $model = File::get($this->sandbox.'/app/Models/OrderItemM.php');
    $controller = File::get($this->sandbox.'/app/Http/Controllers/Api/OrderItemC.php');
    $responseTrait = File::get(base_path('app/Traits/ApiResponse.php'));
    $migrationPath = collect($result['created'])->first(fn (string $path): bool => str_ends_with($path, '_create_order_item_table.php'));
    expect($migrationPath)->not->toBeNull();
    $migration = File::get($this->sandbox.'/'.$migrationPath);

    expect($routes)
        ->toContain("middleware('auth:sanctum')")
        ->toContain("Route::get('order-item', [OrderItemC::class, 'index'])")
        ->toContain("Route::patch('order-item/{id}', [OrderItemC::class, 'update'])")
        ->not->toContain('apiResource(')
        ->and($model)
        ->toContain("protected \$table = 'order_item';")
        ->toContain("protected \$fillable = ['title', 'status'];")
        ->and($controller)
        ->toContain('use ApiResponse;')
        ->toContain('successResponse(')
        ->toContain('function show(OrderItemM $id)')
        ->and($responseTrait)
        ->toContain("'status' => true")
        ->toContain("'message' => \$message")
        ->toContain("'data' => \$data")
        ->and($migration)
        ->toContain("\$table->enum('status', array (")
        ->and($result['updated'])->toContain('routes/api.php');

    foreach ([...$result['created'], ...$result['updated']] as $path) {
        if (str_ends_with($path, '.php')) {
            token_get_all(File::get($this->sandbox.'/'.$path), TOKEN_PARSE);
        }
    }
});

test('it applies a custom primary key to migration model resource and CRUD route binding', function () {
    $result = $this->generator->generate([
        'name' => 'Pegawai',
        'is_login' => false,
        'primary_key' => 'iduser',
        'fields' => [['name' => 'nama', 'type' => 'string', 'enum_values' => []]],
        'hash_columns' => [],
        'required_columns' => ['nama'],
        'controller_choice' => 'new',
    ]);

    $model = File::get($this->sandbox.'/app/Models/PegawaiM.php');
    $resource = File::get($this->sandbox.'/app/Http/Resources/PegawaiResource.php');
    $controller = File::get($this->sandbox.'/app/Http/Controllers/Api/PegawaiC.php');
    $routes = File::get($this->sandbox.'/routes/api.php');
    $migrationPath = collect($result['created'])->first(fn (string $path): bool => str_ends_with($path, '_create_pegawai_table.php'));
    expect($migrationPath)->not->toBeNull();
    $migration = File::get($this->sandbox.'/'.$migrationPath);

    expect($migration)->toContain("Schema::create('pegawai'")
        ->toContain("\$table->id('iduser');")
        ->toContain("Schema::dropIfExists('pegawai');")
        ->and($model)->toContain("protected \$table = 'pegawai';")
        ->toContain("protected \$primaryKey = 'iduser';")
        ->and($resource)->toContain("'iduser' => \$this->iduser,")
        ->and($routes)->toContain("Route::patch('pegawai/{iduser}', [PegawaiC::class, 'update'])")
        ->and($controller)->toContain('function show(PegawaiM $iduser)')
        ->and($controller)->toContain('function update(\\Illuminate\\Http\\Request $request, PegawaiM $iduser)')
        ->and($result['endpoints'][2]['uri'])->toBe('/api/pegawai/{iduser}');
});

test('it removes only generator-added methods from an existing controller', function () {
    File::ensureDirectoryExists($this->sandbox.'/app/Http/Controllers/Api');
    $controllerPath = $this->sandbox.'/app/Http/Controllers/Api/SharedC.php';
    File::put($controllerPath, "<?php\n\nnamespace App\\Http\\Controllers\\Api;\n\nclass SharedC extends \\App\\Http\\Controllers\\Controller\n{\n    public function keepMe(): string\n    {\n        return 'keep';\n    }\n}\n");

    $this->generator->generate([
        'name' => 'NewFeature',
        'is_login' => false,
        'fields' => [['name' => 'name', 'type' => 'string', 'enum_values' => []]],
        'hash_columns' => [],
        'required_columns' => ['name'],
        'controller_choice' => 'existing',
        'existing_controller' => ['path' => 'app/Http/Controllers/Api/SharedC.php'],
    ]);

    $this->generator->deleteFeature('NewFeature', true);
    $controller = File::get($controllerPath);

    expect($controller)
        ->toContain('function keepMe()')
        ->not->toContain('apiNewFeature')
        ->not->toContain('make:fitur-api:method: NewFeature');
});

test('it deletes generated feature files and lets a repeated delete remove only the orphan model', function () {
    $this->generator->generate([
        'name' => 'Inventory',
        'is_login' => false,
        'fields' => [['name' => 'name', 'type' => 'string', 'enum_values' => []]],
        'hash_columns' => [],
        'required_columns' => ['name'],
        'controller_choice' => 'new',
    ]);

    $deleted = $this->generator->deleteFeature('Inventory');
    $modelPath = $this->sandbox.'/app/Models/InventoryM.php';

    expect($deleted['updated'])->toContain('routes/api.php')
        ->and($deleted['deleted'])->toContain('app/Http/Controllers/Api/InventoryC.php')
        ->toContain('app/Http/Requests/InventoryRequest.php')
        ->toContain('app/Http/Resources/InventoryResource.php')
        ->and(File::exists($modelPath))->toBeTrue()
        ->and(File::get($this->sandbox.'/routes/api.php'))->not->toContain('make:fitur-api: Inventory')
        ->and($this->generator->availableFeatures())->toMatchArray([
            'Inventory' => ['model_only' => true, 'has_model' => true, 'has_routes' => false, 'table_name' => 'inventory'],
        ]);

    $repeatedDelete = $this->generator->deleteFeature('Inventory');

    expect($repeatedDelete['deleted'])->toContain('app/Models/InventoryM.php')
        ->and(File::exists($modelPath))->toBeFalse()
        ->and($this->generator->availableFeatures()['Inventory'])->toMatchArray([
            'has_model' => false,
            'table_name' => 'inventory',
        ]);
});

test('it keeps the generated model when feature cleanup is requested without model cleanup', function () {
    $this->generator->generate([
        'name' => 'Catalog',
        'is_login' => false,
        'fields' => [['name' => 'name', 'type' => 'string', 'enum_values' => []]],
        'hash_columns' => [],
        'required_columns' => ['name'],
        'controller_choice' => 'new',
    ]);

    $this->generator->deleteFeature('Catalog');

    expect(File::exists($this->sandbox.'/app/Models/CatalogM.php'))->toBeTrue()
        ->and($this->generator->availableFeatures()['Catalog']['model_only'])->toBeTrue();
});

test('it drops a generated feature table only when database cleanup is requested', function () {
    $this->generator->generate([
        'name' => 'Archive',
        'is_login' => false,
        'fields' => [['name' => 'name', 'type' => 'string', 'enum_values' => []]],
        'hash_columns' => [],
        'required_columns' => ['name'],
        'controller_choice' => 'new',
    ]);
    Schema::create('archive', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });

    $report = $this->generator->deleteFeature('Archive', true, true);

    expect(Schema::hasTable('archive'))->toBeFalse()
        ->and($report['dropped_tables'])->toBe(['archive']);
});

test('it keeps a table selectable if the model is removed before database cleanup is approved', function () {
    $this->generator->generate([
        'name' => 'Archive',
        'is_login' => false,
        'fields' => [['name' => 'name', 'type' => 'string', 'enum_values' => []]],
        'hash_columns' => [],
        'required_columns' => ['name'],
        'controller_choice' => 'new',
    ]);
    Schema::create('archive', function (Blueprint $table): void {
        $table->id();
    });

    $this->generator->deleteFeature('Archive', true);

    expect(Schema::hasTable('archive'))->toBeTrue()
        ->and($this->generator->availableFeatures()['Archive'])->toMatchArray([
            'has_model' => false,
            'table_name' => 'archive',
        ]);

    $report = $this->generator->deleteFeature('Archive', false, true);

    expect(Schema::hasTable('archive'))->toBeFalse()
        ->and($report['dropped_tables'])->toBe(['archive'])
        ->and($this->generator->availableFeatures())->toBe([]);
});

test('it preserves the users table when deleting a feature that uses the default User model', function () {
    File::ensureDirectoryExists($this->sandbox.'/app/Models');
    File::copy(base_path('app/Models/User.php'), $this->sandbox.'/app/Models/User.php');
    $this->generator->generate([
        'name' => 'Auth',
        'is_login' => true,
        'login_model' => 'existing_user',
        'controller_choice' => 'new',
    ]);
    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });

    $report = $this->generator->deleteFeature('Auth', true, true);

    expect(Schema::hasTable('users'))->toBeTrue()
        ->and($report['dropped_tables'])->toBe([]);
});

test('it can clean an older generated feature that has no manifest', function () {
    File::ensureDirectoryExists($this->sandbox.'/app/Models');
    File::ensureDirectoryExists($this->sandbox.'/app/Http/Requests');
    File::ensureDirectoryExists($this->sandbox.'/app/Http/Resources');
    File::ensureDirectoryExists($this->sandbox.'/app/Http/Controllers/Api');
    File::ensureDirectoryExists($this->sandbox.'/database/migrations');
    File::put($this->sandbox.'/app/Models/WidgetM.php', '<?php');
    File::put($this->sandbox.'/app/Http/Requests/WidgetRequest.php', '<?php');
    File::put($this->sandbox.'/app/Http/Resources/WidgetResource.php', '<?php');
    File::put($this->sandbox.'/app/Http/Controllers/Api/WidgetC.php', "<?php\n\nnamespace App\\Http\\Controllers\\Api;\n\nclass WidgetC extends \\App\\Http\\Controllers\\Controller\n{\n    public function index(): void {}\n}\n");
    File::put($this->sandbox.'/database/migrations/2026_12_07_120000_create_widget_table.php', "<?php\n\nSchema::create('widget', function (Blueprint \$table): void {});\n");
    File::put($this->sandbox.'/routes/api.php', "<?php\n\nuse App\\Http\\Controllers\\Api\\WidgetC;\nuse Illuminate\\Support\\Facades\\Route;\n\n// make:fitur-api: Widget\nRoute::middleware('auth:sanctum')->group(function (): void {\n    Route::get('widget', [WidgetC::class, 'index']);\n});\n");

    expect($this->generator->availableFeatures())->toHaveKey('Widget');

    $report = $this->generator->deleteFeature('Widget', true);

    expect($report['deleted'])
        ->toContain('app/Models/WidgetM.php')
        ->toContain('app/Http/Controllers/Api/WidgetC.php')
        ->toContain('app/Http/Requests/WidgetRequest.php')
        ->toContain('app/Http/Resources/WidgetResource.php')
        ->toContain('database/migrations/2026_12_07_120000_create_widget_table.php')
        ->and(File::get($this->sandbox.'/routes/api.php'))
        ->not->toContain('make:fitur-api: Widget')
        ->not->toContain('WidgetC::class');
});

test('it removes a legacy method from a shared controller without deleting the other route method', function () {
    File::ensureDirectoryExists($this->sandbox.'/app/Http/Controllers/Api');
    File::put($this->sandbox.'/app/Http/Controllers/Api/SharedC.php', "<?php\n\nnamespace App\\Http\\Controllers\\Api;\n\nclass SharedC extends \\App\\Http\\Controllers\\Controller\n{\n    public function generatedAction(): void {}\n\n    public function keepAction(): void {}\n}\n");
    File::put($this->sandbox.'/routes/api.php', "<?php\n\nuse App\\Http\\Controllers\\Api\\SharedC;\nuse Illuminate\\Support\\Facades\\Route;\n\n// make:fitur-api: LegacyAction\nRoute::post('action', [SharedC::class, 'generatedAction']);\n\n// other route\nRoute::post('keep', [SharedC::class, 'keepAction']);\n");

    $report = $this->generator->deleteFeature('LegacyAction');
    $controller = File::get($this->sandbox.'/app/Http/Controllers/Api/SharedC.php');

    expect($report['updated'])->toContain('app/Http/Controllers/Api/SharedC.php')
        ->and($controller)
        ->not->toContain('function generatedAction()')
        ->toContain('function keepAction()')
        ->and(File::get($this->sandbox.'/routes/api.php'))
        ->not->toContain('make:fitur-api: LegacyAction')
        ->toContain("'keepAction'");
});

test('it generates a public login route and a Sanctum token model', function () {
    $this->generator->generate([
        'name' => 'Admin',
        'is_login' => true,
        'fields' => [
            ['name' => 'email', 'type' => 'string', 'enum_values' => []],
            ['name' => 'password', 'type' => 'string', 'enum_values' => []],
        ],
        'hash_columns' => [],
        'required_columns' => ['email', 'password'],
        'controller_choice' => 'new',
    ]);

    $routes = File::get($this->sandbox.'/routes/api.php');
    $model = File::get($this->sandbox.'/app/Models/AdminM.php');
    $controller = File::get($this->sandbox.'/app/Http/Controllers/Api/AdminC.php');
    $responseTrait = File::get(base_path('app/Traits/ApiResponse.php'));

    expect($routes)
        ->toContain("::post('login'")
        ->not->toContain("middleware('auth:sanctum')")
        ->and($model)
        ->toContain('use Laravel\\Sanctum\\HasApiTokens;')
        ->toContain('use HasApiTokens;')
        ->toContain("'password' => 'hashed'")
        ->and($controller)
        ->toContain('errorResponse(')
        ->toContain("successResponse('Login berhasil.'")
        ->and($responseTrait)
        ->toContain("'status' => false")
        ->toContain("'message' => \$message")
        ->toContain("'data' => \$data");

    token_get_all($model, TOKEN_PARSE);
    token_get_all($controller, TOKEN_PARSE);
});

test('it can generate login against the existing Laravel User model', function () {
    File::ensureDirectoryExists($this->sandbox.'/app/Models');
    File::copy(base_path('app/Models/User.php'), $this->sandbox.'/app/Models/User.php');

    $result = $this->generator->generate([
        'name' => 'Auth',
        'is_login' => true,
        'login_model' => 'existing_user',
        'controller_choice' => 'new',
    ]);

    $routes = File::get($this->sandbox.'/routes/api.php');
    $userModel = File::get($this->sandbox.'/app/Models/User.php');
    $controller = File::get($this->sandbox.'/app/Http/Controllers/Api/AuthC.php');
    $request = File::get($this->sandbox.'/app/Http/Requests/AuthRequest.php');
    $resource = File::get($this->sandbox.'/app/Http/Resources/AuthResource.php');

    expect($result['updated'])
        ->toContain('app/Models/User.php')
        ->not->toContain('app/Models/AuthM.php')
        ->and($result['created'])
        ->not->toContain('app/Models/AuthM.php')
        ->not->toContain('database/migrations')
        ->and($userModel)
        ->toContain('use Laravel\\Sanctum\\HasApiTokens;')
        ->toContain('use HasApiTokens;')
        ->and($controller)
        ->toContain('use App\\Models\\User;')
        ->toContain('User::query()')
        ->and($request)
        ->toContain("'email' => ['required', 'string', 'max:255', 'email']")
        ->toContain("'password' => ['required', 'string', 'max:255']")
        ->and($resource)
        ->toContain("'name' => \$this->name")
        ->toContain("'email' => \$this->email")
        ->not->toContain('password')
        ->and($routes)
        ->toContain("::post('login'")
        ->not->toContain('middleware(\'auth:sanctum\')');

    token_get_all($userModel, TOKEN_PARSE);
    token_get_all($controller, TOKEN_PARSE);
    token_get_all($request, TOKEN_PARSE);
    token_get_all($resource, TOKEN_PARSE);
});

test('it rejects login definitions with incompatible email or password types', function () {
    expect(fn () => $this->generator->generate([
        'name' => 'Admin',
        'is_login' => true,
        'fields' => [
            ['name' => 'email', 'type' => 'integer', 'enum_values' => []],
            ['name' => 'password', 'type' => 'string', 'enum_values' => []],
        ],
        'controller_choice' => 'new',
    ]))->toThrow(InvalidArgumentException::class);

    expect(File::get($this->sandbox.'/routes/api.php'))->toBe("<?php\n\n");
});

test('it inserts methods into an existing controller without replacing old methods', function () {
    File::ensureDirectoryExists($this->sandbox.'/app/Http/Controllers/Api');
    File::put($this->sandbox.'/app/Http/Controllers/Api/AuthC.php', <<<'PHP'
<?php

namespace App\Http\Controllers\Api;

class AuthC
{
    public function existing(): string
    {
        return 'unchanged';
    }

    public function apiProdukIndex(): string
    {
        return 'already used';
    }
}
PHP);

    $this->generator->generate([
        'name' => 'Produk',
        'is_login' => false,
        'primary_key' => 'idproduk',
        'fields' => [['name' => 'nama', 'type' => 'string', 'enum_values' => []]],
        'hash_columns' => [],
        'required_columns' => ['nama'],
        'controller_choice' => 'existing',
        'existing_controller' => ['path' => 'app/Http/Controllers/Api/AuthC.php'],
    ]);

    $controller = File::get($this->sandbox.'/app/Http/Controllers/Api/AuthC.php');
    $routes = File::get($this->sandbox.'/routes/api.php');

    expect($controller)
        ->toContain("return 'unchanged';")
        ->toContain("return 'already used';")
        ->toContain('public function apiProduk2Index()')
        ->toContain('public function apiProduk2Store(\\App\\Http\\Requests\\ProdukRequest $request)')
        ->toContain('public function apiProduk2Show(\\App\\Models\\ProdukM $idproduk)')
        ->and(substr_count($controller, 'public function existing()'))->toBe(1)
        ->and($routes)
        ->toContain("'produk/{idproduk}'")
        ->not->toContain('{ produk }');

    token_get_all($controller, TOKEN_PARSE);
});

test('it generates an explicit protected CRUD route with imported controller names', function () {
    $result = $this->generator->generate([
        'name' => 'Kategori',
        'is_login' => false,
        'fields' => [['name' => 'nama', 'type' => 'string', 'enum_values' => []]],
        'hash_columns' => [],
        'required_columns' => ['nama'],
        'controller_choice' => 'new',
    ]);

    $routes = File::get($this->sandbox.'/routes/api.php');

    expect($routes)
        ->toContain('use Illuminate\\Support\\Facades\\Route;')
        ->toContain('use App\\Http\\Controllers\\Api\\KategoriC;')
        ->toContain('Route::get(\'kategori\', [KategoriC::class, \'index\'])')
        ->toContain('Route::patch(\'kategori/{id}\', [KategoriC::class, \'update\'])')
        ->not->toContain('apiResource(')
        ->not->toContain('\\App\\Http\\Controllers\\Api\\KategoriC::class')
        ->and(array_column($result['endpoints'], 'method'))
        ->toBe(['GET', 'POST', 'GET', 'PUT', 'PATCH', 'DELETE'])
        ->and($result['endpoints'][2]['uri'])->toBe('/api/kategori/{id}')
        ->and($result['endpoints'][0]['middleware'])->toBe('auth:sanctum');
});

test('it normalizes existing fully qualified route actions into imports', function () {
    File::put($this->sandbox.'/routes/api.php', <<<'PHP'
<?php

\Illuminate\Support\Facades\Route::get('legacy', [\App\Http\Controllers\Api\LegacyC::class, 'index']);
PHP);

    $this->generator->generate([
        'name' => 'Kategori',
        'is_login' => false,
        'fields' => [['name' => 'nama', 'type' => 'string', 'enum_values' => []]],
        'hash_columns' => [],
        'required_columns' => ['nama'],
        'controller_choice' => 'new',
    ]);

    $routes = File::get($this->sandbox.'/routes/api.php');

    expect($routes)
        ->toContain('use Illuminate\\Support\\Facades\\Route;')
        ->toContain('use App\\Http\\Controllers\\Api\\LegacyC;')
        ->toContain('Route::get(\'legacy\', [LegacyC::class, \'index\'])')
        ->not->toContain('\\Illuminate\\Support\\Facades\\Route::')
        ->not->toContain('\\App\\Http\\Controllers\\Api\\LegacyC::class');
});

test('it generates a manual endpoint and reports its file and route details', function () {
    $result = $this->generator->generate([
        'name' => 'Laporan',
        'is_login' => false,
        'mode' => 'manual',
        'manual_method' => 'downloadReport',
        'http_method' => 'GET',
        'uri' => 'reports/{Report ID}/periods/{Period ID}',
        'manual_behavior' => [
            'operation' => 'detail',
            'model_class' => 'App\\Models\\PegawaiM',
            'primary_key' => 'idpegawai',
            'available_columns' => ['nama_pegawai'],
            'columns' => ['nama_pegawai'],
        ],
        'controller_choice' => 'new',
    ]);

    $controller = File::get($this->sandbox.'/app/Http/Controllers/Api/LaporanC.php');
    $routes = File::get($this->sandbox.'/routes/api.php');

    expect($controller)
        ->toContain('public function downloadReport(string $report_id, string $period_id)')
        ->toContain('use ApiResponse;')
        ->toContain('$this->successResponse(')
        ->and($routes)
        ->toContain("Route::get('reports/{report_id}/periods/{period_id}'")
        ->toContain("Route::middleware('auth:sanctum')")
        ->and($result['created'])
        ->toContain('app/Http/Controllers/Api/LaporanC.php')
        ->and($result['updated'])
        ->toContain('routes/api.php')
        ->and($result['endpoints'][0])
        ->toMatchArray([
            'method' => 'GET',
            'uri' => '/api/reports/{report_id}/periods/{period_id}',
            'controller' => 'LaporanC@downloadReport',
            'middleware' => 'auth:sanctum',
        ]);

    token_get_all($controller, TOKEN_PARSE);
});

test('it inserts manual methods into existing API controllers without replacing methods', function () {
    File::ensureDirectoryExists($this->sandbox.'/app/Http/Controllers/Api');
    File::put($this->sandbox.'/app/Http/Controllers/Api/SharedC.php', <<<'PHP'
<?php

namespace App\Http\Controllers\Api;

class SharedC
{
    public function existing(): string
    {
        return 'unchanged';
    }
}
PHP);

    $this->generator->generate([
        'name' => 'Laporan',
        'is_login' => false,
        'mode' => 'manual',
        'manual_method' => 'showReport',
        'http_method' => 'POST',
        'uri' => 'reports/{report_id}',
        'manual_behavior' => ['operation' => 'action', 'validate' => false],
        'controller_choice' => 'existing',
        'existing_controller' => ['path' => 'app/Http/Controllers/Api/SharedC.php'],
    ]);

    $controller = File::get($this->sandbox.'/app/Http/Controllers/Api/SharedC.php');

    expect($controller)
        ->toContain("return 'unchanged';")
        ->toContain('use \\App\\Traits\\ApiResponse;')
        ->toContain('public function showReport(string $report_id)')
        ->and(substr_count($controller, 'public function existing()'))->toBe(1);

    token_get_all($controller, TOKEN_PARSE);
});

test('it rejects manual URIs with adjacent parameters and no directory segment', function () {
    expect(fn () => $this->generator->generate([
        'name' => 'Laporan',
        'is_login' => false,
        'mode' => 'manual',
        'manual_method' => 'showReport',
        'http_method' => 'GET',
        'uri' => 'reports/{report_id}/{period_id}',
        'controller_choice' => 'new',
    ]))->toThrow(InvalidArgumentException::class, 'segmen directory');

    expect(File::get($this->sandbox.'/routes/api.php'))->toBe("<?php\n\n");
});

test('it generates manual GET detail and list methods with selected model attributes', function () {
    $this->generator->generate([
        'name' => 'PegawaiDetail',
        'is_login' => false,
        'mode' => 'manual',
        'manual_method' => 'TampilPegawai',
        'http_method' => 'GET',
        'uri' => 'pegawai/{idpegawai}',
        'manual_behavior' => [
            'operation' => 'detail',
            'model_class' => 'App\\Models\\PegawaiM',
            'primary_key' => 'idpegawai',
            'columns' => ['nama_pegawai', 'alamat'],
            'validate' => true,
        ],
        'controller_choice' => 'new',
    ]);

    $detail = File::get($this->sandbox.'/app/Http/Controllers/Api/PegawaiDetailC.php');

    $this->generator->generate([
        'name' => 'PegawaiList',
        'is_login' => false,
        'mode' => 'manual',
        'manual_method' => 'DaftarPegawai',
        'http_method' => 'GET',
        'uri' => 'pegawai',
        'manual_behavior' => [
            'operation' => 'list',
            'model_class' => 'App\\Models\\PegawaiM',
            'primary_key' => 'idpegawai',
            'columns' => ['nama_pegawai'],
            'validate' => true,
        ],
        'controller_choice' => 'new',
    ]);

    $list = File::get($this->sandbox.'/app/Http/Controllers/Api/PegawaiListC.php');

    expect($detail)
        ->toContain('public function tampilPegawai(\\Illuminate\\Http\\Request $request, string $idpegawai)')
        ->toContain('whereKey($idpegawai);')
        ->toContain("first(['nama_pegawai', 'alamat'])")
        ->toContain("only(['nama_pegawai', 'alamat'])")
        ->toContain("errorResponse('Data tidak ditemukan.', [], 404)")
        ->not->toContain("'parameters' =>")
        ->and($list)
        ->toContain('public function daftarPegawai(\\Illuminate\\Http\\Request $request)')
        ->toContain("\$perPage = \$validated['per_page'] ?? 15;")
        ->toContain("\$manualQuery->paginate(\$perPage, ['nama_pegawai'])")
        ->toContain("'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']")
        ->not->toContain("'parameters' =>");

    token_get_all($detail, TOKEN_PARSE);
    token_get_all($list, TOKEN_PARSE);
});

test('it generates manual create and update methods with field validation and model persistence', function () {
    $this->generator->generate([
        'name' => 'PegawaiCreate',
        'is_login' => false,
        'mode' => 'manual',
        'manual_method' => 'SimpanPegawai',
        'http_method' => 'POST',
        'uri' => 'pegawai',
        'manual_behavior' => [
            'operation' => 'create',
            'model_class' => 'App\\Models\\PegawaiM',
            'primary_key' => 'idpegawai',
            'columns' => ['nama_pegawai'],
            'validation_rules' => ['nama_pegawai' => ['required', 'string']],
        ],
        'controller_choice' => 'new',
    ]);
    $create = File::get($this->sandbox.'/app/Http/Controllers/Api/PegawaiCreateC.php');

    $this->generator->generate([
        'name' => 'PegawaiUpdate',
        'is_login' => false,
        'mode' => 'manual',
        'manual_method' => 'UbahPegawai',
        'http_method' => 'PUT',
        'uri' => 'pegawai/{idpegawai}',
        'manual_behavior' => [
            'operation' => 'update',
            'model_class' => 'App\\Models\\PegawaiM',
            'primary_key' => 'idpegawai',
            'columns' => ['nama_pegawai'],
            'validation_rules' => ['nama_pegawai' => ['sometimes', 'required', 'string']],
        ],
        'controller_choice' => 'new',
    ]);
    $update = File::get($this->sandbox.'/app/Http/Controllers/Api/PegawaiUpdateC.php');

    expect($create)
        ->toContain('public function simpanPegawai(\\Illuminate\\Http\\Request $request)')
        ->toContain("'nama_pegawai' => ['required', 'string']")
        ->toContain('App\\Models\\PegawaiM::query()->create($validated)')
        ->toContain("successResponse('Data berhasil dibuat.', \$record->only(['nama_pegawai']), 201)")
        ->not->toContain("'parameters' =>")
        ->and($update)
        ->toContain('public function ubahPegawai(\\Illuminate\\Http\\Request $request, string $idpegawai)')
        ->toContain('whereKey($idpegawai);')
        ->toContain('first();')
        ->toContain("'nama_pegawai' => ['sometimes', 'required', 'string']")
        ->toContain('$record->update($validated)')
        ->toContain("successResponse('Data berhasil diperbarui.', \$record->fresh()->only(['nama_pegawai']))")
        ->not->toContain("'parameters' =>");

    token_get_all($create, TOKEN_PARSE);
    token_get_all($update, TOKEN_PARSE);
});

test('it generates manual custom actions and DELETE methods with standard API responses', function () {
    $this->generator->generate([
        'name' => 'LaporanAction',
        'is_login' => false,
        'mode' => 'manual',
        'manual_method' => 'ProsesLaporan',
        'http_method' => 'POST',
        'uri' => 'laporan',
        'manual_behavior' => [
            'operation' => 'action',
            'validate' => true,
            'columns' => ['periode'],
            'validation_rules' => ['periode' => ['required', 'date']],
        ],
        'controller_choice' => 'new',
    ]);
    $action = File::get($this->sandbox.'/app/Http/Controllers/Api/LaporanActionC.php');

    $this->generator->generate([
        'name' => 'PegawaiDelete',
        'is_login' => false,
        'mode' => 'manual',
        'manual_method' => 'HapusPegawai',
        'http_method' => 'DELETE',
        'uri' => 'pegawai/{nama_pegawai}',
        'manual_behavior' => [
            'operation' => 'delete',
            'model_class' => 'App\\Models\\PegawaiM',
            'primary_key' => 'idpegawai',
            'available_columns' => ['nama_pegawai'],
        ],
        'controller_choice' => 'new',
    ]);
    $delete = File::get($this->sandbox.'/app/Http/Controllers/Api/PegawaiDeleteC.php');

    expect($action)
        ->toContain('public function prosesLaporan(\\Illuminate\\Http\\Request $request)')
        ->toContain("'periode' => ['required', 'date']")
        ->toContain("successResponse('Aksi khusus berhasil diproses.', \$validated)")
        ->not->toContain("'parameters' =>")
        ->and($delete)
        ->toContain('public function hapusPegawai(string $nama_pegawai)')
        ->toContain("where('nama_pegawai', \$nama_pegawai);")
        ->toContain('first();')
        ->toContain("errorResponse('Data tidak ditemukan.', [], 404)")
        ->toContain("successResponse('Data berhasil dihapus.', null)")
        ->not->toContain("'parameters' =>");

    token_get_all($action, TOKEN_PARSE);
    token_get_all($delete, TOKEN_PARSE);
});
