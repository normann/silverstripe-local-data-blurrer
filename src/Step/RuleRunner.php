<?php

namespace Normann\LocalDataBlurrer\Step;

use Normann\LocalDataBlurrer\Masker\Masker;
use Normann\LocalDataBlurrer\Masker\MaskerFactory;
use Normann\LocalDataBlurrer\Support\Db;
use Normann\LocalDataBlurrer\Support\Reporter;
use Normann\LocalDataBlurrer\Support\Resolver;
use Normann\LocalDataBlurrer\Support\Rule;
use Normann\LocalDataBlurrer\Support\Target;

/**
 * Applies the explicit `rules` config (anonymise / delete / keep), and records which
 * tables and columns they cover so the automatic PII pass leaves those alone.
 */
class RuleRunner
{
    /** @var array<string,array<string,bool>> lower table => [lower column | '*' => true] */
    private array $coverage = [];

    public function __construct(
        private Db $db,
        private Resolver $resolver,
        private MaskerFactory $factory,
        private Reporter $reporter,
        private int $chunkSize,
        private bool $preserveEmpty
    ) {
    }

    /**
     * @param Target[] $targets
     */
    public function register(Rule $rule, array $targets): void
    {
        foreach ($targets as $target) {
            // A rule only takes columns away from the automatic pass when it covers every row:
            // 'keep' always does (its `where` is ignored); anonymise/delete only without `where`
            // or ClassName filter - otherwise the automatic pass still blurs the other rows first.
            $everyRow = $rule->where === null && $target->isWholeTable();
            if ($rule->action !== Rule::ACTION_KEEP && !$everyRow) {
                continue;
            }
            $wholeTable = ($rule->action === Rule::ACTION_DELETE)
                || ($rule->action === Rule::ACTION_KEEP && !$rule->fields);
            foreach ($target->allTables() as $table) {
                $key = strtolower($table);
                if ($wholeTable) {
                    $this->coverage[$key]['*'] = true;
                    continue;
                }
                foreach (array_keys($rule->fields) as $column) {
                    $this->coverage[$key][strtolower($column)] = true;
                }
            }
        }
    }

    public function isTableCovered(string $table): bool
    {
        return isset($this->coverage[strtolower($table)]['*']);
    }

    public function isColumnCovered(string $table, string $column): bool
    {
        $key = strtolower($table);
        return isset($this->coverage[$key]['*']) || isset($this->coverage[$key][strtolower($column)]);
    }

    /**
     * @param Target[] $targets
     */
    public function run(Rule $rule, array $targets, bool $dryRun): void
    {
        foreach ($targets as $target) {
            match ($rule->action) {
                Rule::ACTION_DELETE => $this->delete($rule, $target, $dryRun),
                Rule::ACTION_ANONYMISE => $this->anonymise($rule, $target, $dryRun),
                default => $this->reporter->line(
                    "[{$rule->name}] {$target->label}: kept as is (reviewed"
                    . ($rule->fields ? ': ' . implode(', ', array_keys($rule->fields)) : '') . ')'
                ),
            };
        }
    }

    private function delete(Rule $rule, Target $target, bool $dryRun): void
    {
        $verb = $dryRun ? 'would delete' : 'deleted';

        if (!$target->isClass) {
            $count = $this->db->count($target->base, $rule->where);
            $this->reporter->line("[{$rule->name}] {$target->label}: $verb $count rows");
            if (!$dryRun && $count) {
                $this->db->exec($rule->where === null
                    ? 'TRUNCATE TABLE ' . Db::q($target->base)
                    : 'DELETE FROM ' . Db::q($target->base) . ' WHERE ' . $rule->where);
            }
            return;
        }

        if ($rule->where === null && $target->isWholeTable()) {
            $count = $this->db->count($target->base);
            $this->reporter->line("[{$rule->name}] {$target->label}: $verb all $count records (incl. live/history)");
            if (!$dryRun) {
                foreach ($target->allTables() as $table) {
                    $this->db->exec('TRUNCATE TABLE ' . Db::q($table));
                }
            }
            return;
        }

        $ids = $this->resolver->collectIds($target, $rule->where);
        $this->reporter->line("[{$rule->name}] {$target->label}: $verb " . count($ids) . ' records (incl. live/history)');
        if (!$dryRun) {
            $this->deleteIds($target, $ids);
        }
    }

    /**
     * Delete records by ID from every table and variant of a class target.
     */
    public function deleteIds(Target $target, array $ids): void
    {
        foreach (array_chunk($ids, $this->chunkSize) as $chunk) {
            foreach ($target->variants as $suffix => $map) {
                $key = Db::q(Target::keyFor($suffix));
                foreach ($map as $actual) {
                    $this->db->exec('DELETE FROM ' . Db::q($actual) . " WHERE $key IN " . Db::inList($chunk));
                }
            }
        }
    }

    private function anonymise(Rule $rule, Target $target, bool $dryRun): void
    {
        /** @var array<string,Masker> $maskers */
        $maskers = [];
        foreach ($rule->fields as $column => $spec) {
            $masker = $this->factory->make($spec);
            if (!$masker->noop) {
                $maskers[$column] = $masker;
            }
        }
        if (!$maskers) {
            $this->reporter->line("[{$rule->name}] {$target->label}: nothing to do (all fields 'keep')");
            return;
        }
        $preserveEmpty = $rule->preserveEmpty ?? $this->preserveEmpty;

        // Which stage table in the hierarchy holds each column
        $located = [];
        foreach ($maskers as $column => $masker) {
            $foundIn = null;
            foreach ($target->tables as $table) {
                if ($actualColumn = $this->db->column($table, $column)) {
                    $located[$table][$actualColumn] = $masker;
                    $foundIn = $table;
                    break;
                }
            }
            if ($foundIn === null) {
                $this->reporter->notice("[{$rule->name}] column '$column' not found on {$target->label}, skipped");
            }
        }
        if (!$located) {
            return;
        }

        $ids = $target->isClass && ($rule->where !== null || !$target->isWholeTable())
            ? $this->resolver->collectIds($target, $rule->where)
            : null;
        $records = $ids !== null
            ? count($ids)
            : $this->db->count($target->base, $target->isClass ? null : $rule->where);

        $columns = [];
        foreach ($located as $cols) {
            foreach ($cols as $column => $masker) {
                $columns[] = "$column={$masker->spec}";
            }
        }
        $this->reporter->line(
            "[{$rule->name}] {$target->label}: " . ($dryRun ? 'would blur' : 'blurred')
            . " $records records -> " . implode(', ', $columns)
        );
        if ($dryRun || $records === 0) {
            return;
        }

        $rawWhere = $target->isClass ? null : $rule->where;
        foreach ($target->variants as $suffix => $map) {
            $key = $target->isClass ? Target::keyFor($suffix) : $target->rawKey;
            foreach ($located as $stageTable => $cols) {
                $actual = $map[$stageTable] ?? null;
                if (!$actual) {
                    continue;
                }
                $sets = [];
                $php = [];
                foreach ($cols as $column => $masker) {
                    $info = $this->db->columnInfo($actual)[strtolower($column)] ?? null;
                    if (!$info) {
                        continue;
                    }
                    if (!$this->factory->compatible($masker, $info)) {
                        $this->reporter->notice(
                            "[{$rule->name}] $actual.$column is {$info['type']}, '{$masker->spec}' needs text; skipped"
                        );
                        continue;
                    }
                    if ($masker->php) {
                        $php[$info['name']] = $masker;
                        continue;
                    }
                    $sets[] = Db::q($info['name']) . ' = ' . $this->factory->expression($masker, $info, $key, $preserveEmpty);
                }
                if ($sets) {
                    $this->update($actual, $sets, $key, $ids, $rawWhere);
                }
                if ($php) {
                    $this->applyPhp($actual, $php, $key, $ids, $rawWhere, $preserveEmpty);
                }
            }
        }
    }

    /**
     * @param string[] $sets
     */
    public function update(string $table, array $sets, ?string $key, ?array $ids, ?string $rawWhere = null): int
    {
        $sql = 'UPDATE ' . Db::q($table) . ' SET ' . implode(', ', $sets);
        if ($ids === null) {
            return $this->db->exec($sql . ($rawWhere !== null ? ' WHERE ' . $rawWhere : ''));
        }
        $affected = 0;
        foreach (array_chunk($ids, $this->chunkSize) as $chunk) {
            $affected += $this->db->exec($sql . ' WHERE ' . Db::q($key) . ' IN ' . Db::inList($chunk));
        }
        return $affected;
    }

    /**
     * @param array<string,Masker> $maskers
     */
    private function applyPhp(string $table, array $maskers, ?string $key, ?array $ids, ?string $rawWhere, bool $preserveEmpty): void
    {
        $pk = $this->db->column($table, 'ID');
        if (!$pk) {
            $this->reporter->warn("$table has no ID column; php: maskers can't be applied to it");
            return;
        }
        $columns = array_keys($maskers);
        $select = 'SELECT ' . Db::q($pk) . ' AS "__pk", ' . ($key ? Db::q($key) : 'NULL') . ' AS "__key", '
            . implode(', ', array_map([Db::class, 'q'], $columns)) . ' FROM ' . Db::q($table);
        $updateSql = 'UPDATE ' . Db::q($table) . ' SET '
            . implode(', ', array_map(fn ($c) => Db::q($c) . ' = ?', $columns)) . ' WHERE ' . Db::q($pk) . ' = ?';

        $process = function (array $rows) use ($maskers, $table, $updateSql, $preserveEmpty) {
            foreach ($rows as $row) {
                $values = [];
                $changed = false;
                foreach ($maskers as $column => $masker) {
                    $value = $row[$column];
                    if ($preserveEmpty && $masker->respectsEmpty && ($value === null || $value === '')) {
                        $values[] = $value;
                        continue;
                    }
                    $values[] = $masker->php->mask($value, [
                        'table' => $table,
                        'column' => $column,
                        'id' => $row['__key'],
                        'identity' => $this->factory->identity(),
                    ]);
                    $changed = true;
                }
                if ($changed) {
                    $values[] = $row['__pk'];
                    $this->db->exec($updateSql, $values);
                }
            }
        };

        if ($ids !== null) {
            foreach (array_chunk($ids, $this->chunkSize) as $chunk) {
                $process($this->db->rows($select . ' WHERE ' . Db::q($key) . ' IN ' . Db::inList($chunk)));
            }
            return;
        }
        $last = 0;
        do {
            $rows = $this->db->rows(
                $select . ' WHERE ' . Db::q($pk) . ' > ' . (int) $last
                . ($rawWhere !== null ? ' AND (' . $rawWhere . ')' : '')
                . ' ORDER BY ' . Db::q($pk) . ' LIMIT ' . $this->chunkSize
            );
            $process($rows);
            if ($rows) {
                $last = end($rows)['__pk'];
            }
        } while (count($rows) === $this->chunkSize);
    }
}
