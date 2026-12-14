<?php

// Checks a blurred site. Usage (from the site root): php assert.php <ids.json>
// Expects the CI identity from .env: LOCAL_DATA_BLURRER_FIRST_NAME / _LAST_NAME / _EMAIL / _FILE_NAME / _PASSWORD.
require __DIR__ . '/boot.php';

use SilverStripe\Assets\File;
use SilverStripe\Assets\Folder;
use SilverStripe\Assets\Image;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DB;
use SilverStripe\Security\Member;
use SilverStripe\Security\MemberAuthenticator\MemberAuthenticator;
use SilverStripe\Versioned\Versioned;

$ids = json_decode(file_get_contents($argv[1]), true);
$first = Environment::getEnv('LOCAL_DATA_BLURRER_FIRST_NAME');
$last = Environment::getEnv('LOCAL_DATA_BLURRER_LAST_NAME');
[$local, $domain] = explode('@', Environment::getEnv('LOCAL_DATA_BLURRER_EMAIL'));
$fileName = Environment::getEnv('LOCAL_DATA_BLURRER_FILE_NAME');
$password = Environment::getEnv('LOCAL_DATA_BLURRER_PASSWORD');

$failures = 0;
function check(bool $ok, string $message): void
{
    global $failures;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $message . "\n";
    $failures += $ok ? 0 : 1;
}
function row(string $sql): ?array
{
    return DB::query($sql)->record() ?: null;
}
function value(string $sql)
{
    return DB::query($sql)->value();
}

echo "Original values are gone from every table\n";
$secrets = ['Jane', 'Smith', 'Hemi', 'Walker', 'Priya', 'Patel', 'gmail', 'agency.govt.nz', '021 555', '027 111',
    '12-3456', '1985-04-12', 'In memory', 'Treasury', 'complaint', 'SECRET', 'EMBARGOED', 'UNRELEASED', 'Budget-2027',
    'Minister', 'receipt-priya', 'STD-A1', 'budget-tax-increase', 'nz-ifrs-99-secret', '203.0.113.9'];
$found = [];
foreach (DB::table_list() as $table) {
    if (stripos($table, 'LocalDataBlurrerLog') === 0) {
        continue;
    }
    foreach (DB::query("SELECT * FROM \"$table\"") as $record) {
        $json = json_encode($record, JSON_UNESCAPED_SLASHES);
        foreach ($secrets as $secret) {
            if (str_contains($json, $secret)) {
                $found[] = "$table: '$secret' in " . substr($json, 0, 200);
            }
        }
    }
}
check(!$found, 'no seeded personal or unpublished values left' . ($found ? ":\n        " . implode("\n        ", array_slice($found, 0, 20)) : ''));

echo "Members\n";
$bad = [];
$maxSeeded = max($ids['members']);
foreach (DB::query("SELECT \"ID\", \"FirstName\", \"Surname\", \"Email\" FROM \"Member\" WHERE \"ID\" <= $maxSeeded") as $m) {
    $id = $m['ID'];
    // empty names stay empty (preserve_empty); the default admin has no surname
    $okFirst = in_array($m['FirstName'], [null, '', "$first$id"], true);
    $okLast = in_array($m['Surname'], [null, '', "$last$id"], true);
    if (!$okFirst || !$okLast || $m['Email'] !== "$local+$id@$domain") {
        $bad[] = json_encode($m);
    }
}
check(!$bad, "every member is $first{ID} $last{ID} <$local+{ID}@$domain>" . ($bad ? ': ' . implode(', ', $bad) : ''));
$jane = Member::get()->byID($ids['members'][0]);
$result = Injector::inst()->get(MemberAuthenticator::class)->checkPassword($jane, $password);
check($result->isValid(), 'members log in with LOCAL_DATA_BLURRER_PASSWORD');
check((int) value('SELECT COUNT(*) FROM "LoginAttempt"') === 0, 'login attempts deleted');
// (dev/build re-creates the default admin after the run, with a new password history row)
$seeded = implode(',', $ids['members']);
check((int) value("SELECT COUNT(*) FROM \"MemberPassword\" WHERE \"MemberID\" IN ($seeded)") === 0, 'password history deleted');

echo "Unpublished changes (Versioned)\n";
foreach (['SiteTree', 'StandardVersion', 'File'] as $table) {
    $diff = (int) value("SELECT COUNT(*) FROM \"$table\" s JOIN \"{$table}_Live\" l ON l.\"ID\" = s.\"ID\" WHERE s.\"Version\" <> l.\"Version\"");
    check($diff === 0, "$table: no draft differs from live");
    $maxVersions = (int) value("SELECT MAX(n) FROM (SELECT COUNT(*) AS n FROM \"{$table}_Versions\" GROUP BY \"RecordID\") x");
    check($maxVersions <= 2, "$table: history cut to current versions (max $maxVersions per record)");
}
$about = row("SELECT * FROM \"SiteTree\" WHERE \"ID\" = {$ids['about']}");
check($about['Title'] === 'About us' && str_contains($about['Content'], 'Published about'), 'pending page draft reverted to live');
$embargoed = row("SELECT * FROM \"SiteTree\" WHERE \"ID\" = {$ids['embargoed']}");
check($embargoed !== null, 'unpublished page row kept');
check($embargoed && str_contains($embargoed['Content'], 'Unpublished content') && $embargoed['Title'] === 'Unpublished content',
    'unpublished page text blurred');
check($embargoed && $embargoed['URLSegment'] === "unpublished-{$ids['embargoed']}", 'unpublished page URLSegment blurred');
[$s1, $s2] = $ids['standards'];
check(value("SELECT \"Content\" FROM \"StandardVersion\" WHERE \"ID\" = $s1") === '<p>Published standard</p>', 'pending standard draft reverted');
$std = row("SELECT * FROM \"StandardVersion\" WHERE \"ID\" = $s2");
check($std['Status'] === 'Draft' && $std['Settings'] === 'a:1:{i:0;s:3:"abc";}', 'unpublished standard keeps codes and serialised data');
check(str_contains($std['Content'], 'Unpublished content'), 'unpublished standard text blurred');

echo "Auto-mask and explicit rules\n";
[$d1, $d2] = $ids['donations'];
$don1 = row("SELECT * FROM \"Donation\" WHERE \"ID\" = $d1");
$don2 = row("SELECT * FROM \"Donation\" WHERE \"ID\" = $d2");
check($don1['DonorEmail'] === "$local+$d1@$domain" && $don1['DonorFirstName'] === "$first$d1", 'donor names and emails blurred');
check($don1['DonorMessage'] === "Gift $d1", 'rule with where + template applied');
check($don2['DonorMessage'] === 'Blurred', 'rows outside the where are still auto-masked');
check(in_array($don2['DonorPhone'], ['', null], true), 'empty values stay empty');
check((float) $don1['Amount'] === 50.0, 'non-personal values kept');
check($don1['DateOfBirth'] === '1970-01-01', 'date of birth blurred');
$crm = row('SELECT * FROM "CRM_Contacts" WHERE "ID" = 1');
check($crm['FullName'] === "{$first}1 {$last}1" && $crm['EmailAddress'] === "$local+1@$domain", 'raw CRM table auto-masked');
check(str_starts_with((string) $crm['Organisation'], 'Org-1 (was '), 'PHP masker on raw table applied');
check(value('SELECT "MobilePhone" FROM "CRM_Contacts" WHERE "ID" = 2') === null, 'NULL values stay NULL');

echo "Files\n";
$bad = [];
foreach (DB::query('SELECT "ID", "ClassName", "Name", "Title", "FileFilename" FROM "File"') as $f) {
    if (is_a($f['ClassName'], Folder::class, true)) {
        continue;
    }
    $ext = pathinfo($f['FileFilename'], PATHINFO_EXTENSION);
    $dir = dirname($f['FileFilename']);
    $expected = ($dir === '.' ? '' : "$dir/") . "$fileName.$ext";
    if ($f['FileFilename'] !== $expected || $f['Name'] !== "$fileName.$ext") {
        $bad[] = json_encode($f);
    }
}
check(!$bad, "every File record is <folder>/$fileName.<ext>" . ($bad ? ': ' . implode(', ', $bad) : ''));
foreach ([Versioned::DRAFT, Versioned::LIVE] as $stage) {
    Versioned::withVersionedMode(function () use ($stage) {
        Versioned::set_stage($stage);
        $missing = [];
        foreach (File::get()->exclude('ClassName', Folder::class) as $file) {
            if (!$file->exists() || $file->getString() === null) {
                $missing[] = "#{$file->ID} {$file->getFilename()}";
            }
        }
        check(!$missing, "$stage: every file opens" . ($missing ? ': ' . implode(', ', $missing) : ''));
    });
}
$image = Image::get()->byID($ids['image']);
$thumb = $image ? $image->ScaleWidth(50) : null;
check($thumb && $thumb->exists() && (int) $thumb->getWidth() > 0, 'image thumbnails still generate');
$keep = ['web.config', '.htaccess'];
$unexpected = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ASSETS_PATH, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    $path = substr($file->getPathname(), strlen(ASSETS_PATH) + 1);
    $base = basename($path);
    if (in_array($base, $keep, true) || str_starts_with($base, '.') || preg_match('#^(error-\d+\.html|_tinymce/|_combinedfiles/|_graphql/)#', $path)) {
        continue;
    }
    if (!str_starts_with($base, $fileName . '.') && !str_starts_with($base, $fileName . '__')) {
        $unexpected[] = $path;
    }
}
check(!$unexpected, "only $fileName.* files left in assets" . ($unexpected ? ': ' . implode(', ', $unexpected) : ''));
Versioned::set_stage(Versioned::LIVE);
$html = (string) Page::get()->byID($ids['about'])->dbObject('Content')->forTemplate();
check(str_contains($html, "/$fileName") && !str_contains($html, 'hemi-walker') && !str_contains($html, 'Jane-Smith'),
    'content links and shortcodes point at the placeholders');

if (!empty($ids['fluent'])) {
    echo "Fluent\n";
    [$fa, $fb] = $ids['fluent'];
    $draft = value("SELECT \"Content\" FROM \"SiteTree_Localised\" WHERE \"RecordID\" = $fa AND \"Locale\" = 'mi_NZ'");
    $live = value("SELECT \"Content\" FROM \"SiteTree_Localised_Live\" WHERE \"RecordID\" = $fa AND \"Locale\" = 'mi_NZ'");
    check($draft === '<p>A MI published</p>' && $live === $draft, 'pending translation draft reverted');
    $unpublished = value("SELECT \"Content\" FROM \"SiteTree_Localised\" WHERE \"RecordID\" = $fb AND \"Locale\" = 'mi_NZ'");
    check(str_contains((string) $unpublished, 'Unpublished content'), 'unpublished translation blurred');
    check(value("SELECT \"Content\" FROM \"SiteTree_Localised_Live\" WHERE \"RecordID\" = $fb AND \"Locale\" = 'en_NZ'") === '<p>B EN published</p>',
        'published translations untouched');
    $max = (int) value('SELECT MAX(n) FROM (SELECT COUNT(*) AS n FROM "SiteTree_Localised_Versions" GROUP BY "RecordID", "Locale") x');
    check($max <= 2, "localised history cut to current versions (max $max)");
}

echo "Log\n";
check((int) value('SELECT COUNT(*) FROM "LocalDataBlurrerLog"') >= 1, 'run recorded in LocalDataBlurrerLog');

echo $failures ? "\n$failures check(s) FAILED\n" : "\nAll checks passed\n";
exit($failures ? 1 : 0);
