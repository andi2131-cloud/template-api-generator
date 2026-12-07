<?php

namespace App\Console\Commands;

use App\Support\ControllerMethodInjector;
use App\Support\FeatureApiGenerator;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\intro;
use function Laravel\Prompts\multiselect;
use function Laravel\Prompts\outro;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

class MakeFiturApiCommand extends Command
{
    protected $signature = 'make:fitur-api {--delete : Hapus fitur API yang sudah dibuat}';

    protected $description = 'Generate model, controller, request, resource, migration, dan route API.';

    public function handle(FeatureApiGenerator $generator): int
    {
        if ($this->option('delete')) {
            return $this->deleteGeneratedFeature($generator);
        }

        intro('Generator fitur API Laravel Sanctum');

        $name = text(
            'Nama fitur dalam PascalCase',
            placeholder: 'Produk',
            required: true,
            validate: fn (string $value): ?string => preg_match('/^[\pL][\pL\pN _-]*$/u', trim($value))
                ? null
                : 'Gunakan huruf dan angka; nama akan dinormalisasi menjadi PascalCase.',
        );
        $feature = Str::studly(trim($name));
        $isLogin = confirm('Apakah fitur ini digunakan untuk login?', default: false);
        $loginModel = $isLogin
            ? select('Model mana yang akan digunakan untuk login?', [
                'existing_user' => 'Gunakan model bawaan App\\Models\\User',
                'new' => 'Buat model login baru',
            ])
            : null;
        $mode = $isLogin
            ? 'crud'
            : select('Pilih mode fitur Non-Login', [
                'crud' => 'CRUD (model, migration, dan endpoint standar)',
                'manual' => 'Non-CRUD / Manual Method',
            ]);

        if ($mode === 'manual') {
            $method = text(
                'Nama method Controller',
                placeholder: 'showReport',
                required: true,
                validate: fn (string $value): ?string => preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', trim($value))
                    ? null
                    : 'Masukkan nama method PHP tanpa spasi.',
            );
            $httpMethod = select('Pilih HTTP method', [
                'GET' => 'GET',
                'POST' => 'POST',
                'PUT' => 'PUT',
                'PATCH' => 'PATCH',
                'DELETE' => 'DELETE',
            ]);
            $uri = text(
                'URI endpoint tanpa awalan /api',
                placeholder: 'reports/{report_id}/periods/{period_id}',
                required: true,
                validate: fn (string $value): ?string => $this->validateManualUri($value),
            );
            $controller = $this->controllerSelection();
            try {
                $behavior = $this->manualBehavior($httpMethod);
            } catch (Throwable $exception) {
                error($exception->getMessage());

                return self::FAILURE;
            }

            return $this->generateAndReport($generator, [
                'name' => $feature,
                'is_login' => false,
                'mode' => 'manual',
                'manual_method' => Str::camel(trim($method)),
                'http_method' => $httpMethod,
                'uri' => $uri,
                'manual_behavior' => $behavior,
                ...$controller,
            ], false, true);
        }

        $primaryKey = null;

        if (! ($isLogin && $loginModel === 'existing_user')) {
            $primaryKey = text(
                'Nama kolom primary key',
                placeholder: 'id',
                default: 'id',
                required: true,
                validate: function (string $value): ?string {
                    $normalized = Str::snake(trim($value));

                    if (! preg_match('/^[a-z][a-z0-9_]*$/', $normalized)) {
                        return 'Nama primary key harus berupa snake_case yang valid.';
                    }

                    if (in_array($normalized, ['created_at', 'updated_at'], true)) {
                        return 'Nama primary key tidak boleh menggunakan kolom timestamps.';
                    }

                    return null;
                },
            );
            $primaryKey = Str::snake(trim($primaryKey));
        }

        $fields = [];

        if (! $isLogin || $loginModel === 'new') {
            do {
                $columnName = text(
                    'Nama kolom database',
                    placeholder: 'nama_produk',
                    required: true,
                    validate: function (string $value) use ($fields, $primaryKey): ?string {
                        $normalized = Str::snake(trim($value));

                        if (! preg_match('/^[a-z][a-z0-9_]*$/', $normalized)) {
                            return 'Nama kolom harus berupa snake_case yang valid.';
                        }

                        if (in_array($normalized, [$primaryKey, 'created_at', 'updated_at'], true)) {
                            return 'Kolom ini sudah digunakan sebagai primary key atau dibuat otomatis oleh migration.';
                        }

                        if (in_array($normalized, array_column($fields, 'name'), true)) {
                            return 'Nama kolom tersebut sudah digunakan.';
                        }

                        return null;
                    },
                );
                $columnName = Str::snake(trim($columnName));
                $type = select('Pilih tipe data untuk '.$columnName, [
                    'string' => 'String (maksimal 255 karakter)',
                    'text' => 'Text',
                    'integer' => 'Integer',
                    'bigInteger' => 'Big integer',
                    'boolean' => 'Boolean',
                    'date' => 'Date',
                    'dateTime' => 'Date time',
                    'decimal' => 'Decimal (10, 2)',
                    'enum' => 'Enum (pilihan dipisahkan koma)',
                ]);
                $enumValues = [];

                if ($type === 'enum') {
                    $enumInput = text(
                        'Masukkan pilihan enum dipisahkan koma',
                        placeholder: 'draft, published, archived',
                        required: true,
                        validate: fn (string $value): ?string => count(array_filter(array_map('trim', explode(',', $value)))) > 0
                            ? null
                            : 'Masukkan minimal satu pilihan enum.',
                    );
                    $enumValues = array_values(array_unique(array_filter(array_map('trim', explode(',', $enumInput)))));
                }

                $fields[] = ['name' => $columnName, 'type' => $type, 'enum_values' => $enumValues];
            } while (confirm('Tambahkan kolom lainnya?', default: false));
        }

        $fieldNames = array_column($fields, 'name');

        if ($isLogin && $loginModel === 'new' && (! in_array('email', $fieldNames, true) || ! in_array('password', $fieldNames, true))) {
            error('Fitur login memerlukan kolom email dan password. Jalankan command kembali dan tambahkan kedua kolom tersebut.');

            return self::FAILURE;
        }

        $hashColumns = [];
        $requiredColumns = [];

        if (! ($isLogin && $loginModel === 'existing_user')) {
            $hashOptions = [];

            foreach ($fields as $field) {
                if (in_array($field['type'], ['string', 'text'], true) && (! $isLogin || $field['name'] !== 'email')) {
                    $hashOptions[$field['name']] = $field['name'].' ('.$field['type'].')';
                }
            }

            $hashColumns = $hashOptions === []
                ? []
                : multiselect('Pilih kolom yang akan disimpan sebagai hash', $hashOptions, hint: 'Kolom password login akan selalu di-hash.');
            $fieldOptions = array_combine($fieldNames, $fieldNames);
            $requiredColumns = multiselect(
                'Pilih kolom yang wajib diisi dan divalidasi',
                $fieldOptions,
                $isLogin ? ['email', 'password'] : [],
                hint: 'Kolom lain tetap divalidasi sebagai opsional sesuai tipe datanya.',
            );
        }

        return $this->generateAndReport($generator, [
            'name' => $feature,
            'is_login' => $isLogin,
            'login_model' => $loginModel,
            'mode' => 'crud',
            'primary_key' => $primaryKey ?? 'id',
            'fields' => $fields,
            'hash_columns' => $hashColumns,
            'required_columns' => $requiredColumns,
            ...$this->controllerSelection(),
        ], $isLogin && $loginModel === 'existing_user');
    }

    /**
     * @return array{controller_choice: string, existing_controller: array{path: string}|null}
     */
    private function controllerSelection(): array
    {
        $controllers = $this->availableControllers();
        $controllerChoice = 'new';
        $existingController = null;

        if ($controllers === []) {
            info('Belum ada controller API berakhiran C; controller baru akan dibuat.');
        } else {
            $controllerChoice = select('Pilih jenis controller', [
                'new' => 'Buat controller baru',
                'existing' => 'Sisipkan method ke controller API yang sudah ada',
            ]);

            if ($controllerChoice === 'existing') {
                $existingController = ['path' => select('Pilih controller API yang akan digunakan', $controllers)];
            }
        }

        return [
            'controller_choice' => $controllerChoice,
            'existing_controller' => $existingController,
        ];
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function generateAndReport(FeatureApiGenerator $generator, array $definition, bool $existingUserLogin, bool $manual = false): int
    {
        try {
            $report = $generator->generate($definition);
        } catch (Throwable $exception) {
            error($exception->getMessage());

            return self::FAILURE;
        }

        info('Ringkasan fitur API:');
        info('File dibuat:');

        foreach ($report['created'] ?? [] as $path) {
            info('  '.$path);
        }

        if (($report['created'] ?? []) === []) {
            info('  (tidak ada)');
        }

        info('File diperbarui:');

        foreach ($report['updated'] ?? [] as $path) {
            info('  '.$path);
        }

        if (($report['updated'] ?? []) === []) {
            info('  (tidak ada)');
        }

        info('Endpoint:');

        foreach ($report['endpoints'] ?? [] as $endpoint) {
            info(sprintf(
                '  %s %s -> %s [%s]',
                $endpoint['method'],
                $endpoint['uri'],
                $endpoint['controller'],
                $endpoint['middleware'],
            ));
        }

        outro(match (true) {
            $manual => 'Selesai. Perilaku method, response API, dan route manual berhasil dibuat.',
            $existingUserLogin => 'Selesai. Login menggunakan model User bawaan; migration baru tidak dibuat.',
            default => 'Selesai. Jalankan migration sebelum menggunakan endpoint API.',
        });

        return self::SUCCESS;
    }

    private function deleteGeneratedFeature(FeatureApiGenerator $generator): int
    {
        $features = $generator->availableFeatures();

        if ($features === []) {
            info('Tidak ada fitur API hasil generator yang dapat dihapus.');
            outro('Tidak ada perubahan.');

            return self::SUCCESS;
        }

        $choices = [];

        foreach ($features as $feature => $state) {
            $choices[$feature] = $state['model_only']
                ? $feature.' (model saja; akan dihapus)'
                : $feature.($state['has_routes'] ? ' (route tersedia)' : ' (artefak tersisa)');
        }

        $feature = select('Pilih fitur yang akan dihapus', $choices);
        $state = $features[$feature];
        $deleteModel = $state['model_only'];

        if ($state['model_only']) {
            info("Fitur {$feature} sudah dibersihkan; model yang tersisa akan dihapus saja.");
        } elseif ($state['has_model']) {
            $deleteModel = confirm('Hapus juga Model '.$feature.'M?', default: false);
        }

        $deleteTable = $state['table_name'] !== null
            && confirm('Hapus tabel database '.$state['table_name'].' beserta seluruh datanya?', default: false);

        $report = $generator->deleteFeature($feature, $deleteModel, $deleteTable);

        info('Ringkasan penghapusan fitur API:');
        info('File dihapus:');

        foreach ($report['deleted'] as $path) {
            info('  '.$path);
        }

        if ($report['deleted'] === []) {
            info('  (tidak ada)');
        }

        info('File diperbarui:');

        foreach ($report['updated'] as $path) {
            info('  '.$path);
        }

        if ($report['updated'] === []) {
            info('  (tidak ada)');
        }

        if ($deleteTable) {
            foreach ($report['dropped_tables'] as $table) {
                info('Tabel dihapus: '.$table);
            }

            if ($report['dropped_tables'] === []) {
                info('Tabel tidak ditemukan di database.');
            }
        } elseif ($state['table_name'] !== null) {
            info('Tabel '.$state['table_name'].' dan seluruh datanya dipertahankan.');
        }

        if ($report['remaining_model']) {
            info('Model dipertahankan. Jalankan kembali --delete untuk menghapus model yang tersisa.');
        }

        outro('Pembersihan fitur API selesai.');

        return self::SUCCESS;
    }

    private function validateManualUri(string $uri): ?string
    {
        $path = trim(trim($uri), '/');

        if (str_starts_with($path, 'api/')) {
            $path = substr($path, 4);
        }

        if ($path === '') {
            return 'URI wajib diisi.';
        }

        $segments = explode('/', $path);
        $parameterSegments = [];

        foreach ($segments as $index => $segment) {
            if (trim($segment) === '') {
                return 'Setiap segmen directory pada URI wajib diisi.';
            }

            if (preg_match('/^\{(.+)\}$/u', trim($segment), $matches)) {
                $parameter = Str::ascii(trim($matches[1]));
                $parameter = preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $parameter) ?? $parameter;
                $parameter = preg_replace('/[^A-Za-z0-9]+/', '_', $parameter) ?? $parameter;
                $parameter = trim(strtolower($parameter), '_');

                if (! preg_match('/^[a-z][a-z0-9_]*$/', $parameter)) {
                    return 'Nama parameter harus dapat dinormalisasi menjadi snake_case.';
                }

                $parameterSegments[] = $index;

                continue;
            }

            if (str_contains($segment, '{') || str_contains($segment, '}')) {
                return 'Parameter URI harus ditulis dalam format {nama_parameter}.';
            }
        }

        for ($index = 1; $index < count($parameterSegments); $index++) {
            if ($parameterSegments[$index] - $parameterSegments[$index - 1] < 2) {
                return 'Isi segmen directory di antara parameter URI yang berurutan.';
            }
        }

        return null;
    }

    /**
     * @return array{operation: string, model_class?: string, primary_key?: string, columns?: array<int, string>, available_columns?: array<int, string>, validate?: bool, validation_rules?: array<string, array<int, string>>}
     */
    private function manualBehavior(string $httpMethod): array
    {
        if ($httpMethod === 'GET') {
            $operation = select('Pilih perilaku GET', [
                'detail' => 'Ambil 1 data (detail)',
                'list' => 'Ambil banyak data (list)',
            ]);
            $validate = confirm('Perlu validasi input atau parameter?', default: false);
            $model = $this->manualModelSelection('data GET', false);
            $columns = $this->manualColumnSelection($model['available_columns'], 'Pilih atribut Model untuk response data');

            return [
                'operation' => $operation,
                ...$model,
                'columns' => $columns,
                'validate' => $validate,
            ];
        }

        if ($httpMethod === 'POST') {
            $operation = select('Pilih perilaku POST', [
                'create' => 'Create data baru',
                'action' => 'Proses / aksi khusus',
            ]);

            return $operation === 'create'
                ? ['operation' => 'create', ...$this->manualWriteSelection('Pilih field yang akan divalidasi dan disimpan', 'create')]
                : $this->manualActionBehavior();
        }

        if (in_array($httpMethod, ['PUT', 'PATCH'], true)) {
            $operation = select('Pilih perilaku '.$httpMethod, [
                'update' => 'Update data',
                'action' => 'Proses / aksi khusus',
            ]);

            return $operation === 'update'
                ? ['operation' => 'update', ...$this->manualWriteSelection('Pilih field yang akan divalidasi dan diperbarui', 'update')]
                : $this->manualActionBehavior();
        }

        return [
            'operation' => 'delete',
            ...$this->manualModelSelection('data DELETE', false),
        ];
    }

    /**
     * @return array{operation: string, validate: bool, model_class?: string, primary_key?: string, columns?: array<int, string>, available_columns?: array<int, string>, validation_rules?: array<string, array<int, string>>}
     */
    private function manualActionBehavior(): array
    {
        $validate = confirm('Perlu validasi input untuk aksi khusus ini?', default: false);

        if (! $validate) {
            return ['operation' => 'action', 'validate' => false];
        }

        $selection = $this->manualModelSelection('validasi aksi khusus', false);
        $columns = $this->manualColumnSelection($selection['available_columns'], 'Pilih field input yang akan divalidasi');

        return [
            'operation' => 'action',
            'validate' => true,
            ...$selection,
            'columns' => $columns,
            'validation_rules' => $this->manualValidationRules($selection['model_class'], $columns, 'create'),
        ];
    }

    /**
     * @return array{model_class: string, primary_key: string, available_columns: array<int, string>, columns: array<int, string>, validation_rules: array<string, array<int, string>>}
     */
    private function manualWriteSelection(string $label, string $operation): array
    {
        $selection = $this->manualModelSelection($operation.' data', true);
        $columns = $this->manualColumnSelection($selection['available_columns'], $label);

        return [
            ...$selection,
            'columns' => $columns,
            'validation_rules' => $this->manualValidationRules($selection['model_class'], $columns, $operation),
        ];
    }

    /**
     * @return array{model_class: string, primary_key: string, available_columns: array<int, string>}
     */
    private function manualModelSelection(string $purpose, bool $write): array
    {
        $models = $this->availableManualModels();

        if ($models === []) {
            throw new \RuntimeException('Belum ada Model Eloquent di app/Models untuk perilaku Non-CRUD ini.');
        }

        $modelClass = (string) select('Pilih Model untuk '.$purpose, $models);
        $model = app($modelClass);

        if (! $model instanceof Model) {
            throw new \RuntimeException("{$modelClass} bukan Model Eloquent yang valid.");
        }

        $hidden = $model->getHidden();
        $columns = array_values(array_diff($model->getFillable(), $hidden));

        if (! $write && $columns === []) {
            try {
                $columns = array_values(array_diff(Schema::getColumnListing($model->getTable()), $hidden));
            } catch (Throwable) {
                $columns = [];
            }
        }

        if (! $write && ! in_array($model->getKeyName(), $columns, true)) {
            $columns[] = $model->getKeyName();
        }

        if ($columns === []) {
            throw new \RuntimeException("Model {$modelClass} tidak memiliki kolom yang dapat dipilih.");
        }

        return [
            'model_class' => $modelClass,
            'primary_key' => $model->getKeyName(),
            'available_columns' => $columns,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function availableManualModels(): array
    {
        $directory = app_path('Models');

        if (! File::isDirectory($directory)) {
            return [];
        }

        $models = [];

        foreach (File::allFiles($directory) as $file) {
            $relativePath = str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
            $class = 'App\\Models\\'.$relativePath;

            try {
                if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
                    continue;
                }

                app($class);
            } catch (Throwable) {
                continue;
            }

            $models[$class] = $class;
        }

        ksort($models);

        return $models;
    }

    /**
     * @param  array<int, string>  $availableColumns
     * @return array<int, string>
     */
    private function manualColumnSelection(array $availableColumns, string $label): array
    {
        $options = array_combine($availableColumns, $availableColumns);

        return multiselect($label, $options, required: true);
    }

    /**
     * @param  array<int, string>  $columns
     * @return array<string, array<int, string>>
     */
    private function manualValidationRules(string $modelClass, array $columns, string $operation): array
    {
        /** @var Model $model */
        $model = app($modelClass);
        $rules = [];

        foreach ($columns as $column) {
            try {
                $type = Schema::getColumnType($model->getTable(), $column);
            } catch (Throwable) {
                $type = 'string';
            }

            $typeRule = match (strtolower($type)) {
                'integer', 'bigint', 'smallint', 'mediumint', 'tinyint' => 'integer',
                'boolean', 'bool' => 'boolean',
                'decimal', 'float', 'double', 'numeric' => 'numeric',
                'date', 'datetime', 'timestamp' => 'date',
                'json' => 'array',
                default => 'string',
            };
            $rules[$column] = $operation === 'update'
                ? ['sometimes', 'required', $typeRule]
                : ['required', $typeRule];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    private function availableControllers(): array
    {
        $directory = app_path('Http/Controllers/Api');

        if (! File::isDirectory($directory)) {
            return [];
        }

        $controllers = [];
        $injector = new ControllerMethodInjector;

        foreach (File::allFiles($directory) as $file) {
            try {
                $contents = File::get($file->getPathname());
                $class = $injector->className($contents);
            } catch (Throwable) {
                continue;
            }

            if ($class === null || ! Str::startsWith($class, 'App\\Http\\Controllers\\Api\\') || ! Str::endsWith($class, 'C')) {
                continue;
            }

            $relativePath = 'app/Http/Controllers/Api/'.str_replace('\\', '/', $file->getRelativePathname());
            $controllers[$relativePath] = $class.' ('.$file->getFilename().')';
        }

        return $controllers;
    }
}
