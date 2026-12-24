<?php

namespace Tests\Feature;

use App\Services\Integrations\Integrations;
use App\Services\Integrations\SetupRecipes;
use App\Services\Organizations\OrgAccounts;
use Illuminate\Support\Facades\Route;
use Tests\Support\CatalogueValue;
use Tests\TestCase;

/**
 * Wave S, lane accounts-phone: the guide files of the accounts, phone, mail and model services
 * (resources/guides/connect/<service>.json). Every part is there, a guide names only fields and
 * list calls the service has, every link is a checked one, and every text has an English entry.
 * Reads files only. No database, and no outside service is called.
 */
class ConnectGuides_accounts_phoneTest extends TestCase
{
    /** The services of the connected services page. */
    private const SERVICES = ['google', 'microsoft', 'microsoft_app', 'texts', 'phone', 'speech_to_text', 'translation', 'model', 'local_model'];

    /** The mailbox checks of the box: the guide => its credential form. */
    private const MAIL = ['mail_imap' => 'imap', 'mail_smtp' => 'smtp'];

    /** Links opened on 2026-12-23 that docs/operations/CONNECTION_WALKTHROUGHS.md does not hold. */
    private const CONFIRMED = [
        'https://learn.microsoft.com/en-us/entra/fundamentals/how-to-find-tenant',
        'https://support.microsoft.com/en-us/windows/find-your-ip-address-in-windows-f21a9bbc-c582-55cd-35e0-73431160a1b9',
        'https://support.google.com/accounts/answer/185839',
        'https://ollama.com/download',
        'https://ollama.com/search',
        'https://docs.ollama.com/quickstart',
    ];

    /** The loader of the guides, and its list calls for a built-in service that has no connector file. */
    private const LOADER = 'App\\Services\\Integrations\\ConnectGuides';

    private const BUILT_IN_CALLS = ['texts' => ['my_numbers']];

    /** @return array<string, array<string, mixed>> */
    private function guides(): array
    {
        $out = [];
        foreach ([...self::SERVICES, ...array_keys(self::MAIL)] as $id) {
            $file = resource_path("guides/connect/$id.json");
            $this->assertFileExists($file);
            $out[$id] = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        }

        return $out;
    }

    /** @return list<string> every text of a guide that a person reads. A value to copy is no text: it is the same in every language. */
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

    public function test_every_guide_has_every_part(): void
    {
        foreach ($this->guides() as $id => $g) {
            $this->assertSame(['service', 'need', 'provider_steps', 'fields', 'choose', 'test', 'done', 'done_links', 'organization'], array_keys($g), $id);
            $this->assertSame($id, $g['service']);
            foreach (['need', 'provider_steps', 'fields', 'done', 'done_links'] as $part) {
                $this->assertNotEmpty($g[$part], "$id.$part");
            }
            foreach ($g['provider_steps'] as $i => $s) {
                $this->assertSame(['text', 'link', 'link_label', 'copy'], array_keys($s), "$id step $i");
                $this->assertSame($s['link'] === null, $s['link_label'] === null, "$id step $i: a link has a label.");
            }
            foreach ($g['fields'] as $key => $f) {
                $this->assertSame(['label', 'where', 'link'], array_keys($f), "$id.$key");
            }
            $this->assertSame(['ok', 'errors'], array_keys($g['test']), $id);
            $matches = array_column($g['test']['errors'], 'match');
            $this->assertNotEmpty($matches, $id);
            $this->assertSame($matches, array_unique($matches), "$id names one fault two times.");
            foreach ($g['test']['errors'] as $e) {
                $this->assertSame(['match', 'say'], array_keys($e), $id);
                $this->assertNotSame('', trim($e['match']), $id);
            }
            $this->assertSame(['offered', 'note'], array_keys($g['organization']), $id);
            $this->assertIsBool($g['organization']['offered'], $id);
            foreach ($this->texts($g) as $text) {
                $this->assertIsString($text, $id);
                $this->assertNotSame('', trim($text), $id);
                $this->assertDoesNotMatchRegularExpression('/[\x{2013}\x{2014}]|\bnodes?\b/iu', $text, $id);
            }
        }
    }

    public function test_a_guide_names_only_what_the_service_has(): void
    {
        $offered = array_column(OrgAccounts::services(), 'id');
        foreach ($this->guides() as $id => $g) {
            if (isset(self::MAIL[$id])) {
                $this->assertSame(SetupRecipes::nodeFormFields(self::MAIL[$id]), array_keys($g['fields']), $id);
                $this->assertSame([], $g['choose'], $id);
                $this->assertFalse($g['organization']['offered'], $id);

                continue;
            }
            $p = Integrations::provider($id);
            $this->assertNotNull($p, $id);
            // Every box of the form has its line, in the order of the form, and no line has no box.
            $this->assertSame([...array_column($p['fields'], 'key'), ...($p['secret'] === null ? [] : ['secret'])], array_keys($g['fields']), $id);
            foreach ($g['choose'] as $c) {
                $this->assertContains($c['field'], array_column($p['fields'], 'key'), $id);
                if (class_exists(self::LOADER)) {
                    $this->assertNotNull((self::LOADER)::listCall($id, $c['action']), "$id.{$c['action']}");
                } else {
                    $this->assertContains($c['action'], [...array_column($p['actions'] ?? [], 'id'), ...(self::BUILT_IN_CALLS[$id] ?? [])], $id);
                }
            }
            $copies = array_column($g['provider_steps'], 'copy');
            $this->assertSame(isset($p['oauth']), in_array('redirect_uri', $copies, true), "$id: the return address stands in the guide of a service with a sign-in.");
            $this->assertNotContains('webhook_url', $copies, $id);
            $this->assertSame(in_array($id, $offered, true), $g['organization']['offered'], $id);
        }
    }

    public function test_the_values_to_copy_are_the_values_the_box_uses(): void
    {
        $g = $this->guides();
        // The box "Manually add scopes" of Google takes a list with commas, not the list with spaces of the sign-in.
        $this->assertContains(str_replace(' ', ',', Integrations::provider('google')['oauth']['scopes']), array_column($g['google']['provider_steps'], 'copy'));
        $steps = implode(' ', array_column($g['microsoft']['provider_steps'], 'text'));
        foreach (explode(' ', Integrations::provider('microsoft')['oauth']['scopes']) as $scope) {
            $this->assertStringContainsString($scope, $steps);
        }
        foreach (['model' => 'https://api.anthropic.com/v1', 'speech_to_text' => 'https://api.openai.com/v1'] as $id => $endpoint) {
            $this->assertContains($endpoint, array_column($g[$id]['provider_steps'], 'copy'), $id);
        }
    }

    /** A phone keeps one copied value. A Copy button after a key that shows one time would push the key out. */
    public function test_no_copy_button_comes_after_a_key_that_shows_one_time(): void
    {
        $keys = ['google' => 'Press Create. A window', 'microsoft' => 'The new secret is in the list', 'microsoft_app' => 'Open Certificates', 'speech_to_text' => 'Copy the key now',
            'model' => 'Make the key', 'mail_imap' => 'For Gmail: open the App passwords', 'mail_smtp' => 'For Gmail: open the App passwords'];
        foreach ($keys as $id => $start) {
            $steps = $this->guides()[$id]['provider_steps'];
            $at = array_key_first(array_filter($steps, fn ($s) => str_starts_with($s['text'], $start)));
            $this->assertNotNull($at, $id);
            $this->assertSame([], array_filter(array_column(array_slice($steps, $at), 'copy')), $id);
            $this->assertMatchesRegularExpression('/(?:Leave|Keep) .*\bopen\b/', $steps[$at]['text'], $id);
        }
    }

    public function test_only_a_service_with_a_sign_in_speaks_of_a_return_address(): void
    {
        foreach ($this->guides() as $id => $g) {
            if (! isset(Integrations::provider($id)['oauth'])) {
                $this->assertStringNotContainsString('return address', implode(' ', $this->texts($g)), $id);
            }
        }
    }

    public function test_every_link_is_https_and_checked(): void
    {
        preg_match_all('#https://[^\s`|)<>]+#', (string) file_get_contents(base_path('docs/operations/CONNECTION_WALKTHROUGHS.md')), $m);
        $known = array_merge(array_map(fn ($u) => rtrim($u, '.,:'), $m[0]), self::CONFIRMED);
        foreach ($this->guides() as $id => $g) {
            foreach ([...array_column($g['provider_steps'], 'link'), ...array_column($g['fields'], 'link'), ...array_column($g['choose'], 'fallback_link')] as $link) {
                if ($link !== null) {
                    $this->assertStringStartsWith('https://', $link, $id);
                    $this->assertContains($link, $known, $id);
                }
            }
            foreach ($g['done_links'] as $l) {
                $this->assertStringStartsWith('/', $l['href'], $id);
                $route = Route::getRoutes()->match(\Illuminate\Http\Request::create($l['href']));
                $this->assertFalse($route->isFallback, "$id: {$l['href']} is no page.");
            }
        }
    }

    public function test_every_text_has_an_english_entry(): void
    {
        $catalogue = json_decode((string) file_get_contents(base_path('lang/en.json')), true, flags: JSON_THROW_ON_ERROR);
        $missing = [];
        foreach ($this->guides() as $id => $g) {
            foreach ($this->texts($g) as $text) {
                if (! CatalogueValue::fits($text, $catalogue[$text] ?? null)) {
                    $missing[] = "$id  $text";
                }
            }
        }
        $this->assertSame([], $missing);
    }

    /** The person picks a Twilio number by its name. The answer has the form of Twilio's list of numbers and is made up. */
    public function test_the_number_is_picked_from_the_list_of_twilio(): void
    {
        $answer = ['incoming_phone_numbers' => [
            ['sid' => 'PN1', 'phone_number' => '+15555550100', 'friendly_name' => 'Front desk'],
            ['sid' => 'PN2', 'phone_number' => '+15555550101', 'friendly_name' => 'Choir line'],
        ]];
        $c = $this->guides()['texts']['choose'][0];
        $this->assertSame('from_number', $c['field']);
        $this->assertSame(['+15555550100', '+15555550101'], data_get($answer, $c['id']));
        $this->assertSame(['Front desk', 'Choir line'], data_get($answer, $c['name']));
    }

    /** The answers of the check that these services really give have a line in the guide. */
    public function test_the_common_answers_of_the_check_have_a_line(): void
    {
        $says = function (array $g, string $answer): ?string {
            foreach ($g['test']['errors'] as $e) {
                if (stripos($answer, $e['match']) !== false) {
                    return $e['say'];
                }
            }

            return null;
        };
        foreach ($this->guides() as $id => $g) {
            $this->assertNotNull($says($g, 'The service did not answer.'), $id);
            if (isset(self::MAIL[$id])) {
                $this->assertNotNull($says($g, 'The mail server refused the user name or the password.'), $id);
                $this->assertNotNull($says($g, 'The server offers no protected connection on port 143. The password was not sent.'), $id);
            } elseif ($id !== 'local_model') {
                $this->assertNotNull($says($g, 'The service answered with 401.'), $id);
            }
        }
        // The Claude key trap of the walk-through: a key for the whole organization.
        $this->assertStringContainsString('one workspace', (string) $says($this->guides()['model'], 'The endpoint answered with 400.'));
        // A DeepL key at the address of the other plan.
        $this->assertStringContainsString('api-free.deepl.com', (string) $says($this->guides()['translation'], 'The service answered with 403.'));
    }
}
