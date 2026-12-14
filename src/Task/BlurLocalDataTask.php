<?php

namespace Normann\LocalDataBlurrer\Task;

use Normann\LocalDataBlurrer\Blurrer;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Dev\BuildTask;

/**
 * Blur personal information, unpublished changes and files in a local database copy.
 *
 *   vendor/bin/sake dev/tasks/blur-local-data                (dry run)
 *   vendor/bin/sake dev/tasks/blur-local-data confirm=1
 *   vendor/bin/sake dev/tasks/blur-local-data confirm=1 only=members,assets skip=auto_mask
 */
class BlurLocalDataTask extends BuildTask
{
    private static $segment = 'blur-local-data';

    protected $title = 'Blur local data: personal info, unpublished changes and files';

    protected $description = 'LOCAL COPIES ONLY: blurs personal information, reverts unpublished changes, prunes'
        . ' version history and replaces every file with a placeholder, keeping all record IDs.'
        . ' Dry run unless confirm=1. Refuses to run on live.';

    /**
     * @param HTTPRequest $request
     */
    public function run($request)
    {
        if (!Director::is_cli()) {
            echo 'This task only runs from the command line.';
            return;
        }
        $options = [
            'confirm' => (bool) $request->getVar('confirm'),
            'only' => self::splitList($request->getVar('only')),
            'skip' => self::splitList($request->getVar('skip')),
        ];
        $status = Blurrer::create()->run($options, function (string $line) {
            echo $line . PHP_EOL;
        });
        if ($status !== 0) {
            // sake ignores a task's return value, so make failures visible to scripts and CI
            exit($status);
        }
    }

    private static function splitList($value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $value))));
    }
}
