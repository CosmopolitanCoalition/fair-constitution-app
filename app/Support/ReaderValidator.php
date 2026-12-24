<?php

namespace App\Support;

use Illuminate\Validation\Validator;

/**
 * Wave R: a validation sentence names its field in the language of the reader.
 *
 * The framework reads the names of the fields as one list from lang/<language>/validation.php. The
 * translation run writes lang/<language>.json only. So this validator first reads the line
 * "validation.attributes.<field>" of the reader's language from that file, then the English list
 * (lang/en/validation.php, "attributes"), then the answer of the framework.
 */
class ReaderValidator extends Validator
{
    protected function getAttributeFromTranslations($name)
    {
        $key = 'validation.attributes.'.$name;
        $line = $this->translator->get($key);

        return is_string($line) && $line !== $key && $line !== '' ? $line : parent::getAttributeFromTranslations($name);
    }
}
