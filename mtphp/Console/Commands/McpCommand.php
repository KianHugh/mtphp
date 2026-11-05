<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Console\Commands;

use Mtphp\Console\Command;

/**
 * mcp —— 启动 mtphp 的 MCP（Model Context Protocol）服务（stdio 传输）
 *
 * 让 Claude Desktop / Cursor 等 AI 编程助手“驾驶”mtphp：列出路由、生成模型、
 * 执行迁移、解释报错。这是让 AI 时代开发者“默认选择 mtphp”的差异化入口。
 *
 * 配置到客户端（以 Claude Desktop 为例）的 command：
 *   php bin/mtphp mcp
 * 采用标准 stdio JSON-RPC 2.0 传输（Content-Length 分帧）。
 */
class McpCommand extends Command
{
    /** @var resource|null */
    protected $out;

    public function configure(): void
    {
        $this->name        = 'mcp';
        $this->description = '启动 mtphp 的 MCP 服务（stdio，供 AI 编程助手调用）';
    }

    public function handle(): int
    {
        $in  = fopen('php://stdin', 'rb');
        $out = fopen('php://stdout', 'wb');
        if ($in === false || $out === false) {
            $this->error('无法打开 stdio 流（MCP 需要以子进程方式由客户端启动）。');
            return 1;
        }
        $this->out = $out;

        while (true) {
            $req = $this->readMessage($in);
            if ($req === null) {
                break; // 客户端断开（EOF）
            }
            $resp = $this->dispatch($req);
            if ($resp !== null) {
                $this->writeMessage($resp);
            }
        }
        return 0;
    }

    /**
     * 读取一条 JSON-RPC 消息（Content-Length 分帧）
     *
     * @return array<string,mixed>|null null 表示 EOF
     */
    protected function readMessage($in): ?array
    {
        $headers = [];
        while (true) {
            $line = fgets($in);
            if ($line === false) {
                return null;
            }
            $line = rtrim($line, "\r\n");
            if ($line === '') {
                break; // 头部结束
            }
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $headers[trim($k)] = trim($v);
            }
        }
        $len = (int) ($headers['Content-Length'] ?? 0);
        if ($len <= 0) {
            return null;
        }
        $body = '';
        while (strlen($body) < $len) {
            $chunk = fread($in, $len - strlen($body));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $body .= $chunk;
        }
        $decoded = json_decode($body, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<string,mixed> $resp
     */
    protected function writeMessage(array $resp): void
    {
        $json = (string) json_encode($resp, JSON_UNESCAPED_UNICODE);
        fwrite($this->out, 'Content-Length: ' . strlen($json) . "\r\n\r\n" . $json);
        fflush($this->out);
    }

    /**
     * @param array<string,mixed> $req
     * @return array<string,mixed>|null
     */
    protected function dispatch(array $req): ?array
    {
        $method = (string) ($req['method'] ?? '');
        $id     = $req['id'] ?? null;

        // 通知类（无 id）不回复
        if ($id === null) {
            return null;
        }

        switch ($method) {
            case 'initialize':
                return $this->rpc($id, $this->initializeResult());
            case 'ping':
                return $this->rpc($id, new \stdClass());
            case 'tools/list':
                return $this->rpc($id, ['tools' => $this->toolDefs()]);
            case 'tools/call':
                return $this->rpc($id, $this->toolCall((array) ($req['params'] ?? [])));
            default:
                return $this->rpcError($id, -32601, 'Method not found: ' . $method);
        }
    }

    /**
     * @param mixed $result
     * @return array<string,mixed>
     */
    protected function rpc($id, $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /**
     * @return array<string,mixed>
     */
    protected function rpcError($id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }

    /**
     * @return array<string,mixed>
     */
    protected function initializeResult(): array
    {
        return [
            'protocolVersion' => '2024-11-05',
            'capabilities'    => ['tools' => new \stdClass()],
            'serverInfo'      => ['name' => 'mtphp-mcp', 'version' => '1.0.0'],
        ];
    }

    /**
     * @return list<array<string,mixed>>
     */
    protected function toolDefs(): array
    {
        return [
            [
                'name'        => 'mtphp_list_routes',
                'description' => '列出当前 mtphp 应用已注册的全部路由（方法 + 路径 + 动作）',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()],
            ],
            [
                'name'        => 'mtphp_make_model',
                'description' => '按数据表名生成一个 mtphp 模型类（App\\Models）',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'table' => ['type' => 'string', 'description' => '数据表名，如 users'],
                        'name'  => ['type' => 'string', 'description' => '模型类名（可选，缺省由表名推导）'],
                    ],
                    'required' => ['table'],
                ],
            ],
            [
                'name'        => 'mtphp_run_migration',
                'description' => '执行尚未运行过的数据库迁移（database/migrations 目录）',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()],
            ],
            [
                'name'        => 'mtphp_explain_error',
                'description' => '解释一条 PHP / mtphp 报错信息，结合框架给出排查步骤（已配置 AI 密钥时调用模型）',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'message' => ['type' => 'string', 'description' => '错误文本'],
                        'context' => ['type' => 'string', 'description' => '可选上下文（文件/堆栈片段）'],
                    ],
                    'required' => ['message'],
                ],
            ],
            [
                'name'        => 'mtphp_read_file',
                'description' => '读取项目内某个文本文件的全部内容（仅限项目根目录内，用于让 AI 阅读源码/配置/文档，已做目录穿越防护）',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'path' => ['type' => 'string', 'description' => '相对于项目根的文件路径，如 app/Controllers/User.php 或 config/database.php'],
                    ],
                    'required' => ['path'],
                ],
            ],
            [
                'name'        => 'mtphp_run_sql',
                'description' => '以只读方式执行一条 SQL 查询（仅允许 SELECT/SHOW/EXPLAIN/DESCRIBE/WITH/PRAGMA，禁止写入/删改/DDL，自动限制返回行数），用于让 AI 探查数据结构与样本数据',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'sql'   => ['type' => 'string', 'description' => '只读 SQL 语句'],
                        'limit' => ['type' => 'integer', 'description' => '最多返回行数（默认 50）'],
                    ],
                    'required' => ['sql'],
                ],
            ],
            [
                'name'        => 'mtphp_ai_chat',
                'description' => '向已配置的 AI 供应商发起一次对话（需先 ai:config 配置密钥），让 AI 编程助手借助大模型能力回答 mtphp 相关问题',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'message'  => ['type' => 'string', 'description' => '提问内容'],
                        'system'   => ['type' => 'string', 'description' => '可选系统提示词'],
                        'provider' => ['type' => 'string', 'description' => '可选供应商名（缺省用 default）'],
                    ],
                    'required' => ['message'],
                ],
            ],
        ];
    }

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    protected function toolCall(array $params): array
    {
        $name = (string) ($params['name'] ?? '');
        $args = (array) ($params['arguments'] ?? []);
        try {
            $text = $this->handleTool($name, $args);
            return ['content' => [['type' => 'text', 'text' => $text]], 'isError' => false];
        } catch (\Throwable $e) {
            return ['content' => [['type' => 'text', 'text' => '工具执行出错：' . $e->getMessage()]], 'isError' => true];
        }
    }

    /**
     * @param array<string,mixed> $args
     */
    protected function handleTool(string $name, array $args): string
    {
        switch ($name) {
            case 'mtphp_list_routes':
                return $this->toolListRoutes();
            case 'mtphp_make_model':
                return $this->toolMakeModel((string) ($args['table'] ?? ''), (string) ($args['name'] ?? ''));
            case 'mtphp_run_migration':
                return $this->toolRunMigration();
            case 'mtphp_explain_error':
                return $this->toolExplainError((string) ($args['message'] ?? ''), (string) ($args['context'] ?? ''));
            case 'mtphp_read_file':
                return $this->toolReadFile((string) ($args['path'] ?? ''));
            case 'mtphp_run_sql':
                return $this->toolRunSql((string) ($args['sql'] ?? ''), (int) ($args['limit'] ?? 50));
            case 'mtphp_ai_chat':
                return $this->toolAiChat(
                    (string) ($args['message'] ?? ''),
                    (string) ($args['system'] ?? ''),
                    (string) ($args['provider'] ?? '')
                );
            default:
                return '未知工具：' . $name;
        }
    }

    protected function toolListRoutes(): string
    {
        $app = \Mtphp\App::instance();
        if ($app === null) {
            return '当前 MCP 会话未绑定 mtphp 应用（请在项目根目录启动 mcp）。';
        }
        $routes = $app->router()->getRoutes();
        if (!is_array($routes) || $routes === []) {
            return '当前应用未注册任何路由。';
        }
        $lines = [];
        foreach ($routes as $r) {
            if (is_array($r) && isset($r['method'], $r['uri'])) {
                $lines[] = ($r['method'] ?? '?') . ' ' . $r['uri'];
            } else {
                $lines[] = json_encode($r, JSON_UNESCAPED_UNICODE);
            }
        }
        return '共 ' . count($routes) . " 条路由：\n" . implode("\n", $lines);
    }

    protected function toolMakeModel(string $table, string $name): string
    {
        if ($table === '') {
            return '缺少参数 table（数据表名）。';
        }
        if ($name === '') {
            $name = $this->studly($table);
        } else {
            $name = $this->studly($name);
        }
        $root = $this->getRoot();
        $dir  = $root . '/app/Models';
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $file = $dir . '/' . $name . '.php';
        if (is_file($file)) {
            return '模型已存在：' . $file;
        }
        $code = "<?php\ndeclare(strict_types=1);\n\n// 版权所有 (c) 武汉麦麦心选网络科技有限公司\n\nnamespace App\\Models;\n\nuse Mtphp\\Database\\Model;\n\n/**\n * {$name}（由 mcp mtphp_make_model 生成）\n */\nclass {$name} extends Model\n{\n    protected static ?string \$table = '" . $table . "';\n    protected static string \$primaryKey = 'id';\n}\n";
        file_put_contents($file, $code);
        return '已生成模型：' . $file;
    }

    protected function toolRunMigration(): string
    {
        $app = \Mtphp\App::instance();
        if ($app === null) {
            return '当前 MCP 会话未绑定 mtphp 应用（请在项目根目录启动 mcp）。';
        }
        try {
            $conn   = \Mtphp\Database\DB::connection();
            $driver = method_exists($conn, 'getDriver') ? $conn->getDriver() : 'mysql';
            $migrator = new \Mtphp\Database\Migrator($conn, $driver);
            $ran = $migrator->run([$this->getRoot() . '/database/migrations']);
            return $ran === [] ? '没有需要执行的迁移。' : '已执行迁移：' . implode(', ', $ran);
        } catch (\Throwable $e) {
            return '执行迁移失败：' . $e->getMessage();
        }
    }

    protected function toolExplainError(string $message, string $context): string
    {
        $cfg  = ai()->config();
        $def  = (string) ($cfg['default'] ?? 'openai');
        $prov = (array) ($cfg['providers'][$def] ?? []);
        $key  = (string) ($prov['api_key'] ?? '');
        if ($key === '') {
            return "（未配置 AI 密钥，给出通用排查清单）\n"
                . "1. 查看 runtime/log 下对应日期日志，定位异常文件与行号；\n"
                . "2. 若是 HTTP 500，多为未捕获异常，检查最近改动与数据库操作；\n"
                . "3. 若是路由 404，确认 Route::get/post 与请求方法/路径是否一致；\n"
                . "4. 若是数据库报错，核对 config/database.php 连接信息与 SQL 语法。";
        }
        try {
            $gw  = ai()->provider($def);
            $msg = $gw->chat([
                ['role' => 'system', 'content' => '你是 PHP / mtphp 框架排错专家，请结合框架给出简明、可操作的排查步骤。'],
                ['role' => 'user', 'content' => '错误信息：' . $message . "\n上下文：" . $context],
            ]);
            return $msg['content'] ?? '(空响应)';
        } catch (\Throwable $e) {
            return 'AI 解释失败：' . $e->getMessage();
        }
    }

    protected function toolReadFile(string $path): string
    {
        $root = $this->getRoot();
        $full = $this->safePath($root, $path);
        if ($full === null) {
            return '拒绝访问：路径非法或超出项目根目录（' . $root . '）。';
        }
        if (!is_file($full)) {
            return '文件不存在：' . $path;
        }
        $size = filesize($full);
        if ($size === false || $size > 1024 * 1024) {
            return '文件过大或无法读取（超过 1MB 限制）：' . $path;
        }
        $content = file_get_contents($full);
        if ($content === false) {
            return '读取失败：' . $path;
        }
        return $content;
    }

    /**
     * 把用户传入的路径约束在项目根目录内，防止目录穿越（path traversal）。
     * 允许相对根的路径与根内绝对路径；越界或非法（以 .. 开头）返回 null。
     *
     * @return string|null
     */
    protected function safePath(string $root, string $path): ?string
    {
        if ($path === '' || str_starts_with($path, '..')) {
            return null;
        }
        $root = rtrim($root, '/\\');
        if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\]/', $path)) {
            $candidate = $path; // 绝对路径：必须落在根内
        } else {
            $candidate = $root . '/' . ltrim($path, '/\\'); // 相对路径：相对根
        }
        $realRoot = realpath($root);
        $real     = realpath($candidate);
        $base     = $real !== false ? $real : $candidate;
        $baseNorm = $this->normalize($base);
        $rootNorm = $this->normalize((string) $realRoot);
        if ($rootNorm === '' || !str_starts_with($baseNorm, $rootNorm)) {
            return null;
        }
        return $real !== false ? $real : $candidate;
    }

    protected function normalize(string $p): string
    {
        $p = str_replace('\\', '/', $p);
        if ($p !== '' && !str_ends_with($p, '/')) {
            $p .= '/';
        }
        return $p;
    }

    protected function toolRunSql(string $sql, int $limit): string
    {
        $sql = trim($sql);
        if ($sql === '') {
            return '缺少参数 sql。';
        }
        if (!$this->isReadOnlySql($sql)) {
            return '出于安全考虑，仅允许只读查询（SELECT/SHOW/EXPLAIN/DESCRIBE/WITH/PRAGMA），已拒绝该语句。';
        }
        try {
            $rows   = \Mtphp\Database\DB::select($sql);
            $rows   = is_array($rows) ? $rows : [];
            $limit  = $limit > 0 ? $limit : 50;
            $shown  = array_slice($rows, 0, $limit);
            $text   = json_encode($shown, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            return '返回 ' . count($rows) . ' 行（显示前 ' . count($shown) . " 行）：\n" . $text;
        } catch (\Throwable $e) {
            return '查询执行失败：' . $e->getMessage();
        }
    }

    /**
     * 判断 SQL 是否为只读语句（防误删/误改/ DDL）。
     */
    protected function isReadOnlySql(string $sql): bool
    {
        // 去掉行注释与字符串字面量，降低误判概率
        $s = (string) preg_replace('/--[^\n]*/', ' ', $sql);
        $s = (string) preg_replace("/'[^']*'/s", "''", $s);
        $s = (string) preg_replace('/"[^"]*"/s', '""', $s);
        $s = trim($s);
        if (!preg_match('/^\s*(select|show|explain|describe|desc|with|pragma)\b/i', $s)) {
            return false;
        }
        if (preg_match('/\b(insert|update|delete|drop|create|alter|truncate|replace|merge|grant|revoke|call|exec|attach)\b/i', $s)) {
            return false;
        }
        return true;
    }

    protected function toolAiChat(string $message, string $system, string $provider): string
    {
        if ($message === '') {
            return '缺少参数 message。';
        }
        $cfg  = ai()->config();
        $def  = (string) ($provider !== '' ? $provider : ($cfg['default'] ?? 'openai'));
        $prov = (array) ($cfg['providers'][$def] ?? []);
        if ((string) ($prov['api_key'] ?? '') === '') {
            return '未配置 AI 密钥（请先 ai:config --provider=' . $def . ' --key=...）。';
        }
        try {
            $gw   = ai()->provider($def);
            $msgs = [];
            if ($system !== '') {
                $msgs[] = ['role' => 'system', 'content' => $system];
            }
            $msgs[] = ['role' => 'user', 'content' => $message];
            $msg    = $gw->chat($msgs);
            return $msg['content'] ?? '(空响应)';
        } catch (\Throwable $e) {
            return 'AI 对话失败：' . $e->getMessage();
        }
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
        return $out === '' ? 'Model' : $out;
    }
}
