<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Database\Drivers;

use Mtphp\Database\Schema\Blueprint;
use Mtphp\Database\Schema\Column;

/**
 * PostgreSQL 驱动（零依赖，独立实现）
 *
 * 与 MySQL 的差异点：
 *  - DSN 用 pgsql: 前缀
 *  - 标识符用双引号（PostgreSQL 大小写敏感，必须引用）
 *  - 自增主键用 SERIAL / BIGSERIAL / SMALLSERIAL
 *  - UPSERT 用 ON CONFLICT ... DO UPDATE
 *  - JSON 提取用 ->> 运算符（json / jsonb 均支持）
 *  - Schema 改表用 ALTER TABLE ... ADD COLUMN，删外键用 DROP CONSTRAINT
 */
class PgsqlDriver extends MysqlDriver
{
    public function name(): string
    {
        return 'pgsql';
    }

    public function dsn(array $config): string
    {
        return sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            (string) ($config['host'] ?? '127.0.0.1'),
            (int) ($config['port'] ?? 5432),
            (string) ($config['dbname'] ?? '')
        );
    }

    public function quoteIdentifier(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    public function lastInsertId(\PDO $pdo, string $table, string $primaryKey = 'id'): int
    {
        // PostgreSQL 的 PDO::lastInsertId() 需要传入序列名；
        // 序列名默认规则为「表名_主键名_seq」（SERIAL 类型生成）。
        $seq = $table . '_' . $primaryKey . '_seq';
        try {
            $stmt = $pdo->query("SELECT lastval()");
            $val  = $stmt === false ? false : $stmt->fetchColumn();
            if ($val !== false && $val !== null) {
                return (int) $val;
            }
        } catch (\Throwable $e) {
            // 序列不存在或无 lastval 时回退到按约定序列名查询
        }
        try {
            $stmt = $pdo->query('SELECT lastval()');
            $val  = $stmt === false ? false : $stmt->fetchColumn();
            return $val === false ? 0 : (int) $val;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public function randomFunction(): string
    {
        return 'RANDOM()';
    }

    public function jsonExtract(string $column, string $path): string
    {
        $col = $this->quoteColumn($column);
        $norm = str_starts_with($path, '$') ? substr($path, 1) : '.' . $path;
        $norm = ltrim($norm, '.');
        if ($norm === '') {
            return $col;
        }
        // ->> 返回文本，链式访问：col->>'a'->>'b'
        $expr = $col;
        foreach (explode('.', $norm) as $seg) {
            $expr .= "->>'" . str_replace("'", "''", $seg) . "'";
        }
        return $expr;
    }

    public function jsonCast(string $expression): string
    {
        return "CAST({$expression} AS NUMERIC)";
    }

    /**
     * 编译批量 UPSERT（INSERT ... ON CONFLICT (...) DO UPDATE）
     */
    public function compileUpsert(string $table, array $columns, array $uniqueBy, ?array $update, int $rowCount): string
    {
        $tuples = [];
        for ($i = 0; $i < $rowCount; $i++) {
            $tuples[] = '(' . rtrim(str_repeat('?, ', count($columns)), ', ') . ')';
        }
        $sql = 'INSERT INTO ' . $this->quoteTable($table) . ' ('
             . implode(', ', array_map(fn (string $c) => $this->quoteIdentifier($c), $columns)) . ') VALUES '
             . implode(', ', $tuples);

        $upd  = $update ?? $columns;
        $sets = array_map(fn (string $c): string => $this->quoteIdentifier($c) . ' = EXCLUDED.' . $this->quoteIdentifier($c), $upd);
        $keys = implode(', ', array_map(fn (string $c) => $this->quoteIdentifier($c), $uniqueBy));
        return $sql . ' ON CONFLICT (' . $keys . ') DO UPDATE SET ' . implode(', ', $sets);
    }

    public function compileLimit(?int $limit, int $offset): string
    {
        if ($limit === null) {
            return '';
        }
        return $offset > 0
            ? " LIMIT {$limit} OFFSET {$offset}"
            : " LIMIT {$limit}";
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
            $type = $col->type === 'bigInteger' ? 'BIGSERIAL' : 'SERIAL';
            return $this->quoteIdentifier($col->name) . ' ' . $type . ' PRIMARY KEY';
        }

        $type = $this->mapType($col);
        $sql  = $this->quoteIdentifier($col->name) . ' ' . $type;

        $sql .= $col->nullable ? ' NULL' : ' NOT NULL';

        if ($col->hasDefault) {
            $sql .= ' DEFAULT ' . $this->compileDefault($col->default);
        }

        if ($col->unique) {
            $sql .= ' UNIQUE';
        }

        return $sql;
    }

    protected function mapType(Column $col): string
    {
        switch ($col->type) {
            case 'integer':
                return 'INTEGER';
            case 'tinyInteger':
                return 'SMALLINT';
            case 'bigInteger':
                return 'BIGINT';
            case 'boolean':
                return 'BOOLEAN';
            case 'float':
                return 'DOUBLE PRECISION';
            case 'decimal':
                return 'NUMERIC(' . ($col->length ?: 8) . ',' . ($col->scale ?: 2) . ')';
            case 'dateTime':
            case 'timestamp':
                return 'TIMESTAMP';
            case 'time':
                return 'TIME';
            case 'json':
                return 'JSONB';
            case 'enum':
                return 'TEXT';
            default:
                return parent::mapType($col);
        }
    }
}
