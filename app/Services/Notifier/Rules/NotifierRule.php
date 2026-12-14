<?php

namespace App\Services\Notifier\Rules;

use App\Services\Notifier\NotifierCase;

/** Lane notifier (W-0736): one modifier of a signal. Notifier::RULES runs them in a fixed order. */
interface NotifierRule
{
    public function apply(NotifierCase $case): void;
}
