<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Database\Drivers;

/**
 * 驱动工厂（零依赖，独立实现）
 *
 * 按驱动名创建对应的 DriverInterface 实例，实例按名字缓存复用。
 * 未注册的驱动名一律回退到 MySQL 驱动（保持向后兼容：老配置没写 driver 键时行为不变）。
 */
class DriverFactory
{
    /** @var array<string,DriverInterface> */
    protected static array $cache = [];

    /**
     * 内置驱动表
     *
     * @return array<string,class-string<DriverInterface>>
     */
    protected static function builtin(): array
    {
        return [
            'mysql'  => MysqlDriver::class,
            'sqlite' => SqliteDriver::class,
            'pgsql'  => PgsqlDriver::class,
            'sqlsrv' => SqlsrvDriver::class,
        ];
    }

    /**
     * 取驱动实例（按名缓存）
     */
    public static function make(string $name): DriverInterface
    {
        $name = strtolower(trim($name));
        if ($name === '') {
            $name = 'mysql';
        }

        if (isset(self::$cache[$name])) {
            return self::$cache[$name];
        }

        $builtin = self::builtin();
        if (isset($builtin[$name])) {
            $class = $builtin[$name];
        } elseif (class_exists($name) && is_subclass_of($name, DriverInterface::class)) {
            // 允许通过类名指定自定义驱动
            $class = $name;
        } else {
            // 未知驱动回退 MySQL（老配置只有 host/port/dbname 的场景）
            $class = MysqlDriver::class;
        }

        /** @var DriverInterface $driver */
        $driver = new $class();
        self::$cache[$name] = $driver;

        return $driver;
    }

    /**
     * 清空驱动缓存（测试隔离用）
     */
    public static function flush(): void
    {
        self::$cache = [];
    }

    /**
     * 已注册的驱动名列表
     *
     * @return list<string>
     */
    public static function registered(): array
    {
        return array_keys(self::builtin());
    }
}
