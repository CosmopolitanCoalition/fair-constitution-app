<?php

namespace App\Services\Flows;

/** Lane GF1: a request the flow engine refuses, with the HTTP status the API answers. */
class FlowRefusal extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
