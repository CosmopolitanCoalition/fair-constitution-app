<?php

namespace App\Services\Payments\Providers;

/** A call that MoneyCalls stopped before it left the box. It holds no address and no key. */
final class MoneyRuleBroken extends \RuntimeException {}
