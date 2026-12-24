<?php

namespace Tests\Feature;

use App\Services\Integrations\ConnectorTemplates;
use App\Services\Organizations\OrgKeyServices;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Wave S, lane social. The guide data of the social services (resources/guides/connect/<id>.json):
 * each file is complete, names only fields and actions the service has, links only to confirmed
 * pages, and every text has an English entry. The list actions the guide reads are run against a
 * made-up answer. No call leaves the box.
 */
class ConnectGuides_socialTest extends TestCase
{
    private const SERVICES = ['x', 'linkedin', 'reddit', 'mastodon', 'mastodon_token', 'bluesky', 'pinterest', 'telegram', 'discord_hook', 'discord_bot', 'discord'];

    private const PARTS = ['service', 'need', 'provider_steps', 'fields', 'choose', 'test', 'done', 'done_links', 'organization'];

    /** @return array<string, mixed> */
    private function guide(string $id): array
    {
        return json_decode((string) file_get_contents(resource_path("guides/connect/$id.json")), true, flags: JSON_THROW_ON_ERROR);
    }

    /** The service as the app knows it: a connector file, or a key service of an organization. @return array<string, mixed> */
    private function service(string $id): array
    {
        $t = collect(ConnectorTemplates::all())->firstWhere('id', $id) ?? OrgKeyServices::find($id);
        $this->assertNotNull($t, "$id is no service of the app.");

        return $t + ['actions' => []];
    }

    /** @return list<string> every text of a guide that a person reads */
    private function texts(array $g): array
    {
        return array_values(array_filter([
            ...$g['need'], $g['ask']['prompt'] ?? null, ...collect($g['ask']['options'] ?? [])->flatMap(fn ($o) => [$o['label'], $o['text'], ...$o['need'], ...$o['done']])->all(),
            ...array_column($g['provider_steps'], 'text'), ...array_column($g['provider_steps'], 'link_label'),
            ...array_column($g['fields'], 'label'), ...array_column($g['fields'], 'where'),
            ...array_column($g['choose'], 'prompt'), ...array_column($g['choose'], 'fallback_where'),
            $g['test']['ok'], ...array_column($g['test']['errors'], 'say'),
            ...$g['done'], ...array_column($g['done_links'], 'text'), $g['organization']['note'],
        ], fn ($t) => $t !== null));
    }

    public function test_every_guide_has_every_part_in_its_shape(): void
    {
        foreach (self::SERVICES as $id) {
            $g = $this->guide($id);
            $this->assertSame(self::PARTS, array_values(array_diff(array_keys($g), ['ask'])), $id); // "ask" is there only for a service used in two ways
            $this->assertSame($id, $g['service']);
            foreach (['need', 'provider_steps', 'fields', 'done', 'done_links'] as $part) {
                $this->assertNotEmpty($g[$part], "$id.$part");
            }
            foreach ($g['provider_steps'] as $i => $s) {
                $this->assertSame(['text', 'link', 'link_label', 'copy'], array_values(array_diff(array_keys($s), isset($g['ask']) ? ['for'] : [])), "$id step $i");
                $this->assertSame($s['link'] === null, $s['link_label'] === null, "$id step $i: a link has a button text, and only a link has one.");
            }
            foreach ($g['fields'] as $key => $f) {
                $this->assertSame(['label', 'where', 'link'], array_keys($f), "$id.$key");
            }
            foreach ($g['choose'] as $c) {
                $this->assertSame(['field', 'action', 'id', 'name', 'prompt', 'fallback_where', 'fallback_link'], array_values(array_diff(array_keys($c), ['optional', 'only'], isset($g['ask']) ? ['for', 'cut', 'names'] : [])), $id);
            }
            $this->assertSame(['ok', 'errors'], array_keys($g['test']), $id);
            $this->assertNotEmpty($g['test']['errors'], $id);
            foreach ($g['test']['errors'] as $e) {
                $this->assertSame(['match', 'say'], array_keys($e), $id);
                $this->assertNotSame('', trim($e['match']), $id);
            }
            foreach ($g['done_links'] as $l) {
                $this->assertMatchesRegularExpression('#^/(workspace/posts|organizations/mine|connections/services(\?open=[a-z_]+|/[a-z_]+/setup))$#', $l['href'], $id);
                $this->assertNotSame('', $l['text'], $id);
            }
            $this->assertSame(['offered', 'note'], array_keys($g['organization']), $id);
            $this->assertIsBool($g['organization']['offered'], $id);
        }
    }

    public function test_a_guide_names_only_what_the_service_has_and_every_value_the_service_takes(): void
    {
        foreach (self::SERVICES as $id) {
            $g = $this->guide($id);
            $s = $this->service($id);
            $known = array_column($s['fields'], 'key');
            // A choice that is no setting of the service is there for the next list: the server of a channel.
            $needed = collect($s['actions'])->whereIn('id', array_column($g['choose'], 'action'))->flatMap(fn ($a) => array_column($a['params'], 'key'))->all();
            $named = array_diff(array_merge(array_diff(array_keys($g['fields']), ['secret']), array_column($g['choose'], 'field'), isset($g['ask']) ? [$g['ask']['field']] : []), array_diff($needed, $known));
            $this->assertEqualsCanonicalizing($known, $named, "$id: each value of the service is brought back or chosen, one time.");
            $this->assertSame($s['secret'] !== null, isset($g['fields']['secret']), "$id.secret");
            foreach ($g['choose'] as $c) {
                $a = collect($s['actions'])->firstWhere('id', $c['action']);
                $this->assertNotNull($a, "$id has no action {$c['action']}.");
                $this->assertSame('GET', $a['method'], "$id.{$c['action']} only reads.");
                $this->assertArrayNotHasKey('internal', $a);
            }
            // The return address has its copy button exactly where the service signs in at the provider.
            $this->assertSame(isset($s['oauth']) ? 1 : 0, count(array_keys(array_column($g['provider_steps'], 'copy'), 'redirect_uri', true)), "$id return address");
        }
        // Bluesky is the one service of this group an organization cannot connect.
        $this->assertSame(['bluesky'], array_values(array_filter(self::SERVICES, fn ($id) => ! $this->guide($id)['organization']['offered'])));
    }

    public function test_every_link_is_https_and_stands_in_the_checked_document(): void
    {
        preg_match_all('#https://[^\s`"()<>|]+#', (string) file_get_contents(base_path('docs/operations/CONNECTION_WALKTHROUGHS.md')), $m);
        $confirmed = array_map(fn ($u) => rtrim($u, '.,;:'), $m[0]);
        foreach (self::SERVICES as $id) {
            $g = $this->guide($id);
            $links = array_filter([...array_column($g['provider_steps'], 'link'), ...array_column($g['fields'], 'link'), ...array_column($g['choose'], 'fallback_link')]);
            $this->assertNotEmpty($links, $id);
            foreach ($links as $link) {
                $this->assertStringStartsWith('https://', $link, $id);
                $this->assertContains($link, $confirmed, "$id: $link is not in the checked document.");
            }
        }
    }

    public function test_every_text_has_an_english_entry_and_a_plain_form(): void
    {
        $en = json_decode((string) file_get_contents(base_path('lang/en.json')), true);
        $missing = [];
        foreach (self::SERVICES as $id) {
            foreach ($this->texts($this->guide($id)) as $text) {
                $this->assertSame(trim($text), $text, $id);
                $this->assertDoesNotMatchRegularExpression('/[\x{2013}\x{2014}]/u', $text, $id);
                if (! isset($en[$text])) {
                    $missing[] = "$id: $text";
                }
            }
        }
        $this->assertSame([], $missing, 'Texts with no entry in lang/en.json.');
    }

    /** The words the providers send when a sign-in fails (OAuth 2.0 "error_description"), and the sentences of the box. Each one finds its fix. */
    public function test_a_failed_sign_in_finds_its_fix_by_the_words_that_come_back(): void
    {
        foreach (self::SERVICES as $id) {
            if (! isset($this->service($id)['oauth'])) {
                continue;
            }
            $errors = $this->guide($id)['test']['errors'];
            $fix = fn (string $said) => collect($errors)->first(fn ($e) => ! ctype_digit($e['match']) && mb_stripos($said, $e['match']) !== false)['say'] ?? '';
            foreach (['access_denied', 'The resource owner or authorization server denied the request.', 'The user cancelled the authorization'] as $said) {
                $this->assertStringContainsString('was not allowed', $fix($said), "$id: $said");
            }
            foreach (['invalid_client', 'Client authentication failed'] as $said) {
                $this->assertStringContainsStringIgnoringCase('secret', $fix('The provider refused the request. The provider said: '.$said), "$id: $said");
            }
            $this->assertStringContainsString('sign-in button', $fix(__('No account is connected, or the provider ended the connection. Use Connect account.')), $id);
        }
    }

    /** The card "?open=" shows the connection of the person. An officer who set up an account of the organization is not sent to it. */
    public function test_an_organization_is_not_sent_to_the_card_of_the_person(): void
    {
        foreach (self::SERVICES as $id) {
            $g = $this->guide($id);
            foreach ($g['done_links'] as $l) {
                $this->assertTrue(! $g['organization']['offered'] || ! str_contains($l['href'], '?open=') || str_contains($l['text'], 'your own'), "$id: {$l['text']}");
            }
        }
    }

    /** Discord shows the token one time, and the install link is copied too. So the token is the last value copied at Discord. */
    public function test_the_token_of_the_discord_bot_is_copied_last(): void
    {
        $steps = array_column($this->guide('discord_bot')['provider_steps'], 'text');
        $this->assertStringContainsString('Reset Token', end($steps));
    }

    /** What the list actions give: the paths of the guide read the names and the ids out of the answer. */
    public function test_the_discord_bot_lists_its_servers_channels_and_roles(): void
    {
        $bot = $this->service('discord_bot');
        $guild = '111111111111111111';
        Http::preventStrayRequests();
        Http::fake([
            'https://discord.com/api/v10/users/@me/guilds' => Http::response([['id' => $guild, 'name' => 'Garden server']]),
            "https://discord.com/api/v10/guilds/$guild/channels" => Http::response([['id' => '222222222222222222', 'name' => 'news', 'type' => 0]]),
            "https://discord.com/api/v10/guilds/$guild/roles" => Http::response([['id' => '333333333333333333', 'name' => 'Friend']]),
        ]);
        $picks = [];
        $run = function (string $action) use ($bot, &$picks) {
            $call = ConnectorTemplates::call($bot, $action, [], $picks);
            $this->assertIsArray($call);

            return ConnectorTemplates::send(ConnectorTemplates::client($bot, [], 'made-up-token', Http::timeout(5), 'test'), $call)->json();
        };
        $names = [];
        foreach ($this->guide('discord_bot')['choose'] as $c) {
            $answer = $run($c['action']);
            $names[$c['field']] = data_get($answer, $c['name']);
            $picks[$c['field']] = data_get($answer, $c['id'])[0];
        }
        $this->assertSame(['server_id' => ['Garden server'], 'channel_id' => ['news']], $names);
        $this->assertSame(['server_id' => $guild, 'channel_id' => '222222222222222222'], $picks);
        $this->assertSame('Friend', $run('roles')[0]['name']);
        $this->assertSame('Server ID is required.', ConnectorTemplates::call($bot, 'channels', [], []));
        Http::assertSentCount(3);
        Http::assertSent(fn (OutRequest $r) => $r->method() === 'GET' && $r->hasHeader('Authorization', 'Bot made-up-token'));
    }

    public function test_the_telegram_bot_lists_the_messages_it_received(): void
    {
        $bot = $this->service('telegram');
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bot111:AAA/getUpdates' => Http::response(['ok' => true, 'result' => [['update_id' => 1, 'channel_post' => ['chat' => ['id' => -1001, 'title' => 'News']]]]])]);
        $r = ConnectorTemplates::send(ConnectorTemplates::client($bot, [], '111:AAA', Http::timeout(5), 'test'), ConnectorTemplates::call($bot, 'updates', [], []));
        $this->assertSame([-1001], data_get($r->json(), 'result.*.channel_post.chat.id'));
    }
}
