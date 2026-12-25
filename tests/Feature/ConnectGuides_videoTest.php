<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Broadcast\StreamTargets;
use App\Services\Flows\Box\KeysGuide;
use App\Services\Flows\FlowHolder;
use App\Services\Integrations\ConnectorTemplates;
use App\Services\Integrations\Integrations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The connect guides of the video services: resources/guides/connect/<service>.json.
 * The files are checked by the schema itself, so this test needs no loader. Every key is made up.
 */
class ConnectGuides_videoTest extends TestCase
{
    /** Links that docs/operations/CONNECTION_WALKTHROUGHS.md does not hold. Each one was opened on 2026-12-23. */
    private const OPENED = [
        'https://developers.restream.io/apps',
        'https://developers.restream.io/guide/getting-started',
    ];

    /** @return array<string, array{string}> */
    public static function services(): array
    {
        return array_combine($s = ['youtube_key', 'youtube', 'twitch_key', 'twitch', 'rtmp', 'tiktok', 'restream'], array_map(fn ($id) => [$id], $s));
    }

    private function guide(string $id): array
    {
        return json_decode((string) file_get_contents(resource_path("guides/connect/$id.json")), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return list<string> every text a person reads */
    private function texts(array $g): array
    {
        $out = [...$g['need'], $g['test']['ok'], ...array_column($g['test']['errors'], 'say'), ...$g['done'], ...array_column($g['done_links'], 'text'), $g['organization']['note']];
        foreach ($g['provider_steps'] as $s) {
            array_push($out, $s['text'], $s['link_label']);
        }
        foreach ($g['fields'] as $f) {
            array_push($out, $f['label'], $f['where']);
        }
        foreach ($g['choose'] as $c) {
            array_push($out, $c['prompt'], $c['fallback_where']);
        }

        return array_values(array_filter($out, fn ($t) => $t !== null));
    }

    #[DataProvider('services')]
    public function test_the_file_has_every_part_of_the_schema(string $id): void
    {
        $g = $this->guide($id);
        // W-1120: a guide of a service with a known sign-up page also has the part signup (checked in SignupCreditsTest).
        $this->assertSame(['service', 'need', 'provider_steps', 'fields', 'choose', 'test', 'done', 'done_links', 'organization'], array_keys(array_diff_key($g, ['signup' => 1])));
        $this->assertSame($id, $g['service']);
        foreach (['need', 'provider_steps', 'fields', 'done', 'done_links'] as $part) {
            $this->assertNotEmpty($g[$part], $part);
        }
        foreach ($g['provider_steps'] as $s) {
            $this->assertSame(['text', 'link', 'link_label', 'copy'], array_keys($s));
            $this->assertSame($s['link'] === null, $s['link_label'] === null, 'A link has a button text: '.$s['text']);
        }
        foreach ($g['fields'] as $f) {
            $this->assertSame(['label', 'where', 'link'], array_keys($f));
        }
        foreach ($g['choose'] as $c) {
            $this->assertSame(['field', 'action', 'id', 'name', 'prompt', 'fallback_where', 'fallback_link'], array_values(array_diff(array_keys($c), ['optional', 'only'])));
        }
        $this->assertSame(['ok', 'errors'], array_keys($g['test']));
        $this->assertNotEmpty($g['test']['errors']);
        foreach ($g['test']['errors'] as $e) {
            $this->assertSame(['match', 'say'], array_keys($e));
            $this->assertNotSame('', trim($e['match']));
        }
        $this->assertCount(count($g['test']['errors']), array_unique(array_column($g['test']['errors'], 'match')));
        $this->assertSame(['offered', 'note'], array_keys($g['organization']));
        $offered = array_column(\App\Services\Organizations\OrgAccounts::services(), 'name', 'id');
        $this->assertSame(isset($offered[$id]), $g['organization']['offered']);
    }

    #[DataProvider('services')]
    public function test_the_file_names_only_what_the_connector_has(string $id): void
    {
        $g = $this->guide($id);
        $t = ConnectorTemplates::find($id);
        $this->assertNotNull($t);
        $keys = array_column($t['fields'], 'key');
        $asked = array_keys($g['fields']);
        $chosen = array_column($g['choose'], 'field');
        // Every value of the connector is asked for one time: typed, or chosen by name.
        $this->assertEqualsCanonicalizing([...$keys, 'secret'], [...$asked, ...$chosen]);
        foreach ($g['choose'] as $c) {
            $field = collect($t['fields'])->firstWhere('key', $c['field']);
            $this->assertFalse($field['required'], 'A value that is chosen after the sign-in cannot be required before it.');
            $action = collect($t['actions'])->firstWhere('id', $c['action']);
            $this->assertNotNull($action, $c['action']);
            $this->assertSame(['GET', []], [$action['method'], $action['params']]);
            $this->assertArrayNotHasKey('internal', $action);
        }
        $copies = array_filter(array_column($g['provider_steps'], 'copy'));
        $this->assertSame(isset($t['oauth']), in_array('redirect_uri', $copies, true), 'A sign-in needs the return address at the provider.');
        // The permissions to copy are the ones the sign-in asks for.
        $split = fn (string $s) => preg_split('/[\s,]+/', trim($s));
        foreach (array_diff($copies, ['redirect_uri']) as $literal) {
            $this->assertEqualsCanonicalizing($split($t['oauth']['scopes']), $split($literal));
        }
    }

    #[DataProvider('services')]
    public function test_every_link_is_known_and_every_page_here_exists(string $id): void
    {
        $g = $this->guide($id);
        $doc = (string) file_get_contents(base_path('docs/operations/CONNECTION_WALKTHROUGHS.md'));
        preg_match_all('#https://[^\s`)>|]+#', $doc, $m);
        $links = array_filter([...array_column($g['provider_steps'], 'link'), ...array_column($g['fields'], 'link'), ...array_column($g['choose'], 'fallback_link'), ConnectorTemplates::find($id)['docs']]);
        foreach ($links as $link) {
            $this->assertStringStartsWith('https://', $link);
            if ($link !== 'https://en.wikipedia.org/wiki/Real-Time_Messaging_Protocol') {
                $this->assertContains($link, [...$m[0], ...self::OPENED], $link);
            }
        }
        foreach ($g['done_links'] as $l) {
            $this->assertStringStartsWith('/', $l['href']);
            $this->assertNotNull(Route::getRoutes()->match(Request::create($l['href'])), $l['href']);
        }
    }

    #[DataProvider('services')]
    public function test_every_text_has_an_english_entry_and_is_plain(string $id): void
    {
        $en = json_decode((string) file_get_contents(base_path('lang/en.json')), true);
        foreach ($this->texts($this->guide($id)) as $text) {
            $this->assertSame($text, $en[$text] ?? null, $text);
            $this->assertStringNotContainsString("\u{2014}", $text);
            $this->assertStringNotContainsString('client ID', $text, 'The name of the value is the name the provider uses.');
        }
    }

    /** The app reads the sentence of the provider before its code. So the sentence must lead to the fix, not only the code. The first match counts. */
    public function test_the_sentence_of_a_provider_leads_to_the_right_fix(): void
    {
        foreach ([
            ['youtube', 'YouTube Data API v3 has not been used in project 123 before or it is disabled.', 'Turn it on in the API library'],
            ['youtube', 'The user is not enabled for live streaming.', 'Verify the channel'],
            ['youtube', 'The request cannot be completed because you have exceeded your quota.', 'tomorrow'],
            ['youtube', 'Request had insufficient authentication scopes.', 'allow both permissions'],
            ['youtube', 'The provided client secret is invalid.', 'Add Secret'],
            ['youtube', 'Token has been expired or revoked.', 'seven days'],
            ['twitch', 'Parameter redirect_uri does not match registered URI', 'OAuth Redirect URLs'],
            ['twitch', 'The user denied you access', 'did not allow'],
            ['twitch', 'invalid client secret', 'New Secret'],
            ['tiktok', 'Client key or secret is incorrect.', 'Credentials'],
            ['tiktok', 'Redirect_uri is not matched with the uri when requesting code.', 'Login Kit'],
            ['tiktok', 'The user did not authorize the scope required for completing this request.', 'allow all'],
        ] as [$id, $said, $fix]) {
            $hit = collect($this->guide($id)['test']['errors'])->first(fn ($e) => stripos($said, $e['match']) !== false);
            $this->assertStringContainsString($fix, $hit['say'] ?? '', "$id: $said");
        }
    }

    public function test_tiktok_uses_its_own_name_for_the_key(): void
    {
        $this->assertSame('Client key', $this->guide('tiktok')['fields']['client_id']['label']);
        $words = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_personal.json')), true);
        $this->assertStringContainsString('Client key', $words['srp_tiktok_app_b']);
        $this->assertStringNotContainsStringIgnoringCase('client id', $words['srp_tiktok_app_b']);
        $this->assertStringContainsString('one time', $words['srp_youtube_f_secret']);
    }

    /** The answer of YouTube is made up. The list has names and ids, and never a stream key. */
    public function test_a_person_picks_a_youtube_stream_by_name_and_the_room_goes_to_it(): void
    {
        $t = ConnectorTemplates::find('youtube');
        $pick = $this->guide('youtube')['choose'][0];
        $call = ConnectorTemplates::call($t, $pick['action'], [], []);
        parse_str((string) parse_url($call['path'], PHP_URL_QUERY), $q);
        $this->assertSame(['/liveStreams', 'snippet', 'true'], [parse_url($call['path'], PHP_URL_PATH), $q['part'], $q['mine']]);

        $item = fn (string $id, string $title, string $key) => ['id' => $id, 'snippet' => ['title' => $title], 'cdn' => ['ingestionInfo' => ['ingestionAddress' => 'rtmp://a.rtmp.youtube.com/live2', 'streamName' => $key]]];
        $answer = ['items' => [$item('s-1', 'Default', 'made-up-1'), $item('s-2', 'Town hall', 'made-up-2')]];
        $this->assertSame(['s-1' => 'Default', 's-2' => 'Town hall'], array_combine(data_get($answer, $pick['id']), data_get($answer, $pick['name'])));

        Http::fake(['https://www.googleapis.com/youtube/v3/liveStreams*' => Http::response($answer)]);
        $address = function (array $config) {
            $i = \Mockery::mock(Integrations::class);
            $i->shouldReceive('load')->andReturn(['config' => $config, 'secret' => 's', 'enabled' => true]);
            $i->shouldReceive('client')->andReturnUsing(fn () => Http::baseUrl('https://www.googleapis.com/youtube/v3'));

            return (new StreamTargets($i))->address('u', 'youtube');
        };
        $this->assertSame('rtmp://a.rtmp.youtube.com/live2/made-up-1', $address([]));
        $this->assertSame('rtmp://a.rtmp.youtube.com/live2/made-up-2', $address(['stream_id' => 's-2']));
        // A stream that is gone at YouTube is said, and the room does not go to a different one.
        $this->assertStringContainsString('choose a stream again', $address(['stream_id' => 's-9'])['error']);
    }

    public function test_a_slash_at_the_end_of_the_server_address_does_no_harm(): void
    {
        $i = \Mockery::mock(Integrations::class);
        $i->shouldReceive('load')->andReturn(['config' => ['server' => 'rtmps://live.example.test/app/'], 'secret' => 'made-up', 'enabled' => true]);
        $targets = new StreamTargets($i);
        $this->assertSame('rtmps://live.example.test/app/made-up', $targets->address('u', 'rtmp'));
        $this->assertNull($targets->formProblem(ConnectorTemplates::find('rtmp'), ['server' => 'rtmps://live.example.test/app/'], 'made-up'));
    }

    /** The first-broadcast guide knows the key, the signed-in account and an account of an organization, and its setup page leads back. */
    public function test_the_first_broadcast_guide_knows_every_way_to_reach_a_place(): void
    {
        foreach (['user_integrations', 'room_broadcasts'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('user_integrations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('provider');
            $t->text('config')->nullable();
            $t->boolean('enabled')->default(true);
            $t->timestampsTz();
        });
        Schema::create('room_broadcasts', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->text('targets');
            $t->text('place_states')->nullable();
            $t->string('status')->default('live');
            $t->timestampTz('started_at')->nullable();
        });
        $u = (new User)->forceFill(['id' => (string) Str::uuid(), 'name' => 'Ann']);
        $row = fn (string $provider, array $config = []) => DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => $provider, 'config' => json_encode($config), 'created_at' => now(), 'updated_at' => now()]);
        $ofOrg = [];
        $this->app->bind(StreamTargets::class, function () use (&$ofOrg) {
            $m = \Mockery::mock(StreamTargets::class);
            $m->shouldReceive('accounts')->andReturnUsing(fn () => $ofOrg);

            return $m;
        });
        $signedIn = false;
        $this->app->bind(\App\Services\Integrations\OAuthAccounts::class, function () use (&$signedIn) {
            $m = \Mockery::mock(\App\Services\Integrations\OAuthAccounts::class);
            $m->shouldReceive('connected')->andReturnUsing(fn () => $signedIn);

            return $m;
        });
        $read = fn (string $which) => app(KeysGuide::class)->run('keys.stream', FlowHolder::person($u), ['answers' => ['which' => ['value' => $which]]]);
        $back = '?back='.rawurlencode('/flows/first-broadcast');

        $this->assertSame([false, '/connections/services/youtube_key/setup'.$back], [$read('youtube')['done'], $read('youtube')['page']]);
        $row('youtube', ['client_id' => 'made-up']);
        $this->assertSame([false, '/connections/services/youtube/setup'.$back], [$read('youtube')['done'], $read('youtube')['page']], 'The sign-in is what is missing.');
        $signedIn = true;
        $this->assertTrue($read('youtube')['done']);

        $this->assertFalse($read('twitch')['done']);
        $ofOrg = [['key' => 'org:1', 'name' => 'Main channel (Garden club)', 'service' => 'Twitch', 'provider' => 'twitch', 'organization' => 'o']];
        $this->assertTrue($read('twitch')['done']);
        $this->assertStringContainsString('Main channel (Garden club)', $read('twitch')['words']);
        $this->assertFalse($read('rtmp')['done']);

        // The test reads a broadcast that went through the account, not only one through the key.
        DB::table('room_broadcasts')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'started_at' => now(), 'targets' => json_encode([['key' => 'youtube', 'name' => 'My channel'], ['key' => 'org:1', 'name' => 'Main channel', 'provider' => 'twitch']]),
            'place_states' => json_encode([\App\Services\Broadcast\Broadcasts::ACCEPTED, \App\Services\Broadcast\Broadcasts::ACCEPTED])]);
        $test = fn (string $which) => app(KeysGuide::class)->run('keys.streamtest', FlowHolder::person($u), ['provider' => $which])['status'];
        $this->assertSame(['accepted', 'accepted', 'refused'], [$test('youtube'), $test('twitch'), $test('rtmp')]);
    }
}
