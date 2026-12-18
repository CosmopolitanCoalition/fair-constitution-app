<?php

namespace App\Services\Flows;

use App\Models\User;

/**
 * Lane GF1: who holds a run. A signed-in person ('person:<user id>'), or the box before any
 * account ('box', only for a flow whose holders name the box). The holder is always derived from
 * the request on the server, never sent by the page, so a person reaches only their own runs.
 */
final class FlowHolder
{
    public const BOX = 'box';

    private function __construct(public readonly string $key, public readonly ?User $user) {}

    public static function person(User $user): self
    {
        return new self('person:'.$user->getKey(), $user);
    }

    public static function box(): self
    {
        return new self(self::BOX, null);
    }

    public function userId(): ?string
    {
        return $this->user !== null ? (string) $this->user->getKey() : null;
    }

    public function isPerson(): bool
    {
        return $this->user !== null;
    }
}
