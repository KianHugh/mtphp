<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Routing;

/**
 * 约定式控制器解析器（多应用 + 多级控制器）
 *
 * 当显式路由（Route::get(...) 等）未命中时，由本解析器按「约定」把 URL 映射到控制器：
 *
 *   URL 结构：  /{应用}/{控制器路径}/{动作}[/{额外段}...]
 *
 *   应用       —— app/ 下的独立应用目录（如 app/Api），可省略（走默认应用）
 *   控制器路径 —— 可为多级（order/refund → 控制器类 Order\RefundController）
 *   动作       —— 控制器方法名，缺省为 index
 *
 * 目录与命名空间约定：
 *   app/Api/Controllers/UserController.php       → App\Api\Controllers\UserController
 *   app/Api/Controllers/Order/RefundController.php → App\Api\Controllers\Order\RefundController
 *   app/Controllers/HomeController.php            → App\Controllers\HomeController（默认应用）
 *
 * 解析采用「存在性探测」而非固定切分，因此能同时兼容多种写法：
 *   /api/user/index          → App\Api\Controllers\UserController@index
 *   /api/user                → App\Api\Controllers\UserController@index（动作缺省）
 *   /api/order/refund/list   → App\Api\Controllers\Order\RefundController@list
 *   /api/order.refund/list   → 同上（点号亦可作层级分隔符）
 *
 * 候选按「控制器路径由长到短」依次探测，取第一个「控制器类存在且动作方法存在」的组合；
 * 都探测不到则返回 null（交由上层按 404 处理）。
 */
class ControllerResolver
{
    /** 默认应用的保留目录名（这些目录不算「应用模块」，而是默认应用自身的子目录） */
    protected const RESERVED_DIRS = [
        'controllers', 'models', 'views', 'routes', 'middleware',
        'seeders', 'jobs', 'commands', 'console', 'lang', 'plugins',
    ];

    protected string $root;

    /** @var array<string,mixed> multi_app 配置 */
    protected array $config;

    /** 应用目录名（小写）=> 真实目录名 */
    protected array $appMap = [];

    /** 应用目录名（小写）=> 是否已探测（避免重复 scandir） */
    protected bool $appMapLoaded = false;

    /** 应用名（小写）=> 应用声明的配置元数据（apps 项 normalize 后结果） */
    protected array $appMeta = [];

    /** 控制器类名（小写）=> 真实类名（用于大小写不敏感兜底） */
    protected static array $classIndex = [];

    public function __construct(string $root, array $config = [])
    {
        $this->root   = rtrim($root, '/\\');
        $this->config = $config;
    }

    // ------------------------------------------------------------------
    // 对外入口
    // ------------------------------------------------------------------

    /**
     * 解析 URL 为路由动作
     *
     * @return array{action:string,params:array<string,mixed>,middleware:list<string>,app:?string}|null
     */
    public function resolve(string $path): ?array
    {
        $segments = $this->splitPath($path);
        if ($segments === []) {
            // 根路径 → 默认应用的默认控制器
            return $this->build(null, [], 'index', []);
        }

        [$app, $rest] = $this->matchApp($segments);

        if ($rest === []) {
            // 只给了应用名（如 /api）→ 该应用的默认控制器
            return $this->build($app, [], 'index', []);
        }

        // 候选：控制器路径由长到短
        $m = count($rest);
        for ($j = $m - 1; $j >= 1; $j--) {
            $ctrlSegs = array_slice($rest, 0, $j);
            $action   = $rest[$j];
            $extra    = array_slice($rest, $j + 1);
            $hit      = $this->build($app, $ctrlSegs, $action, $extra);
            if ($hit !== null) {
                return $hit;
            }
        }

        // 兜底：整段作为控制器路径，动作取默认值
        return $this->build($app, $rest, $this->defaultAction(), []);
    }

    /**
     * 当前配置下是否启用约定式路由
     */
    public function enabled(): bool
    {
        return (bool) ($this->config['enabled'] ?? true);
    }

    /**
     * 已识别的应用列表（真实目录名）
     *
     * @return list<string>
     */
    public function apps(): array
    {
        $this->loadAppMap();
        $apps = [];
        foreach ($this->appMap as $real) {
            if ($this->appEnabled($real)) {
                $apps[] = $real;
            }
        }
        return array_values(array_unique($apps));
    }

    /**
     * 取某个应用的声明元数据（enable / domain / prefix / middleware / exception_handler / config_dir / routes_file 等）
     *
     * 未显式声明的应用返回归一化默认元数据；应用不存在返回 []。
     *
     * @return array<string,mixed>
     */
    public function appMeta(string $app): array
    {
        $this->loadAppMap();
        $key = strtolower($app);
        return $this->appMeta[$key] ?? [];
    }

    /**
     * 应用是否启用（apps.<name>.enable === false 为禁用；未声明默认启用）
     */
    public function appEnabled(string $app): bool
    {
        $meta = $this->appMeta($app);
        return $meta === [] || (bool) ($meta['enable'] ?? true);
    }

    /**
     * 根据请求 Host 反查绑定了该域名的应用（真实目录名）
     *
     * 支持精确域名与 *.example.com 通配（大小写不敏感，自动忽略端口）。
     * 未命中返回 null。
     */
    public function appByDomain(string $host): ?string
    {
        $this->loadAppMap();
        $host = strtolower(trim(explode(':', $host)[0]));
        if ($host === '') {
            return null;
        }
        foreach ($this->appMeta as $real => $meta) {
            $domain = strtolower(trim((string) ($meta['domain'] ?? '')));
            if ($domain === '') {
                continue;
            }
            if ($domain === $host) {
                return $meta['dir'];
            }
            if (str_starts_with($domain, '*.') && str_ends_with($host, substr($domain, 1))) {
                return $meta['dir'];
            }
        }
        return null;
    }

    /**
     * 根据 URL 首段（应用前缀）反查应用（真实目录名）
     */
    public function appByPrefix(string $prefix): ?string
    {
        $this->loadAppMap();
        $key = strtolower(trim(explode('/', trim($prefix, '/'))[0], '/'));
        if ($key === '' || !isset($this->appMap[$key])) {
            return null;
        }
        $real = $this->appMap[$key];
        return $this->appEnabled($real) ? $real : null;
    }

    /**
     * 所有声明了 domain 的应用（小写应用名 => 域名）
     *
     * @return array<string,string>
     */
    public function domainMap(): array
    {
        $this->loadAppMap();
        $map = [];
        foreach ($this->appMeta as $real => $meta) {
            if (($meta['domain'] ?? '') !== '') {
                $map[$real] = (string) $meta['domain'];
            }
        }
        return $map;
    }

    /**
     * 应用级中间件（兼容 apps.<name>.middleware 与旧的 middleware[<name>] 两种配置）
     *
     * @return list<string>
     */
    public function appMiddlewares(string $app): array
    {
        return $this->appMiddleware($app);
    }

    // ------------------------------------------------------------------
    // 内部：路径与应用
    // ------------------------------------------------------------------

    /**
     * 拆分 URL 路径为段（支持用点号表达层级）
     *
     * @return list<string>
     */
    protected function splitPath(string $path): array
    {
        $path = trim($path, '/');
        if ($path === '') {
            return [];
        }
        $segments = [];
        foreach (explode('/', $path) as $seg) {
            if ($seg === '') {
                continue;
            }
            // 段内的点号视作层级分隔符（order.refund → order / refund）
            foreach (explode('.', $seg) as $sub) {
                if ($sub !== '') {
                    $segments[] = $sub;
                }
            }
        }
        return $segments;
    }

    /**
     * 判定首段是否为应用名
     *
     * @param list<string> $segments
     * @return array{0:?string,1:list<string>} [应用名, 剩余段]
     */
    protected function matchApp(array $segments): array
    {
        $this->loadAppMap();

        $first = $segments[0] ?? '';
        $key   = strtolower($first);

        if ($key !== '' && isset($this->appMap[$key])) {
            $real = $this->appMap[$key];
            // 禁用的应用不参与约定路由解析
            if (!$this->appEnabled($real)) {
                return [null, $segments];
            }
            // 显式声明的应用优先走配置里的名称映射
            $name = $this->appMeta($real)['namespace_part'] ?? $real;
            return [$name, array_slice($segments, 1)];
        }

        return [null, $segments];
    }

    /**
     * 扫描 app/ 目录，建立「应用名（小写）=> 真实目录名」映射
     */
    protected function loadAppMap(): void
    {
        if ($this->appMapLoaded) {
            return;
        }
        $this->appMapLoaded = true;

        // 配置里显式声明的应用（可用于非标准目录名 / 自定义 URL 前缀 / 域名绑定 / 开关）
        foreach ((array) ($this->config['apps'] ?? []) as $name => $meta) {
            $name = (string) $name;
            $meta = is_array($meta) ? $meta : [];
            $real = (string) ($meta['dir'] ?? $name);
            $urlKey = strtolower((string) ($meta['prefix'] ?? $name));
            $this->appMap[$urlKey] = $real;
            $normalized = array_merge([
                'name'               => $name,
                'dir'                => $real,
                'namespace_part'     => $meta['namespace_part'] ?? $real,
                'enable'             => true,
                'domain'             => '',
                'prefix'             => $urlKey,
                'middleware'         => [],
                'exception_handler'  => '',
                'config_dir'         => 'config',
                'routes_file'        => 'Routes/routes.php',
            ], $meta, ['dir' => $real, 'prefix' => $urlKey]);
            $this->appMeta[strtolower($real)] = $normalized;
            // 命名空间片段与目录名不同时，也建立别名索引，便于按 resolve() 返回的 app 名查询
            $nsKey = strtolower((string) $normalized['namespace_part']);
            if ($nsKey !== strtolower($real)) {
                $this->appMeta[$nsKey] = $normalized;
            }
        }

        $appDir = $this->root . '/' . trim((string) ($this->config['app_dir'] ?? 'app'), '/\\');
        if (!is_dir($appDir)) {
            return;
        }

        $exclude = array_map('strtolower', (array) ($this->config['exclude'] ?? []));
        foreach (scandir($appDir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (!is_dir($appDir . '/' . $entry)) {
                continue;
            }
            $lower = strtolower($entry);
            if (in_array($lower, self::RESERVED_DIRS, true) || in_array($lower, $exclude, true)) {
                continue;
            }
            // 显式声明过的应用不覆盖；被显式禁用的应用不纳入自动扫描
            if (isset($this->appMeta[$lower]) && !($this->appMeta[$lower]['enable'] ?? true)) {
                continue;
            }
            if (!isset($this->appMap[$lower])) {
                $this->appMap[$lower] = $entry;
            }
            if (!isset($this->appMeta[$lower])) {
                $this->appMeta[$lower] = [
                    'name'              => $entry,
                    'dir'               => $entry,
                    'namespace_part'    => $entry,
                    'enable'            => true,
                    'domain'            => '',
                    'prefix'            => $lower,
                    'middleware'        => [],
                    'exception_handler' => '',
                    'config_dir'        => 'config',
                    'routes_file'       => 'Routes/routes.php',
                ];
            }
        }
    }

    // ------------------------------------------------------------------
    // 内部：控制器类解析
    // ------------------------------------------------------------------

    /**
     * 构造路由动作；控制器类或动作方法不存在时返回 null
     *
     * @param list<string> $ctrlSegs 控制器路径段
     * @param list<string> $extra    动作之后的额外路径段（作为方法参数绑定）
     */
    protected function build(?string $app, array $ctrlSegs, string $action, array $extra): ?array
    {
        $class = $this->resolveControllerClass($app, $ctrlSegs);
        if ($class === null) {
            return null;
        }
        if (!method_exists($class, $action)) {
            return null;
        }

        return [
            'action'     => $class . '@' . $action,
            'params'     => $this->bindParams($class, $action, $extra),
            'middleware' => $this->appMiddleware($app),
            'app'        => $app,
        ];
    }

    /**
     * 解析控制器类名
     *
     * @param list<string> $ctrlSegs
     */
    protected function resolveControllerClass(?string $app, array $ctrlSegs): ?string
    {
        if ($ctrlSegs === []) {
            $ctrlSegs = [(string) ($this->config['default_controller'] ?? 'Index')];
        }

        $namespace = $this->namespacePrefix($app);
        $suffix   = $this->controllerSuffix();

        // 逐段转成类名片段（user → User；order_items → OrderItems）
        $parts = [];
        foreach ($ctrlSegs as $seg) {
            $parts[] = $this->studly($seg);
        }

        $candidates = [];
        if ($suffix !== '') {
            // 后缀直接拼在类名尾部：Api\Controllers\UserController
            $candidates[] = $namespace . '\\' . implode('\\', $parts) . $suffix;
        }
        // 兼容不带后缀的控制器类名
        $candidates[] = $namespace . '\\' . implode('\\', $parts);

        foreach ($candidates as $candidate) {
            if (class_exists($candidate)) {
                return $candidate;
            }
        }

        // 兜底：大小写不敏感扫描（应对 URL 用全小写而类名用驼峰的情况）
        return $this->resolveByScan($namespace, $parts, $suffix);
    }

    /**
     * 大小写不敏感兜底：扫描控制器目录找匹配文件
     *
     * @param list<string> $parts
     */
    protected function resolveByScan(string $namespace, array $parts, string $suffix): ?string
    {
        $index = $this->classIndex($namespace);
        $base  = strtolower(implode('/', $parts));

        // 索引里的键含控制器后缀（order/refundcontroller），这里两种写法都试一次
        $hit = $index[$base] ?? null;
        if ($hit === null && $suffix !== '') {
            $hit = $index[$base . strtolower($suffix)] ?? null;
        }
        if ($hit === null) {
            return null;
        }

        // 命中的类可能尚未载入（PSR-4 自动加载按类名找文件，文件名大小写不一致时找不到）：
        // 这里按扫描到的文件路径载入一次，保证类可用。
        if (!class_exists($hit['class'], true) && is_file($hit['file'])) {
            require_once $hit['file'];
        }

        return $hit['class'];
    }

    /**
     * 建立（或复用）「控制器相对路径（小写）=> 类信息」索引
     *
     * @return array<string,array{class:string,file:string}>
     */
    protected function classIndex(string $namespace): array
    {
        $cacheKey = $namespace;
        if (isset(self::$classIndex[$cacheKey])) {
            return self::$classIndex[$cacheKey];
        }

        $base = $this->controllerDirFor($namespace);
        $map  = [];

        if (is_dir($base)) {
            $suffix = $this->controllerSuffix();
            $this->scanControllers($base, '', $map, $suffix, $namespace);
        }

        self::$classIndex[$cacheKey] = $map;
        return $map;
    }

    /**
     * 清空控制器索引缓存
     *
     * 场景：新增 / 删除控制器文件后（Swoole 常驻模式热重载、单元测试隔离），
     * 需要重新扫描控制器目录才能识别新类。
     */
    public static function flushIndex(): void
    {
        self::$classIndex = [];
    }

    /**
     * 递归扫描控制器目录
     *
     * @param array<string,array{class:string,file:string}> $map 相对路径（小写）=> 类信息
     */
    protected function scanControllers(string $dir, string $prefix, array &$map, string $suffix, string $namespace): void
    {
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $dir . '/' . $entry;
            if (is_dir($full)) {
                $this->scanControllers($full, $prefix . $entry . '/', $map, $suffix, $namespace);
                continue;
            }
            if (!str_ends_with(strtolower($entry), '.php')) {
                continue;
            }
            $base = substr($entry, 0, -4);
            if ($suffix !== '' && !str_ends_with($base, $suffix)) {
                continue;
            }
            $rel = strtolower($prefix . $base);
            if (isset($map[$rel])) {
                continue;
            }
            // 相对路径段 → 命名空间片段
            $nsParts = [];
            foreach (explode('/', trim($prefix . $base, '/')) as $seg) {
                $nsParts[] = $this->studly($seg);
            }
            $map[$rel] = [
                'class' => $namespace . '\\' . implode('\\', $nsParts),
                'file'  => $full,
            ];
        }
    }

    /**
     * 控制器类所在的命名空间前缀
     */
    protected function namespacePrefix(?string $app): string
    {
        $rootNs = trim((string) ($this->config['namespace'] ?? 'App'), '\\');
        if ($app === null) {
            return $rootNs . '\\' . $this->controllerDir();
        }
        return $rootNs . '\\' . $app . '\\' . $this->controllerDir();
    }

    /**
     * 控制器目录名（Controllers）
     */
    protected function controllerDir(): string
    {
        return (string) ($this->config['controller_dir'] ?? 'Controllers');
    }

    /**
     * 控制器类后缀（Controller）
     */
    protected function controllerSuffix(): string
    {
        return (string) ($this->config['controller_suffix'] ?? 'Controller');
    }

    /**
     * 默认动作名
     */
    protected function defaultAction(): string
    {
        return (string) ($this->config['default_action'] ?? 'index');
    }

    /**
     * 控制器目录的绝对路径（按命名空间推断）
     */
    protected function controllerDirFor(string $namespace): string
    {
        $rootNs = trim((string) ($this->config['namespace'] ?? 'App'), '\\');
        $rel    = trim(str_replace($rootNs, '', $namespace), '\\');
        $parts  = $rel === '' ? [] : explode('\\', $rel);
        $appDir = $this->root . '/' . trim((string) ($this->config['app_dir'] ?? 'app'), '/\\');
        return $appDir . ($parts === [] ? '' : '/' . implode('/', $parts));
    }

    /**
     * 应用级中间件
     *
     * @return list<string>
     */
    protected function appMiddleware(?string $app): array
    {
        if ($app === null || !$this->appEnabled($app)) {
            return [];
        }
        $all  = (array) ($this->config['middleware'] ?? []);
        $meta = $this->appMeta($app);
        // 兼容两种写法：旧的 middleware[<应用名>] 与新的 apps.<name>.middleware
        $list = array_merge(
            (array) ($all[$app] ?? []),
            (array) ($meta['middleware'] ?? [])
        );
        return array_values(array_map('strval', $list));
    }

    // ------------------------------------------------------------------
    // 内部：参数绑定与字符串工具
    // ------------------------------------------------------------------

    /**
     * 把动作之后的额外路径段绑定为方法参数（按位置）
     *
     * 只绑定「标量类型」的参数：对象类型参数由容器注入，不接受路径段。
     *
     * @param list<string> $extra
     * @return array<string,mixed>
     */
    protected function bindParams(string $class, string $action, array $extra): array
    {
        if ($extra === []) {
            return [];
        }

        $params = [];
        try {
            $ref = new \ReflectionMethod($class, $action);
        } catch (\ReflectionException $e) {
            return [];
        }

        $index = 0;
        foreach ($ref->getParameters() as $p) {
            $type = $p->getType();
            if ($type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
                // Request / 容器可解析的对象类型 → 跳过
                continue;
            }
            if (!array_key_exists($index, $extra)) {
                break;
            }
            $params[$p->getName()] = $extra[$index];
            $index++;
        }

        return $params;
    }

    /**
     * 下划线/中划线转驼峰（user_profile → UserProfile）
     */
    protected function studly(string $value): string
    {
        $value = str_replace(['-', '_'], ' ', $value);
        return str_replace(' ', '', ucwords($value));
    }
}
