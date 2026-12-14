<?php

// Prints a fingerprint of the seeded data and the assets folder, to prove a run changed nothing.
require __DIR__ . '/boot.php';

use SilverStripe\ORM\DB;

$data = '';
foreach (['Member', 'LoginAttempt', 'SiteTree', 'SiteTree_Live', 'SiteTree_Versions', 'File', 'File_Live', 'Donation',
    'StandardVersion', 'StandardVersion_Live', 'StandardVersion_Versions', 'CRM_Contacts'] as $table) {
    foreach (DB::query("SELECT * FROM \"$table\" ORDER BY \"ID\"") as $row) {
        $data .= $table . json_encode($row) . "\n";
    }
}
$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ASSETS_PATH, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    $files[] = substr($file->getPathname(), strlen(ASSETS_PATH)) . ':' . md5_file($file->getPathname());
}
sort($files);
echo md5($data . implode("\n", $files)) . "\n";
