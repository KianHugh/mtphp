<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Ai;

/**
 * 向量存储契约（RAG 检索 / 语义缓存的底层抽象）
 *
 * 实现可以是内存（ArrayVectorStore）、文件（FileVectorStore）、
 * Redis（RedisVectorStore）或 MySQL（MysqlVectorStore），上层无需关心。
 */
interface VectorStoreInterface
{
    /**
     * 写入/覆盖一条向量。
     *
     * @param array<int,float> $vector   向量
     * @param array<string,mixed> $metadata 附属元数据（如原文、来源、标题）
     */
    public function upsert(string $id, array $vector, array $metadata = []): void;

    /**
     * 相似检索：返回与 $vector 最相近的若干条。
     *
     * @param array<int,float> $vector
     * @param int   $topK       返回条数
     * @param float $threshold  相似度下限（余弦，0~1），低于此值不返回
     * @return list<array{id:string,score:float,metadata:array<string,mixed>}>
     */
    public function search(array $vector, int $topK = 5, float $threshold = 0.0): array;

    /**
     * 删除全部数据（测试 / 重建索引用）
     */
    public function flush(): void;

    /**
     * 当前条目数量
     */
    public function count(): int;

    /**
     * 是否存在指定 id 的向量（增量索引时用于跳过已索引片段）
     */
    public function has(string $id): bool;

    /**
     * 持久化（内存型为空操作）
     */
    public function persist(): void;
}
