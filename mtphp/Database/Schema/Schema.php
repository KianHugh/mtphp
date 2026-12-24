<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Database\Schema;

use Mtphp\Database\Connector;
use Mtphp\Database\DB;
use Mtphp\Database\Drivers\DriverFactory;

/**
 * Schema 静态门面（零依赖，思想借鉴主流框架的 Schema 外观）
 *
 * 直接把建表/改表/删表意图下发到当前数据库连接。通过 DB::connection() 拿连接，
 * 因此与 Query / Model 共用同一套连接获取策略（FPM 用缓存连接，Swoole 用协程连接池）。
 *
 * 各数据库的建表语法差异由驱动负责（见 Mtphp\Database\Drivers），
 * 本类只负责「拿连接 → 交给驱动编译 → 执行」。
 *
 * 用法：
 *   use Mtphp\Database\Schema\Schema;
 *   Schema::create('users', function (Blueprint $t) { $t->id(); $t->string('name'); });
 *   Schema::table('users', function (Blueprint $t) { $t->integer('age')->nullable(); });
 *   Schema::dropIfExists('users');
 *   $exists = Schema::hasTable('users');
 */
class Schema
{
    /**
     * 取当前数据库连接
     */
    public static function connection(): Connector
    {
        return DB::connection();
    }

    protected static function driver(): \Mtphp\Database\Drivers\DriverInterface
    {
        $conn = self::connection();
        return DriverFactory::make($conn->getDriver());
    }

    /**
     * 建表
     */
    public static function create(string $table, \Closure $callback): void
    {
        $bp = new Blueprint($table);
        $callback($bp);
        foreach (self::driver()->compileCreate($bp) as $sql) {
            self::connection()->statement($sql);
        }
    }

    /**
     * 改表（加列 / 加索引 / 加外键 / 删列 / 删索引 / 删外键 / 改名）
     */
    public static function table(string $table, \Closure $callback): void
    {
        $bp = new Blueprint($table);
        $callback($bp);
        foreach (self::driver()->compileAlter($bp) as $sql) {
            self::connection()->statement($sql);
        }
    }

    /**
     * 删表（不存在则报错）
     */
    public static function drop(string $table): void
    {
        self::connection()->statement(self::driver()->compileDrop($table, false));
    }

    /**
     * 删表（不存在也不报错）
     */
    public static function dropIfExists(string $table): void
    {
        self::connection()->statement(self::driver()->compileDrop($table, true));
    }

    /**
     * 判断表是否存在（跨驱动通用：试探性查询，失败即不存在）
     */
    public static function hasTable(string $table): bool
    {
        try {
            self::connection()->select(self::driver()->compileHasTable($table));
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
