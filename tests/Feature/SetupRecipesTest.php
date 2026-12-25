<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Integrations\ConnectorTemplates;
use App\Services\Integrations\Integrations;
use App\Services\Integrations\MailLine;
use App\Services\Integrations\MailServerCheck;
use App\Services\Integrations\SetupCheck;
use App\Services\Integrations\SetupRecipes;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Lane setup-recipes (W-0561). Every connected service has a guided setup, every step names a field
 * the form has, every word exists, and the check step says in plain words what failed.
 * Runs on the sqlite fixture connection with a minimal users table. Services and mail servers are faked.
 */
class SetupRecipesTest extends TestCase
{
    private User $u;

    /** Work row W-0527: the key services whose check calls the service over HTTP, and those whose check makes no HTTP call. */
    private const W0527_CHECKED = ['bluesky', 'cloudflare', 'discord_bot', 'discord_hook', 'docuseal', 'geocoder', 'home_assistant', 'http_basic', 'http_header', 'hue', 'kodi',
        'microsoft_app', 'model', 'n8n', 'phone', 'speech_to_text', 'telegram', 'texts', 'tmdb', 'translation', 'trepstar', 'unifi', 'whatsapp', 'zabbix'];

    private const W0527_NOT_CALLED = ['facebook_key', 'lg_webos', 'obs', 'rtmp', 'snmp', 'twitch_key', 'youtube_key'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite(); // a page is rendered; a folder with no built front end has no manifest
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials',
            '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_12_230000_credential_types'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The shared page chrome reads civic tables this fixture does not make.
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        // The pages are read as data. No built front end is needed.
        $this->withoutVite();
        Cache::flush();
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'a', 'email' => 'a@example.test', 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);
        $this->u = User::query()->findOrFail($id);
        $this->actingAs($this->u);
    }

    /** @return array<string, string> the English words of c_personal */
    private function words(): array
    {
        return json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_personal.json')), true);
    }

    public function test_every_listed_service_has_a_complete_recipe(): void
    {
        $listed = array_merge(Integrations::catalog(), ConnectorTemplates::all());
        $this->assertGreaterThanOrEqual(45, count($listed));
        $ids = [];
        foreach ($listed as $p) {
            $id = $p['id'];
            $ids[] = $id;
            $recipe = SetupRecipes::service($id);
            $this->assertNotNull($recipe, "$id has no guided setup.");
            $steps = $recipe['steps'] ?? [];
            $kinds = array_column($steps, 'kind');
            $this->assertSame('need', $kinds[0] ?? null, "$id must start with what the person needs.");
            $this->assertSame('finish', end($kinds), "$id must end with what works now.");
            $this->assertSame(1, count(array_keys($kinds, 'check', true)), "$id needs exactly one check step.");
            $this->assertNotContains('open', $kinds, "$id is saved on its own page, not on another one.");
            $named = [];
            foreach ($steps as $i => $s) {
                $this->assertContains($s['kind'], SetupRecipes::KINDS, "$id step $i has an unknown kind.");
                if (! in_array($s['kind'], SetupRecipes::COMMON, true)) {
                    $this->assertMatchesRegularExpression('/^[a-z_]+$/', (string) ($s['key'] ?? ''), "$id step $i needs a key for its words.");
                }
                if (isset($s['link'])) {
                    $this->assertStringStartsWith('https://', $s['link'], "$id step $i");
                }
                if (! empty($s['docs'])) {
                    $this->assertStringStartsWith('https://', (string) ($p['docs'] ?? ''), "$id step $i links the guide, but the service has none.");
                }
                if (($s['show'] ?? null) === 'redirect') {
                    $this->assertArrayHasKey('oauth', $p, "$id shows a return address, but it has no sign-in.");
                }
                foreach ($s['fields'] ?? [] as $f) {
                    if ($f === 'secret') {
                        $this->assertNotNull($p['secret'], "$id step $i names a key box, but the service takes no key.");
                    } else {
                        $this->assertContains($f, array_column($p['fields'], 'key'), "$id step $i names the field $f, which the form does not have.");
                    }
                    $named[] = $f;
                }
            }
            // Every value of the form has a note that says where to find it.
            foreach ($p['fields'] as $f) {
                $this->assertContains($f['key'], $named, "$id has no step for the field {$f['key']}.");
            }
            if ($p['secret'] !== null) {
                $this->assertContains('secret', $named, "$id has no step for its key.");
            }
            if (isset($p['oauth'])) {
                $this->assertContains('sign_in', $kinds, "$id signs in at the provider, so it needs a sign-in step.");
                $this->assertContains('redirect', array_column($steps, 'show'), "$id needs a step that shows the return address.");
            }
        }
        foreach (array_keys(SetupRecipes::data()['services']) as $id) {
            $this->assertContains($id, $ids, "The recipe $id has no service.");
        }
    }

    /**
     * Setup flow wave V2 (W-0781, W-0778): every recipe names its part of the Connect step and the
     * help tiles it serves. The server orders the cards by the tiles of S1.5 with the same rule as
     * resources/js/lib/connectCards.js (pinned in tests/js/setupRecipesOrder.test.mjs).
     */
    public function test_every_recipe_names_its_part_and_its_tiles(): void
    {
        foreach (SetupRecipes::data() as $family => $map) {
            foreach ($map as $id => $recipe) {
                $this->assertContains($recipe['page'] ?? null, SetupRecipes::PAGES, "$family.$id has no part.");
                $this->assertIsArray($recipe['tiles'] ?? null, "$family.$id has no tiles.");
                foreach ($recipe['tiles'] as $tile) {
                    $this->assertContains($tile, SetupRecipes::TILES, "$family.$id names an unknown tile.");
                }
            }
        }
        $this->assertTrue(SetupRecipes::service('geocoder')['operator_only'] ?? false);
        $this->assertTrue(SetupRecipes::service('bluesky')['setup_hidden'] ?? false);
        $this->assertTrue(SetupRecipes::node('public_access')['operator_only'] ?? false);
    }

    public function test_the_cards_follow_the_chosen_tiles_and_operator_only_cards_are_for_the_owner(): void
    {
        $none = SetupRecipes::arrange('services', 'token', [], true);
        $this->assertSame([], $none['more']);
        $fileOrder = array_values(array_filter(array_keys(SetupRecipes::data()['services']), function ($id) {
            $r = SetupRecipes::service($id);

            return $r['page'] === 'token' && empty($r['operator_only']) && empty($r['setup_hidden']);
        }));
        $this->assertSame($fileOrder, $none['shown']);

        $films = SetupRecipes::arrange('services', 'token', ['films_music', 'phone_texts'], true);
        $this->assertSame('tmdb', $films['shown'][0]);
        $this->assertContains('n8n', $films['more']);
        $this->assertNotContains('n8n', $films['shown']);

        $owner = SetupRecipes::arrange('services', 'monitoring', [], true);
        $later = SetupRecipes::arrange('services', 'monitoring', [], false);
        $this->assertSame(['zabbix', 'unifi', 'snmp'], $owner['shown']);
        $this->assertSame([], array_merge($later['shown'], $later['more']));
        $this->assertNotContains('geocoder', array_merge(...array_values(SetupRecipes::arrange('services', 'no_account', [], false))));
        $this->assertNotContains('bluesky', array_merge(...array_values(SetupRecipes::arrange('services', 'provider_app', [], true))));
        $this->assertContains('cloudflare', SetupRecipes::arrange('services', 'token', [], false)['more']);

        // The S1.5 answers have one reader, GetToKnow (SetupGetToKnowTest). A box with no step table reads none.
        $this->assertSame(\App\Services\Assistant\GetToKnow::TILES, SetupRecipes::TILES);
        $this->assertSame([], SetupRecipes::tilesOf((string) $this->u->id));
        $this->assertSame([], SetupRecipes::tilesOf(null));
    }

    public function test_a_saved_card_names_its_owner(): void
    {
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => (string) $this->u->id, 'provider' => 'tmdb',
            'config' => json_encode([]), 'created_at' => now(), 'updated_at' => now()]);
        $cards = collect(Integrations::cards((string) $this->u->id, 'Sam', ['tmdb', 'n8n']));
        $saved = $cards->firstWhere('saved', '!=', null);
        $this->assertNotNull($saved);
        $this->assertSame(['id' => (string) $this->u->id, 'name' => 'Sam'], $saved['saved']['owner']);
        $this->assertNull($cards->firstWhere('id', 'n8n')['saved']);
    }

    public function test_every_node_recipe_has_a_check_and_names_real_form_fields(): void
    {
        $node = SetupRecipes::data()['node'];
        $this->assertEqualsCanonicalizing(SetupCheck::NODE, array_keys($node));
        foreach ($node as $id => $recipe) {
            $kinds = array_column($recipe['steps'], 'kind');
            $this->assertSame('need', $kinds[0], $id);
            $this->assertSame('finish', end($kinds), $id);
            $this->assertSame(1, count(array_keys($kinds, 'check', true)), $id);
            $this->assertNotContains('fields', $kinds, "$id is entered on the page that owns it.");
            foreach ($recipe['steps'] as $i => $s) {
                $this->assertContains($s['kind'], SetupRecipes::KINDS, "$id step $i");
                if ($s['kind'] === 'open') {
                    $this->assertStringStartsWith('/', (string) $s['href'], "$id step $i");
                }
                if (! empty($s['fields'])) {
                    $form = SetupRecipes::nodeFormFields((string) ($s['form'] ?? ''));
                    $this->assertNotNull($form, "$id step $i names an unknown form.");
                    foreach ($s['fields'] as $f) {
                        $this->assertContains($f, $form, "$id step $i names the field $f, which the form does not have.");
                    }
                }
            }
        }
        foreach (['imap', 'smtp'] as $type) {
            $this->assertNotNull(\App\Support\CredentialTypes::find($type), "The credential type $type is gone.");
        }
    }

    public function test_every_word_of_every_recipe_exists(): void
    {
        $words = $this->words();
        $missing = [];
        foreach (SetupRecipes::data()['services'] as $id => $recipe) {
            foreach (SetupRecipes::wordKeys($id, $recipe, false) as $k) {
                if (! isset($words[$k]) || trim($words[$k]) === '') {
                    $missing[] = $k;
                }
            }
        }
        foreach (SetupRecipes::data()['node'] as $id => $recipe) {
            foreach (SetupRecipes::wordKeys($id, $recipe, true) as $k) {
                if (! isset($words[$k]) || trim($words[$k]) === '') {
                    $missing[] = $k;
                }
            }
        }
        foreach (SetupCheck::REASONS as $reason) {
            if (! isset($words['srp_reason_'.$reason])) {
                $missing[] = 'srp_reason_'.$reason;
            }
        }
        // The fixed words the page asks for by name.
        preg_match_all("/\\bw\\('([a-z_]+)'/", (string) file_get_contents(resource_path('js/Pages/Personal/ServiceSetup.vue')), $m);
        $this->assertNotEmpty($m[1]);
        foreach (array_unique($m[1]) as $k) {
            if (! isset($words['srp_'.$k])) {
                $missing[] = 'srp_'.$k;
            }
        }
        $this->assertSame([], $missing, 'Missing words in c_personal.json.');
        foreach ($words as $k => $v) {
            if (str_starts_with($k, 'srp_')) {
                $this->assertStringNotContainsString("\u{2014}", $v, $k);
            }
        }
    }

    public function test_the_check_step_says_what_failed_and_then_that_it_works(): void
    {
        Http::fake(['http://ha.example.test:8123/*' => Http::sequence()->push(['message' => 'no'], 401)->push(['message' => 'API running.'], 200)]);
        // Nothing saved yet.
        $this->postJson('/connections/services/home_assistant/setup/check')->assertOk()->assertJson(['ok' => false, 'reason' => 'not_saved']);

        $this->putJson('/connections/services/home_assistant', ['config' => ['base_url' => 'http://ha.example.test:8123'], 'secret_value' => 'ha-token-one'])->assertNoContent();
        $this->postJson('/connections/services/home_assistant/setup/check')->assertOk()->assertJson(['ok' => false, 'reason' => 'refused']);
        $this->assertSame('failed', DB::table('user_integrations')->where('provider', 'home_assistant')->value('last_status'));

        $out = $this->postJson('/connections/services/home_assistant/setup/check')->assertOk()->assertJson(['ok' => true, 'reason' => 'ok']);
        $this->assertStringNotContainsString('ha-token-one', $out->getContent());
        $this->assertSame('ok', DB::table('user_integrations')->where('provider', 'home_assistant')->value('last_status'));

        // A service that does not answer.
        Http::fake(['http://n8n.example.test:5678/*' => fn () => throw new ConnectionException('down')]);
        $this->putJson('/connections/services/n8n', ['config' => ['base_url' => 'http://n8n.example.test:5678'], 'secret_value' => 'n8n-key'])->assertNoContent();
        $this->postJson('/connections/services/n8n/setup/check')->assertOk()->assertJson(['ok' => false, 'reason' => 'unreachable']);
    }

    public function test_the_reasons_are_read_from_the_test_sentence(): void
    {
        $this->assertSame('not_found', SetupCheck::classify(false, 'The service answered with 404.'));
        $this->assertSame('server', SetupCheck::classify(false, 'The endpoint answered with 503.'));
        $this->assertSame('refused', SetupCheck::classify(false, 'Zabbix refused the token or the address.'));
        $this->assertSame('sign_in', SetupCheck::classify(false, 'No account is connected, or the provider ended the connection. Use Connect account.'));
        $this->assertSame('address', SetupCheck::classify(false, 'The endpoint address is not allowed.'));
        $this->assertSame('folder', SetupCheck::classify(false, 'That folder is not readable by the app.'));
        $this->assertSame('ok', SetupCheck::classify(true, 'Connected.'));
    }

    public function test_every_service_opens_its_guided_setup_page(): void
    {
        $this->get('/connections/services/telegram/setup')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Personal/ServiceSetup')
            ->where('family', 'service')->where('recipe', 'telegram')->where('provider.key', 'telegram'));
        $this->get('/connections/services/google/setup')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Personal/ServiceSetup')
            ->where('provider.redirect_uri', \App\Services\Integrations\OAuthAccounts::redirectUri('google')));
        $this->get('/connections/services/no_such/setup')->assertNotFound();
        $this->get('/connections/setup/web_push')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Personal/ServiceSetup')
            ->where('family', 'node')->where('recipe', 'web_push')->where('operator', false));
        $this->get('/connections/setup/no_such')->assertNotFound();
        $this->postJson('/connections/setup/no_such/check')->assertNotFound();
    }

    /**
     * Work row W-0527: the walk of every wizard with a test service in the place of the outside one.
     * Every listed service opens its wizard. Every service that takes a key and is checked over HTTP is
     * saved with a made-up key and checked against the test service: the check says it works, and the
     * call carried the key. No wizard handles the key value: the page, the save and the check never send
     * it back, and the stored row holds it sealed.
     */
    public function test_every_wizard_opens_and_a_key_service_is_checked_while_no_page_carries_the_key(): void
    {
        $seen = [];
        Http::fake(function (\Illuminate\Http\Client\Request $r) use (&$seen) {
            $auth = (string) ($r->header('Authorization')[0] ?? '');
            $basic = str_starts_with($auth, 'Basic ') ? (string) base64_decode(substr($auth, 6)) : '';
            $seen[] = $r->url().' '.json_encode($r->headers()).' '.$r->body().' '.$basic;

            if (str_contains($r->url(), 'trepstar.com')) {
                // W-1050: TrepStar answers in XML. 300 says that it knows the key and not the order.
                return Http::response('<Response><Status1><ErrorNum>300</ErrorNum><Invoice>'.($r['Invoice'] ?? '').'</Invoice></Status1></Response>');
            }

            return Http::response(['ok' => true, 'result' => ['id' => 1], 'data' => [], 'message' => 'API running.', 'accessJwt' => 'session-of-the-test-service', 'refreshJwt' => 'r', 'access_token' => 'session-of-the-test-service', 'expires_in' => 3600, 'did' => 'did:example:1', 'handle' => 'a.example.test'], 200,
                // A service that is signed in to with an account gives its session as a cookie.
                str_contains($r->url(), '/login') ? ['Set-Cookie' => 'session=session-of-the-test-service; Path=/'] : []);
        });
        $listed = array_merge(Integrations::catalog(), ConnectorTemplates::all());
        $opened = 0;
        $checked = [];
        $notCalled = [];
        foreach ($listed as $p) {
            $id = (string) $p['id'];
            $page = $this->get("/connections/services/$id/setup")->assertOk()->assertInertia(fn (Assert $a) => $a->component('Personal/ServiceSetup')
                ->where('family', 'service')->where('recipe', $id)->where('provider.saved', null));
            $opened++;
            if ($p['secret'] === null || isset($p['oauth'])) {
                continue;
            }
            $key = 'wizard-key-'.$id.'-'.Str::lower(Str::random(12));
            if (($p['auth']['type'] ?? '') === 'path' && (string) ($p['api'] ?? '') === '{secret}') {
                // The key of this service is its whole address (a webhook address).
                $key = 'https://'.str_replace('_', '-', $id).'.example.test/hooks/'.Str::lower(Str::random(12));
            }
            $config = [];
            foreach ($p['fields'] as $f) {
                $host = str_replace('_', '-', $id).'.example.test';
                $config[$f['key']] = match (true) {
                    in_array($f['key'], ['base_url', 'endpoint'], true) || str_contains((string) $f['key'], 'url') => 'http://'.$host,
                    $f['key'] === 'host' => $host,
                    $f['key'] === 'port' => '8080',
                    $f['key'] === 'server' => 'rtmps://'.$host.'/app', // W-0543: the check reads the form of a stream address
                    default => 'x1',
                };
            }
            $save = $this->putJson("/connections/services/$id", ['config' => $config, 'secret_value' => $key]);
            $this->assertContains($save->status(), [200, 204], "$id: ".$save->getContent());
            $this->assertStringNotContainsString($key, (string) $save->getContent(), $id);
            // The limit of checks a minute is not the subject here: each service starts with a fresh count.
            Cache::flush();
            $before = count($seen);
            if (($p['reach'] ?? '') === 'snmp') {
                // A device read over SNMP is checked over its own UDP port, not over HTTP: no test service stands in for it here.
                $notCalled[] = $id;

                continue;
            }
            if (($p['protocol'] ?? '') === 'ssap') {
                // A television is checked over its own socket, not over HTTP: no test service stands in for it here
                // (ConnectorTemplatesTest::test_a_television_pairs_once_keeps_its_key_and_takes_spoken_commands covers it).
                $notCalled[] = $id;

                continue;
            }
            $check = $this->postJson("/connections/services/$id/setup/check")->assertOk();
            $this->assertStringNotContainsString($key, (string) $check->getContent(), $id);
            $this->assertContains($check->json('reason'), SetupCheck::REASONS, $id);
            // The page of the saved service names the stored row by its id, never by its value.
            $again = $this->get("/connections/services/$id/setup")->assertOk();
            $this->assertStringNotContainsString($key, (string) $again->getContent(), $id);
            $row = DB::table('user_integrations')->where('user_id', $this->u->id)->where('provider', $id)->first();
            $this->assertNotNull($row->secret_id, $id);
            $this->assertStringNotContainsString($key, (string) $row->config, $id);
            $this->assertStringNotContainsString($key, (string) DB::table('user_secrets')->where('id', $row->secret_id)->value('ciphertext'), $id);
            if (count($seen) > $before) {
                // The test service was called. The check works, and the call carried the key.
                $this->assertTrue($check->json('ok'), "$id: ".$check->getContent());
                $this->assertStringContainsString($key, implode("\n", array_slice($seen, $before)), "$id: the check did not carry the key");
                $checked[] = $id;
            } else {
                // A service with no test call (a stream target, a service reached from the browser) says so, and is saved.
                $this->assertTrue($check->json('ok'), "$id: ".$check->getContent());
                $this->assertStringContainsString('Saved.', (string) $check->json('message'), $id);
                $notCalled[] = $id;
            }
        }
        $this->assertSame(count($listed), $opened);
        sort($checked);
        sort($notCalled);
        $this->assertSame(self::W0527_CHECKED, $checked, 'checked: '.json_encode($checked).' not called: '.json_encode($notCalled));
        $this->assertSame(self::W0527_NOT_CALLED, $notCalled);
    }

    /**
     * Work row W-0527: each outside service on the page Tools to add opens a short wizard. The list is
     * NodeCatalog::externalConnections; the row names Google, Microsoft, Twilio, Alexa, Telegram,
     * WhatsApp Business, Cloudflare and the cloud model providers.
     */
    public function test_every_outside_service_on_tools_to_add_opens_its_wizard(): void
    {
        $listed = \App\Support\NodeCatalog::externalConnections();
        $this->assertSame(['google', 'microsoft', 'twilio', 'alexa', 'telegram', 'whatsapp', 'cloudflare', 'cloud_models'], array_column($listed, 'id'));
        $words = $this->words();
        $opened = 0;
        foreach ($listed as $e) {
            $this->assertNotEmpty($e['setups'] ?? [], "{$e['id']} opens no wizard.");
            foreach ($e['setups'] as $setup) {
                $this->assertArrayHasKey('bnd_external_'.$setup['label'], $words, "{$e['id']}: the link has no word.");
                $page = $this->get($setup['href'])->assertOk()->assertInertia(fn (Assert $p) => $p->component('Personal/ServiceSetup')->etc());
                $recipe = str_starts_with($setup['href'], '/connections/setup/')
                    ? SetupRecipes::node((string) $page->viewData('page')['props']['recipe'])
                    : SetupRecipes::service((string) $page->viewData('page')['props']['recipe']);
                $kinds = array_column($recipe['steps'], 'kind');
                $this->assertSame('need', $kinds[0], $setup['href']);
                $this->assertContains('check', $kinds, "{$setup['href']} has no check that confirms the connection.");
                $opened++;
            }
        }
        $this->assertSame(9, $opened, 'Twilio opens two wizards: texts and phone calls.');
        // The page Tools to add carries the links.
        $this->assertSame('/connections/setup/alexa', collect($listed)->firstWhere('id', 'alexa')['setups'][0]['href']);
        $vue = (string) file_get_contents(resource_path('js/Pages/Node/Bundles.vue'));
        $this->assertStringContainsString('v-for="(s, i) in e.setups"', $vue);
        $this->assertStringContainsString(':href="s.href"', $vue);
    }

    /**
     * Work row W-0527, Alexa: the wizard prepares the steps, the key is made on the page Apps and devices,
     * and the check confirms the connection only when the skill called this box with that key. The wizard
     * and its check never carry the key.
     */
    public function test_the_alexa_wizard_confirms_a_key_that_the_skill_used_and_never_carries_the_key(): void
    {
        $recipe = SetupRecipes::node('alexa');
        $this->assertSame(['need', 'open', 'read', 'check', 'finish'], array_column($recipe['steps'], 'kind'));
        $this->assertSame('/settings/interfaces', $recipe['steps'][1]['href']);
        $this->assertNotContains('fields', array_column($recipe['steps'], 'kind'), 'The wizard has no box for a key.');
        $this->assertContains('assistant:alexa', \App\Support\ApiKeys::SCOPES);

        // No key yet.
        $this->postJson('/connections/setup/alexa/check')->assertOk()->assertJson(['ok' => false, 'reason' => 'no_key']);
        // A key of another permission does not count. A key of another person does not count.
        \App\Support\ApiKeys::issue((string) $this->u->id, 'Notes tool', ['notes:read']);
        $other = (string) Str::uuid();
        DB::table('users')->insert(['id' => $other, 'name' => 'b', 'email' => 'b@example.test', 'password' => Hash::make(Str::random(12)), 'created_at' => now(), 'updated_at' => now()]);
        $theirs = \App\Support\ApiKeys::issue($other, 'Their skill', ['assistant:alexa']);
        DB::table('api_keys')->where('id', $theirs['id'])->update(['last_used_at' => now()]);
        $this->postJson('/connections/setup/alexa/check')->assertOk()->assertJson(['ok' => false, 'reason' => 'no_key']);
        // The key exists and the skill never called.
        $mine = \App\Support\ApiKeys::issue((string) $this->u->id, 'My skill', ['assistant:alexa']);
        $waiting = $this->postJson('/connections/setup/alexa/check')->assertOk()->assertJson(['ok' => false, 'reason' => 'not_called']);
        // The skill called: the key door wrote the time of the last use.
        DB::table('api_keys')->where('id', $mine['id'])->update(['last_used_at' => now()]);
        $ok = $this->postJson('/connections/setup/alexa/check')->assertOk()->assertJson(['ok' => true, 'reason' => 'ok']);
        // A key that was taken back does not count.
        DB::table('api_keys')->where('id', $mine['id'])->update(['revoked_at' => now()]);
        $this->postJson('/connections/setup/alexa/check')->assertOk()->assertJson(['ok' => false, 'reason' => 'no_key']);

        // No answer and no page carries the key or its stored hash.
        $page = $this->get('/connections/setup/alexa')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Personal/ServiceSetup')
            ->where('family', 'node')->where('recipe', 'alexa')->where('secrets', []));
        foreach ([$waiting->getContent(), $ok->getContent(), json_encode($page->viewData('page')['props'])] as $text) {
            $this->assertStringNotContainsString($mine['key'], (string) $text);
            $this->assertStringNotContainsString(hash('sha256', $mine['key']), (string) $text);
            $this->assertStringNotContainsString(substr($mine['key'], 0, 8), (string) $text);
        }
        foreach (['no_key', 'not_called'] as $reason) {
            $this->assertContains($reason, SetupCheck::REASONS);
            $this->assertArrayHasKey('srp_reason_'.$reason, $this->words());
        }
    }

    public function test_node_checks_answer_in_plain_reasons(): void
    {
        // The tunnel check is the operator's.
        $this->postJson('/connections/setup/public_access/check')->assertOk()->assertJson(['ok' => false, 'reason' => 'operator_only']);
        // No device gets notifications in this fixture.
        $this->postJson('/connections/setup/web_push/check')->assertOk()->assertJson(['ok' => false, 'reason' => 'no_device']);
        // The chat server answers its versions.
        config(['matrix.synapse_url' => 'http://matrix.example.test:8008']);
        Http::fake(['http://matrix.example.test:8008/*' => Http::response(['versions' => ['v1.11']])]);
        $this->postJson('/connections/setup/chat_server/check')->assertOk()->assertJson(['ok' => true, 'reason' => 'ok']);
        // A mailbox check needs a stored mailbox credential.
        $this->postJson('/connections/setup/mail_imap/check')->assertOk()->assertJson(['ok' => false, 'reason' => 'no_credential']);
    }

    /** A scripted mail server line: it answers in order and records what the node sent. */
    private function line(array $replies): MailLine
    {
        return new class($replies) implements MailLine
        {
            public array $sent = [];

            public bool $tls = false;

            public function __construct(private array $replies) {}

            public function send(string $line): void
            {
                $this->sent[] = $line;
            }

            public function read(): ?string
            {
                return array_shift($this->replies);
            }

            public function startTls(): bool
            {
                return $this->tls = true;
            }

            public function close(): void {}
        };
    }

    private function mailbox(string $type, string $port): string
    {
        $this->postJson('/connections/secrets', ['name' => 'Mailbox '.$type.$port, 'type' => $type, 'value' => 'mail-pass-1',
            'details' => ['host' => 'mail.example.test', 'port' => $port, 'username' => 'a@example.test']])->assertCreated();

        return (string) DB::table('user_secrets')->where('name', 'Mailbox '.$type.$port)->value('id');
    }

    public function test_a_mailbox_guide_saves_its_own_values_and_a_new_server_needs_the_password_again(): void
    {
        $guide = fn (string $q = '') => $this->get('/connections/setup/mail_imap'.$q)->assertOk()->viewData('page')['props']['guide'];
        $g = $guide();
        $this->assertSame(['mailbox', false, ['host', 'port', 'username', 'secret']], [$g['kind'], $g['saved'], array_column($g['fields'], 'key')]);
        $put = fn (array $d) => $this->putJson('/connections/setup/mail_imap', $d);
        $config = ['host' => 'mail.example.test', 'port' => '993', 'username' => 'a@example.test'];
        $put(['config' => $config])->assertStatus(422);
        $put(['config' => ['port' => '99999'] + $config, 'secret_value' => 'mail-pass-1'])->assertStatus(422);
        $id = $put(['config' => $config, 'secret_value' => 'mail-pass-1'])->assertOk()->json('id');
        $this->assertSame('a@example.test · IMAP', DB::table('user_secrets')->where('id', $id)->value('name'));

        $g = $guide('?mailbox='.$id);
        $this->assertSame([true, $id, 'mail.example.test'], [$g['saved'], $g['secret_id'], $g['fields'][0]['value']]);
        $this->assertStringNotContainsString('mail-pass-1', json_encode($g));
        $this->assertFalse($guide('?mailbox='.Str::uuid())['saved'], 'an unknown mailbox starts a new one');

        // Another port or user name keeps the password. Another server does not get it.
        $this->assertSame($id, $put(['config' => ['port' => '143', 'username' => 'b@example.test'] + $config, 'secret_id' => $id])->assertOk()->json('id'));
        $this->assertSame('b@example.test · IMAP', DB::table('user_secrets')->where('id', $id)->value('name'));
        $put(['config' => ['host' => 'other.example.test'] + $config, 'secret_id' => $id])->assertStatus(422);
        $this->assertSame($id, $put(['config' => ['host' => 'other.example.test'] + $config, 'secret_id' => $id, 'secret_value' => 'mail-pass-2'])->assertOk()->json('id'));
        $this->assertSame(1, DB::table('user_secrets')->where('credential_type', 'imap')->count());

        // The same user name on a second server is a second mailbox. The first password stays.
        $sealed = DB::table('user_secrets')->where('id', $id)->value('ciphertext');
        $new = ['host' => 'second.example.test', 'username' => 'a@example.test'] + $config;
        $second = $put(['config' => $new, 'secret_value' => 'mail-pass-3'])->assertOk()->json('id');
        $this->assertNotSame($id, $second);
        $this->assertSame('a@example.test · second.example.test · IMAP', DB::table('user_secrets')->where('id', $second)->value('name'));
        $this->assertSame($sealed, DB::table('user_secrets')->where('id', $id)->value('ciphertext'));
        $this->assertSame($second, $put(['config' => $new, 'secret_value' => 'mail-pass-4'])->assertOk()->json('id'), 'the same mailbox again gets the new password');
        DB::table('user_secrets')->where('id', $second)->delete();

        // The stored password of another person is not changed and not shown.
        $other = (string) Str::uuid();
        DB::table('users')->insert(['id' => $other, 'name' => 'b', 'email' => 'b@example.test', 'password' => Hash::make(Str::random(12)), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('user_secrets')->where('id', $id)->update(['user_id' => $other, 'owner_id' => $other]);
        $this->assertFalse($guide('?mailbox='.$id)['saved']);
        $put(['config' => $config, 'secret_id' => $id])->assertStatus(422);
        $this->putJson('/connections/setup/web_push', ['config' => []])->assertStatus(405);

        // A refused test says what to do.
        $mine = $this->mailbox('imap', '993');
        $this->app->instance(MailServerCheck::class, new MailServerCheck(fn () => $this->line(['* OK ready', 'a1 NO wrong password'])));
        $this->assertNotEmpty($this->postJson('/connections/setup/mail_imap/check', ['secret_id' => $mine])->assertOk()->json('fix'));
    }

    public function test_a_mailbox_check_signs_in_once_and_never_sends_a_password_on_an_open_line(): void
    {
        $imap = $this->mailbox('imap', '993');
        $this->get('/connections/setup/mail_imap')->assertOk()->assertInertia(fn (Assert $p) => $p->where('mailboxes.0.id', $imap));

        $good = $this->line(['* OK ready', '* CAPABILITY IMAP4rev1', 'a1 OK signed in']);
        $this->app->instance(MailServerCheck::class, new MailServerCheck(fn (string $h, int $p, bool $tls) => $h === 'mail.example.test' && $p === 993 && $tls ? $good : null));
        $out = $this->postJson('/connections/setup/mail_imap/check', ['secret_id' => $imap])->assertOk()->assertJson(['ok' => true, 'reason' => 'ok']);
        $this->assertStringNotContainsString('mail-pass-1', $out->getContent());
        $this->assertSame('a1 LOGIN "a@example.test" "mail-pass-1"', $good->sent[0]);
        $this->assertSame('a2 LOGOUT', $good->sent[1]);

        $bad = $this->line(['* OK ready', 'a1 NO wrong password']);
        $this->app->instance(MailServerCheck::class, new MailServerCheck(fn () => $bad));
        $this->postJson('/connections/setup/mail_imap/check', ['secret_id' => $imap])->assertOk()->assertJson(['ok' => false, 'reason' => 'refused']);

        // A sending mailbox on a plain port whose server offers no STARTTLS: the password is never sent.
        $smtp = $this->mailbox('smtp', '587');
        $plain = $this->line(['220 mail ready', '250-mail.example.test', '250 AUTH PLAIN']);
        $this->app->instance(MailServerCheck::class, new MailServerCheck(fn () => $plain));
        $this->postJson('/connections/setup/mail_smtp/check', ['secret_id' => $smtp])->assertOk()->assertJson(['ok' => false, 'reason' => 'no_tls']);
        $this->assertSame([], preg_grep('/^AUTH/', $plain->sent));

        // The same server with STARTTLS: the line is protected first, then the sign-in passes.
        $starttls = $this->line(['220 mail ready', '250-mail.example.test', '250 STARTTLS', '220 go ahead', '250-mail.example.test', '250 AUTH PLAIN', '235 accepted']);
        $this->app->instance(MailServerCheck::class, new MailServerCheck(fn () => $starttls));
        $this->postJson('/connections/setup/mail_smtp/check', ['secret_id' => $smtp])->assertOk()->assertJson(['ok' => true, 'reason' => 'ok']);
        $this->assertTrue($starttls->tls);
        $this->assertSame('AUTH PLAIN '.base64_encode("\0a@example.test\0mail-pass-1"), $starttls->sent[3]);

        // A reading credential is not a sending one.
        $this->postJson('/connections/setup/mail_smtp/check', ['secret_id' => $imap])->assertOk()->assertJson(['ok' => false, 'reason' => 'no_credential']);
    }
}
