<?php

namespace App\Services\Atlas;

/**
 * W-1116: who reads the map. A stranger is anybody on the internet. A person is signed in on this
 * node. A box is a node this node is linked to; the caller proves the link before it makes one.
 */
final class MapViewer
{
    private function __construct(
        public readonly string $kind,
        public readonly ?string $id = null,
    ) {}

    public static function stranger(): self
    {
        return new self('stranger');
    }

    public static function person(string $userId): self
    {
        return new self('person', $userId);
    }

    public static function box(string $serverId): self
    {
        return new self('box', $serverId);
    }
}
