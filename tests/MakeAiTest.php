<?php
declare(strict_types=1);

/**
 * make:ai 增强离线测试（无需真实 AI）：
 *   - 支持更多类型（controller/model/middleware/command/job/seed）与对应目录
 *   - 每种类型生成的系统提示词包含正确的命名空间约定
 *   - 代码提取（Markdown / 裸 PHP）
 *   - 类名推导（deriveName / studly）
 *   - 落盘前 php -l 语法校验（合法通过、非法拦截不落盘）
 *   - 模型联动迁移（--migration 按类名推导表名生成建表迁移）
 * 用假网关离线验证「生成即可用」闭环。
 */

use Mtphp\Ai\Gateway;
use Mtphp\Console\Application;
use Mtphp\Console\Commands\MakeAiCommand;
use Mtphp\Console\Commands\MakeMigration;
use Mtphp\Testing\Assert;
use Mtphp\Testing\TestCase;

/**
 * 网络无关网关：chat 直接返回预设的合法 PHP 片段，不经过任何 HTTP。
 */
class FixedGateway extends Gateway
{
    private string $content;

    public function __construct(string $content)
    {
        $this->content = $content;
        parent::__construct('https://example.com/v1', 'test-key', 'test-model', [], null, []);
    }

    public function chat(array $messages, array $params = []): array
    {
        return ['role' => 'assistant', 'content' => $this->content];
    }
}

/**
 * 测试用命令：把网关替换成假网关，避免真实 API 调用。
 */
class TestMakeAiCommand extends MakeAiCommand
{
    private Gateway $gw;

    public function setFakeGateway(Gateway $gw): void
    {
        $this->gw = $gw;
    }

    protected function resolveProvider(): Gateway
    {
        return $this->gw;
    }
}

/**
 * 调用受保护方法的反射助手。
 *
 * @return mixed
 */
function makeAiInvoke(MakeAiCommand $cmd, string $method, array $args = [])
{
    $r = new ReflectionMethod(MakeAiCommand::class, $method);
    $r->setAccessible(true);
    return $r->invokeArgs($cmd, $args);
}

class MakeAiTest extends TestCase
{
    private string $root;

    private function samplePhp(): string
    {
        return "<?php\ndeclare(strict_types=1);\n\nnamespace App\\Models;\n\n"
            . "use Mtphp\\Database\\Model;\n\nclass User extends Model\n{\n"
            . "    protected static ?string \$table = 'users';\n}\n";
    }

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mtphp_makeai_' . uniqid('', true);
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->rmrf($this->root);
    }

    private function rmrf(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir) ?: [];
        foreach ($items as $it) {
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

    public function testSupportedTypesAndDirMap(): void
    {
        $cmd = new MakeAiCommand();
        $types = makeAiInvoke($cmd, 'supportedTypes');
        Assert::assertEquals(
            ['controller', 'model', 'middleware', 'command', 'job', 'seed'],
            $types
        );
        Assert::assertEquals('app/Console/Commands', makeAiInvoke($cmd, 'dirFor', ['command']));
        Assert::assertEquals('app/Jobs', makeAiInvoke($cmd, 'dirFor', ['job']));
        Assert::assertEquals('app/Seeders', makeAiInvoke($cmd, 'dirFor', ['seed']));
        Assert::assertEquals('app/Models', makeAiInvoke($cmd, 'dirFor', ['model']));
    }

    public function testSystemPromptMentionsCorrectNamespacePerType(): void
    {
        $cmd = new MakeAiCommand();
        $cases = [
            'command'    => 'App\\Console\\Commands',
            'job'        => 'App\\Jobs',
            'seed'       => 'App\\Seeders',
            'model'      => 'App\\Models',
            'middleware' => 'App\\Middleware',
            'controller' => 'App\\Controllers',
        ];
        foreach ($cases as $type => $ns) {
            $prompt = makeAiInvoke($cmd, 'systemPrompt', [$type]);
            Assert::assertContains($prompt, $ns, "{$type} 提示词应包含 {$ns}");
            Assert::assertContains($prompt, 'declare(strict_types=1)', "{$type} 提示词应约束严格类型");
        }
    }

    public function testExtractCodeStripsMarkdownAndBare(): void
    {
        $cmd = new MakeAiCommand();
        $md  = "```php\n<?php echo 1; ?>\n```";
        Assert::assertEquals('<?php echo 1; ?>', makeAiInvoke($cmd, 'extractCode', [$md]));

        $bare = "好的，代码如下：\n<?php\necho 2;\n?>\n如有疑问问我。";
        Assert::assertEquals("<?php\necho 2;\n?>", makeAiInvoke($cmd, 'extractCode', [$bare]));

        Assert::assertEquals('', makeAiInvoke($cmd, 'extractCode', ['没有任何代码']));
    }

    public function testDeriveNameAndStudly(): void
    {
        $cmd = new MakeAiCommand();
        $name = makeAiInvoke($cmd, 'deriveName', ['用户 列表 接口']);
        Assert::assertTrue($name !== '' && $name !== 'Generated', '应能由中文描述推导类名');

        Assert::assertEquals('UserProfile', makeAiInvoke($cmd, 'studly', ['user-profile']));
        Assert::assertEquals('SendWelcomeMail', makeAiInvoke($cmd, 'studly', ['send_welcome_mail']));
        Assert::assertEquals('ClearLogs', makeAiInvoke($cmd, 'studly', ['ClearLogs']));
    }

    public function testTableNameDerivation(): void
    {
        $cmd = new MakeAiCommand();
        Assert::assertEquals('user', makeAiInvoke($cmd, 'tableName', ['User']));
        Assert::assertEquals('order_item', makeAiInvoke($cmd, 'tableName', ['OrderItem']));
        Assert::assertEquals('post', makeAiInvoke($cmd, 'tableName', ['PostModel']));
    }

    public function testLintPassesValidFile(): void
    {
        $cmd = new MakeAiCommand();
        $file = $this->root . '/valid.php';
        file_put_contents($file, "<?php\nreturn 1;\n");
        [$ok, $out] = makeAiInvoke($cmd, 'lintFile', [$file]);
        Assert::assertTrue($ok, '合法 PHP 应通过 php -l；输出：' . $out);
    }

    public function testLintDetectsSyntaxError(): void
    {
        $cmd = new MakeAiCommand();
        $file = $this->root . '/broken.php';
        file_put_contents($file, "<?php\necho ;\n");
        [$ok, $out] = makeAiInvoke($cmd, 'lintFile', [$file]);
        Assert::assertFalse($ok, '语法错误应被 php -l 拦截');
        Assert::assertTrue(stripos($out, 'error') !== false, 'lint 输出应包含 error：' . $out);
    }

    private function runMakeAi(string $type, array $extra = []): TestMakeAiCommand
    {
        $app = new Application($this->root);
        $app->add(new MakeMigration());
        $cmd = new TestMakeAiCommand();
        $cmd->setApplication($app);
        $cmd->setFakeGateway(new FixedGateway($this->samplePhp()));
        $args = array_merge(['--desc=测试', '--name=User', '--type=' . $type], $extra);
        $cmd->parse($args);
        $rc = $cmd->handle();
        Assert::assertSame(0, $rc, 'make:ai 应成功返回 0');
        return $cmd;
    }

    public function testGeneratesControllerOffline(): void
    {
        $this->runMakeAi('controller');
        Assert::assertTrue(is_file($this->root . '/app/Controllers/User.php'), '应生成控制器文件');
    }

    public function testGeneratesJobOffline(): void
    {
        $this->runMakeAi('job');
        Assert::assertTrue(is_file($this->root . '/app/Jobs/User.php'), '应生成 Job 文件');
    }

    public function testGeneratesSeedOffline(): void
    {
        $this->runMakeAi('seed');
        Assert::assertTrue(is_file($this->root . '/app/Seeders/User.php'), '应生成 Seeder 文件');
    }

    public function testGeneratesCommandOffline(): void
    {
        $this->runMakeAi('command');
        Assert::assertTrue(is_file($this->root . '/app/Console/Commands/User.php'), '应生成命令文件');
    }

    public function testModelGeneratesMigrationWhenFlagSet(): void
    {
        $this->runMakeAi('model', ['--migration']);
        Assert::assertTrue(is_file($this->root . '/app/Models/User.php'), '应生成模型文件');

        $migrations = glob($this->root . '/database/migrations/*_user_table.php') ?: [];
        Assert::assertSame(1, count($migrations), '应联动生成 create_users_table 迁移');
    }

    public function testModelSkipsMigrationByDefault(): void
    {
        $this->runMakeAi('model');
        Assert::assertTrue(is_file($this->root . '/app/Models/User.php'), '应生成模型文件');
        $migrations = glob($this->root . '/database/migrations/*.php') ?: [];
        Assert::assertSame(0, count($migrations), '未加 --migration 时不应生成迁移');
    }

    public function testSyntaxErrorIsNotWrittenToDisk(): void
    {
        $app = new Application($this->root);
        $cmd = new TestMakeAiCommand();
        $cmd->setApplication($app);
        // 故意返回语法错误的 PHP
        $cmd->setFakeGateway(new FixedGateway("<?php\necho ;\n"));
        $cmd->parse(['--desc=测试', '--name=Bad', '--type=controller']);
        $rc = $cmd->handle();
        Assert::assertSame(1, $rc, '语法错误应返回 1');
        Assert::assertFalse(is_file($this->root . '/app/Controllers/Bad.php'), '语法错误的文件不应落盘');
    }
}
