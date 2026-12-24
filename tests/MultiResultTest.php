<?php
declare(strict_types=1);

/**
 * 多结果集支持测试（零外部依赖）
 * 运行：php8 tests/run.php MultiResultTest
 *
 * 覆盖：
 *  - MultiResultConnector 能力接口（不污染 Connector 契约，兼容第三方实现）
 *  - Connection::selectSets / selectAllRows 的语义（空结果集跳过、首集即首个有数据集）
 *  - DB / Query 门面的 selectSets / selectAllRows
 *  - 不支持多结果集的连接 → 回退「单结果集包一层」
 *  - 存储过程调用语句按驱动适配（SQL Server EXEC / MySQL·PG CALL）
 *  - 读写分离连接、协程连接的多结果集行为
 */

require_once __DIR__ . '/bootstrap.php';

use Mtphp\Testing\Assert;
use Mtphp\Testing\TestCase;
use Mtphp\Database\Connection;
use Mtphp\Database\Connector;
use Mtphp\Database\CoroutineConnection;
use Mtphp\Database\DB;
use Mtphp\Database\MultiResultConnector;
use Mtphp\Database\Query;
use Mtphp\Database\ReadWriteConnection;

/**
 * 支持多结果集的假连接：直接返回预置的结果集序列
 */
class MultiSetConnector implements Connector, MultiResultConnector
{
    /** @var list<list<array<string,mixed>>> */
    public array $sets = [];

    public string $lastSql = '';

    /** @var list<mixed> */
    public array $lastBindings = [];

    public function getDriver(): string
    {
        return 'mysql';
    }

    public function getPdo(): ?\PDO
    {
        return null;
    }

    public function select(string $sql, array $bindings = []): array
    {
        $this->lastSql      = $sql;
        $this->lastBindings = $bindings;
        return $this->sets[0] ?? [];
    }

    public function selectSets(string $sql, array $bindings = []): array
    {
        $this->lastSql      = $sql;
        $this->lastBindings = $bindings;
        return $this->sets;
    }

    public function statement(string $sql, array $bindings = []): bool
    {
        $this->lastSql = $sql;
        return true;
    }

    public function insert(string $sql, array $bindings = []): int
    {
        return 1;
    }

    public function update(string $sql, array $bindings = []): int
    {
        return 1;
    }

    public function delete(string $sql, array $bindings = []): int
    {
        return 1;
    }
}

/**
 * 不支持多结果集的假连接（模拟第三方只实现了 Connector 的实现）
 */
class PlainConnector implements Connector
{
    /** @var list<array<string,mixed>> */
    public array $rows = [];

    public function getDriver(): string
    {
        return 'mysql';
    }

    public function getPdo(): ?\PDO
    {
        return null;
    }

    public function select(string $sql, array $bindings = []): array
    {
        return $this->rows;
    }

    public function statement(string $sql, array $bindings = []): bool
    {
        return true;
    }

    public function insert(string $sql, array $bindings = []): int
    {
        return 1;
    }

    public function update(string $sql, array $bindings = []): int
    {
        return 1;
    }

    public function delete(string $sql, array $bindings = []): int
    {
        return 1;
    }
}

/**
 * 行为与 PDOStatement 一致的语句替身：可返回多个结果集（含空集）
 */
class FakeRowsetStatement
{
    /** @var list<list<array<string,mixed>>> */
    private array $sets;

    private int $cursor = 0;

    public bool $cursorClosed = false;

    /**
     * @param list<list<array<string,mixed>>> $sets 依次返回的结果集
     */
    public function __construct(array $sets)
    {
        $this->sets = $sets;
    }

    public function fetchAll(int $mode = \PDO::FETCH_ASSOC): array
    {
        return $this->sets[$this->cursor] ?? [];
    }

    public function nextRowset(): bool
    {
        $this->cursor++;
        return $this->cursor < count($this->sets);
    }

    public function closeCursor(): bool
    {
        $this->cursorClosed = true;
        return true;
    }
}

/**
 * 可注入假语句的 Connection：用于验证多结果集收集逻辑
 */
class RowsetConnection extends Connection
{
    public FakeRowsetStatement $stmt;

    public function __construct(array $config, FakeRowsetStatement $stmt)
    {
        parent::__construct($config);
        $this->stmt = $stmt;
    }

    public function selectSets(string $sql, array $bindings = []): array
    {
        return $this->collectRowSets($this->stmt);
    }
}

/**
 * 记录调用语句的 Connection 子类：用于验证存储过程调用语句的方言适配
 */
class SpyConnection extends Connection
{
    public string $lastSql = '';

    /** @var list<mixed> */
    public array $lastBindings = [];

    public function selectSets(string $sql, array $bindings = []): array
    {
        $this->lastSql      = $sql;
        $this->lastBindings = $bindings;
        return [['ok' => 1]];
    }
}

class MultiResultTest extends TestCase
{
    protected function tearDown(): void
    {
        DB::setResolver(null);
        DB::flush();
    }

    // ------------------------------------------------------------------
    // 能力接口
    // ------------------------------------------------------------------

    public function testMultiResultConnectorIsOptionalCapability(): void
    {
        // 核心 Connector 契约未被污染：第三方实现无需新增方法即可编译通过
        Assert::assertFalse(method_exists(Connector::class, 'selectSets'));
        Assert::assertTrue(method_exists(MultiResultConnector::class, 'selectSets'));

        // 框架自带连接都实现了该能力
        Assert::assertTrue(is_subclass_of(Connection::class, MultiResultConnector::class));
        Assert::assertTrue(is_subclass_of(ReadWriteConnection::class, MultiResultConnector::class));
        Assert::assertTrue(is_subclass_of(CoroutineConnection::class, MultiResultConnector::class));
    }

    // ------------------------------------------------------------------
    // Connection 层
    // ------------------------------------------------------------------

    public function testSelectSetsReturnsAllResultSets(): void
    {
        $stmt = new FakeRowsetStatement([
            [['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b']],
            [['total' => 2]],
        ]);
        $conn = new RowsetConnection(['driver' => 'sqlsrv'], $stmt);

        $sets = $conn->selectSets('EXEC dbo.sp_demo');

        Assert::assertSame(2, count($sets));
        Assert::assertSame(2, count($sets[0]));
        Assert::assertSame('a', $sets[0][0]['name']);
        Assert::assertSame(2, $sets[1][0]['total']);
    }

    public function testSelectSetsSkipsEmptyResultSets(): void
    {
        // PDOStatement::nextRowset() 在过程末尾常多返回一个空集，框架应跳过空集，
        // 保证 $sets[0] 永远是「第一个有数据的结果集」。
        $stmt = new FakeRowsetStatement([
            [],
            [['id' => 7]],
            [],
        ]);
        $conn = new RowsetConnection(['driver' => 'sqlsrv'], $stmt);

        $sets = $conn->selectSets('EXEC dbo.sp_demo');

        Assert::assertSame(1, count($sets));
        Assert::assertSame(7, $sets[0][0]['id']);
    }

    public function testSelectSetsReleasesCursor(): void
    {
        $stmt = new FakeRowsetStatement([[['id' => 1]]]);
        $conn = new RowsetConnection(['driver' => 'sqlsrv'], $stmt);

        $conn->selectSets('EXEC dbo.sp_demo');

        Assert::assertTrue($stmt->cursorClosed);
    }

    public function testSelectAllRowsFlattensSets(): void
    {
        $stmt = new FakeRowsetStatement([
            [['id' => 1], ['id' => 2]],
            [['id' => 3]],
        ]);
        $conn = new RowsetConnection(['driver' => 'sqlsrv'], $stmt);

        $rows = $conn->selectAllRows('EXEC dbo.sp_demo');

        Assert::assertSame(3, count($rows));
        Assert::assertSame(1, $rows[0]['id']);
        Assert::assertSame(3, $rows[2]['id']);
    }

    public function testRealPdoSelectSetsReturnsSingleSet(): void
    {
        // 真实 PDO（SQLite 只暴露首个结果集）：语义是「至少拿到一个结果集」
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, name TEXT)');
        $pdo->exec("INSERT INTO t (name) VALUES ('a'), ('b')");

        $conn = new Connection(['driver' => 'sqlite']);
        // 注入同一个 PDO 句柄（内存库按连接隔离）
        $ref = new \ReflectionProperty(Connection::class, 'pdo');
        $ref->setAccessible(true);
        $ref->setValue($conn, $pdo);

        $sets = $conn->selectSets('SELECT * FROM t');
        Assert::assertSame(1, count($sets));
        Assert::assertSame(2, count($sets[0]));
        Assert::assertSame('a', $sets[0][0]['name']);

        $rows = $conn->selectAllRows('SELECT * FROM t');
        Assert::assertSame(2, count($rows));
    }

    // ------------------------------------------------------------------
    // 兜底语义
    // ------------------------------------------------------------------

    public function testFallbackWhenConnectionDoesNotSupportMultiResult(): void
    {
        $plain = new PlainConnector();
        $plain->rows = [['id' => 1], ['id' => 2]];

        $query = new Query($plain);
        $query->table('t');

        // 连接未实现 MultiResultConnector → 回退为「单结果集包一层」
        $sets = $query->selectSets('SELECT * FROM t');
        Assert::assertSame(1, count($sets));
        Assert::assertSame(2, count($sets[0]));

        $rows = $query->selectAllRows('SELECT * FROM t');
        Assert::assertSame(2, count($rows));
    }

    public function testReadWriteConnectionRoutesSelectSetsToRead(): void
    {
        $write = new MultiSetConnector();
        $write->sets = [[['from' => 'write']]];

        $read = new MultiSetConnector();
        $read->sets = [[['from' => 'read']]];

        $rw = new ReadWriteConnection($write, [$read]);
        $rw->resetSticky();

        $sets = $rw->selectSets('SELECT 1');
        Assert::assertSame('read', $sets[0][0]['from']);

        // 发生写之后 sticky 生效 → 读主
        $rw->statement('UPDATE t SET a = 1');
        $sets2 = $rw->selectSets('SELECT 1');
        Assert::assertSame('write', $sets2[0][0]['from']);
    }

    public function testCoroutineConnectionReturnsSingleSet(): void
    {
        // Swoole 协程 MySQL 连接只暴露首个结果集 → 返回单元素数组
        $ref = new \ReflectionMethod(CoroutineConnection::class, 'selectSets');
        Assert::assertSame(1, $ref->getNumberOfParameters() - 1);
        Assert::assertSame('mysql', (new \ReflectionMethod(CoroutineConnection::class, 'getDriver'))
            ->invoke(new CoroutineConnection(new \stdClass())));
    }

    // ------------------------------------------------------------------
    // DB / Query 门面
    // ------------------------------------------------------------------

    public function testDbFacadeSelectSets(): void
    {
        $conn = new MultiSetConnector();
        $conn->sets = [
            [['id' => 1]],
            [['cnt' => 1]],
        ];
        DB::setResolver(static fn () => $conn);

        $sets = DB::selectSets('EXEC dbo.sp_demo');
        Assert::assertSame(2, count($sets));
        Assert::assertSame(1, $sets[1][0]['cnt']);

        $rows = DB::selectAllRows('EXEC dbo.sp_demo');
        Assert::assertSame(2, count($rows));
    }

    public function testQueryFacadeSelectSets(): void
    {
        $conn = new MultiSetConnector();
        $conn->sets = [
            [['id' => 1]],
            [['id' => 2]],
        ];

        $query = new Query($conn);
        $query->table('t');

        $sets = $query->selectSets('SELECT * FROM t');
        Assert::assertSame(2, count($sets));

        $rows = $query->selectAllRows('SELECT * FROM t');
        Assert::assertSame(2, count($rows));
    }

    // ------------------------------------------------------------------
    // 存储过程调用语句的方言适配
    // ------------------------------------------------------------------

    public function testCallProcedureSqlServerSyntax(): void
    {
        $conn = new SpyConnection(['driver' => 'sqlsrv']);

        $conn->callProcedure('dbo.sp_get_orders', [10], ['@shop_id']);
        Assert::assertSame('EXEC dbo.sp_get_orders @shop_id = ?', $conn->lastSql);
        Assert::assertSame([10], $conn->lastBindings);

        // 不具名时用 @p1 / @p2
        $conn->callProcedure('dbo.sp_get_orders', [10, 20]);
        Assert::assertSame('EXEC dbo.sp_get_orders @p1 = ?, @p2 = ?', $conn->lastSql);
    }

    public function testCallProcedureMysqlAndPgsqlSyntax(): void
    {
        $mysql = new SpyConnection(['driver' => 'mysql']);
        $mysql->callProcedure('sp_get_orders', [10, 20]);
        Assert::assertSame('CALL sp_get_orders(?, ?)', $mysql->lastSql);

        $pgsql = new SpyConnection(['driver' => 'pgsql']);
        $pgsql->callProcedure('sp_get_orders', [10]);
        Assert::assertSame('CALL sp_get_orders(?)', $pgsql->lastSql);
    }

    public function testCallProcedureUnsupportedDriverThrows(): void
    {
        $sqlite = new SpyConnection(['driver' => 'sqlite']);

        Assert::assertException(
            fn () => $sqlite->callProcedure('sp_x', []),
            \RuntimeException::class
        );
    }

    public function testDbFacadeCallProcedure(): void
    {
        $conn = new SpyConnection(['driver' => 'sqlsrv']);
        DB::setResolver(static fn () => $conn);

        $sets = DB::callProcedure('dbo.sp_demo', [1], ['@a']);
        Assert::assertSame(1, count($sets));
        Assert::assertSame('EXEC dbo.sp_demo @a = ?', $conn->lastSql);
    }
}
