<?php

namespace Normann\LocalDataBlurrer\Support;

use InvalidArgumentException;

/**
 * One entry from the `rules` config of Normann\LocalDataBlurrer\Blurrer.
 */
class Rule
{
    public const ACTION_ANONYMISE = 'anonymise';
    public const ACTION_DELETE = 'delete';
    public const ACTION_KEEP = 'keep';

    public string $name;

    public string $action;

    public ?string $class = null;

    /** @var string[] raw table names, may contain * wildcards */
    public array $tables = [];

    public ?string $where = null;

    /** @var array<string,string> column => masker spec */
    public array $fields = [];

    public ?bool $preserveEmpty = null;

    /** Key column used for {id} on raw tables. */
    public ?string $key = null;

    public string $description = '';

    public static function fromConfig(string $name, array $config): Rule
    {
        $rule = new Rule();
        $rule->name = $name;

        $action = strtolower((string) ($config['action'] ?? self::ACTION_ANONYMISE));
        if ($action === 'anonymize') {
            $action = self::ACTION_ANONYMISE;
        }
        if (!in_array($action, [self::ACTION_ANONYMISE, self::ACTION_DELETE, self::ACTION_KEEP], true)) {
            throw new InvalidArgumentException("Rule '$name': unknown action '$action'");
        }
        $rule->action = $action;

        $rule->class = isset($config['class']) ? ltrim((string) $config['class'], '\\') : null;
        if (isset($config['table'])) {
            $rule->tables = array_values(array_filter((array) $config['table']));
        }
        if (($rule->class === null) === (count($rule->tables) === 0)) {
            throw new InvalidArgumentException("Rule '$name': set exactly one of 'class' or 'table'");
        }

        $where = trim((string) ($config['where'] ?? ''));
        $rule->where = $where === '' ? null : $where;

        foreach ((array) ($config['fields'] ?? []) as $column => $spec) {
            if ($spec === null || $spec === false) {
                // YAML `~` / `false` means "don't touch" so projects can switch off a default field
                $spec = 'keep';
            }
            $rule->fields[(string) $column] = (string) $spec;
        }
        if ($action === self::ACTION_ANONYMISE && !$rule->fields) {
            throw new InvalidArgumentException("Rule '$name': action 'anonymise' needs 'fields'");
        }

        $rule->preserveEmpty = array_key_exists('preserve_empty', $config) ? (bool) $config['preserve_empty'] : null;
        $rule->key = isset($config['key']) ? (string) $config['key'] : null;
        $rule->description = (string) ($config['description'] ?? '');

        return $rule;
    }

    public static function isEnabled(array $config): bool
    {
        return !array_key_exists('enabled', $config) || (bool) $config['enabled'];
    }
}
