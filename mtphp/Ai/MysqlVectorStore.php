<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Ai;

use Mtphp\Database\DB;

/**
 * MySQL 向量存储（基于框架 DB，零依赖）
 *
 * 向量以 JSON 文本存入单表，检索时在 PHP 侧做余弦相似度（文档级规模足够）。
 * 超大语料请改用专业向量库；本实现重在“开箱即用、与框架栈统一”。
 */
class MysqlVectorStore extends AbstractFlatVectorStore
{
    protected string $table;

    public function __construct(string $table)
    {
        $this->table = preg_replace('/[^A-Za-z0-9_]/', '', $table) ?: 'ai_vectors';
        $this->ensureTable();
        $this->load();
    }

    protected function ensureTable(): void
    {
        $t = $this->table;
        DB::statement(
            "CREATE TABLE IF NOT EXISTS `{$t}` (" .
            " `id` VARCHAR(64) NOT NULL," .
            " `vector` LONGTEXT NOT NULL," .
            " `metadata` LONGTEXT NOT NULL," .
            " `created_at` DATETIME DEFAULT NULL," .
            " PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }

    public function load(): void
    {
        $rows = DB::select("SELECT id, vector, metadata FROM `{$this->table}`");
        $items = [];
        foreach ($rows as $row) {
            $vec = json_decode($row['vector'] ?? '[]', true);
            $met = json_decode($row['metadata'] ?? '[]', true);
            $items[$row['id']] = [
                'vector'   => is_array($vec) ? $vec : [],
                'metadata' => is_array($met) ? $met : [],
            ];
        }
        $this->items = $items;
    }

    public function persist(): void
    {
        // upsert 已即时落库，这里无额外动作；保留接口以满足契约。
    }

    public function upsert(string $id, array $vector, array $metadata = []): void
    {
        parent::upsert($id, $vector, $metadata);
        DB::statement(
            "REPLACE INTO `{$this->table}` (id, vector, metadata, created_at) VALUES (?, ?, ?, ?)",
            [$id, json_encode($vector, JSON_UNESCAPED_UNICODE), json_encode($metadata, JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s')]
        );
    }
}
