<?php

namespace App\Support;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class FeatureApiGenerator
{
    private const COLUMN_TYPES = ['string', 'text', 'integer', 'bigInteger', 'boolean', 'date', 'dateTime', 'decimal', 'enum'];

    public function __construct(
        private readonly ?string $basePath = null,
        private readonly ?string $stubPath = null,
        private readonly ?ControllerMethodInjector $methodInjector = null,
    ) {}

    /**
     * @return array<string, array{model_only: bool, has_model: bool, has_routes: bool, table_name: ?string}>
     */
    public function availableFeatures(): array
    {
        $root = $this->rootPath();
        $routesPath = $root.'/routes/api.php';
        $routes = File::exists($routesPath) ? File::get($routesPath) : '';
        $manifest = $this->readFeatureManifest();
        $features = [];

        if (preg_match_all('/^\/\/ make:fitur-api: ([A-Z][A-Za-z0-9]*)\s*$/m', $routes, $matches)) {
            foreach ($matches[1] as $feature) {
                $features[$feature] = true;
            }
        }

        foreach (array_keys($manifest) as $feature) {
            if ($this->featureHasArtifacts($feature, $manifest[$feature])) {
                $features[$feature] = true;
            }
        }

        $modelsDirectory = $root.'/app/Models';

        if (File::isDirectory($modelsDirectory)) {
            foreach (File::files($modelsDirectory) as $file) {
                if (preg_match('/^([A-Z][A-Za-z0-9]*)M\.php$/', $file->getFilename(), $matches)) {
                    $features[$matches[1]] = true;
                }
            }
        }

        foreach (array_keys($features) as $feature) {
            if (File::exists($root.'/app/Http/Requests/'.$feature.'Request.php')
                && File::exists($root.'/app/Http/Resources/'.$feature.'Resource.php')) {
                $features[$feature] = true;
            }
        }

        $requestsDirectory = $root.'/app/Http/Requests';

        if (File::isDirectory($requestsDirectory)) {
            foreach (File::files($requestsDirectory) as $file) {
                if (preg_match('/^([A-Z][A-Za-z0-9]*)Request\.php$/', $file->getFilename(), $matches)
                    && File::exists($root.'/app/Http/Resources/'.$matches[1].'Resource.php')) {
                    $features[$matches[1]] = true;
                }
            }
        }

        $result = [];

        foreach (array_keys($features) as $feature) {
            $record = $manifest[$feature] ?? [];
            $modelPath = $record['model_path'] ?? 'app/Models/'.$feature.'M.php';
            $hasModel = is_string($modelPath) && $modelPath !== '' && File::exists($root.'/'.$modelPath);
            $tableName = $this->generatedFeatureTableName($feature, $record);
            $hasRoutes = preg_match('/^\/\/ make:fitur-api: '.preg_quote($feature, '/').'\s*$/m', $routes) === 1;
            $hasOtherArtifacts = $hasRoutes;

            foreach ($record['created_paths'] ?? [] as $path) {
                if (is_string($path) && $path !== $modelPath && File::exists($root.'/'.$path)) {
                    $hasOtherArtifacts = true;

                    break;
                }
            }

            $hasOtherArtifacts = $hasOtherArtifacts
                || File::exists($root.'/app/Http/Requests/'.$feature.'Request.php')
                || File::exists($root.'/app/Http/Resources/'.$feature.'Resource.php');

            $result[$feature] = [
                'model_only' => $hasModel && ! $hasOtherArtifacts,
                'has_model' => $hasModel,
                'has_routes' => $hasRoutes,
                'table_name' => $tableName,
            ];
        }

        ksort($result);

        return $result;
    }

    /**
     * @return array{deleted: array<int, string>, updated: array<int, string>, dropped_tables: array<int, string>, remaining_model: bool, model_only: bool}
     */
    public function deleteFeature(string $feature, bool $deleteModel = false, bool $deleteTable = false): array
    {
        $features = $this->availableFeatures();

        if (! isset($features[$feature])) {
            return ['deleted' => [], 'updated' => [], 'dropped_tables' => [], 'remaining_model' => false, 'model_only' => false];
        }

        $root = $this->rootPath();
        $manifest = $this->readFeatureManifest();
        $record = $manifest[$feature] ?? [];
        $featureState = $features[$feature];
        $deleted = [];
        $updated = [];
        $droppedTables = [];
        $tableName = $featureState['table_name'];

        if ($deleteTable && $tableName !== null && Schema::hasTable($tableName)) {
            Schema::dropIfExists($tableName);
            $droppedTables[] = $tableName;
        }

        $routesPath = $root.'/routes/api.php';
        $routeBlock = '';
        $routes = File::exists($routesPath) ? File::get($routesPath) : '';
        $routesBeforeRemoval = $routes;
        [$routes, $routeBlock, $routeChanged] = $this->removeFeatureRouteBlock($routes, $feature);

        if ($routeChanged) {
            $routes = $this->removeUnusedRouteImports($routes);
            File::put($routesPath, $routes);
            $updated[] = 'routes/api.php';
        }

        $modelOnly = $featureState['model_only'];

        if ($modelOnly) {
            $deleteModel = true;
        }

        $controllerPath = $record['controller_path'] ?? 'app/Http/Controllers/Api/'.$feature.'C.php';

        if (is_string($controllerPath) && File::exists($root.'/'.$controllerPath)) {
            if (($record['controller_created'] ?? false) === true && ! $this->controllerReferencedInRoutes($routes, $controllerPath)) {
                File::delete($root.'/'.$controllerPath);
                $deleted[] = $controllerPath;
            } elseif (($record['controller_created'] ?? false) !== true && ($record['controller_methods'] ?? []) !== []) {
                $source = File::get($root.'/'.$controllerPath);
                $cleaned = $this->methodInjector()->removeGeneratedMethods($source, $feature);

                if ($cleaned !== $source) {
                    File::put($root.'/'.$controllerPath, $cleaned);
                    $updated[] = $controllerPath;
                }
            } elseif ($record === [] && $routeBlock !== '' && $this->isLegacyGeneratedController($feature, $controllerPath, $routeBlock, $routes)) {
                File::delete($root.'/'.$controllerPath);
                $deleted[] = $controllerPath;
            }
        }

        if ($record === [] && $routeBlock !== '') {
            $updated = [...$updated, ...$this->removeLegacyFeatureControllerMethods($feature, $routeBlock, $routesBeforeRemoval, $routes, $deleted)];
        }

        $paths = $record['created_paths'] ?? [];

        if ($record === []) {
            $paths = [
                'app/Http/Requests/'.$feature.'Request.php',
                'app/Http/Resources/'.$feature.'Resource.php',
                ...$this->legacyFeatureMigrations($feature),
            ];
        }

        foreach (array_unique($paths) as $path) {
            if (! is_string($path) || $path === $controllerPath || ! $this->isSafeRelativePath($path)) {
                continue;
            }

            if (str_starts_with($path, 'app/Models/')) {
                if (! $deleteModel) {
                    continue;
                }

                if ($path === 'app/Models/User.php') {
                    continue;
                }
            }

            if (File::exists($root.'/'.$path)) {
                File::delete($root.'/'.$path);
                $deleted[] = $path;
            }
        }

        $modelPath = $record['model_path'] ?? 'app/Models/'.$feature.'M.php';

        if ($deleteModel && $modelPath !== 'app/Models/User.php' && is_string($modelPath) && $this->isSafeRelativePath($modelPath)
            && File::exists($root.'/'.$modelPath)) {
            File::delete($root.'/'.$modelPath);
            $deleted[] = $modelPath;
        }

        $remainingModel = is_string($modelPath) && File::exists($root.'/'.$modelPath);

        if ($remainingModel) {
            $manifest[$feature] = $record !== [] ? $record : [
                'model_path' => $modelPath,
                'created_paths' => [$modelPath],
                'controller_path' => $controllerPath,
                'controller_created' => false,
                'controller_methods' => [],
            ];
        } elseif ($tableName !== null && ! $deleteTable) {
            $record['model_path'] = null;
            $record['created_paths'] = [];
            $record['controller_path'] = $controllerPath;
            $record['controller_created'] = false;
            $record['controller_methods'] = [];
            $record['table_name'] = $tableName;
            $manifest[$feature] = $record;
        } else {
            unset($manifest[$feature]);
        }

        $this->writeFeatureManifest($manifest);

        return [
            'deleted' => array_values(array_unique($deleted)),
            'updated' => array_values(array_unique($updated)),
            'dropped_tables' => array_values(array_unique($droppedTables)),
            'remaining_model' => $remainingModel,
            'model_only' => $modelOnly,
        ];
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return array{created: array<int, string>, updated: array<int, string>, endpoints: array<int, array{method: string, uri: string, controller: string, middleware: string}>}
     */
    public function generate(array $definition): array
    {
        $feature = Str::studly(trim((string) ($definition['name'] ?? '')));

        if (! preg_match('/^[A-Z][A-Za-z0-9]*$/', $feature)) {
            throw new InvalidArgumentException('Nama fitur harus berupa nama PascalCase yang valid.');
        }

        $isLogin = (bool) ($definition['is_login'] ?? false);
        $loginModel = $isLogin ? ($definition['login_model'] ?? 'new') : null;

        if ($isLogin && ! in_array($loginModel, ['new', 'existing_user'], true)) {
            throw new InvalidArgumentException('Pilihan model login tidak valid.');
        }

        $mode = $definition['mode'] ?? 'crud';

        if (! in_array($mode, ['crud', 'manual'], true)) {
            throw new InvalidArgumentException('Mode fitur tidak valid.');
        }

        if ($mode === 'manual') {
            if ($isLogin) {
                throw new InvalidArgumentException('Mode Manual Method hanya tersedia untuk fitur Non-Login.');
            }

            return $this->generateManual($feature, $definition);
        }

        $useExistingUser = $isLogin && $loginModel === 'existing_user';
        $primaryKey = $useExistingUser
            ? 'id'
            : $this->normalizePrimaryKey($definition['primary_key'] ?? 'id');
        $fields = $useExistingUser
            ? [
                ['name' => 'name', 'type' => 'string', 'enum_values' => []],
                ['name' => 'email', 'type' => 'string', 'enum_values' => []],
            ]
            : $this->normalizeFields($definition['fields'] ?? [], $primaryKey);
        $requestFields = $useExistingUser
            ? [
                ['name' => 'email', 'type' => 'string', 'enum_values' => []],
                ['name' => 'password', 'type' => 'string', 'enum_values' => []],
            ]
            : $fields;

        if ($isLogin && ! $useExistingUser) {
            $fieldTypes = array_column($requestFields, 'type', 'name');

            if (! isset($fieldTypes['email'], $fieldTypes['password'])) {
                throw new InvalidArgumentException('Fitur login harus memiliki kolom email dan password.');
            }

            if ($fieldTypes['email'] !== 'string' || ! in_array($fieldTypes['password'], ['string', 'text'], true)) {
                throw new InvalidArgumentException('Kolom email login harus bertipe string dan password harus bertipe string atau text.');
            }
        }

        $fieldNames = array_column($fields, 'name');
        $hashColumns = array_values(array_intersect($definition['hash_columns'] ?? [], $fieldNames));
        $requiredColumns = array_values(array_intersect($definition['required_columns'] ?? [], $fieldNames));

        if ($isLogin && ! $useExistingUser) {
            $hashColumns[] = 'password';
            $requiredColumns = array_merge($requiredColumns, ['email', 'password']);
        }

        $hashColumns = array_values(array_unique($hashColumns));
        $requiredColumns = array_values(array_unique($requiredColumns));

        $table = $useExistingUser ? 'users' : Str::snake($feature);
        $model = $useExistingUser ? 'User' : $feature.'M';
        $request = $feature.'Request';
        $resource = $feature.'Resource';
        $route = Str::kebab($feature);
        $parameter = $primaryKey;
        $controllerChoice = $definition['controller_choice'] ?? 'new';
        $root = $this->rootPath();
        $routesPath = $root.'/routes/api.php';
        $routes = File::exists($routesPath) ? File::get($routesPath) : "<?php\n\n";
        $marker = '// make:fitur-api: '.$feature;

        if (str_contains($routes, $marker)) {
            throw new RuntimeException("Route untuk fitur {$feature} sudah tersedia.");
        }

        $paths = $useExistingUser
            ? ['app/Http/Requests/'.$request.'.php', 'app/Http/Resources/'.$resource.'.php']
            : ['app/Models/'.$model.'.php', 'app/Http/Requests/'.$request.'.php', 'app/Http/Resources/'.$resource.'.php'];
        $modifiedPaths = $useExistingUser ? ['app/Models/User.php'] : [];

        foreach ($paths as $path) {
            if (File::exists($root.'/'.$path)) {
                throw new RuntimeException("Berkas {$path} sudah ada dan tidak akan ditimpa.");
            }
        }

        $userModelSource = null;

        if ($useExistingUser) {
            $userModelPath = $root.'/app/Models/User.php';

            if (! File::exists($userModelPath)) {
                throw new RuntimeException('Model bawaan app/Models/User.php tidak ditemukan.');
            }

            $userModelSource = $this->enableSanctumForUser(File::get($userModelPath));
        }

        $controllerSource = null;
        $controllerPath = 'app/Http/Controllers/Api/'.$feature.'C.php';
        $controllerClass = 'App\\Http\\Controllers\\Api\\'.$feature.'C';
        $existingMethodNames = [];

        if ($controllerChoice === 'existing') {
            $existingController = $definition['existing_controller'] ?? [];
            $relativePath = str_replace('\\', '/', (string) ($existingController['path'] ?? ''));

            if (! str_starts_with($relativePath, 'app/Http/Controllers/Api/') || str_contains($relativePath, '..')) {
                throw new InvalidArgumentException('Controller existing harus berada di app/Http/Controllers/Api/.');
            }

            $controllerPath = $relativePath;

            if (! File::exists($root.'/'.$controllerPath)) {
                throw new RuntimeException("Controller {$controllerPath} tidak ditemukan.");
            }

            $controllerSource = File::get($root.'/'.$controllerPath);
            $injector = $this->methodInjector();
            $controllerClass = $injector->className($controllerSource) ?? '';

            if (! str_starts_with($controllerClass, 'App\\Http\\Controllers\\Api\\') || ! Str::endsWith($controllerClass, 'C')) {
                throw new InvalidArgumentException('Controller existing harus berada di namespace Api dan berakhiran *C.');
            }

            $existingMethodNames = $injector->methodNames($controllerSource);
        } elseif ($controllerChoice === 'new') {
            if (File::exists($root.'/'.$controllerPath)) {
                throw new RuntimeException("Berkas {$controllerPath} sudah ada dan tidak akan ditimpa.");
            }

            $paths[] = $controllerPath;
        } else {
            throw new InvalidArgumentException('Pilihan controller tidak valid.');
        }

        $migrationPath = null;

        if (! $useExistingUser) {
            $migrationPath = 'database/migrations/'.date('Y_m_d_His').'_create_'.$table.'_table.php';

            if (File::exists($root.'/'.$migrationPath)) {
                throw new RuntimeException("Berkas migrasi {$migrationPath} sudah ada.");
            }

            $paths[] = $migrationPath;
        }

        $routeContext = $this->prepareRouteImports($routes, $controllerClass);
        $routes = $routeContext['routes'];
        $controllerAlias = $routeContext['controller'];
        $routeFacade = $routeContext['route'];

        foreach ($paths as $path) {
            File::ensureDirectoryExists(dirname($root.'/'.$path));
        }

        $migration = null;
        $modelSource = null;

        if (! $useExistingUser) {
            $migration = $this->render('migration.stub', [
                'table' => $table,
                'primary_key_column' => $primaryKey === 'id'
                    ? '$table->id();'
                    : '$table->id('.var_export($primaryKey, true).');',
                'columns' => $this->migrationColumns($fields),
            ]);
            $modelSource = $this->render('model.stub', [
                'imports' => $isLogin
                    ? "use Illuminate\\Foundation\\Auth\\User as Authenticatable;\nuse Laravel\\Sanctum\\HasApiTokens;"
                    : 'use Illuminate\\Database\\Eloquent\\Model;',
                'base_class' => $isLogin ? 'Authenticatable' : 'Model',
                'traits' => $isLogin ? "    use HasApiTokens;\n\n" : '',
                'model' => $model,
                'table' => $table,
                'primary_key' => $primaryKey === 'id' ? '' : '    protected $primaryKey = '.var_export($primaryKey, true).";\n\n",
                'fillable' => $this->phpArray($fieldNames),
                'casts' => $this->phpArray($this->modelCasts($fields, $hashColumns)),
            ]);
        }
        $requestSource = $this->render('request.stub', [
            'request' => $request,
            'rules' => $this->validationRules($requestFields, $useExistingUser ? ['email', 'password'] : $requiredColumns, $isLogin),
        ]);
        $resourceSource = $this->render('resource.stub', [
            'resource' => $resource,
            'fields' => $this->resourceFields($fieldNames, $hashColumns, $primaryKey),
        ]);

        if ($controllerChoice === 'existing') {
            $methodNames = $this->uniqueMethodNames($feature, $isLogin, $existingMethodNames);
            $methods = $isLogin
                ? [$methodNames['login'] => $this->existingLoginMethod($methodNames['login'], $model, $request, $resource)]
                : $this->existingResourceMethods($methodNames, $feature, $model, $request, $resource, $parameter, $fields, $requiredColumns);
            foreach ($methods as $method => $source) {
                $methods[$method] = $this->tagGeneratedMethod($feature, $method, $source);
            }
            $controllerSource = $this->methodInjector()->ensureApiResponseTrait($controllerSource);
            $controllerSource = $this->methodInjector()->inject($controllerSource, $methods);
            $routeSource = $isLogin
                ? $this->render('route-login.stub', [
                    'route_facade' => $routeFacade,
                    'controller' => $controllerAlias,
                    'method' => $methodNames['login'],
                ])
                : $this->render('route-existing-resource.stub', [
                    'route_facade' => $routeFacade,
                    'route' => $route,
                    'item_route' => $route.'/{'.$parameter.'}',
                    'controller' => $controllerAlias,
                    ...$methodNames,
                ]);
        } else {
            $controllerSource = $isLogin
                ? $this->render('login-controller.stub', [
                    'namespace' => 'App\\Http\\Controllers\\Api',
                    'controller' => $feature.'C',
                    'request' => $request,
                    'resource' => $resource,
                    'model' => $model,
                ])
                : $this->render('controller.stub', [
                    'namespace' => 'App\\Http\\Controllers\\Api',
                    'controller' => $feature.'C',
                    'request' => $request,
                    'resource' => $resource,
                    'model' => $model,
                    'parameter' => $parameter,
                    'methods' => $this->newResourceMethods($feature, $model, $request, $resource, $parameter, $fields, $requiredColumns),
                ]);
            $routeSource = $isLogin
                ? $this->render('route-login.stub', [
                    'route_facade' => $routeFacade,
                    'controller' => $controllerAlias,
                    'method' => 'login',
                ])
                : $this->render('route-resource.stub', [
                    'route_facade' => $routeFacade,
                    'route' => $route,
                    'item_route' => $route.'/{'.$parameter.'}',
                    'controller' => $controllerAlias,
                    'index' => 'index',
                    'store' => 'store',
                    'show' => 'show',
                    'update' => 'update',
                    'destroy' => 'destroy',
                ]);
        }

        File::put($root.'/'.$controllerPath, $controllerSource);

        if ($useExistingUser) {
            File::put($root.'/app/Models/User.php', $userModelSource);
        } else {
            File::put($root.'/app/Models/'.$model.'.php', $modelSource);
        }

        File::put($root.'/app/Http/Requests/'.$request.'.php', $requestSource);
        File::put($root.'/app/Http/Resources/'.$resource.'.php', $resourceSource);

        if ($migrationPath !== null) {
            File::put($root.'/'.$migrationPath, $migration);
        }

        File::put($routesPath, rtrim($routes)."\n\n{$marker}\n".$routeSource."\n");

        $this->rememberGeneratedFeature($feature, [
            'created_paths' => $paths,
            'model_path' => $useExistingUser ? null : 'app/Models/'.$model.'.php',
            'table_name' => $useExistingUser ? null : $table,
            'controller_path' => $controllerPath,
            'controller_created' => $controllerChoice === 'new',
            'controller_methods' => $controllerChoice === 'existing' ? array_values($methodNames) : [],
        ]);

        $endpoints = $this->crudEndpoints($route, $parameter, $controllerAlias, $isLogin, $controllerChoice === 'existing' ? $methodNames : null);
        $updatedPaths = array_values(array_unique([...$modifiedPaths, ...($controllerChoice === 'existing' ? [$controllerPath] : []), 'routes/api.php']));

        return [
            'created' => $paths,
            'updated' => $updatedPaths,
            'endpoints' => $endpoints,
        ];
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return array{created: array<int, string>, updated: array<int, string>, endpoints: array<int, array{method: string, uri: string, controller: string, middleware: string}>}
     */
    private function generateManual(string $feature, array $definition): array
    {
        $method = Str::camel(trim((string) ($definition['manual_method'] ?? '')));

        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $method)) {
            throw new InvalidArgumentException('Nama method harus berupa identifier PHP yang valid.');
        }

        try {
            token_get_all("<?php class ManualMethodCheck { public function {$method}() {} }", TOKEN_PARSE);
        } catch (\ParseError) {
            throw new InvalidArgumentException('Nama method tidak boleh menggunakan kata kunci PHP.');
        }

        $httpMethod = strtoupper(trim((string) ($definition['http_method'] ?? '')));

        if (! in_array($httpMethod, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            throw new InvalidArgumentException('HTTP method harus GET, POST, PUT, PATCH, atau DELETE.');
        }

        $route = $this->normalizeManualUri((string) ($definition['uri'] ?? ''));
        $behavior = $this->normalizeManualBehavior($definition['manual_behavior'] ?? [], $httpMethod);
        $root = $this->rootPath();
        $routesPath = $root.'/routes/api.php';
        $routes = File::exists($routesPath) ? File::get($routesPath) : "<?php\n\n";
        $marker = '// make:fitur-api: '.$feature;

        if (str_contains($routes, $marker)) {
            throw new RuntimeException("Route untuk fitur {$feature} sudah tersedia.");
        }

        $controllerChoice = $definition['controller_choice'] ?? 'new';
        $controllerPath = 'app/Http/Controllers/Api/'.$feature.'C.php';
        $controllerClass = 'App\\Http\\Controllers\\Api\\'.$feature.'C';
        $injector = $this->methodInjector();
        $createdPaths = [];
        $updatedPaths = [];
        $controllerSource = null;

        if ($controllerChoice === 'existing') {
            $existingController = $definition['existing_controller'] ?? [];
            $relativePath = str_replace('\\', '/', (string) ($existingController['path'] ?? ''));

            if (! str_starts_with($relativePath, 'app/Http/Controllers/Api/') || str_contains($relativePath, '..')) {
                throw new InvalidArgumentException('Controller existing harus berada di app/Http/Controllers/Api/.');
            }

            $controllerPath = $relativePath;

            if (! File::exists($root.'/'.$controllerPath)) {
                throw new RuntimeException("Controller {$controllerPath} tidak ditemukan.");
            }

            $controllerSource = File::get($root.'/'.$controllerPath);
            $controllerClass = $injector->className($controllerSource) ?? '';

            if (! str_starts_with($controllerClass, 'App\\Http\\Controllers\\Api\\') || ! Str::endsWith($controllerClass, 'C')) {
                throw new InvalidArgumentException('Controller existing harus berada di namespace Api dan berakhiran *C.');
            }

            $controllerSource = $injector->ensureApiResponseTrait($controllerSource);
            $controllerSource = $injector->inject($controllerSource, [
                $method => $this->tagGeneratedMethod($feature, $method, $this->manualMethodSource($method, $route['parameters'], $httpMethod, $behavior)),
            ]);
            $updatedPaths[] = $controllerPath;
        } elseif ($controllerChoice === 'new') {
            if (File::exists($root.'/'.$controllerPath)) {
                throw new RuntimeException("Berkas {$controllerPath} sudah ada dan tidak akan ditimpa.");
            }

            $controllerSource = $this->render('manual-controller.stub', [
                'namespace' => 'App\\Http\\Controllers\\Api',
                'controller' => $feature.'C',
                'methods' => $this->manualMethodSource($method, $route['parameters'], $httpMethod, $behavior),
            ]);
            $createdPaths[] = $controllerPath;
        } else {
            throw new InvalidArgumentException('Pilihan controller tidak valid.');
        }

        $routeContext = $this->prepareRouteImports($routes, $controllerClass);
        $routes = $routeContext['routes'];
        $routeSource = $this->render('route-manual.stub', [
            'route_facade' => $routeContext['route'],
            'http_method' => strtolower($httpMethod),
            'uri' => $route['uri'],
            'controller' => $routeContext['controller'],
            'method' => $method,
        ]);

        File::ensureDirectoryExists(dirname($root.'/'.$controllerPath));
        File::ensureDirectoryExists(dirname($routesPath));
        File::put($root.'/'.$controllerPath, $controllerSource);
        File::put($routesPath, rtrim($routes)."\n\n{$marker}\n".$routeSource."\n");

        $this->rememberGeneratedFeature($feature, [
            'created_paths' => $createdPaths,
            'model_path' => null,
            'table_name' => null,
            'controller_path' => $controllerPath,
            'controller_created' => $controllerChoice === 'new',
            'controller_methods' => $controllerChoice === 'existing' ? [$method] : [],
        ]);

        $updatedPaths[] = 'routes/api.php';

        return [
            'created' => $createdPaths,
            'updated' => array_values(array_unique($updatedPaths)),
            'endpoints' => [[
                'method' => $httpMethod,
                'uri' => '/api/'.$route['uri'],
                'controller' => class_basename($controllerClass).'@'.$method,
                'middleware' => 'auth:sanctum',
            ]],
        ];
    }

    /**
     * @param  array<string, mixed>  $behavior
     * @return array{operation: string, model_class: string|null, primary_key: string, columns: array<int, string>, available_columns: array<int, string>, validate: bool, validation_rules: array<string, array<int, string>>}
     */
    private function normalizeManualBehavior(array $behavior, string $httpMethod): array
    {
        $operation = $behavior['operation'] ?? null;

        if (! is_string($operation)) {
            throw new InvalidArgumentException('Pilih perilaku Non-CRUD sesuai HTTP method.');
        }

        $allowedOperations = match ($httpMethod) {
            'GET' => ['detail', 'list'],
            'POST' => ['create', 'action'],
            'PUT', 'PATCH' => ['update', 'action'],
            'DELETE' => ['delete'],
        };

        if (! in_array($operation, $allowedOperations, true)) {
            throw new InvalidArgumentException("Perilaku {$operation} tidak sesuai dengan HTTP method {$httpMethod}.");
        }

        $modelClass = isset($behavior['model_class']) ? trim((string) $behavior['model_class'], '\\') : null;

        if ($modelClass !== null) {
            $segments = explode('\\', $modelClass);

            if (count($segments) < 3 || array_slice($segments, 0, 2) !== ['App', 'Models']) {
                throw new InvalidArgumentException('Model Non-CRUD harus berada di namespace App\\Models.');
            }

            foreach ($segments as $segment) {
                if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $segment)) {
                    throw new InvalidArgumentException('Nama class Model Non-CRUD tidak valid.');
                }
            }
        }

        $requiresModel = in_array($operation, ['detail', 'list', 'create', 'update', 'delete'], true);

        if ($requiresModel && $modelClass === null) {
            throw new InvalidArgumentException("Perilaku {$operation} memerlukan Model dari namespace App\\Models.");
        }

        $primaryKey = trim((string) ($behavior['primary_key'] ?? 'id'));

        if (! preg_match('/^[a-z][a-z0-9_]*$/', $primaryKey)) {
            throw new InvalidArgumentException('Primary key Model Non-CRUD tidak valid.');
        }

        $columns = $this->normalizeManualColumns($behavior['columns'] ?? []);
        $availableColumns = $this->normalizeManualColumns($behavior['available_columns'] ?? $columns);

        if (in_array($operation, ['detail', 'list', 'create', 'update'], true) && $columns === []) {
            throw new InvalidArgumentException("Perilaku {$operation} memerlukan minimal satu kolom Model.");
        }

        $validate = (bool) ($behavior['validate'] ?? in_array($operation, ['create', 'update'], true));
        $validationRules = $this->normalizeManualValidationRules($behavior['validation_rules'] ?? [], $columns, $operation);

        if ($validate && $operation === 'action' && $validationRules === []) {
            throw new InvalidArgumentException('Pilih minimal satu field untuk validasi aksi khusus.');
        }

        return [
            'operation' => $operation,
            'model_class' => $modelClass,
            'primary_key' => $primaryKey,
            'columns' => $columns,
            'available_columns' => $availableColumns,
            'validate' => $validate,
            'validation_rules' => $validationRules,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function normalizeManualColumns(mixed $columns): array
    {
        if (! is_array($columns)) {
            throw new InvalidArgumentException('Daftar kolom Model harus berupa array.');
        }

        $normalized = [];

        foreach ($columns as $column) {
            $column = trim((string) $column);

            if (! preg_match('/^[a-z][a-z0-9_]*$/', $column)) {
                throw new InvalidArgumentException("Nama kolom Model {$column} tidak valid.");
            }

            $normalized[] = $column;
        }

        return array_values(array_unique($normalized));
    }

    /**
     * @param  array<int, string>  $columns
     * @return array<string, array<int, string>>
     */
    private function normalizeManualValidationRules(mixed $rules, array $columns, string $operation): array
    {
        if (! is_array($rules)) {
            throw new InvalidArgumentException('Aturan validasi Non-CRUD harus berupa array.');
        }

        $normalized = [];

        foreach ($columns as $column) {
            $columnRules = $rules[$column] ?? null;

            if ($columnRules === null) {
                if (in_array($operation, ['create', 'update', 'action'], true)) {
                    $columnRules = $operation === 'update'
                        ? ['sometimes', 'required', 'string']
                        : ['required', 'string'];
                } else {
                    continue;
                }
            }

            if (! is_array($columnRules)) {
                throw new InvalidArgumentException("Aturan validasi kolom {$column} harus berupa array.");
            }

            foreach ($columnRules as $rule) {
                if (! is_string($rule) || ! preg_match('/^[A-Za-z_]+(?::[A-Za-z0-9_,.-]+)?$/', $rule)) {
                    throw new InvalidArgumentException("Aturan validasi kolom {$column} tidak valid.");
                }
            }

            $normalized[$column] = array_values($columnRules);
        }

        return $normalized;
    }

    /**
     * @param  array<int, string>  $parameters
     * @param  array<string, mixed>  $behavior
     */
    private function manualMethodSource(string $method, array $parameters, string $httpMethod, array $behavior): string
    {
        $needsRequest = match ($behavior['operation']) {
            'detail' => $parameters === [] || $behavior['validate'],
            'list', 'create', 'update' => true,
            'action' => $behavior['validate'],
            'delete' => $parameters === [],
        };
        $variables = $this->manualVariableNames($parameters);
        $signatureParts = [];

        if ($needsRequest) {
            $signatureParts[] = '\\Illuminate\\Http\\Request $'.$variables['request'];
        }

        foreach ($parameters as $parameter) {
            $signatureParts[] = 'string $'.$parameter;
        }

        $body = $this->manualMethodBody($parameters, $behavior, $variables);
        $body = implode("\n", array_map(
            fn (string $line): string => $line === '' ? '' : '        '.$line,
            explode("\n", $body),
        ));

        return $this->render('manual-method.stub', [
            'method' => $method,
            'signature' => implode(', ', $signatureParts),
            'body' => $body,
        ]);
    }

    /**
     * @param  array<int, string>  $parameters
     * @param  array<string, mixed>  $behavior
     * @param  array<string, string>  $variables
     */
    private function manualMethodBody(array $parameters, array $behavior, array $variables): string
    {
        $model = $behavior['model_class'] === null ? null : '\\'.$behavior['model_class'];
        $request = '$'.$variables['request'];
        $validated = '$'.$variables['validated'];
        $record = '$'.$variables['record'];
        $columns = $this->manualPhpArray($behavior['columns']);
        $rules = $this->manualPhpRules($behavior['validation_rules']);

        return match ($behavior['operation']) {
            'detail' => $this->manualDetailBody($parameters, $behavior, $variables, $model, $columns),
            'list' => $this->manualListBody($parameters, $behavior, $variables, $model, $columns, $request, $validated),
            'create' => "{$validated} = {$request}->validate({$rules});\n{$record} = {$model}::query()->create({$validated});\n\nreturn \$this->successResponse('Data berhasil dibuat.', {$record}->only({$columns}), 201);",
            'update' => $this->manualUpdateBody($parameters, $behavior, $variables, $model, $rules),
            'delete' => $this->manualDeleteBody($parameters, $behavior, $variables, $model),
            'action' => $this->manualActionBody($behavior, $request, $validated, $rules),
            default => throw new InvalidArgumentException('Perilaku Non-CRUD tidak didukung.'),
        };
    }

    /**
     * @param  array<int, string>  $parameters
     * @param  array<string, mixed>  $behavior
     * @param  array<string, string>  $variables
     */
    private function manualDetailBody(array $parameters, array $behavior, array $variables, string $model, string $columns): string
    {
        $request = '$'.$variables['request'];
        $validated = '$'.$variables['validated'];
        $query = '$'.$variables['query'];
        $record = '$'.$variables['record'];
        $primaryKey = $behavior['primary_key'];
        $lines = [];

        if ($behavior['validate']) {
            if ($parameters === []) {
                $rules = $this->manualPhpRules([$primaryKey => ['required']]);
                $lines[] = "{$validated} = {$request}->validate({$rules});";
                $key = "{$validated}['{$primaryKey}']";
            } else {
                $values = [];
                $rules = [];

                foreach ($parameters as $parameter) {
                    $values[$parameter] = '$'.$parameter;
                    $rules[$parameter] = ['required', 'string'];
                }

                $lines[] = '\\Illuminate\\Support\\Facades\\Validator::make('.$this->manualPhpMap($values).', '.$this->manualPhpRules($rules).')->validate();';
                $key = '$'.$parameters[0];
            }
        } else {
            $key = $parameters === [] ? "{$request}->query('{$primaryKey}')" : '$'.$parameters[0];
        }

        $lines[] = "{$query} = {$model}::query();";

        if ($parameters === []) {
            $lines[] = "{$query}->whereKey({$key});";
        } else {
            foreach ($parameters as $index => $parameter) {
                $lines[] = $this->manualRouteConstraint($query, $parameter, $index, $behavior);
            }
        }

        $lines[] = "{$record} = {$query}->first({$columns});";
        $lines[] = "if (! {$record}) {";
        $lines[] = "    return \$this->errorResponse('Data tidak ditemukan.', [], 404);";
        $lines[] = '}';
        $lines[] = '';
        $lines[] = "return \$this->successResponse('Data berhasil diambil.', {$record}->only({$columns}));";

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $behavior
     */
    private function manualListBody(array $parameters, array $behavior, array $variables, string $model, string $columns, string $request, string $validated): string
    {
        $perPage = $behavior['validate']
            ? "{$validated} = {$request}->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);\n\$perPage = {$validated}['per_page'] ?? 15;"
            : "\$perPage = max(1, min((int) {$request}->query('per_page', 15), 100));";
        $query = '$'.$variables['query'];
        $lines = [...explode("\n", $perPage), "{$query} = {$model}::query();"];

        if ($behavior['validate'] && $parameters !== []) {
            foreach ($parameters as $parameter) {
                $lines[] = '\\Illuminate\\Support\\Facades\\Validator::make('.$this->manualPhpMap([$parameter => '$'.$parameter]).', '.$this->manualPhpRules([$parameter => ['required', 'string']]).')->validate();';
            }
        }

        foreach ($parameters as $index => $parameter) {
            if ($parameter === $behavior['primary_key'] || in_array($parameter, $behavior['available_columns'], true) || $index === 0) {
                $lines[] = $this->manualRouteConstraint($query, $parameter, $index, $behavior);
            }
        }

        $lines[] = "\$records = {$query}->paginate(\$perPage, {$columns})->getCollection()->map(fn (\$record) => \$record->only({$columns}))->values();";
        $lines[] = '';
        $lines[] = "return \$this->successResponse('Data berhasil diambil.', \$records);";

        return implode("\n", $lines);
    }

    /**
     * @param  array<int, string>  $parameters
     * @param  array<string, mixed>  $behavior
     * @param  array<string, string>  $variables
     */
    private function manualUpdateBody(array $parameters, array $behavior, array $variables, string $model, string $rules): string
    {
        $request = '$'.$variables['request'];
        $validated = '$'.$variables['validated'];
        $record = '$'.$variables['record'];
        $lines = $this->manualLookupLines($parameters, $behavior, $variables, $model);
        $lines[] = "if (! {$record}) {";
        $lines[] = "    return \$this->errorResponse('Data tidak ditemukan.', [], 404);";
        $lines[] = '}';
        $lines[] = "{$validated} = {$request}->validate({$rules});";
        $lines[] = "{$record}->update({$validated});";
        $lines[] = '';
        $lines[] = "return \$this->successResponse('Data berhasil diperbarui.', {$record}->fresh()->only(".$this->manualPhpArray($behavior['columns']).'));';

        return implode("\n", $lines);
    }

    /**
     * @param  array<int, string>  $parameters
     * @param  array<string, mixed>  $behavior
     * @param  array<string, string>  $variables
     */
    private function manualDeleteBody(array $parameters, array $behavior, array $variables, string $model): string
    {
        $record = '$'.$variables['record'];
        $lines = $this->manualLookupLines($parameters, $behavior, $variables, $model);
        $lines[] = "if (! {$record}) {";
        $lines[] = "    return \$this->errorResponse('Data tidak ditemukan.', [], 404);";
        $lines[] = '}';
        $lines[] = "{$record}->delete();";
        $lines[] = '';
        $lines[] = "return \$this->successResponse('Data berhasil dihapus.', null);";

        return implode("\n", $lines);
    }

    /**
     * @param  array<int, string>  $parameters
     * @param  array<string, mixed>  $behavior
     * @param  array<string, string>  $variables
     * @return array<int, string>
     */
    private function manualLookupLines(array $parameters, array $behavior, array $variables, string $model): array
    {
        $query = '$'.$variables['query'];
        $record = '$'.$variables['record'];
        $lines = ["{$query} = {$model}::query();"];

        if ($parameters !== []) {
            foreach ($parameters as $index => $parameter) {
                $lines[] = $this->manualRouteConstraint($query, $parameter, $index, $behavior);
            }
        } else {
            $lines[] = "{$query}->whereKey(\${$variables['request']}->input('{$behavior['primary_key']}'));";
        }

        $lines[] = "{$record} = {$query}->first();";

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $behavior
     */
    private function manualRouteConstraint(string $query, string $parameter, int $index, array $behavior): string
    {
        if ($parameter === $behavior['primary_key'] || (! in_array($parameter, $behavior['available_columns'], true) && $index === 0)) {
            return "{$query}->whereKey(\${$parameter});";
        }

        if (in_array($parameter, $behavior['available_columns'], true)) {
            return "{$query}->where('{$parameter}', \${$parameter});";
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $behavior
     */
    private function manualActionBody(array $behavior, string $request, string $validated, string $rules): string
    {
        $lines = [];

        if ($behavior['validate']) {
            $lines[] = "{$validated} = {$request}->validate({$rules});";
            $data = $validated;
        } else {
            $data = "['accepted' => true]";
        }

        $lines[] = '// TODO: Tambahkan logika aksi khusus.';
        $lines[] = '';
        $lines[] = "return \$this->successResponse('Aksi khusus berhasil diproses.', {$data});";

        return implode("\n", $lines);
    }

    /**
     * @param  array<int, string>  $parameters
     * @return array<string, string>
     */
    private function manualVariableNames(array $parameters): array
    {
        $used = array_map('strtolower', $parameters);
        $variables = [];

        foreach (['request', 'validated', 'manualQuery', 'record'] as $name) {
            $candidate = $name;

            while (in_array(strtolower($candidate), $used, true)) {
                $candidate .= 'Value';
            }

            $used[] = strtolower($candidate);
            $variables[match ($name) {
                'request' => 'request',
                'validated' => 'validated',
                'manualQuery' => 'query',
                default => 'record',
            }] = $candidate;
        }

        return $variables;
    }

    /**
     * @param  array<int, string>  $values
     */
    private function manualPhpArray(array $values): string
    {
        return '['.implode(', ', array_map(fn (string $value): string => var_export($value, true), $values)).']';
    }

    /**
     * @param  array<string, array<int, string>>  $rules
     */
    private function manualPhpRules(array $rules): string
    {
        $items = [];

        foreach ($rules as $field => $fieldRules) {
            $items[] = var_export($field, true).' => '.$this->manualPhpArray($fieldRules);
        }

        return '['.implode(', ', $items).']';
    }

    /**
     * @param  array<string, string>  $values
     */
    private function manualPhpMap(array $values): string
    {
        $items = [];

        foreach ($values as $key => $value) {
            $items[] = var_export($key, true).' => '.$value;
        }

        return '['.implode(', ', $items).']';
    }

    /**
     * @return array{uri: string, parameters: array<int, string>}
     */
    private function normalizeManualUri(string $uri): array
    {
        $uri = trim($uri, " \t\n\r\0\x0B/");

        if (str_starts_with($uri, 'api/')) {
            $uri = substr($uri, 4);
        }

        $segments = explode('/', $uri);
        $normalized = [];
        $parameters = [];
        $parameterSegments = [];

        foreach ($segments as $index => $segment) {
            $segment = trim($segment);

            if ($segment === '') {
                throw new InvalidArgumentException('URI tidak boleh memiliki segmen directory yang kosong.');
            }

            if (preg_match('/^\{(.+)\}$/u', $segment, $matches)) {
                $parameter = $this->normalizeRouteParameter($matches[1]);

                if (! preg_match('/^[a-z][a-z0-9_]*$/', $parameter)) {
                    throw new InvalidArgumentException('Nama parameter URI tidak valid. Gunakan huruf dan angka.');
                }

                try {
                    token_get_all("<?php function manualParameter(string \${$parameter}) {}", TOKEN_PARSE);
                } catch (\ParseError) {
                    throw new InvalidArgumentException("Nama parameter {$parameter} tidak valid untuk PHP.");
                }

                if (in_array($parameter, $parameters, true)) {
                    throw new InvalidArgumentException("Parameter {$parameter} digunakan lebih dari sekali.");
                }

                $normalized[] = '{'.$parameter.'}';
                $parameters[] = $parameter;
                $parameterSegments[] = $index;

                continue;
            }

            if (str_contains($segment, '{') || str_contains($segment, '}') || ! preg_match('/^[\pL\pN _.-]+$/u', $segment)) {
                throw new InvalidArgumentException('Segmen URI hanya boleh berisi huruf, angka, spasi, titik, atau tanda hubung.');
            }

            $directory = Str::slug($segment);

            if ($directory === '' || in_array($directory, ['.', '..'], true)) {
                throw new InvalidArgumentException('Segmen directory pada URI tidak valid.');
            }

            $normalized[] = $directory;
        }

        if ($parameters === [] && trim($uri) === '') {
            throw new InvalidArgumentException('URI wajib diisi.');
        }

        if (count($parameterSegments) > 1) {
            for ($index = 1; $index < count($parameterSegments); $index++) {
                if ($parameterSegments[$index] - $parameterSegments[$index - 1] < 2) {
                    throw new InvalidArgumentException('Isi segmen directory di antara parameter URI yang berurutan.');
                }
            }
        }

        return ['uri' => implode('/', $normalized), 'parameters' => $parameters];
    }

    private function normalizeRouteParameter(string $parameter): string
    {
        $parameter = Str::ascii(trim($parameter));
        $parameter = preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $parameter) ?? $parameter;
        $parameter = preg_replace('/[^A-Za-z0-9]+/', '_', $parameter) ?? $parameter;

        return trim(strtolower($parameter), '_');
    }

    /**
     * @return array{routes: string, route: string, controller: string}
     */
    private function prepareRouteImports(string $routes, string $controllerClass): array
    {
        $routeClass = 'Illuminate\\Support\\Facades\\Route';
        $controllers = [];
        $controllerPrefix = '\\App\\Http\\Controllers\\Api\\';
        preg_match_all('~'.preg_quote($controllerPrefix, '~').'[A-Za-z_][A-Za-z0-9_]*~', $routes, $matches);

        foreach ($matches[0] as $match) {
            $controllers[] = ltrim($match, '\\');
        }

        $controllers[] = ltrim($controllerClass, '\\');
        $controllers = array_values(array_unique($controllers));
        $imports = $this->routeImportMap($routes);
        $aliases = array_change_key_case(array_flip($imports), CASE_LOWER);
        $newImports = [];
        $routeAlias = $imports[$routeClass] ?? null;

        if ($routeAlias === null) {
            $routeAlias = $this->availableImportAlias('Route', $aliases);
            $newImports[] = $this->formatImport($routeClass, $routeAlias);
        }

        $controllerAliases = [];

        foreach ($controllers as $class) {
            if (isset($imports[$class])) {
                $controllerAliases[$class] = $imports[$class];

                continue;
            }

            $shortName = substr($class, strrpos($class, '\\') + 1);
            $alias = $this->availableImportAlias($shortName, $aliases);
            $controllerAliases[$class] = $alias;
            $newImports[] = $this->formatImport($class, $alias);
        }

        foreach ($controllerAliases as $class => $alias) {
            $routes = str_replace('\\'.$class.'::class', $alias.'::class', $routes);
        }

        $routes = str_replace('\\'.$routeClass.'::', $routeAlias.'::', $routes);

        if ($newImports !== []) {
            sort($newImports);
            $routes = $this->insertRouteImports($routes, array_values(array_unique($newImports)));
        }

        return [
            'routes' => $routes,
            'route' => $routeAlias,
            'controller' => $controllerAliases[ltrim($controllerClass, '\\')],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function routeImportMap(string $routes): array
    {
        preg_match_all('/^use\s+([^;]+);/m', $routes, $matches);
        $imports = [];

        foreach ($matches[1] as $import) {
            $parts = preg_split('/\s+as\s+/i', trim($import));
            $class = ltrim($parts[0], '\\');
            $alias = $parts[1] ?? substr($class, strrpos($class, '\\') + 1);
            $imports[$class] = $alias;
        }

        return $imports;
    }

    /**
     * @param  array<string, string>  $aliases
     */
    private function availableImportAlias(string $preferred, array &$aliases): string
    {
        $alias = $preferred;
        $suffix = 2;

        while (isset($aliases[strtolower($alias)])) {
            $alias = $preferred.$suffix++;
        }

        $aliases[strtolower($alias)] = true;

        return $alias;
    }

    private function formatImport(string $class, string $alias): string
    {
        $shortName = substr($class, strrpos($class, '\\') + 1);

        return 'use '.$class.($alias === $shortName ? '' : ' as '.$alias).';';
    }

    /**
     * @param  array<int, string>  $imports
     */
    private function insertRouteImports(string $routes, array $imports): string
    {
        preg_match_all('/^use\s+[^;]+;/m', $routes, $matches, PREG_OFFSET_CAPTURE);

        if ($matches[0] !== []) {
            $lastUse = end($matches[0]);
            $position = $lastUse[1] + strlen($lastUse[0]);

            return substr_replace($routes, "\n".implode("\n", $imports), $position, 0);
        }

        $phpTag = strpos($routes, '<?php');
        $position = $phpTag === false ? 0 : $phpTag + strlen('<?php');
        $lineEnd = strpos($routes, "\n", $position);
        $position = $lineEnd === false ? strlen($routes) : $lineEnd + 1;

        return substr_replace($routes, implode("\n", $imports)."\n", $position, 0);
    }

    /**
     * @param  array<string, string>|null  $methodNames
     * @return array<int, array{method: string, uri: string, controller: string, middleware: string}>
     */
    private function crudEndpoints(string $route, string $parameter, string $controller, bool $isLogin, ?array $methodNames): array
    {
        if ($isLogin) {
            return [[
                'method' => 'POST',
                'uri' => '/api/login',
                'controller' => $controller.'@'.($methodNames['login'] ?? 'login'),
                'middleware' => 'public',
            ]];
        }

        $methods = $methodNames ?? [
            'index' => 'index',
            'store' => 'store',
            'show' => 'show',
            'update' => 'update',
            'destroy' => 'destroy',
        ];
        $itemUri = '/api/'.$route.'/{'.$parameter.'}';

        return [
            ['method' => 'GET', 'uri' => '/api/'.$route, 'controller' => $controller.'@'.$methods['index'], 'middleware' => 'auth:sanctum'],
            ['method' => 'POST', 'uri' => '/api/'.$route, 'controller' => $controller.'@'.$methods['store'], 'middleware' => 'auth:sanctum'],
            ['method' => 'GET', 'uri' => $itemUri, 'controller' => $controller.'@'.$methods['show'], 'middleware' => 'auth:sanctum'],
            ['method' => 'PUT', 'uri' => $itemUri, 'controller' => $controller.'@'.$methods['update'], 'middleware' => 'auth:sanctum'],
            ['method' => 'PATCH', 'uri' => $itemUri, 'controller' => $controller.'@'.$methods['update'], 'middleware' => 'auth:sanctum'],
            ['method' => 'DELETE', 'uri' => $itemUri, 'controller' => $controller.'@'.$methods['destroy'], 'middleware' => 'auth:sanctum'],
        ];
    }

    /**
     * @param  array<int, mixed>  $fields
     * @return array<int, array{name: string, type: string, enum_values: array<int, string>}>
     */
    private function normalizeFields(array $fields, string $primaryKey): array
    {
        $normalized = [];
        $seen = [];

        foreach ($fields as $field) {
            if (! is_array($field)) {
                throw new InvalidArgumentException('Definisi kolom tidak valid.');
            }

            $name = Str::snake(trim((string) ($field['name'] ?? '')));
            $type = (string) ($field['type'] ?? '');

            if (! preg_match('/^[a-z][a-z0-9_]*$/', $name) || in_array($name, [$primaryKey, 'created_at', 'updated_at'], true)) {
                throw new InvalidArgumentException("Nama kolom {$name} tidak valid atau sudah disediakan otomatis.");
            }

            if (in_array($name, $seen, true)) {
                throw new InvalidArgumentException("Kolom {$name} dimasukkan lebih dari sekali.");
            }

            if (! in_array($type, self::COLUMN_TYPES, true)) {
                throw new InvalidArgumentException("Tipe data {$type} tidak didukung.");
            }

            $enumValues = array_values(array_unique(array_filter(array_map('trim', $field['enum_values'] ?? []), fn (string $value): bool => $value !== '')));

            if ($type === 'enum' && $enumValues === []) {
                throw new InvalidArgumentException("Kolom enum {$name} harus memiliki minimal satu pilihan.");
            }

            $normalized[] = ['name' => $name, 'type' => $type, 'enum_values' => $enumValues];
            $seen[] = $name;
        }

        if ($normalized === []) {
            throw new InvalidArgumentException('Tambahkan minimal satu kolom untuk fitur.');
        }

        return $normalized;
    }

    private function normalizePrimaryKey(mixed $primaryKey): string
    {
        $name = Str::snake(trim((string) $primaryKey));

        if (! preg_match('/^[a-z][a-z0-9_]*$/', $name) || in_array($name, ['created_at', 'updated_at'], true)) {
            throw new InvalidArgumentException('Nama primary key harus berupa snake_case yang valid dan tidak boleh menggunakan kolom timestamps.');
        }

        return $name;
    }

    private function enableSanctumForUser(string $source): string
    {
        if (! preg_match('/\bclass\s+User\b[^{]*\{/', $source, $classMatch, PREG_OFFSET_CAPTURE)) {
            throw new InvalidArgumentException('Berkas app/Models/User.php tidak berisi class User yang valid.');
        }

        $classOpeningBrace = $classMatch[0][1] + strlen($classMatch[0][0]) - 1;
        $classBody = substr($source, $classOpeningBrace + 1);

        if (! preg_match('/\buse\s+[^;]*\bHasApiTokens\b[^;]*;/', $classBody)) {
            $source = substr_replace($source, "\n    use HasApiTokens;\n", $classOpeningBrace + 1, 0);
        }

        if (! preg_match('/^use\s+Laravel\\\\Sanctum\\\\HasApiTokens(?:\s+as\s+\w+)?\s*;/m', $source)) {
            preg_match_all('/^use\s+[^;]+;/m', $source, $imports, PREG_OFFSET_CAPTURE);

            if ($imports[0] !== []) {
                $lastImport = end($imports[0]);
                $insertAt = $lastImport[1] + strlen($lastImport[0]);
                $source = substr_replace($source, "\nuse Laravel\\Sanctum\\HasApiTokens;", $insertAt, 0);
            } else {
                $namespaceCount = 0;
                $source = preg_replace_callback(
                    '/^(namespace\s+[^;]+;)/m',
                    fn (array $matches): string => $matches[1]."\n\nuse Laravel\\Sanctum\\HasApiTokens;",
                    $source,
                    1,
                    $namespaceCount,
                );

                if ($namespaceCount !== 1 || $source === null) {
                    throw new InvalidArgumentException('Model User harus menggunakan namespace App\\Models.');
                }
            }
        }

        return $source;
    }

    /**
     * @param  array<int, array{name: string, type: string, enum_values: array<int, string>}>  $fields
     */
    private function migrationColumns(array $fields): string
    {
        return implode("\n", array_map(function (array $field): string {
            $name = var_export($field['name'], true);

            return match ($field['type']) {
                'string' => "            \$table->string({$name});",
                'text' => "            \$table->text({$name});",
                'integer' => "            \$table->integer({$name});",
                'bigInteger' => "            \$table->bigInteger({$name});",
                'boolean' => "            \$table->boolean({$name});",
                'date' => "            \$table->date({$name});",
                'dateTime' => "            \$table->dateTime({$name});",
                'decimal' => "            \$table->decimal({$name}, 10, 2);",
                'enum' => "            \$table->enum({$name}, ".var_export($field['enum_values'], true).');',
            };
        }, $fields));
    }

    /**
     * @param  array<int, array{name: string, type: string, enum_values: array<int, string>}>  $fields
     * @param  array<int, string>  $hashColumns
     * @return array<string, string>
     */
    private function modelCasts(array $fields, array $hashColumns): array
    {
        $casts = [];

        foreach ($fields as $field) {
            $cast = match ($field['type']) {
                'integer', 'bigInteger' => 'integer',
                'boolean' => 'boolean',
                'date' => 'date',
                'dateTime' => 'datetime',
                'decimal' => 'decimal:2',
                default => null,
            };

            if (in_array($field['name'], $hashColumns, true)) {
                $cast = 'hashed';
            }

            if ($cast !== null) {
                $casts[$field['name']] = $cast;
            }
        }

        return $casts;
    }

    /**
     * @param  array<int, array{name: string, type: string, enum_values: array<int, string>}>  $fields
     * @param  array<int, string>  $requiredColumns
     */
    private function validationRules(array $fields, array $requiredColumns, bool $isLogin, bool $update = false): string
    {
        $lines = [];

        foreach ($fields as $field) {
            $name = $field['name'];
            $required = in_array($name, $requiredColumns, true);
            $rules = $update
                ? ($required ? ['sometimes', 'required'] : ['sometimes', 'nullable'])
                : [$required ? 'required' : 'nullable'];

            $rules = array_merge($rules, match ($field['type']) {
                'string' => ['string', 'max:255'],
                'text' => ['string', 'max:10000'],
                'integer', 'bigInteger' => ['integer'],
                'boolean' => ['boolean'],
                'date' => ['date'],
                'dateTime' => ['date'],
                'decimal' => ['numeric'],
                'enum' => ['string'],
            });

            if ($name === 'email') {
                $rules[] = 'email';
            }

            if ($name === 'password' && ! $isLogin) {
                $rules[] = 'min:8';
            }

            $ruleArray = '['.implode(', ', array_map(fn (string $rule): string => var_export($rule, true), $rules));

            if ($field['type'] === 'enum') {
                $ruleArray .= ', \\Illuminate\\Validation\\Rule::in('.var_export($field['enum_values'], true).')';
            }

            $lines[] = '            '.var_export($name, true).' => '.$ruleArray.'],';
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array<int, string>  $fieldNames
     * @param  array<int, string>  $hashColumns
     */
    private function resourceFields(array $fieldNames, array $hashColumns, string $primaryKey): string
    {
        $fields = array_values(array_diff($fieldNames, $hashColumns));
        array_unshift($fields, $primaryKey);

        return implode("\n", array_map(fn (string $field): string => '            '.var_export($field, true).' => $this->'.$field.',', $fields));
    }

    /**
     * @param  array<int, string>  $values
     */
    private function phpArray(array $values): string
    {
        if ($values === []) {
            return '[]';
        }

        $items = [];

        foreach ($values as $key => $value) {
            $items[] = is_int($key)
                ? var_export($value, true)
                : var_export($key, true).' => '.var_export($value, true);
        }

        return '['.implode(', ', $items).']';
    }

    /**
     * @param  array<string, string>  $replacements
     */
    private function render(string $stub, array $replacements): string
    {
        $stubFile = ($this->stubPath ?? $this->rootPath().'/stubs/fitur-api').'/'.$stub;

        if (! File::exists($stubFile)) {
            throw new RuntimeException("Stub {$stubFile} tidak ditemukan.");
        }

        $tokens = [];

        foreach ($replacements as $key => $value) {
            $tokens['{{ '.$key.' }}'] = $value;
        }

        return strtr(File::get($stubFile), $tokens);
    }

    /**
     * @param  array<int, string>  $existingMethods
     * @return array<string, string>
     */
    private function uniqueMethodNames(string $feature, bool $isLogin, array $existingMethods): array
    {
        $actions = $isLogin ? ['login'] : ['index', 'store', 'show', 'update', 'destroy'];
        $existingMethods = array_map('strtolower', $existingMethods);
        $prefix = 'api'.Str::studly($feature);
        $suffix = 1;

        do {
            $methodNames = [];
            $tail = $suffix === 1 ? '' : (string) $suffix;

            foreach ($actions as $action) {
                $methodNames[$action] = $prefix.$tail.Str::studly($action);
            }

            $conflicts = array_intersect(array_map('strtolower', array_values($methodNames)), $existingMethods);
            $suffix++;
        } while ($conflicts !== []);

        return $methodNames;
    }

    /**
     * @param  array<string, string>  $methodNames
     * @param  array<int, array{name: string, type: string, enum_values: array<int, string>}>  $fields
     * @param  array<int, string>  $requiredColumns
     * @return array<string, string>
     */
    private function existingResourceMethods(array $methodNames, string $feature, string $model, string $request, string $resource, string $parameter, array $fields, array $requiredColumns): array
    {
        $modelClass = '\\App\\Models\\'.$model;
        $requestClass = '\\App\\Http\\Requests\\'.$request;
        $resourceClass = '\\App\\Http\\Resources\\'.$resource;
        $variable = '$'.$parameter;
        $updateRules = $this->validationRules($fields, $requiredColumns, false, true);
        $methods = [];

        $methods[$methodNames['index']] = $this->render('existing-method.stub', [
            'method' => $methodNames['index'],
            'signature' => '',
            'body' => "        \$records = {$modelClass}::query()->get();\n\n        return \$this->successResponse('Data {$feature} berhasil diambil.', {$resourceClass}::collection(\$records)->collection);",
        ]);
        $methods[$methodNames['store']] = $this->render('existing-method.stub', [
            'method' => $methodNames['store'],
            'signature' => "{$requestClass} \$request",
            'body' => "        \$record = {$modelClass}::create(\$request->validated());\n\n        return \$this->successResponse('Data {$feature} berhasil dibuat.', new {$resourceClass}(\$record), 201);",
        ]);
        $methods[$methodNames['show']] = $this->render('existing-method.stub', [
            'method' => $methodNames['show'],
            'signature' => "{$modelClass} {$variable}",
            'body' => "        return \$this->successResponse('Data {$feature} berhasil diambil.', new {$resourceClass}({$variable}));",
        ]);
        $methods[$methodNames['update']] = $this->render('existing-method.stub', [
            'method' => $methodNames['update'],
            'signature' => "\\Illuminate\\Http\\Request \$request, {$modelClass} {$variable}",
            'body' => "        \$validated = \$request->validate([\n{$updateRules}\n        ]);\n        {$variable}->update(\$validated);\n\n        return \$this->successResponse('Data {$feature} berhasil diperbarui.', new {$resourceClass}({$variable}));",
        ]);
        $methods[$methodNames['destroy']] = $this->render('existing-method.stub', [
            'method' => $methodNames['destroy'],
            'signature' => "{$modelClass} {$variable}",
            'body' => "        {$variable}->delete();\n\n        return \$this->successResponse('Data {$feature} berhasil dihapus.', []);",
        ]);

        return $methods;
    }

    /**
     * @param  array<string, string>  $methodNames
     * @param  array<int, array{name: string, type: string, enum_values: array<int, string>}>  $fields
     * @param  array<int, string>  $requiredColumns
     */
    private function newResourceMethods(string $feature, string $model, string $request, string $resource, string $parameter, array $fields, array $requiredColumns): string
    {
        $modelClass = $model;
        $requestClass = $request;
        $resourceClass = $resource;
        $variable = '$'.$parameter;
        $updateRules = $this->validationRules($fields, $requiredColumns, false, true);

        return implode("\n\n", [
            "    public function index(): \\Illuminate\\Http\\JsonResponse\n    {\n        \$records = {$modelClass}::query()->get();\n\n        return \$this->successResponse('Data {$feature} berhasil diambil.', {$resourceClass}::collection(\$records)->collection);\n    }",
            "    public function store({$requestClass} \$request): \\Illuminate\\Http\\JsonResponse\n    {\n        \$record = {$modelClass}::create(\$request->validated());\n\n        return \$this->successResponse('Data {$feature} berhasil dibuat.', new {$resourceClass}(\$record), 201);\n    }",
            "    public function show({$modelClass} {$variable}): \\Illuminate\\Http\\JsonResponse\n    {\n        return \$this->successResponse('Data {$feature} berhasil diambil.', new {$resourceClass}({$variable}));\n    }",
            "    public function update(\\Illuminate\\Http\\Request \$request, {$modelClass} {$variable}): \\Illuminate\\Http\\JsonResponse\n    {\n        \$validated = \$request->validate([\n{$updateRules}\n        ]);\n        {$variable}->update(\$validated);\n\n        return \$this->successResponse('Data {$feature} berhasil diperbarui.', new {$resourceClass}({$variable}));\n    }",
            "    public function destroy({$modelClass} {$variable}): \\Illuminate\\Http\\JsonResponse\n    {\n        {$variable}->delete();\n\n        return \$this->successResponse('Data {$feature} berhasil dihapus.', []);\n    }",
        ]);
    }

    private function existingLoginMethod(string $method, string $model, string $request, string $resource): string
    {
        return $this->render('existing-method.stub', [
            'method' => $method,
            'signature' => '\\App\\Http\\Requests\\'.$request.' $request',
            'body' => "        \$credentials = \$request->validated();\n        \$user = \\App\\Models\\{$model}::query()->where('email', \$credentials['email'])->first();\n\n        if (! \$user || ! \\Illuminate\\Support\\Facades\\Hash::check(\$credentials['password'], \$user->password)) {\n            return \$this->errorResponse('Email atau password tidak valid.', [], 401);\n        }\n\n        return \$this->successResponse('Login berhasil.', [\n            'token' => \$user->createToken('api-token')->plainTextToken,\n            'user' => new \\App\\Http\\Resources\\{$resource}(\$user),\n        ]);",
        ]);
    }

    private function rootPath(): string
    {
        return rtrim($this->basePath ?? base_path(), '/');
    }

    private function tagGeneratedMethod(string $feature, string $method, string $source): string
    {
        return "    // make:fitur-api:method: {$feature}::{$method}\n".$source;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function readFeatureManifest(): array
    {
        $path = $this->rootPath().'/storage/app/fitur-api-manifest.json';

        if (! File::exists($path)) {
            return [];
        }

        $manifest = json_decode(File::get($path), true);

        return is_array($manifest['features'] ?? null) ? $manifest['features'] : [];
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function rememberGeneratedFeature(string $feature, array $record): void
    {
        $manifest = $this->readFeatureManifest();
        $manifest[$feature] = $record;
        $this->writeFeatureManifest($manifest);
    }

    /**
     * @param  array<string, array<string, mixed>>  $features
     */
    private function writeFeatureManifest(array $features): void
    {
        $path = $this->rootPath().'/storage/app/fitur-api-manifest.json';

        if ($features === []) {
            File::delete($path);

            return;
        }

        File::ensureDirectoryExists(dirname($path));
        File::put($path, json_encode(['features' => $features], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function featureHasArtifacts(string $feature, array $record): bool
    {
        $root = $this->rootPath();

        foreach ($record['created_paths'] ?? [] as $path) {
            if (is_string($path) && $this->isSafeRelativePath($path) && File::exists($root.'/'.$path)) {
                return true;
            }
        }

        $modelPath = $record['model_path'] ?? 'app/Models/'.$feature.'M.php';

        return (is_string($modelPath) && $modelPath !== '' && File::exists($root.'/'.$modelPath))
            || File::exists($root.'/app/Http/Requests/'.$feature.'Request.php')
            || File::exists($root.'/app/Http/Resources/'.$feature.'Resource.php')
            || (is_string($record['table_name'] ?? null) && $record['table_name'] !== '');
    }

    /**
     * @return array{0: string, 1: string, 2: bool}
     */
    private function removeFeatureRouteBlock(string $routes, string $feature): array
    {
        $pattern = '/^\/\/ make:fitur-api: '.preg_quote($feature, '/').'\s*\R/m';

        if (! preg_match($pattern, $routes, $marker, PREG_OFFSET_CAPTURE)) {
            return [$routes, '', false];
        }

        $markerStart = $marker[0][1];
        $contentStart = $markerStart + strlen($marker[0][0]);
        $suffix = substr($routes, $contentStart);
        $lines = explode("\n", $suffix);
        $position = 0;
        $firstLine = null;

        foreach ($lines as $line) {
            if (trim($line) !== '') {
                $firstLine = $line;

                break;
            }

            $position += strlen($line) + 1;
        }

        if ($firstLine === null) {
            return [substr($routes, 0, $markerStart), '', true];
        }

        $blockStart = $position;

        if (str_contains($firstLine, '->group(')) {
            $endPosition = $blockStart;
            $blockEnd = null;

            foreach (array_slice($lines, array_search($firstLine, $lines, true)) as $line) {
                $lineLength = strlen($line) + 1;

                if (preg_match('/^\s*\}\);\s*$/', $line)) {
                    $blockEnd = $endPosition + $lineLength;

                    break;
                }

                $endPosition += $lineLength;
            }

            if ($blockEnd === null) {
                return [$routes, '', false];
            }
        } else {
            $lineLength = strlen($firstLine) + 1;
            $semicolon = strpos($firstLine, ';');

            if ($semicolon !== false) {
                $lineLength = $semicolon + 1;

                if (($suffix[$blockStart + $lineLength] ?? '') === "\n") {
                    $lineLength++;
                }
            }

            $blockEnd = $blockStart + $lineLength;
        }

        $block = substr($suffix, $blockStart, $blockEnd - $blockStart);
        $routes = substr($routes, 0, $markerStart).substr($routes, $contentStart + $blockEnd);
        $routes = preg_replace('/\n{3,}/', "\n\n", $routes) ?? $routes;
        $routes = rtrim($routes)."\n";

        return [$routes, $block, true];
    }

    private function removeUnusedRouteImports(string $routes): string
    {
        if (preg_match_all('/^use\s+([^;]+);\s*\R?/m', $routes, $matches, PREG_OFFSET_CAPTURE)) {
            foreach (array_reverse($matches[0], true) as $index => [$line, $offset]) {
                $import = trim($matches[1][$index][0]);
                $parts = preg_split('/\s+as\s+/i', $import);
                $class = ltrim($parts[0], '\\');
                $alias = $parts[1] ?? substr($class, strrpos($class, '\\') + 1);
                $isController = str_starts_with($class, 'App\\Http\\Controllers\\Api\\');
                $isRoute = $class === 'Illuminate\\Support\\Facades\\Route';

                if ((! $isController && ! $isRoute) || preg_match('/\b'.preg_quote($alias, '/').'\b/', substr_replace($routes, '', $offset, strlen($line)))) {
                    continue;
                }

                $routes = substr_replace($routes, '', $offset, strlen($line));
            }
        }

        return preg_replace('/\n{3,}/', "\n\n", $routes) ?? $routes;
    }

    private function controllerReferencedInRoutes(string $routes, string $controllerPath): bool
    {
        $absolutePath = $this->rootPath().'/'.$controllerPath;

        if (! File::exists($absolutePath)) {
            return false;
        }

        $class = $this->methodInjector()->className(File::get($absolutePath));

        if ($class === null) {
            return false;
        }

        $alias = substr($class, strrpos($class, '\\') + 1);

        if (preg_match('/^use\s+'.preg_quote($class, '/').'(?:\s+as\s+([A-Za-z_][A-Za-z0-9_]*))?\s*;/m', $routes, $matches)) {
            $alias = $matches[1] ?? $alias;
        }

        return preg_match('/\b'.preg_quote($alias, '/').'\s*::/', $routes) === 1;
    }

    /**
     * @param  array<int, string>  $deletedPaths
     * @return array<int, string>
     */
    private function removeLegacyFeatureControllerMethods(string $feature, string $routeBlock, string $originalRoutes, string $remainingRoutes, array $deletedPaths): array
    {
        preg_match_all('/([A-Za-z_][A-Za-z0-9_]*)::class\s*,\s*[\'\"]([A-Za-z_][A-Za-z0-9_]*)[\'\"]/', $routeBlock, $matches, PREG_SET_ORDER);
        $methodsByController = [];

        foreach ($matches as [$match, $alias, $method]) {
            if (preg_match('/\b'.preg_quote($alias, '/').'::class\s*,\s*[\'\"]'.preg_quote($method, '/').'[\'\"]/', $remainingRoutes)) {
                continue;
            }

            $path = $this->controllerPathFromRouteAlias($alias, $originalRoutes);

            if ($path !== null && ! in_array($path, $deletedPaths, true)) {
                $methodsByController[$path][] = $method;
            }
        }

        $updated = [];

        foreach ($methodsByController as $path => $methods) {
            $absolutePath = $this->rootPath().'/'.$path;

            if (! File::exists($absolutePath)) {
                continue;
            }

            $source = File::get($absolutePath);
            $cleaned = $this->methodInjector()->removeMethods($source, $feature, array_values(array_unique($methods)));

            if ($cleaned !== $source) {
                File::put($absolutePath, $cleaned);
                $updated[] = $path;
            }
        }

        return $updated;
    }

    private function controllerPathFromRouteAlias(string $alias, string $routes): ?string
    {
        if (preg_match_all('/^use\s+App\\\\Http\\\\Controllers\\\\Api\\\\([A-Za-z0-9_\\\\]+)(?:\s+as\s+([A-Za-z_][A-Za-z0-9_]*))?\s*;/m', $routes, $imports, PREG_SET_ORDER)) {
            foreach ($imports as $import) {
                $classPath = $import[1];
                $importAlias = $import[2] ?? substr($classPath, strrpos($classPath, '\\') + 1);

                if ($importAlias === $alias) {
                    return 'app/Http/Controllers/Api/'.str_replace('\\', '/', $classPath).'.php';
                }
            }
        }

        return $this->isSafeRelativePath('app/Http/Controllers/Api/'.$alias.'.php')
            ? 'app/Http/Controllers/Api/'.$alias.'.php'
            : null;
    }

    private function isLegacyGeneratedController(string $feature, string $controllerPath, string $routeBlock, string $routes): bool
    {
        if ($controllerPath !== 'app/Http/Controllers/Api/'.$feature.'C.php') {
            return false;
        }

        $absolutePath = $this->rootPath().'/'.$controllerPath;
        $source = File::get($absolutePath);
        $expectedClass = 'App\\Http\\Controllers\\Api\\'.$feature.'C';

        if ($this->methodInjector()->className($source) !== $expectedClass || $this->controllerReferencedInRoutes($routes, $controllerPath)) {
            return false;
        }

        preg_match_all('/::class\s*,\s*[\'\"]([A-Za-z_][A-Za-z0-9_]*)[\'\"]/', $routeBlock, $routeMethods);
        $expectedMethods = array_values(array_unique(array_map('strtolower', $routeMethods[1] ?? [])));
        $controllerMethods = array_values(array_unique(array_map('strtolower', $this->methodInjector()->methodNames($source))));

        sort($expectedMethods);
        sort($controllerMethods);

        return $expectedMethods !== [] && $expectedMethods === $controllerMethods;
    }

    /**
     * @return array<int, string>
     */
    private function legacyFeatureMigrations(string $feature): array
    {
        $directory = $this->rootPath().'/database/migrations';

        if (! File::isDirectory($directory)) {
            return [];
        }

        $tables = array_unique([Str::snake($feature), Str::plural(Str::snake($feature))]);
        $migrations = [];

        foreach (File::files($directory) as $file) {
            if (! preg_match('/^\d{4}_\d{2}_\d{2}_\d{6}_create_[a-z0-9_]+_table\.php$/', $file->getFilename())) {
                continue;
            }

            $source = File::get($file->getPathname());

            foreach ($tables as $table) {
                if (preg_match('/Schema::create\([\'\"]'.preg_quote($table, '/').'[\'\"]/', $source)) {
                    $migrations[] = 'database/migrations/'.$file->getFilename();

                    break;
                }
            }
        }

        return $migrations;
    }

    /**
     * Find the database table owned by a generated feature without assuming that every feature uses CRUD.
     *
     * @param  array<string, mixed>  $record
     */
    private function generatedFeatureTableName(string $feature, array $record): ?string
    {
        if (array_key_exists('table_name', $record)) {
            $table = $record['table_name'];

            return is_string($table) && preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $table) && strtolower($table) !== 'users'
                ? $table
                : null;
        }

        if (array_key_exists('model_path', $record) && $record['model_path'] === null) {
            return null;
        }

        $root = $this->rootPath();
        $modelPath = $record['model_path'] ?? 'app/Models/'.$feature.'M.php';

        if ($modelPath === 'app/Models/User.php') {
            return null;
        }

        if (is_string($modelPath) && $this->isSafeRelativePath($modelPath) && File::exists($root.'/'.$modelPath)) {
            $model = File::get($root.'/'.$modelPath);

            if (preg_match('/protected\s+\$table\s*=\s*[\'"]([A-Za-z][A-Za-z0-9_]*)[\'"]\s*;/', $model, $matches)
                && strtolower($matches[1]) !== 'users') {
                return $matches[1];
            }
        }

        $migrationPaths = array_values(array_filter(
            $record['created_paths'] ?? [],
            fn (mixed $path): bool => is_string($path) && str_starts_with($path, 'database/migrations/') && $this->isSafeRelativePath($path),
        ));

        if ($migrationPaths === []) {
            $migrationPaths = $this->legacyFeatureMigrations($feature);
        }

        foreach ($migrationPaths as $path) {
            if (! File::exists($root.'/'.$path)) {
                continue;
            }

            $migration = File::get($root.'/'.$path);

            if (preg_match('/Schema::create\(\s*[\'"]([A-Za-z][A-Za-z0-9_]*)[\'"]/', $migration, $matches)
                && strtolower($matches[1]) !== 'users') {
                return $matches[1];
            }
        }

        return null;
    }

    private function isSafeRelativePath(string $path): bool
    {
        $path = str_replace('\\', '/', $path);

        return $path !== '' && ! str_starts_with($path, '/') && ! in_array('..', explode('/', $path), true);
    }

    private function methodInjector(): ControllerMethodInjector
    {
        return $this->methodInjector ?? new ControllerMethodInjector;
    }
}
