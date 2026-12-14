<?php

namespace Normann\LocalDataBlurrer\Step;

use Normann\LocalDataBlurrer\Support\Db;
use Normann\LocalDataBlurrer\Support\Reporter;
use Normann\LocalDataBlurrer\Support\Resolver;
use Normann\LocalDataBlurrer\Support\Target;
use SilverStripe\Core\ClassInfo;
use SilverStripe\ORM\DataObject;
use SilverStripe\Versioned\Versioned;

/**
 * Removes unpublished work from every Versioned DataObject (SiteTree, File, elements,
 * DMS documents, standards, ...), without removing any record:
 *
 *  pending_changes: revert        draft rows of published records are replaced by their live row
 *  unpublished:     blur          never-published records keep their row, but their text is replaced
 *                   delete        ...or are deleted (may leave dangling references)
 *  history:         current_only  _Versions rows other than the current draft/live version are deleted
 *
 * Fluent-style localised tables (<Table>_Localised, <Table>_Localised_Live) are handled the same way.
 */
class VersionedCleaner
{
    public function __construct(
        private Db $db,
        private Resolver $resolver,
        private RuleRunner $rules,
        private Reporter $reporter,
        private array $config,
        private int $chunkSize
    ) {
    }

    public function run(bool $dryRun): void
    {
        $exclude = array_map(fn ($c) => ltrim((string) $c, '\\'), (array) ($this->config['exclude'] ?? []));
        $found = false;
        foreach ($this->baseVersionedClasses() as $class) {
            if (in_array($class, $exclude, true)) {
                $this->reporter->notice("$class excluded by config");
                continue;
            }
            $target = $this->resolver->resolveClass($class);
            if (!$target) {
                continue;
            }
            $found = true;
            $this->clean($class, $target, $this->settingsFor($class), $dryRun);
        }
        if (!$found) {
            $this->reporter->line('No versioned classes found');
        }
    }

    private function clean(string $class, Target $target, array $settings, bool $dryRun): void
    {
        $parts = [];
        $staged = isset($target->variants[Target::LIVE]);
        $stageBase = Db::q($target->base);
        $unpublished = [];

        if ($staged) {
            $liveBase = Db::q($target->variants[Target::LIVE][$target->base]);
            $unpublished = array_map('intval', $this->db->values(
                "SELECT s.\"ID\" FROM $stageBase AS s WHERE NOT EXISTS"
                . " (SELECT 1 FROM $liveBase AS l WHERE l.\"ID\" = s.\"ID\")"
            ));
            $modified = (int) $this->db->scalar(
                "SELECT COUNT(*) FROM $stageBase AS s INNER JOIN $liveBase AS l ON l.\"ID\" = s.\"ID\""
                . ' WHERE l."Version" <> s."Version"'
            );

            if ($settings['pending_changes'] === 'revert') {
                $localisedChanges = $this->localisedPendingCount($target);
                if ($modified || $localisedChanges) {
                    $parts[] = "$modified draft changes reverted to live"
                        . ($localisedChanges ? " (+ $localisedChanges localised)" : '');
                }
                if (!$dryRun) {
                    $this->revert($target);
                }
            }

            if ($unpublished && $settings['unpublished'] === 'delete') {
                $parts[] = count($unpublished) . ' unpublished records deleted';
                if (!$dryRun) {
                    $this->rules->deleteIds($target, $unpublished);
                    $this->deleteLocalisedRecords($target, $unpublished);
                }
            }
        }

        if ($settings['history'] === 'current_only' && isset($target->variants[Target::VERSIONS])) {
            $removed = $this->pruneHistory($target, $dryRun);
            if ($removed) {
                $parts[] = "$removed old versions removed";
            }
        }

        if ($staged && $settings['unpublished'] === 'blur') {
            $blurredLocales = $this->blurUnpublishedLocalisations($target, $dryRun);
            if ($unpublished || $blurredLocales) {
                $parts[] = count($unpublished) . ' unpublished records blurred'
                    . ($blurredLocales ? " (+ $blurredLocales localisations)" : '');
                if (!$dryRun && $unpublished) {
                    $this->blur($target, $unpublished);
                }
            }
        }

        if ($parts) {
            $this->reporter->line(($dryRun ? '(dry run) ' : '') . "$class: " . implode(', ', $parts));
        }
    }

    /**
     * Replace stage rows of published records with their live rows, table by table.
     */
    private function revert(Target $target): void
    {
        foreach ($target->tables as $table) {
            $live = $target->variants[Target::LIVE][$table] ?? null;
            if ($live) {
                $this->copyLiveToStage($table, $live, ['ID']);
            }
        }
        foreach ($this->localisedTables($target) as [$stage, $live, $keys]) {
            if ($live) {
                $this->copyLiveToStage($stage, $live, $keys);
            }
        }
    }

    private function copyLiveToStage(string $stage, string $live, array $keys): void
    {
        $match = implode(' AND ', array_map(fn ($k) => 'l.' . Db::q($k) . ' = s.' . Db::q($k), $keys));
        $columns = array_values(array_intersect($this->db->columns($stage), $this->db->columns($live)));
        if ($keys !== ['ID']) {
            // Localised tables have their own auto-increment ID; let stage allocate new ones
            $columns = array_values(array_filter($columns, fn ($c) => strcasecmp($c, 'ID') !== 0));
        }
        $list = implode(', ', array_map([Db::class, 'q'], $columns));
        $this->db->exec('DELETE s FROM ' . Db::q($stage) . ' AS s WHERE EXISTS (SELECT 1 FROM ' . Db::q($live) . " AS l WHERE $match)");
        $this->db->exec('INSERT INTO ' . Db::q($stage) . " ($list) SELECT $list FROM " . Db::q($live));
    }

    /**
     * Delete history rows that are neither the current draft nor the current live version.
     */
    private function pruneHistory(Target $target, bool $dryRun): int
    {
        $baseVersions = Db::q($target->variants[Target::VERSIONS][$target->base]);
        $refs = [[$target->base, 'ID']];
        if (isset($target->variants[Target::LIVE])) {
            $refs[] = [$target->variants[Target::LIVE][$target->base], 'ID'];
        }
        $keep = implode(' AND ', array_map(
            fn ($ref) => 'NOT EXISTS (SELECT 1 FROM ' . Db::q($ref[0]) . ' AS r WHERE r.' . Db::q($ref[1])
                . ' = v."RecordID" AND r."Version" = v."Version")',
            $refs
        ));

        $count = (int) $this->db->scalar("SELECT COUNT(*) FROM $baseVersions AS v WHERE $keep");
        if ($dryRun) {
            return $count;
        }

        if ($count) {
            $this->db->exec("DELETE v FROM $baseVersions AS v WHERE $keep");
            foreach ($target->variants[Target::VERSIONS] as $stageTable => $actual) {
                if ($stageTable === $target->base) {
                    continue;
                }
                $this->db->exec(
                    'DELETE v FROM ' . Db::q($actual) . " AS v WHERE NOT EXISTS (SELECT 1 FROM $baseVersions AS b"
                    . ' WHERE b."RecordID" = v."RecordID" AND b."Version" = v."Version")'
                );
            }
        }

        // Fluent: localised history rows carry the record's version number at the time of the
        // localised write. Per record + locale keep only the latest row that is not newer than the
        // record's current version (= the published version after reverting); drop everything else.
        foreach ($this->localisedTables($target) as [, , $keys, $versions]) {
            if (!$versions || $keys === ['ID'] || !$this->db->column($versions, 'Version')) {
                continue;
            }
            $this->db->exec('DROP TEMPORARY TABLE IF EXISTS "__ds_keep"');
            $this->db->exec(
                'CREATE TEMPORARY TABLE "__ds_keep" AS SELECT x."RecordID", x."Locale", MAX(x."Version") AS "Version"'
                . ' FROM ' . Db::q($versions) . ' AS x INNER JOIN ' . Db::q($target->base)
                . ' AS b ON b."ID" = x."RecordID" AND x."Version" <= b."Version" GROUP BY x."RecordID", x."Locale"'
            );
            $count += $this->db->exec(
                'DELETE v FROM ' . Db::q($versions) . ' AS v WHERE NOT EXISTS (SELECT 1 FROM "__ds_keep" AS k'
                . ' WHERE k."RecordID" = v."RecordID" AND k."Locale" = v."Locale" AND k."Version" = v."Version")'
            );
            $this->db->exec('DROP TEMPORARY TABLE IF EXISTS "__ds_keep"');
        }
        return $count;
    }

    /**
     * Replace the text of never-published records (draft rows and their remaining history rows).
     */
    private function blur(Target $target, array $ids): void
    {
        foreach ([Target::STAGE, Target::VERSIONS] as $suffix) {
            foreach ($target->variants[$suffix] ?? [] as $actual) {
                $key = Target::keyFor($suffix);
                $sets = $this->blurSets($actual, $key);
                if ($sets) {
                    $this->rules->update($actual, $sets, $key, $ids);
                }
            }
        }
        // Localisations (draft and history) of records that were never published
        foreach ($this->localisedTables($target) as [$stage, , , $versions]) {
            foreach ([$stage, $versions] as $table) {
                if ($table && $this->db->column($table, 'RecordID') && ($sets = $this->blurSets($table, 'RecordID'))) {
                    $this->rules->update($table, $sets, 'RecordID', $ids);
                }
            }
        }
    }

    /**
     * Blur localised draft rows that have no live counterpart, on records that ARE published.
     */
    private function blurUnpublishedLocalisations(Target $target, bool $dryRun): int
    {
        $total = 0;
        foreach ($this->localisedTables($target) as [$stage, $live, $keys]) {
            if (!$stage || !$live || $keys === ['ID']) {
                continue;
            }
            $match = implode(' AND ', array_map(fn ($k) => 'l.' . Db::q($k) . ' = s.' . Db::q($k), $keys));
            $liveBase = Db::q($target->variants[Target::LIVE][$target->base]);
            $ids = array_map('intval', $this->db->values(
                'SELECT s."ID" FROM ' . Db::q($stage) . ' AS s WHERE NOT EXISTS (SELECT 1 FROM ' . Db::q($live)
                . " AS l WHERE $match) AND EXISTS (SELECT 1 FROM $liveBase AS p WHERE p.\"ID\" = s.\"RecordID\")"
            ));
            $total += count($ids);
            if (!$dryRun && $ids && ($sets = $this->blurSets($stage, 'RecordID'))) {
                $this->rules->update($stage, $sets, 'ID', $ids);
            }
        }
        return $total;
    }

    /**
     * SET clauses that blur the content-like text columns of a table.
     *
     * Structural text (class names, codes, statuses, locales, hashes, file paths, JSON or
     * serialized PHP) is left alone so the CMS keeps working.
     *
     * @return string[]
     */
    private function blurSets(string $table, string $key): array
    {
        $text = (string) ($this->config['blur_text'] ?? 'Unpublished content');
        $skip = (string) ($this->config['blur_skip_pattern'] ?? '');
        $sets = [];
        foreach ($this->db->columnInfo($table) as $info) {
            $column = $info['name'];
            if (!in_array($info['type'], Db::TEXT_TYPES, true)) {
                continue;
            }
            $col = Db::q($column);
            if (strcasecmp($column, 'URLSegment') === 0) {
                // Keep it unique and readable, but drop words that might reveal the content
                $value = "CONCAT('unpublished-', " . Db::q($key) . ')';
            } elseif ($skip && preg_match($skip, $column)) {
                continue;
            } else {
                $value = $this->db->quote($text);
            }
            if ($info['length']) {
                $value = "LEFT($value, " . (int) $info['length'] . ')';
            }
            $sets[] = "$col = CASE WHEN $col IS NULL OR $col = ''"
                . " OR $col REGEXP '^[[:space:]]*([{[]|[aOsibd]:[0-9]|N;)' THEN $col ELSE $value END";
        }
        return $sets;
    }

    private function deleteLocalisedRecords(Target $target, array $ids): void
    {
        foreach ($this->localisedTables($target) as [$stage, , , $versions]) {
            foreach ([$stage, $versions] as $table) {
                if ($table && $this->db->column($table, 'RecordID')) {
                    foreach (array_chunk($ids, $this->chunkSize) as $chunk) {
                        $this->db->exec('DELETE FROM ' . Db::q($table) . ' WHERE "RecordID" IN ' . Db::inList($chunk));
                    }
                }
            }
        }
    }

    private function localisedPendingCount(Target $target): int
    {
        $count = 0;
        foreach ($this->localisedTables($target) as [$stage, $live, $keys]) {
            if (!$stage || !$live || !$this->db->column($stage, 'Version') || !$this->db->column($live, 'Version')) {
                continue;
            }
            $match = implode(' AND ', array_map(fn ($k) => 'l.' . Db::q($k) . ' = s.' . Db::q($k), $keys));
            $count += (int) $this->db->scalar(
                'SELECT COUNT(*) FROM ' . Db::q($stage) . ' AS s INNER JOIN ' . Db::q($live)
                . " AS l ON $match WHERE l.\"Version\" <> s.\"Version\""
            );
        }
        return $count;
    }

    /**
     * @return array<int,array{0:?string,1:?string,2:string[],3:?string}> [stage, live, match keys, versions]
     */
    private function localisedTables(Target $target): array
    {
        $result = [];
        foreach ((array) ($this->config['localised_suffixes'] ?? []) as $suffix) {
            foreach ($target->tables as $table) {
                $stage = $this->db->table($table . $suffix);
                if (!$stage) {
                    continue;
                }
                $keys = $this->db->column($stage, 'RecordID') && $this->db->column($stage, 'Locale')
                    ? ['RecordID', 'Locale']
                    : ['ID'];
                $result[] = [
                    $stage,
                    $this->db->table($table . $suffix . '_Live'),
                    $keys,
                    $this->db->table($table . $suffix . '_Versions'),
                ];
            }
        }
        return $result;
    }

    private function settingsFor(string $class): array
    {
        $defaults = [
            'pending_changes' => $this->config['pending_changes'] ?? 'revert',
            'unpublished' => $this->config['unpublished'] ?? 'blur',
            'history' => $this->config['history'] ?? 'current_only',
        ];
        foreach ((array) ($this->config['overrides'] ?? []) as $overrideClass => $override) {
            if (ltrim((string) $overrideClass, '\\') === $class) {
                return array_merge($defaults, array_filter((array) $override, fn ($v) => $v !== null));
            }
        }
        return $defaults;
    }

    /**
     * @return string[]
     */
    private function baseVersionedClasses(): array
    {
        $schema = DataObject::getSchema();
        $classes = [];
        foreach (ClassInfo::subclassesFor(DataObject::class, false) as $class) {
            if ($schema->baseDataClass($class) === $class
                && $schema->classHasTable($class)
                && DataObject::has_extension($class, Versioned::class)
            ) {
                $classes[] = $class;
            }
        }
        sort($classes);
        return $classes;
    }
}
