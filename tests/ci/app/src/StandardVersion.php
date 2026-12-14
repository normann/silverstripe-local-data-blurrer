<?php

namespace LocalDataBlurrerCI;

use SilverStripe\Assets\File;
use SilverStripe\ORM\DataObject;
use SilverStripe\Versioned\Versioned;

/** Fixture: a versioned standard with draft and unpublished versions. */
class StandardVersion extends DataObject
{
    private static $table_name = 'StandardVersion';

    private static $extensions = [
        Versioned::class,
    ];

    private static $db = [
        'Title' => 'Varchar(255)',
        'Content' => 'HTMLText',
        'Status' => 'Varchar(20)',
        'Settings' => 'Text',
        'URLSegment' => 'Varchar(255)',
    ];

    private static $has_one = [
        'Document' => File::class,
    ];

    private static $owns = [
        'Document',
    ];
}
