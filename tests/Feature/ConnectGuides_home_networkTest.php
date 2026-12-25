<?php

namespace Tests\Feature;

use App\Services\Integrations\ConnectorTemplates;
use App\Services\Integrations\Integrations;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The guide data of the home and network services (resources/guides/connect/<id>.json). Every file has every
 * part, names only what the service has, links only to checked pages, and has its English entries.
 */
class ConnectGuides_home_networkTest extends TestCase
{
    private const SERVICES = ['home_assistant', 'zabbix', 'unifi', 'snmp', 'cloudflare', 'n8n', 'http_basic', 'http_header', 'geocoder', 'tmdb', 'media', 'sonos',
        'kodi', 'lg_webos', 'roku', 'hue', 'shelly', 'tasmota', 'wled', 'denon', 'musiccast', 'obs', 'upnp_renderer', 'docuseal'];

    /** Pages opened and read on 2026-12-23, after docs/operations/CONNECTION_WALKTHROUGHS.md was written. */
    private const CONFIRMED = [
        'https://my.home-assistant.io/redirect/integrations',
        'https://my.home-assistant.io/redirect/profile_security',
        'https://my.home-assistant.io/redirect/tools_states',
        'https://developers.cloudflare.com/fundamentals/api/reference/permissions/',
        'https://my.home-assistant.io/redirect/network',
        'https://www.zabbix.com/documentation/current/en/manual/config/users_and_usergroups/user',
        'https://www.home-assistant.io/integrations/dlna_dmr/',
        'https://discovery.meethue.com/',
    ];

    /** The lists of the services that have no connector file (resources/guides/connect/_schema.md). */
    private const BUILT_IN_LISTS = ['home_assistant' => ['players'], 'cloudflare' => ['my_domains']];

    /** The sentences of the check (Integrations::ping, SnmpDevice, SsapDevice) that a reason may name. Any other reason is a code. */
    private const SENTENCES = ['Zabbix refused the token or the address.', 'Cloudflare refused the token.', 'The address is not allowed.', 'The service did not answer.',
        'The address answers, but not as this service. Check the address and the port.', 'That folder is not readable by the app.', 'Not connected.',
        'The device did not answer. Check its address, that SNMP is on in it, and the community word.', 'No answer to the prompt on the television. Accept it with the remote, then try again.',
        'The television refused the connection. Accept the prompt on the television, then try again.', 'The television did not answer. Check that it is on and on the same network.'];

    /** The parts that are no text for a person. */
    private const NO_TEXT = ['path', 'is', 'service', 'link', 'copy', 'field', 'action', 'id', 'name', 'match', 'fallback_link', 'href'];

    /** @return array<string, mixed> */
    private function guide(string $id): array
    {
        return json_decode((string) file_get_contents(resource_path("guides/connect/$id.json")), true, flags: JSON_THROW_ON_ERROR);
    }

    private function text(mixed $v, string $where): void
    {
        $this->assertIsString($v, $where);
        $this->assertNotSame('', trim($v), $where);
        $this->assertDoesNotMatchRegularExpression('/[\x{2013}\x{2014}]/u', $v, "$where has a long dash.");
    }

    private function link(mixed $v, string $where): void
    {
        if ($v === null) {
            return;
        }
        $this->assertStringStartsWith('https://', $v, $where);
        static $doc = null;
        $doc ??= (string) file_get_contents(base_path('docs/operations/CONNECTION_WALKTHROUGHS.md'));
        $this->assertTrue(in_array($v, self::CONFIRMED, true) || preg_match('#'.preg_quote($v, '#').'(?=[\s|)`,.]|$)#m', $doc) === 1, "$where: $v is no checked link.");
    }

    /** @param list<string> $keys */
    private function keys(array $keys, mixed $v, string $where): void
    {
        $this->assertIsArray($v, $where);
        $this->assertEqualsCanonicalizing($keys, array_keys($v), $where);
    }

    public function test_every_guide_has_every_part(): void
    {
        $en = json_decode((string) file_get_contents(base_path('lang/en.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach (self::SERVICES as $id) {
            $g = $this->guide($id);
            // W-1120: a guide of a service with a known sign-up page also has the part signup (checked in SignupCreditsTest).
            $this->keys(['service', 'need', 'provider_steps', 'fields', 'choose', 'test', 'done', 'done_links', 'organization'], array_diff_key($g, ['signup' => 1]), $id);
            $this->assertSame($id, $g['service']);
            foreach (['need', 'provider_steps', 'fields', 'done', 'done_links'] as $part) {
                $this->assertNotEmpty($g[$part], "$id has no $part.");
            }
            foreach (array_merge($g['need'], $g['done']) as $line) {
                $this->text($line, $id);
            }
            foreach ($g['provider_steps'] as $n => $s) {
                $this->keys(['text', 'link', 'link_label', 'copy'], $s, "$id step $n");
                $this->text($s['text'], "$id step $n");
                $this->link($s['link'], "$id step $n");
                $this->assertSame($s['link'] === null, $s['link_label'] === null, "$id step $n: a link has a button text.");
                $this->assertNotContains($s['copy'], ['', 'redirect_uri', 'webhook_url'], "$id has no sign-in and no webhook.");
            }
            foreach ($g['fields'] as $key => $f) {
                $this->keys(['label', 'where', 'link'], $f, "$id $key");
                $this->text($f['label'], "$id $key");
                $this->text($f['where'], "$id $key");
                $this->link($f['link'], "$id $key");
            }
            $this->keys(['ok', 'errors'], $g['test'], "$id test");
            $this->text($g['test']['ok'], "$id test");
            $this->assertNotEmpty($g['test']['errors'], $id);
            foreach ($g['test']['errors'] as $e) {
                $this->keys(['match', 'say'], $e, "$id error");
                $known = array_filter(self::SENTENCES, fn ($s) => str_contains($s, $e['match']));
                $this->assertTrue(preg_match('/^[45]\d\d$/', $e['match']) === 1 || $known !== [], "$id: the check never says {$e['match']}.");
                foreach ($known as $s) {
                    $this->assertArrayHasKey($s, $en, 'The box has no such sentence.');
                }
                $this->text($e['say'], "$id error");
            }
            $matches = array_column($g['test']['errors'], 'match');
            $this->assertSame($matches, array_values(array_unique($matches)), "$id names one reason two times.");
            foreach ($g['done_links'] as $l) {
                $this->keys(['text', 'href'], $l, "$id link");
                $this->text($l['text'], "$id link");
                $this->assertStringStartsWith('/', $l['href'], $id);
                $route = Route::getRoutes()->match(Request::create($l['href']));
                $this->assertFalse($route->isFallback, "$id: {$l['href']} is no page.");
            }
            $this->keys(['offered', 'note'], $g['organization'], "$id organization");
            $this->assertSame($id === 'docuseal', $g['organization']['offered'], "$id: of these services an organization holds DocuSeal only.");
            $this->text($g['organization']['note'], "$id organization");
        }
    }

    public function test_a_guide_names_every_value_of_its_service_and_no_other(): void
    {
        foreach (self::SERVICES as $id) {
            $p = Integrations::provider($id);
            $this->assertNotNull($p, $id);
            $g = $this->guide($id);
            $form = array_column($p['fields'], 'key');
            $all = array_merge($form, $p['secret'] !== null ? ['secret'] : []);
            $named = array_merge(array_keys($g['fields']), array_column($g['choose'], 'field'));
            $this->assertEqualsCanonicalizing($all, array_values(array_unique($named)), $id);
            // A value the service cannot be saved without is asked for before the lists can be read.
            foreach ($p['fields'] as $f) {
                $this->assertTrue(! $f['required'] || isset($g['fields'][$f['key']]), "$id {$f['key']}");
            }
            $lists = self::BUILT_IN_LISTS[$id] ?? array_column(array_filter($p['actions'] ?? [], fn ($a) => $a['method'] === 'GET'), 'id');
            foreach ($g['choose'] as $c) {
                $this->keys(['field', 'action', 'id', 'name', 'prompt', 'fallback_where', 'fallback_link'], array_diff_key($c, ['optional' => 1, 'only' => 1]), "$id choose");
                $this->assertContains($c['field'], $form, $id);
                $this->assertContains($c['action'], $lists, "$id has no list {$c['action']}.");
                $this->text($c['prompt'], $id);
                $this->text($c['fallback_where'], $id);
                $this->link($c['fallback_link'], $id);
            }
        }
        // The values the app can read are picked by name.
        foreach (['home_assistant' => 'tv_entity', 'cloudflare' => 'zone', 'unifi' => 'site', 'hue' => 'group_id'] as $id => $field) {
            $this->assertSame([$field], array_column($this->guide($id)['choose'], 'field'), $id);
        }
    }

    public function test_every_text_has_an_english_entry(): void
    {
        $en = json_decode((string) file_get_contents(base_path('lang/en.json')), true, flags: JSON_THROW_ON_ERROR);
        $missing = [];
        $walk = function (mixed $v, int|string $key) use (&$walk, &$missing, $en) {
            if (is_array($v)) {
                foreach ($v as $k => $x) {
                    $walk($x, is_int($k) ? $key : $k);
                }
            } elseif (is_string($v) && ! in_array($key, self::NO_TEXT, true) && ($en[$v] ?? null) !== $v) {
                $missing[] = $v;
            }
        };
        foreach (self::SERVICES as $id) {
            $walk($this->guide($id), $id);
        }
        $this->assertSame([], $missing);
    }

    /** Made-up answers in the shape the bridge and the controller document. The pick gives the value that the other calls need. */
    public function test_the_lists_give_an_id_and_a_name(): void
    {
        Http::fake([
            'https://192.0.2.10/clip/v2/resource/room' => Http::response(['errors' => [], 'data' => [
                ['id' => 'room-1', 'type' => 'room', 'metadata' => ['name' => 'Kitchen', 'archetype' => 'kitchen'], 'services' => [['rid' => 'group-1', 'rtype' => 'grouped_light']]],
                ['id' => 'room-2', 'type' => 'room', 'metadata' => ['name' => 'Porch', 'archetype' => 'porch'], 'services' => [['rid' => 'group-2', 'rtype' => 'grouped_light']]],
            ]]),
            'https://192.0.2.10/clip/v2/resource/zone' => Http::response(['errors' => [], 'data' => []]),
            'https://192.0.2.20/proxy/network/integration/v1/sites*' => Http::response(['offset' => 0, 'limit' => 200, 'count' => 1, 'totalCount' => 1,
                'data' => [['id' => 'site-1', 'internalReference' => 'default', 'name' => 'Home']]]),
        ]);
        $read = function (string $id, array $config, ?string $action = null) {
            $t = ConnectorTemplates::find($id);
            $c = $this->guide($id)['choose'][0];
            $call = ConnectorTemplates::call($t, $action ?? $c['action'], $config, []);
            $this->assertIsArray($call);
            $this->assertSame('GET', $call['method']);
            $answer = ConnectorTemplates::send(ConnectorTemplates::client($t, $config, 'made-up-key', Http::acceptJson(), 'test'), $call)->json();

            return array_combine(data_get($answer, $c['id']), data_get($answer, $c['name']));
        };
        $this->assertSame(['group-1' => 'Kitchen', 'group-2' => 'Porch'], $read('hue', ['host' => '192.0.2.10']));
        $this->assertSame([], $read('hue', ['host' => '192.0.2.10'], 'zones'));
        $this->assertSame(['default' => 'Home'], $read('unifi', ['base_url' => 'https://192.0.2.20']));
        Http::assertSent(fn (OutRequest $r) => $r->hasHeader('hue-application-key', 'made-up-key'));
        Http::assertSent(fn (OutRequest $r) => str_ends_with($r->url(), '/sites?offset=0&limit=200') && $r->hasHeader('X-API-KEY', 'made-up-key'));

        // The picked id is the one that "Room on" uses.
        $on = ConnectorTemplates::call(ConnectorTemplates::find('hue'), 'power_on', ['host' => '192.0.2.10', 'group_id' => 'group-1'], []);
        $this->assertSame('/clip/v2/resource/grouped_light/group-1', $on['path']);
    }

    public function test_the_faults_of_these_services_stay_repaired(): void
    {
        $words = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_personal.json')), true);
        $this->assertStringContainsString('/30076656117655', ConnectorTemplates::find('unifi')['docs']);           // H11
        $this->assertStringNotContainsString('luna-service-introduction', ConnectorTemplates::find('lg_webos')['docs']); // H12
        $this->assertStringContainsString('Not built yet', ConnectorTemplates::find('obs')['does']);               // H1
        $this->assertStringContainsString('does not control OBS yet', $this->guide('obs')['need'][0]);
        $this->assertContains('/debug/clip.html', array_column($this->guide('hue')['provider_steps'], 'copy'));    // H13
        $this->assertStringContainsString('List the rooms', $words['srp_hue_f_group_id']);                         // H14
        $this->assertStringContainsString('/media-source', $words['srp_media_f_root_path']);                       // H15
        $this->assertStringContainsString('Instance settings', $words['srp_n8n_key_b']);                           // H16
        $this->assertStringContainsString('Cache Purge', $words['srp_cloudflare_token_b']);                        // H10
        // A Shelly answers GetDeviceInfo without its password, so that call proves nothing. The check asks for the switch.
        $this->assertSame('/rpc/Switch.GetStatus?id={channel|0}', ConnectorTemplates::find('shelly')['ping']);
        // Two provider pages that no longer open: Yamaha answers 404 and Denon 500.
        $this->assertStringNotContainsString('ypab', ConnectorTemplates::find('musiccast')['docs']);
        $this->assertSame('https://manuals.denon.com/', ConnectorTemplates::find('denon')['docs']);
        // The public Nominatim server takes no personal data. The guide says so before the person types an address.
        $this->assertStringContainsString('no personal data', implode(' ', $this->guide('geocoder')['need']));
    }
}
