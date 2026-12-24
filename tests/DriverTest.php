<?php
declare(strict_types=1);

/**
 * 多数据库驱动测试（零外部依赖，纯 SQL 编译断言）
 * 运行：php8 tests/run.php DriverTest
 *
 * 覆盖：
 *  - 驱动工厂（内置驱动注册、未知驱动回退、自定义驱动类）
 *  - DSN 构建（mysql / sqlite / pgsql / sqlsrv）
 *  - 标识符引用（表名 / 列名 / 限定列 / 字段列表）
 *  - LIMIT / OFFSET 方言
 *  - UPSERT 方言（四种写法）
 *  - Schema 建表 / 改表方言
 *  - 随机排序、JSON 提取表达式
 *  - 同一套 Query 构造器在不同驱动下编译出不同 SQL（上层无需 if-else）
 */

require_once __DIR__ . '/bootstrap.php';

use Mtphp\Testing\Assert;
use Mtphp\Testing\TestCase;
use Mtphp\Database\Drivers\DriverFactory;
use Mtphp\Database\Drivers\DriverInterface;
use Mtphp\Database\Drivers\MysqlDriver;
use Mtphp\Database\Drivers\SqliteDriver;
use Mtphp\Database\Drivers\PgsqlDriver;
use Mtphp\Database\Drivers\SqlsrvDriver;
use Mtphp\Database\Query;
use Mtphp\Database\Schema\Blueprint;

/**
 * 只报告驱动名的假连接：用于验证 Query 编译按驱动分叉
 */
class DriverProbeConnector implements \Mtphp\Database\Connector
{
    /** 最后一次执行 / 编译的 SQL */
    public string $lastSql = '';

    public function __construct(private string $driver = 'mysql')
    {
    }

    public function getDriver(): string
    {
        return $this->driver;
    }

    public function getPdo(): ?\PDO
    {
        return null;
    }

    public function select(string $sql, array $bindings = []): array
    {
        $this->lastSql = $sql;
        return [];
    }

    public function statement(string $sql, array $bindings = []): bool
    {
        $this->lastSql = $sql;
        return true;
    }

    public function insert(string $sql, array $bindings = []): int
    {
        $this->lastSql = $sql;
        return 1;
    }

    public function update(string $sql, array $bindings = []): int
    {
        $this->lastSql = $sql;
        return 1;
    }

    public function delete(string $sql, array $bindings = []): int
    {
        $this->lastSql = $sql;
        return 1;
    }
}

class DriverTest extends TestCase
{
    // ------------------------------------------------------------------
    // 驱动工厂
    // ------------------------------------------------------------------

    public function testDriverFactoryBuiltinAndFallback(): void
    {
        DriverFactory::flush();

        Assert::assertSame('mysql', DriverFactory::make('mysql')->name());
        Assert::assertSame('sqlite', DriverFactory::make('sqlite')->name());
        Assert::assertSame('pgsql', DriverFactory::make('pgsql')->name());
        Assert::assertSame('sqlsrv', DriverFactory::make('sqlsrv')->name());

        // 大小写不敏感
        Assert::assertSame('sqlsrv', DriverFactory::make('  SQLSRV  ')->name());

        // 未注册驱动回退 MySQL（老配置没写 driver 键时的行为不变）
        Assert::assertSame('mysql', DriverFactory::make('unknown_db')->name());
        Assert::assertSame('mysql', DriverFactory::make('')->name());

        // 实例按名缓存复用
        Assert::assertSame(DriverFactory::make('mysql'), DriverFactory::make('mysql'));

        $registered = DriverFactory::registered();
        Assert::assertTrue(in_array('mysql', $registered, true));
        Assert::assertTrue(in_array('sqlsrv', $registered, true));
        Assert::assertTrue(in_array('pgsql', $registered, true));
        Assert::assertTrue(in_array('sqlite', $registered, true));
    }

    public function testDriverFactoryAcceptsCustomClassName(): void
    {
        DriverFactory::flush();

        $driver = DriverFactory::make(MysqlDriver::class);
        Assert::assertTrue($driver instanceof DriverInterface);
        Assert::assertSame('mysql', $driver->name());

        DriverFactory::flush();
    }

    // ------------------------------------------------------------------
    // DSN
    // ------------------------------------------------------------------

    public function testDsnPerDriver(): void
    {
        $mysql = new MysqlDriver();
        Assert::assertSame(
            'mysql:host=127.0.0.1;port=3306;dbname=demo;charset=utf8mb4',
            $mysql->dsn(['host' => '127.0.0.1', 'port' => 3306, 'dbname' => 'demo'])
        );
        // Unix Socket 连接
        Assert::assertSame(
            'mysql:unix_socket=/tmp/mysql.sock;dbname=demo;charset=utf8mb4',
            $mysql->dsn(['unix_socket' => '/tmp/mysql.sock', 'dbname' => 'demo'])
        );

        $sqlite = new SqliteDriver();
        Assert::assertSame('sqlite::memory:', $sqlite->dsn([]));
        Assert::assertSame('sqlite::memory:', $sqlite->dsn(['path' => ':memory:']));
        Assert::assertSame('sqlite:/tmp/demo.db', $sqlite->dsn(['path' => '/tmp/demo.db']));

        $pgsql = new PgsqlDriver();
        Assert::assertSame(
            'pgsql:host=127.0.0.1;port=5432;dbname=demo',
            $pgsql->dsn(['host' => '127.0.0.1', 'port' => 5432, 'dbname' => 'demo'])
        );

        $sqlsrv = new SqlsrvDriver();
        Assert::assertSame(
            'sqlsrv:Server=127.0.0.1,1433;Database=demo',
            $sqlsrv->dsn(['host' => '127.0.0.1', 'port' => 1433, 'dbname' => 'demo'])
        );
        // 可选参数
        Assert::assertSame(
            'sqlsrv:Server=127.0.0.1,1433;Database=demo;APP=mtphp;TrustServerCertificate=1;Encrypt=0;LoginTimeout=15',
            $sqlsrv->dsn([
                'host'                   => '127.0.0.1',
                'port'                   => 1433,
                'dbname'                 => 'demo',
                'appname'                => 'mtphp',
                'trust_server_certificate' => true,
                'encrypt'                => false,
                'login_timeout'          => 15,
            ])
        );
    }

    // ------------------------------------------------------------------
    // 标识符引用
    // ------------------------------------------------------------------

    public function testIdentifierQuotingPerDriver(): void
    {
        $mysql = new MysqlDriver();
        Assert::assertSame('`users`', $mysql->quoteTable('users'));
        Assert::assertSame('`name`', $mysql->quoteColumn('name'));
        Assert::assertSame('`o`.`total`', $mysql->quoteColumn('o.total'));
        Assert::assertSame('*', $mysql->quoteColumn('*'));
        Assert::assertSame('COUNT(*)', $mysql->quoteColumn('COUNT(*)'));

        $pgsql = new PgsqlDriver();
        Assert::assertSame('"users"', $pgsql->quoteTable('users'));
        Assert::assertSame('"name"', $pgsql->quoteColumn('name'));
        Assert::assertSame('"o"."total"', $pgsql->quoteColumn('o.total'));

        $sqlsrv = new SqlsrvDriver();
        Assert::assertSame('[users]', $sqlsrv->quoteTable('users'));
        Assert::assertSame('[name]', $sqlsrv->quoteColumn('name'));
        Assert::assertSame('[o].[total]', $sqlsrv->quoteColumn('o.total'));
        // schema.table 逐段引用
        Assert::assertSame('[dbo].[orders]', $sqlsrv->quoteTable('dbo.orders'));

        $sqlite = new SqliteDriver();
        Assert::assertSame('`users`', $sqlite->quoteTable('users'));
    }

    public function testQuoteFieldsKeepsExpressionsIntact(): void
    {
        $driver = new MysqlDriver();

        $fields = $driver->quoteFields(['id', 'name', 'COUNT(*)', 'o.total', '*']);

        Assert::assertSame('`id`', $fields[0]);
        Assert::assertSame('`name`', $fields[1]);
        Assert::assertSame('COUNT(*)', $fields[2]);
        Assert::assertSame('o.total', $fields[3]);
        Assert::assertSame('*', $fields[4]);
    }

    // ------------------------------------------------------------------
    // LIMIT
    // ------------------------------------------------------------------

    public function testLimitCompilationPerDriver(): void
    {
        $mysql = new MysqlDriver();
        Assert::assertSame(' LIMIT 10', $mysql->compileLimit(10, 0));
        // MySQL 原生写法：LIMIT 偏移量, 行数
        Assert::assertSame(' LIMIT 20, 10', $mysql->compileLimit(10, 20));
        Assert::assertSame('', $mysql->compileLimit(null, 0));
        Assert::assertFalse($mysql->requiresOrderByForLimit());

        // SQLite：标准写法 LIMIT n OFFSET m
        $sqlite = new SqliteDriver();
        Assert::assertSame(' LIMIT 10', $sqlite->compileLimit(10, 0));
        Assert::assertSame(' LIMIT 10 OFFSET 20', $sqlite->compileLimit(10, 20));

        $pgsql = new PgsqlDriver();
        Assert::assertSame(' LIMIT 10', $pgsql->compileLimit(10, 0));
        Assert::assertSame(' LIMIT 10 OFFSET 20', $pgsql->compileLimit(10, 20));

        $sqlsrv = new SqlsrvDriver();
        Assert::assertSame(' OFFSET 20 ROWS FETCH NEXT 10 ROWS ONLY', $sqlsrv->compileLimit(10, 20));
        Assert::assertSame(' OFFSET 0 ROWS FETCH NEXT 10 ROWS ONLY', $sqlsrv->compileLimit(10, 0));
        Assert::assertSame(' OFFSET 20 ROWS', $sqlsrv->compileLimit(null, 20));
        Assert::assertTrue($sqlsrv->requiresOrderByForLimit());
    }

    // ------------------------------------------------------------------
    // UPSERT
    // ------------------------------------------------------------------

    public function testUpsertCompilationPerDriver(): void
    {
        $cols      = ['id', 'name'];
        $uniqueBy  = ['id'];
        $rowCount  = 2;

        $mysql = (new MysqlDriver())->compileUpsert('users', $cols, $uniqueBy, null, $rowCount);
        Assert::assertContains($mysql, 'INSERT INTO `users` (`id`, `name`)');
        Assert::assertContains($mysql, 'ON DUPLICATE KEY UPDATE');
        Assert::assertContains($mysql, '`name` = VALUES(`name`)');

        $sqlite = (new SqliteDriver())->compileUpsert('users', $cols, $uniqueBy, null, $rowCount);
        Assert::assertContains($sqlite, 'INSERT OR REPLACE INTO `users`');
        Assert::assertNotContains($sqlite, 'ON DUPLICATE KEY');

        $pgsql = (new PgsqlDriver())->compileUpsert('users', $cols, $uniqueBy, null, $rowCount);
        Assert::assertContains($pgsql, 'INSERT INTO "users" ("id", "name")');
        Assert::assertContains($pgsql, 'ON CONFLICT ("id") DO UPDATE SET');
        Assert::assertContains($pgsql, '"name" = EXCLUDED."name"');

        $sqlsrv = (new SqlsrvDriver())->compileUpsert('dbo.users', $cols, $uniqueBy, null, $rowCount);
        Assert::assertContains($sqlsrv, 'MERGE INTO [dbo].[users] AS [tgt]');
        Assert::assertContains($sqlsrv, 'USING (VALUES (?, ?), (?, ?)) AS [src] ([id], [name])');
        Assert::assertContains($sqlsrv, 'WHEN MATCHED THEN UPDATE SET');
        Assert::assertContains($sqlsrv, 'WHEN NOT MATCHED THEN INSERT');

        // 只更新指定列
        $partial = (new MysqlDriver())->compileUpsert('users', $cols, $uniqueBy, ['name'], $rowCount);
        Assert::assertContains($partial, 'ON DUPLICATE KEY UPDATE `name` = VALUES(`name`)');
        Assert::assertNotContains($partial, '`id` = VALUES(`id`)');
    }

    // ------------------------------------------------------------------
    // Schema
    // ------------------------------------------------------------------

    public function testSchemaCreatePerDriver(): void
    {
        $bp = new Blueprint('users');
        $bp->id();
        $bp->string('name', 100);
        $bp->integer('age')->default(0);
        $bp->unique('name');

        $mysql = (new MysqlDriver())->compileCreate($bp);
        Assert::assertContains($mysql[0], 'CREATE TABLE `users`');
        Assert::assertContains($mysql[0], '`id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY');
        Assert::assertContains($mysql[0], "`name` VARCHAR(100) NOT NULL");
        Assert::assertContains($mysql[1], 'CREATE UNIQUE INDEX');

        $pgsql = (new PgsqlDriver())->compileCreate($bp);
        Assert::assertContains($pgsql[0], 'CREATE TABLE "users"');
        Assert::assertContains($pgsql[0], '"id" SERIAL PRIMARY KEY');

        $sqlite = (new SqliteDriver())->compileCreate($bp);
        Assert::assertContains($sqlite[0], '`id` INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT');

        $sqlsrv = (new SqlsrvDriver())->compileCreate($bp);
        Assert::assertContains($sqlsrv[0], 'CREATE TABLE [users]');
        Assert::assertContains($sqlsrv[0], '[id] INT IDENTITY(1,1) NOT NULL PRIMARY KEY');
        Assert::assertContains($sqlsrv[0], '[name] NVARCHAR(100) NOT NULL');
    }

    public function testSchemaDropAndHasTablePerDriver(): void
    {
        Assert::assertSame('DROP TABLE IF EXISTS `users`', (new MysqlDriver())->compileDrop('users', true));
        Assert::assertSame('DROP TABLE "users"', (new PgsqlDriver())->compileDrop('users', false));
        Assert::assertSame('DROP TABLE IF EXISTS [users]', (new SqlsrvDriver())->compileDrop('users', true));

        Assert::assertContains((new MysqlDriver())->compileHasTable('users'), 'LIMIT 1');
        Assert::assertContains((new SqlsrvDriver())->compileHasTable('users'), 'SELECT TOP 1 1');
    }

    public function testSchemaRenameDialectDiffers(): void
    {
        $bp = new Blueprint('users');
        $bp->rename('members');

        $mysql = (new MysqlDriver())->compileAlter($bp);
        Assert::assertContains($mysql[0], 'RENAME TABLE `users` TO `members`');

        $sqlite = (new SqliteDriver())->compileAlter($bp);
        Assert::assertContains($sqlite[0], 'ALTER TABLE `users` RENAME TO `members`');

        $sqlsrv = (new SqlsrvDriver())->compileAlter($bp);
        Assert::assertContains($sqlsrv[0], 'sp_rename');
    }

    // ------------------------------------------------------------------
    // 随机排序 / JSON
    // ------------------------------------------------------------------

    public function testRandomAndJsonPerDriver(): void
    {
        Assert::assertSame('RAND()', (new MysqlDriver())->randomFunction());
        Assert::assertSame('RANDOM()', (new SqliteDriver())->randomFunction());
        Assert::assertSame('RANDOM()', (new PgsqlDriver())->randomFunction());
        Assert::assertSame('NEWID()', (new SqlsrvDriver())->randomFunction());

        Assert::assertContains(
            (new MysqlDriver())->jsonExtract('profile', 'age'),
            "JSON_EXTRACT(`profile`, '$.age')"
        );
        Assert::assertContains(
            (new SqliteDriver())->jsonExtract('profile', 'age'),
            "json_extract(`profile`, '$.age')"
        );
        Assert::assertContains(
            (new PgsqlDriver())->jsonExtract('profile', 'user.age'),
            '"profile"->>\'user\'->>\'age\''
        );
        Assert::assertContains(
            (new SqlsrvDriver())->jsonExtract('profile', 'age'),
            "JSON_VALUE([profile], '$.age')"
        );

        // 数值亲和性修正：各驱动用各自的数值类型
        Assert::assertContains((new MysqlDriver())->jsonCast('x'), 'CAST(x AS REAL)');
        Assert::assertContains((new PgsqlDriver())->jsonCast('x'), 'CAST(x AS NUMERIC)');
        Assert::assertContains((new SqlsrvDriver())->jsonCast('x'), 'CAST(x AS FLOAT)');
    }

    // ------------------------------------------------------------------
    // 上层 Query：同一套构造器，按驱动编译出不同 SQL
    // ------------------------------------------------------------------

    public function testQueryCompilesPerDriver(): void
    {
        // MySQL / SQLite：反引号 + LIMIT
        $mysqlSql = $this->compile('mysql', fn (Query $q) => $q->select('id', 'name')->where('age', '>', 18)->limit(10)->offset(20));
        Assert::assertContains($mysqlSql, 'SELECT `id`, `name` FROM `users`');
        Assert::assertContains($mysqlSql, 'WHERE `age` > ?');
        Assert::assertContains($mysqlSql, 'LIMIT 20, 10');

        $sqliteSql = $this->compile('sqlite', fn (Query $q) => $q->select('id')->where('age', '>', 18)->limit(10)->offset(20));
        Assert::assertContains($sqliteSql, 'SELECT `id` FROM `users`');
        Assert::assertContains($sqliteSql, 'LIMIT 10 OFFSET 20');

        // PostgreSQL：双引号
        $pgsqlSql = $this->compile('pgsql', fn (Query $q) => $q->select('id')->where('age', '>', 18));
        Assert::assertContains($pgsqlSql, 'SELECT "id" FROM "users"');
        Assert::assertContains($pgsqlSql, 'WHERE "age" > ?');

        // SQL Server：方括号 + OFFSET/FETCH
        $sqlsrvSql = $this->compile('sqlsrv', fn (Query $q) => $q->select('id')->where('age', '>', 18)->limit(10)->offset(20));
        Assert::assertContains($sqlsrvSql, 'SELECT [id] FROM [users]');
        Assert::assertContains($sqlsrvSql, 'WHERE [age] > ?');
        Assert::assertContains($sqlsrvSql, 'OFFSET 20 ROWS FETCH NEXT 10 ROWS ONLY');
        // SQL Server 的 OFFSET/FETCH 必须配合 ORDER BY，无排序时自动补一条
        Assert::assertContains($sqlsrvSql, 'ORDER BY (SELECT 1)');
    }

    public function testQueryUpsertUsesDriverDialect(): void
    {
        Assert::assertContains($this->compileUpsert('mysql'), 'ON DUPLICATE KEY UPDATE');
        Assert::assertContains($this->compileUpsert('pgsql'), 'ON CONFLICT');
        Assert::assertContains($this->compileUpsert('sqlsrv'), 'MERGE INTO');
        Assert::assertContains($this->compileUpsert('sqlite'), 'INSERT OR REPLACE INTO');
    }

    public function testQueryJsonAndRandomUseDriverDialect(): void
    {
        $mysqlSql = $this->compile('mysql', fn (Query $q) => $q->whereJson('profile', 'age', '>', 18));
        Assert::assertContains($mysqlSql, 'JSON_EXTRACT');
        Assert::assertContains($mysqlSql, 'CAST(');

        $sqlsrvSql = $this->compile('sqlsrv', fn (Query $q) => $q->whereJson('profile', 'age', '>', 18));
        Assert::assertContains($sqlsrvSql, 'JSON_VALUE');

        $pgsqlSql = $this->compile('pgsql', fn (Query $q) => $q->whereJson('profile', 'age', '>', 18));
        Assert::assertContains($pgsqlSql, '->>');

        Assert::assertContains($this->compile('mysql', fn (Query $q) => $q->inRandomOrder()), 'RAND()');
        Assert::assertContains($this->compile('sqlsrv', fn (Query $q) => $q->inRandomOrder()), 'NEWID()');
    }

    // ------------------------------------------------------------------
    // 内部助手
    // ------------------------------------------------------------------

    /**
     * 用指定驱动编译一条 Query，返回 SQL 文本
     */
    private function compile(string $driver, \Closure $build): string
    {
        $query = new Query(new DriverProbeConnector($driver));
        $query->table('users');
        $build($query);
        [$sql] = $query->compile();
        return $sql;
    }

    /**
     * 用指定驱动执行一条 UPSERT，返回实际下发的 SQL 文本
     */
    private function compileUpsert(string $driver): string
    {
        $conn  = new DriverProbeConnector($driver);
        $query = new Query($conn);
        $query->table('users');
        $query->upsert([
            ['id' => 1, 'name' => 'a'],
            ['id' => 2, 'name' => 'b'],
        ], ['id']);
        return $conn->lastSql;
    }
}
