<?php

namespace LocalDataBlurrerCI;

use Normann\LocalDataBlurrer\Masker\ValueMasker;

/** Fixture: a PHP masker. */
class OrgMasker implements ValueMasker
{
    public function mask($value, array $context)
    {
        return 'Org-' . $context['id'] . ' (was ' . strlen((string) $value) . ' chars)';
    }
}
