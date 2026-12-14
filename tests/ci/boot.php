<?php

// Boots the Silverstripe site in the current directory (5 or 6) for the CI scripts.
require getcwd() . '/vendor/autoload.php';

use SilverStripe\Core\CoreKernel;
use SilverStripe\ORM\DB;

$kernel = new CoreKernel(BASE_PATH);
$kernel->boot(false);
if (!DB::is_active()) {
    fwrite(STDERR, "Database not connected\n");
    exit(1);
}
