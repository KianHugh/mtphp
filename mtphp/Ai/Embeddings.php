<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Ai;

use Mtphp\Cache\CacheInterface;

/**
 * 向量化封装（基于 Gateway 的 /embeddings 接口）
 *
 * 把一段或多段文本转成向量，供 VectorStore 存储与相似检索。
 * 可选接入缓存（框架 CacheInterface）：相同文本（同模型）直接命中缓存，
 * 跳过昂贵的向量化 API 调用——在文档增量索引、重复检索场景可大幅省 token / 降延迟。
 */
class Embeddings
{
    protected Gateway $gateway;
    protected ?string $model;
    protected ?int $batchSize;
    protected ?CacheInterface $cache;
    protected ?int $cacheTtl;

    /**
     * @param int|null $cacheTtl 缓存过期秒数（null 走缓存驱动默认）
     */
    public function __construct(
        Gateway $gateway,
        ?string $model = null,
        ?int $batchSize = null,
        ?CacheInterface $cache = null,
        ?int $cacheTtl = null
    ) {
        $this->gateway   = $gateway;
        $this->model     = $model;
        $this->batchSize = $batchSize;
        $this->cache     = $cache;
        $this->cacheTtl  = $cacheTtl;
    }

    /**
     * 向量化；命中缓存时直接复用，仅对未命中文本调用 API。
     *
     * @param string|list<string> $input
     * @return array<int,float>|list<array<int,float>>
     * @throws AiException
     */
    public function embed($input)
    {
        $isBatch = is_array($input);
        $items   = $isBatch ? $input : [$input];

        if ($this->cache === null) {
            return $this->gateway->embed($input, $this->model, $this->batchSize);
        }

        $keyOf = fn (string $t): string => 'ai:emb:' . md5(($this->model ?? 'default') . '::' . $t);

        $result = [];   // 按原始下标暂存
        $miss   = [];   // 原始下标 => 文本
        foreach ($items as $i => $t) {
            $cached = $this->cache->get($keyOf((string) $t));
            if (is_array($cached) && $cached !== []) {
                $result[$i] = $cached;
            } else {
                $miss[$i] = (string) $t;
            }
        }

        if ($miss !== []) {
            $vecs = $this->gateway->embed(array_values($miss), $this->model, $this->batchSize);
            $j = 0;
            foreach ($miss as $i => $t) {
                $vec = $vecs[$j] ?? [];
                $result[$i] = $vec;
                $this->cache->set($keyOf($t), $vec, $this->cacheTtl);
                $j++;
            }
        }

        ksort($result);
        $ordered = array_values($result);
        return $isBatch ? $ordered : ($ordered[0] ?? []);
    }
}
