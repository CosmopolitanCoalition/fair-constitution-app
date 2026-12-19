<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Polish lane two. A page request for a missing, closed or failed page gets the Error page in plain
 * words, with the status code kept. A JSON caller keeps the JSON answer.
 */
class ErrorPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_a_missing_address_draws_the_error_page_with_status_404(): void
    {
        $this->get('/no-such-page-polish-lane-two')
            ->assertStatus(404)
            ->assertInertia(fn (Assert $page) => $page->component('Error', false)->where('status', 404));
    }

    public function test_a_json_caller_keeps_the_json_answer(): void
    {
        $this->getJson('/no-such-page-polish-lane-two')
            ->assertStatus(404)
            ->assertHeaderMissing('X-Inertia');
    }

    public function test_a_closed_page_says_who_may_open_it(): void
    {
        Route::middleware('web')->get('/polish-lane-two-closed', fn () => throw new HttpException(403, 'Only the owner of this box may open this page.'));

        $this->get('/polish-lane-two-closed')
            ->assertStatus(403)
            ->assertInertia(fn (Assert $page) => $page->component('Error', false)
                ->where('status', 403)
                ->where('reason', 'Only the owner of this box may open this page.'));
    }

    public function test_a_busy_box_draws_the_error_page_with_status_503(): void
    {
        Route::middleware('web')->get('/polish-lane-two-busy', fn () => throw new HttpException(503));

        $this->get('/polish-lane-two-busy')
            ->assertStatus(503)
            ->assertInertia(fn (Assert $page) => $page->component('Error', false)->where('status', 503));
    }

    /**
     * Polish lane three: a guided flow that does not exist and a setup step that does not exist
     * draw the same missing page as any other missing address (the Error page, status 404).
     */
    public function test_a_missing_flow_and_a_missing_setup_step_draw_the_same_missing_page(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\RedirectIfSetupIncomplete::class);
        foreach (['/flows/no-such-flow', '/setup/walk/S99.9', '/setup/walk/no-such-step', '/no-such-page-polish-lane-three'] as $url) {
            $this->get($url)
                ->assertStatus(404)
                ->assertInertia(fn (Assert $page) => $page->component('Error', false)->where('status', 404)->where('reason', ''));
        }
    }
}
