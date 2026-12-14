<?php

namespace Normann\LocalDataBlurrer\Step;

use Normann\LocalDataBlurrer\Masker\MaskerFactory;
use Normann\LocalDataBlurrer\Support\Db;
use Normann\LocalDataBlurrer\Support\Reporter;

/**
 * Safety net: blurs any column, in any table (DataObject tables, their _Live/_Versions
 * copies, and raw tables synced from a CRM / DMS / shop), whose NAME looks personal —
 * e.g. *Email, *Phone, FirstName, *Surname, *Address, DateOfBirth, IP, *Token.
 *
 * Columns already handled by an explicit rule, or listed in `auto_mask.ignore`, are skipped.
 * Only text-typed columns are written (date_of_birth also accepts date columns).
 */
class AutoMasker
{
    public function __construct(
        private Db $db,
        private MaskerFactory $factory,
        private RuleRunner $rules,
        private Reporter $reporter,
        private array $config,
        private bool $preserveEmpty,
        private array $skipTables = []
    ) {
    }

    public function run(bool $dryRun): void
    {
        $patterns = (array) ($this->config['patterns'] ?? []);
        $ignore = array_values(array_filter((array) ($this->config['ignore'] ?? [])));

        $byGroup = [];
        $skipped = [];
        foreach ($this->db->tables() as $table) {
            if (in_array(strtolower($table), array_map('strtolower', $this->skipTables), true)
                || $this->rules->isTableCovered($table)
                || $this->ignored($table, $ignore)
            ) {
                continue;
            }
            $key = $this->db->keyColumn($table);
            $sets = [];
            $masked = [];
            foreach ($this->db->columnInfo($table) as $info) {
                $column = $info['name'];
                if ($this->rules->isColumnCovered($table, $column) || $this->ignored("$table.$column", $ignore)) {
                    continue;
                }
                foreach ($patterns as $regex => $spec) {
                    if (!$spec || !preg_match($regex, $column)) {
                        continue;
                    }
                    $masker = $this->factory->make((string) $spec);
                    if ($masker->noop) {
                        break;
                    }
                    if (!$this->factory->compatible($masker, $info)) {
                        $skipped[] = "$table.$column ({$info['type']})";
                        break;
                    }
                    $sets[] = Db::q($column) . ' = ' . $this->factory->expression($masker, $info, $key, $this->preserveEmpty);
                    $masked[] = "$column={$spec}";
                    break;
                }
            }
            if (!$sets) {
                continue;
            }
            $rows = $this->db->count($table);
            if ($rows === 0) {
                continue;
            }
            if (!$dryRun) {
                $this->db->exec('UPDATE ' . Db::q($table) . ' SET ' . implode(', ', $sets));
            }
            $group = preg_replace('/_(Live|Versions)$/i', '', $table);
            $byGroup[$group]['columns'] = array_unique(array_merge($byGroup[$group]['columns'] ?? [], $masked));
            $byGroup[$group]['rows'] = ($byGroup[$group]['rows'] ?? 0) + $rows;
            $byGroup[$group]['tables'][] = $table;
        }

        if (!$byGroup) {
            $this->reporter->line('No other personal-looking columns found');
        }
        ksort($byGroup);
        foreach ($byGroup as $group => $info) {
            $variants = count($info['tables']) > 1 ? ' (+ live/history)' : '';
            $this->reporter->line(
                ($dryRun ? 'would blur ' : 'blurred ') . "$group$variants, {$info['rows']} rows -> "
                . implode(', ', $info['columns'])
            );
        }
        foreach ($skipped as $column) {
            $this->reporter->notice("left alone, not a text column: $column (add an explicit rule if it holds personal data)");
        }
    }

    private function ignored(string $subject, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (fnmatch((string) $pattern, $subject, FNM_CASEFOLD)) {
                return true;
            }
        }
        return false;
    }
}
