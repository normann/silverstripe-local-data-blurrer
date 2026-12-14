<?php

// Seeds personal data, drafts, unpublished records and files that look like a production copy.
// Usage (from the site root): php seed.php <ids.json>
require __DIR__ . '/boot.php';

use LocalDataBlurrerCI\Donation;
use LocalDataBlurrerCI\StandardVersion;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Image;
use SilverStripe\ORM\DB;
use SilverStripe\Security\LoginAttempt;
use SilverStripe\Security\Member;
use SilverStripe\Versioned\Versioned;

Versioned::set_stage(Versioned::DRAFT);
$ids = [];

// Fluent: create the locales first and write everything in the default locale, like a real site
$fluent = class_exists('TractorCow\Fluent\Model\Locale');
if ($fluent) {
    $locale = 'TractorCow\Fluent\Model\Locale';
    $locale::create(['Locale' => 'en_NZ', 'Title' => 'English', 'URLSegment' => 'en', 'IsGlobalDefault' => 1])->write();
    $locale::create(['Locale' => 'mi_NZ', 'Title' => 'Maori', 'URLSegment' => 'mi'])->write();
    'TractorCow\Fluent\State\FluentState'::singleton()->setLocale('en_NZ');
}

foreach ([['Jane', 'Smith', 'jane.smith@agency.govt.nz'], ['Hemi', 'Walker', 'hemi@example.org'], ['Priya', 'Patel', 'priya@gmail.com']] as [$first, $last, $email]) {
    $member = Member::create(['FirstName' => $first, 'Surname' => $last, 'Email' => $email]);
    $member->write();
    $member->changePassword('Secret123!pass-' . $first);
    $ids['members'][] = $member->ID;
}
$attempt = LoginAttempt::create(['Status' => 'Failure', 'IP' => '203.0.113.9']);
$attempt->setEmail('jane.smith@agency.govt.nz');
$attempt->write();

$gd = imagecreatetruecolor(400, 300);
imagefill($gd, 0, 0, imagecolorallocate($gd, 200, 50, 50));
ob_start();
imagejpeg($gd);
$jpg = ob_get_clean();

$img = Image::create();
$img->setFromString($jpg, 'Uploads/hemi-walker-photo.jpg');
$img->Title = 'Hemi Walker photo';
$img->write();
$img->publishSingle();

$cv = File::create();
$cv->setFromString('%PDF-1.4 Jane Smith CV CONFIDENTIAL', 'Uploads/Jane-Smith-CV.pdf');
$cv->write();
$cv->publishSingle();

$draft = File::create();
$draft->setFromString('BUDGET SECRET', 'Drafts/Budget-2027.xlsx');
$draft->write();

$restricted = File::create();
$restricted->setFromString('MINISTER BRIEFING', 'Restricted/Minister-briefing.docx');
$restricted->CanViewType = 'LoggedInUsers';
$restricted->write();
$restricted->publishSingle();

$receipt = File::create();
$receipt->setFromString('RECEIPT PRIYA', 'Receipts/receipt-priya.pdf');
$receipt->write();
$receipt->publishSingle();

$odd = File::create();
$odd->setFromString('ODD FORMAT', 'Uploads/archive-old.arj');
$odd->write();
$odd->publishSingle();

$stdDoc = File::create();
$stdDoc->setFromString('STANDARD DOC', 'Standards/STD-A1.pdf');
$stdDoc->write();

$about = Page::create([
    'Title' => 'About us',
    'Content' => '<p>Published about [image src="/assets/Uploads/hemi-walker-photo.jpg" id="' . $img->ID
        . '" width="200" height="150"] <a href="[file_link,id=' . $cv->ID . ']">CV</a>'
        . ' <a href="/assets/Uploads/Jane-Smith-CV.pdf">direct link</a></p>',
]);
$about->write();
$about->publishRecursive();
$about->Content = '<p>SECRET DRAFT CHANGE</p>';
$about->Title = 'About us (draft rename)';
$about->write();

$news = Page::create(['Title' => 'News', 'Content' => '<p>OLD SECRET v1</p>']);
$news->write();
$news->publishRecursive();
$news->Content = '<p>Current news</p>';
$news->write();
$news->publishRecursive();

$embargoed = Page::create([
    'Title' => 'Embargoed budget announcement',
    'Content' => '<p>EMBARGOED: tax increase</p>',
    'MetaDescription' => 'embargo',
    'URLSegment' => 'budget-tax-increase',
]);
$embargoed->write();

$d1 = Donation::create([
    'DonorFirstName' => 'Priya', 'DonorSurname' => 'Patel', 'DonorEmail' => 'priya@gmail.com',
    'DonorPhone' => '021 555 1234', 'Amount' => 50, 'DonorMessage' => 'In memory of my mum',
    'BankAccountNumber' => '12-3456-7890123-00', 'DateOfBirth' => '1985-04-12', 'ReceiptID' => $receipt->ID,
]);
$d1->write();
$d2 = Donation::create([
    'DonorFirstName' => 'Hemi', 'DonorSurname' => 'Walker', 'DonorEmail' => 'hemi@example.org',
    'DonorPhone' => '', 'Amount' => 20, 'DonorMessage' => 'Keep up the good work, Hemi',
]);
$d2->write();

$s1 = StandardVersion::create([
    'Title' => 'NZ IFRS 1', 'Content' => '<p>Published standard</p>', 'Status' => 'Approved',
    'Settings' => '{"a":1}', 'URLSegment' => 'nz-ifrs-1', 'DocumentID' => $stdDoc->ID,
]);
$s1->write();
$s1->publishRecursive();
$s1->Content = '<p>DRAFT AMENDMENT SECRET</p>';
$s1->write();
$s2 = StandardVersion::create([
    'Title' => 'NZ IFRS 99 exposure draft', 'Content' => '<p>UNRELEASED STANDARD</p>', 'Status' => 'Draft',
    'Settings' => 'a:1:{i:0;s:3:"abc";}', 'URLSegment' => 'nz-ifrs-99-secret',
]);
$s2->write();

DB::query('CREATE TABLE IF NOT EXISTS "CRM_Contacts" ("ID" INT AUTO_INCREMENT PRIMARY KEY, "FullName" VARCHAR(100),'
    . ' "EmailAddress" VARCHAR(100), "MobilePhone" VARCHAR(30), "Organisation" VARCHAR(100), "Notes" TEXT)');
DB::query("INSERT INTO \"CRM_Contacts\" (\"FullName\", \"EmailAddress\", \"MobilePhone\", \"Organisation\", \"Notes\") VALUES"
    . " ('Jane Smith', 'jane.smith@agency.govt.nz', '027 111 2222', 'Treasury', 'Called about complaint'),"
    . " ('Bob Jones', 'bob@jones.nz', NULL, 'Acme', '')");

$ids += [
    'about' => $about->ID, 'about_url' => $about->URLSegment, 'news' => $news->ID, 'news_url' => $news->URLSegment,
    'embargoed' => $embargoed->ID, 'image' => $img->ID, 'cv' => $cv->ID,
    'donations' => [$d1->ID, $d2->ID], 'standards' => [$s1->ID, $s2->ID],
];

// Fluent: a draft change to a published translation, and a translation that was never published
if ($fluent) {
    $state = 'TractorCow\Fluent\State\FluentState';
    $fluent = $state::singleton()->withState(function ($s) {
        $s->setLocale('en_NZ');
        $a = Page::create(['Title' => 'Fluent A', 'Content' => '<p>A EN published</p>']);
        $a->write();
        $a->publishRecursive();
        $b = Page::create(['Title' => 'Fluent B', 'Content' => '<p>B EN published</p>']);
        $b->write();
        $b->publishRecursive();
        return [$a->ID, $b->ID];
    });
    $state::singleton()->withState(function ($s) use ($fluent) {
        $s->setLocale('mi_NZ');
        $a = Page::get()->byID($fluent[0]);
        $a->Title = 'Fluent A (mi)';
        $a->Content = '<p>A MI published</p>';
        $a->write();
        $a->publishRecursive();
        $a->Content = '<p>A MI SECRET DRAFT</p>';
        $a->write();
        $b = Page::get()->byID($fluent[1]);
        $b->Title = 'Fluent B (mi) draft';
        $b->Content = '<p>B MI UNPUBLISHED TRANSLATION</p>';
        $b->write();
    });
    $ids['fluent'] = $fluent;
}

file_put_contents($argv[1], json_encode($ids, JSON_PRETTY_PRINT));
echo 'Seeded: ' . json_encode($ids) . "\n";
