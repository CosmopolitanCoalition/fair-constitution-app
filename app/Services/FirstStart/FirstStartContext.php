<?php

namespace App\Services\FirstStart;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * Lane S1: who a first-start step acts for.
 *
 *   mode 'box'     no person exists on the box yet; answers are kept on the box run and as box defaults
 *   mode 'owner'   the owner of the box, signed in; answers are the owner's own and, where a box default
 *                  exists (how the app looks), the box default too
 *   mode 'person'  another signed-in person on a box that has an owner; answers are the person's own
 */
final class FirstStartContext
{
    public function __construct(
        public readonly string $mode,
        public readonly ?User $user,
        public readonly ?Request $request = null,
    ) {}

    public function userId(): ?string
    {
        return $this->user !== null ? (string) $this->user->id : null;
    }

    /** True when a person's own settings can be written. */
    public function hasPerson(): bool
    {
        return $this->user !== null;
    }

    /** True when the box defaults are written too (before a person exists, and for the owner). */
    public function setsBox(): bool
    {
        return $this->mode === FirstStart::MODE_BOX || $this->mode === FirstStart::MODE_OWNER;
    }
}
