<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Database\Drivers;

/**
 * 数据库驱动契约（零依赖，独立实现）
 *
 * 框架把「与具体数据库有关」的差异全部收敛到本契约的驱动实现里：
 * DSN 构建、标识符引用、自增主键获取、随机排序、JSON 提取、UPSERT 方言、
 * LIMIT/OFFSET 写法、Schema 建表语法等。
 *
 * 上层（Connection / Query / Schema）只面向本契约编程，
 * 因此新增一种数据库只需实现一个驱动类，无需改动上层代码。
 *
 * 标识符引用约定：
 *  - MySQL / SQLite  → 反引号 `name`
 *  - PostgreSQL      → 双引号 "name"
 *  - SQL Server      → 方括号 [name]
 */
interface DriverInterface
{
    /**
     * 驱动名（与 config/database.php 里的 driver 键一致，如 mysql / pgsql / sqlsrv / sqlite）
     */
    public function name(): string;

    /**
     * 构建 PDO DSN
     *
     * @param array<string,mixed> $config 连接配置
     */
    public function dsn(array $config): string;

    /**
     * 引用单个标识符（表名 / 列名）
     */
    public function quoteIdentifier(string $name): string;

    /**
     * 引用表名
     */
    public function quoteTable(string $table): string;

    /**
     * 引用列名（支持带点号的限定列，如 o.total → `o`.`total`）
     */
    public function quoteColumn(string $column): string;

    /**
     * 引用字段列表（用于 SELECT 字段、GROUP BY 等场景；非纯标识符的表达式原样返回）
     *
     * @param list<string> $fields
     * @return list<string>
     */
    public function quoteFields(array $fields): array;

    /**
     * 取刚插入的自增主键值
     *
     * MySQL / SQLite / PostgreSQL → PDO::lastInsertId()（PG 需带序列名）
     * SQL Server                 → SELECT SCOPE_IDENTITY()（PDO 原生 lastInsertId 不支持）
     *
     * @param \PDO  $pdo       已执行的连接句柄
     * @param string $table    目标表名
     * @param string $primaryKey 主键列名
     */
    public function lastInsertId(\PDO $pdo, string $table, string $primaryKey = 'id'): int;

    /**
     * 随机排序函数名
     */
    public function randomFunction(): string;

    /**
     * JSON 路径提取表达式
     *
     * @param string $column 列名（未引用）
     * @param string $path   JSON 路径（可传 "name" 或 "$.profile.age"）
     */
    public function jsonExtract(string $column, string $path): string;

    /**
     * 数值比较时的类型亲和性修正表达式（对提取出的 JSON 值包一层 CAST）
     */
    public function jsonCast(string $expression): string;

    /**
     * 编译批量 UPSERT 的完整语句
     *
     * MySQL      → INSERT ... ON DUPLICATE KEY UPDATE
     * SQLite     → INSERT OR REPLACE INTO
     * PostgreSQL → INSERT ... ON CONFLICT (...) DO UPDATE
     * SQL Server → MERGE INTO ... USING (VALUES ...) ...
     *
     * 绑定参数的顺序约定：与 VALUES 中的行、列顺序一致（各方言均满足），
     * 因此调用方可直接把「按行展开、按列展开」后的绑定序列交给本方法生成的 SQL。
     *
     * @param list<string>      $columns  列名
     * @param list<string>      $uniqueBy 冲突判定列
     * @param list<string>|null $update   需要更新的列（null = 全部列）
     * @param int               $rowCount 行数
     */
    public function compileUpsert(string $table, array $columns, array $uniqueBy, ?array $update, int $rowCount): string;

    /**
     * 编译 LIMIT / OFFSET 片段
     *
     * MySQL / SQLite / PostgreSQL → " LIMIT n OFFSET m"
     * SQL Server                   → " OFFSET m ROWS FETCH NEXT n ROWS ONLY"（需配合 ORDER BY）
     */
    public function compileLimit(?int $limit, int $offset): string;

    /**
     * 是否需要在 LIMIT 场景强制补一条 ORDER BY（SQL Server 的 OFFSET/FETCH 要求）
     */
    public function requiresOrderByForLimit(): bool;

    /**
     * Schema 建表语法（返回可直接执行的 SQL 语句列表）
     *
     * @param \Mtphp\Database\Schema\Blueprint $bp
     * @return list<string>
     */
    public function compileCreate(\Mtphp\Database\Schema\Blueprint $bp): array;

    /**
     * Schema 改表语法
     *
     * @param \Mtphp\Database\Schema\Blueprint $bp
     * @return list<string>
     */
    public function compileAlter(\Mtphp\Database\Schema\Blueprint $bp): array;

    /**
     * Schema 删表语法
     */
    public function compileDrop(string $table, bool $ifExists): string;

    /**
     * 判断表是否存在的探测 SQL
     */
    public function compileHasTable(string $table): string;
}
