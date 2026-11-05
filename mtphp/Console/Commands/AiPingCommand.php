<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Console\Commands;

use Mtphp\Ai\AiException;
use Mtphp\Ai\Gateway;
use Mtphp\Console\Command;

/**
 * ai:ping —— AI 密钥与连通性自检
 *
 * 向指定供应商发起一次极简对话（可选附带 Embeddings 连通性检测），
 * 输出是否连通、耗时、所用模型与 token 用量，便于「配置完密钥后一键验证」。
 *
 * 示例：
 *   php bin/mtphp ai:ping
 *   php bin/mtphp ai:ping --provider=dashscope
 *   php bin/mtphp ai:ping --embeddings        # 额外检测向量化接口
 */
class AiPingCommand extends Command
{
    public function configure(): void
    {
        $this->name        = 'ai:ping';
        $this->description = 'AI 密钥与连通性自检（调用供应商 chat/embed 接口）';
    }

    public function handle(): int
    {
        $manager      = ai();
        $cfg          = (array) $manager->config();
        $def          = isset($cfg['default']) ? (string) $cfg['default'] : 'openai';
        $providerName = (string) $this->option('provider', $def);
        $pcfg        = $cfg['providers'][$providerName] ?? null;
        $pcfg        = is_array($pcfg) ? $pcfg : [];
        $label        = $pcfg['label'] ?? $providerName;
        $model        = ($pcfg['chat']['model'] ?? '');

        $this->info("开始自检：provider={$providerName}（{$label}）model={$model}");

        try {
            $gw = $this->resolveProvider($providerName);
        } catch (AiException $e) {
            $this->error('AI 网关初始化失败：' . $e->getMessage());
            $this->warn('请先用 `php bin/mtphp ai:config --provider=' . $providerName . ' --key=你的密钥` 配置密钥。');
            return 1;
        }

        $ok = true;
        $t0 = microtime(true);
        try {
            $msg   = $gw->chat([['role' => 'user', 'content' => 'ping']], ['max_tokens' => 8, 'temperature' => 0]);
            $reply = trim((string) ($msg['content'] ?? ''));
        } catch (AiException $e) {
            $ok = false;
            $this->error('对话接口自检失败（HTTP ' . $e->getStatus() . '）：' . $e->getMessage());
        }
        $dt = (int) round((microtime(true) - $t0) * 1000);
        if ($ok) {
            $this->info("✅ 对话接口连通正常：耗时 {$dt}ms，回复：「{$reply}」");
            $usage = $gw->getLastUsage();
            if (is_array($usage) && isset($usage['total_tokens'])) {
                $this->info('   token 用量：' . json_encode($usage, JSON_UNESCAPED_UNICODE));
            }
        }

        // 可选：Embeddings 连通性检测
        if ($ok && (bool) $this->option('embeddings', false)) {
            $embModel = ($pcfg['embeddings']['model'] ?? '');
            if ($embModel === '') {
                $this->warn('该供应商未配置 embeddings 模型，跳过向量化自检。');
            } else {
                $t1 = microtime(true);
                try {
                    $vec = $gw->embed('ping');
                    $dt2 = (int) round((microtime(true) - $t1) * 1000);
                    $dim = is_array($vec) ? count($vec) : 0;
                    $this->info("✅ 向量化接口连通正常：耗时 {$dt2}ms，维度 {$dim}");
                } catch (AiException $e) {
                    $ok = false;
                    $this->error('向量化接口自检失败（HTTP ' . $e->getStatus() . '）：' . $e->getMessage());
                }
            }
        }

        return $ok ? 0 : 1;
    }

    /**
     * 解析用于自检的聊天网关；抽成独立方法便于测试注入假网关（无需真实 API）。
     */
    protected function resolveProvider(string $name): Gateway
    {
        return ai()->provider($name);
    }
}
