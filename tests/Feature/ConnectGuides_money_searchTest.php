<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Integrations\ConnectorTemplates;
use App\Services\Integrations\Integrations;
use App\Services\Integrations\SetupCheck;
use App\Services\Payments\PaymentAccounts;
use App\Services\Payments\Providers\PaymentProviders;
use App\Services\Payments\Providers\PayPalProvider;
use App\Services\Payments\Providers\StripeProvider;
use App\Services\Sites\GoogleSearchFigures;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\CatalogueValue;
use Tests\TestCase;

/**
 * Lane money-search: the connect guides of Stripe, PayPal, Google Search Console and site analytics,
 * and the checks that these guides name. The schema of a guide file is read here from the design, so
 * this test does not need the loader. Runs on the sqlite fixture connection. No provider is called.
 */
class ConnectGuides_money_searchTest extends TestCase
{
    private const SERVICES = ['stripe', 'paypal', 'search_console', 'site_analytics'];

    /** Made-up values. They have the form of a key and open nothing. */
    private const KEY = 'sk_test_madeup0000';

    private const SIGNING = 'whsec_MadeUpSigningValueBBBB';

    private User $u;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_18_100000_create_item_audiences', '2026_12_31_120000_create_payment_connections',
            '2027_01_31_120000_payment_account_notice_time'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
        Http::preventStrayRequests();
        $this->u = $this->person('ann@example.test');
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function guide(string $id): array
    {
        return json_decode((string) file_get_contents(resource_path("guides/connect/$id.json")), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return list<string> every text of a guide that a person reads */
    private function texts(array $g): array
    {
        $out = array_merge($g['need'], $g['done'], [$g['test']['ok']], array_column($g['test']['errors'], 'say'), array_column($g['done_links'], 'text'),
            array_column($g['provider_steps'], 'text'), array_column($g['provider_steps'], 'link_label'), array_column($g['choose'], 'prompt'), array_column($g['choose'], 'fallback_where'),
            [$g['organization']['note']]);
        foreach ($g['fields'] as $f) {
            array_push($out, $f['label'], $f['where']);
        }

        return array_values(array_filter($out, fn ($t) => $t !== null));
    }

    /** @return list<string> */
    private function links(array $g): array
    {
        return array_values(array_filter(array_merge(array_column($g['provider_steps'], 'link'), array_column($g['fields'], 'link'), array_column($g['choose'], 'fallback_link'))));
    }

    /** The fields a guide can name: those of the connector file, or those the payments page saves. */
    private function formFields(string $id): array
    {
        $form = collect(PaymentProviders::forms())->firstWhere('id', $id);
        if ($form !== null) {
            return array_merge(['key', 'signing'], $form['client_id'] ? ['client_id'] : [], $form['modes'] !== [] ? ['mode'] : []);
        }
        $t = ConnectorTemplates::find($id);

        return array_merge(array_column($t['fields'], 'key'), $t['secret'] !== null ? ['secret'] : []);
    }

    public function test_every_guide_has_every_part_and_names_only_what_the_service_has(): void
    {
        foreach (self::SERVICES as $id) {
            $g = $this->guide($id);
            // W-1120: a guide of a service with a known sign-up page also has the part signup (checked in SignupCreditsTest).
            $this->assertSame(['service', 'need', 'provider_steps', 'fields', 'choose', 'test', 'done', 'done_links', 'organization'], array_keys(array_diff_key($g, ['signup' => 1])), $id);
            $this->assertSame($id, $g['service']);
            foreach (['need', 'provider_steps', 'fields', 'done', 'done_links'] as $part) {
                $this->assertNotEmpty($g[$part], "$id $part");
            }
            foreach ($g['provider_steps'] as $i => $s) {
                $this->assertSame(['text', 'link', 'link_label', 'copy'], array_values(array_diff(array_keys($s), ['save'])), "$id step $i");
                $this->assertSame($s['link'] === null, $s['link_label'] === null, "$id step $i: a link has a button text, and only then.");
            }
            $this->assertEqualsCanonicalizing($this->formFields($id), array_merge(array_keys($g['fields']), array_column($g['choose'], 'field')), "$id: the guide names each field of the form one time, and no other field.");
            foreach ($g['fields'] as $key => $f) {
                $this->assertSame(['label', 'where', 'link'], array_keys($f), "$id $key");
            }
            $actions = array_column(ConnectorTemplates::find($id)['actions'] ?? [], null, 'id');
            foreach ($g['choose'] as $c) {
                $this->assertSame(['field', 'action', 'id', 'name', 'prompt', 'fallback_where', 'fallback_link'], array_values(array_diff(array_keys($c), ['optional', 'only'])), $id);
                $this->assertSame('GET', $actions[$c['action']]['method'] ?? null, "$id: a list is read, never written.");
            }
            $this->assertSame(['ok', 'errors'], array_keys($g['test']), $id);
            foreach ($g['test']['errors'] as $e) {
                $this->assertSame(['match', 'say'], array_keys($e), $id);
                $this->assertNotSame('', trim($e['match']), $id);
            }
            // A payment guide has two parts: the box makes the webhook address at the first save. No other guide here has them.
            $split = array_values(array_filter($g['provider_steps'], fn ($s) => isset($s['save'])));
            $form = collect(PaymentProviders::forms())->firstWhere('id', $id);
            $this->assertCount($form === null ? 0 : 1, $split, $id);
            if ($form !== null) {
                $this->assertStringStartsWith('Go back to Statecraft', $split[0]['text'], $id);
                $this->assertSame(['signing'], array_values(array_diff(array_keys($g['fields']), $split[0]['save'])), $id);
            }
            $this->assertSame(['offered', 'note'], array_keys($g['organization']), $id);
            $this->assertIsBool($g['organization']['offered'], $id);
            foreach ($g['done_links'] as $l) {
                $this->assertStringStartsWith('/', $l['href'], $id);
                $this->assertFalse(Route::getRoutes()->match(Request::create($l['href']))->isFallback, "$id {$l['href']}");
            }
            // The own words of the connector are the words of the guide.
            foreach (ConnectorTemplates::find($id)['fields'] ?? [] as $f) {
                $this->assertSame($f['label'], $g['fields'][$f['key']]['label'] ?? $f['label'], $id);
            }
        }
        $this->assertSame('site_url', $this->guide('search_console')['choose'][0]['field']);
        $this->assertContains('redirect_uri', array_column($this->guide('search_console')['provider_steps'], 'copy'));
    }

    public function test_the_payment_guides_give_the_address_and_each_event_the_box_reads(): void
    {
        foreach (PaymentProviders::forms() as $form) {
            $copy = array_values(array_filter(array_column($this->guide($form['id'])['provider_steps'], 'copy')));
            // A provider that signs nothing (Mollie) gets the address from the box with each payment, so the person copies none.
            $this->assertEqualsCanonicalizing(array_merge($form['events'], $form['signing'] ? ['webhook_url'] : []), $copy, $form['id']);
        }
        // The address exists after the first save, so the guide sends the person back to save before it asks for the address.
        foreach (['stripe' => 'save the secret key', 'paypal' => 'save the two values'] as $id => $words) {
            $steps = $this->guide($id)['provider_steps'];
            $save = array_key_first(array_filter($steps, fn ($s) => str_contains($s['text'], $words)));
            $this->assertNotNull($save, $id);
            $this->assertLessThan(array_search('webhook_url', array_column($steps, 'copy'), true), $save, $id);
        }
        $this->assertStringContainsString('choose Snapshot', implode(' ', $this->texts($this->guide('stripe'))));
        // A sentence that the check or the save gives is the sentence that the guide looks for.
        $code = (string) file_get_contents(app_path('Services/Payments/PaymentAccounts.php')).file_get_contents(app_path('Services/Payments/Providers/StripeProvider.php'))
            .file_get_contents(app_path('Services/Payments/Providers/PayPalProvider.php'));
        foreach (['stripe', 'paypal'] as $id) {
            foreach (array_column($this->guide($id)['test']['errors'], 'match') as $match) {
                if (! ctype_digit($match)) {
                    $this->assertStringContainsString($match, $code, $id);
                }
            }
        }
    }

    public function test_every_link_is_a_confirmed_link_of_the_document(): void
    {
        $document = (string) file_get_contents(base_path('docs/operations/CONNECTION_WALKTHROUGHS.md'));
        foreach (self::SERVICES as $id) {
            $links = $this->links($this->guide($id));
            $this->assertNotEmpty($links, $id);
            foreach ($links as $link) {
                $this->assertStringStartsWith('https://', $link, $id);
                $this->assertMatchesRegularExpression('#'.preg_quote($link, '#').'(?![\w/?=&-])(?! \(link not confirmed)#', $document, "$id: the document does not hold $link as a confirmed link.");
            }
        }
    }

    public function test_every_text_is_in_the_english_list_and_is_plain(): void
    {
        $catalogue = json_decode((string) file_get_contents(base_path('lang/en.json')), true, flags: JSON_THROW_ON_ERROR);
        $missing = [];
        foreach (self::SERVICES as $id) {
            foreach ($this->texts($this->guide($id)) as $text) {
                $this->assertStringNotContainsString("\u{2014}", $text, $id);
                if (! CatalogueValue::fits($text, $catalogue[$text] ?? null)) {
                    $missing[] = "$id  $text";
                }
            }
        }
        $this->assertSame([], $missing);
    }

    /** The list of the sites comes from the connection, and the guide finds the id and the name in the answer. */
    public function test_the_list_of_the_sites_gives_the_choices_and_the_chosen_site_is_used(): void
    {
        $answer = ['siteEntry' => [
            ['siteUrl' => 'sc-domain:example.org', 'permissionLevel' => 'siteOwner'],
            ['siteUrl' => 'https://www.example.org/', 'permissionLevel' => 'siteOwner'],
            ['siteUrl' => 'https://other.example.net/', 'permissionLevel' => 'siteOwner'],
        ]];
        Http::fake(['www.googleapis.com/webmasters/v3/sites' => Http::response($answer),
            'www.googleapis.com/webmasters/v3/sites/*' => Http::response(['rows' => [['keys' => ['town hall'], 'clicks' => 3, 'impressions' => 40]]])]);
        $t = ConnectorTemplates::find('search_console');
        $client = fn () => Http::baseUrl($t['api'])->withToken('made-up-token');
        $call = ConnectorTemplates::call($t, 'my_sites', [], []);
        $this->assertIsArray($call);
        $choose = $this->guide('search_console')['choose'][0];
        $this->assertSame(['sc-domain:example.org', 'https://www.example.org/', 'https://other.example.net/'], data_get(ConnectorTemplates::send($client(), $call)->json(), $choose['id']));

        $read = fn (string $chosen) => GoogleSearchFigures::read($client(), ['www.example.org'], '2026-11-01', '2026-11-28', $chosen)['property'];
        $this->assertSame('sc-domain:example.org', $read(''), 'With no choice the first site that fits is used.');
        $this->assertSame('https://www.example.org/', $read('https://www.example.org/'));
        $this->assertSame('sc-domain:example.org', $read('https://other.example.net/'), 'One connection can serve more than one site. A choice of another domain does not count here.');
    }

    public function test_the_check_of_a_payment_key_says_what_the_provider_says(): void
    {
        $mine = ['owner_type' => 'user', 'owner_id' => (string) $this->u->id];
        $this->actingAs($this->u);
        $check = fn (string $p = 'stripe') => $this->postJson("/connections/payments/accounts/$p/check", $mine)->assertOk()->json();
        $this->assertSame(['ok' => false, 'message' => 'Nothing is saved yet. Enter the key and save it first.'], $check());

        $status = 200;
        Http::fake([StripeProvider::API.'/*' => function () use (&$status) {
            return Http::response($status === 200 ? ['object' => 'list', 'data' => []] : ['error' => ['message' => 'Invalid API Key provided: '.self::KEY]], $status);
        }]);
        $this->putJson('/connections/payments/accounts/stripe', $mine + ['key' => self::KEY])->assertOk();
        $this->assertSame(['ok' => true, 'message' => 'Stripe accepted the key. The signing value is not saved yet. Without it the box cannot read the payment notices.'], $check());
        Http::assertSent(fn ($r) => $r->method() === 'GET' && str_starts_with($r->url(), StripeProvider::API.'/checkout/sessions'));
        $status = 401;
        $refused = $check();
        $this->assertFalse($refused['ok']);
        $this->assertStringContainsString('401', $refused['message']);
        $this->assertStringNotContainsString(self::KEY, json_encode($refused));

        // A stranger learns nothing about the account of another person.
        $this->actingAs($this->person('eve@example.test'));
        $this->postJson('/connections/payments/accounts/stripe/check', $mine)->assertForbidden();
    }

    public function test_the_check_of_the_paypal_app_asks_for_a_token_in_the_chosen_mode(): void
    {
        $mine = ['owner_type' => 'user', 'owner_id' => (string) $this->u->id];
        Http::fake([PayPalProvider::API['sandbox'].'/*' => Http::sequence()->push(['access_token' => 'made-up'])->push(['error' => 'invalid_client'], 401)]);
        $this->actingAs($this->u)->putJson('/connections/payments/accounts/paypal', $mine + ['client_id' => str_repeat('A', 30), 'key' => str_repeat('B', 30), 'mode' => 'sandbox'])->assertOk();
        $check = fn () => $this->postJson('/connections/payments/accounts/paypal/check', $mine)->assertOk()->json();
        $this->assertTrue($check()['ok']);
        $this->assertSame(['ok' => false, 'message' => 'PayPal refused the app details. The answer of PayPal is 401.'], $check());
    }

    public function test_the_guided_setup_of_a_payment_provider_has_two_parts_and_never_shows_a_key(): void
    {
        $this->withoutVite();
        $mine = ['owner_type' => 'user', 'owner_id' => (string) $this->u->id];
        $guide = fn (string $p, array $owner = []) => $this->actingAs($this->u)->get("/connections/payments/$p/setup".($owner === [] ? '' : '?'.http_build_query($owner)))->assertOk()->viewData('page')['props'];
        $page = $guide('stripe');
        $g = $page['guide'];
        $this->assertSame(['payments', false, false], [$g['kind'], $g['saved'], $g['tested']]);
        $this->assertSame([['key', false, true], ['signing', true, true]], array_map(fn ($f) => [$f['key'], $f['after'], $f['secret']], $g['fields']));
        $copy = array_values(array_filter($g['provider_steps'], fn ($s) => $s['copies'] && $s['copy'] === null));
        $this->assertCount(1, $copy, 'the webhook address is not made yet');
        $this->assertTrue($copy[0]['after']);
        $this->assertSame(['me'], array_column($page['owners'], 'type'));
        $this->assertSame([], $guide('stripe', $mine)['owners'], 'a holder in the address is not asked again');

        // The first save makes the address. The second part saves the signing value alone.
        $refused = $this->putJson('/connections/payments/accounts/stripe', $mine + ['key' => 'pk_test_madeup0000'])->assertStatus(422)->json();
        $this->assertStringContainsString('not the key that starts with pk_', $refused['fix']);
        $this->putJson('/connections/payments/accounts/stripe', $mine + ['key' => self::KEY])->assertOk();
        $g = $guide('stripe')['guide'];
        $address = array_values(array_filter($g['provider_steps'], fn ($s) => str_contains((string) $s['copy'], '/pay/notice/')));
        $this->assertCount(1, $address);
        $this->assertStringEndsWith((string) DB::table('payment_accounts')->value('notice_token'), $address[0]['copy']);
        $this->assertSame([true, false], array_column($g['fields'], 'kept'));
        $this->putJson('/connections/payments/accounts/stripe', $mine + ['signing' => self::SIGNING])->assertOk();
        $g = $guide('stripe')['guide'];
        $this->assertSame([true, true], array_column($g['fields'], 'kept'));
        $this->assertStringNotContainsString(self::KEY, json_encode($g));
        $this->assertStringNotContainsString(self::SIGNING, json_encode($g));

        // The test of the guide also says what to do next.
        Http::fake([StripeProvider::API.'/*' => Http::response(['object' => 'list', 'data' => []])]);
        $out = $this->postJson('/connections/payments/accounts/stripe/check', $mine + ['guide' => true])->assertOk()->json();
        $this->assertTrue($out['ok']);
        $this->assertStringContainsString('Make a test payment', $out['fix']);

        // PayPal: the mode is a choice, and the part after it keeps the first values.
        $f = collect($guide('paypal')['guide']['fields'])->keyBy('key');
        $this->assertContains('sandbox', $f['mode']['options']);
        $this->assertSame([false, false, false, true], [$f['client_id']['after'], $f['mode']['after'], $f['key']['after'], $f['signing']['after']]);
        $this->putJson('/connections/payments/accounts/paypal', $mine + ['client_id' => str_repeat('A', 30), 'key' => str_repeat('B', 30), 'mode' => 'sandbox'])->assertOk();
        $this->putJson('/connections/payments/accounts/paypal', $mine + ['signing' => 'MADEUP0000WEBHOOK'])->assertOk();
        $f = collect($guide('paypal')['guide']['fields'])->keyBy('key');
        $this->assertSame([str_repeat('A', 30), 'sandbox', true], [$f['client_id']['value'], $f['mode']['value'], $f['signing']['kept']]);

        // Nobody opens the guide of a holder that is not theirs.
        $this->actingAs($this->person('eve@example.test'))->get('/connections/payments/stripe/setup?'.http_build_query($mine))->assertForbidden();
        $this->get('/connections/payments/other/setup')->assertNotFound();
    }

    /** Fault F6: a payment report alone does not prove that the notices arrive. A signed notice does. */
    public function test_only_a_signed_notice_marks_the_notices_as_arriving(): void
    {
        $mine = ['owner_type' => 'user', 'owner_id' => (string) $this->u->id];
        Http::fake([StripeProvider::API.'/*' => Http::response(['object' => 'list', 'data' => []])]);
        $view = $this->actingAs($this->u)->putJson('/connections/payments/accounts/stripe', $mine + ['key' => self::KEY, 'signing' => self::SIGNING])->assertOk()->json();
        $this->assertNull($view['accounts'][0]['notice_at']);
        $token = basename((string) $view['accounts'][0]['notice_url']);
        $body = (string) json_encode(['id' => 'evt_made_up', 'type' => 'charge.updated', 'data' => ['object' => ['id' => 'ch_made_up']]]);
        $now = time();
        $send = fn (string $secret) => $this->call('POST', '/pay/notice/'.$token, [], [], [], ['HTTP_STRIPE_SIGNATURE' => 't='.$now.',v1='.hash_hmac('sha256', $now.'.'.$body, $secret), 'CONTENT_TYPE' => 'application/json'], $body);
        $say = fn () => app(PaymentAccounts::class)->check($this->u, 'user', (string) $this->u->id, 'stripe')['message'];

        $send('whsec_AnotherMadeUpValueCCCC')->assertStatus(400);
        $this->assertStringContainsString('No payment notice arrived yet.', $say());
        $send(self::SIGNING)->assertOk();
        $this->assertStringContainsString('Payment notices arrive.', $say());
    }

    /** Fault F9: the check reads the form of the ID, and does not say that the service answered. */
    public function test_the_check_of_site_analytics_refuses_a_wrong_id(): void
    {
        $row = fn (string $value) => DB::table('user_integrations')->updateOrInsert(['user_id' => (string) $this->u->id, 'provider' => 'site_analytics'],
            ['id' => (string) Str::uuid(), 'config' => json_encode(['measurement_id' => $value]), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $check = fn () => (new SetupCheck(app(Integrations::class)))->service((string) $this->u->id, 'site_analytics');
        $row('1234567890');
        $this->assertFalse($check()['ok']);
        $this->assertStringContainsString($this->guide('site_analytics')['test']['errors'][0]['match'], $check()['message']);
        $row('G-ABC123XYZ');
        $this->assertSame([true, 'no_test'], [$check()['ok'], $check()['reason']]);
    }
}
