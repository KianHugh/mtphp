<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Database\Drivers;

use Mtphp\Database\Schema\Blueprint;
use Mtphp\Database\Schema\Column;
use Mtphp\Database\Schema\ForeignKey;

/**
 * MySQL 驱动（零依赖，独立实现）
 *
 * 负责 MySQL 特有的差异：DSN 构建、反引号标识符、AUTO_INCREMENT 自增主键、
 * ON DUPLICATE KEY UPDATE 的 UPSERT 方言、JSON_EXTRACT 提取、Schema 建表语法。
 *
 * SQLite 驱动继承本类并覆写差异点（见 SqliteDriver）。
 */
class MysqlDriver implements DriverInterface
{
    public function name(): string
    {
        return 'mysql';
    }

    /**
     * 构建 DSN
     *
     * 支持两种写法：
     *  - host/port/dbname/charset（默认）
     *  - unix_socket（指定后走 Unix Socket 连接）
     */
    public function dsn(array $config): string
    {
        if (!empty($config['unix_socket'])) {
            return sprintf(
                'mysql:unix_socket=%s;dbname=%s;charset=%s',
                (string) $config['unix_socket'],
                (string) ($config['dbname'] ?? ''),
                (string) ($config['charset'] ?? 'utf8mb4')
            );
        }
        return sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=%s',
            (string) ($config['host'] ?? '127.0.0.1'),
            (int) ($config['port'] ?? 3306),
            (string) ($config['dbname'] ?? ''),
            (string) ($config['charset'] ?? 'utf8mb4')
        );
    }

    public function quoteIdentifier(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    public function quoteTable(string $table): string
    {
        return $this->quoteIdentifier($table);
    }

    public function quoteColumn(string $column): string
    {
        if ($column === '*' || str_contains($column, '(')) {
            return $column;
        }
        if (str_contains($column, '.')) {
            return implode('.', array_map(fn (string $seg): string => $this->quoteIdentifier($seg), explode('.', $column)));
        }
        return $this->quoteIdentifier($column);
    }

    public function quoteFields(array $fields): array
    {
        return array_map(function (string $f): string {
            if ($f === '*') {
                return '*';
            }
            // 纯列名才加引号；聚合/表达式（含括号、空格、点号等）原样输出，避免 COUNT(*) 被误包裹
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $f)) {
                return $this->quoteIdentifier($f);
            }
            return $f;
        }, $fields);
    }

    public function lastInsertId(\PDO $pdo, string $table, string $primaryKey = 'id'): int
    {
        return (int) $pdo->lastInsertId();
    }

    public function randomFunction(): string
    {
        return 'RAND()';
    }

    public function jsonExtract(string $column, string $path): string
    {
        $col  = $this->quoteColumn($column);
        $norm = str_starts_with($path, '$') ? $path : '$.' . $path;
        $norm = str_replace("'", "''", $norm);
        return "JSON_EXTRACT({$col}, '{$norm}')";
    }

    public function jsonCast(string $expression): string
    {
        // MySQL 的 JSON_EXTRACT 返回 JSON 值，与数值比较时需 CAST 成数值类型
        return "CAST({$expression} AS REAL)";
    }

    /**
     * 编译批量 UPSERT（INSERT ... ON DUPLICATE KEY UPDATE）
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
        $sets = array_map(fn (string $c): string => $this->quoteIdentifier($c) . ' = VALUES(' . $this->quoteIdentifier($c) . ')', $upd);
        return $sql . ' ON DUPLICATE KEY UPDATE ' . implode(', ', $sets);
    }

    public function compileLimit(?int $limit, int $offset): string
    {
        if ($limit === null) {
            return '';
        }
        return $offset > 0
            ? " LIMIT {$offset}, {$limit}"
            : " LIMIT {$limit}";
    }

    public function requiresOrderByForLimit(): bool
    {
        return false;
    }

    // ------------------------------------------------------------------
    // Schema
    // ------------------------------------------------------------------

    public function compileCreate(Blueprint $bp): array
    {
        $lines = [];

        foreach ($bp->columns as $col) {
            $lines[] = $this->compileColumn($col);
        }

        // 表级主键（列自身未声明 primary 时）
        foreach ($bp->commands as $cmd) {
            if ($cmd['type'] === 'primary') {
                $cols    = implode(', ', array_map(fn ($c) => $this->quoteIdentifier($c), $cmd['columns']));
                $lines[] = 'PRIMARY KEY (' . $cols . ')';
            }
        }

        // 内联外键
        foreach ($bp->commands as $cmd) {
            if ($cmd['type'] === 'foreign') {
                $lines[] = $this->compileForeignInline($cmd['fk']);
            }
        }

        $sql = 'CREATE TABLE ' . $this->quoteTable($bp->table) . ' (' . implode(', ', $lines) . ')';

        $statements = [$sql];

        // 索引（唯一/普通）单独建
        foreach ($bp->commands as $cmd) {
            if ($cmd['type'] === 'unique' || $cmd['type'] === 'index') {
                $statements[] = $this->compileIndex($bp->table, $cmd);
            }
        }

        return $statements;
    }

    public function compileAlter(Blueprint $bp): array
    {
        $statements = [];

        if ($bp->renameTo !== null) {
            $statements[] = 'RENAME TABLE ' . $this->quoteTable($bp->table) . ' TO ' . $this->quoteTable($bp->renameTo);
        }

        foreach ($bp->columns as $col) {
            $statements[] = 'ALTER TABLE ' . $this->quoteTable($bp->table) . ' ADD COLUMN ' . $this->compileColumn($col);
        }

        foreach ($bp->commands as $cmd) {
            if ($cmd['type'] === 'unique' || $cmd['type'] === 'index') {
                $statements[] = $this->compileIndex($bp->table, $cmd);
            } elseif ($cmd['type'] === 'foreign') {
                $statements[] = $this->compileAddForeign($bp->table, $cmd['fk']);
            } elseif ($cmd['type'] === 'dropColumn') {
                foreach ($cmd['columns'] as $c) {
                    $statements[] = 'ALTER TABLE ' . $this->quoteTable($bp->table) . ' DROP COLUMN ' . $this->quoteIdentifier($c);
                }
            } elseif ($cmd['type'] === 'dropIndex') {
                $statements[] = 'DROP INDEX ' . $this->quoteIdentifier($cmd['name']);
            } elseif ($cmd['type'] === 'dropForeign') {
                $statements[] = 'ALTER TABLE ' . $this->quoteTable($bp->table) . ' DROP FOREIGN KEY ' . $this->quoteIdentifier($cmd['name']);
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

    // ------------------------------------------------------------------
    // Schema 内部
    // ------------------------------------------------------------------

    protected function compileColumn(Column $col): string
    {
        // 自增主键
        if ($col->autoIncrement) {
            $type = $col->unsigned ? 'INT UNSIGNED' : 'INT';
            return $this->quoteIdentifier($col->name) . ' ' . $type . ' NOT NULL AUTO_INCREMENT PRIMARY KEY';
        }

        $type = $this->mapType($col);
        $sql  = $this->quoteIdentifier($col->name) . ' ' . $type;

        if ($col->unsigned && in_array($col->type, ['integer', 'bigInteger', 'tinyInteger', 'decimal', 'float'], true)) {
            $sql .= ' UNSIGNED';
        }

        $sql .= $col->nullable ? ' NULL' : ' NOT NULL';

        if ($col->hasDefault) {
            $sql .= ' DEFAULT ' . $this->compileDefault($col->default);
        }

        if ($col->unique) {
            $sql .= ' UNIQUE';
        }

        if ($col->comment !== '') {
            $sql .= " COMMENT '" . str_replace("'", "''", $col->comment) . "'";
        }

        return $sql;
    }

    protected function mapType(Column $col): string
    {
        switch ($col->type) {
            case 'string':
            case 'char':
                return 'VARCHAR(' . ($col->length ?: 255) . ')';
            case 'text':
                return 'TEXT';
            case 'integer':
                return 'INT';
            case 'tinyInteger':
                return 'TINYINT';
            case 'bigInteger':
                return 'BIGINT';
            case 'boolean':
                return 'TINYINT(1)';
            case 'float':
                return 'DOUBLE';
            case 'decimal':
                return 'DECIMAL(' . ($col->length ?: 8) . ',' . ($col->scale ?: 2) . ')';
            case 'date':
                return 'DATE';
            case 'dateTime':
            case 'timestamp':
                return 'DATETIME';
            case 'time':
                return 'TIME';
            case 'json':
                return 'JSON';
            case 'enum':
                $vals = implode(', ', array_map(fn ($v) => "'" . str_replace("'", "''", (string) $v) . "'", $col->enumValues));
                return 'ENUM(' . $vals . ')';
            default:
                return 'TEXT';
        }
    }

    protected function compileDefault(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_array($value)) {
            return "'" . str_replace("'", "''", json_encode($value, JSON_UNESCAPED_UNICODE)) . "'";
        }
        return "'" . str_replace("'", "''", (string) $value) . "'";
    }

    /**
     * @param array{type:string,columns:list<string>,name:?string} $cmd
     */
    protected function compileIndex(string $table, array $cmd): string
    {
        $name   = $cmd['name'] ?? ('ix_' . $table . '_' . implode('_', $cmd['columns']));
        $cols   = implode(', ', array_map(fn ($c) => $this->quoteIdentifier($c), $cmd['columns']));
        $unique = $cmd['type'] === 'unique' ? 'UNIQUE ' : '';
        return 'CREATE ' . $unique . 'INDEX ' . $this->quoteIdentifier($name) . ' ON ' . $this->quoteTable($table) . ' (' . $cols . ')';
    }

    protected function compileForeignInline(ForeignKey $fk): string
    {
        $sql = 'CONSTRAINT ' . $this->quoteIdentifier($fk->name) . ' FOREIGN KEY (' . $this->quoteIdentifier($fk->column) . ')'
             . ' REFERENCES ' . $this->quoteTable((string) $fk->on) . ' (' . $this->quoteIdentifier((string) $fk->references) . ')';
        if ($fk->onDelete !== '') {
            $sql .= ' ON DELETE ' . $fk->onDelete;
        }
        return $sql;
    }

    protected function compileAddForeign(string $table, ForeignKey $fk): string
    {
        $sql = 'ALTER TABLE ' . $this->quoteTable($table) . ' ADD CONSTRAINT ' . $this->quoteIdentifier($fk->name)
             . ' FOREIGN KEY (' . $this->quoteIdentifier($fk->column) . ') REFERENCES ' . $this->quoteTable((string) $fk->on) . ' (' . $this->quoteIdentifier((string) $fk->references) . ')';
        if ($fk->onDelete !== '') {
            $sql .= ' ON DELETE ' . $fk->onDelete;
        }
        return $sql;
    }
}
