<?php

namespace Normann\LocalDataBlurrer\Support;

use SilverStripe\Core\ClassInfo;
use SilverStripe\ORM\DataObject;

/**
 * Turns rules into physical tables, and finds the record IDs a rule matches.
 */
class Resolver
{
    public function __construct(
        private Db $db,
        private Reporter $reporter
    ) {
    }

    /**
     * @return Target[]
     */
    public function resolve(Rule $rule): array
    {
        if ($rule->class !== null) {
            $target = $this->resolveClass($rule->class);
            return $target ? [$target] : [];
        }

        $targets = [];
        foreach ($rule->tables as $pattern) {
            $matched = $this->matchTables($pattern);
            if (!$matched) {
                $this->reporter->notice("Rule '{$rule->name}': no table matches '$pattern', skipped");
            }
            foreach ($matched as $table) {
                $target = new Target();
                $target->label = 'table ' . $table;
                $target->isClass = false;
                $target->base = $table;
                $target->tables = [$table];
                $target->variants = [Target::STAGE => [$table => $table]];
                $target->rawKey = $this->db->keyColumn($table, $rule->key);
                $targets[] = $target;
            }
        }
        return $targets;
    }

    public function resolveClass(string $class): ?Target
    {
        if (!class_exists($class) || !is_a($class, DataObject::class, true)) {
            $this->reporter->notice("Class $class is not installed, skipped");
            return null;
        }

        $schema = DataObject::getSchema();
        $baseClass = $schema->baseDataClass($class);
        $baseTable = $schema->tableName($baseClass);
        if (!$this->db->table($baseTable)) {
            $this->reporter->notice("Table $baseTable for $class does not exist (run dev/build?), skipped");
            return null;
        }

        $tables = [$baseTable];
        foreach (ClassInfo::dataClassesFor($class) as $dataClass) {
            if (!$schema->classHasTable($dataClass)) {
                continue;
            }
            $table = $schema->tableName($dataClass);
            if (!in_array($table, $tables, true) && $this->db->table($table)) {
                $tables[] = $this->db->table($table);
            }
        }

        $target = new Target();
        $target->label = $class;
        $target->isClass = true;
        $target->base = $this->db->table($baseTable);
        $target->tables = $tables;
        $target->classFilter = $class === $baseClass ? [] : array_values(ClassInfo::subclassesFor($class));

        foreach ([Target::STAGE, Target::LIVE, Target::VERSIONS] as $suffix) {
            if (!$this->db->table($target->base . $suffix)) {
                continue;
            }
            foreach ($tables as $table) {
                if ($actual = $this->db->table($table . $suffix)) {
                    $target->variants[$suffix][$table] = $actual;
                }
            }
        }

        return $target;
    }

    /**
     * Record IDs (ID / RecordID) matched by a class target, across draft, live and history.
     *
     * In `$where`, refer to columns by their stage table name, e.g. "Member"."Email" —
     * the live and versions tables are aliased to their stage names.
     *
     * @return int[]
     */
    public function collectIds(Target $target, ?string $where): array
    {
        $ids = [];
        foreach ($target->variants as $suffix => $map) {
            $key = Db::q(Target::keyFor($suffix));
            $baseAlias = Db::q($target->base);
            $sql = "SELECT DISTINCT $baseAlias.$key FROM " . Db::q($map[$target->base]) . " AS $baseAlias";
            if ($where !== null) {
                foreach ($map as $stageTable => $actual) {
                    if ($stageTable === $target->base) {
                        continue;
                    }
                    $alias = Db::q($stageTable);
                    $sql .= ' LEFT JOIN ' . Db::q($actual) . " AS $alias ON $alias.$key = $baseAlias.$key";
                    if ($suffix === Target::VERSIONS) {
                        $sql .= " AND $alias.\"Version\" = $baseAlias.\"Version\"";
                    }
                }
            }
            $conditions = [];
            if ($target->classFilter) {
                $conditions[] = "$baseAlias.\"ClassName\" IN ("
                    . implode(',', array_map([$this->db, 'quote'], $target->classFilter)) . ')';
            }
            if ($where !== null) {
                $conditions[] = '(' . $where . ')';
            }
            if ($conditions) {
                $sql .= ' WHERE ' . implode(' AND ', $conditions);
            }
            foreach ($this->db->values($sql) as $id) {
                $ids[(int) $id] = true;
            }
        }
        unset($ids[0]);
        return array_keys($ids);
    }

    /**
     * @return string[]
     */
    private function matchTables(string $pattern): array
    {
        if (!str_contains($pattern, '*')) {
            $table = $this->db->table($pattern);
            return $table ? [$table] : [];
        }
        $regex = '/^' . str_replace('\*', '.*', preg_quote($pattern, '/')) . '$/i';
        return array_values(array_filter($this->db->tables(), fn ($t) => preg_match($regex, $t)));
    }
}
