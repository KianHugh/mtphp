<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Console\Commands;

use Mtphp\Ai\AiException;
use Mtphp\Ai\Gateway;
use Mtphp\Console\Command;

/**
 * ai:chat —— 命令行直接对话大模型（验证配置 / 快速试用）
 *
 * 示例：
 *   php bin/mtphp ai:chat --message="用一句话介绍 mtphp" --provider=deepseek
 *   php bin/mtphp ai:chat --message="写一首诗" --stream
 *   php bin/mtphp ai:chat --message="..." --system="你是一名资深 PHP 架构师" --temperature=0.3
 *   php bin/mtphp ai:chat --message="图里有什么？" --image=/path/a.jpg,/path/b.png   # 多模态视觉
 */
class AiChatCommand extends Command
{
    public function configure(): void
    {
        $this->name        = 'ai:chat';
        $this->description = '命令行直接对话大模型（验证配置 / 快速试用）';
    }

    public function handle(): int
    {
        $message = (string) ($this->option('message') ?? $this->argument(0) ?? '');
        if ($message === '') {
            $this->error('请提供 --message="..." 或位置参数作为提问内容。');
            return 1;
        }

        $manager = ai();
        $providerName = (string) $this->option('provider', $manager->config()['default'] ?? 'openai');
        try {
            $gw = $manager->provider($providerName);
        } catch (AiException $e) {
            $this->error('AI 网关初始化失败：' . $e->getMessage());
            $this->warn('请先用 `php bin/mtphp ai:config --provider=' . $providerName . ' --key=你的密钥` 配置密钥。');
            return 1;
        }

        if (($m = $this->option('model')) !== null && $m !== false) {
            $gw = $gw->withModel((string) $m);
        }
        $params = [];
        if (($v = $this->option('temperature')) !== null && $v !== false) {
            $params['temperature'] = (float) $v;
        }
        if (($v = $this->option('max-tokens')) !== null && $v !== false) {
            $params['max_tokens'] = (int) $v;
        }
        if ($params !== []) {
            $gw = $gw->withParams($params);
        }

        $messages = [];
        $system = (string) $this->option('system', '');
        if ($system !== '') {
            $messages[] = ['role' => 'system', 'content' => $system];
        }
        $messages[] = ['role' => 'user', 'content' => $message];

        // 多模态视觉：--image 支持逗号分隔的多张图片（路径或 data URL）
        $imagesRaw = (string) $this->option('image', '');
        $images    = $imagesRaw !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $imagesRaw)), static fn (string $x): bool => $x !== ''))
            : [];

        $stream = (bool) $this->option('stream', false);

        // 语义缓存（命中则直接复用历史回答，省 token / 降延迟；命中状态可见）
        $scOpts   = (array) ($manager->config()['semantic_cache'] ?? []);
        $useCache = (bool) ($this->option('cache', false)) || !empty($scOpts['enabled']);

        try {
            if ($images !== []) {
                // 视觉模式：图片优先，走 vision 接口（不启用流式 / 语义缓存，保持简单）
                $msg = $gw->vision($message, $images, $params);
                $this->line($msg['content'] ?? '(空响应)');
            } elseif ($stream) {
                $this->line('[流式] ');
                $gw->stream($messages, function (string $t): void {
                    fwrite(STDOUT, $t);
                });
                $this->line('');
            } elseif ($useCache) {
                $cache  = $manager->semanticCache();
                if ((bool) $this->option('cache', false)) {
                    $cache->setEnabled(true);
                }
                $answer = $cache->ask($messages);
                if ($cache->getLastHit() === true) {
                    $this->info('[语义缓存命中] 复用历史回答（相似度 ' . sprintf('%.3f', $cache->getLastScore() ?? 0.0) . '）');
                } else {
                    $this->info('[语义缓存未命中] 已生成并写入缓存');
                }
                $this->line($answer);
            } else {
                $msg = $gw->chat($messages);
                $this->line($msg['content'] ?? '(空响应)');
            }
        } catch (AiException $e) {
            $this->error('调用失败（HTTP ' . $e->getStatus() . '）：' . $e->getMessage());
            return 1;
        }
        return 0;
    }
}
