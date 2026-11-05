<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Console\Commands;

use Mtphp\Console\Command;

/**
 * ai:config —— 快速配置 AI 模型密钥与参数（写入 .env，敏感信息不入版本库）
 *
 * 示例：
 *   php bin/mtphp ai:config --show
 *   php bin/mtphp ai:config --provider=openai --key=sk-xxxx --model=gpt-4o-mini
 *   php bin/mtphp ai:config --provider=deepseek --key=sk-xxx --model=deepseek-chat
 *   php bin/mtphp ai:config --temperature=0.3 --max-tokens=4096 --default-provider=deepseek
 *   php bin/mtphp ai:config --vector-driver=redis --semantic-cache=1
 *
 * 本命令只改 .env，不动 config/ai.php；密钥以 AI_<PROVIDER>_API_KEY 形式落地，
 * 改完重开一个终端（或下次命令）即生效。
 */
class AiConfigCommand extends Command
{
    public function configure(): void
    {
        $this->name        = 'ai:config';
        $this->description = '快速配置 AI 模型密钥与参数（写入 .env）';
    }

    public function handle(): int
    {
        $root = $this->getRoot();
        $envFile = $root . '/.env';

        // 当前生效配置
        $cfg = (array) $this->configArray();

        if ((bool) $this->option('show', false)) {
            $this->printConfig($cfg);
            return 0;
        }

        $provider = (string) $this->option('provider', (string) ($cfg['default'] ?? 'openai'));
        $pKey = strtoupper($provider);

        $updates = [];

        // 全局默认参数
        if (($v = $this->option('default-provider')) !== null) {
            $updates['AI_DEFAULT_PROVIDER'] = (string) $v;
        }
        foreach (['temperature' => 'AI_DEFAULT_TEMPERATURE', 'top-p' => 'AI_DEFAULT_TOP_P', 'max-tokens' => 'AI_DEFAULT_MAX_TOKENS', 'timeout' => 'AI_DEFAULT_TIMEOUT'] as $opt => $env) {
            if (($v = $this->option($opt)) !== null && $v !== false) {
                $updates[$env] = (string) $v;
            }
        }

        // 供应商相关
        if (($v = $this->option('key')) !== null && $v !== false) {
            $updates['AI_' . $pKey . '_API_KEY'] = (string) $v;
        }
        if (($v = $this->option('base-url')) !== null && $v !== false) {
            $updates['AI_' . $pKey . '_BASE_URL'] = (string) $v;
        }
        if (($v = $this->option('model')) !== null && $v !== false) {
            $updates['AI_' . $pKey . '_MODEL'] = (string) $v;
        }
        if (($v = $this->option('embed-model')) !== null && $v !== false) {
            $updates['AI_' . $pKey . '_EMBED_MODEL'] = (string) $v;
        }
        if (($v = $this->option('embed-dim')) !== null && $v !== false) {
            $updates['AI_' . $pKey . '_EMBED_DIM'] = (string) $v;
        }

        // 向量存储 / 语义缓存
        if (($v = $this->option('vector-driver')) !== null && $v !== false) {
            $updates['AI_VECTOR_DRIVER'] = (string) $v;
        }
        if (($v = $this->option('semantic-cache')) !== null && $v !== false) {
            $updates['AI_SEMANTIC_CACHE'] = (string) $v;
        }

        if ($updates === []) {
            $this->warn('未提供任何 --key / --model / --temperature 等参数，仅展示当前配置：');
            $this->printConfig($cfg);
            return 0;
        }

        $this->updateEnvFile($envFile, $updates);
        $this->info('已写入 .env：');
        foreach ($updates as $k => $v) {
            $shown = str_ends_with($k, 'API_KEY') ? $this->mask($v) : $v;
            $this->line('  ' . $k . '=' . $shown);
        }
        $this->info('配置已生效（新开终端或下次命令即读取到）；可用 `php bin/mtphp ai:config --show` 查看。');
        return 0;
    }

    /**
     * @return array<string,mixed>
     */
    protected function configArray(): array
    {
        if (function_exists('config')) {
            $c = config('ai');
            if (is_array($c)) {
                return $c;
            }
        }
        return \Mtphp\Ai\Manager::defaults();
    }

    protected function printConfig(array $cfg): void
    {
        $this->line('当前 AI 配置（密钥已脱敏）：');
        $this->line('  default: ' . ($cfg['default'] ?? '-'));
        $providers = $cfg['providers'] ?? [];
        foreach ($providers as $name => $p) {
            $p = (array) $p;
            $key = (string) ($p['api_key'] ?? '');
            $this->line(sprintf(
                '  [%s] %s  base=%s  chat=%s  key=%s',
                $name,
                $p['label'] ?? '',
                $p['base_url'] ?? '',
                $p['chat']['model'] ?? '',
                $key === '' ? '(未配置)' : $this->mask($key)
            ));
        }
        $d = $cfg['defaults'] ?? [];
        $this->line('  defaults: temperature=' . ($d['temperature'] ?? '-')
            . ' top_p=' . ($d['top_p'] ?? '-')
            . ' max_tokens=' . ($d['max_tokens'] ?? '-')
            . ' timeout=' . ($d['timeout'] ?? '-'));
        $vs = $cfg['vector_store'] ?? [];
        $this->line('  vector_store.driver: ' . ($vs['driver'] ?? '-'));
        $sc = $cfg['semantic_cache'] ?? [];
        $this->line('  semantic_cache.enabled: ' . var_export($sc['enabled'] ?? false, true));
    }

    protected function mask(string $value): string
    {
        if ($value === '') {
            return '(空)';
        }
        $len = strlen($value);
        if ($len <= 6) {
            return str_repeat('*', $len);
        }
        return substr($value, 0, 4) . str_repeat('*', $len - 8 > 0 ? $len - 8 : 4) . substr($value, -4);
    }

    /**
     * 行级更新 .env：保留注释与其它键值，仅覆盖/追加指定的键。
     *
     * @param array<string,string> $updates
     */
    protected function updateEnvFile(string $path, array $updates): void
    {
        $lines = is_file($path) ? file($path, FILE_IGNORE_NEW_LINES) : false;
        if ($lines === false) {
            $lines = [];
        }
        $updated = [];
        $linesOut = [];
        foreach ($lines as $line) {
            if (preg_match('/^\s*([A-Za-z_][A-Za-z0-9_]*)\s*=/', $line, $m) && isset($updates[$m[1]])) {
                $linesOut[] = $m[1] . '=' . $this->quote($updates[$m[1]]); // 替换
                $updated[$m[1]] = true;
            } else {
                $linesOut[] = $line;
            }
        }
        foreach ($updates as $k => $v) {
            if (!isset($updated[$k])) {
                $linesOut[] = $k . '=' . $this->quote($v); // 新增
                $updated[$k] = true;
            }
        }
        $header = "# mtphp AI 配置（由 ai:config 写入；请勿提交真实密钥到版本库）\n";
        file_put_contents($path, $header . implode("\n", $linesOut) . "\n");
    }

    protected function quote(string $value): string
    {
        if (preg_match('/[\s=#"\'\\\\]/', $value)) {
            return '"' . str_replace('"', '\\"', $value) . '"';
        }
        return $value;
    }
}
