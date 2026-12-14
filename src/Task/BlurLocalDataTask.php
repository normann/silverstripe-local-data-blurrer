<?php

namespace Normann\LocalDataBlurrer\Task;

use Normann\LocalDataBlurrer\Blurrer;
use SilverStripe\Control\Director;
use SilverStripe\Dev\BuildTask;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * Blur personal information, unpublished changes and files in a local database copy.
 *
 *   vendor/bin/sake tasks:blur-local-data                    (dry run)
 *   vendor/bin/sake tasks:blur-local-data --confirm
 *   vendor/bin/sake tasks:blur-local-data --confirm --only=members,assets --skip=auto_mask
 */
class BlurLocalDataTask extends BuildTask
{
    protected static string $commandName = 'blur-local-data';

    protected string $title = 'Blur local data: personal info, unpublished changes and files';

    protected static string $description = 'LOCAL COPIES ONLY: blurs personal information, reverts unpublished'
        . ' changes, prunes version history and replaces every file with a placeholder, keeping all record IDs.'
        . ' Dry run unless --confirm. Refuses to run on live.';

    private static bool $can_run_in_browser = false;

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        if (!Director::is_cli()) {
            $output->writeln('This task only runs from the command line.');
            return 1;
        }
        $options = [
            'confirm' => (bool) $input->getOption('confirm'),
            'only' => self::splitList($input->getOption('only')),
            'skip' => self::splitList($input->getOption('skip')),
        ];
        return Blurrer::create()->run($options, function (string $line) use ($output) {
            $output->writeln(OutputFormatter::escape($line));
        });
    }

    public function getOptions(): array
    {
        return [
            new InputOption(
                'confirm',
                null,
                InputOption::VALUE_NONE,
                'Actually change the data. Without it the task only reports what it would do.'
            ),
            new InputOption(
                'only',
                null,
                InputOption::VALUE_REQUIRED,
                'Comma-separated rule names and/or steps (rules, versioned, auto_mask, assets) to run'
            ),
            new InputOption(
                'skip',
                null,
                InputOption::VALUE_REQUIRED,
                'Comma-separated rule names and/or steps to skip'
            ),
        ];
    }

    private static function splitList($value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $value))));
    }
}
