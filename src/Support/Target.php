<?php

namespace Normann\LocalDataBlurrer\Support;

/**
 * The physical tables a rule applies to.
 *
 * For a DataObject class this is every table in its hierarchy (ancestors and
 * descendants that have a table), across every variant that exists:
 *   ''          stage / draft table       (rows keyed by "ID")
 *   '_Live'     published table           (rows keyed by "ID")
 *   '_Versions' version history           (rows keyed by "RecordID")
 */
class Target
{
    public const STAGE = '';
    public const LIVE = '_Live';
    public const VERSIONS = '_Versions';

    public string $label;

    public bool $isClass;

    /** Base (stage) table name. Used as the SQL alias of the base table in `where` clauses. */
    public string $base;

    /** @var string[] stage table names, base table first */
    public array $tables = [];

    /** @var string[] ClassName values to restrict to; empty = whole hierarchy / raw table */
    public array $classFilter = [];

    /** @var array<string,array<string,string>> variant suffix => [stage table => actual variant table] */
    public array $variants = [];

    /** Column used for {id} in raw tables (class tables always use ID / RecordID). */
    public ?string $rawKey = null;

    public static function keyFor(string $suffix): string
    {
        return $suffix === self::VERSIONS ? 'RecordID' : 'ID';
    }

    /**
     * Every physical table of every variant.
     *
     * @return string[]
     */
    public function allTables(): array
    {
        $all = [];
        foreach ($this->variants as $map) {
            foreach ($map as $actual) {
                $all[] = $actual;
            }
        }
        return $all;
    }

    /**
     * True when the target is the whole of every table (no ClassName filter).
     */
    public function isWholeTable(): bool
    {
        return !$this->classFilter;
    }
}
