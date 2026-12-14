<?php

namespace Normann\LocalDataBlurrer;

use Normann\LocalDataBlurrer\Masker\MaskerFactory;
use Normann\LocalDataBlurrer\Step\AssetReplacer;
use Normann\LocalDataBlurrer\Step\AutoMasker;
use Normann\LocalDataBlurrer\Step\RuleRunner;
use Normann\LocalDataBlurrer\Step\VersionedCleaner;
use Normann\LocalDataBlurrer\Support\Db;
use Normann\LocalDataBlurrer\Support\Reporter;
use Normann\LocalDataBlurrer\Support\Resolver;
use Normann\LocalDataBlurrer\Support\Rule;
use SilverStripe\Control\Director;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Security\Member;
use SilverStripe\Security\PasswordEncryptor;
use SilverStripe\Security\Security;
use Throwable;

/**
 * Blurs personal information, unpublished content and files in a LOCAL copy of a site's data.
 * Every option is configured in YAML (see _config/local-data-blurrer.yml and docs/).
 */
class Blurrer
{
    use Configurable;
    use Injectable;

    public const LOG_TABLE = 'LocalDataBlurrerLog';

    /** Steps that can be named in --only / --skip, besides rule names. */
    public const STEPS = ['rules', 'versioned', 'auto_mask', 'assets'];

    /** Environment types the task may run in. 'live' is always refused. */
    private static array $allowed_environment_types = ['dev'];

    /** .env variable that must be true before anything is changed. Empty string disables the check. */
    private static string $require_env_var = 'LOCAL_DATA_BLURRER_ALLOWED';

    /** Regexes matched against the database name; a match refuses to run. */
    private static array $refuse_database_patterns = [];

    /** When true, NULL / empty values stay empty instead of getting a fake value. */
    private static bool $preserve_empty = true;

    private static int $chunk_size = 1000;

    /** Templates for blurred values. {id} = record ID. */
    private static array $identity = [];

    /** Explicit rules: name => [class|table, action, fields, where, ...] */
    private static array $rules = [];

    private static array $auto_mask = [];

    private static array $versioned = [];

    private static array $assets = [];

    /**
     * @param array{confirm?:bool,only?:string[],skip?:string[]} $options
     * @param callable(string):void $writer
     * @return int exit code
     */
    public function run(array $options, callable $writer): int
    {
        $reporter = new Reporter($writer);
        $dryRun = empty($options['confirm']);
        $only = array_filter(array_map('trim', (array) ($options['only'] ?? [])));
        $skip = array_filter(array_map('trim', (array) ($options['skip'] ?? [])));

        $db = new Db();
        if ($error = $this->guard($db, $dryRun)) {
            $reporter->error($error);
            return 1;
        }

        $reporter->raw(sprintf(
            '%s on database "%s" (%s environment)',
            $dryRun ? 'DRY RUN - nothing will be changed' : 'BLURRING',
            $db->databaseName(),
            Director::get_environment_type()
        ));

        try {
            $config = static::config();
            $identity = $this->identity();
            $chunk = max(100, (int) $config->get('chunk_size'));
            $preserveEmpty = (bool) $config->get('preserve_empty');

            $resolver = new Resolver($db, $reporter);
            $factory = new MaskerFactory($db, $identity, bin2hex(random_bytes(16)));
            $runner = new RuleRunner($db, $resolver, $factory, $reporter, $chunk, $preserveEmpty);
            $runs = fn (string $step) => (!$only || in_array($step, $only, true)) && !in_array($step, $skip, true);

            // Resolve explicit rules first: they also tell the automatic pass what to leave alone
            $reporter->heading('Rules');
            $rules = [];
            foreach ((array) $config->get('rules') as $name => $ruleConfig) {
                if (!is_array($ruleConfig) || !Rule::isEnabled($ruleConfig)) {
                    continue;
                }
                $rule = Rule::fromConfig((string) $name, $ruleConfig);
                $targets = $resolver->resolve($rule);
                $runner->register($rule, $targets);
                $ruleSelected = !$only || in_array($name, $only, true) || in_array('rules', $only, true);
                if ($targets && $ruleSelected && !in_array($name, $skip, true) && !in_array('rules', $skip, true)) {
                    $rules[] = [$rule, $targets];
                }
            }

            $deletes = array_values(array_filter($rules, fn ($r) => $r[0]->action === Rule::ACTION_DELETE));
            $others = array_values(array_filter($rules, fn ($r) => $r[0]->action !== Rule::ACTION_DELETE));

            // 1. Explicit delete rules (throwaway security/job tables)
            if ($deletes) {
                $reporter->heading('Deleted tables (security, sessions, jobs...)');
            }
            foreach ($deletes as [$rule, $targets]) {
                $runner->run($rule, $targets, $dryRun);
            }

            // 2. Unpublished changes and version history
            if ($runs('versioned')) {
                $reporter->heading('Unpublished changes and history (Versioned)');
                (new VersionedCleaner($db, $resolver, $runner, $reporter, (array) $config->get('versioned'), $chunk))
                    ->run($dryRun);
            }

            // 3. Anything that looks personal, in every table and row
            $autoConfig = (array) $config->get('auto_mask');
            if ($runs('auto_mask') && ($autoConfig['enabled'] ?? true)) {
                $reporter->heading('Automatic blurring of personal-looking columns (all tables)');
                (new AutoMasker($db, $factory, $runner, $reporter, $autoConfig, $preserveEmpty, [self::LOG_TABLE]))
                    ->run($dryRun);
            }

            // 4. Explicit anonymise / keep rules, which override the automatic pass
            $reporter->heading('Explicit rules');
            foreach ($others as [$rule, $targets]) {
                $runner->run($rule, $targets, $dryRun);
            }
            if (!$rules) {
                $reporter->line('No rules selected');
            }
            if (($runs('rules') || in_array('members', $only, true)) && !$dryRun) {
                $this->setMemberPassword($db, $identity, $reporter);
            }

            // 5. Files
            if ($runs('assets')) {
                $reporter->heading('Files');
                (new AssetReplacer($db, $resolver, $reporter, $this->assetsConfig()))->run($dryRun);
            }
        } catch (Throwable $e) {
            $reporter->error($e->getMessage());
            $reporter->raw($dryRun
                ? 'Nothing was changed.'
                : 'The database is now PARTLY blurred. Fix the problem, re-import and run again; do not share this copy.');
            return 1;
        }

        if ($dryRun) {
            $reporter->heading('Dry run complete');
            $reporter->line('Nothing was changed. To apply, set ' . (static::config()->get('require_env_var') ?: 'nothing')
                . '=true in .env and run again with confirm=1.');
            return 0;
        }

        $this->writeLog($db, $only, $skip, $reporter);
        $reporter->heading('Done');
        $reporter->line('Now flush caches so image sizes and templates refresh:'
            . ' vendor/bin/sake dev/build flush=1');
        foreach ($reporter->warnings() as $warning) {
            $reporter->line('Check: ' . $warning);
        }
        return 0;
    }

    /**
     * Identity templates: YAML `identity`, overridden by each developer's own .env:
     *
     *   LOCAL_DATA_BLURRER_FIRST_NAME="Normann"            -> Normann{id}
     *   LOCAL_DATA_BLURRER_LAST_NAME="Lou"                 -> Lou{id}
     *   LOCAL_DATA_BLURRER_EMAIL="normann@example.co.nz"     -> normann+{id}@example.co.nz
     *   LOCAL_DATA_BLURRER_PASSWORD="..."                  -> every member gets this password
     *
     * Templates may refer to each other with {first_name} / {last_name}.
     */
    public function identity(): array
    {
        $identity = (array) static::config()->get('identity');
        if ($first = trim((string) Environment::getEnv('LOCAL_DATA_BLURRER_FIRST_NAME'))) {
            $identity['first_name'] = str_contains($first, '{id}') ? $first : $first . '{id}';
        }
        if ($last = trim((string) Environment::getEnv('LOCAL_DATA_BLURRER_LAST_NAME'))) {
            $identity['last_name'] = str_contains($last, '{id}') ? $last : $last . '{id}';
        }
        if ($email = trim((string) Environment::getEnv('LOCAL_DATA_BLURRER_EMAIL'))) {
            if (!str_contains($email, '{id}') && str_contains($email, '@')) {
                [$local, $domain] = explode('@', $email, 2);
                $email = $local . '+{id}@' . $domain;
            }
            $identity['email'] = $email;
        }
        if (($password = Environment::getEnv('LOCAL_DATA_BLURRER_PASSWORD')) !== false && $password !== null) {
            $identity['password'] = (string) $password;
        }
        foreach ($identity as $key => $template) {
            $identity[$key] = str_replace(
                ['{first_name}', '{last_name}'],
                [$identity['first_name'] ?? '', $identity['last_name'] ?? ''],
                (string) $template
            );
        }
        return $identity;
    }

    /**
     * YAML `assets`, with the placeholder file name overridable by LOCAL_DATA_BLURRER_FILE_NAME in .env.
     */
    public function assetsConfig(): array
    {
        $assets = (array) static::config()->get('assets');
        if ($name = trim((string) Environment::getEnv('LOCAL_DATA_BLURRER_FILE_NAME'))) {
            $assets['placeholder_name'] = $name;
        }
        return $assets;
    }

    /**
     * Refuse to run anywhere that might be production.
     */
    private function guard(Db $db, bool $dryRun): ?string
    {
        if (!Director::is_cli()) {
            return 'This task only runs from the command line.';
        }
        $type = Director::get_environment_type();
        if ($type === 'live') {
            return 'Refusing to run: SS_ENVIRONMENT_TYPE is "live".';
        }
        $allowed = (array) static::config()->get('allowed_environment_types');
        if (!in_array($type, $allowed, true)) {
            return "Refusing to run in a \"$type\" environment (allowed: " . implode(', ', $allowed) . ').';
        }
        foreach ((array) static::config()->get('refuse_database_patterns') as $pattern) {
            if ($pattern && preg_match($pattern, $db->databaseName())) {
                return "Refusing to run: database name matches $pattern.";
            }
        }
        $var = (string) static::config()->get('require_env_var');
        if (!$dryRun && $var !== '' && !filter_var(Environment::getEnv($var), FILTER_VALIDATE_BOOLEAN)) {
            return "Refusing to change data: set $var=true in this site's .env (local copies only).";
        }
        return null;
    }

    /**
     * Optionally give every member the same known password, so testers can log in as any role.
     */
    private function setMemberPassword(Db $db, array $identity, Reporter $reporter): void
    {
        $password = (string) ($identity['password'] ?? '');
        if ($password === '' || !$db->table('Member')) {
            return;
        }
        $algorithm = Security::config()->get('password_encryption_algorithm') ?: 'blowfish';
        $encryptor = PasswordEncryptor::create_for_algorithm($algorithm);
        $salt = $encryptor->salt($password);
        $hash = $encryptor->encrypt($password, $salt, Member::singleton());
        $count = $db->exec(
            'UPDATE "Member" SET "Password" = ?, "Salt" = ?, "PasswordEncryption" = ?',
            [$hash, $salt, $algorithm]
        );
        $reporter->line("All $count members can now log in with the configured identity.password");
    }

    private function writeLog(Db $db, array $only, array $skip, Reporter $reporter): void
    {
        $db->exec(
            'CREATE TABLE IF NOT EXISTS ' . Db::q(self::LOG_TABLE)
            . ' ("ID" INT NOT NULL AUTO_INCREMENT PRIMARY KEY, "RanAt" DATETIME NOT NULL, "Scope" VARCHAR(255), "Warnings" INT NOT NULL DEFAULT 0)'
        );
        $db->exec(
            'INSERT INTO ' . Db::q(self::LOG_TABLE) . ' ("RanAt", "Scope", "Warnings") VALUES (NOW(), ?, ?)',
            [
                $only || $skip ? 'only=' . implode(',', $only) . ' skip=' . implode(',', $skip) : 'full',
                count($reporter->warnings()),
            ]
        );
    }
}
