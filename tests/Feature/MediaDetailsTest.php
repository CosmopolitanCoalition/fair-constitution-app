<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Media\Details\DetailsProvider;
use App\Services\Media\Details\MediaDetails;
use App\Services\Media\Details\NameCleaner;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane media-details (W-0727): film and show details and art from an online catalogue, under the
 * owner's own key. Album cover art and artist details come from a music catalogue that needs no
 * key, after the owner turns that source on (the last four tests; the catalogue address is faked).
 *
 * Lane media-details (W-0727), first part: film and show details, under the owner's own key. A fake catalogue stands in for the real one; one test drives the real
 * connector against a faked catalogue address. Runs on the sqlite fixture connection with a
 * minimal users table. No outside service is called.
 */
class MediaDetailsTest extends TestCase
{
    /** The folders made for one test, removed after it. */
    private array $folders = [];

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
        foreach (['2026_09_14_120000_user_media_prefs', '2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table',
            '2026_12_03_120000_create_personal_notes_table', '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_12_230000_credential_types',
            '2026_12_13_120000_create_households', '2026_12_16_110000_create_assistant_refusals_table', '2026_12_16_120000_create_assistant_tool_switches',
            '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_100000_create_item_audiences', '2026_12_27_150000_create_music_library_tables',
            '2026_12_29_160000_create_media_details_tables', '2027_01_28_130000_media_details_artist_info'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['media_details.delay_ms' => 0, 'media_details.music_gap_ms' => 0, 'media_details.music_api' => '', 'media_details.music_cover_base' => '',
            'media_details.user_agent' => '', 'assistant.endpoint' => null, 'assistant.model' => null]);
        Cache::flush();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        // The page test renders the root view. A test box has no built front end.
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->folders) as $dir) {
            $this->wipe($dir);
        }
        parent::tearDown();
    }

    private function wipe(string $dir): void
    {
        foreach (glob($dir.DIRECTORY_SEPARATOR.'*') ?: [] as $path) {
            is_dir($path) ? $this->wipe($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A media folder with these files, connected for the person. Returns the folder. */
    private function library(User $u, array $files): string
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mdt-'.Str::lower(Str::random(10));
        mkdir($dir);
        $this->folders[] = $dir;
        foreach ($files as $rel => $body) {
            $abs = $dir.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $rel);
            if (! is_dir(dirname($abs))) {
                mkdir(dirname($abs), 0777, true);
            }
            file_put_contents($abs, $body);
        }
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => 'media', 'config' => json_encode(['root_path' => $dir]),
            'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);

        return $dir;
    }

    /** The standard folder: a film with no art, a film in its own folder with its own poster, a show and an album. */
    private function standardLibrary(User $u): string
    {
        return $this->library($u, [
            'The.Long.Road.1999.1080p.BluRay.x264.mkv' => str_repeat("\x00", 64),
            'Films/Quiet Harbor (2004)/movie.mkv' => str_repeat("\x00", 64),
            'Films/Quiet Harbor (2004)/movie-poster.jpg' => "\xFF\xD8\xFFlocal-art",
            'Films/Quiet Harbor (2004)/movie-sample.mkv' => str_repeat("\x00", 16),
            'Shows/Night Watch/Season 1/Night.Watch.S01E01.mkv' => str_repeat("\x00", 64),
            'Shows/Night Watch/Season 1/Night.Watch.S01E02.mkv' => str_repeat("\x00", 64),
            'Music/Ann Band/Night Songs/01 Blue.mp3' => str_repeat("\x00", 40),
        ]);
    }

    /**
     * A fake catalogue bound in place of the real one. It keeps every call it gets. "limits" is a
     * list of answers for the next searches: true answers "wait".
     */
    private function fakeCatalogue(): object
    {
        $fake = new class implements DetailsProvider
        {
            public array $calls = [];

            public array $limits = [];

            public bool $key = true;

            private array $entries = [
                'a1' => ['film', 'The Long Road', 1999],
                'a9' => ['film', 'The Long Road', 1962],
                'b2' => ['film', 'The Other Road', 2001],
                'c3' => ['film', 'Quiet Harbor', 2004],
                's1' => ['show', 'Night Watch', 2010],
            ];

            public function id(): string
            {
                return 'fake';
            }

            public function name(): string
            {
                return 'Fake catalogue';
            }

            public function kinds(): array
            {
                return ['film', 'show'];
            }

            public function attribution(): ?array
            {
                return ['text' => 'Details from the fake catalogue.', 'link' => null];
            }

            public function hasKey(string $userId): bool
            {
                return $this->key;
            }

            public function search(string $userId, string $kind, string $title, ?int $year): array
            {
                $this->calls[] = ['search', $kind, $title, $year];
                if ($this->limits !== [] && array_shift($this->limits) === true) {
                    return ['status' => 'limited', 'retry_after' => 30, 'results' => []];
                }
                $out = [];
                foreach ($this->entries as $ref => [$k, $name, $y]) {
                    if ($k === $kind && str_contains(strtolower($name), strtolower($title))) {
                        $out[] = ['ref' => $ref, 'title' => $name, 'year' => $y, 'summary' => null];
                    }
                }

                return ['status' => 'ok', 'retry_after' => null, 'results' => $out];
            }

            public function details(string $userId, string $kind, string $ref): array
            {
                $this->calls[] = ['details', $kind, $ref];
                [$k, $name, $y] = $this->entries[$ref];

                return ['status' => 'ok', 'retry_after' => null, 'details' => [
                    'title' => $name, 'year' => $y, 'plot' => 'The story of '.$name.'.',
                    'people' => [['name' => 'Ann Director', 'role' => 'Director'], ['name' => 'Bo Actor', 'role' => 'Lead']], 'artist' => null,
                    'poster_url' => 'https://art.example.test/'.$ref.'-poster.jpg', 'backdrop_url' => 'https://art.example.test/'.$ref.'-backdrop.jpg',
                ]];
            }

            public function art(string $userId, string $url): array
            {
                $this->calls[] = ['art', $url];

                return ['status' => 'ok', 'retry_after' => null, 'bytes' => "\xFF\xD8\xFF\xE0".$url];
            }

            /** @return list<array<int, mixed>> the calls of one kind */
            public function of(string $what): array
            {
                return array_values(array_filter($this->calls, fn ($c) => $c[0] === $what));
            }
        };
        $this->app->instance(DetailsProvider::class, $fake);

        return $fake;
    }

    private function item(User $u, string $kind, string $path): object
    {
        $row = DB::table('media_details')->where('user_id', $u->id)->where('kind', $kind)->where('path', $path)->first();
        $this->assertNotNull($row, "No $kind row for $path.");

        return $row;
    }

    // ── The tests ────────────────────────────────────────────────────────────────────────────

    public function test_names_are_cleaned_into_a_title_and_a_year(): void
    {
        $this->assertSame(['title' => 'The Long Road', 'year' => 1999], NameCleaner::parse('The.Long.Road.1999.1080p.BluRay.x264.mkv'));
        $this->assertSame(['title' => '1917', 'year' => 2019], NameCleaner::parse('1917 (2019).mp4'));
        $this->assertSame(['title' => 'Quiet Harbor', 'year' => null], NameCleaner::parse('Quiet_Harbor.720p.WEB-DL'));
        $this->assertTrue(NameCleaner::isEpisode('Night.Watch.S01E02'));
        $this->assertFalse(NameCleaner::isEpisode('The Long Road'));
        $this->assertTrue(NameCleaner::isSeasonFolder('Season 1'));
        $this->assertSame('a1', MediaDetails::best([['ref' => 'a9', 'title' => 'The Long Road', 'year' => 1962, 'summary' => null], ['ref' => 'a1', 'title' => 'The Long Road', 'year' => 1999, 'summary' => null]], 'The Long Road', 1999)['ref']);
    }

    public function test_a_film_with_no_art_gets_details_and_a_stored_poster(): void
    {
        $fake = $this->fakeCatalogue();
        $ann = $this->person('ann@example.test');
        $dir = $this->standardLibrary($ann);

        // The test queue runs the whole run inside the request: one step per job.
        $this->actingAs($ann)->postJson('/workspace/media/details/start')->assertOk()->assertJsonPath('run.state', 'done');

        $film = $this->item($ann, 'film', 'The.Long.Road.1999.1080p.BluRay.x264.mkv');
        $this->assertSame(['matched', 'The Long Road', 1999, 'a1'], [(string) $film->state, (string) $film->title, (int) $film->year, (string) $film->provider_ref]);
        $this->assertSame('The story of The Long Road.', $film->plot);
        $this->assertSame('Ann Director', json_decode($film->people, true)[0]['name']);
        $this->assertContains(['search', 'film', 'The Long Road', 1999], $fake->calls);

        // The poster is stored in the owner's folder beside the film, with the name the media page shows.
        $poster = $dir.DIRECTORY_SEPARATOR.'The.Long.Road.1999.1080p.BluRay.x264-poster.jpg';
        $this->assertFileExists($poster);
        $this->assertStringStartsWith("\xFF\xD8\xFF", (string) file_get_contents($poster));
        $this->assertStringContainsString('a1-poster.jpg', (string) file_get_contents($poster));
        $this->assertSame('The.Long.Road.1999.1080p.BluRay.x264-poster.jpg', $film->poster_path);
        $this->assertTrue((bool) $film->poster_downloaded);
        $this->assertFileExists($dir.DIRECTORY_SEPARATOR.'The.Long.Road.1999.1080p.BluRay.x264-fanart.jpg');
        $this->actingAs($ann)->get("/workspace/media/details/{$film->id}/art/poster")->assertOk();

        // A film in its own folder is named by the folder. Its own poster stays and is used.
        $harbor = $this->item($ann, 'film', 'Films/Quiet Harbor (2004)/movie.mkv');
        $this->assertSame(['Quiet Harbor', 2004, 'matched'], [(string) $harbor->query_title, (int) $harbor->query_year, (string) $harbor->state]);
        $this->assertSame('Films/Quiet Harbor (2004)/movie-poster.jpg', $harbor->poster_path);
        $this->assertFalse((bool) $harbor->poster_downloaded);
        $this->assertSame("\xFF\xD8\xFFlocal-art", file_get_contents($dir.'/Films/Quiet Harbor (2004)/movie-poster.jpg'));
        $this->assertNotContains(['art', 'https://art.example.test/c3-poster.jpg'], $fake->calls);
        $this->assertSame(0, DB::table('media_details')->where('path', 'like', '%sample%')->count(), 'A sample is not an item.');

        // Two episodes give one show: the show folder, above the season folder.
        $show = $this->item($ann, 'show', 'Shows/Night Watch');
        $this->assertSame(['Night Watch', 'matched'], [(string) $show->query_title, (string) $show->state]);
        $this->assertFileExists($dir.'/Shows/Night Watch/folder.jpg');
        $this->assertSame(1, DB::table('media_details')->where('kind', 'show')->count());

        // The fake catalogue has no albums. The album keeps its artist from the folder and waits.
        $album = $this->item($ann, 'album', 'Music/Ann Band/Night Songs');
        $this->assertSame(['pending', 'Ann Band', 'Night Songs'], [(string) $album->state, (string) $album->artist, (string) $album->query_title]);

        $state = $this->actingAs($ann)->getJson('/workspace/media/details/state')->assertOk();
        $state->assertJsonPath('run.found', 4)->assertJsonPath('run.looked', 3)->assertJsonPath('run.left', 0)->assertJsonPath('run.seconds_left', 0)
            ->assertJsonPath('run.key', true)->assertJsonPath('run.provider.attribution.text', 'Details from the fake catalogue.')->assertJsonPath('list.total', 4);

        // A second run looks up nothing that is known.
        $before = count($fake->of('search'));
        $this->actingAs($ann)->postJson('/workspace/media/details/start')->assertOk()->assertJsonPath('run.state', 'done');
        $this->assertCount($before, $fake->of('search'));
    }

    public function test_a_wrong_match_is_replaced_and_can_be_cleared(): void
    {
        $fake = $this->fakeCatalogue();
        $ann = $this->person('ann@example.test');
        $dir = $this->standardLibrary($ann);
        $this->actingAs($ann)->postJson('/workspace/media/details/start')->assertOk();
        $film = $this->item($ann, 'film', 'The.Long.Road.1999.1080p.BluRay.x264.mkv');
        $poster = $dir.DIRECTORY_SEPARATOR.'The.Long.Road.1999.1080p.BluRay.x264-poster.jpg';

        // The person searches with other words and picks another result.
        $this->actingAs($ann)->getJson("/workspace/media/details/{$film->id}/candidates?q=".rawurlencode('Other Road'))
            ->assertOk()->assertJsonPath('results.0.ref', 'b2')->assertJsonPath('results.0.title', 'The Other Road');
        $this->actingAs($ann)->postJson("/workspace/media/details/{$film->id}/match", ['ref' => 'b2'])->assertOk()
            ->assertJsonPath('item.title', 'The Other Road')->assertJsonPath('item.state', 'picked')->assertJsonPath('item.picked', true);
        $this->assertStringContainsString('b2-poster.jpg', (string) file_get_contents($poster), 'The old poster is replaced.');
        $this->assertStringNotContainsString('a1-poster.jpg', (string) file_get_contents($poster));

        // A run leaves a picked item alone.
        $this->actingAs($ann)->postJson('/workspace/media/details/start')->assertOk();
        $this->assertSame('The Other Road', DB::table('media_details')->where('id', $film->id)->value('title'));

        // Clear removes the details and the pictures this node stored. The person's own poster stays.
        $this->actingAs($ann)->postJson("/workspace/media/details/{$film->id}/clear")->assertOk()
            ->assertJsonPath('item.state', 'cleared')->assertJsonPath('item.title', null)->assertJsonPath('item.poster', null);
        $this->assertFileDoesNotExist($poster);
        $harbor = $this->item($ann, 'film', 'Films/Quiet Harbor (2004)/movie.mkv');
        $this->actingAs($ann)->postJson("/workspace/media/details/{$harbor->id}/clear")->assertOk();
        $this->assertFileExists($dir.'/Films/Quiet Harbor (2004)/movie-poster.jpg');
        $this->assertSame('Films/Quiet Harbor (2004)/movie-poster.jpg', DB::table('media_details')->where('id', $harbor->id)->value('poster_path'));

        // An album is not in this catalogue, so it has no other results.
        $album = $this->item($ann, 'album', 'Music/Ann Band/Night Songs');
        $this->actingAs($ann)->getJson("/workspace/media/details/{$album->id}/candidates")->assertStatus(422);
        $this->actingAs($ann)->postJson("/workspace/media/details/{$film->id}/match", ['ref' => '../x'])->assertStatus(422);
    }

    public function test_no_key_means_no_call(): void
    {
        // The real catalogue connector, with no key saved.
        Http::fake();
        $ann = $this->person('ann@example.test');
        $this->standardLibrary($ann);

        $this->actingAs($ann)->getJson('/workspace/media/details/state')->assertOk()->assertJsonPath('run.key', false)
            ->assertJsonPath('run.provider.id', 'tmdb')->assertJsonPath('run.state', 'none');
        $this->assertNotEmpty($this->actingAs($ann)->getJson('/workspace/media/details/state')->json('run.provider.attribution.text'), 'The page has a place for the attribution line.');
        $said = $this->actingAs($ann)->postJson('/workspace/media/details/start')->assertStatus(422)->json('message');
        $this->assertStringContainsString('key', (string) $said);

        // A run that was going on when the key was removed stops at its next step, with no call.
        DB::table('media_detail_runs')->insert(['user_id' => $ann->id, 'state' => 'looking', 'pending' => '[]', 'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('media_details')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'item_key' => hash('sha256', 'film:x.mkv'), 'kind' => 'film', 'path' => 'x.mkv',
            'query_title' => 'X', 'state' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(['more' => false, 'wait_ms' => 0], app(MediaDetails::class)->step((string) $ann->id));
        $this->assertSame('stopped', DB::table('media_detail_runs')->where('user_id', $ann->id)->value('state'));
        $this->assertSame('pending', DB::table('media_details')->where('user_id', $ann->id)->value('state'));
        Http::assertNothingSent();

        // The media library works as before.
        $this->actingAs($ann)->get('/workspace/media')->assertOk();
    }

    public function test_the_real_connector_sends_the_owner_key_in_a_header_never_in_the_address(): void
    {
        Http::fake([
            'https://api.themoviedb.org/3/search/movie*' => Http::response(['results' => [['id' => 603, 'title' => 'The Long Road', 'release_date' => '1999-03-31', 'overview' => 'A road.']]]),
            'https://api.themoviedb.org/3/movie/603*' => Http::response(['id' => 603, 'title' => 'The Long Road', 'release_date' => '1999-03-31', 'overview' => 'A long road.',
                'poster_path' => '/abcPoster.jpg', 'backdrop_path' => null, 'credits' => ['cast' => [['name' => 'Bo Actor', 'character' => 'Driver']], 'crew' => [['name' => 'Ann Director', 'job' => 'Director']]]]),
            'https://image.tmdb.org/*' => Http::response("\xFF\xD8\xFF\xE0tmdb-art", 200),
            '*' => Http::response([], 404),
        ]);
        $ann = $this->person('ann@example.test');
        $dir = $this->library($ann, ['The.Long.Road.1999.mkv' => str_repeat("\x00", 64)]);
        $this->actingAs($ann)->putJson('/connections/services/tmdb', ['config' => [], 'secret_value' => 'tmdb-token-1'])->assertNoContent();
        $this->actingAs($ann)->postJson('/workspace/media/details/start')->assertOk()->assertJsonPath('run.state', 'done');

        $film = $this->item($ann, 'film', 'The.Long.Road.1999.mkv');
        $this->assertSame(['matched', 'A long road.', '603'], [(string) $film->state, (string) $film->plot, (string) $film->provider_ref]);
        $this->assertSame([['name' => 'Ann Director', 'role' => 'Director'], ['name' => 'Bo Actor', 'role' => 'Driver']], json_decode($film->people, true));
        $this->assertSame("\xFF\xD8\xFF\xE0tmdb-art", file_get_contents($dir.DIRECTORY_SEPARATOR.'The.Long.Road.1999-poster.jpg'));
        Http::assertSent(fn (OutRequest $r) => str_starts_with($r->url(), 'https://api.themoviedb.org/3/search/movie')
            && $r->hasHeader('Authorization', 'Bearer tmdb-token-1') && $r['query'] === 'The Long Road' && (string) $r['year'] === '1999');
        Http::assertSent(fn (OutRequest $r) => $r->url() === 'https://image.tmdb.org/t/p/w500/abcPoster.jpg');
        Http::assertNotSent(fn (OutRequest $r) => str_contains($r->url(), 'tmdb-token-1'));
    }

    public function test_the_run_resumes_after_a_stop(): void
    {
        $fake = $this->fakeCatalogue();
        $ann = $this->person('ann@example.test');
        $this->library($ann, [
            'The Long Road (1999).mkv' => str_repeat("\x00", 64),
            'Other.Road.2001.mkv' => str_repeat("\x00", 64),
            'Quiet Harbor 2004.mkv' => str_repeat("\x00", 64),
        ]);
        $uid = (string) $ann->id;
        $details = app(MediaDetails::class);

        // The page only starts the run. Each step is a job; here the steps are taken one by one.
        Bus::fake();
        $this->actingAs($ann)->postJson('/workspace/media/details/start')->assertOk()->assertJsonPath('run.state', 'finding');
        $this->assertSame(['more' => true, 'wait_ms' => 0], $details->step($uid));
        $this->assertSame('looking', DB::table('media_detail_runs')->where('user_id', $uid)->value('state'));
        $this->assertSame(3, (int) DB::table('media_detail_runs')->where('user_id', $uid)->value('found'));

        // Items are looked up in the order they were found, then by path. The first one is found. The catalogue then asks to wait.
        $fake->limits = [false, true];
        $this->assertTrue($details->step($uid)['more']);
        $limited = $details->step($uid);
        $this->assertSame([true, 30000], [$limited['more'], $limited['wait_ms']]);
        $this->assertSame('waiting', DB::table('media_detail_runs')->where('user_id', $uid)->value('state'));
        $calls = count($fake->calls);

        // While it waits, a step calls nothing.
        $this->assertTrue($details->step($uid)['more']);
        $this->assertCount($calls, $fake->calls);
        $this->actingAs($ann)->getJson('/workspace/media/details/state')->assertOk()->assertJsonPath('run.state', 'waiting')
            ->assertJsonPath('run.looked', 1)->assertJsonPath('run.left', 2);

        // After the time it goes on by itself, with the same item.
        $this->travel(31)->seconds();
        $this->assertTrue($details->step($uid)['more']);
        $this->assertSame(2, DB::table('media_details')->where('user_id', $uid)->where('state', 'matched')->count());

        // Stop holds the run. A step after a stop does nothing.
        $this->actingAs($ann)->postJson('/workspace/media/details/stop')->assertOk()->assertJsonPath('run.state', 'stopped');
        $this->assertFalse($details->step($uid)['more']);
        $this->assertSame(1, DB::table('media_details')->where('user_id', $uid)->where('state', 'pending')->count());

        // Start goes on from the last committed step: the counts stay, the matched items are not looked up again.
        $this->actingAs($ann)->postJson('/workspace/media/details/start')->assertOk()->assertJsonPath('run.state', 'looking')->assertJsonPath('run.looked', 2);
        $this->assertTrue($details->step($uid)['more']);
        $this->assertFalse($details->step($uid)['more']);
        $this->assertSame('done', DB::table('media_detail_runs')->where('user_id', $uid)->value('state'));
        $this->assertSame(3, DB::table('media_details')->where('user_id', $uid)->where('state', 'matched')->count());
        $searched = array_map(fn ($c) => $c[2], $fake->of('search'));
        $this->assertSame(['Other Road', 'Quiet Harbor', 'Quiet Harbor', 'The Long Road'], $searched, 'Only the waiting item was asked twice.');
        $this->assertCount(3, $fake->of('details'));
    }

    public function test_episodes_in_the_top_folder_make_one_show_and_an_older_step_chain_ends(): void
    {
        $fake = $this->fakeCatalogue();
        $ann = $this->person('ann@example.test');
        $this->library($ann, [
            'Night.Watch.S01E01.mkv' => str_repeat("\x00", 64),
            'Night.Watch.S01E02.mkv' => str_repeat("\x00", 64),
        ]);
        $uid = (string) $ann->id;

        Bus::fake();
        $this->actingAs($ann)->postJson('/workspace/media/details/start')->assertOk();
        $first = null;
        Bus::assertDispatched(\App\Jobs\Media\LookUpMediaDetailsJob::class, function ($job) use (&$first) {
            $first = $job;

            return true;
        });
        // A second Start makes a new chain. A step job of the first chain then does nothing.
        $this->actingAs($ann)->postJson('/workspace/media/details/start')->assertOk();
        $first->handle(app(MediaDetails::class));
        $this->assertSame(0, DB::table('media_details')->where('user_id', $uid)->count());
        $this->assertSame([], $fake->calls);

        $details = app(MediaDetails::class);
        while ($details->step($uid)['more']) {
            // one step at a time
        }
        $this->assertSame(1, DB::table('media_details')->where('user_id', $uid)->where('kind', 'show')->count());
        $show = $this->item($ann, 'show', 'Night.Watch.S01E01.mkv');
        $this->assertSame(['Night Watch', 'matched'], [(string) $show->query_title, (string) $show->state]);
        $this->assertCount(1, $fake->of('search'));
    }

    public function test_details_of_a_private_library_are_not_readable_by_a_stranger(): void
    {
        $this->fakeCatalogue();
        $ann = $this->person('ann@example.test');
        $stranger = $this->person('sam@example.test');
        $this->standardLibrary($ann);
        $this->actingAs($ann)->postJson('/workspace/media/details/start')->assertOk();
        $film = $this->item($ann, 'film', 'The.Long.Road.1999.1080p.BluRay.x264.mkv');
        $album = $this->item($ann, 'album', 'Music/Ann Band/Night Songs');

        $this->actingAs($ann)->getJson("/workspace/media/details/{$film->id}")->assertOk()->assertJsonPath('item.title', 'The Long Road');

        $this->actingAs($stranger)->getJson("/workspace/media/details/{$film->id}")->assertNotFound();
        $this->actingAs($stranger)->get("/workspace/media/details/{$film->id}/art/poster")->assertNotFound();
        $this->actingAs($stranger)->getJson("/workspace/media/details/{$album->id}")->assertNotFound();
        $this->actingAs($stranger)->getJson("/workspace/media/details/{$film->id}/candidates")->assertNotFound();
        $this->actingAs($stranger)->postJson("/workspace/media/details/{$film->id}/match", ['ref' => 'b2'])->assertNotFound();
        $this->actingAs($stranger)->postJson("/workspace/media/details/{$film->id}/clear")->assertNotFound();
        $this->actingAs($stranger)->getJson('/workspace/media/details/state')->assertOk()->assertJsonPath('list.total', 0)->assertJsonPath('run.found', 0);
        $this->assertSame('The Long Road', DB::table('media_details')->where('id', $film->id)->value('title'), 'The stranger changed nothing.');

        // A household member hears the music Ann opened to the household, so they read her album. Her films stay hers.
        $home = (string) Str::uuid();
        DB::table('households')->insert(['id' => $home, 'name' => 'Home', 'created_by' => $ann->id, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$ann, 'head'], [$stranger, 'adult']] as [$u, $role]) {
            DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $home, 'user_id' => $u->id, 'role' => $role,
                'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->actingAs($ann)->putJson('/workspace/music/share', ['household_id' => $home, 'on' => true])->assertOk();
        $this->actingAs($stranger)->getJson("/workspace/media/details/{$album->id}")->assertOk()->assertJsonPath('item.artist', 'Ann Band');
        $this->actingAs($stranger)->getJson("/workspace/media/details/{$film->id}")->assertNotFound();
    }

    // ── Lane media (W-0727): album and artist details from the catalogue that needs no key ─────

    private const ALBUM = '11111111-2222-4333-8444-555555555555';

    private const ARTIST = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';

    /** The music catalogue and the cover archive, faked at their real addresses. Every other address answers "not found". */
    private function fakeMusicCatalogue(array $over = []): void
    {
        Http::fake($over + [
            'https://musicbrainz.org/ws/2/release-group?*' => Http::response(['release-groups' => [
                ['id' => '99999999-2222-4333-8444-555555555555', 'title' => 'Night Songs', 'first-release-date' => '1971', 'primary-type' => 'Single', 'artist-credit' => [['name' => 'Other Band', 'artist' => ['id' => self::ARTIST, 'name' => 'Other Band']]]],
                ['id' => self::ALBUM, 'title' => 'Night Songs', 'first-release-date' => '1994-05-02', 'primary-type' => 'Album', 'artist-credit' => [['name' => 'Ann Band', 'artist' => ['id' => self::ARTIST, 'name' => 'Ann Band']]]],
            ]]),
            'https://musicbrainz.org/ws/2/release-group/'.self::ALBUM.'*' => Http::response(['id' => self::ALBUM, 'title' => 'Night Songs', 'first-release-date' => '1994-05-02',
                'artist-credit' => [['name' => 'Ann Band', 'joinphrase' => '', 'artist' => ['id' => self::ARTIST, 'name' => 'Ann Band']]]]),
            'https://musicbrainz.org/ws/2/artist/'.self::ARTIST.'*' => Http::response(['id' => self::ARTIST, 'name' => 'Ann Band', 'type' => 'Group', 'country' => 'GB',
                'area' => ['name' => 'United Kingdom'], 'life-span' => ['begin' => '1990-03-01', 'end' => '2005', 'ended' => true], 'disambiguation' => 'folk group',
                'genres' => [['name' => 'folk', 'count' => 9], ['name' => 'rock', 'count' => 2], ['name' => 'ambient', 'count' => 9]]]),
            'https://coverartarchive.org/release-group/'.self::ALBUM.'/front-500' => Http::response("\xFF\xD8\xFF\xE0cover-art", 200),
            '*' => Http::response([], 404),
        ]);
    }

    /** A folder with one album with no art, one album with its own cover, and one film with no art. */
    private function musicLibrary(User $u): string
    {
        return $this->library($u, [
            'Music/Ann Band/Night Songs/01 Blue.mp3' => str_repeat("\x00", 40),
            'Music/Bo Singer/Day Songs/01 Sun.mp3' => str_repeat("\x00", 40),
            'Music/Bo Singer/Day Songs/cover.jpg' => "\xFF\xD8\xFFown-cover",
            'The.Long.Road.1999.mkv' => str_repeat("\x00", 64),
        ]);
    }

    public function test_an_album_gets_its_cover_and_artist_details_from_the_source_with_no_key(): void
    {
        $this->fakeMusicCatalogue();
        $ann = $this->person('ann@example.test');
        $dir = $this->musicLibrary($ann);

        // The page lists the two sources. The album source is a switch, off at first. The film catalogue needs a key.
        $state = $this->actingAs($ann)->getJson('/workspace/media/details/state')->assertOk()->assertJsonPath('run.ready', false)->assertJsonPath('run.kinds', []);
        $this->assertSame([['tmdb', false, false], ['musicbrainz', false, true]], array_map(fn ($s) => [$s['id'], $s['on'], $s['switch']], $state->json('run.sources')));

        // The person turns the album source on. No key is asked for.
        $this->actingAs($ann)->postJson('/workspace/media/details/source', ['id' => 'musicbrainz', 'on' => true])->assertOk()
            ->assertJsonPath('run.ready', true)->assertJsonPath('run.kinds', ['album'])->assertJsonPath('run.key', false);
        Http::assertNothingSent();
        $this->actingAs($ann)->postJson('/workspace/media/details/start')->assertOk()->assertJsonPath('run.state', 'done');

        // The album with no art: the cover is stored in its folder, and the artist details are kept.
        $album = $this->item($ann, 'album', 'Music/Ann Band/Night Songs');
        $this->assertSame(['matched', 'musicbrainz', self::ALBUM, 'Night Songs', 1994, 'Ann Band'],
            [(string) $album->state, (string) $album->provider, (string) $album->provider_ref, (string) $album->title, (int) $album->year, (string) $album->artist]);
        $this->assertSame("\xFF\xD8\xFF\xE0cover-art", file_get_contents($dir.'/Music/Ann Band/Night Songs/folder.jpg'));
        $this->assertSame('Music/Ann Band/Night Songs/folder.jpg', $album->poster_path);
        $this->assertTrue((bool) $album->poster_downloaded);
        $this->assertSame(['name' => 'Ann Band', 'kind' => 'group', 'country' => 'United Kingdom', 'begin' => 1990, 'end' => 2005, 'ended' => true, 'note' => 'folk group',
            'styles' => ['ambient', 'folk', 'rock']], json_decode((string) $album->artist_info, true));
        $shown = $this->actingAs($ann)->getJson("/workspace/media/details/{$album->id}")->assertOk();
        $shown->assertJsonPath('item.artist_info.name', 'Ann Band')->assertJsonPath('item.artist_info.kind', 'group')->assertJsonPath('item.people.0.name', 'Ann Band');
        $this->assertNotNull($shown->json('item.poster'));
        $this->actingAs($ann)->get("/workspace/media/details/{$album->id}/art/poster")->assertOk();

        // The search names the album and its artist. The node says a name for itself and sends no key.
        Http::assertSent(fn (OutRequest $r) => str_starts_with($r->url(), 'https://musicbrainz.org/ws/2/release-group?')
            && $r['query'] === 'releasegroup:"Night Songs" AND artist:"Ann Band"' && $r->hasHeader('User-Agent') && ! $r->hasHeader('Authorization'));
        Http::assertSent(fn (OutRequest $r) => $r->url() === 'https://coverartarchive.org/release-group/'.self::ALBUM.'/front-500');

        // The album with its own cover keeps it. The catalogue has no entry for it, and nothing was stored.
        $own = $this->item($ann, 'album', 'Music/Bo Singer/Day Songs');
        $this->assertSame(['Music/Bo Singer/Day Songs/cover.jpg', false], [$own->poster_path, (bool) $own->poster_downloaded]);
        $this->assertSame("\xFF\xD8\xFFown-cover", file_get_contents($dir.'/Music/Bo Singer/Day Songs/cover.jpg'));
        $this->assertFileDoesNotExist($dir.'/Music/Bo Singer/Day Songs/folder.jpg');

        // The film has no key: it is found, it waits, and the film catalogue was never called.
        $this->assertSame('pending', (string) $this->item($ann, 'film', 'The.Long.Road.1999.mkv')->state);
        Http::assertNotSent(fn (OutRequest $r) => str_contains($r->url(), 'themoviedb') || str_contains($r->url(), 'tmdb'));
        $this->actingAs($ann)->getJson('/workspace/media/details/state')->assertOk()->assertJsonPath('run.left', 0)->assertJsonPath('run.found', 3);

        // A wrong match: the person searches, picks the other result, then clears it. The stored cover goes, the facts go.
        $found = $this->actingAs($ann)->getJson("/workspace/media/details/{$album->id}/candidates?q=Night+Songs")->assertOk()->json('results');
        $this->assertSame([['99999999-2222-4333-8444-555555555555', 1971, 'Other Band, Single'], [self::ALBUM, 1994, 'Ann Band, Album']], array_map(fn ($r) => [$r['ref'], $r['year'], $r['summary']], $found));
        $this->actingAs($ann)->postJson("/workspace/media/details/{$album->id}/clear")->assertOk()->assertJsonPath('item.state', 'cleared')
            ->assertJsonPath('item.artist_info', null)->assertJsonPath('item.artist', 'Ann Band');
        $this->assertFileDoesNotExist($dir.'/Music/Ann Band/Night Songs/folder.jpg');
    }

    public function test_with_no_key_and_the_album_source_off_the_library_works_as_before_with_local_art_only(): void
    {
        $this->fakeMusicCatalogue();
        $ann = $this->person('ann@example.test');
        $dir = $this->musicLibrary($ann);

        // Nothing is ready: Start says so and no address is called.
        $said = $this->actingAs($ann)->postJson('/workspace/media/details/start')->assertStatus(422)->json('message');
        $this->assertStringContainsString('key', (string) $said);
        $this->actingAs($ann)->get('/workspace/media')->assertOk();
        $this->actingAs($ann)->get('/workspace/media/details')->assertOk();
        $this->assertSame(0, DB::table('media_details')->count());
        $this->assertFileDoesNotExist($dir.'/Music/Ann Band/Night Songs/folder.jpg');
        $this->assertSame("\xFF\xD8\xFFown-cover", file_get_contents($dir.'/Music/Bo Singer/Day Songs/cover.jpg'));

        // On, then off again: a run that was going on stops at its next step with no call.
        $this->actingAs($ann)->postJson('/workspace/media/details/source', ['id' => 'musicbrainz', 'on' => true])->assertOk();
        $this->actingAs($ann)->postJson('/workspace/media/details/source', ['id' => 'musicbrainz', 'on' => false])->assertOk()->assertJsonPath('run.ready', false);
        DB::table('media_detail_runs')->insert(['user_id' => $ann->id, 'state' => 'looking', 'pending' => '[]', 'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(['more' => false, 'wait_ms' => 0], app(MediaDetails::class)->step((string) $ann->id));
        $this->assertSame('stopped', DB::table('media_detail_runs')->where('user_id', $ann->id)->value('state'));
        Http::assertNothingSent();

        // A source that is not known is refused, and another person's switch is their own.
        $this->actingAs($ann)->postJson('/workspace/media/details/source', ['id' => 'tmdb', 'on' => true])->assertStatus(422);
        $bo = $this->person('bo@example.test');
        $this->actingAs($bo)->postJson('/workspace/media/details/source', ['id' => 'musicbrainz', 'on' => true])->assertOk();
        $this->actingAs($ann)->getJson('/workspace/media/details/state')->assertOk()->assertJsonPath('run.ready', false);
        // The other choices of the person's media document are kept beside the switch.
        DB::table('user_media_prefs')->where('user_id', $bo->id)->update(['prefs' => json_encode(['volume' => 0.4, 'details_sources' => ['musicbrainz' => true]])]);
        $this->actingAs($bo)->postJson('/workspace/media/details/source', ['id' => 'musicbrainz', 'on' => false])->assertOk();
        $this->assertSame(['volume' => 0.4, 'details_sources' => ['musicbrainz' => false]], json_decode((string) DB::table('user_media_prefs')->where('user_id', $bo->id)->value('prefs'), true));
    }

    public function test_a_busy_music_catalogue_makes_the_run_wait_and_go_on(): void
    {
        $ann = $this->person('ann@example.test');
        $this->library($ann, ['Music/Ann Band/Night Songs/01 Blue.mp3' => str_repeat("\x00", 40)]);
        $this->actingAs($ann)->postJson('/workspace/media/details/source', ['id' => 'musicbrainz', 'on' => true])->assertOk();

        // The catalogue answers "busy" for the artist: the item is not kept half filled, and the run waits.
        $this->fakeMusicCatalogue(['https://musicbrainz.org/ws/2/artist/*' => Http::response(['error' => 'busy'], 503, ['Retry-After' => '7'])]);
        $this->actingAs($ann)->postJson('/workspace/media/details/start')->assertOk()->assertJsonPath('run.state', 'waiting');
        $album = $this->item($ann, 'album', 'Music/Ann Band/Night Songs');
        $this->assertSame(['pending', null], [(string) $album->state, $album->artist_info]);
        $this->assertNotNull(DB::table('media_detail_runs')->where('user_id', $ann->id)->value('resume_at'));
    }

    /** Seen on a box on 2026-12-23: the cover archive did not answer in 30 seconds once, and the album stayed with no cover. */
    public function test_a_cover_that_did_not_arrive_is_asked_for_again_and_a_missing_cover_is_not(): void
    {
        $ann = $this->person('ann@example.test');
        $dir = $this->library($ann, ['Music/Ann Band/Night Songs/01 Blue.mp3' => str_repeat("\x00", 40)]);
        $this->actingAs($ann)->postJson('/workspace/media/details/source', ['id' => 'musicbrainz', 'on' => true])->assertOk();
        $cover = 'https://coverartarchive.org/release-group/'.self::ALBUM.'/front-500';
        $asked = 0;
        $answers = ['late', 'fault', 'picture'];
        $this->fakeMusicCatalogue([$cover => function () use (&$asked, &$answers) {
            $asked++;

            return match (array_shift($answers)) {
                'late' => throw new \Illuminate\Http\Client\ConnectionException('timed out'),
                'fault' => Http::response('', 502),
                'picture' => Http::response("\xFF\xD8\xFF\xE0cover-art", 200),
                default => Http::response('', 404),
            };
        }]);

        // The details are kept at once. The run does not end: it waits for the picture.
        $this->actingAs($ann)->postJson('/workspace/media/details/start')->assertOk()->assertJsonPath('run.state', 'waiting');
        $this->actingAs($ann)->getJson('/workspace/media/details/state')->assertOk()
            ->assertJsonPath('list.items.0.state', 'matched')->assertJsonPath('list.items.0.picture_late', true)->assertJsonPath('list.items.0.poster', null);
        $this->assertSame(1, $asked);

        // The second ask meets a fault of the server, the third gives the cover. Then the run ends.
        $details = app(MediaDetails::class);
        foreach ([2, 3] as $n) {
            $this->travel(11)->seconds();
            $this->assertTrue($details->step((string) $ann->id)['more']);
            $this->assertSame($n, $asked);
            $details->step((string) $ann->id);
        }
        $album = $this->item($ann, 'album', 'Music/Ann Band/Night Songs');
        $this->assertSame(['matched', 'Music/Ann Band/Night Songs/folder.jpg', null, 0], [(string) $album->state, $album->poster_path, $album->error, (int) $album->tries]);
        $this->assertFileExists($dir.'/Music/Ann Band/Night Songs/folder.jpg');
        $this->assertSame('done', DB::table('media_detail_runs')->where('user_id', $ann->id)->value('state'));

        // A server that never answers ends the asking after three times. Start asks again.
        @unlink($dir.'/Music/Ann Band/Night Songs/folder.jpg');
        DB::table('media_details')->where('id', $album->id)->update(['state' => 'pending', 'poster_path' => null, 'poster_downloaded' => false]);
        $answers = array_fill(0, 20, 'late');
        $asked = 0;
        $this->actingAs($ann)->postJson('/workspace/media/details/start')->assertOk();
        for ($i = 0; $i < 12 && DB::table('media_detail_runs')->where('user_id', $ann->id)->value('state') !== 'done'; $i++) {
            $this->travel(11)->seconds();
            $details->step((string) $ann->id);
        }
        $this->assertSame([4, 'done'], [$asked, DB::table('media_detail_runs')->where('user_id', $ann->id)->value('state')]);
        $answers = ['picture'];
        $this->actingAs($ann)->postJson('/workspace/media/details/start')->assertOk();
        $this->assertFileExists($dir.'/Music/Ann Band/Night Songs/folder.jpg');

        // An album with no cover in the archive is an answer. It is not asked for again.
        @unlink($dir.'/Music/Ann Band/Night Songs/folder.jpg');
        DB::table('media_details')->where('id', $album->id)->update(['state' => 'pending', 'poster_path' => null, 'poster_downloaded' => false]);
        $asked = 0;
        $this->actingAs($ann)->postJson('/workspace/media/details/start')->assertOk()->assertJsonPath('run.state', 'done');
        $this->actingAs($ann)->getJson('/workspace/media/details/state')->assertOk()->assertJsonPath('list.items.0.picture_late', false);
        $this->assertSame(1, $asked);
    }

    public function test_both_sources_work_side_by_side_and_each_item_goes_to_its_own_catalogue(): void
    {
        $this->fakeMusicCatalogue([
            'https://api.themoviedb.org/3/search/movie*' => Http::response(['results' => [['id' => 603, 'title' => 'The Long Road', 'release_date' => '1999-03-31', 'overview' => 'A road.']]]),
            'https://api.themoviedb.org/3/movie/603*' => Http::response(['id' => 603, 'title' => 'The Long Road', 'release_date' => '1999-03-31', 'overview' => 'A long road.', 'poster_path' => null, 'backdrop_path' => null]),
        ]);
        $ann = $this->person('ann@example.test');
        $this->musicLibrary($ann);
        $this->actingAs($ann)->putJson('/connections/services/tmdb', ['config' => [], 'secret_value' => 'tmdb-token-1'])->assertNoContent();
        $this->actingAs($ann)->postJson('/workspace/media/details/source', ['id' => 'musicbrainz', 'on' => true])->assertOk()->assertJsonPath('run.kinds', ['film', 'show', 'album']);
        $this->actingAs($ann)->postJson('/workspace/media/details/start')->assertOk()->assertJsonPath('run.state', 'done');

        $this->assertSame(['matched', 'tmdb'], [(string) $this->item($ann, 'film', 'The.Long.Road.1999.mkv')->state, (string) $this->item($ann, 'film', 'The.Long.Road.1999.mkv')->provider]);
        $this->assertSame(['matched', 'musicbrainz'], [(string) $this->item($ann, 'album', 'Music/Ann Band/Night Songs')->state, (string) $this->item($ann, 'album', 'Music/Ann Band/Night Songs')->provider]);
        // The owner's film key never goes to the music catalogue or the cover archive.
        Http::assertNotSent(fn (OutRequest $r) => (str_contains($r->url(), 'musicbrainz.org') || str_contains($r->url(), 'coverartarchive.org')) && ($r->hasHeader('Authorization') || str_contains($r->url(), 'tmdb-token-1')));
        $both = $this->actingAs($ann)->getJson('/workspace/media/details/state')->assertOk()->json('run.sources');
        $this->assertSame([true, true], array_column($both, 'on'));
        $this->assertNotEmpty($both[1]['attribution']['text']);
    }
}
