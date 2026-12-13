<?php

namespace App\Services\Feed;

/**
 * What the feed asks about a person's groups. The ring names are the ones on the "who sees what"
 * design: me, household, organization, community, public. The feed adds one ring of its own, circle.
 *
 * LocalScopes is the answer on this box. A test or a later sharing layer binds another answer to
 * this interface in the container. An answer that cannot read a group returns an empty list, so
 * the feed refuses.
 */
interface ScopeReader
{
    /**
     * Households the person is an active member of. With $writable, guests are left out.
     *
     * @return array<string, string> id => name
     */
    public function households(string $userId, bool $writable = false): array;

    /**
     * Organizations the person manages or is an active member of.
     *
     * @return array<string, string> id => name
     */
    public function organizations(string $userId): array;

    /**
     * Communities the person lives in.
     *
     * @return array<string, string> id => name
     */
    public function communities(string $userId): array;

    /** May this person take down a reported post of this household or organization? */
    public function stewards(string $userId, string $scope, string $ref): bool;
}
