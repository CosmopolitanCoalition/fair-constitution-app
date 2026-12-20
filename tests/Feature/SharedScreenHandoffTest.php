<?php

namespace Tests\Feature;

use App\Http\Middleware\EnforceNodeKits;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KeepCarLayout;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Http\Middleware\TrackSignedInSession;
use App\Models\User;
use App\Support\OwnPhone;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Work rows W-0921 and W-0922: a shared screen hands the act to the person's own phone.
 *
 *   W-0921  On a TV kiosk session the ballot, referendum and chamber vote pages get the "mark this on
 *           your own phone" card (the shared prop ownPhone, a QR code of the same page), and a ballot
 *           or a vote sent from that session is refused. The pages draw the card instead of their
 *           controls (tests/js/sharedScreenHandoff.test.mjs).
 *   W-0922  Any page: GET /handoff/link answers the address of the page at the address a phone
 *           reaches, for the frame control on a TV and a tablet. Only a path of this node is taken.
 *
 * Runs on the sqlite fixture connection with the smallest form of each table.
 */
class SharedScreenHandoffTest extends TestCase
{
    private User $ann;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['users', 'chamber_votes', 'elections', 'election_races'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->boolean('is_operator')->default(false);
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        // The route bindings of the ballot and vote writes read these rows by id.
        foreach (['chamber_votes', 'elections', 'election_races'] as $table) {
            Schema::create($table, function ($t) {
                $t->uuid('id')->primary();
                $t->timestampsTz();
                $t->softDeletesTz();
            });
        }
        config(['cga.lan_url' => 'http://192.168.1.20:8080']);
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Ann', 'email' => 'ann@example.test', 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);
        $this->ann = User::query()->findOrFail($id);
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, TrackSignedInSession::class,
            KeepCarLayout::class, EnforceNodeKits::class]);
    }

    private function request(string $uri, string $method, bool $kiosk): Request
    {
        $r = Request::create('http://localhost:8080'.$uri, $method);
        // A session of its own for each request.
        $r->setLaravelSession(tap(new \Illuminate\Session\Store('test', new \Illuminate\Session\ArraySessionHandler(10)))->start());
        if ($kiosk) {
            $r->session()->put('kiosk', true);
        }

        return $r;
    }

    public function test_a_kiosk_page_gets_the_own_phone_card_of_the_same_page(): void
    {
        $vote = '/elections/'.Str::uuid().'/ranked-ballot?race='.Str::uuid();
        $card = OwnPhone::card($this->request($vote, 'GET', true));
        $this->assertSame('http://192.168.1.20:8080'.$vote, $card['url'], 'The code holds the same page at the address a phone reaches.');
        $this->assertSame('lan', $card['note']);
        $this->assertNull(OwnPhone::card($this->request($vote, 'GET', false)), 'A person\'s own device gets no card.');
        // Every page receives it as the shared prop ownPhone.
        $this->assertStringContainsString("'ownPhone' => fn () => \\App\\Support\\OwnPhone::card(\$request)", (string) file_get_contents(app_path('Http/Middleware/HandleInertiaRequests.php')));
    }

    public function test_a_ballot_or_a_vote_from_a_shared_display_is_refused(): void
    {
        $vote = (string) Str::uuid();
        $election = (string) Str::uuid();
        $race = (string) Str::uuid();
        DB::table('chamber_votes')->insert(['id' => $vote]);
        DB::table('elections')->insert(['id' => $election]);
        DB::table('election_races')->insert(['id' => $race]);
        $writes = [
            "/votes/$vote/cast" => ['value' => 'yes'],
            "/votes/$vote/tiebreak" => ['value' => 'yes'],
            "/elections/$election/approvals" => ['candidacy_id' => (string) Str::uuid()],
            "/elections/$election/races/$race/ballots" => ['rankings' => []],
            "/elections/$election/referendum-ballots" => ['question_id' => (string) Str::uuid(), 'choice' => 'yes'],
        ];
        foreach ($writes as $uri => $body) {
            $this->actingAs($this->ann)->withSession(['kiosk' => true])->postJson($uri, $body)
                ->assertStatus(403)->assertJsonPath('message', OwnPhone::REFUSAL);
            $this->assertTrue(OwnPhone::refuses($this->request($uri, 'POST', true)), $uri);
            $this->assertFalse(OwnPhone::refuses($this->request($uri, 'POST', false)), 'A person\'s own device is not refused: '.$uri);
        }
        $this->actingAs($this->ann)->withSession(['kiosk' => true])->deleteJson("/elections/$election/approvals/".Str::uuid())
            ->assertStatus(403)->assertJsonPath('message', OwnPhone::REFUSAL);
        // Reading the page is not a write: the page shows the card.
        $this->assertFalse(OwnPhone::refuses($this->request("/elections/$election/ranked-ballot", 'GET', true)));
    }

    public function test_the_handoff_link_is_the_page_at_the_address_a_phone_reaches(): void
    {
        $this->actingAs($this->ann)->getJson('/handoff/link?to='.rawurlencode('/workspace/notes?note=7'))
            ->assertOk()->assertJson(['url' => 'http://192.168.1.20:8080/workspace/notes?note=7']);
        foreach (['//evil.example.test/x', 'https://evil.example.test/', '/a/../b', ''] as $bad) {
            $this->actingAs($this->ann)->getJson('/handoff/link?to='.rawurlencode($bad))->assertStatus(422)->assertJson(['url' => null]);
        }
        auth()->logout();
        $this->getJson('/handoff/link?to=/workspace')->assertStatus(401);
    }
}
