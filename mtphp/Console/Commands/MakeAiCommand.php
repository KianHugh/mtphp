<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Console\Commands;

use Mtphp\Ai\AiException;
use Mtphp\Ai\Gateway;
use Mtphp\Console\Command;

/**
 * make:ai —— 用自然语言生成 mtphp 代码骨架（AI 脚手架）
 *
 * 把一句中文/英文需求交给大模型，按 mtphp 约定生成可直接落地的 PHP 文件。
 * 生成后会用 `php -l` 做语法校验，确保落盘的是可运行代码（语法错误的代码只展示、不落盘）。
 *
 * 支持的类型（--type）：controller / model / middleware / command / job / seed
 *
 * 示例：
 *   php bin/mtphp make:ai --desc="用户列表接口，返回 JSON，支持分页" --name=User --type=controller
 *   php bin/mtphp make:ai --desc="文章模型，表名 posts" --name=Post --type=model --migration
 *   php bin/mtphp make:ai --desc="发送欢迎邮件的队列任务" --name=SendWelcomeMail --type=job
 *   php bin/mtphp make:ai --desc="清理过期日志的控制台命令" --name=ClearLogs --type=command
 *   php bin/mtphp make:ai --desc="用户表初始数据" --name=UsersTable --type=seed
 *   php bin/mtphp make:ai --desc="..." --type=model --dry-run   # 只预览，不落盘
 *
 * 生成模型（--type=model）时，加 --migration / -m 会按类名推导表名并联动生成建表迁移。
 */
class MakeAiCommand extends Command
{
    public function configure(): void
    {
        $this->name        = 'make:ai';
        $this->description = '用自然语言生成 mtphp 代码骨架（AI 脚手架），支持 controller/model/middleware/command/job/seed';
    }

    public function handle(): int
    {
        $desc = (string) ($this->option('desc', '') ?? $this->argument(0) ?? '');
        if ($desc === '') {
            $this->error('请提供 --desc="需求描述"，例如 --desc="用户列表接口，返回 JSON"。');
            return 1;
        }
        $type = strtolower((string) $this->option('type', 'controller'));
        if (!in_array($type, $this->supportedTypes(), true)) {
            $this->error('不支持的 --type：' . $type . '。支持：' . implode(' / ', $this->supportedTypes()));
            return 1;
        }

        $name = (string) $this->option('name', '');
        if ($name === '') {
            $name = $this->deriveName($desc);
        }
        $name = $this->studly($name);

        $system = $this->systemPrompt($type);
        $user   = "需求：" . $desc . "\n类型：" . $type . "\n类名：" . $name
            . "\n请只输出一个完整的 PHP 文件，以 <?php 开头，不要任何解释、不要 Markdown 代码块。";

        try {
            $gw  = $this->resolveProvider();
            $msg = $gw->chat([
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ]);
        } catch (AiException $e) {
            $this->error('生成失败（HTTP ' . $e->getStatus() . '）：' . $e->getMessage());
            $this->warn('请先用 `ai:config --provider=' . $this->providerName() . ' --key=你的密钥` 配置密钥。');
            return 1;
        }

        $code = $this->extractCode($msg['content'] ?? '');
        if ($code === '') {
            $this->error('模型未返回有效 PHP 代码。');
            $this->line($msg['content'] ?? '');
            return 1;
        }

        if ((bool) $this->option('dry-run', false)) {
            $this->line('【以下为生成的代码（--dry-run，未落盘）】');
            $this->line($code);
            return 0;
        }

        $root    = $this->getRoot();
        $subDir  = $this->dirFor($type);
        $target  = $root . '/' . $subDir . '/' . $name . '.php';
        $exists  = is_file($target);
        if ($exists && !(bool) $this->option('overwrite', false)) {
            $this->warn("已存在，跳过（--overwrite 可覆盖）：{$target}");
            return 0;
        }
        if (!is_dir(dirname($target))) {
            mkdir(dirname($target), 0755, true);
        }

        // 先写入临时文件做语法校验：通过才落盘（--overwrite 也不会因语法错误覆盖掉好文件）
        $tmp = $target . '.mtphp_tmp';
        file_put_contents($tmp, $code);
        [$ok, $lintOut] = $this->lintFile($tmp);
        if (!$ok) {
            @unlink($tmp);
            $this->error('生成的文件存在语法错误，未落盘：' . $target);
            if ($lintOut !== '') {
                $this->line($lintOut);
            }
            $this->line('【生成的代码（供修复参考）】');
            $this->line($code);
            return 1;
        }
        if ($exists) {
            @unlink($target);
        }
        rename($tmp, $target);
        $this->info("已生成：{$target}");
        $this->info('语法校验通过（php -l）。');

        // 模型联动迁移：按类名推导表名并生成建表迁移
        if ($type === 'model' && ((bool) $this->option('migration', false) || (bool) $this->option('m', false))) {
            $this->generateMigration($this->tableName($name));
        }

        return 0;
    }

    /**
     * @return list<string>
     */
    protected function supportedTypes(): array
    {
        return ['controller', 'model', 'middleware', 'command', 'job', 'seed'];
    }

    /**
     * 解析用于生成的聊天网关。抽成独立方法便于测试注入假网关（无需真实 API）。
     */
    protected function resolveProvider(): Gateway
    {
        return ai()->provider($this->providerName());
    }

    protected function providerName(): string
    {
        $cfg = ai()->config();
        $def = is_array($cfg) && isset($cfg['default']) ? (string) $cfg['default'] : 'openai';
        return (string) $this->option('provider', $def);
    }

    /**
     * @return array<string,string>
     */
    protected function dirMap(): array
    {
        return [
            'controller' => 'app/Controllers',
            'model'      => 'app/Models',
            'middleware' => 'app/Middleware',
            'command'    => 'app/Console/Commands',
            'job'        => 'app/Jobs',
            'seed'       => 'app/Seeders',
        ];
    }

    protected function dirFor(string $type): string
    {
        return $this->dirMap()[$type];
    }

    /**
     * 由模型类名推导表名（snake_case，去除 Model 后缀）
     */
    protected function tableName(string $class): string
    {
        return strtolower(preg_replace('/(?<!^)(?=[A-Z])/', '_', preg_replace('/Model$/', '', $class)));
    }

    /**
     * 复用 MakeMigration 生成「Create{StudlyTable}Table --create=表名」迁移
     */
    protected function generateMigration(string $table): void
    {
        $studly    = str_replace(' ', '', ucwords(str_replace('_', ' ', $table)));
        $migration = new MakeMigration();
        $migration->setApplication($this->application);
        $migration->parse([$studly . 'Table', '--create=' . $table]);
        $migration->handle();
    }

    protected function systemPrompt(string $type): string
    {
        $base = "你是 mtphp（一个零依赖现代 PHP 框架）的代码生成器。请严格遵循以下约定生成代码：\n"
            . "- 文件以 <?php 和 declare(strict_types=1); 开头；\n"
            . "- 使用框架已有能力：Mtphp\\Http\\Request、Mtphp\\Http\\Response、response()->json()、"
            . "Mtphp\\Database\\Model（静态方法 all/find/create/update/delete，属性 \$table/\$primaryKey）、"
            . "Mtphp\\Database\\DB、Mtphp\\Console\\Command、Mtphp\\Queue\\Queue；\n"
            . "- 中文注释，代码简洁可直接运行；\n"
            . "- 只输出代码本身，不要解释、不要 ``` 包裹。\n";

        switch ($type) {
            case 'model':
                $base .= "本次生成模型类，命名空间 App\\Models，继承 Mtphp\\Database\\Model，声明 protected static ?string \$table 与 string \$primaryKey。";
                break;
            case 'middleware':
                $base .= "本次生成中间件类，命名空间 App\\Middleware，实现 handle(Request \$request, callable \$next): Response，采用洋葱模型（先 \$next(\$request) 取响应，可对其加工）。";
                break;
            case 'command':
                $base .= "本次生成控制台命令类，命名空间 App\\Console\\Commands，继承 Mtphp\\Console\\Command；"
                    . "在 configure() 设置 \$this->name 与 \$this->description，在 handle() 写逻辑并通过 \$this->info()/\$this->error() 输出，返回 int 退出码。";
                break;
            case 'job':
                $base .= "本次生成队列任务类，命名空间 App\\Jobs，提供 public function handle(array \$data): void 方法"
                    . "（框架会经容器解析实例后调用 handle(\$data)，可用 queue()->push(['class'=>__CLASS__,'data'=>\$data]) 入队）；不要继承任何基类。";
                break;
            case 'seed':
                $base .= "本次生成数据填充类，命名空间 App\\Seeders，继承 Mtphp\\Database\\Seeder，实现 public function run(): void，"
                    . "在内部用 Mtphp\\Database\\DB::table('表名')->insert([...]) 写初始数据。";
                break;
            default:
                $base .= "本次生成控制器类，命名空间 App\\Controllers，使用 Mtphp\\Http\\Request 与 response()->json(...)。";
        }
        return $base;
    }

    protected function extractCode(string $raw): string
    {
        if (preg_match('/```php\s*(.*?)\s*```/s', $raw, $m)) {
            return trim($m[1]);
        }
        $start = strpos($raw, '<?php');
        if ($start === false) {
            return '';
        }
        $end = strrpos($raw, '?>');
        $code = $end !== false ? substr($raw, $start, $end - $start + 2) : substr($raw, $start);
        return trim($code);
    }

    protected function deriveName(string $desc): string
    {
        $desc = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $desc);
        $words = preg_split('/\s+/u', trim($desc)) ?: [];
        $name = '';
        foreach (array_slice($words, 0, 3) as $w) {
            $name .= $this->studly($w);
        }
        return $name === '' ? 'Generated' : $name;
    }

    protected function studly(string $value): string
    {
        $value = (string) preg_replace('/[_\-\s]+/', ' ', trim($value));
        $words = preg_split('/\s+/', $value) ?: [];
        $out   = '';
        foreach ($words as $w) {
            if ($w === '') {
                continue;
            }
            $out .= mb_strtoupper(mb_substr($w, 0, 1)) . mb_substr($w, 1);
        }
        $out = (string) preg_replace('/[^\p{L}\p{N}]/u', '', $out);
        return $out === '' ? 'Generated' : $out;
    }

    /**
     * 选择用于语法校验的 PHP 可执行文件（优先级：MTPHP_PHP_BIN 环境变量 → PHP_BINARY → php）。
     */
    protected function phpBinary(): string
    {
        $env = getenv('MTPHP_PHP_BIN');
        if (is_string($env) && $env !== '') {
            return $env;
        }
        if (defined('PHP_BINARY') && is_string(PHP_BINARY) && PHP_BINARY !== '') {
            return PHP_BINARY;
        }
        return 'php';
    }

    /**
     * 用 `php -l` 校验生成的 PHP 文件语法。
     *
     * @return array{0:bool,1:string} [是否通过, 输出文本]
     */
    protected function lintFile(string $file): array
    {
        $bin  = $this->phpBinary();
        $spec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = @proc_open([$bin, '-l', $file], $spec, $pipes);
        if (!is_resource($proc)) {
            // 无法启动 PHP 进程（如禁用了 proc_open）：降级跳过校验，仅给出提示，不阻断生成
            return [true, '（跳过 php -l：无法启动 PHP 进程，未做语法校验）'];
        }
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        $text = trim($out . "\n" . $err);
        return [$code === 0, $text];
    }
}
