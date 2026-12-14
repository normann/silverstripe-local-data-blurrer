<?php

namespace Normann\LocalDataBlurrer\Masker;

use Normann\LocalDataBlurrer\Support\Db;
use InvalidArgumentException;
use SilverStripe\Core\Injector\Injector;

/**
 * Builds SQL expressions for masker specs.
 *
 * Built-in maskers (all identity-based ones are templates from the `identity` config, where
 * {id} is replaced by the record ID so values stay unique and stable across draft/live/history):
 *
 *   first_name, last_name, full_name, email, phone, street_address, postcode,
 *   date_of_birth, ip, company, url, text      identity templates
 *   template:<text with {id}>                  custom template, e.g. 'template:Donor {id}'
 *   fixed:<value>                              literal value
 *   hash / hash:<length>                       salted one-way SHA-256 (keeps equal values equal within one run)
 *   nullify                                    NULL ('' or 0 when the column is NOT NULL)
 *   blank                                      ''
 *   zero                                       0
 *   keep                                       leave untouched (use to switch off a default or mark as reviewed)
 *   sql:<expression>                           raw SQL; {id} = record key column, {col} = this column
 *   php:<Class>                                a ValueMasker implementation, called per row
 */
class MaskerFactory
{
    public const IDENTITY_TYPES = [
        'first_name', 'last_name', 'full_name', 'email', 'phone', 'street_address',
        'postcode', 'date_of_birth', 'ip', 'company', 'url', 'text',
    ];

    /** @var array<string,Masker> */
    private array $cache = [];

    /**
     * @param array<string,string> $identity identity templates
     */
    public function __construct(
        private Db $db,
        private array $identity,
        private string $salt
    ) {
    }

    public function identity(): array
    {
        return $this->identity;
    }

    public function make(string $spec): Masker
    {
        if (isset($this->cache[$spec])) {
            return $this->cache[$spec];
        }

        [$type, $arg] = array_pad(explode(':', $spec, 2), 2, null);
        $type = strtolower(trim($type));

        $masker = new Masker();
        $masker->spec = $spec;
        $masker->type = $type;

        if (in_array($type, self::IDENTITY_TYPES, true)) {
            if (!isset($this->identity[$type])) {
                throw new InvalidArgumentException("No identity template configured for '$type'");
            }
            $masker->sql = $this->templateSql((string) $this->identity[$type]);
            $masker->kind = $type === 'date_of_birth' ? Masker::KIND_DATE : Masker::KIND_TEXT;
        } else {
            switch ($type) {
                case 'template':
                    $masker->sql = $this->templateSql((string) $arg);
                    $masker->kind = Masker::KIND_TEXT;
                    break;
                case 'fixed':
                    $masker->sql = $this->db->quote((string) $arg);
                    break;
                case 'hash':
                    $length = max(8, min(64, (int) ($arg ?: 64)));
                    $masker->sql = 'LEFT(SHA2(CONCAT(' . $this->db->quote($this->salt) . ', {col}), 256), ' . $length . ')';
                    $masker->kind = Masker::KIND_TEXT;
                    break;
                case 'nullify':
                    $masker->nullify = true;
                    $masker->respectsEmpty = false;
                    break;
                case 'blank':
                    $masker->sql = "''";
                    $masker->respectsEmpty = false;
                    break;
                case 'zero':
                    $masker->sql = '0';
                    $masker->respectsEmpty = false;
                    break;
                case 'keep':
                    $masker->noop = true;
                    break;
                case 'sql':
                    if (!$arg) {
                        throw new InvalidArgumentException("Masker '$spec' needs an expression");
                    }
                    $masker->sql = $arg;
                    break;
                case 'php':
                    $class = ltrim((string) $arg, '\\');
                    if (!$class || !class_exists($class) || !is_a($class, ValueMasker::class, true)) {
                        throw new InvalidArgumentException("Masker '$spec': class must implement " . ValueMasker::class);
                    }
                    $masker->php = Injector::inst()->get($class);
                    break;
                default:
                    throw new InvalidArgumentException("Unknown masker '$spec'");
            }
        }

        return $this->cache[$spec] = $masker;
    }

    /**
     * Whether the masker can safely write to this column type.
     */
    public function compatible(Masker $masker, array $columnInfo): bool
    {
        $type = $columnInfo['type'];
        return match ($masker->kind) {
            Masker::KIND_TEXT => in_array($type, Db::TEXT_TYPES, true),
            Masker::KIND_DATE => in_array($type, Db::TEXT_TYPES, true) || in_array($type, Db::DATE_TYPES, true),
            default => true,
        };
    }

    /**
     * SQL expression for "SET col = <expression>". Not for php maskers.
     *
     * @param array{name:string,type:string,length:?int,nullable:bool} $columnInfo
     */
    public function expression(Masker $masker, array $columnInfo, ?string $keyColumn, bool $preserveEmpty): string
    {
        $col = Db::q($columnInfo['name']);
        $isText = in_array($columnInfo['type'], Db::TEXT_TYPES, true);

        if ($masker->nullify) {
            if ($columnInfo['nullable']) {
                return 'NULL';
            }
            if ($isText) {
                return "''";
            }
            return in_array($columnInfo['type'], Db::DATE_TYPES, true) ? "'1970-01-01'" : '0';
        }

        $key = $keyColumn ? 'CAST(' . Db::q($keyColumn) . ' AS CHAR)' : "'0'";
        $expr = str_replace(['{id}', '{col}'], [$key, $col], (string) $masker->sql);

        if ($isText && $columnInfo['length']) {
            $expr = 'LEFT(' . $expr . ', ' . (int) $columnInfo['length'] . ')';
        }
        if ($preserveEmpty && $masker->respectsEmpty) {
            $expr = "CASE WHEN $col IS NULL OR CAST($col AS CHAR) = '' THEN $col ELSE $expr END";
        }
        return $expr;
    }

    /**
     * Render an identity template for one value (used by php-side code such as file renaming).
     */
    public function render(string $type, $id): string
    {
        return str_replace('{id}', (string) $id, (string) ($this->identity[$type] ?? ''));
    }

    /**
     * 'normann+{id}@example.co.nz' => CONCAT('normann+', {id}, '@example.co.nz')
     */
    private function templateSql(string $template): string
    {
        $parts = explode('{id}', $template);
        $sql = [];
        foreach ($parts as $i => $part) {
            if ($i > 0) {
                $sql[] = '{id}';
            }
            if ($part !== '') {
                $sql[] = $this->db->quote($part);
            }
        }
        if (!$sql) {
            return "''";
        }
        return count($sql) === 1 ? $sql[0] : 'CONCAT(' . implode(', ', $sql) . ')';
    }
}
