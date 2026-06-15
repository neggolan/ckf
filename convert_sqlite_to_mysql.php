<?php

declare(strict_types=1);

$sqlitePath = __DIR__.'/database/database.sqlite';
$mysqlDumpPath = __DIR__.'/database/dump.sql';

if (! is_file($sqlitePath)) {
    fwrite(STDERR, "Missing SQLite database: {$sqlitePath}\n");
    exit(1);
}

$sqlite = new PDO('sqlite:'.$sqlitePath);
$sqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$sqlite->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

function qi(string $identifier): string
{
    return '`'.str_replace('`', '``', $identifier).'`';
}

function sqliteIdentifier(string $identifier): string
{
    return '"'.str_replace('"', '""', $identifier).'"';
}

function sqlString(string $value): string
{
    return "'".str_replace(
        ["\\", "\0", "\n", "\r", "'", "\x1a"],
        ["\\\\", "\\0", "\\n", "\\r", "''", "\\Z"],
        $value
    )."'";
}

function normalizeDefault(mixed $default, string $mysqlType): ?string
{
    if ($default === null || in_array($mysqlType, ['TEXT', 'BLOB'], true)) {
        return null;
    }

    $default = trim((string) $default);

    if (strcasecmp($default, 'true') === 0 || strcasecmp($default, "'true'") === 0) {
        return '1';
    }

    if (strcasecmp($default, 'false') === 0 || strcasecmp($default, "'false'") === 0) {
        return '0';
    }

    if (strcasecmp($default, 'CURRENT_TIMESTAMP') === 0) {
        return 'CURRENT_TIMESTAMP';
    }

    return $default;
}

function mysqlColumnType(array $column, array $foreignColumns): string
{
    $name = (string) $column['name'];
    $type = strtolower((string) $column['type']);

    if ((int) $column['pk'] > 0 && str_contains($type, 'int')) {
        return $name === 'id' ? 'BIGINT UNSIGNED' : 'INT UNSIGNED';
    }

    if (isset($foreignColumns[$name])) {
        return 'BIGINT UNSIGNED';
    }

    if (str_contains($type, 'tinyint')) {
        return 'TINYINT(1)';
    }

    if ($name === 'year') {
        return 'YEAR';
    }

    if (str_contains($type, 'int')) {
        if (in_array($name, ['seating_capacity'], true)) {
            return 'TINYINT UNSIGNED';
        }

        if (in_array($name, ['quantity', 'extra_hours'], true)) {
            return 'INT UNSIGNED';
        }

        return 'INT';
    }

    if (str_contains($type, 'numeric') || str_contains($type, 'decimal')) {
        return 'DECIMAL(10,2)';
    }

    if ($type === 'date') {
        return 'DATE';
    }

    if (str_contains($type, 'datetime') || str_contains($type, 'timestamp')) {
        return 'DATETIME';
    }

    if (str_contains($type, 'varchar') || str_contains($type, 'char')) {
        return 'VARCHAR(255)';
    }

    if (str_contains($type, 'text') || $type === '') {
        return 'TEXT';
    }

    if (str_contains($type, 'blob')) {
        return 'BLOB';
    }

    if (str_contains($type, 'real') || str_contains($type, 'double') || str_contains($type, 'float')) {
        return 'DOUBLE';
    }

    return 'TEXT';
}

$tables = $sqlite->query(
    "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY rowid"
)->fetchAll(PDO::FETCH_COLUMN);

$output = [];
$output[] = 'SET NAMES utf8mb4;';
$output[] = "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';";
$output[] = 'SET FOREIGN_KEY_CHECKS = 0;';
$output[] = '';

$autoIncrementTables = [];
$indexStatements = [];

foreach ($tables as $table) {
    $columns = $sqlite->query('PRAGMA table_info('.sqliteIdentifier((string) $table).')')->fetchAll();
    $foreignKeys = $sqlite->query('PRAGMA foreign_key_list('.sqliteIdentifier((string) $table).')')->fetchAll();
    $foreignColumns = [];

    foreach ($foreignKeys as $foreignKey) {
        $foreignColumns[(string) $foreignKey['from']] = true;
    }

    $lines = [];
    $primaryKeys = [];

    foreach ($columns as $column) {
        $name = (string) $column['name'];
        $type = mysqlColumnType($column, $foreignColumns);
        $isPrimary = (int) $column['pk'] > 0;
        $isAutoIncrement = $isPrimary && $name === 'id' && str_contains(strtolower((string) $column['type']), 'int');
        $nullable = ((int) $column['notnull'] === 0 && ! $isPrimary) ? 'NULL' : 'NOT NULL';
        $definition = '  '.qi($name).' '.$type.' '.$nullable;

        if ($isAutoIncrement) {
            $definition .= ' AUTO_INCREMENT';
            $autoIncrementTables[] = (string) $table;
        }

        $default = normalizeDefault($column['dflt_value'], $type);
        if ($default !== null && ! $isAutoIncrement) {
            $definition .= ' DEFAULT '.$default;
        }

        $lines[] = $definition;

        if ($isPrimary) {
            $primaryKeys[(int) $column['pk']] = $name;
        }
    }

    if ($primaryKeys !== []) {
        ksort($primaryKeys);
        $lines[] = '  PRIMARY KEY ('.implode(', ', array_map('qi', $primaryKeys)).')';
    }

    $foreignGroups = [];
    foreach ($foreignKeys as $foreignKey) {
        $foreignGroups[(int) $foreignKey['id']][] = $foreignKey;
    }

    foreach ($foreignGroups as $foreignGroup) {
        usort($foreignGroup, fn (array $a, array $b): int => (int) $a['seq'] <=> (int) $b['seq']);

        $fromColumns = array_map(fn (array $fk): string => (string) $fk['from'], $foreignGroup);
        $toColumns = array_map(fn (array $fk): string => (string) $fk['to'], $foreignGroup);
        $targetTable = (string) $foreignGroup[0]['table'];
        $constraintName = substr((string) $table.'_'.implode('_', $fromColumns).'_foreign', 0, 64);
        $foreignSql = '  CONSTRAINT '.qi($constraintName).' FOREIGN KEY ('.implode(', ', array_map('qi', $fromColumns)).') REFERENCES '.qi($targetTable).' ('.implode(', ', array_map('qi', $toColumns)).')';
        $onDelete = strtoupper((string) $foreignGroup[0]['on_delete']);
        $onUpdate = strtoupper((string) $foreignGroup[0]['on_update']);

        if ($onDelete !== '' && $onDelete !== 'NO ACTION') {
            $foreignSql .= ' ON DELETE '.$onDelete;
        }

        if ($onUpdate !== '' && $onUpdate !== 'NO ACTION') {
            $foreignSql .= ' ON UPDATE '.$onUpdate;
        }

        $lines[] = $foreignSql;
    }

    $output[] = 'CREATE TABLE '.qi((string) $table).' (';
    $output[] = implode(",\n", $lines);
    $output[] = ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;';
    $output[] = '';

    $indexes = $sqlite->query('PRAGMA index_list('.sqliteIdentifier((string) $table).')')->fetchAll();
    foreach ($indexes as $index) {
        $indexName = (string) $index['name'];
        if (str_starts_with($indexName, 'sqlite_autoindex_')) {
            continue;
        }

        $indexColumns = $sqlite->query('PRAGMA index_info('.sqliteIdentifier($indexName).')')->fetchAll();
        if ($indexColumns === []) {
            continue;
        }

        usort($indexColumns, fn (array $a, array $b): int => (int) $a['seqno'] <=> (int) $b['seqno']);
        $prefix = ((int) $index['unique'] === 1) ? 'CREATE UNIQUE INDEX ' : 'CREATE INDEX ';
        $indexStatements[] = $prefix.qi($indexName).' ON '.qi((string) $table).' ('.implode(', ', array_map(fn (array $col): string => qi((string) $col['name']), $indexColumns)).');';
    }
}

foreach ($tables as $table) {
    $columns = $sqlite->query('PRAGMA table_info('.sqliteIdentifier((string) $table).')')->fetchAll();
    $columnNames = array_map(fn (array $column): string => (string) $column['name'], $columns);
    $boolColumns = [];

    foreach ($columns as $column) {
        if (str_contains(strtolower((string) $column['type']), 'tinyint')) {
            $boolColumns[(string) $column['name']] = true;
        }
    }

    $rows = $sqlite->query('SELECT * FROM '.sqliteIdentifier((string) $table))->fetchAll();
    foreach ($rows as $row) {
        $values = [];
        foreach ($columnNames as $columnName) {
            $value = $row[$columnName];

            if ($value === null) {
                $values[] = 'NULL';
            } elseif (isset($boolColumns[$columnName]) && is_string($value) && strcasecmp($value, 'true') === 0) {
                $values[] = '1';
            } elseif (isset($boolColumns[$columnName]) && is_string($value) && strcasecmp($value, 'false') === 0) {
                $values[] = '0';
            } elseif (is_int($value) || is_float($value)) {
                $values[] = (string) $value;
            } else {
                $values[] = sqlString((string) $value);
            }
        }

        $output[] = 'INSERT INTO '.qi((string) $table).' ('.implode(', ', array_map('qi', $columnNames)).') VALUES ('.implode(', ', $values).');';
    }
}

if ($indexStatements !== []) {
    $output[] = '';
    array_push($output, ...$indexStatements);
}

foreach (array_unique($autoIncrementTables) as $table) {
    $maxId = (int) $sqlite->query('SELECT COALESCE(MAX('.sqliteIdentifier('id').'), 0) FROM '.sqliteIdentifier((string) $table))->fetchColumn();
    $output[] = 'ALTER TABLE '.qi((string) $table).' AUTO_INCREMENT = '.($maxId + 1).';';
}

$output[] = '';
$output[] = 'SET FOREIGN_KEY_CHECKS = 1;';
$output[] = '';

file_put_contents($mysqlDumpPath, implode("\n", $output));

echo "Wrote MySQL-compatible dump to {$mysqlDumpPath}\n";
echo 'Tables converted: '.count($tables)."\n";
