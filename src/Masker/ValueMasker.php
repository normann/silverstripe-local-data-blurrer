<?php

namespace Normann\LocalDataBlurrer\Masker;

/**
 * Implement this for project-specific masking that can't be expressed in SQL,
 * e.g. rewriting a JSON blob synced from a CRM while keeping its structure.
 *
 * Use it in config as:  fields: { Payload: 'php:App\Blurrer\CrmPayloadMasker' }
 *
 * The class is created through the Injector, and is called once per row.
 */
interface ValueMasker
{
    /**
     * @param mixed $value current column value
     * @param array{table:string,column:string,id:int|string|null,identity:array<string,string>} $context
     *        `id` is the record ID (RecordID on *_Versions tables); `identity` is the configured identity templates
     * @return mixed new value
     */
    public function mask($value, array $context);
}
