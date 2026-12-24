<?php
declare(strict_types=1);

/**
 * 路由配置
 */
return [
    // 是否启用路由编译缓存（生产建议 true；开发期改 false 实时生效）
    'cache'      => true,
    'cache_file' => 'runtime/cache/routes.php',

    /**
     * 约定式路由（多应用 / 多级控制器）
     *
     * 显式路由（Route::get(...) 等）未命中时，按目录约定把 URL 映射到控制器。
     *
     * 目录与命名空间约定：
     *   app/Api/Controllers/UserController.php         → App\Api\Controllers\UserController
     *   app/Api/Controllers/Order/RefundController.php → App\Api\Controllers\Order\RefundController
     *   app/Controllers/HomeController.php              → App\Controllers\HomeController（默认应用）
     *
     * URL 形态：
     *   /api/user              → App\Api\Controllers\UserController@index
     *   /api/user/index        → 同上
     *   /api/order/refund/list → App\Api\Controllers\Order\RefundController@list
     *   /api/order.refund/list → 同上（点号亦可作层级分隔符）
     */
    'multi_app' => [
        // 是否启用约定式路由
        'enabled' => false,

        // 应用根目录（相对项目根）
        'app_dir' => 'app',

        // 命名空间根（PSR-4 前缀）
        'namespace' => 'App',

        // 控制器子目录名
        'controller_dir' => 'Controllers',

        // 控制器类名后缀
        'controller_suffix' => 'Controller',

        // 默认动作名（URL 未给出动作时使用）
        'default_action' => 'index',

        // 默认控制器名（URL 只有应用名时使用）
        'default_controller' => 'Index',

        /**
         * 显式声明的应用
         *
         * 一般无需填写：框架会自动扫描 app/ 下的子目录（Controllers/Models/Views 等保留目录除外）
         * 识别为独立应用。需要对应用做隔离配置时在此声明，支持以下键：
         *
         *   'apps' => [
         *       'admin' => [
         *           'dir'               => 'Admin',                 // 应用目录名（默认取键名）
         *           'namespace_part'    => 'Admin',                 // 命名空间片段（默认取 dir）
         *           'enable'            => true,                    // 应用开关，false 禁用
         *           'prefix'            => 'admin',                 // URL 前缀（默认取键名小写）
         *           'domain'            => 'admin.example.com',     // 绑定域名，支持 *.example.com
         *           'middleware'        => [AdminAuth::class],      // 应用级中间件
         *           'exception_handler' => App\Admin\Exceptions\Handler::class, // 应用级异常处理器
         *           'config_dir'        => 'config',                // 应用级配置目录（相对应用根）
         *           'routes_file'       => 'Routes/routes.php',     // 应用独立路由文件
         *       ],
         *   ],
         *
         * 应用隔离能力（均为可选、默认关闭，见《使用手册》30.3.6）：
         *   - 应用级配置：app/<应用>/config/*.php 覆盖全局 config/，请求结束自动复位；
         *   - 应用独立路由：app/<应用>/Routes/routes.php 自动加应用前缀并单独缓存；
         *   - 应用级中间件 / 异常处理器：App\<应用>\Exceptions\Handler::render(Throwable, Request)。
         */
        'apps' => [],

        /**
         * 排除的应用目录名（小写匹配）
         * 用于屏蔽 app/ 下不想作为应用处理的目录。
         */
        'exclude' => [],

        /**
         * 应用级中间件
         *
         *   'middleware' => [
         *       'api' => [App\Api\Middleware\AuthMiddleware::class],
         *   ],
         */
        'middleware' => [],
    ],
];
