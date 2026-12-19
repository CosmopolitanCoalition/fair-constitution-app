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
