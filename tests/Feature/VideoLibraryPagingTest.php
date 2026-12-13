<?php

namespace Tests\Feature;

use App\Http\Controllers\Media\VideoLibraryController;
use App\Support\MediaMeta;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The public video library sends a small page: the film list is paged, a list row holds no
 * language tables, and the tables of one film are loaded when the viewer picks it.
 * The catalog is read from config/cga/media.php, as in VideoLibraryPageTest.
 */
class VideoLibraryPagingTest extends TestCase
{
    public function test_a_guest_gets_one_page_of_light_rows_and_the_tables_of_the_first_film_only(): void
    {
        $all = MediaMeta::visible();
        $per = VideoLibraryController::PER_PAGE;
        $this->assertGreaterThan($per, count($all), 'the registry holds more films than one page');

        $this->get('/videos')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Learn/VideoLibrary')
                ->has('videos', $per)
                ->where('videos.0.id', $all[0]['id'])
                ->where('videos.0.audio_count', count($all[0]['audio']))
                ->where('videos.0.captions_count', count($all[0]['captions']))
                ->missing('videos.0.audio')
                ->missing('videos.0.captions')
                ->where('current.id', $all[0]['id'])
                ->has('current.audio', count($all[0]['audio']))
                ->where('pager.page', 1)
                ->where('pager.pages', (int) ceil(count($all) / $per))
                ->where('pager.total', count($all))
                ->where('pager.per_page', $per));
    }

    public function test_the_list_rows_are_much_smaller_than_the_full_records(): void
    {
        $slice = array_slice(MediaMeta::visible(), 0, VideoLibraryController::PER_PAGE);
        $full = strlen((string) json_encode($slice));
        $light = strlen((string) json_encode(array_map([VideoLibraryController::class, 'row'], $slice)));

        $this->assertLessThan($full / 5, $light, 'a list row leaves the language tables out');
    }

    public function test_a_later_page_and_a_page_past_the_end(): void
    {
        $all = MediaMeta::visible();
        $per = VideoLibraryController::PER_PAGE;
        $pages = (int) ceil(count($all) / $per);

        $this->get('/videos?page=2')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('pager.page', 2)
                ->where('videos.0.id', $all[$per]['id'])
                ->where('current.id', $all[$per]['id']));

        // A page past the end opens the last page.
        $this->get('/videos?page=999')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('pager.page', $pages)
                ->where('videos.0.id', $all[($pages - 1) * $per]['id']));
    }

    public function test_a_chosen_film_opens_the_page_that_holds_it(): void
    {
        $all = MediaMeta::visible();
        $per = VideoLibraryController::PER_PAGE;
        $chosen = $all[$per + 3]['id'];

        $this->get('/videos?v='.$chosen)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('pager.page', 2)
                ->where('preselect', $chosen)
                ->where('current.id', $chosen)
                ->has('current.captions'));

        // A chosen film that is not on the asked page is ignored. The page opens on its first film.
        $this->get('/videos?page=1&v='.$chosen)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('pager.page', 1)
                ->where('preselect', null)
                ->where('current.id', $all[0]['id']));
    }

    public function test_the_details_of_one_film_load_on_demand(): void
    {
        $all = MediaMeta::visible();
        $film = $all[VideoLibraryController::PER_PAGE];

        $json = $this->getJson('/videos/'.$film['id'].'/details')->assertOk()->json('video');
        $this->assertSame($film['id'], $json['id']);
        $this->assertSame($film['subject'], $json['subject']);
        $this->assertCount(count($film['audio']), $json['audio']);
        $this->assertCount(count($film['captions']), $json['captions']);
        $this->assertArrayHasKey('available', $json);

        $this->getJson('/videos/v-does-not-exist/details')->assertNotFound();
    }
}
