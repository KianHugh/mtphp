<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Ai;

use Mtphp\Cache\CacheInterface;

/**
 * 语义缓存（省 token / 降延迟）
 *
 * 与常规键缓存不同：它按“语义相似度”命中——把历史提问的向量存入向量库，
 * 新提问若与某历史提问足够相似（余弦 ≥ 阈值），直接复用当时的回答。
 * 适合 FAQ、文档问答、重复度高的对话场景。
 *
 * 说明：本组件依赖向量库与缓存，离线/未配置时自动退化为“不命中”（每次真实调用）。
 */
class SemanticCache
{
    protected Gateway $gateway;
    protected Embeddings $embeddings;
    protected VectorStoreInterface $store;
    protected CacheInterface $cache;
    /** @var array<string,mixed> */
    protected array $opts;
    protected ?bool $lastHit = null;
    protected ?float $lastScore = null;

    /**
     * @param array<string,mixed> $opts enabled / threshold / ttl
     */
    public function __construct(
        Gateway $gateway,
        Embeddings $embeddings,
        VectorStoreInterface $store,
        CacheInterface $cache,
        array $opts = []
    ) {
        $this->gateway    = $gateway;
        $this->embeddings = $embeddings;
        $this->store      = $store;
        $this->cache      = $cache;
        $this->opts       = array_merge([
            'enabled'   => false,
            'threshold' => 0.92,
            'ttl'      => 86400,
        ], $opts);
    }

    /**
     * 运行时开关（CLI 可用 --cache 强制开启，即使配置未启用）。
     */
    public function setEnabled(bool $enabled): self
    {
        $this->opts['enabled'] = $enabled;
        return $this;
    }

    /**
     * 最近一次 ask() 是否命中语义缓存（未调用 / 未开启时为 null）。
     */
    public function getLastHit(): ?bool
    {
        return $this->lastHit;
    }

    /**
     * 最近一次命中时的相似度得分（未命中为 null）。
     */
    public function getLastScore(): ?float
    {
        return $this->lastScore;
    }

    /**
     * 语义问答：命中缓存直接返回，否则调用模型并把结果写回缓存。
     *
     * @param list<array{role:string,content?:string}> $messages
     */
    public function ask(array $messages): string
    {
        $prompt = $this->lastUserContent($messages);
        $this->lastHit   = false;
        $this->lastScore = null;

        if (($this->opts['enabled'] ?? false) && $prompt !== '') {
            try {
                $vec  = $this->embeddings->embed($prompt);
                $hits = $this->store->search($vec, 1, (float) ($this->opts['threshold'] ?? 0.92));
                if ($hits !== []) {
                    $cached = $this->cache->get('ai:cache:' . $hits[0]['id']);
                    if (is_string($cached) && $cached !== '') {
                        $this->lastHit   = true;
                        $this->lastScore = $hits[0]['score'];
                        return $cached;
                    }
                }
            } catch (\Throwable $e) {
                // 向量化失败不阻塞主流程，降级为真实调用
            }
        }

        $msg    = $this->gateway->chat($messages);
        $answer = $msg['content'] ?? '';

        if (($this->opts['enabled'] ?? false) && $prompt !== '') {
            try {
                $vec = $this->embeddings->embed($prompt);
                $id  = md5($prompt);
                $this->store->upsert($id, $vec, ['prompt' => $prompt]);
                $this->store->persist();
                $this->cache->set('ai:cache:' . $id, $answer, (int) ($this->opts['ttl'] ?? 86400));
            } catch (\Throwable $e) {
                // 忽略写入失败
            }
        }

        return $answer;
    }

    /**
     * @param list<array{role:string,content?:string}> $messages
     */
    protected function lastUserContent(array $messages): string
    {
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            if (($messages[$i]['role'] ?? '') === 'user' && isset($messages[$i]['content'])) {
                return (string) $messages[$i]['content'];
            }
        }
        return '';
    }
}
