<?php
declare(strict_types=1);

/**
 * 多应用务实隔离测试（零外部依赖）
 * 运行：php8 tests/run.php MultiAppIsolationTest
 *
 * 覆盖：
 *  - 应用开关（apps.<name>.enable=false）
 *  - 应用级配置覆盖（app/<应用>/config/*.php）与请求后复位
 *  - 应用独立路由文件（app/<应用>/Routes/routes.php）与独立缓存
 *  - 应用级中间件（显式路由 + 约定路由）
 *  - 应用级异常处理器（app/<应用>/Exceptions/Handler.php）
 *  - 域名绑定（appByDomain，精确 + 通配）
 *  - 自定义 URL 前缀
 */

require_once __DIR__ . '/bootstrap.php';

use Mtphp\App;
use Mtphp\Config;
use Mtphp\Http\Request;
use Mtphp\Http\Response;
use Mtphp\Router;
use Mtphp\Testing\Assert;
use Mtphp\Testing\TestCase;
use Mtphp\Routing\ControllerResolver;
use Mtphp\View\Template;

class MultiAppIsolationTest extends TestCase
{
    private string $root = '';
    private static int $seq = 0;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__) . '/runtime/multiapp_test_' . (++self::$seq) . '_' . getmypid();
        mkdir($this->root . '/config', 0755, true);
        mkdir($this->root . '/app/Routes', 0755, true);
        mkdir($this->root . '/app/Views', 0755, true);
        mkdir($this->root . '/runtime/cache', 0755, true);

        // 全局配置
        file_put_contents($this->root . '/config/app.php', "<?php return ['name' => 'global', 'debug' => false, 'timezone' => 'Asia/Shanghai'];\n");
        file_put_contents($this->root . '/config/route.php', "<?php return ['cache' => false, 'multi_app' => ['enabled' => true, 'apps' => []]];\n");

        ControllerResolver::flushIndex();
        Template::setCurrentApp(null);
        Template::resetPaths();
    }

    protected function tearDown(): void
    {
        ControllerResolver::flushIndex();
        Template::setCurrentApp(null);
        Template::resetPaths();
        $this->rmrf($this->root);
    }

    private function rmrf(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $dir . '/' . $item;
            is_dir($full) ? $this->rmrf($full) : @unlink($full);
        }
        @rmdir($dir);
    }

    private function resolver(array $apps = [], array $extra = []): ControllerResolver
    {
        return new ControllerResolver($this->root, array_merge([
            'enabled'            => true,
            'app_dir'            => 'app',
            'namespace'          => 'App',
            'controller_dir'     => 'Controllers',
            'controller_suffix'  => 'Controller',
            'default_action'     => 'index',
            'default_controller' => 'Index',
            'apps'               => $apps,
            'exclude'            => [],
            'middleware'         => [],
        ], $extra));
    }

    // ------------------------------------------------------------------
    // 应用开关 / 元数据 / 域名 / 前缀
    // ------------------------------------------------------------------

    public function testAppEnableToggle(): void
    {
        mkdir($this->root . '/app/Admin/Controllers', 0755, true);
        $r = $this->resolver(['admin' => ['dir' => 'Admin', 'enable' => false]]);
        Assert::assertFalse($r->appEnabled('Admin'), '显式禁用的应用不可启用');
        Assert::assertSame([], $r->apps(), '禁用应用不纳入应用列表');
        Assert::assertNull($r->resolve('/admin/user'), '禁用应用的约定路由不应命中');

        $r2 = $this->resolver(['admin' => ['dir' => 'Admin', 'enable' => true]]);
        Assert::assertTrue($r2->appEnabled('Admin'));
    }

    public function testDomainBindingExactAndWildcard(): void
    {
        $r = $this->resolver([
            'admin' => ['dir' => 'Admin', 'domain' => 'admin.example.com'],
            'api'   => ['dir' => 'Api', 'domain' => '*.api.example.com'],
        ]);
        Assert::assertSame('Admin', $r->appByDomain('ADMIN.example.com:8080'), '精确域名忽略大小写与端口');
        Assert::assertSame('Api', $r->appByDomain('v1.api.example.com'), '通配域名命中子域');
        Assert::assertNull($r->appByDomain('other.example.com'), '未绑定域名返回 null');
        Assert::assertSame(['admin' => 'admin.example.com', 'api' => '*.api.example.com'], $r->domainMap());
    }

    public function testCustomPrefixAndAppMeta(): void
    {
        mkdir($this->root . '/app/Admin/Controllers', 0755, true);
        $ctrl = $this->root . '/app/Admin/Controllers/UserController.php';
        file_put_contents($ctrl, "<?php namespace App\\Admin\\Controllers; class UserController { public function index(): string { return 'ok'; } }\n");
        require_once $ctrl;

        $r = $this->resolver([
            'backend' => ['dir' => 'Admin', 'prefix' => 'manage', 'domain' => 'm.example.com',
                          'middleware' => ['AdminAuth'], 'exception_handler' => 'App\\Admin\\Exceptions\\Handler'],
        ]);
        $meta = $r->appMeta('Admin');
        Assert::assertSame('manage', $meta['prefix'], '自定义前缀被归一化');
        Assert::assertSame('m.example.com', $meta['domain']);
        Assert::assertSame(['AdminAuth'], $r->appMiddlewares('Admin'), '应用级中间件可从 apps 声明读取');
        Assert::assertSame('App\\Admin\\Exceptions\\Handler', $meta['exception_handler']);

        // /manage/... 前缀可命中 Admin 应用
        $hit = $r->resolve('/manage/user');
        Assert::assertNotNull($hit, '自定义前缀 /manage 应命中应用');
        Assert::assertSame('Admin', $hit['app']);
    }

    // ------------------------------------------------------------------
    // 应用级配置覆盖与复位
    // ------------------------------------------------------------------

    public function testConfigOverlayAndRestore(): void
    {
        mkdir($this->root . '/app/Admin/config', 0755, true);
        file_put_contents($this->root . '/app/Admin/config/app.php',
            "<?php return ['name' => 'admin', 'extra' => 'yes'];\n");

        $config = new Config($this->root . '/config');
        Assert::assertSame('global', $config->get('app.name'));
        $snap = $config->snapshot();

        $config->overlay($this->root . '/app/Admin/config');
        Assert::assertSame('admin', $config->get('app.name'), '应用级配置覆盖同名键');
        Assert::assertSame('yes', $config->get('app.extra'), '应用级新增键生效');
        Assert::assertSame('Asia/Shanghai', $config->get('app.timezone'), '未覆盖的全局键保留');

        $config->restore($snap);
        Assert::assertSame('global', $config->get('app.name'), '复位后恢复全局值');
        Assert::assertNull($config->get('app.extra'), '复位后应用级新增键消失');
    }

    // ------------------------------------------------------------------
    // 应用独立路由 + 独立缓存 + 应用级配置/中间件/异常处理
    // ------------------------------------------------------------------

    public function testAppRoutesWithPrefixAndContext(): void
    {
        // 应用独立路由文件 + 应用级配置 + 中间件 + 异常处理器
        mkdir($this->root . '/app/Admin/Routes', 0755, true);
        mkdir($this->root . '/app/Admin/config', 0755, true);
        mkdir($this->root . '/app/Admin/Exceptions', 0755, true);

        file_put_contents($this->root . '/config/route.php',
            "<?php return ['cache' => false, 'multi_app' => ['enabled' => true, 'apps' => [\n" .
            "  'admin' => ['dir' => 'Admin', 'domain' => 'admin.example.com'],\n" .
            "]]];\n");
        file_put_contents($this->root . '/app/Admin/config/app.php',
            "<?php return ['name' => 'admin-app'];\n");
        file_put_contents($this->root . '/app/Admin/Routes/routes.php',
            "<?php\nuse Mtphp\\Route;\nuse Mtphp\\Http\\Request;\nuse Mtphp\\Http\\Response;\n" .
            "Route::get('/whoami', function (Request \$r) {\n" .
            "  return new Response(config('app.name') . '|' . \\Mtphp\\View\\Template::currentApp());\n" .
            "});\n");
        file_put_contents($this->root . '/app/Admin/Exceptions/Handler.php',
            "<?php\nnamespace App\\Admin\\Exceptions;\nuse Mtphp\\Http\\Request;\nuse Mtphp\\Http\\Response;\n" .
            "class Handler { public function render(\\Throwable \$e, Request \$r): Response {\n" .
            "  return new Response('ADMIN-ERR:' . \$e->getMessage(), 418);\n" .
            "} }\n");
        require_once $this->root . '/app/Admin/Exceptions/Handler.php';

        $app = new App($this->root);

        // 1) 显式应用路由自动加 /admin 前缀，且带回应用上下文
        $resp = $app->handleRequest($this->makeRequest('/admin/whoami'));
        Assert::assertSame('admin-app|Admin', $resp->getBody(), '应用路由命中并叠加应用配置与视图上下文');

        // 2) 视图/配置请求后复位：默认应用看不到 admin 配置
        $app2 = new App($this->root);
        $ref  = new \ReflectionProperty($app2, 'config');
        $ref->setAccessible(true);
        Assert::assertSame('global', $ref->getValue($app2)->get('app.name'), '新请求全局配置未被污染');

        // 3) 域名绑定：Host 命中 admin 时，/whoami 等价于 /admin/whoami
        $resp2 = $app2->handleRequest($this->makeRequest('/whoami', 'admin.example.com'));
        Assert::assertSame('admin-app|Admin', $resp2->getBody(), '域名绑定自动前置应用前缀');

        // 4) 应用级异常处理器：应用内抛异常走自定义 Handler
        $resp3 = $app2->handleRequest($this->makeRequest('/admin/boom'));
        // /admin/boom 未命中显式路由 → 约定式也无控制器 → 404（HttpException）
        // 但应用级 Handler 会接管，返回 418 + ADMIN-ERR 前缀
        Assert::assertSame(418, $resp3->getStatus(), '应用级异常处理器接管异常渲染');
        Assert::assertContains((string) $resp3->getBody(), 'ADMIN-ERR:', '应用级 Handler 输出生效');
    }

    public function testAppRouteIndependentCache(): void
    {
        mkdir($this->root . '/app/Admin/Routes', 0755, true);
        mkdir($this->root . '/app/Admin/Controllers', 0755, true);
        $ctrl = $this->root . '/app/Admin/Controllers/CachedController.php';
        file_put_contents($ctrl,
            "<?php namespace App\\Admin\\Controllers; class CachedController { public function index(): string { return 'admin-cached'; } }\n");
        require_once $ctrl;
        file_put_contents($this->root . '/app/Admin/Routes/routes.php',
            "<?php\nuse Mtphp\\Route;\nRoute::get('/cached', 'App\\\\Admin\\\\Controllers\\\\CachedController@index');\n");
        file_put_contents($this->root . '/config/route.php',
            "<?php return ['cache' => true, 'cache_file' => 'runtime/cache/routes.php',\n" .
            " 'multi_app' => ['enabled' => true, 'apps' => ['admin' => ['dir' => 'Admin']]]];\n");

        new App($this->root);
        $cacheFile = $this->root . '/runtime/cache/routes_admin.php';
        Assert::assertTrue(is_file($cacheFile), '应用生成独立路由缓存文件');
        $cached = (array) require $cacheFile;
        Assert::assertSame(1, count($cached['GET'] ?? []), '独立缓存仅含该应用路由');
        Assert::assertSame('Admin', $cached['GET'][0]['app'], '缓存记录所属应用');

        // 二次引导从缓存导入，路由仍可用
        $app2 = new App($this->root);
        $resp = $app2->handleRequest($this->makeRequest('/admin/cached'));
        Assert::assertSame('admin-cached', $resp->getBody(), '从独立缓存恢复的路由可用');
    }

    private function makeRequest(string $path, string $host = 'localhost'): Request
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI']    = $path;
        $_SERVER['HTTP_HOST']      = $host;
        $_GET  = [];
        $_POST = [];
        $_SERVER['HTTP_ACCEPT'] = 'text/html';
        return Request::capture();
    }
}
