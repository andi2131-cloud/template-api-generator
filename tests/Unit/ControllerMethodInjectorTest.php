<?php

use App\Support\ControllerMethodInjector;

test('controller method injection preserves existing methods and class structure', function () {
    $source = <<<'PHP'
<?php

namespace App\Http\Controllers\Api;

class AuthC
{
    public function existing(): string
    {
        return '}';
    }
}
PHP;

    $updated = (new ControllerMethodInjector)->inject($source, [
        'newEndpoint' => <<<'PHP'
    public function newEndpoint(): string
    {
        return 'new';
    }
PHP,
    ]);

    expect($updated)
        ->toContain('public function existing(): string')
        ->toContain("return '}';")
        ->toContain('public function newEndpoint(): string')
        ->and(substr_count($updated, 'public function existing()'))->toBe(1)
        ->and((new ControllerMethodInjector)->className($updated))->toBe('App\\Http\\Controllers\\Api\\AuthC');

    token_get_all($updated, TOKEN_PARSE);
});

test('controller method injection rejects an existing method name', function () {
    $injector = new ControllerMethodInjector;
    $source = "<?php\nclass AuthC { public function login(): void {} }";

    expect(fn () => $injector->inject($source, ['login' => 'public function login(): void {}']))
        ->toThrow(InvalidArgumentException::class);
});
