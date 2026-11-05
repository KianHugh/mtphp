<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Ai;

use Mtphp\Cache\CacheInterface;

/**
 * Redis 向量存储（基于框架缓存驱动，零依赖纯 PHP RESP 实现）
 *
 * 把“全部向量”序列化进单个缓存键（文档级规模足够）。若 config('cache.driver')
 * 为 redis 则天然共享；为 file 时退化为本地文件缓存，仅单机能用。
 */
class RedisVectorStore extends AbstractFlatVectorStore
{
    protected CacheInterface $cache;
    protected string $key;

    public function __construct(CacheInterface $cache, string $key = 'ai:vectors')
    {
        $this->cache = $cache;
        $this->key   = $key;
        $this->load();
    }

    public function load(): void
    {
        $data = $this->cache->get($this->key);
        $this->items = is_array($data) ? $data : [];
    }

    public function persist(): void
    {
        $this->cache->forever($this->key, $this->export());
    }
}
