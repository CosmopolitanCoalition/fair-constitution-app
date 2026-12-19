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

        // The data path holds numbers and names only: no article text anywhere in it.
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
        $this->assertSame(['threshold' => ['article' => 'II', 'section' => 2, 'name' => 'Legislatures: Basic Duties', 'line' => 'src_threshold']], $c->sources($def));
        $this->assertSame(['article' => 'I', 'section' => null, 'name' => 'Individuals', 'line' => 'src_stand'], $c->sources($flows->get('stand-for-office'))['what']);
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
