<?php

namespace Normann\LocalDataBlurrer\Tests\Model;

use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;
use SilverStripe\Versioned\Versioned;

/**
 * A versioned record with published, draft and never-published states.
 */
class Standard extends DataObject implements TestOnly
{
    private static $table_name = 'LocalDataBlurrerTest_Standard';

    private static $extensions = [
        Versioned::class,
    ];

    private static $db = [
        'Title' => 'Varchar(255)',
        'Content' => 'HTMLText',
        'Status' => 'Varchar(20)',
        'URLSegment' => 'Varchar(255)',
    ];
}
