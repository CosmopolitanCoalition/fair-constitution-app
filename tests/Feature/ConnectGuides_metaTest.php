<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Integrations\ConnectorTemplates;
use App\Services\Integrations\Integrations;
use App\Services\Outside\ChannelSend;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Wave S, lane meta: the guide data of Facebook Pages, Facebook Live, Instagram, Threads and WhatsApp in
 * resources/guides/connect. The schema is checked here, so the files stand on their own. No call leaves the
 * test: every answer of Meta is made up.
 */
class ConnectGuides_metaTest extends TestCase
{
    private const SERVICES = ['facebook', 'facebook_key', 'instagram', 'threads', 'whatsapp'];

    /** Links that the walk-through document does not hold. Each was opened and read on 2026-12-23. */
    private const CONFIRMED = [
        'https://developers.facebook.com/apps/creation/', // named by Meta's own page "Create an app"; it opens after a sign-in
        'https://developers.facebook.com/documentation/development/build-and-test/app-modes',
        'https://developers.facebook.com/documentation/business-messaging/whatsapp/access-tokens',
        'https://developers.facebook.com/documentation/business-messaging/whatsapp/business-phone-numbers/phone-numbers',
    ];

    /** @return array<string, mixed> */
    private function guide(string $id): array
    {
        $g = json_decode((string) file_get_contents(resource_path("guides/connect/$id.json")), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($g, $id);

        return $g;
    }

    /** @return list<string> every text of a guide that a person reads */
    private function texts(array $g): array
    {
        return array_values(array_filter([
            ...$g['need'], ...array_column($g['provider_steps'], 'text'), ...array_column($g['provider_steps'], 'link_label'),
            ...array_column($g['fields'], 'label'), ...array_column($g['fields'], 'where'),
            ...array_column($g['choose'], 'prompt'), ...array_column($g['choose'], 'fallback_where'),
            $g['test']['ok'], ...array_column($g['test']['errors'], 'say'),
            ...$g['done'], ...array_column($g['done_links'], 'text'), $g['organization']['note'],
        ], fn ($t) => $t !== null));
    }

    /** @return list<string> */
    private function links(array $g): array
    {
        return array_values(array_filter([...array_column($g['provider_steps'], 'link'), ...array_column($g['fields'], 'link'), ...array_column($g['choose'], 'fallback_link')]));
    }

    public function test_every_guide_has_every_part_and_nothing_else(): void
    {
        foreach (self::SERVICES as $id) {
            $g = $this->guide($id);
            $this->assertSame(['service', 'need', 'provider_steps', 'fields', 'choose', 'test', 'done', 'done_links', 'organization'], array_keys($g), $id);
            $this->assertSame($id, $g['service']);
            foreach (['need', 'provider_steps', 'fields', 'done', 'done_links'] as $part) {
                $this->assertNotEmpty($g[$part], "$id.$part");
            }
            foreach ($g['provider_steps'] as $i => $s) {
                $this->assertSame(['text', 'link', 'link_label', 'copy'], array_keys($s), "$id step $i");
                $this->assertSame($s['link'] === null, $s['link_label'] === null, "$id step $i: a link and its button text go together.");
            }
            foreach ($g['fields'] as $k => $f) {
                $this->assertSame(['label', 'where', 'link'], array_keys($f), "$id.$k");
            }
            foreach ($g['choose'] as $c) {
                $this->assertSame(['field', 'action', 'id', 'name', 'prompt', 'fallback_where', 'fallback_link'], array_values(array_diff(array_keys($c), ['optional', 'only'])), $id);
            }
            $this->assertSame(['ok', 'errors'], array_keys($g['test']), $id);
            $this->assertNotEmpty($g['test']['errors'], $id);
            foreach ($g['test']['errors'] as $e) {
                $this->assertSame(['match', 'say'], array_keys($e), $id);
                $this->assertTrue(ctype_digit($e['match']) || strlen($e['match']) > 4, "$id: a short match fits other errors too.");
            }
            $this->assertSame(['offered', 'note'], array_keys($g['organization']), $id);
            $this->assertIsBool($g['organization']['offered'], $id);
        }
        $this->assertFalse($this->guide('whatsapp')['organization']['offered']);
    }

    public function test_every_field_and_every_action_is_one_the_connector_has(): void
    {
        foreach (self::SERVICES as $id) {
            $g = $this->guide($id);
            $t = ConnectorTemplates::find($id);
            $this->assertNotNull($t, $id);
            $form = array_column($t['fields'], 'key');
            $asked = array_keys($g['fields']);
            $this->assertSame([], array_values(array_diff($asked, [...$form, 'secret'])), "$id names a field the connector does not have.");
            $this->assertContains('secret', $asked, $id);
            // Every setting of the connector is typed in or chosen from a list, never both.
            $chosen = array_column($g['choose'], 'field');
            $this->assertEqualsCanonicalizing([...$form, 'secret'], [...$asked, ...$chosen], $id);
            foreach ($g['choose'] as $c) {
                $action = collect($t['actions'])->firstWhere('id', $c['action']);
                $this->assertNotNull($action, "$id.{$c['action']}");
                $this->assertSame('GET', $action['method'], "$id.{$c['action']} only reads.");
                $this->assertArrayNotHasKey('internal', $action, $id);
                $this->assertSame([], array_filter($action['params'] ?? [], fn ($p) => ! empty($p['required'])), "$id.{$c['action']} asks the person for nothing.");
            }
            // The permissions and the return address are copied exactly where a sign-in exists.
            $copies = array_values(array_filter(array_column($g['provider_steps'], 'copy')));
            $this->assertSame(isset($t['oauth']) ? ['scopes', 'redirect_uri'] : [], $copies, $id);
            // Each permission of the sign-in is named in the steps at the provider.
            $steps = implode(' ', array_column($g['provider_steps'], 'text'));
            foreach (array_filter(explode(',', (string) ($t['oauth']['scopes'] ?? ''))) as $scope) {
                $this->assertMatchesRegularExpression('/\b'.$scope.'\b/', $steps, "$id does not name the permission $scope.");
            }
        }
    }

    public function test_every_link_is_https_and_confirmed_and_every_page_of_the_box_exists(): void
    {
        $doc = (string) file_get_contents(base_path('docs/operations/CONNECTION_WALKTHROUGHS.md'));
        foreach (self::SERVICES as $id) {
            $g = $this->guide($id);
            foreach ([...$this->links($g), ConnectorTemplates::find($id)['docs']] as $link) {
                $this->assertStringStartsWith('https://', $link, $id);
                $held = preg_match('#'.preg_quote($link, '#').'(?=[\s)`"|,;]|$)#m', $doc) === 1;
                $this->assertTrue($held || in_array($link, self::CONFIRMED, true), "$id: $link is not confirmed.");
            }
            foreach ($g['done_links'] as $l) {
                $this->assertStringStartsWith('/', $l['href'], $id);
                $route = Route::getRoutes()->match(\Illuminate\Http\Request::create($l['href']));
                $this->assertFalse($route->isFallback, "$id: {$l['href']}");
            }
        }
    }

    public function test_every_text_has_an_english_entry_and_plain_words(): void
    {
        $en = json_decode((string) file_get_contents(base_path('lang/en.json')), true);
        foreach (self::SERVICES as $id) {
            foreach ($this->texts($this->guide($id)) as $text) {
                $this->assertArrayHasKey($text, $en, "$id: add the text to lang/en.json.");
                $this->assertDoesNotMatchRegularExpression('/[\x{2013}\x{2014}]/u', $text, $id);
                $this->assertDoesNotMatchRegularExpression('/client id|client secret/i', $text, "$id uses the names of Meta.");
                foreach (preg_split('/(?<=[.?!])\s+/', $text) as $sentence) {
                    $this->assertLessThanOrEqual(25, str_word_count($sentence), "$id: $sentence");
                }
            }
        }
        foreach (self::SERVICES as $id) {
            $this->assertStringNotContainsString("'Pages I manage'", (string) json_encode(ConnectorTemplates::find($id), JSON_UNESCAPED_SLASHES), $id);
        }
    }

    public function test_the_lists_give_the_id_and_the_name_of_each_thing(): void
    {
        $this->person();
        $client = \Mockery::mock(Integrations::class)->makePartial();
        $client->shouldReceive('client')->andReturnUsing(fn () => Http::baseUrl('https://graph.facebook.com/v21.0')->withToken('made-up-token'));
        $this->app->instance(Integrations::class, $client);
        Http::fake(function ($r) {
            $fields = urldecode($r->url());

            return str_contains($fields, 'instagram_business_account')
                ? Http::response(['data' => [['id' => '10', 'name' => 'Garden Page'], ['id' => '11', 'name' => 'Seed Page', 'instagram_business_account' => ['id' => '1789', 'username' => 'seed.example']]]])
                : Http::response(['data' => [['id' => '10', 'name' => 'Garden Page'], ['id' => '11', 'name' => 'Seed Page']]]);
        });
        $want = ['facebook' => [['10', '11'], ['Garden Page', 'Seed Page']], 'instagram' => [[null, '1789'], [null, 'seed.example']]];
        foreach ($want as $id => [$ids, $names]) {
            $c = $this->guide($id)['choose'][0];
            $t = ConnectorTemplates::find($id);
            $call = ConnectorTemplates::call($t, $c['action'], [], []);
            $this->assertIsArray($call);
            $answer = ConnectorTemplates::send($client->client('u', $id), $call)->json();
            // One row for each Page. A Page with no Instagram account gives an empty id, so the guide leaves it out.
            $this->assertSame($ids, data_get($answer, $c['id']), $id);
            $this->assertSame($names, data_get($answer, $c['name']), $id);
        }
        // The nested fields reach Meta: the client does not take the braces as its own.
        Http::assertSent(fn ($r) => str_contains(urldecode($r->url()), 'fields=name,instagram_business_account{id,username}&limit=100'));
    }

    public function test_the_guides_say_how_to_publish_the_app_and_to_register_a_number(): void
    {
        // Meta shows what an unpublished app makes only to the people with a role in the app.
        foreach (['facebook', 'instagram', 'threads'] as $id) {
            $g = $this->guide($id);
            $steps = implode("\n", array_column($g['provider_steps'], 'text'));
            $this->assertStringContainsString('choose "Publish"', $steps, $id);
            $this->assertStringContainsString('privacy policy', implode(' ', $g['need']), $id);
            // A person who stops the sign-in at Meta gets a reason. These are the words Meta sends back.
            $said = $id === 'threads' ? 'The user denied your request' : 'Permissions error.';
            $this->assertNotEmpty(array_filter($g['test']['errors'], fn ($e) => mb_stripos($said, $e['match']) !== false), $id);
        }
        // The test number of Meta sends only to a number under "To". A number of the person is registered with the action.
        $g = $this->guide('whatsapp');
        $this->assertStringContainsString('under "To"', implode("\n", array_column($g['provider_steps'], 'text')));
        $t = ConnectorTemplates::find('whatsapp');
        $this->assertStringContainsString((string) collect($t['actions'])->firstWhere('id', 'register')['name'], implode(' ', $g['done']));
        $this->assertIsString(ConnectorTemplates::call($t, 'register', ['phone_number_id' => '100200300'], []), 'The PIN is required.');

        $this->actingAs($this->person());
        $this->putJson('/connections/services/whatsapp', ['config' => ['phone_number_id' => '100200300'], 'secret_value' => 'made-up-token'])->assertNoContent();
        Http::fake(['https://graph.facebook.com/*' => Http::response(['success' => true])]);
        $this->postJson('/connections/services/whatsapp/run/register', ['params' => ['pin' => '012345']])->assertOk()->assertJsonPath('ok', true);
        Http::assertSent(fn ($r) => $r->method() === 'POST' && $r->url() === 'https://graph.facebook.com/v21.0/100200300/register'
            && $r->data() === ['messaging_product' => 'whatsapp', 'pin' => '012345']);
    }

    public function test_a_refused_whatsapp_message_says_why(): void
    {
        $u = $this->person();
        $this->actingAs($u);
        $this->putJson('/connections/services/whatsapp', ['config' => ['phone_number_id' => '100200300'], 'secret_value' => 'made-up-token'])->assertNoContent();
        $codes = [131047 => '24 hours', 131030 => 'test number', 133010 => 'not registered', 190 => 'token of WhatsApp ended', 131005 => 'lacks a permission', 999 => 'refused the message'];
        $answers = Http::sequence();
        foreach (array_keys($codes) as $code) {
            $answers->push(['error' => ['code' => $code, 'message' => 'made up']], 400);
        }
        Http::fake(['https://graph.facebook.com/*' => $answers]);
        foreach ($codes as $code => $words) {
            $out = app(ChannelSend::class)->run((string) $u->id, ['channel' => 'whatsapp', 'to' => '+15550100123', 'text' => 'Hi']);
            $this->assertStringContainsString($words, $out['text'], (string) $code);
            $this->assertStringContainsString('Nothing was sent', $out['text'], (string) $code);
            $this->assertStringNotContainsString('made-up-token', $out['text']);
            $this->assertSame([], $out['data']);
        }
    }

    private function person(): User
    {
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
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
        Cache::flush();
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'a', 'email' => 'a@example.test', 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }
}
