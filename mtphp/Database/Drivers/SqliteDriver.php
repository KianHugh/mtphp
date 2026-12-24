<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Database\Drivers;

use Mtphp\Database\Schema\Blueprint;
use Mtphp\Database\Schema\Column;

/**
 * SQLite 驱动（零依赖，独立实现）
 *
 * 与 MySQL 的差异点：
 *  - DSN 用 sqlite: 前缀（内存库为 sqlite::memory:）
 *  - 自增主键写 INTEGER PRIMARY KEY AUTOINCREMENT
 *  - 布尔 / 浮点 / 十进制映射为数值基础类型
 *  - JSON / 枚举映射为 TEXT
 *  - UPSERT 用 INSERT OR REPLACE
 *  - 删表 / 删索引 / 删外键语法不同
 */
class SqliteDriver extends MysqlDriver
{
    public function name(): string
    {
        return 'sqlite';
    }

    public function dsn(array $config): string
    {
        $path = (string) ($config['path'] ?? $config['database'] ?? ':memory:');
        if ($path === '' || $path === ':memory:') {
            return 'sqlite::memory:';
        }
        return 'sqlite:' . $path;
    }

    public function randomFunction(): string
    {
        return 'RANDOM()';
    }

    public function jsonExtract(string $column, string $path): string
    {
        $col  = $this->quoteColumn($column);
        $norm = str_starts_with($path, '$') ? $path : '$.' . $path;
        $norm = str_replace("'", "''", $norm);
        return "json_extract({$col}, '{$norm}')";
    }

    public function jsonCast(string $expression): string
    {
        return "CAST({$expression} AS REAL)";
    }

    /**
     * 编译批量 UPSERT（INSERT OR REPLACE INTO）
     *
     * SQLite 旧版本不支持 excluded 关键字；用 INSERT OR REPLACE 实现整行 upsert。
     * 语义：提供整行新值则覆盖，行为与「插入或全量更新」一致（主键/唯一冲突时替换）。
     */
    public function compileUpsert(string $table, array $columns, array $uniqueBy, ?array $update, int $rowCount): string
    {
        $tuples = [];
        for ($i = 0; $i < $rowCount; $i++) {
            $tuples[] = '(' . rtrim(str_repeat('?, ', count($columns)), ', ') . ')';
        }
        return 'INSERT OR REPLACE INTO ' . $this->quoteTable($table) . ' ('
             . implode(', ', array_map(fn (string $c) => $this->quoteIdentifier($c), $columns)) . ') VALUES '
             . implode(', ', $tuples);
    }

    /**
     * SQLite 同时支持 `LIMIT n OFFSET m` 与 `LIMIT m, n`（逗号形式），
     * 此处采用与 PostgreSQL 一致的标准写法，便于跨库比对与日志排查。
     */
    public function compileLimit(?int $limit, int $offset): string
    {
        if ($limit === null) {
            return '';
        }
        return $offset > 0
            ? " LIMIT {$limit} OFFSET {$offset}"
            : " LIMIT {$limit}";
    }

    public function compileAlter(Blueprint $bp): array
    {
        $statements = [];

        if ($bp->renameTo !== null) {
            $statements[] = 'ALTER TABLE ' . $this->quoteTable($bp->table) . ' RENAME TO ' . $this->quoteTable($bp->renameTo);
        }

        foreach ($bp->columns as $col) {
            $statements[] = 'ALTER TABLE ' . $this->quoteTable($bp->table) . ' ADD COLUMN ' . $this->compileColumn($col);
        }

        foreach ($bp->commands as $cmd) {
            if ($cmd['type'] === 'unique' || $cmd['type'] === 'index') {
                $statements[] = $this->compileIndex($bp->table, $cmd);
            } elseif ($cmd['type'] === 'dropColumn') {
                foreach ($cmd['columns'] as $c) {
                    $statements[] = 'ALTER TABLE ' . $this->quoteTable($bp->table) . ' DROP COLUMN ' . $this->quoteIdentifier($c);
                }
            } elseif ($cmd['type'] === 'dropIndex') {
                $statements[] = 'DROP INDEX IF EXISTS ' . $this->quoteIdentifier($cmd['name']);
            } elseif ($cmd['type'] === 'dropForeign') {
                $statements[] = 'ALTER TABLE ' . $this->quoteTable($bp->table) . ' DROP CONSTRAINT ' . $this->quoteIdentifier($cmd['name']);
            }
        }

        return $statements;
    }

    public function compileDrop(string $table, bool $ifExists): string
    {
        return 'DROP TABLE ' . ($ifExists ? 'IF EXISTS ' : '') . $this->quoteTable($table);
    }

    public function compileHasTable(string $table): string
    {
        return 'SELECT 1 FROM ' . $this->quoteTable($table) . ' LIMIT 1';
    }

    protected function compileColumn(Column $col): string
    {
        if ($col->autoIncrement) {
            return $this->quoteIdentifier($col->name) . ' INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT';
        }
        return parent::compileColumn($col);
    }

    protected function mapType(Column $col): string
    {
        switch ($col->type) {
            case 'integer':
            case 'tinyInteger':
            case 'bigInteger':
                return 'INTEGER';
            case 'boolean':
                return 'INTEGER';
            case 'float':
                return 'REAL';
            case 'decimal':
                return 'REAL';
            case 'dateTime':
            case 'timestamp':
                return 'DATETIME';
            case 'json':
                return 'TEXT';
            case 'enum':
                return 'TEXT';
            default:
                return parent::mapType($col);
        }
    }
}
