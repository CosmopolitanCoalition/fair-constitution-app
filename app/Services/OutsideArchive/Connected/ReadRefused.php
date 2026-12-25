<?php

namespace App\Services\OutsideArchive\Connected;

/**
 * W-1114. A service did not give the posts of an account. $status is the kind of answer (limit,
 * permission, setting or refused), $reason the code of its sentence, $value a value the sentence
 * needs, and $said the words of the service with every key taken out.
 */
final class ReadRefused extends \RuntimeException
{
    public function __construct(public readonly string $status, public readonly string $reason, public readonly ?string $value = null, public readonly ?string $said = null)
    {
        parent::__construct($reason);
    }
}
