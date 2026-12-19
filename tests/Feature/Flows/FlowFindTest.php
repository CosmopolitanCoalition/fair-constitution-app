<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Find\FlowFind;
use App\Services\Flows\Find\FlowLessons;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\Offers\LessonPractice;
use App\Services\Flows\Spoken\SpokenFlows;
use App\Services\Flows\Spoken\SpokenIntents;
use App\Services\Flows\Spoken\SpokenLexicon;
use App\Services\Flows\Spoken\SpokenWords;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Lane GF13: find the right guide from free text (App\Services\Flows\Find).
 *
 *   - the ranking: the spoken matcher's guide first, then names and keywords, the start of a word,
 *     the line on what a guide teaches; a guide no word fits is not listed;
 *   - typed and spoken words agree: for 20 phrases the finder's first guide is the guide the spoken
 *     path opens (one matching owner, Find\FlowMatch);
 *   - the language: the person's own catalogue text, English when the language has none;
 *   - the page boost and the person's roles;
 *   - privacy: only guides a person may see, and no run or progress row in any result;
 *   - GET /api/flows/find for a guest and for a person; the lessons beside their guides.
 *
 * Runs on the sqlite fixture connection (Concerns/CivicFlowFixture).
 */
class FlowFindTest extends TestCase
{
    use CivicFlowFixture;

    /** Said words and the guide the spoken path opens for each. */
    private const PHRASES = [
        'How do I sign a petition?' => 'sign-petition',
        'Teach me to sign a petition' => 'sign-petition',
        'Practice a chamber vote.' => 'chamber-vote',
        'Help me make a routine.' => 'make-routine',
        'How do I pair a screen?' => 'pair-screen',
        'Start the hearing guide' => 'court-hearing',
        'Teach me to vote' => 'ranked-ballot',
        'Practice a committee meeting.' => 'committee-meeting',
        'How do I become a resident?' => 'become-resident',
        'How do I stand for office?' => 'stand-for-office',
        'Practice the board chair vote' => 'board-chair-vote',
        'Teach me to add a task' => 'add-task',
        'How do I file an appeal?' => 'file-appeal',
        'Practice jury service' => 'jury-service',
        'How do I propose a bill?' => 'propose-bill',
        'Teach me to certify an election' => 'certify-election',
        'Practice an executive order' => 'executive-order',
        'How do I start a petition?' => 'start-petition',
        'Practice emergency powers' => 'emergency-powers',
        'Walk me through a court hearing' => 'court-hearing',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCivic([]);
        SpokenLexicon::forget();
    }

    protected function tearDown(): void
    {
        SpokenLexicon::forget();
        LessonPractice::reset();
        $this->dropCivic();
        parent::tearDown();
    }

    private function ids(array $found): array
    {
        return array_column($found, 'id');
    }

    public function test_typed_and_spoken_words_reach_the_same_guide(): void
    {
        $this->assertCount(20, self::PHRASES);
        $find = app(FlowFind::class);
        $spoken = app(SpokenFlows::class)->spokenFlows();
        $words = app(SpokenWords::class);
        foreach (self::PHRASES as $phrase => $id) {
            // The spoken path, as SpokenFlows::openTurn reads a turn outside a flow.
            $intent = SpokenIntents::parse($phrase);
            $this->assertSame('start', $intent['kind'] ?? null, $phrase.': the voice opens a guide');
            $this->assertSame(['one', [$id]], SpokenIntents::resolve($intent['name'], $spoken, $words, ! empty($intent['loose'])), $phrase.': spoken');
            // The same words typed.
            $found = $find->find($phrase, null, [], 'en', []);
            $this->assertSame($id, $found[0]['id'] ?? null, $phrase.': typed gives '.json_encode($this->ids($found)));
            $this->assertGreaterThanOrEqual(FlowFind::SAID, $found[0]['score']);
        }
    }

    public function test_the_ranking_rule(): void
    {
        $find = app(FlowFind::class);
        // A whole spoken name wins: "petition" is a spoken name of sign-petition; start-petition fits the word too.
        $this->assertSame(['sign-petition', 'start-petition'], array_slice($this->ids($find->find('petition', null, [], 'en', [])), 0, 2));
        // A keyword names a guide no title names.
        $this->assertSame('advocate-first-case', $find->find('lawyer', null, [], 'en', [])[0]['id']);
        $this->assertSame('pair-screen', $find->find('my tv', null, [], 'en', [])[0]['id']);
        // The start of a word.
        $petit = $this->ids($find->find('petit', null, [], 'en', []));
        $this->assertEqualsCanonicalizing(['sign-petition', 'start-petition'], array_slice($petit, 0, 2));
        // The line on what the guide teaches: "threshold" is in no name.
        $this->assertContains('sign-petition', $this->ids($find->find('threshold', null, [], 'en', [])));
        // Words that name nothing find nothing, and question words alone find nothing.
        $this->assertSame([], $find->find('the piano piece', null, [], 'en', []));
        $this->assertSame([], $find->find('what can I do', null, [], 'en', []));
        $this->assertSame([], $find->find('   ', null, [], 'en', []));
        // Every word that fits counts: "rank committees" puts committee-preferences first.
        $this->assertSame('committee-preferences', $find->find('rank my committees', null, [], 'en', [])[0]['id']);
        // At most MAX results, best first.
        $many = $find->find('vote', null, [], 'en', []);
        $this->assertLessThanOrEqual(FlowFind::MAX, count($many));
        $scores = array_column($many, 'score');
        $sorted = $scores;
        rsort($sorted);
        $this->assertSame($sorted, $scores);
        // The scoring of one word.
        $this->assertSame(FlowFind::NAME_WORD, FlowFind::termScore('petition', ['sign', 'petition'], []));
        $this->assertSame(FlowFind::NAME_START, FlowFind::termScore('peti', ['sign', 'petition'], []));
        $this->assertSame(FlowFind::TEXT_WORD, FlowFind::termScore('thresh', [], ['threshold']));
        $this->assertSame(0, FlowFind::termScore('pe', ['petition'], []), 'a start of two letters is no match');
    }

    public function test_a_guide_of_the_page_and_a_guide_for_the_persons_role_rank_higher(): void
    {
        $find = app(FlowFind::class);
        $plain = $find->find('petit', null, [], 'en', []);
        $here = $find->find('petit', null, ['civic.petitions.create'], 'en', []);
        $this->assertSame('start-petition', $here[0]['id'], 'the guide placed on this page first');
        $score = fn ($list, $id) => collect($list)->firstWhere('id', $id)['score'];
        $this->assertSame($score($plain, 'start-petition') + FlowFind::PLACE, $score($here, 'start-petition'));
        $this->assertSame($score($plain, 'sign-petition'), $score($here, 'sign-petition'));

        $mine = collect($find->find('vote', null, [], 'en', ['R-09']))->keyBy('id');
        $none = collect($find->find('vote', null, [], 'en', []))->keyBy('id');
        $this->assertTrue($mine['chamber-vote']['mine']);
        $this->assertFalse($none['chamber-vote']['mine']);
        $this->assertSame($none['chamber-vote']['score'] + FlowFind::MINE, $mine['chamber-vote']['score']);
    }

    public function test_the_persons_language_and_english_when_the_language_has_none(): void
    {
        $find = app(FlowFind::class);
        // A language with no catalogue of its own reads English.
        $this->assertSame('sign-petition', $find->find('sign a petition', null, [], 'zz', [])[0]['id']);

        $dir = storage_path('framework/testing/flow-find-'.Str::random(6));
        try {
            File::copyDirectory(resource_path('js/i18n/locales/en'), $dir.'/en');
            File::ensureDirectoryExists($dir.'/xx');
            file_put_contents($dir.'/xx/c_flow_leg.json', json_encode(['pt_title' => 'Firmar una peticion', 'pt_learn' => 'Que es una peticion y que cuenta tu firma.']));
            $this->app->instance(SpokenWords::class, new SpokenWords($dir));
            SpokenLexicon::forget();
            $find = app(FlowFind::class);
            $this->assertSame('sign-petition', $find->find('firmar una peticion', null, [], 'xx', [])[0]['id'], 'the title in the language');
            $this->assertSame('sign-petition', $find->find('firma', null, [], 'xx', [])[0]['id'], 'the learn line in the language');
            $this->assertSame('sign-petition', $find->find('sign a petition', null, [], 'xx', [])[0]['id'], 'English words still find it');
            $this->assertSame('en', app()->getLocale(), 'the locale of the request is put back');
        } finally {
            File::deleteDirectory($dir);
            SpokenLexicon::forget();
        }
    }

    public function test_only_guides_a_person_may_see_and_no_row_of_any_person(): void
    {
        $this->assertFalse(FlowFind::maySee(['listed' => false, 'holders' => ['person'], 'audience' => ['anyone']]));
        $this->assertFalse(FlowFind::maySee(['holders' => ['box'], 'audience' => ['anyone']]));
        $this->assertFalse(FlowFind::maySee(['holders' => ['person'], 'audience' => ['box']]));
        $this->assertTrue(FlowFind::maySee(['holders' => ['person'], 'audience' => ['R-09']]));
        $this->assertTrue(FlowFind::maySee(['holders' => ['person'], 'audience' => ['person']]));
        $visible = array_keys(app(FlowFind::class)->visible());
        $this->assertNotContains('first-start', $visible, 'the first start has no card');
        $this->assertNotContains('first-start', $this->ids(app(FlowFind::class)->find('first start', null, [], 'en', [])));

        // Another person's open run is not in any result: a result is the flow file's own data.
        $ann = $this->person('Ann');
        $bo = $this->person('Bo');
        DB::table('flow_runs')->insert(['id' => (string) Str::uuid(), 'flow_id' => 'sign-petition', 'flow_version' => 1, 'holder' => 'user:'.$bo->id,
            'user_id' => $bo->id, 'mode' => 'practice', 'subject_ref' => '', 'at' => 'what', 'answers' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($ann);
        $guides = $this->getJson('/api/flows/find?q='.rawurlencode('sign a petition'))->assertOk()->json('guides');
        $this->assertSame('sign-petition', $guides[0]['id']);
        $this->assertSame(['id', 'catalogue', 'title', 'learn', 'minutes', 'group', 'mine', 'starter', 'score', 'real', 'practice', 'href', 'practice_href'], array_keys($guides[0]));
        $this->assertTrue($guides[0]['starter']);
        $this->assertStringNotContainsString((string) $bo->id, json_encode($guides));
        $this->assertSame([], $this->reported);
    }

    public function test_the_address_for_a_guest_and_its_checks(): void
    {
        $guides = $this->getJson('/api/flows/find?q='.rawurlencode('how do I pair a screen').'&places[]=settings.interfaces.devices.empty')->assertOk()->json('guides');
        $this->assertSame('pair-screen', $guides[0]['id']);
        $this->assertSame([], $this->getJson('/api/flows/find')->assertOk()->json('guides'));
        $this->getJson('/api/flows/find?q=vote&places[]=Not%20A%20Place')->assertStatus(422);
        $this->getJson('/api/flows/find?q='.str_repeat('a', 201))->assertStatus(422);
    }

    public function test_the_starters_and_the_keywords_are_data_in_the_flow_files(): void
    {
        $defs = app(FlowRegistry::class)->all();
        $starters = array_keys(array_filter($defs, fn ($d) => ($d['starter'] ?? false) === true));
        sort($starters);
        $this->assertSame(['become-resident', 'ranked-ballot', 'sign-petition'], $starters);
        $cards = collect(app(\App\Services\Flows\FlowLaunch::class)->all(null))->keyBy('id');
        $this->assertTrue($cards['ranked-ballot']['starter']);
        $this->assertFalse($cards['chamber-vote']['starter']);
        $lint = app(\App\Services\Flows\FlowValidator::class);
        foreach ($defs as $id => $def) {
            $this->assertSame([], array_values(array_filter($lint->validate($def, $id.'.json'), fn ($f) => str_contains($f, 'keywords') || str_contains($f, 'starter'))), $id);
        }
        $base = $defs['sign-petition'];
        $this->assertNotEmpty(array_filter($lint->validate(['keywords' => ['Not Lower']] + $base), fn ($f) => str_contains($f, 'keywords')));
        $this->assertNotEmpty(array_filter($lint->validate(['starter' => 'yes'] + $base), fn ($f) => str_contains($f, 'starter is true or false')));
        $this->assertNotEmpty(array_filter($lint->validate(['modes' => ['real'], 'practice' => null] + $base), fn ($f) => str_contains($f, 'starter guide')));
    }

    public function test_a_lesson_that_names_a_guide_as_its_practice_is_listed_with_it(): void
    {
        Schema::dropIfExists('education_modules');
        Schema::dropIfExists('education_tracks');
        Schema::create('education_tracks', function ($t) {
            $t->uuid('id')->primary();
            $t->string('key');
            $t->string('title')->nullable();
            $t->string('status');
            $t->integer('ordering')->default(0);
            $t->timestampTz('deleted_at')->nullable();
        });
        Schema::create('education_modules', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('track_id');
            $t->string('key');
            $t->string('title')->nullable();
            $t->string('status');
            $t->integer('ordering')->default(0);
            $t->string('practice_flow', 40)->nullable();
            $t->timestampTz('deleted_at')->nullable();
        });
        LessonPractice::reset();
        $track = (string) Str::uuid();
        DB::table('education_tracks')->insert(['id' => $track, 'key' => 'civic', 'title' => 'c_x.t', 'status' => 'live']);
        DB::table('education_modules')->insert([
            ['id' => (string) Str::uuid(), 'track_id' => $track, 'key' => 'petitions', 'title' => 'c_x.p', 'status' => 'live', 'ordering' => 1, 'practice_flow' => 'sign-petition', 'deleted_at' => null],
            ['id' => (string) Str::uuid(), 'track_id' => $track, 'key' => 'old', 'title' => 'c_x.o', 'status' => 'live', 'ordering' => 2, 'practice_flow' => 'sign-petition', 'deleted_at' => now()],
            ['id' => (string) Str::uuid(), 'track_id' => $track, 'key' => 'ghost', 'title' => 'c_x.g', 'status' => 'live', 'ordering' => 3, 'practice_flow' => 'no-such-flow', 'deleted_at' => null],
            ['id' => (string) Str::uuid(), 'track_id' => $track, 'key' => 'plain', 'title' => 'c_x.n', 'status' => 'live', 'ordering' => 4, 'practice_flow' => null, 'deleted_at' => null],
        ]);
        $this->assertSame(['sign-petition' => [['track' => 'civic', 'module' => 'petitions', 'title' => 'c_x.p', 'href' => '/learn/civic/petitions']]],
            app(FlowLessons::class)->byFlow());
    }
}
