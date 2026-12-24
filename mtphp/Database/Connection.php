<?php
declare(strict_types=1);

namespace Mtphp\Database;

use Mtphp\Database\Drivers\DriverFactory;
use Mtphp\Database\Drivers\DriverInterface;

/**
 * 数据库连接（基于 PDO，懒加载）
 *
 *  - 首次查询才建连，避免无谓开销。
 *  - 参数化查询防注入（ATTR_EMULATE_PREPARES=false）。
 *  - 支持持久连接（config['persistent']=true），降低 FPM 高频请求下的建连开销。
 *  - 提供事务原语；Swoole 常驻模式下可由 Pool 接管连接获取。
 *  - 支持多数据库驱动：DSN 构建、标识符引用、自增主键取法等差异由 Driver 负责。
 */
class Connection implements Connector, MultiResultConnector
{
    /** @var array<string,mixed> */
    protected array $config;

    protected ?\PDO $pdo = null;

    protected ?DriverInterface $driver = null;

    public function __construct(array $config)
    {
        $this->config = $config;
    }

    public function getPrefix(): string
    {
        return (string) ($this->config['prefix'] ?? '');
    }

    /**
     * 当前连接使用的数据库驱动名（mysql / pgsql / sqlite / sqlsrv …）
     */
    public function getDriver(): string
    {
        return $this->driver()->name();
    }

    /**
     * 当前连接对应的驱动实例（负责各方言差异）
     */
    public function driver(): DriverInterface
    {
        if ($this->driver === null) {
            $this->driver = DriverFactory::make((string) ($this->config['driver'] ?? 'mysql'));
        }
        return $this->driver;
    }

    public function getPdo(): ?\PDO
    {
        return $this->pdo;
    }

    public function getConfig(): array
    {
        return $this->config;
    }

    public function pdo(): \PDO
    {
        if ($this->pdo === null) {
            $this->connect();
        }
        return $this->pdo;
    }

    protected function connect(): void
    {
        $c    = $this->config;
        $dsn  = $this->driver()->dsn($c);
        $options = [
            \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES   => false,
        ];
        // 持久连接：FPM 模式下跨请求复用同一底层连接，减少握手成本
        if (!empty($c['persistent'])) {
            $options[\PDO::ATTR_PERSISTENT] = true;
        }
        // 驱动级额外选项（如 sqlsrv 的 APP / TrustServerCertificate）
        if (isset($c['options']) && is_array($c['options'])) {
            foreach ($c['options'] as $k => $v) {
                $options[(int) $k] = $v;
            }
        }
        $this->pdo = new \PDO(
            $dsn,
            (string) ($c['username'] ?? ''),
            (string) ($c['password'] ?? ''),
            $options
        );
    }

    public function query(string $sql, array $bindings = []): \PDOStatement
    {
        $stmt = $this->pdo()->prepare($sql);
        $this->bindTyped($stmt, $bindings);
        $stmt->execute();
        return $stmt;
    }

    /**
     * 按 PHP 类型绑定参数：int / bool → PARAM_INT，null → PARAM_NULL，其余 → PARAM_STR。
     *
     * 解决 SQLite / MySQL 下“整型值被当作字符串绑定导致数值比较恒错”的亲和性陷阱：
     * SQLite 按存储类排序比较——INTEGER 存储类恒小于 TEXT 存储类，故 30 > '15'
     * （字符串绑定的参数）会被判为 false。只有把整型值以原生类型绑定，比较才正确。
     */
    protected function bindTyped(\PDOStatement $stmt, array $bindings): void
    {
        $i = 1;
        foreach ($bindings as $value) {
            if (is_int($value)) {
                $stmt->bindValue($i, $value, \PDO::PARAM_INT);
            } elseif (is_bool($value)) {
                $stmt->bindValue($i, $value, \PDO::PARAM_INT);
            } elseif ($value === null) {
                $stmt->bindValue($i, null, \PDO::PARAM_NULL);
            } else {
                $stmt->bindValue($i, $value, \PDO::PARAM_STR);
            }
            $i++;
        }
    }

    /** @return array<int,array<string,mixed>> */
    public function select(string $sql, array $bindings = []): array
    {
        return $this->query($sql, $bindings)->fetchAll();
    }

    /**
     * 执行语句并返回【全部结果集】（多结果集支持）
     *
     * 存储过程 / 批处理语句常返回多个结果集：
     *   - SQL Server 的 exec / call 可返回多个结果集；
     *   - MySQL 的多语句也可能有多个结果集；
     *   - PostgreSQL 的函数返回集结果集。
     *
     * 返回结构：外层数组的每个元素是一个结果集（结果集本身是「行数组」）：
     *   [
     *     [ ['id'=>1,'name'=>'a'], ['id'=>2,'name'=>'b'] ],   // 第 1 个结果集
     *     [ ['total'=>2] ],                                  // 第 2 个结果集
     *   ]
     *
     * 空结果集会被跳过（部分驱动在过程末尾会多返回一个空集），
     * 因此 $sets[0] 永远是「第一个有数据的结果集」。
     *
     * @return list<list<array<string,mixed>>>
     */
    public function selectSets(string $sql, array $bindings = []): array
    {
        return $this->collectRowSets($this->query($sql, $bindings));
    }

    /**
     * 收集语句返回的全部结果集（多结果集支持的核心逻辑）
     *
     * 用 PDOStatement::nextRowset() 逐个取出结果集；
     * 空结果集会被跳过（部分驱动在过程末尾会多返回一个空集），
     * 因此 $sets[0] 永远是「第一个有数据的结果集」。
     *
     * @param object $stmt 语句对象（PDOStatement 或行为一致的替身）
     * @return list<list<array<string,mixed>>>
     */
    protected function collectRowSets(object $stmt): array
    {
        $sets = [];
        do {
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            if (!empty($rows)) {
                $sets[] = $rows;
            }
        } while ($this->hasNextRowset($stmt));

        // 释放游标，避免后续查询读到错位/为空的数据
        if (method_exists($stmt, 'closeCursor')) {
            $stmt->closeCursor();
        }

        return $sets;
    }

    /**
     * 是否还有下一个结果集
     *
     * 注意：SQLite 的 PDO 驱动不支持多结果集，调用 nextRowset() 会直接抛异常
     * （"driver does not support multiple rowsets"）；
     * MySQL 在非多语句场景下同样可能不支持。
     * 因此这里做保护：捕获异常即视为「没有更多结果集」，单结果集场景行为不变。
     */
    protected function hasNextRowset(object $stmt): bool
    {
        try {
            return (bool) $stmt->nextRowset();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 执行语句并返回【全部结果集】的扁平行列表（多结果集行合并）
     *
     * 适合「过程返回多段数据、调用方只关心所有行」的场景。
     *
     * @return list<array<string,mixed>>
     */
    public function selectAllRows(string $sql, array $bindings = []): array
    {
        $rows = [];
        foreach ($this->selectSets($sql, $bindings) as $set) {
            foreach ($set as $row) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    /**
     * 调用存储过程并返回【全部结果集】（多结果集支持的核心入口）
     *
     * 存储过程的调用语法各数据库不同，本方法按驱动自动适配：
     *   - SQL Server → EXEC / EXECUTE 过程名 @param = ?, ...
     *   - MySQL / PostgreSQL → CALL 过程名(?, ...)
     *   - SQLite      → 不支持（抛异常）
     *
     * 参数按「位置」绑定（与 PDO 的 ? 占位符一致）；
     * SQL Server 的具名参数可用 $names 传入（形如 ['@shop_id']），
     * 此时生成 EXEC proc @shop_id = ? 形式。
     *
     * @param list<mixed>       $params 过程参数值
     * @param list<string>|null $names  参数名（仅 SQL Server 使用，需带 @ 前缀）
     * @return list<list<array<string,mixed>>>
     */
    public function callProcedure(string $procedure, array $params = [], ?array $names = null): array
    {
        $driver = $this->driver()->name();

        if ($driver === 'sqlsrv') {
            $sql = 'EXEC ' . $procedure;
            if ($params !== []) {
                $parts = [];
                foreach (array_values($params) as $i => $v) {
                    $name = $names[$i] ?? null;
                    $parts[] = ($name !== null ? $name : '@p' . ($i + 1)) . ' = ?';
                }
                $sql .= ' ' . implode(', ', $parts);
            }
        } elseif ($driver === 'mysql' || $driver === 'pgsql') {
            $sql = 'CALL ' . $procedure . '(' . implode(', ', array_fill(0, count($params), '?')) . ')';
        } else {
            throw new \RuntimeException("驱动 {$driver} 不支持存储过程调用");
        }

        return $this->selectSets($sql, array_values($params));
    }

    public function statement(string $sql, array $bindings = []): bool
    {
        return $this->query($sql, $bindings) instanceof \PDOStatement;
    }

    public function insert(string $sql, array $bindings = []): int
    {
        $this->query($sql, $bindings);
        return $this->driver()->lastInsertId($this->pdo(), $this->lastInsertTable, $this->lastInsertKey);
    }

    /**
     * 上一次 insert 使用的表名与主键名（供驱动取自增主键时使用）
     */
    protected string $lastInsertTable = '';

    protected string $lastInsertKey = 'id';

    /**
     * 记录本次 insert 的表/主键（由 Query::insert 在执行前调用）
     */
    public function setInsertContext(string $table, string $primaryKey): void
    {
        $this->lastInsertTable = $table;
        $this->lastInsertKey   = $primaryKey;
    }

    public function update(string $sql, array $bindings = []): int
    {
        return $this->query($sql, $bindings)->rowCount();
    }

    public function delete(string $sql, array $bindings = []): int
    {
        return $this->query($sql, $bindings)->rowCount();
    }

    // ---- 事务原语 ----
    public function beginTransaction(): bool
    {
        return $this->pdo()->beginTransaction();
    }

    public function commit(): bool
    {
        return $this->pdo()->commit();
    }

    public function rollBack(): bool
    {
        return $this->pdo()->rollBack();
    }

    public function inTransaction(): bool
    {
        return $this->pdo()->inTransaction();
    }

    /**
     * 事务闭包（自动提交/回滚；支持嵌套：内层以 SAVEPOINT 为单位）
     *
     * @return mixed
     */
    public function transaction(\Closure $callback): mixed
    {
        return (new Transaction($this))->run($callback);
    }
}
