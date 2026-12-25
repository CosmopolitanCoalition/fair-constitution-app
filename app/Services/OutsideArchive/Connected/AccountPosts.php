<?php

namespace App\Services\OutsideArchive\Connected;

use App\Services\Integrations\ProviderWords;
use App\Services\OutsideArchive\ArchivedPost;
use App\Services\OutsideArchive\Readers\PostValues;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;

/**
 * W-1114. Reads the own posts of one connected account, newest first, one page at a time. One small
 * class for each platform.
 *
 * A reader only reads. It asks for the posts the account itself wrote. A post another person wrote
 * (a boost, a repost) and a private message are never brought in this way.
 *
 * UNVERIFIED against the real services until a test account is used. The addresses and the fields
 * were written from the public descriptions of each service.
 */
abstract class AccountPosts
{
    use PostValues;

    /** The key of the platform, the same as in config/outside_posts.php. */
    abstract public function platform(): string;

    /**
     * What each page needs, asked one time for each run: for example the id of the account. Nothing of it is saved.
     *
     * @param  array<string, mixed>  $config  the plain settings of the account
     * @return array<string, string>
     */
    abstract public function start(PendingRequest $client, array $config): array;

    /**
     * One page. $next is the place after it, or null at the end of the list.
     *
     * @param  array<string, string>  $about  the answer of start()
     * @return array{posts: list<ArchivedPost>, next: ?string}
     */
    abstract public function page(PendingRequest $client, array $about, ?string $at, Carbon $since): array;

    /** How far a read looks back before the start of the read before it, for a post the service listed late. */
    public function overlapSeconds(): int
    {
        return 86400;
    }

    /** @return array<mixed> the answer of the service */
    protected function ask(PendingRequest $client, string $path, array $query = [], ?array $body = null): array
    {
        try {
            $r = $body !== null ? $client->withQueryParameters($query)->asJson()->post($path, $body) : $client->get($path, $query);
        } catch (ConnectionException) {
            throw new ReadRefused('refused', 'no_answer');
        }
        if (! $r->successful()) {
            throw self::refused($r, ProviderWords::keysOf($client));
        }

        return self::many($r->json());
    }

    /** @param  list<string>  $hide */
    private static function refused(Response $r, array $hide): ReadRefused
    {
        $said = ProviderWords::of($r, $hide);
        $status = $r->status();
        $meta = data_get($r->json(), 'error.code'); // Meta answers with 400 and a number of its own

        return match (true) {
            ProviderWords::limited($r) => new ReadRefused('limit', 'limit', null, $said),
            $status === 403 || ($status === 401 && str_contains(strtolower($r->body()), 'scope')) || $meta === 10 || (is_int($meta) && $meta >= 200 && $meta < 300) => new ReadRefused('permission', 'permission', null, $said),
            $status === 401 || $meta === 190 => new ReadRefused('refused', 'signed_out', null, $said),
            $status >= 500 => new ReadRefused('refused', 'no_answer', null, $said),
            default => new ReadRefused('refused', 'refused', null, $said),
        };
    }

    /** A value of an answer that must be there. */
    protected static function need(array $json, string $where): string
    {
        $v = self::text(data_get($json, $where));
        if ($v === '') {
            throw new ReadRefused('refused', 'wrong_account');
        }

        return $v;
    }

    /** One picture, video or sound file to fetch, as an entry of ArchivedPost::$media. Null when there is no address. */
    protected static function file(mixed $address, mixed $about = null): ?array
    {
        $link = self::link($address);

        return $link === null ? null : ['fetch' => $link] + (($d = self::text($about)) !== '' ? ['description' => $d] : []);
    }

    /** The next place in an answer of Meta. */
    protected static function metaNext(array $json): ?string
    {
        $after = self::text(data_get($json, 'paging.cursors.after'));

        return $after !== '' && data_get($json, 'paging.next') !== null ? $after : null;
    }
}
