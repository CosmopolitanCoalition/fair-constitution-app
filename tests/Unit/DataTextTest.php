<?php

namespace Tests\Unit;

use App\Mail\NewArticleMail;
use App\Models\User;
use App\Services\Assistant\SetupGuide;
use App\Services\Dav\DavStore;
use App\Services\Node\BundleCheck\BoxFacts;
use App\Services\Node\BundleCheck\BundleChecks;
use App\Services\Reach\RouterGuide;
use App\Services\Routines\FlowExpression;
use App\Services\Routines\Pack\RoutinePack;
use App\Services\Workouts\ExerciseCatalogue;
use App\Support\JurisdictionContext;
use App\Support\NodeCatalog;
use App\Support\Words;
use Tests\Support\CatalogueValue;
use Tests\Support\DataTexts;
use Tests\Support\MadeUpLanguage;
use Tests\TestCase;

/**
 * Wave R: text that stands in data (the exercise library, the routine templates, the router list,
 * the node catalogue and the tables beside them) has an English entry and is shown in the language
 * of the reader. When a new row fails here, run `php scripts/i18n/server_text.php --write`.
 *
 * The language of these tests is a made-up one that puts "xx " before each text. Text that reaches a
 * person without it did not go through the call. No database. No translation is made.
 */
class DataTextTest extends TestCase
{
    use MadeUpLanguage;

    /** Names of products. They are the same in every language. */
    private const PRODUCTS = ['Twilio', 'Alexa', 'Cloudflare', 'Home Assistant', 'Mosquitto (MQTT)', 'Kodi', 'Jellyfin', 'Deluge', 'Vikunja', 'Radicale', 'Stalwart', 'Nextcloud', 'ntfy'];

    /** @return array<string, string> */
    private function catalogue(): array
    {
        return json_decode((string) file_get_contents(base_path('lang/en.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param list<string> $texts */
    private function assertXx(array $texts, string $what): void
    {
        $this->assertNotSame([], $texts, $what);
        $bare = array_values(array_filter($texts, fn ($t) => ! str_starts_with((string) $t, 'xx ') && ! in_array($t, self::PRODUCTS, true)));
        $this->assertSame([], $bare, $what.' reaches a person in English.');
    }

    public function test_every_text_of_the_data_has_an_english_entry(): void
    {
        $catalogue = $this->catalogue();
        $tables = DataTexts::tables(base_path());
        // Each reader finds its table: a changed file shape must not read as "nothing to translate".
        foreach (['exercise library' => 250, 'routine templates' => 113, 'router list' => 30, 'install check' => 40, 'powers' => 34, 'bundles' => 50, 'assistant tools' => 250, 'place menu' => 34] as $table => $least) {
            $this->assertGreaterThanOrEqual($least, count(array_unique($tables[$table])), $table);
        }
        $this->assertContains('Powers', $tables['place menu']);
        $this->assertContains('Nothing.', $tables['assistant tools']);
        $wrong = [];
        foreach (DataTexts::all(base_path()) as $text => $table) {
            if (! CatalogueValue::fits((string) $text, $catalogue[$text] ?? null)) {
                $wrong[] = $table.'  '.$text;
            }
        }
        $this->assertSame([], $wrong, "Run: php scripts/i18n/server_text.php --write\n".implode("\n", $wrong));
    }

    public function test_the_exercise_names_are_shown_in_the_language_of_the_reader_and_stored_in_english(): void
    {
        $this->inXx(['Bench press' => 'Banco']);
        $this->assertSame('Banco', ExerciseCatalogue::shown('Bench press'));
        $this->assertSame('My own move', ExerciseCatalogue::shown('My own move'), 'A name a person made up stays as typed.');
        $this->assertSame('Bench press', ExerciseCatalogue::stored(' banco '));
        $this->assertSame('bench press', ExerciseCatalogue::stored('bench press'));
        $this->assertSame('My own move', ExerciseCatalogue::stored('My own move'));
        $this->assertXx(array_map(ExerciseCatalogue::shown(...), array_diff(array_column(ExerciseCatalogue::all(), 'name'), ['Bench press'])), 'An exercise name');
        foreach (ExerciseCatalogue::all() as $row) {
            $this->assertSame($row['name'], ExerciseCatalogue::stored(ExerciseCatalogue::shown($row['name'])));
        }
    }

    public function test_a_routine_template_is_shown_and_filled_in_the_language_of_the_reader(): void
    {
        // Two choices that read the same, and one with a quote mark.
        $this->inXx(['Louder' => 'Volume', 'Quieter' => 'volume', 'On' => 'O"n']);
        foreach (array_keys(RoutinePack::TEMPLATES) as $id) {
            $file = RoutinePack::filled($id, ['title' => 'Song', 'room' => 'Kitchen', 'name' => 'Ana', 'text' => 'Hello', 'address' => '12345', 'screen' => 'Hall']);
            $this->assertIsArray($file, $id.' '.(is_string($file) ? $file : ''));
            $this->assertNull(RoutinePack::check($file), $id);
            $texts = array_diff(RoutinePack::texts($file), ['Volume', 'volume', 'On', 'Go on', 'Pause', 'Next', 'Previous', 'Louder', 'Quieter', 'Off']);
            $this->assertXx(array_values(array_map(fn ($t) => $t === 'xx' ? '' : $t, $texts)), 'A text of the template '.$id);
            // Each answer of a question still finds its way: a test names a choice of the question as it is asked.
            $choices = array_merge([], ...array_column($file['steps'], 'choices'));
            foreach (array_column($file['steps'], 'test') as $test) {
                $this->assertNull(FlowExpression::check($test), $test);
                $hits = array_filter($choices, fn ($c) => FlowExpression::test($test, ['steps' => ['ask' => ['answer' => $c]]]));
                $this->assertCount(1, $hits, $id.' '.$test);
            }
        }
        $this->assertSame(['On', 'xx Off'], RoutinePack::worded((array) RoutinePack::file('device_switch'))['steps'][0]['choices']);
        $this->assertSame('Louder', RoutinePack::worded((array) RoutinePack::file('sound_remote'))['steps'][0]['choices'][4], 'Two choices that read the same keep their English.');
        // The default of a placeholder that is a word (the name of a device) reads in the same language, in
        // the form and in a routine made with no value. A time and a number stay as they are.
        $this->assertSame(['device' => 'xx front door'], RoutinePack::defaults('door_watch'));
        $this->assertSame(['minutes' => '10', 'minutes_2' => '5'], RoutinePack::defaults('timer_chain'));
        $this->assertSame(['time' => '07:00'], RoutinePack::defaults('morning_brief'));
        $this->assertSame(['front door', 'lamp', 'television'], RoutinePack::defaultTexts());
        $this->assertStringContainsString('xx front door', RoutinePack::filled('door_watch')['steps'][0]['args']['text']);
        $shown = array_column(app(RoutinePack::class)->list(), null, 'id');
        $this->assertSame('xx lamp', $shown['device_switch']['fills'][0]['default']);
        $this->assertSame('07:00', $shown['morning_brief']['fills'][0]['default']);
        foreach ($shown as $id => $row) {
            $texts = array_merge([$row['name']], array_filter([$row['phrase']]), array_column($row['steps'], 'label'),
                array_filter(array_column($row['fills'], 'default'), fn ($d) => preg_match('/\p{L}/u', $d) === 1));
            // Without the three texts this test gave words of its own.
            $this->assertXx(array_values(array_diff($texts, ['Volume', 'volume', 'O"n'])), 'A text of '.$id.' in the list');
        }
        // The list reads the file through worded(), the file itself stays English.
        $this->assertSame('Morning brief', RoutinePack::file('morning_brief')['name']);
    }

    public function test_the_router_list_is_read_in_the_language_of_the_reader(): void
    {
        $this->inXx();
        $guide = new RouterGuide;
        $texts = [];
        foreach ([$guide->router([]), $guide->router(['UniFi']), $guide->router(['pfSense']), $guide->provider('cgnat'), $guide->provider('double_nat')] as $e) {
            array_push($texts, ...($e['id'] === 'pfsense' ? [] : [$e['name']]), ...array_merge(...array_values($e['steps'])), ...$e['notes']);
        }
        $this->assertCount(28, $texts);
        $this->assertXx($texts, 'A text of the router list');
        $this->assertSame('unifi', $guide->router(['UniFi'])['id']);
        $this->assertStringContainsString("xx this box's home-network address", implode(' ', $guide->fill($guide->router([])['steps']['open_ports'], null, null)));
    }

    public function test_the_node_catalogue_and_its_words_are_read_in_the_language_of_the_reader(): void
    {
        $this->inXx();
        $this->assertXx(array_column(NodeCatalog::datastores(), 'name'), 'The name of a store');
        $this->assertXx(array_column(NodeCatalog::datastores(), 'note'), 'The note of a store');
        $this->assertXx(array_column(NodeCatalog::bundles(), 'name'), 'The name of a program');
        $this->assertXx(array_merge(...array_column(NodeCatalog::bundles(), 'parts')), 'A part of a program');
        $this->assertXx(array_column(NodeCatalog::externalConnections(), 'name'), 'The name of a service');
        $this->assertXx(array_column(NodeCatalog::externalConnections(), 'kind'), 'The kind of a service');
        foreach (NodeCatalog::datastores() as $s) {
            $this->assertXx([NodeCatalog::word($s['status']), NodeCatalog::word($s['owner'])], 'The state or the owner of '.$s['id']);
        }
        // The page prints the words, never the codes.
        $page = (string) file_get_contents(resource_path('js/Pages/Node/Data.vue'));
        $this->assertStringContainsString('{{ s.status_name }}', $page);
        $this->assertStringContainsString('{{ s.owner_name }}', $page);
        $this->assertDoesNotMatchRegularExpression('/\{\{\s*s\.(status|owner)\s*\}\}/', $page);
    }

    public function test_the_menu_of_a_place_is_read_in_the_language_of_the_reader(): void
    {
        $this->inXx();
        $leaf = ['slug' => 'a', 'childCount' => 0, 'parent_name' => 'B'];
        $full = ['slug' => 'a', 'childCount' => 3, 'legislature_id' => 'l', 'chamber_seated' => true, 'has_district_map' => true, 'executive_id' => 'e', 'judiciary_id' => 'j', 'current_election' => ['id' => 'v', 'status' => 'open']];
        foreach ([$leaf, $full] as $place) {
            $tools = JurisdictionContext::tools($place);
            $this->assertXx([...array_column($tools, 'label'), ...array_column($tools, 'group'), ...array_filter(array_column($tools, 'hint'))], 'The menu of a place');
        }
    }

    public function test_the_setup_guide_names_a_step_in_the_language_of_the_person(): void
    {
        $title = fn (string $locale) => json_decode((string) file_get_contents(resource_path('js/i18n/locales/'.$locale.'/c_setupflow.json')), true)['S1_5_title'];
        $this->assertSame($title('en'), app(SetupGuide::class)->title('S1.5'));
        app()->setLocale('es');
        $this->assertSame($title('es'), app(SetupGuide::class)->title('S1.5'));
        $this->assertNotSame($title('en'), $title('es'));
        // A language with no catalogue reads English, and an unknown step reads its id.
        app()->setLocale('xx');
        $this->assertSame($title('en'), app(SetupGuide::class)->title('S1.5'));
        $this->assertSame('Z9.9', app(SetupGuide::class)->title('Z9.9'));
    }

    public function test_the_single_words_and_headings_go_through_the_call(): void
    {
        $this->inXx();
        // The headings of the install check.
        $this->mock(BoxFacts::class)->shouldReceive('read')->andReturn(['ports_in_use' => [], 'present' => [], 'dependents' => [], 'verified' => []]);
        $check = app(BundleChecks::class)->forDeclaration(['name' => 'Helper', 'kind' => 'container', 'image' => 'example.org/helper:latest']);
        $this->assertXx(array_column($check['parts'], 'name'), 'A heading of the install check');
        // The subject of the mail about a new article.
        $mail = new NewArticleMail('Ann', 'Peas', '', 'https://example.org/a', 'https://example.org/b');
        $this->assertSame('xx New article from Ann: Peas', $mail->envelope()->subject);
        $this->assertSame('xx Nothing.', Words::of('Nothing.'));
    }

    public function test_a_contacts_app_reads_the_names_of_the_books_in_the_language_of_the_account(): void
    {
        $this->inXx();
        app()->setLocale('en');
        $names = fn (string $locale) => array_column(app(DavStore::class)->books((new User)->forceFill(['id' => '00000000-0000-4000-8000-000000000001', 'locale' => $locale])), 'name');
        $this->assertSame(['xx Contacts', 'xx Shared with me'], $names('xx'));
        $this->assertSame(['Contacts', 'Shared with me'], $names('en'));
    }

    public function test_the_setup_guide_counts_the_other_steps_in_whole_sentences(): void
    {
        $code = (string) file_get_contents(app_path('Services/Assistant/SetupGuide.php'));
        $this->assertStringNotContainsString("' more steps", $code);
        $line = '{1} 1 more step is on the Finish setting up list.|[2,*] :count more steps are on the Finish setting up list.';
        $this->assertStringContainsString("trans_choice('".$line."'", $code);
        $this->assertSame('1 more step is on the Finish setting up list.', trans_choice($line, 1, ['count' => 1]));
        $this->assertSame('4 more steps are on the Finish setting up list.', trans_choice($line, 4, ['count' => 4]));
    }
}
