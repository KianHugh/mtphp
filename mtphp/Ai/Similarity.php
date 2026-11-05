<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Ai;

/**
 * 向量相似度工具（零依赖，纯 PHP 实现）
 *
 * 提供余弦相似度与 L2 归一化，供向量检索（RAG / 语义缓存）使用。
 */
final class Similarity
{
    /**
     * 余弦相似度；任一向量为空或模为 0 时返回 0。
     *
     * @param array<int,float> $a
     * @param array<int,float> $b
     */
    public static function cosine(array $a, array $b): float
    {
        $n = min(count($a), count($b));
        if ($n === 0) {
            return 0.0;
        }
        $dot = 0.0;
        $na  = 0.0;
        $nb  = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $av = (float) ($a[$i] ?? 0);
            $bv = (float) ($b[$i] ?? 0);
            $dot += $av * $bv;
            $na  += $av * $av;
            $nb  += $bv * $bv;
        }
        if ($na === 0.0 || $nb === 0.0) {
            return 0.0;
        }
        return $dot / (sqrt($na) * sqrt($nb));
    }
}
