<?php

namespace App\Services\Household;

use RuntimeException;

/** Thrown inside the household registration transaction to undo it. Households::register catches it. */
final class RegistrationUndone extends RuntimeException {}
