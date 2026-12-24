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
         * 识别为独立应用。需要自定义目录名或额外配置时在此声明：
         *
         *   'apps' => [
         *       'api'   => ['dir' => 'Api'],
         *       'admin' => ['dir' => 'Admin', 'namespace_part' => 'Admin'],
         *   ],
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
