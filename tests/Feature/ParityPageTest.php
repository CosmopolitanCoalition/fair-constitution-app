<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\ToolCatalog;
use App\Services\Devices\ScreenPages;
use App\Services\Parity\ParityList;
use App\Services\Routines\Routines;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Lane parity-page (W-0632, W-0536). The parity list of the home assistant's features:
 * the checked-in list holds no personal or host data, every page and tool it names exists,
 * only the node operator sets a mark, a mark holds who set it and when, and the page never
 * marks a row by itself. Runs on the sqlite fixture connection with a minimal users table.
 */
class ParityPageTest extends TestCase
{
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
            $t->string('timezone')->default('UTC');
            $t->boolean('is_operator')->default(false);
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('parity_marks');
        foreach (['2026_12_28_140000_create_parity_marks'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        ScreenPages::forget();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** @return array<string, mixed> the checked-in list */
    private function listFile(): array
    {
        $this->assertFileExists(ParityList::path());
        $data = json_decode((string) file_get_contents(ParityList::path()), true);
        $this->assertIsArray($data, 'The parity list is not valid JSON.');

        return $data;
    }

    public function test_the_checker_finds_each_kind_of_personal_or_host_data(): void
    {
        $this->assertSame(['email'], ParityList::problems('Write to someone@example.org'));
        $this->assertContains('phone', ParityList::problems('Call +1 555 123 4567'));
        $this->assertContains('phone', ParityList::problems('Call 5551234567'));
        $this->assertContains('ipv4', ParityList::problems('The box at 10.0.0.12'));
        $this->assertContains('ipv6', ParityList::problems('The box at fe80:0:0:0:1:2:3:4'));
        $this->assertContains('url', ParityList::problems('See https://box.example.org/page'));
        $this->assertContains('url', ParityList::problems('See www.example'));
        // Row ids, ranges and dates are not personal data.
        $this->assertSame([], ParityList::problems('J-0001 to J-0023, N-defiant-ready, W-0632, 2026-12-13'));
        // A day with a time in a note is not a phone number.
        $this->assertSame([], ParityList::problems('Looked on 2026-12-13 10:30, it worked'));
    }

    public function test_the_data_file_is_clean(): void
    {
        $text = (string) file_get_contents(ParityList::path());
        $this->assertSame([], ParityList::problems($text), 'The parity list holds an email address, a phone number, an IP address or a web address.');
        $data = $this->listFile();
        $this->assertNotEmpty($data['features']);
        $ids = [];
        foreach ($data['features'] as $f) {
            $this->assertSame([], ParityList::problems(json_encode($f)), "Row {$f['id']} holds personal or host data.");
            $this->assertContains($f['group'], $data['groups'], "Row {$f['id']} has an unknown group.");
            $this->assertContains($f['group'], ['voice', 'media', 'home', 'calendar', 'messages', 'assistant', 'system']);
            $this->assertNotContains($f['id'], $ids, "Row {$f['id']} is listed twice.");
            $ids[] = $f['id'];
            $this->assertNotEmpty($f['rows']);
            foreach ($f['rows'] as $row) {
                // A row id or a range of row ids, and nothing else.
                $this->assertMatchesRegularExpression('/^[JN]-[A-Za-z0-9\-]+( to [JN]-[A-Za-z0-9\-]+)?$/', $row);
            }
            $this->assertMatchesRegularExpression('/^W-\d{4}$/', $f['work_row']);
            $this->assertContains($f['statecraft']['kind'], ['page', 'tool', 'none']);
            // The list holds only these keys, so no other data rides along.
            $this->assertSame(['id', 'name', 'rows', 'group', 'statecraft', 'work_row', 'source'], array_keys($f));
        }
    }

    public function test_every_referenced_registry_row_and_tool_exists(): void
    {
        $data = $this->listFile();
        foreach ($data['features'] as $f) {
            $link = $f['statecraft'];
            if ($link['kind'] === 'page') {
                $page = ScreenPages::find($link['id']);
                $this->assertNotNull($page, "Row {$f['id']} names page {$link['id']}, which is not in the page registry.");
                $this->assertSame($link['id'], $page['id']);
            } elseif ($link['kind'] === 'tool') {
                $this->assertNotNull(ToolCatalog::find($link['id']), "Row {$f['id']} names tool {$link['id']}, which is not in the tool catalogue.");
            } else {
                $this->assertNull($link['id']);
            }
        }
        foreach ($data['group_parts'] as $group => $parts) {
            foreach ($parts['toolkits'] as $toolkit) {
                $this->assertArrayHasKey($toolkit, ToolCatalog::TOOLKITS, "Group $group names toolkit $toolkit.");
            }
            foreach ($parts['pages'] as $pageId) {
                $this->assertSame($pageId, ScreenPages::find($pageId)['id'] ?? null, "Group $group names page $pageId.");
            }
            foreach ($parts['routine_kinds'] as $kind) {
                $this->assertArrayHasKey($kind, Routines::KINDS, "Group $group names routine step kind $kind.");
            }
        }
    }

    public function test_only_an_operator_sets_a_mark(): void
    {
        // A guest is refused before anyone signs in.
        $this->postJson('/node/parity/mark', ['feature' => 'voice-long-listening', 'state' => 'seen'])->assertUnauthorized();
        $pat = $this->person('pat@example.test');
        $this->actingAs($pat)->get('/node/parity')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Node/Parity')
            ->where('can_mark', false)->where('ready', true)->has('rows')->has('package'));
        $this->actingAs($pat)->postJson('/node/parity/mark', ['feature' => 'voice-long-listening', 'state' => 'seen', 'looked_on' => now()->toDateString()])->assertForbidden();
        $this->assertSame(0, DB::table('parity_marks')->count());
        // The service refuses a person who is not the operator too.
        $this->assertNotNull(app(ParityList::class)->mark($pat, 'voice-long-listening', 'seen', now()->toDateString(), null));
        $this->assertSame(0, DB::table('parity_marks')->count());

        $op = $this->person('op@example.test', true);
        $this->actingAs($op)->postJson('/node/parity/mark', ['feature' => 'voice-long-listening', 'state' => 'seen', 'looked_on' => now()->toDateString()])->assertOk();
        $this->assertSame(1, DB::table('parity_marks')->count());
    }

    public function test_a_mark_holds_who_and_when(): void
    {
        $op = $this->person('op@example.test', true);
        $day = now()->subDay()->toDateString();
        $res = $this->actingAs($op)->postJson('/node/parity/mark', ['feature' => 'media-full-screen', 'state' => 'seen', 'looked_on' => $day, 'note' => 'Played a film on the display.'])->assertOk()->json();
        $row = DB::table('parity_marks')->where('feature_id', 'media-full-screen')->first();
        $this->assertSame((string) $op->id, (string) $row->marked_by);
        $this->assertNotNull($row->marked_at);
        $this->assertSame($day, substr((string) $row->looked_on, 0, 10));
        $shown = collect($res['rows'])->firstWhere('id', 'media-full-screen');
        $this->assertSame('seen', $shown['mark']['state']);
        $this->assertSame($day, $shown['mark']['looked_on']);
        $this->assertSame('Op', $shown['mark']['by_name']);
        $this->assertNotNull($shown['mark']['at']);
        $this->assertStringContainsString('Full-screen player', $res['export']);
        $this->assertStringContainsString('seen on '.$day, $res['export']);

        // A later mark replaces it, with the new person and time.
        $op2 = $this->person('second@example.test', true);
        $this->actingAs($op2)->postJson('/node/parity/mark', ['feature' => 'media-full-screen', 'state' => 'not_seen', 'looked_on' => '', 'note' => ''])->assertOk();
        $row = DB::table('parity_marks')->where('feature_id', 'media-full-screen')->first();
        $this->assertSame('not_seen', $row->state);
        $this->assertSame((string) $op2->id, (string) $row->marked_by);
        $this->assertSame(1, DB::table('parity_marks')->count());

        // Refusals: seen with no day, a day in the future, a note with an address, a feature not on the list.
        $this->actingAs($op)->postJson('/node/parity/mark', ['feature' => 'media-full-screen', 'state' => 'seen'])->assertStatus(422);
        $this->actingAs($op)->postJson('/node/parity/mark', ['feature' => 'media-full-screen', 'state' => 'seen', 'looked_on' => now()->addDays(2)->toDateString()])->assertStatus(422);
        $this->actingAs($op)->postJson('/node/parity/mark', ['feature' => 'media-full-screen', 'state' => 'seen', 'looked_on' => $day, 'note' => 'Ask someone@example.org'])->assertStatus(422);
        $this->actingAs($op)->postJson('/node/parity/mark', ['feature' => 'no-such-feature', 'state' => 'seen', 'looked_on' => $day])->assertStatus(422);
        $this->actingAs($op)->postJson('/node/parity/mark', ['feature' => 'media-full-screen', 'state' => 'maybe', 'looked_on' => $day])->assertStatus(422);
        $this->assertSame('not_seen', DB::table('parity_marks')->where('feature_id', 'media-full-screen')->value('state'));
    }

    public function test_the_page_never_marks_a_row_by_itself_and_built_is_its_own_column(): void
    {
        $op = $this->person('op@example.test', true);
        $this->actingAs($op)->get('/node/parity')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Node/Parity')->where('can_mark', true));
        $this->assertSame(0, DB::table('parity_marks')->count());

        $list = app(ParityList::class);
        $rows = collect($list->rows());
        $this->assertTrue($rows->every(fn ($r) => $r['mark'] === null), 'A row was marked without the operator.');
        // A page in the registry is built; a row with no page or tool is not. Neither is "seen".
        $this->assertTrue($rows->firstWhere('id', 'voice-long-listening')['built']);
        $this->assertFalse($rows->firstWhere('id', 'calendar-dashboards')['built']);
        $this->assertStringContainsString('not marked', $list->text());

        // The feature package view names each group and the four parts.
        $package = collect($list->groups());
        $this->assertSame(['voice', 'media', 'home', 'calendar', 'messages', 'assistant', 'system'], $package->pluck('group')->all());
        foreach ($package as $g) {
            foreach (['service', 'tab', 'voice', 'routine'] as $part) {
                $this->assertIsBool($g[$part]['exists']);
            }
        }
        $this->assertTrue($package->firstWhere('group', 'calendar')['tab']['exists']);
        $this->assertTrue($package->firstWhere('group', 'calendar')['routine']['exists']);
    }
}
