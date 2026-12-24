<?php

namespace App\Services\Publishing;

use App\Services\Integrations\OAuthAccounts;

/**
 * Lane linkedin-page. Where a post goes, in one plain sentence, before anyone approves it.
 *
 * The outside posts page and the assistant say the same sentence. It is made from the saved settings of the
 * account, the name of the chosen thing (the Page), the name the service gave at the sign-in, and the
 * fields of the post. No service is called, and no key is read.
 *
 * $account is an account of PostAccounts: service, name, config, person (who signed in).
 */
final class PostDestinations
{
    public const NO_LINKEDIN_PAGE = 'This account posts as a LinkedIn Page, and no Page is chosen yet. Open the guide of the account and choose the Page.';

    public const NO_FACEBOOK_PAGE = 'No Facebook Page is chosen for this account yet. Open the guide of the account and choose the Page.';

    /** The settings that decide where a post goes. A change of one after the approval needs a new approval. */
    private const DECIDES = ['post_as', 'page_id', 'ig_user_id', 'channel_id', 'base_url', '_account_id'];

    /** The setting that must be there before a post can go out, or null when nothing is missing. */
    public static function problem(array $account): ?string
    {
        $c = $account['config'];

        return match (true) {
            $account['service'] === 'linkedin' && OAuthAccounts::mode('linkedin', $c) === 'page' && self::digits($c, 'page_id') === '' => __(self::NO_LINKEDIN_PAGE),
            $account['service'] === 'facebook' && self::digits($c, 'page_id') === '' => __(self::NO_FACEBOOK_PAGE),
            default => null,
        };
    }

    /**
     * The sentence for one post. $fields are the fields of the post: some services take the place there.
     *
     * @param  array<string, mixed>  $fields
     */
    public static function say(array $account, array $fields = []): string
    {
        $missing = self::problem($account);
        if ($missing !== null) {
            return $missing;
        }
        $c = $account['config'];
        $own = trim((string) ($c['_account'] ?? ''));
        $field = fn (string $k) => trim((string) ($fields[$k] ?? ''));

        return match ($account['service']) {
            'linkedin' => OAuthAccounts::mode('linkedin', $c) === 'page'
                ? __('This goes out on the LinkedIn Page :name.', ['name' => self::chosen($c, 'page_id')])
                : (($own !== '' ? $own : (string) $account['person']) !== ''
                    ? __('This goes out on the personal profile of :name, not on a Page.', ['name' => $own !== '' ? $own : $account['person']])
                    : __('This goes out on the personal profile of the person who signed in, not on a Page.')),
            'facebook' => __('This goes out on the Facebook Page :name.', ['name' => self::chosen($c, 'page_id')]),
            'instagram' => self::digits($c, 'ig_user_id') !== ''
                ? __('This goes out on the Instagram account :name.', ['name' => self::chosen($c, 'ig_user_id')])
                : __('No Instagram account is chosen. This goes out on the first Instagram account that is linked to your Facebook Pages.'),
            'youtube' => $own !== '' ? __('This goes out on the YouTube channel :name.', ['name' => $own]) : self::signedIn($account, 'YouTube'),
            'twitch' => $own !== '' ? __('This goes out in the Twitch chat of :name.', ['name' => $own]) : self::signedIn($account, 'Twitch'),
            'reddit' => ($field('subreddit') !== ''
                ? __('This goes out in the Reddit community r/:name.', ['name' => preg_replace('#^/?r/#i', '', $field('subreddit'))])
                : __('This goes out in the Reddit community that the post names. It names none yet.')).' '.self::account($account, 'Reddit', $own, true),
            'telegram' => $field('chat') !== ''
                ? __('This goes out in the Telegram channel or chat :name.', ['name' => $field('chat')])
                : __('This goes out in the Telegram channel or chat that the post names. It names none yet.'),
            'discord_bot' => match (true) {
                $field('channel') !== '' && $field('channel') !== self::digits($c, 'channel_id') => __('This goes out in the Discord channel with the number :name.', ['name' => $field('channel')]),
                self::digits($c, 'channel_id') !== '' => __('This goes out in the Discord channel :name.', ['name' => self::chosen($c, 'channel_id')]),
                default => __('This goes out in the Discord channel that the post names. It names none yet.'),
            },
            'discord_hook' => __('This goes out in the one Discord channel of the webhook ":name".', ['name' => $account['name']]),
            'mastodon' => self::account($account, 'Mastodon', $own).(($host = (string) parse_url((string) ($c['base_url'] ?? ''), PHP_URL_HOST)) !== ''
                ? ' '.__('The server is :server.', ['server' => $host]) : ''),
            'x' => self::account($account, 'X', $own),
            'threads' => self::account($account, 'Threads', $own),
            'tiktok' => self::account($account, 'TikTok', $own),
            'bluesky' => self::account($account, 'Bluesky', trim((string) ($c['handle'] ?? ''))),
            default => __('This goes out on the account ":name".', ['name' => $account['name']]),
        };
    }

    /** A mark of the place a post goes to, or '' when the account keeps none. It is part of an approval. */
    public static function mark(array $account): string
    {
        $c = array_filter(array_intersect_key($account['config'], array_flip(self::DECIDES)), fn ($v) => (string) $v !== '');
        ksort($c);

        return $c === [] ? '' : sha1((string) json_encode($c));
    }

    /** The account itself. $second: the place stands in the sentence before. */
    private static function account(array $account, string $service, string $own, bool $second = false): string
    {
        $values = ['service' => $service, 'name' => $own !== '' ? $own : '"'.$account['name'].'"'];

        return match (true) {
            $second => __('It uses the :service account :name.', $values),
            $own !== '' => __('This goes out on the :service account :name.', $values),
            default => self::signedIn($account, $service),
        };
    }

    /** An account from before the box kept its name. The test of the account reads the name. */
    private static function signedIn(array $account, string $service): string
    {
        return (string) $account['person'] !== ''
            ? __('This goes out on the :service account that :person signed in with. Test the account one time to see its name here.', ['service' => $service, 'person' => $account['person']])
            : __('This goes out on the :service account ":name".', ['service' => $service, 'name' => $account['name']]);
    }

    /** The name of a chosen thing, or its number when no name is kept. */
    private static function chosen(array $c, string $key): string
    {
        $name = trim((string) ($c['_names'][$key] ?? ''));

        return $name !== '' ? $name : __('with the number :id', ['id' => self::digits($c, $key)]);
    }

    private static function digits(array $c, string $key): string
    {
        return (string) preg_replace('/[^0-9]/', '', (string) ($c[$key] ?? ''));
    }
}
