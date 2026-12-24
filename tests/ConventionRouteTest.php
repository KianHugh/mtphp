<?php
declare(strict_types=1);

/**
 * 多应用 / 多级控制器（约定式路由）测试（零外部依赖）
 * 运行：php8 tests/run.php ConventionRouteTest
 *
 * 覆盖：
 *  - 约定式路由把 URL 映射到控制器（多应用 + 多级控制器）
 *  - 多种 URL 形态：省略动作、点号层级、额外路径段绑定为参数
 *  - 默认应用（app/Controllers）与应用列表识别
 *  - 应用级中间件
 *  - Router 兜底：显式路由未命中时回退约定式路由
 *  - 多应用视图隔离（app/<应用名>/Views 优先于 app/Views）
 */

require_once __DIR__ . '/bootstrap.php';

use Mtphp\Config;
use Mtphp\Router;
use Mtphp\Testing\Assert;
use Mtphp\Testing\TestCase;
use Mtphp\Routing\ControllerResolver;
use Mtphp\View\Template;

class ConventionRouteTest extends TestCase
{
    /** 临时应用根目录 */
    private string $root = '';

    /** 视图目录 / 编译缓存目录 */
    private string $views = '';
    private string $cache = '';

    /** 本次用例使用的命名空间根（每个用例唯一，避免类重复声明） */
    private string $ns = '';

    /** 用例序号 */
    private static int $seq = 0;

    protected function setUp(): void
    {
        $base = dirname(__DIR__) . '/runtime/conv_test_' . (++self::$seq) . '_' . getmypid();
        $this->root  = $base;
        $this->views = $base . '/app/Views';
        $this->cache = $base . '/cache';

        mkdir($this->views, 0755, true);
        mkdir($this->cache, 0755, true);

        $this->ns = 'Fixtures\\Conv' . self::$seq;

        // 应用目录：Api（多应用） + Controllers（默认应用）
        mkdir($this->root . '/app/Api/Controllers/Order', 0755, true);
        mkdir($this->root . '/app/Controllers', 0755, true);
        mkdir($this->root . '/app/Models', 0755, true);

        $this->writeController(
            'app/Api/Controllers/UserController.php',
            $this->ns . '\\Api\\Controllers',
            'UserController',
            ['index', 'show($id)', 'profile']
        );
        $this->writeController(
            'app/Api/Controllers/Order/RefundController.php',
            $this->ns . '\\Api\\Controllers\\Order',
            'RefundController',
            ['index', 'list']
        );
        $this->writeController(
            'app/Controllers/HomeController.php',
            $this->ns . '\\Controllers',
            'HomeController',
            ['index']
        );
        $this->writeController(
            'app/Controllers/IndexController.php',
            $this->ns . '\\Controllers',
            'IndexController',
            ['index']
        );

        ControllerResolver::flushIndex();
    }

    protected function tearDown(): void
    {
        Template::setCurrentApp(null);
        Template::resetPaths();
        ControllerResolver::flushIndex();
        $this->rmrf($this->root);
    }

    // ------------------------------------------------------------------
    // 内部助手
    // ------------------------------------------------------------------

    /**
     * 写一个控制器文件并载入（使 class_exists 可用）
     *
     * @param list<string> $methods 方法名；带参数的方法写成 "show($id)"
     */
    private function writeController(string $relPath, string $namespace, string $class, array $methods): void
    {
        $body = '';
        foreach ($methods as $m) {
            $sig  = str_contains($m, '(') ? $m : $m . '()';
            $body .= "    public function {$sig}: string { return '{$class}::{$m}'; }\n";
        }

        $code = "<?php\nnamespace {$namespace};\n\nclass {$class}\n{\n{$body}}\n";
        file_put_contents($this->root . '/' . $relPath, $code);
        require_once $this->root . '/' . $relPath;
    }

    /**
     * 构造解析器
     */
    private function resolver(array $config = []): ControllerResolver
    {
        return new ControllerResolver($this->root, array_merge([
            'enabled'           => true,
            'app_dir'           => 'app',
            'namespace'         => $this->ns,
            'controller_dir'    => 'Controllers',
            'controller_suffix' => 'Controller',
            'default_action'    => 'index',
            'default_controller' => 'Index',
            'apps'              => [],
            'exclude'           => [],
            'middleware'        => [],
        ], $config));
    }

    private function rmrf(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $dir . '/' . $item;
            if (is_dir($full)) {
                $this->rmrf($full);
            } else {
                @unlink($full);
            }
        }
        @rmdir($dir);
    }

    // ------------------------------------------------------------------
    // URL → 控制器映射
    // ------------------------------------------------------------------

    public function testMultiAppControllerMapping(): void
    {
        $resolver = $this->resolver();

        $hit = $resolver->resolve('/api/user');
        Assert::assertNotNull($hit);
        Assert::assertSame($this->ns . '\\Api\\Controllers\\UserController@index', $hit['action']);
        Assert::assertSame('Api', $hit['app']);

        $hit2 = $resolver->resolve('/api/user/index');
        Assert::assertSame($this->ns . '\\Api\\Controllers\\UserController@index', $hit2['action']);

        $hit3 = $resolver->resolve('/api/user/profile');
        Assert::assertSame($this->ns . '\\Api\\Controllers\\UserController@profile', $hit3['action']);
    }

    public function testMultiLevelControllerMapping(): void
    {
        $resolver = $this->resolver();

        // 多级控制器：order/refund → Order\RefundController
        $hit = $resolver->resolve('/api/order/refund/list');
        Assert::assertNotNull($hit);
        Assert::assertSame($this->ns . '\\Api\\Controllers\\Order\\RefundController@list', $hit['action']);
        Assert::assertSame('Api', $hit['app']);

        // 点号写法等价
        $hit2 = $resolver->resolve('/api/order.refund/list');
        Assert::assertSame($this->ns . '\\Api\\Controllers\\Order\\RefundController@list', $hit2['action']);

        // 动作省略 → 默认动作
        $hit3 = $resolver->resolve('/api/order/refund');
        Assert::assertSame($this->ns . '\\Api\\Controllers\\Order\\RefundController@index', $hit3['action']);
    }

    public function testDefaultAppMapping(): void
    {
        $resolver = $this->resolver();

        $hit = $resolver->resolve('/home');
        Assert::assertNotNull($hit);
        Assert::assertSame($this->ns . '\\Controllers\\HomeController@index', $hit['action']);
        Assert::assertNull($hit['app']);

        // 根路径 → 默认应用的默认控制器
        $root = $resolver->resolve('/');
        Assert::assertNotNull($root);
        Assert::assertSame($this->ns . '\\Controllers\\IndexController@index', $root['action']);
    }

    public function testExtraSegmentsBindToScalarParams(): void
    {
        $resolver = $this->resolver();

        $hit = $resolver->resolve('/api/user/show/42');
        Assert::assertNotNull($hit);
        Assert::assertSame($this->ns . '\\Api\\Controllers\\UserController@show', $hit['action']);
        Assert::assertSame(['id' => '42'], $hit['params']);

        // 没有额外段 → 无参数
        $hit2 = $resolver->resolve('/api/user/show');
        Assert::assertSame([], $hit2['params']);
    }

    public function testUnmatchedPathReturnsNull(): void
    {
        $resolver = $this->resolver();

        // 控制器不存在
        Assert::assertNull($resolver->resolve('/api/nothing'));
        // 动作不存在
        Assert::assertNull($resolver->resolve('/api/user/nope'));
        // 应用不存在
        Assert::assertNull($resolver->resolve('/nosuchapp/user'));
    }

    public function testAppsDetectionIgnoresReservedDirs(): void
    {
        $resolver = $this->resolver();

        $apps = $resolver->apps();
        // app/Models 是保留目录（默认应用自身的子目录），不算独立应用
        Assert::assertTrue(in_array('Api', $apps, true));
        Assert::assertFalse(in_array('Models', $apps, true));
        Assert::assertFalse(in_array('Controllers', $apps, true));
    }

    public function testAppMiddlewareApplied(): void
    {
        $resolver = $this->resolver([
            'middleware' => ['Api' => ['App\\Api\\Middleware\\AuthMiddleware']],
        ]);

        $hit = $resolver->resolve('/api/user');
        Assert::assertSame(['App\\Api\\Middleware\\AuthMiddleware'], $hit['middleware']);

        // 默认应用不带应用级中间件
        $home = $resolver->resolve('/home');
        Assert::assertSame([], $home['middleware']);
    }

    public function testExplicitAppsConfigCanOverrideDirectoryName(): void
    {
        // 配置里声明的应用目录名可以与实际目录名不同
        $resolver = $this->resolver([
            'apps' => ['backend' => ['dir' => 'Api']],
        ]);

        $hit = $resolver->resolve('/backend/user');
        Assert::assertNotNull($hit);
        Assert::assertSame($this->ns . '\\Api\\Controllers\\UserController@index', $hit['action']);
        Assert::assertSame('Api', $hit['app']);
    }

    public function testDisabledResolverReturnsNothing(): void
    {
        $resolver = $this->resolver(['enabled' => false]);
        Assert::assertFalse($resolver->enabled());
    }

    // ------------------------------------------------------------------
    // Router 兜底
    // ------------------------------------------------------------------

    public function testRouterFallsBackToConventionWhenExplicitRouteMisses(): void
    {
        $router = new Router(new Config($this->root . '/config'), $this->root);
        $router->setResolver($this->resolver());

        // 显式路由命中 → 优先使用
        $router->get('/api/user', 'SomeController@index');
        $explicit = $router->dispatch('GET', '/api/user');
        Assert::assertSame('SomeController@index', $explicit['action']);
        Assert::assertNull($explicit['app']);

        // 显式路由未命中 → 回退约定式路由
        $fallback = $router->dispatch('GET', '/api/order/refund/list');
        Assert::assertNotNull($fallback);
        Assert::assertSame($this->ns . '\\Api\\Controllers\\Order\\RefundController@list', $fallback['action']);
        Assert::assertSame('Api', $fallback['app']);
    }

    public function testRouterWithoutResolverReturnsNull(): void
    {
        $router = new Router(new Config($this->root . '/config'), $this->root);

        Assert::assertNull($router->dispatch('GET', '/api/user'));
    }

    // ------------------------------------------------------------------
    // 多应用视图隔离
    // ------------------------------------------------------------------

    public function testMultiAppViewIsolation(): void
    {
        Template::setPaths($this->views, $this->cache);

        // 默认应用视图
        file_put_contents($this->views . '/hello.tpl', 'default:{{ $name }}');
        // Api 应用视图（同名模板，内容不同）
        mkdir($this->root . '/app/Api/Views', 0755, true);
        file_put_contents($this->root . '/app/Api/Views/hello.tpl', 'api:{{ $name }}');

        Template::setCurrentApp(null);
        Assert::assertContains(Template::renderRaw('hello', ['name' => 'x']), 'default:x');

        Template::setCurrentApp('Api');
        Assert::assertContains(Template::renderRaw('hello', ['name' => 'x']), 'api:x');

        // 复位后回到默认应用
        Template::setCurrentApp(null);
        Assert::assertContains(Template::renderRaw('hello', ['name' => 'x']), 'default:x');
    }

    public function testMultiAppViewFallsBackToDefaultAppViews(): void
    {
        Template::setPaths($this->views, $this->cache);

        // 只有默认应用有该模板
        file_put_contents($this->views . '/only.tpl', 'default-only');

        Template::setCurrentApp('Api');
        Assert::assertContains(Template::renderRaw('only', []), 'default-only');
    }

    public function testMultiAppViewCacheIsSeparated(): void
    {
        Template::setPaths($this->views, $this->cache);

        file_put_contents($this->views . '/page.tpl', 'default');
        mkdir($this->root . '/app/Api/Views', 0755, true);
        file_put_contents($this->root . '/app/Api/Views/page.tpl', 'api');

        Template::setCurrentApp(null);
        Assert::assertContains(Template::renderRaw('page', []), 'default');

        Template::setCurrentApp('Api');
        Assert::assertContains(Template::renderRaw('page', []), 'api');
    }
}
