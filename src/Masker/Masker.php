<?php

namespace Normann\LocalDataBlurrer\Masker;

/**
 * A parsed masker spec such as 'email', 'fixed:Hello', 'template:Donor {id}' or 'php:App\MyMasker'.
 */
class Masker
{
    /** Works on any column type */
    public const KIND_ANY = 'any';
    /** Only on char/varchar/text columns */
    public const KIND_TEXT = 'text';
    /** On date/datetime or text columns */
    public const KIND_DATE = 'date';

    public string $spec;

    public string $type;

    public string $kind = self::KIND_ANY;

    /** SQL template using {id} (record key) and {col} (the column itself) */
    public ?string $sql = null;

    public ?ValueMasker $php = null;

    public bool $noop = false;

    public bool $nullify = false;

    /** Whether empty / NULL values are left alone (when the rule's preserve_empty is on) */
    public bool $respectsEmpty = true;
}
