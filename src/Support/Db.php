<?php

namespace Normann\LocalDataBlurrer\Support;

use SilverStripe\ORM\DB as SilverStripeDB;

/**
 * Thin, cached wrapper around the Silverstripe DB API (MySQL / MariaDB).
 *
 * All SQL uses ANSI double-quoted identifiers, which Silverstripe enables on every
 * MySQL/MariaDB connection (MySQLDatabase::$sql_mode = 'ANSI').
 */
class Db
{
    public const TEXT_TYPES = ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext'];

    public const DATE_TYPES = ['date', 'datetime', 'timestamp'];

    /** @var array<string,string>|null lower-case name => actual name */
    private ?array $tables = null;

    /** @var array<string,array<string,array{name:string,type:string,length:?int,nullable:bool}>>|null */
    private ?array $columns = null;

    public static function q(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    public function quote($value): string
    {
        return SilverStripeDB::get_conn()->quoteString((string) $value);
    }

    /**
     * "IN (...)" list of integers.
     */
    public static function inList(array $ids): string
    {
        return '(' . implode(',', array_map('intval', $ids)) . ')';
    }

    /**
     * @return array<string,string> lower-case name => actual name
     */
    public function tables(): array
    {
        if ($this->tables === null) {
            $this->tables = [];
            foreach ($this->values(
                'SELECT "TABLE_NAME" FROM information_schema."TABLES"'
                . ' WHERE "TABLE_SCHEMA" = DATABASE() AND "TABLE_TYPE" = \'BASE TABLE\''
            ) as $table) {
                $this->tables[strtolower($table)] = $table;
            }
        }
        return $this->tables;
    }

    /**
     * Actual (correctly cased) table name, or null if it doesn't exist.
     */
    public function table(string $name): ?string
    {
        return $this->tables()[strtolower($name)] ?? null;
    }

    /**
     * @return array<string,array{name:string,type:string,length:?int,nullable:bool}> keyed by lower-case column
     */
    public function columnInfo(string $table): array
    {
        if ($this->columns === null) {
            $this->columns = [];
            $rows = $this->rows(
                'SELECT "TABLE_NAME", "COLUMN_NAME", "DATA_TYPE", "CHARACTER_MAXIMUM_LENGTH", "IS_NULLABLE"'
                . ' FROM information_schema."COLUMNS" WHERE "TABLE_SCHEMA" = DATABASE()'
                . ' ORDER BY "TABLE_NAME", "ORDINAL_POSITION"'
            );
            foreach ($rows as $row) {
                $this->columns[strtolower($row['TABLE_NAME'])][strtolower($row['COLUMN_NAME'])] = [
                    'name' => $row['COLUMN_NAME'],
                    'type' => strtolower($row['DATA_TYPE']),
                    'length' => $row['CHARACTER_MAXIMUM_LENGTH'] === null ? null : (int) $row['CHARACTER_MAXIMUM_LENGTH'],
                    'nullable' => strtoupper($row['IS_NULLABLE']) === 'YES',
                ];
            }
        }
        return $this->columns[strtolower($table)] ?? [];
    }

    /**
     * @return string[] actual column names
     */
    public function columns(string $table): array
    {
        return array_column($this->columnInfo($table), 'name');
    }

    /**
     * Actual (correctly cased) column name, or null if it doesn't exist.
     */
    public function column(string $table, string $column): ?string
    {
        return $this->columnInfo($table)[strtolower($column)]['name'] ?? null;
    }

    public function forget(): void
    {
        $this->tables = null;
        $this->columns = null;
    }

    /**
     * Run a write statement and return the number of affected rows.
     */
    public function exec(string $sql, array $params = []): int
    {
        if ($params) {
            SilverStripeDB::prepared_query($sql, $params);
        } else {
            SilverStripeDB::query($sql);
        }
        return (int) SilverStripeDB::affected_rows();
    }

    /**
     * First column of every row.
     */
    public function values(string $sql, array $params = []): array
    {
        $query = $params ? SilverStripeDB::prepared_query($sql, $params) : SilverStripeDB::query($sql);
        return $query->column();
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function rows(string $sql, array $params = []): array
    {
        $query = $params ? SilverStripeDB::prepared_query($sql, $params) : SilverStripeDB::query($sql);
        $rows = [];
        foreach ($query as $row) {
            $rows[] = $row;
        }
        return $rows;
    }

    public function scalar(string $sql, array $params = [])
    {
        $query = $params ? SilverStripeDB::prepared_query($sql, $params) : SilverStripeDB::query($sql);
        return $query->value();
    }

    public function count(string $table, ?string $where = null): int
    {
        return (int) $this->scalar(
            'SELECT COUNT(*) FROM ' . self::q($table) . ($where ? ' WHERE ' . $where : '')
        );
    }

    public function databaseName(): string
    {
        return (string) SilverStripeDB::get_conn()->getSelectedDatabase();
    }

    /**
     * Key column for {id} substitution: RecordID for *_Versions tables, otherwise ID.
     */
    public function keyColumn(string $table, ?string $preferred = null): ?string
    {
        if ($preferred !== null) {
            return $this->column($table, $preferred);
        }
        if (preg_match('/_Versions$/i', $table) && $this->column($table, 'RecordID')) {
            return $this->column($table, 'RecordID');
        }
        return $this->column($table, 'ID');
    }
}
