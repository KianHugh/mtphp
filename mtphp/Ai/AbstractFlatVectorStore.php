<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Ai;

/**
 * 平面向量存储基类（零依赖）
 *
 * 把向量与元数据保存在内存数组里，相似检索在 PHP 侧用余弦相似度计算。
 * 适用于文档级（数百~数万条）RAG 场景；超大规模请外接专业向量库。
 *
 * 子类只需实现 load() / persist() 决定“落盘”方式（内存型两者皆空操作）。
 */
abstract class AbstractFlatVectorStore implements VectorStoreInterface
{
    /** @var array<string,array{vector:array<int,float>,metadata:array<string,mixed>}> */
    protected array $items = [];

    public function upsert(string $id, array $vector, array $metadata = []): void
    {
        $this->items[$id] = ['vector' => $vector, 'metadata' => $metadata];
    }

    public function search(array $vector, int $topK = 5, float $threshold = 0.0): array
    {
        $scored = [];
        foreach ($this->items as $id => $item) {
            $score = Similarity::cosine($vector, $item['vector']);
            if ($score >= $threshold) {
                $scored[] = [
                    'id'       => $id,
                    'score'    => $score,
                    'metadata' => $item['metadata'],
                ];
            }
        }
        usort($scored, static fn (array $x, array $y): int => $y['score'] <=> $x['score']);
        return array_slice($scored, 0, $topK);
    }

    public function flush(): void
    {
        $this->items = [];
        $this->persist();
    }

    public function count(): int
    {
        return count($this->items);
    }

    public function has(string $id): bool
    {
        return isset($this->items[$id]);
    }

    public function persist(): void
    {
        // 默认空操作；子类（文件 / Redis / MySQL）覆写。
    }

    /**
     * 反序列化后恢复内部数组（文件 / Redis 驱动用）
     *
     * @param array<string,array{vector:array<int,float>,metadata:array<string,mixed>}> $items
     */
    protected function hydrate(array $items): void
    {
        $this->items = $items;
    }

    /**
     * @return array<string,array{vector:array<int,float>,metadata:array<string,mixed>}>
     */
    protected function export(): array
    {
        return $this->items;
    }
}
