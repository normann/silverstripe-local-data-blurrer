<?php

namespace LocalDataBlurrerCI;

use SilverStripe\Assets\File;
use SilverStripe\ORM\DataObject;

/** Fixture: donations with donor details (not versioned). */
class Donation extends DataObject
{
    private static $table_name = 'Donation';

    private static $db = [
        'DonorFirstName' => 'Varchar',
        'DonorSurname' => 'Varchar',
        'DonorEmail' => 'Varchar(100)',
        'DonorPhone' => 'Varchar(30)',
        'Amount' => 'Decimal',
        'DonorMessage' => 'Text',
        'BankAccountNumber' => 'Varchar(30)',
        'DateOfBirth' => 'Date',
    ];

    private static $has_one = [
        'Receipt' => File::class,
    ];
}
