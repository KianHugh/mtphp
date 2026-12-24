<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Database\Drivers;

use Mtphp\Database\Schema\Blueprint;
use Mtphp\Database\Schema\Column;
use Mtphp\Database\Schema\ForeignKey;

/**
 * SQL Server 驱动（零依赖，独立实现）
 *
 * 与 MySQL 的差异点：
 *  - DSN 用 sqlsrv: 前缀（依赖 pdo_sqlsrv 扩展）
 *  - 标识符用方括号 [name]
 *  - 自增主键用 IDENTITY(1,1)
 *  - 没有 LIMIT/OFFSET 关键字，分页用 OFFSET ... ROWS FETCH NEXT ... ROWS ONLY
 *    （SQL Server 要求配合 ORDER BY，故 requiresOrderByForLimit() 返回 true）
 *  - 没有 ON DUPLICATE KEY，UPSERT 用 MERGE INTO ... USING (VALUES ...)
 *  - 自增主键不能靠 PDO::lastInsertId() 取，改用 SELECT SCOPE_IDENTITY()
 *  - JSON 提取用 JSON_VALUE(col, '$.path')
 *
 * 另支持 schema 前缀（如 dbo.orders）：quoteTable() 会对含点号的表名逐段引用。
 */
class SqlsrvDriver extends MysqlDriver
{
    public function name(): string
    {
        return 'sqlsrv';
    }

    public function dsn(array $config): string
    {
        $server = (string) ($config['host'] ?? '127.0.0.1');
        $port   = (int) ($config['port'] ?? 1433);
        $parts  = [];

        // 允许 host 里直接写 "SERVER,1433" 形式
        if (str_contains($server, ',')) {
            $parts[] = 'Server=' . $server;
        } else {
            $parts[] = 'Server=' . $server . ',' . $port;
        }

        $parts[] = 'Database=' . (string) ($config['dbname'] ?? '');

        if (!empty($config['appname'])) {
            $parts[] = 'APP=' . (string) $config['appname'];
        }
        if (isset($config['trust_server_certificate'])) {
            $parts[] = 'TrustServerCertificate=' . ($config['trust_server_certificate'] ? '1' : '0');
        }
        if (isset($config['encrypt'])) {
            $parts[] = 'Encrypt=' . ($config['encrypt'] ? '1' : '0');
        }
        if (isset($config['login_timeout'])) {
            $parts[] = 'LoginTimeout=' . (int) $config['login_timeout'];
        }

        return 'sqlsrv:' . implode(';', $parts);
    }

    public function quoteIdentifier(string $name): string
    {
        return '[' . str_replace(']', ']]', $name) . ']';
    }

    public function quoteTable(string $table): string
    {
        // 支持 schema.table 形式：dbo.orders → [dbo].[orders]
        if (str_contains($table, '.')) {
            return implode('.', array_map(fn (string $seg): string => $this->quoteIdentifier($seg), explode('.', $table)));
        }
        return $this->quoteIdentifier($table);
    }

    /**
     * SQL Server 的 PDO::lastInsertId() 不返回 IDENTITY 值，改用 SCOPE_IDENTITY()。
     */
    public function lastInsertId(\PDO $pdo, string $table, string $primaryKey = 'id'): int
    {
        try {
            $stmt = $pdo->query('SELECT SCOPE_IDENTITY()');
            if ($stmt === false) {
                return 0;
            }
            $val = $stmt->fetchColumn();
            return $val === false || $val === null ? 0 : (int) $val;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public function randomFunction(): string
    {
        return 'NEWID()';
    }

    public function jsonExtract(string $column, string $path): string
    {
        $col  = $this->quoteColumn($column);
        $norm = str_starts_with($path, '$') ? $path : '$.' . $path;
        $norm = str_replace("'", "''", $norm);
        return "JSON_VALUE({$col}, '{$norm}')";
    }

    public function jsonCast(string $expression): string
    {
        return "CAST({$expression} AS FLOAT)";
    }

    /**
     * 编译批量 UPSERT（MERGE INTO ... USING (VALUES ...) AS src (...)）
     *
     * MERGE 的语义与 ON DUPLICATE KEY 一致：命中则更新，未命中则插入。
     *
     * 注意：USING 的列别名必须与列名一致（VALUES 里是位置对应），
     * 因此这里直接用原始列名作为 source 列名，不加前缀；
     * 冲突判定与更新都写成「目标别名 = 源列名」。
     *
     * 绑定顺序与 VALUES 中的行列顺序一致。
     */
    public function compileUpsert(string $table, array $columns, array $uniqueBy, ?array $update, int $rowCount): string
    {
        $tuples = [];
        for ($i = 0; $i < $rowCount; $i++) {
            $tuples[] = '(' . rtrim(str_repeat('?, ', count($columns)), ', ') . ')';
        }

        $srcCols = implode(', ', array_map(fn (string $c) => $this->quoteIdentifier($c), $columns));
        $on      = implode(' AND ', array_map(
            fn (string $c) => $this->quoteIdentifier('tgt') . '.' . $this->quoteIdentifier($c)
                          . ' = ' . $this->quoteIdentifier('src') . '.' . $this->quoteIdentifier($c),
            $uniqueBy
        ));

        $upd  = $update ?? $columns;
        $sets = array_map(
            fn (string $c) => $this->quoteIdentifier('tgt') . '.' . $this->quoteIdentifier($c)
                           . ' = ' . $this->quoteIdentifier('src') . '.' . $this->quoteIdentifier($c),
            $upd
        );

        $sql = 'MERGE INTO ' . $this->quoteTable($table) . ' AS ' . $this->quoteIdentifier('tgt') . "\n"
             . 'USING (VALUES ' . implode(', ', $tuples) . ') AS ' . $this->quoteIdentifier('src') . ' (' . $srcCols . ')' . "\n"
             . 'ON ' . $on;

        if ($sets !== []) {
            $sql .= "\nWHEN MATCHED THEN UPDATE SET " . implode(', ', $sets);
        }
        $sql .= "\nWHEN NOT MATCHED THEN INSERT (" . $srcCols . ') VALUES ('
             . implode(', ', array_map(fn (string $c) => $this->quoteIdentifier('src') . '.' . $this->quoteIdentifier($c), $columns)) . ')';

        return $sql;
    }

    /**
     * SQL Server 分页：OFFSET n ROWS FETCH NEXT m ROWS ONLY（需配合 ORDER BY）
     */
    public function compileLimit(?int $limit, int $offset): string
    {
        if ($limit === null && $offset <= 0) {
            return '';
        }
        $offset = max(0, $offset);
        if ($limit === null) {
            return " OFFSET {$offset} ROWS";
        }
        return " OFFSET {$offset} ROWS FETCH NEXT {$limit} ROWS ONLY";
    }

    public function requiresOrderByForLimit(): bool
    {
        return true;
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

        foreach ($bp->commands as $cmd) {
            if ($cmd['type'] === 'primary') {
                $cols    = implode(', ', array_map(fn ($c) => $this->quoteIdentifier($c), $cmd['columns']));
                $lines[] = 'PRIMARY KEY (' . $cols . ')';
            }
        }

        foreach ($bp->commands as $cmd) {
            if ($cmd['type'] === 'foreign') {
                $lines[] = $this->compileForeignInline($cmd['fk']);
            }
        }

        $sql = 'CREATE TABLE ' . $this->quoteTable($bp->table) . ' (' . implode(', ', $lines) . ')';

        $statements = [$sql];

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
            // SQL Server 没有 RENAME TABLE，用存储过程 sp_rename
            $statements[] = "EXEC sp_rename " . $this->quoteTable($bp->table) . ', ' . $this->quoteTable($bp->renameTo);
        }

        foreach ($bp->columns as $col) {
            $statements[] = 'ALTER TABLE ' . $this->quoteTable($bp->table) . ' ADD ' . $this->compileColumn($col);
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
                $statements[] = 'DROP INDEX ' . $this->quoteIdentifier($cmd['name']) . ' ON ' . $this->quoteTable($bp->table);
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
        return 'SELECT TOP 1 1 FROM ' . $this->quoteTable($table);
    }

    protected function compileColumn(Column $col): string
    {
        if ($col->autoIncrement) {
            $type = $col->type === 'bigInteger' ? 'BIGINT' : 'INT';
            return $this->quoteIdentifier($col->name) . ' ' . $type . ' IDENTITY(1,1) NOT NULL PRIMARY KEY';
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
            case 'string':
            case 'char':
                return 'NVARCHAR(' . ($col->length ?: 255) . ')';
            case 'text':
                return 'NVARCHAR(MAX)';
            case 'integer':
                return 'INT';
            case 'tinyInteger':
                return 'SMALLINT';
            case 'bigInteger':
                return 'BIGINT';
            case 'boolean':
                return 'BIT';
            case 'float':
                return 'FLOAT';
            case 'decimal':
                return 'DECIMAL(' . ($col->length ?: 8) . ',' . ($col->scale ?: 2) . ')';
            case 'date':
                return 'DATE';
            case 'dateTime':
            case 'timestamp':
                return 'DATETIME2';
            case 'time':
                return 'TIME';
            case 'json':
                return 'NVARCHAR(MAX)';
            case 'enum':
                return 'NVARCHAR(50)';
            default:
                return 'NVARCHAR(MAX)';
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
            return "N'" . str_replace("'", "''", json_encode($value, JSON_UNESCAPED_UNICODE)) . "'";
        }
        return "N'" . str_replace("'", "''", (string) $value) . "'";
    }

    protected function compileIndex(string $table, array $cmd): string
    {
        $name   = $cmd['name'] ?? ('ix_' . str_replace('.', '_', $table) . '_' . implode('_', $cmd['columns']));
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
