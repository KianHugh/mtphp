<?php
declare(strict_types=1);

/**
 * mcp 命令工具扩军离线测试（无需真实 MCP 客户端 / 真实 AI）：
 *   - toolDefs 包含新增的 read_file / run_sql / ai_chat
 *   - read_file：根内可读、越界/非法路径被拒、缺失文件报错
 *   - run_sql：只读判定 + 真实内存 SQLite 执行 SELECT 返回行
 *   - ai_chat：未配置密钥时给出友好提示
 */

use Mtphp\Console\Application;
use Mtphp\Console\Commands\McpCommand;
use Mtphp\Database\DB;
use Mtphp\Testing\Assert;
use Mtphp\Testing\TestCase;
use Tests\SqliteConnector;
use function Tests\sqliteResolver;

/**
 * 调用受保护方法的反射助手。
 *
 * @return mixed
 */
function mcpInvoke(McpCommand $cmd, string $method, array $args = [])
{
    $r = new ReflectionMethod(McpCommand::class, $method);
    $r->setAccessible(true);
    return $r->invokeArgs($cmd, $args);
}

class McpTest extends TestCase
{
    private string $root;

    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mtphp_mcp_' . uniqid('', true);
        mkdir($this->root . '/app/Controllers', 0777, true);
        // 规范化（Windows 上 sys_get_temp_dir 返回 8.3 短路径，需与 realpath 一致，否则 safePath 前缀校验失真）
        $real = realpath($this->root);
        if ($real !== false) {
            $this->root = $real;
        }
        file_put_contents($this->root . '/app/Controllers/User.php', "<?php\n// hello\nreturn 1;\n");

        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->exec('CREATE TABLE t_demo (id INTEGER, name TEXT)');
        $this->pdo->exec("INSERT INTO t_demo (id, name) VALUES (1, 'a'), (2, 'b'), (3, 'c')");
        DB::setResolver(sqliteResolver($this->pdo));
    }

    protected function tearDown(): void
    {
        DB::flush();
        $this->rmrf($this->root);
    }

    private function rmrf(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $it) {
            if ($it === '.' || $it === '..') {
                continue;
            }
            $p = $dir . '/' . $it;
            if (is_dir($p)) {
                $this->rmrf($p);
            } else {
                unlink($p);
            }
        }
        rmdir($dir);
    }

    private function cmd(): McpCommand
    {
        $cmd = new McpCommand();
        $cmd->setApplication(new Application($this->root));
        return $cmd;
    }

    public function testToolDefsIncludeNewTools(): void
    {
        $defs  = mcpInvoke($this->cmd(), 'toolDefs');
        $names = array_map(static fn (array $d): string => (string) $d['name'], $defs);
        foreach (['mtphp_read_file', 'mtphp_run_sql', 'mtphp_ai_chat'] as $n) {
            Assert::assertTrue(in_array($n, $names, true), '工具清单应包含 ' . $n);
        }
    }

    public function testReadFileReadsWithinRoot(): void
    {
        $out = mcpInvoke($this->cmd(), 'toolReadFile', ['app/Controllers/User.php']);
        Assert::assertContains($out, 'hello');
    }

    public function testReadFileRejectsTraversal(): void
    {
        $out = mcpInvoke($this->cmd(), 'toolReadFile', ['../etc/passwd']);
        Assert::assertContains($out, '拒绝访问');
    }

    public function testReadFileRejectsMissing(): void
    {
        $out = mcpInvoke($this->cmd(), 'toolReadFile', ['nope.php']);
        Assert::assertContains($out, '文件不存在');
    }

    public function testSafePathBlocksAbsoluteOutsideRoot(): void
    {
        $safe = mcpInvoke($this->cmd(), 'safePath', [$this->root, 'C:\\Windows\\system32\\drivers\\etc\\hosts']);
        Assert::assertNull($safe, '绝对越界路径应被拒绝');
    }

    public function testIsReadOnlySqlJudgesCorrectly(): void
    {
        Assert::assertTrue(mcpInvoke($this->cmd(), 'isReadOnlySql', ['SELECT * FROM users']));
        Assert::assertTrue(mcpInvoke($this->cmd(), 'isReadOnlySql', ['  show tables']));
        Assert::assertTrue(mcpInvoke($this->cmd(), 'isReadOnlySql', ['EXPLAIN SELECT 1']));
        Assert::assertFalse(mcpInvoke($this->cmd(), 'isReadOnlySql', ['insert into t values (1)']));
        Assert::assertFalse(mcpInvoke($this->cmd(), 'isReadOnlySql', ['update t set x=1']));
        Assert::assertFalse(mcpInvoke($this->cmd(), 'isReadOnlySql', ['delete from t']));
        Assert::assertFalse(mcpInvoke($this->cmd(), 'isReadOnlySql', ['drop table t']));
    }

    public function testRunSqlRejectsWriteStatement(): void
    {
        $out = mcpInvoke($this->cmd(), 'toolRunSql', ['DELETE FROM t_demo', 50]);
        Assert::assertContains($out, '仅允许只读查询');
    }

    public function testRunSqlExecutesReadQuery(): void
    {
        $out = mcpInvoke($this->cmd(), 'toolRunSql', ['SELECT * FROM t_demo', 50]);
        Assert::assertContains($out, '返回 3 行');
        Assert::assertContains($out, '"a"');
    }

    public function testAiChatReportsMissingKey(): void
    {
        // openai 供应商在 config/ai.php 中默认无密钥 → 命中“未配置”分支，无需真实网络
        $out = mcpInvoke($this->cmd(), 'toolAiChat', ['你好', '', 'openai']);
        Assert::assertContains($out, '未配置 AI 密钥');
    }

    public function testHandleToolRoutesNewTools(): void
    {
        $out = mcpInvoke($this->cmd(), 'handleTool', ['mtphp_read_file', ['path' => 'app/Controllers/User.php']]);
        Assert::assertContains($out, 'hello');
    }
}
