<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\FlowCitations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane GF2 - the citations beside a flow step (FlowCitations, CitePanel.vue).
 *
 *   - law:<id> shows one law of this box while it is in force; a repealed law shows nothing;
 *   - law:<kind> shows the laws in force of that kind in the run's place, and nothing without a place;
 *   - founding:<article> shows NOTHING with the setting off (the default); with it on, only the
 *     number and the name and the advisory flag, never the text;
 *   - a bad id is a linter fault and resolves to nothing, so no raw id ever reaches a person.
 *
 * Runs on the sqlite fixture connection with a laws table of the columns the resolver reads.
 */
class FlowCitationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('laws');
        Schema::create('laws', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->uuid('legislature_id');
            $t->string('act_number');
            $t->string('title');
            $t->string('kind', 24);
            $t->text('scale')->nullable();
            $t->string('origin', 20)->default('bill');
            $t->string('status', 12)->default('in_force');
            $t->smallInteger('current_version_no')->default(1);
            $t->timestampTz('effective_at')->nullable();
            $t->timestampTz('enacted_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('laws');
        parent::tearDown();
    }

    private function law(string $place, string $kind, string $title, string $status = 'in_force', int $version = 1): string
    {
        $id = (string) Str::uuid();
        DB::table('laws')->insert(['id' => $id, 'jurisdiction_id' => $place, 'legislature_id' => (string) Str::uuid(),
            'act_number' => (string) random_int(1, 999), 'title' => $title, 'kind' => $kind, 'status' => $status,
            'current_version_no' => $version, 'effective_at' => now(), 'enacted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function test_laws_in_force_resolve_and_others_do_not(): void
    {
        $c = app(FlowCitations::class);
        $place = (string) Str::uuid();
        $rules = $this->law($place, 'rules_of_order', 'Sample rules of order', 'in_force', 3);
        $gone = $this->law($place, 'ordinary', 'Sample repealed act', 'repealed');
        $this->law((string) Str::uuid(), 'rules_of_order', 'Sample rules of another place');

        $one = $c->resolve('law:'.$rules);
        $this->assertCount(1, $one);
        $this->assertEquals(['kind' => 'law', 'title' => 'Sample rules of order', 'version' => 3, 'law_kind' => 'rules_of_order'],
            array_intersect_key($one[0], array_flip(['kind', 'title', 'version', 'law_kind'])));
        $this->assertSame([], $c->resolve('law:'.$gone), 'a repealed law is not cited');
        $this->assertSame([], $c->resolve('law:rules_of_order'), 'a kind needs the run place');
        $kind = $c->resolve('law:rules_of_order', 'jurisdiction:'.$place);
        $this->assertSame(['Sample rules of order'], array_column($kind, 'title'), 'only the place of the run');

        $def = ['steps' => [['id' => 'a', 'cite' => ['law:'.$rules, 'law:'.$gone, 'founding:II.2']]]];
        $this->assertSame(['law:'.$rules], array_keys($c->forFlow($def)), 'nothing to show leaves the id out');
    }

    /**
     * Work row W-0859: a step that depends on a setting shows the value in force for the place of the
     * run, with the default. schedule-election shows the months between elections.
     */
    public function test_a_setting_shows_the_value_in_force_of_the_place_with_its_default(): void
    {
        foreach (['jurisdictions', 'constitutional_settings', 'election_boards'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('parent_id')->nullable();
            $t->string('name');
            $t->smallInteger('adm_level')->default(0);
            $t->timestampTz('created_at')->nullable();
            $t->softDeletesTz();
        });
        Schema::create('constitutional_settings', function ($t) {
            $t->uuid('jurisdiction_id')->primary();
            $t->smallInteger('election_interval_months')->nullable();
            $t->decimal('initiative_petition_threshold_pct', 5, 2)->nullable();
        });
        Schema::create('election_boards', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
        });
        try {
            [$county, $town, $board] = [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid()];
            DB::table('jurisdictions')->insert([['id' => $county, 'parent_id' => null, 'name' => 'Sample county'], ['id' => $town, 'parent_id' => $county, 'name' => 'Riverton']]);
            DB::table('constitutional_settings')->insert(['jurisdiction_id' => $county, 'election_interval_months' => 48, 'initiative_petition_threshold_pct' => '5.00']);
            DB::table('election_boards')->insert(['id' => $board, 'jurisdiction_id' => $town]);

            $def = app(\App\Services\Flows\FlowRegistry::class)->get('schedule-election');
            $step = collect($def['steps'])->firstWhere('id', 'election');
            $this->assertContains('setting:election_interval_months', $step['cite']);
            // A fresh resolver for each read: it keeps the values of one request.
            $cites = function () {
                $this->app->forgetInstance(\App\Services\SettingsResolver::class);
                \App\Services\Settings\SettingReach::forgetActive();

                return app(FlowCitations::class);
            };
            $entry = fn (string $subject) => $cites()->forFlow($def, $subject)['setting:election_interval_months'][0];

            // The board of the town: the town set nothing, so the value of the county is in force.
            $got = $entry('election_board:'.$board);
            $this->assertSame(['setting', '48', '60', 'Riverton'], [$got['kind'], $got['value'], $got['default'], $got['place']]);
            $this->assertSame('Months between general elections', $got['name']);
            // The town sets its own.
            DB::table('constitutional_settings')->insert(['jurisdiction_id' => $town, 'election_interval_months' => 24]);
            $this->assertSame('24', $entry('jurisdiction:'.$town)['value']);
            $this->assertSame('48', $entry('jurisdiction:'.$county)['value']);
            $this->assertSame('5', $cites()->resolve('setting:initiative_petition_threshold_pct', 'jurisdiction:'.$county)[0]['value'], 'a number as a person writes it');
            // A run with no place (a practice, the tour) shows the default alone.
            $none = $entry('');
            $this->assertSame([null, null, '60'], [$none['value'], $none['place'], $none['default']]);
            $this->assertNull($entry('jurisdiction:'.Str::uuid())['value'], 'an unknown place gives no value');

            // The voice says the same on the word "why".
            $line = $cites()->settingLines($step, 'election_board:'.$board)[0];
            $this->assertSame(['cite_setting', '24', '60'], [$line['key'], $line['args']['value'], $line['args']['default']]);
            $this->assertSame('cite_setting_default', $cites()->settingLines($step)[0]['key']);
        } finally {
            foreach (['jurisdictions', 'constitutional_settings', 'election_boards'] as $table) {
                Schema::dropIfExists($table);
            }
        }
    }

    public function test_the_settings_a_step_may_cite_have_the_defaults_of_the_table_and_a_plain_name(): void
    {
        $sql = (string) file_get_contents(database_path('schema/pgsql-schema.sql'));
        $table = substr($sql, (int) strpos($sql, 'CREATE TABLE public.constitutional_settings ('), 4000);
        $c = app(FlowCitations::class);
        foreach (FlowCitations::SETTINGS as $key => $default) {
            $this->assertSame(1, preg_match('/^\s+'.$key.' [^\n]*DEFAULT \'?([0-9.]+)/m', $table, $m), $key.' is a column with a default');
            $this->assertEquals((float) $m[1], (float) $default, $key);
            $this->assertArrayHasKey($key, \App\Services\ConstitutionalValidator::SETTING_BOUNDS);
            $this->assertNotSame(ucfirst(str_replace('_', ' ', $key)), \App\Support\SettingLabels::name($key), $key.' has a plain name');
            $this->assertNull($c->fault('setting:'.$key));
        }
        $this->assertNotNull($c->fault('setting:no_such_setting'));
        $this->assertSame([], $c->resolve('setting:no_such_setting'));
    }

    public function test_the_founding_text_shows_nothing_by_default_and_only_number_and_name_when_on(): void
    {
        $c = app(FlowCitations::class);
        $this->assertFalse(FlowCitations::foundingShown(), 'off by default');
        $this->assertSame([], $c->resolve('founding:II.2'));
        $this->assertSame([], $c->resolve('founding:II'));

        config(['flows.founding_citations' => true]);
        $this->assertSame([['kind' => 'founding', 'article' => 'II', 'section' => 2, 'name' => 'Legislatures: Basic Duties', 'advisory' => true]],
            $c->resolve('founding:II.2'));
        $this->assertSame('Individuals', $c->resolve('founding:I')[0]['name']);
        $this->assertNull($c->resolve('founding:I')[0]['section']);

        // The list of names holds numbers and names only. The words are in the text file (W-0965), and only a source note shows them.
        $raw = json_decode((string) file_get_contents(resource_path('flows/founding/articles.json')), true);
        $this->assertSame(['_about', 'source', 'articles'], array_keys($raw));
        foreach ($raw['articles'] as $ref => $name) {
            $this->assertMatchesRegularExpression('/^[IVX]+(\.\d{1,2})?$/', $ref);
            $this->assertLessThan(80, mb_strlen($name), $ref.' holds a name, not text');
        }
        $this->assertCount(7, array_filter(array_keys($raw['articles']), fn ($k) => ! str_contains($k, '.')), 'seven articles');
    }

    /**
     * Ruling flow-founding-text (2026-12-19): a step may hold one source note, the article and one
     * line. It is given only with the setting on. The review of the citations: a founding citation
     * stays only where the text supports the step.
     */
    public function test_a_source_note_is_given_only_with_the_setting_on_and_only_where_the_text_supports_the_step(): void
    {
        $c = app(FlowCitations::class);
        $flows = app(\App\Services\Flows\FlowRegistry::class);
        $def = $flows->get('chamber-vote');
        $this->assertFalse(FlowCitations::foundingShown(), 'off by default');
        $this->assertSame([], $c->sources($def));
        config(['flows.founding_citations' => true]);
        $threshold = $c->sources($def);
        $this->assertSame(['threshold'], array_keys($threshold));
        $this->assertSame(['article' => 'II', 'section' => 2, 'name' => 'Legislatures: Basic Duties', 'line' => 'src_threshold'], array_diff_key($threshold['threshold'], ['text' => true]));
        $this->assertSame(['article' => 'I', 'section' => null, 'name' => 'Individuals', 'line' => 'src_stand'], array_diff_key($c->sources($flows->get('stand-for-office'))['what'], ['text' => true]));
        $this->assertNull($c->source(['id' => 'a', 'source' => ['article' => 'IX', 'line' => 'x']]), 'no such article');
        $this->assertNull($c->source(['id' => 'a']));

        // The linter: the article exists and the line is a key of the catalogue.
        $v = app(\App\Services\Flows\FlowValidator::class);
        $this->assertSame([], $v->validate($def));
        $bad = $def;
        $bad['steps'][0]['source'] = ['article' => 'IX', 'line' => 'no_such_key'];
        $faults = implode(' ', $v->validate($bad));
        $this->assertMatchesRegularExpression('/source IX names no article or section/', $faults);
        $this->assertMatchesRegularExpression('/source line/', $faults);
        $bad['steps'][0]['source'] = ['article' => 'II', 'text' => 'x'];
        $this->assertMatchesRegularExpression('/source is \{ article, line \}/', implode(' ', $v->validate($bad)));

        // The review: where the code and the rulings moved past the text, no founding citation and no source note.
        $moved = ['ranked-ballot' => ['what', 'cast'], 'board-election' => ['cast'], 'worker-representation' => ['cast'],
            'stand-for-office' => ['phases'], 'committee-preferences' => ['what', 'how'], 'endorse-candidate' => null];
        foreach ($moved as $id => $steps) {
            foreach ($flows->get($id)['steps'] as $s) {
                if ($steps === null || in_array($s['id'], $steps, true)) {
                    $this->assertSame([], array_values(array_filter((array) ($s['cite'] ?? []), fn ($x) => str_starts_with($x, 'founding:'))), $id.'/'.$s['id']);
                    $this->assertArrayNotHasKey('source', $s, $id.'/'.$s['id']);
                }
            }
        }
        // Every source note of every flow is sound.
        $n = 0;
        foreach ($flows->all() as $one) {
            foreach ($one['steps'] as $s) {
                if (isset($s['source'])) {
                    $n++;
                    $this->assertNotNull($c->source($s), $one['id'].'/'.$s['id']);
                }
            }
        }
        $this->assertSame(6, $n);
    }

    /**
     * Work row W-0965, sentence 1: with the setting on, a step with a source shows the words of the section
     * from the committed text file, and the line that the app's rules are the ones in force.
     */
    public function test_with_the_setting_on_a_source_note_carries_the_words_of_its_section_from_the_text_file(): void
    {
        $c = app(FlowCitations::class);
        $flows = app(\App\Services\Flows\FlowRegistry::class);
        $this->assertFalse(FlowCitations::foundingShown(), 'the setting is off by default');
        $this->assertFalse((bool) (require base_path('config/flows.php'))['founding_citations'], 'the committed default is off');
        $this->assertStringContainsString("'founding_citations' => (bool) env('CGA_FLOW_FOUNDING_CITATIONS', false)", (string) file_get_contents(base_path('config/flows.php')));
        $this->assertNull($c->source($flows->get('chamber-vote')['steps'][array_search('threshold', array_column($flows->get('chamber-vote')['steps'], 'id'), true)]), 'off: no note and no words');

        config(['flows.founding_citations' => true]);
        $file = (string) file_get_contents(resource_path('flows/founding/text.txt'));
        // The step names one clause: the words of that clause, as the file holds them.
        $note = $c->sources($flows->get('chamber-vote'))['threshold'];
        $this->assertSame('Peg Quorum Requirement to Full Membership', $note['text'][0]['heading']);
        $this->assertCount(1, $note['text']);
        $this->assertSame('“Legislatures require the consent of a majority, or if explicitly stated Supermajority, of all serving members to pass bills, appointments, and other acts into law.”', $note['text'][0]['words']);
        $this->assertStringContainsString("# Peg Quorum Requirement to Full Membership\n".$note['text'][0]['words']."\n", $file);
        // Two clauses named: both, in the order of the text.
        $limits = $c->sources($flows->get('emergency-powers'))['limits']['text'];
        $this->assertSame(['Definition and Limits of Emergency Powers', 'Maximum Duration of Emergency Powers'], array_column($limits, 'heading'));
        $this->assertSame('“Unless otherwise amended, the Maximum Duration of Emergency Powers is Ninety (90) days.”', $limits[1]['words']);
        // No clause named: every clause of the section.
        $whole = $c->source(['id' => 'a', 'source' => ['article' => 'II.5', 'line' => 'x']])['text'];
        $this->assertSame(['Countback Procedure for Filling Vacancies', 'Special Elections for Vacancies'], array_column($whole, 'heading'));
        // Every source note of every flow shows words, and each word of them is in the file.
        $notes = 0;
        foreach ($flows->all() as $one) {
            foreach ($c->sources($one) as $step => $src) {
                $notes++;
                $this->assertNotSame([], $src['text'], $one['id'].'/'.$step.' shows no words');
                foreach ($src['text'] as $clause) {
                    $this->assertStringContainsString('# '.$clause['heading']."\n".$clause['words']."\n", $file, $one['id'].'/'.$step);
                }
                $this->assertSame([], app(\App\Services\Flows\FlowValidator::class)->validate($one), $one['id']);
            }
        }
        $this->assertSame(6, $notes);

        // The linter: a clause is a heading of that section, and a note names a section that has words.
        $v = app(\App\Services\Flows\FlowValidator::class);
        $bad = $flows->get('chamber-vote');
        $bad['steps'][0]['source'] = ['article' => 'II.2', 'line' => 'src_threshold', 'clause' => 'No such clause'];
        $this->assertMatchesRegularExpression('/clause No such clause is no clause heading of II\.2/', implode(' ', $v->validate($bad)));
        $bad['steps'][0]['source'] = ['article' => 'II', 'line' => 'src_threshold'];
        $this->assertMatchesRegularExpression('/source II has no words of its own/', implode(' ', $v->validate($bad)));

        // The page: the words, then the line that the app's rules are the ones in force.
        $page = (string) file_get_contents(resource_path('js/Pages/Flows/Run.vue'));
        $at = strpos($page, '<details v-if="source" class="fs-why">');
        $this->assertNotFalse($at);
        $block = substr($page, $at, (int) strpos($page, '</details>', $at) - $at);
        $this->assertStringContainsString('v-for="c in source.text"', $block);
        $this->assertStringContainsString('{{ c.heading }}', $block);
        $this->assertStringContainsString("c.words.split('\\n')", $block);
        $this->assertGreaterThan(strpos($block, 'source.text'), strpos($block, "t('cite_advisory')"), 'the line comes after the words');
        $en = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_flow.json')), true);
        $this->assertSame("The app's rules are the ones in force.", $en['cite_advisory']);
    }

    /**
     * Work row W-0965: the text file is a copy of the document. No word differs. (A change of the words is the
     * operator's alone, made in the document; then scripts/flows/founding_text.py writes the file again.)
     */
    public function test_the_text_file_holds_the_words_of_the_document_unchanged(): void
    {
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open(base_path('docs/Fair_Constitution_Labeled.docx')));
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        $doc = [];
        preg_match_all('/<w:p[ >].*?<\/w:p>/su', $xml, $paras);
        foreach ($paras[0] as $p) {
            $p = (string) preg_replace('/<w:(tab|br|cr)\b[^>]*\/>/u', ' ', $p);
            preg_match_all('/<w:t(?: [^>]*)?>([^<]*)<\/w:t>/u', $p, $runs);
            $line = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(implode('', $runs[1]), ENT_QUOTES | ENT_XML1, 'UTF-8')));
            if ($line !== '') {
                $doc[] = $line;
            }
        }
        // From the first article on, without the headings of the articles and the sections (the file writes them as keys).
        $start = array_search('Individuals - Article I', $doc, true);
        $this->assertNotFalse($start);
        $body = array_values(array_filter(array_slice($doc, $start),
            fn (string $l) => ! preg_match('/ - Article [IVX]+$/u', $l) && ! preg_match('/^Article [IVX]+ \S+ Section \d+ - /u', $l)));

        $file = [];
        $keys = [];
        foreach (preg_split('/\R/u', (string) file_get_contents(resource_path('flows/founding/text.txt'))) as $line) {
            if ($line === '' || $line[0] === ';') {
                continue;
            }
            if (str_starts_with($line, '@ ')) {
                $keys[] = substr($line, 2);

                continue;
            }
            $file[] = str_starts_with($line, '# ') ? substr($line, 2) : $line;
        }
        $this->assertSame($body, $file, 'the text file and the document differ');
        $this->assertGreaterThan(300, count($file));
        // The keys of the file are the articles and sections of the list of names, in its order.
        $this->assertSame(array_keys(app(FlowCitations::class)->articles()), $keys);
        // Every section has words. An article with sections has none of its own.
        $text = app(FlowCitations::class)->text();
        foreach ($keys as $k) {
            $hasSections = (bool) array_filter($keys, fn ($o) => str_starts_with($o, $k.'.'));
            $this->assertSame(! $hasSections, $text[$k] !== [], $k);
            foreach ($text[$k] as $clause) {
                $this->assertNotSame('', $clause['words'], $k.' / '.$clause['heading']);
            }
        }
    }

    /**
     * Work row W-0965, sentence 2: each founding citation of the flow files is kept or removed with a recorded
     * reason (resources/flows/founding/review.json). The record and the flow files are in step.
     */
    public function test_each_founding_citation_of_the_flow_files_is_kept_or_removed_with_a_recorded_reason(): void
    {
        $review = json_decode((string) file_get_contents(resource_path('flows/founding/review.json')), true);
        $rows = $review['rows'];
        $now = [];
        foreach (glob(resource_path('flows/*.json')) as $path) {
            $def = json_decode((string) file_get_contents($path), true);
            foreach ($def['steps'] ?? [] as $s) {
                foreach ((array) ($s['cite'] ?? []) as $cite) {
                    if (str_starts_with($cite, 'founding:')) {
                        $now[] = basename($path, '.json').'|'.$s['id'].'|'.$cite;
                    }
                }
            }
        }
        $by = ['kept' => [], 'removed' => [], 'added' => []];
        $seen = [];
        $c = app(FlowCitations::class);
        foreach ($rows as $r) {
            $this->assertSame(['flow', 'step', 'cite', 'decision', 'reason'], array_keys($r));
            $this->assertArrayHasKey($r['decision'], $by, json_encode($r));
            $this->assertGreaterThan(10, mb_strlen(trim($r['reason'])), 'a reason in words: '.json_encode($r));
            $this->assertNull($c->fault($r['cite']), $r['cite']);
            $id = $r['flow'].'|'.$r['step'].'|'.$r['cite'];
            $this->assertArrayNotHasKey($id, $seen, 'one row for each citation: '.$id);
            $seen[$id] = true;
            $by[$r['decision']][] = $id;
        }
        // Every citation in the flow files has a row that keeps it, and every removed one is gone.
        sort($now);
        $stay = array_merge($by['kept'], $by['added']);
        sort($stay);
        $this->assertSame($stay, $now, 'a founding citation of a flow file has no row in resources/flows/founding/review.json, or a kept row is not in its flow');
        $this->assertSame([], array_values(array_intersect($by['removed'], $now)));
        // The count of the review: all that the flow files held on the day of the review.
        $this->assertSame(['reviewed' => count($by['kept']) + count($by['removed']), 'kept' => count($by['kept']), 'removed' => count($by['removed']),
            'added' => count($by['added']), 'in_the_flow_files_now' => count($now)], $review['counts']);
        $this->assertSame(170, $review['counts']['reviewed']);
        $this->assertGreaterThanOrEqual(143, $review['counts']['reviewed'], 'the row named 143 citations; no citation was left out');
        // A kept citation names a section or an article that has words: its reason names the clause.
        $text = $c->text();
        foreach (array_merge($by['kept'], $by['added']) as $id) {
            $key = substr(explode('|', $id)[2], strlen('founding:'));
            $this->assertNotSame([], $text[$key] ?? [], $id.' is kept and names no words');
        }
        foreach ($rows as $r) {
            if ($r['decision'] === 'removed') {
                continue;
            }
            $key = substr($r['cite'], strlen('founding:'));
            $named = array_filter(array_column($text[$key], 'heading'), fn (string $h) => str_contains($r['reason'], $h)
                || str_contains($r['reason'], (string) preg_replace('/ (of|for|on) .*$/', '', $h)));
            $this->assertNotSame([], $named, 'the reason of a kept citation names a clause of '.$key.': '.json_encode($r));
        }
    }

    public function test_a_bad_id_is_a_fault_and_resolves_to_nothing(): void
    {
        $c = app(FlowCitations::class);
        foreach (['Art. II', 'law:', 'law:no_such_kind', 'founding:IX', 'founding:II.99', 'founding:ii'] as $bad) {
            $this->assertNotNull($c->fault($bad), $bad);
            $this->assertSame([], $c->resolve($bad), $bad);
        }
        foreach (['law:ordinary', 'law:'.Str::uuid(), 'founding:VII', 'founding:V.3'] as $good) {
            $this->assertNull($c->fault($good), $good);
        }
    }
}
