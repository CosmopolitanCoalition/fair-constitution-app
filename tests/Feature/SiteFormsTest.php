<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use App\Services\Notifier\Notifier;
use App\Services\Sites\SiteForms;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * W-1049: a node site has a form block with fields the owner sets. Each entry is kept for the
 * owner, with a notice. Spam limits apply. No entry is sent to an outside service.
 * Runs on the sqlite fixture connection. Every outside call would fail the test (Http::fake with
 * assertNothingSent).
 */
class SiteFormsTest extends TestCase
{
    use SiteBuildHelpers, SitesFixture;

    private const FIELDS = [
        ['label' => 'Your name', 'type' => 'text', 'required' => true],
        ['label' => 'Email', 'type' => 'email', 'required' => true],
        ['label' => 'Phone', 'type' => 'phone'],
        ['label' => 'Topic', 'type' => 'choice', 'options' => ['Seeds', 'Tools'], 'required' => true],
        ['label' => 'Message', 'type' => 'long'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->sitesTables();
        // The notifier: the tables a notice to a person, a household or an organization needs.
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name')->nullable();
        });
        foreach ([
            '2026_12_13_120000_create_households', '2026_09_21_100000_create_web_push_tables', '2026_12_19_120000_phone_app_notifications',
            '2026_12_19_140000_create_display_shell_tables', '2026_12_27_190000_create_home_rooms', '2027_01_02_140000_create_notifier_tables',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        Queue::fake();
        Http::fake();
        RateLimiter::clear('x');
        $this->travelTo(Carbon::parse('2027-02-01 12:00:00', 'UTC'));
    }

    /** A published site of the person with one form on its front page. Returns [site, block id]. */
    private function siteWithForm(User $u, string $slug, string $type = 'user', ?string $ownerId = null, array $fields = self::FIELDS, ?array $site = null): array
    {
        $site ??= $this->madeSite($u, $slug, 'Form site', $type, $ownerId);
        $this->saveBlocks($u, $site, $site['front_page_id'], [['kind' => 'form', 'data' => [
            'title' => 'Write to us', 'intro' => 'We answer in a week.', 'button' => 'Send it', 'thanks' => 'Thank you, we got it.', 'fields' => $fields,
        ]]])->assertOk();
        $this->publishMade($u, $site);
        $this->signOut();

        return [$site, $this->blockId($site, $site['front_page_id'], 'form')];
    }

    /** The stamp of the form on a page a visitor just opened. */
    private function stamp(string $url): string
    {
        $html = (string) $this->get($url)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="stamp" value="([^"]+)"/', $html, $m), 'The page has no form stamp.');

        return html_entity_decode($m[1]);
    }

    /** A visitor opens the page, waits, fills the form in and sends it. */
    private function send(string $slug, string $block, array $answers, array $more = [], int $wait = 5): TestResponse
    {
        $stamp = $this->stamp("/site/$slug");
        $this->travel($wait)->seconds();

        return $this->post("/site/$slug/forms/$block", $more + ['stamp' => $stamp, 'f' => $answers]);
    }

    private const GOOD = ['f1' => 'Vera Visitor', 'f2' => 'vera@example.org', 'f3' => '+48 600 100 200', 'f4' => 'Seeds', 'f5' => "Hello.\nI have <b>beans</b>."];

    private function answers(object $entry): array
    {
        return json_decode(\Illuminate\Support\Facades\Crypt::decryptString((string) $entry->answers), true);
    }

    public function test_the_owner_sets_the_fields_of_a_form_and_the_page_shows_them(): void
    {
        $ann = $this->person('ann@example.test');
        $site = $this->madeSite($ann, 'ann-form', 'Form site');
        $front = $site['front_page_id'];
        $save = fn (array $data) => $this->saveBlocks($ann, $site, $front, [['kind' => 'form', 'data' => $data]]);
        // A form needs a title, a field, a label on each field, and two answers for a choice.
        $save(['title' => '', 'fields' => self::FIELDS])->assertStatus(422);
        $save(['title' => 'T', 'fields' => []])->assertStatus(422)->assertJsonPath('message', 'Block 1: Add a field to the form.');
        $save(['title' => 'T', 'fields' => [['label' => '', 'type' => 'text']]])->assertStatus(422);
        $save(['title' => 'T', 'fields' => [['label' => 'Pick', 'type' => 'choice', 'options' => ['One']]]])->assertStatus(422);
        $save(['title' => 'T', 'fields' => array_fill(0, 13, ['label' => 'A', 'type' => 'text'])])->assertStatus(422)->assertJsonPath('message', 'Block 1: A form holds up to 12 fields.');

        [$site, $block] = $this->siteWithForm($ann, 'ann-form', 'user', null, self::FIELDS, $site);
        $page = $this->get('/site/ann-form')->assertOk();
        $page->assertSee('<form class="site-form" method="post" action="/site/ann-form/forms/'.$block.'">', false)
            ->assertSeeInOrder(['Write to us', 'We answer in a week.', 'Your name (required)', 'Email (required)', 'Phone', 'Topic (required)', 'Seeds', 'Tools', 'Message', 'Send it'])
            ->assertSee('<input type="email" name="f[f2]" maxlength="200"  required >', false)
            ->assertSee('<input type="tel" name="f[f3]" maxlength="40" >', false)
            ->assertSee('<textarea name="f[f5]" rows="6" maxlength="4000" ></textarea>', false)
            ->assertSee('<select name="f[f4]"  required >', false);
        // The page lets the form post to this site only, runs no script, and is never kept by a cache.
        $csp = (string) $page->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("form-action 'self'", $csp);
        $this->assertStringContainsString("script-src 'none'", $csp);
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        // A page with no form lets no form post.
        $bo = $this->person('bo@example.test');
        $plain = $this->madeSite($bo, 'bo-plain', 'Plain');
        $this->publishMade($bo, $plain);
        $this->signOut();
        $this->assertStringContainsString("form-action 'none'", (string) $this->get('/site/bo-plain')->assertOk()->headers->get('Content-Security-Policy'));
        // The preview shows the fields and takes no entry.
        $this->actingAs($ann)->get("/settings/sites/{$site['id']}/preview")->assertOk()->assertSee('Write to us')
            ->assertSee('Visitors fill in this form on the published page.')->assertDontSee('<form', false);
        // The public form needs no session of this node: the route is outside the session token check.
        $this->assertContains('site/*/forms/*', (new ValidateCsrfToken($this->app, $this->app['encrypter']))->getExcludedPaths());
        Http::assertNothingSent();
    }

    public function test_an_entry_is_kept_for_the_owner_with_a_notice_and_goes_to_no_outside_service(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        [$site, $block] = $this->siteWithForm($ann, 'ann-form');

        $this->send('ann-form', $block, self::GOOD)->assertStatus(303)->assertRedirect("/site/ann-form?sent=$block");
        $this->get("/site/ann-form?sent=$block")->assertOk()->assertSee('Thank you, we got it.')->assertDontSee('<form', false);

        // The entry is kept, encrypted, with the labels the owner set. No address of the visitor is kept.
        $row = DB::table('site_form_entries')->sole();
        $this->assertSame([$site['id'], $block, 'Write to us'], [$row->site_id, $row->block_id, $row->form_title]);
        $this->assertStringNotContainsString('Vera', (string) $row->answers);
        $this->assertStringNotContainsString('vera@example.org', (string) $row->answers);
        $this->assertSame([
            ['label' => 'Your name', 'value' => 'Vera Visitor'], ['label' => 'Email', 'value' => 'vera@example.org'], ['label' => 'Phone', 'value' => '+48 600 100 200'],
            ['label' => 'Topic', 'value' => 'Seeds'], ['label' => 'Message', 'value' => "Hello.\nI have <b>beans</b>."],
        ], $this->answers($row));
        $this->assertSame(['id', 'site_id', 'block_id', 'page_slug', 'form_title', 'answers', 'read_at', 'created_at', 'updated_at'], Schema::getColumnListing('site_form_entries'));

        // The notice: one signal to the owner, with the title of the form and the way to the editor.
        $signal = DB::table('notifier_signals')->sole();
        $this->assertSame(['sites', 'person', $ann->id, 'A new entry came in on your site'], [$signal->source, $signal->audience_kind, $signal->audience_id, $signal->title]);
        $this->assertStringContainsString('Write to us', (string) $signal->body);
        $this->assertStringNotContainsString('Vera', (string) $signal->body);
        $this->assertSame(1, DB::table('notifier_deliveries')->where('user_id', $ann->id)->where('signal_id', $signal->id)->where('channel', 'screen')->count());
        $this->assertSame(0, DB::table('notifier_deliveries')->where('user_id', $bo->id)->count());

        // The owner reads the entries in the editor. Another person does not.
        $this->assertSame(1, $this->actingAs($ann)->getJson("/settings/sites/{$site['id']}/data")->assertOk()->json('form_entries_new'));
        $list = $this->actingAs($ann)->postJson("/settings/sites/{$site['id']}/entries")->assertOk()->json();
        $this->assertSame([true, 1, false], [$list['ready'], $list['unread'], $list['more']]);
        $this->assertSame(['Write to us', false, 'Vera Visitor'], [$list['entries'][0]['form'], $list['entries'][0]['read'], $list['entries'][0]['answers'][0]['value']]);
        $this->assertSame(0, $this->actingAs($ann)->getJson("/settings/sites/{$site['id']}/data")->json('form_entries_new'), 'Reading the list marks the entries read.');
        $this->actingAs($bo)->postJson("/settings/sites/{$site['id']}/entries")->assertNotFound();
        $this->actingAs($bo)->deleteJson("/settings/sites/{$site['id']}/entries/{$row->id}")->assertNotFound();
        // The owner removes the entry.
        $this->actingAs($ann)->deleteJson("/settings/sites/{$site['id']}/entries/{$row->id}")->assertOk()->assertJsonPath('entries', []);
        $this->assertSame(0, DB::table('site_form_entries')->count());

        // Nothing left this box: no request to any other computer.
        Http::assertNothingSent();
    }

    public function test_the_notice_goes_to_the_officers_of_an_organization_and_the_entries_leave_with_the_site(): void
    {
        $agent = $this->person('agent@example.test');
        $member = $this->person('member@example.test');
        $org = $this->madeOrg($agent, 'Bean Club');
        $this->memberOf($org, $member);
        [$site, $block] = $this->siteWithForm($agent, 'bean-club', 'organization', $org);
        // The same form on the owner's own host name.
        $this->verifiedHost($site, 'club.example.org');
        $html = (string) $this->get('http://club.example.org/')->assertOk()->assertSee('action="/forms/'.$block.'"', false)->getContent();
        preg_match('/name="stamp" value="([^"]+)"/', $html, $m);
        $this->travel(5)->seconds();
        $this->post("http://club.example.org/forms/$block", ['stamp' => html_entity_decode($m[1]), 'f' => self::GOOD])->assertStatus(303)->assertRedirect("/?sent=$block");
        $this->get("http://club.example.org/?sent=$block")->assertOk()->assertSee('Thank you, we got it.');
        // Any other POST on the host name is refused.
        $this->post('http://club.example.org/')->assertStatus(405);
        $this->post('http://club.example.org/forms/not-a-form')->assertStatus(405);
        $this->backToNode();

        $this->assertSame(1, DB::table('site_form_entries')->count());
        $signal = DB::table('notifier_signals')->sole();
        $this->assertSame(['organization', $org], [$signal->audience_kind, $signal->audience_id]);
        $this->assertSame(1, DB::table('notifier_deliveries')->where('user_id', $agent->id)->where('channel', 'screen')->count());
        $this->assertSame(0, DB::table('notifier_deliveries')->where('user_id', $member->id)->count(), 'A member who is no officer gets no notice and reads no entry.');
        $this->actingAs($member)->postJson("/settings/sites/{$site['id']}/entries")->assertNotFound();

        // The owner removes the site: the entries go with it.
        $this->actingAs($agent)->deleteJson("/settings/sites/{$site['id']}")->assertOk();
        $this->assertSame(0, DB::table('site_form_entries')->count());
        Http::assertNothingSent();
    }

    public function test_spam_limits_apply(): void
    {
        $ann = $this->person('ann@example.test');
        [$site, $block] = $this->siteWithForm($ann, 'ann-form');
        $kept = fn () => DB::table('site_form_entries')->count();
        $problem = fn (string $why) => "/site/ann-form?form=$block&problem=$why";

        // 1. The hidden field a person never sees: the entry is dropped and the answer is the same as for a kept entry.
        $this->send('ann-form', $block, self::GOOD, ['website' => 'https://spam.example.org'])->assertRedirect("/site/ann-form?sent=$block");
        $this->assertSame(0, $kept());
        $this->assertSame(0, DB::table('notifier_signals')->count());

        // 2. The stamp of the page: sent at once, with no stamp, with the stamp of another form, or after half a day.
        $this->send('ann-form', $block, self::GOOD, [], 0)->assertRedirect($problem('again'));
        $this->post("/site/ann-form/forms/$block", ['f' => self::GOOD])->assertRedirect($problem('again'));
        $this->post("/site/ann-form/forms/$block", ['stamp' => 'made-up', 'f' => self::GOOD])->assertRedirect($problem('again'));
        [$other, $otherBlock] = $this->siteWithForm($this->person('bo@example.test'), 'bo-other');
        $foreign = $this->stamp('/site/bo-other');
        $this->travel(5)->seconds();
        $this->post("/site/ann-form/forms/$block", ['stamp' => $foreign, 'f' => self::GOOD])->assertRedirect($problem('again'));
        $this->send('ann-form', $block, self::GOOD, [], 13 * 3600)->assertRedirect($problem('again'));
        $this->assertSame(0, $kept());
        $this->get($problem('again'))->assertOk()->assertSee(SiteForms::PROBLEMS['again'])->assertSee('<form', false);

        // The fields the owner set are checked: required, email, phone, choice. Too long a text is cut.
        $this->send('ann-form', $block, ['f1' => '  '] + self::GOOD)->assertRedirect($problem('required'));
        $this->send('ann-form', $block, ['f2' => 'not an address'] + self::GOOD)->assertRedirect($problem('email'));
        $this->send('ann-form', $block, ['f3' => 'call me'] + self::GOOD)->assertRedirect($problem('phone'));
        $this->send('ann-form', $block, ['f4' => 'Money'] + self::GOOD)->assertRedirect($problem('choice'));
        $this->send('ann-form', $block, ['f1' => ['a', 'b']] + self::GOOD)->assertRedirect($problem('required'));
        $this->assertSame(0, $kept());
        $this->send('ann-form', $block, ['f1' => str_repeat('n', 500), 'f5' => str_repeat('m', 9000), 'extra' => 'not a field'] + self::GOOD)->assertRedirect("/site/ann-form?sent=$block");
        $answers = $this->answers(DB::table('site_form_entries')->sole());
        $this->assertSame([200, 4000, 5], [mb_strlen($answers[0]['value']), mb_strlen($answers[4]['value']), count($answers)]);

        // 3. One visitor: five entries to one site in ten minutes. The sixth is refused; another visitor still gets through.
        for ($i = 2; $i <= SiteForms::PER_VISITOR; $i++) {
            $this->send('ann-form', $block, self::GOOD)->assertRedirect("/site/ann-form?sent=$block");
        }
        $this->assertSame(SiteForms::PER_VISITOR, $kept());
        $this->send('ann-form', $block, self::GOOD)->assertRedirect($problem('limit'));
        $this->assertSame(SiteForms::PER_VISITOR, $kept());
        $this->get($problem('limit'))->assertOk()->assertSee(SiteForms::PROBLEMS['limit']);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        $this->send('ann-form', $block, self::GOOD)->assertRedirect("/site/ann-form?sent=$block");
        $this->assertSame(SiteForms::PER_VISITOR + 1, $kept());
        // The limit of the first visitor ends after the ten minutes.
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
        $this->travel(SiteForms::WINDOW_MINUTES + 1)->minutes();
        $this->send('ann-form', $block, self::GOOD)->assertRedirect("/site/ann-form?sent=$block");

        // 4. The whole site: sixty entries in one hour, from any number of visitors.
        RateLimiter::clear('site-form-all:'.$site['id']);
        for ($i = 0; $i < SiteForms::PER_SITE; $i++) {
            RateLimiter::hit('site-form-all:'.$site['id'], 3600);
        }
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77']);
        $before = $kept();
        $this->send('ann-form', $block, self::GOOD)->assertRedirect($problem('limit'));
        $this->assertSame($before, $kept());
        RateLimiter::clear('site-form-all:'.$site['id']);

        // The run of entries of one site is one notice line (one key), not one per entry.
        $this->assertSame(1, DB::table('notifier_signals')->distinct()->count('correlation_key'));

        // A form that is not on the published site, and a site that is not published, take no entry.
        $this->post('/site/ann-form/forms/'.Str::uuid(), ['f' => self::GOOD])->assertNotFound();
        $this->actingAs($ann)->postJson("/settings/sites/{$site['id']}/unpublish")->assertOk();
        $this->signOut();
        $this->post("/site/ann-form/forms/$block", ['f' => self::GOOD])->assertNotFound();
        $this->assertSame($before, $kept());
        Http::assertNothingSent();
    }

    public function test_the_site_keeps_a_bounded_number_of_entries(): void
    {
        $ann = $this->person('ann@example.test');
        [$site, $block] = $this->siteWithForm($ann, 'ann-form', 'user', null, [['label' => 'Note', 'type' => 'text', 'required' => true]]);
        // The site is full: the number of kept entries is at its limit.
        $now = now();
        foreach (array_chunk(range(1, SiteForms::MAX_KEPT), 500) as $chunk) {
            DB::table('site_form_entries')->insert(array_map(fn () => ['id' => (string) Str::uuid(), 'site_id' => $site['id'], 'block_id' => $block, 'page_slug' => 'home',
                'form_title' => 'Write to us', 'answers' => 'x', 'read_at' => $now, 'created_at' => $now, 'updated_at' => $now], $chunk));
        }
        $this->send('ann-form', $block, ['f1' => 'One more'])->assertRedirect("/site/ann-form?form=$block&problem=full");
        $this->assertSame(SiteForms::MAX_KEPT, DB::table('site_form_entries')->count());
        $this->get("/site/ann-form?form=$block&problem=full")->assertOk()->assertSee(SiteForms::PROBLEMS['full']);
        // The owner reads a page of fifty at a time.
        $list = $this->actingAs($ann)->postJson("/settings/sites/{$site['id']}/entries")->assertOk()->json();
        $this->assertSame([SiteForms::PAGE, true], [count($list['entries']), $list['more']]);
    }

    public function test_a_form_on_a_page_for_members_takes_entries_of_members_only(): void
    {
        $agent = $this->person('agent@example.test');
        $member = $this->person('member@example.test');
        $org = $this->madeOrg($agent, 'Bean Club');
        $this->memberOf($org, $member);
        [$site, $block] = $this->siteWithForm($agent, 'bean-club', 'organization', $org);
        DB::table('site_pages')->where('id', $site['front_page_id'])->update(['members_only' => 'members']);
        $this->publishMade($agent, $site);
        $this->signOut();
        $this->post("/site/bean-club/forms/$block", ['f' => self::GOOD])->assertNotFound();
        $html = (string) $this->actingAs($member)->get('/site/bean-club')->assertOk()->getContent();
        preg_match('/name="stamp" value="([^"]+)"/', $html, $m);
        $this->travel(5)->seconds();
        $this->actingAs($member)->post("/site/bean-club/forms/$block", ['stamp' => html_entity_decode($m[1]), 'f' => self::GOOD])->assertRedirect("/site/bean-club?sent=$block");
        $this->assertSame(1, DB::table('site_form_entries')->count());
    }
}
