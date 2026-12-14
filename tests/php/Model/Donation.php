<?php

namespace Normann\LocalDataBlurrer\Tests\Model;

use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;

/**
 * A record with personal details whose column names the automatic pass recognises.
 */
class Donation extends DataObject implements TestOnly
{
    private static $table_name = 'LocalDataBlurrerTest_Donation';

    private static $db = [
        'DonorName' => 'Varchar',
        'DonorEmail' => 'Varchar(100)',
        'DonorPhone' => 'Varchar(30)',
        'DonorMessage' => 'Text',
        'Amount' => 'Decimal',
    ];
}
