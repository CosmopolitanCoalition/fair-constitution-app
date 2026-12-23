<?php

namespace App\Services\Media\Details;

/**
 * Lane media-details (W-0727): one online catalogue that gives details and art for library items.
 *
 * Every call says how it went in "status":
 *   ok       the catalogue answered
 *   limited  the catalogue asked the node to wait; "retry_after" gives the seconds when it said
 *   no_key   the owner has no key for this catalogue, or the connection is off; nothing was sent
 *   refused  the catalogue refused the key
 *   failed   the catalogue did not answer, or answered with something the node cannot read
 *
 * A provider is called with the owner's own key from the connections area. It never puts the key
 * in an address.
 */
interface DetailsProvider
{
    /** The id of the connection in the connections area. */
    public function id(): string;

    /** The name a person reads. */
    public function name(): string;

    /**
     * The item kinds this catalogue knows: film, show, album.
     *
     * @return list<string>
     */
    public function kinds(): array;

    /**
     * The line the catalogue's terms ask a page to show, and the address it links to. Null when none.
     *
     * @return array{text: string, link: ?string}|null
     */
    public function attribution(): ?array;

    /** Has the owner saved a key for this catalogue? Opens no credential and sends nothing. */
    public function hasKey(string $userId): bool;

    /**
     * Search by a name and a year.
     *
     * @return array{status: string, retry_after: ?int, results: list<array{ref: string, title: string, year: ?int, summary: ?string}>}
     */
    public function search(string $userId, string $kind, string $title, ?int $year): array;

    /**
     * The details of one result.
     *
     * @return array{status: string, retry_after: ?int, details: ?array{title: string, year: ?int, plot: ?string, people: list<array{name: string, role: string}>, artist: ?string, poster_url: ?string, backdrop_url: ?string}}
     */
    public function details(string $userId, string $kind, string $ref): array;

    /**
     * The bytes of one picture the details named. "unreachable" here means: the picture server did
     * not answer in time or had a fault of its own, so the picture is worth asking for again.
     *
     * @return array{status: string, retry_after: ?int, bytes: ?string}
     */
    public function art(string $userId, string $url): array;
}
