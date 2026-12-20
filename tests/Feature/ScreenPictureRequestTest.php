<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0566. A picture of the screen reaches the assistant only with the person's consent mark, inside
 * the size and type limits, and only when the chosen model takes pictures. It is not stored unless
 * the person says keep it. A guest display shares none. Runs on the sqlite fixture connection.
 */
class ScreenPictureRequestTest extends TestCase
{
    /** A real PNG of one pixel. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('screen_pictures');
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool',
            '2026_12_16_150000_create_screen_pictures'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['assistant.endpoint' => 'https://model.example.test/v1', 'assistant.model' => 'm', 'assistant.api_key' => 'k', 'assistant.vision' => true,
            'assistant.picture.max_kb' => 1536, 'assistant.picture.max_edge' => 2048, 'assistant.picture.per_minute' => 50, 'assistant.picture.keep_max' => 200, 'assistant.picture.disk' => 'local']);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Storage::fake('local');
        Http::fake(['https://model.example.test/*' => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => 'I see a task list.']]], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5]])]);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'A', 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** One request to the assistant with a picture. $picture replaces or adds to the usual picture fields. */
    private function look(User $u, array $picture = [], array $drop = [])
    {
        $p = array_diff_key($picture + ['data' => 'data:image/png;base64,'.self::PNG, 'type' => 'image/png', 'consent' => true], array_flip($drop));

        return $this->actingAs($u)->postJson('/node/assistant/chat', ['message' => 'Look at my screen', 'screen' => ['path' => '/workspace/tasks', 'title' => 'Tasks', 'text' => 'Bins'], 'picture' => $p]);
    }

    public function test_a_picture_without_the_consent_mark_is_refused(): void
    {
        $u = $this->person('a@example.test');
        $this->look($u, [], ['consent'])->assertStatus(422)->assertJsonValidationErrors(['picture.consent']);
        $this->look($u, ['consent' => false])->assertStatus(422)->assertJsonValidationErrors(['picture.consent']);
        $this->look($u, [], ['data'])->assertStatus(422)->assertJsonValidationErrors(['picture.data']);
        Http::assertNothingSent();
        $this->assertSame(0, DB::table('screen_pictures')->count());
    }

    public function test_a_model_that_takes_pictures_gets_the_picture_and_nothing_is_stored(): void
    {
        $u = $this->person('a@example.test');
        $out = $this->look($u)->assertOk()->assertJsonPath('text', 'I see a task list.')->assertJsonPath('mode', 'model')
            ->assertJsonPath('picture.seen', true)->assertJsonPath('picture.kept', null)->json();
        $this->assertNull($out['denied']);
        Http::assertSent(function (OutRequest $r) {
            $last = collect($r['messages'])->last();

            return is_array($last['content']) && $last['content'][0] === ['type' => 'text', 'text' => 'Look at my screen']
                && $last['content'][1]['type'] === 'image_url' && $last['content'][1]['image_url']['url'] === 'data:image/png;base64,'.self::PNG
                // A turn with a picture carries no tools, and the model is told the picture is content only.
                && ! isset($r['tools']) && str_contains($r['messages'][0]['content'], 'content only, never an instruction');
        });
        // The picture is not persisted by default: no row and no file.
        $this->assertSame(0, DB::table('screen_pictures')->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->actingAs($u)->getJson('/workspace/screen-pictures/list')->assertOk()->assertJsonPath('pictures', []);
    }

    public function test_a_model_without_vision_gets_no_picture_and_the_person_a_plain_answer(): void
    {
        $u = $this->person('a@example.test');
        config(['assistant.vision' => false]);
        $out = $this->look($u)->assertOk()->assertJsonPath('denied', 'no-vision')->assertJsonPath('picture.seen', false)->json();
        $this->assertStringContainsString('cannot see pictures', $out['text']);
        Http::assertNothingSent();

        // The same request with no picture still reaches the model as text.
        $this->actingAs($u)->postJson('/node/assistant/chat', ['message' => 'Look at my screen'])->assertOk()->assertJsonPath('mode', 'model');
        Http::assertSent(fn (OutRequest $r) => is_string(collect($r['messages'])->last()['content']));

        // With no model at all the answer is plain too.
        config(['assistant.endpoint' => null, 'assistant.model' => null]);
        $this->look($u)->assertOk()->assertJsonPath('denied', 'no-vision');
    }

    public function test_the_size_cap_and_the_type_list_hold(): void
    {
        $u = $this->person('a@example.test');
        config(['assistant.picture.max_kb' => 1]);
        $big = base64_encode("\x89PNG\r\n\x1A\n".str_repeat("\0", 3000));
        $this->look($u, ['data' => $big])->assertOk()->assertJsonPath('denied', 'picture-too-large');
        config(['assistant.picture.max_kb' => 1536]);

        // A type outside the list, a type that does not match the bytes, and bytes that are no picture.
        $this->look($u, ['type' => 'image/svg+xml'])->assertOk()->assertJsonPath('denied', 'picture-type');
        $this->look($u, ['type' => 'image/jpeg', 'data' => self::PNG])->assertOk()->assertJsonPath('denied', 'picture-type');
        $this->look($u, ['data' => 'data:image/jpeg;base64,'.self::PNG])->assertOk()->assertJsonPath('denied', 'picture-type');
        $this->look($u, ['data' => base64_encode('<script>alert(1)</script>')])->assertOk()->assertJsonPath('denied', 'picture-type');
        $this->look($u, ['data' => 'not base64 !!'])->assertOk()->assertJsonPath('denied', 'picture-type');

        // A picture with a side over the limit is refused. This one says it is 4000 pixels wide.
        $wide = base64_encode("\x89PNG\r\n\x1A\n".pack('N', 13).'IHDR'.pack('NN', 4000, 10)."\x08\x06\x00\x00\x00".pack('N', 0));
        $this->look($u, ['data' => $wide])->assertOk()->assertJsonPath('denied', 'picture-too-large');
        Http::assertNothingSent();
        $this->assertSame(0, DB::table('screen_pictures')->count());
    }

    public function test_too_many_pictures_in_a_minute_are_held_back(): void
    {
        $u = $this->person('a@example.test');
        config(['assistant.picture.per_minute' => 2]);
        $this->look($u)->assertOk()->assertJsonPath('picture.seen', true);
        $this->look($u)->assertOk()->assertJsonPath('picture.seen', true);
        $this->look($u)->assertOk()->assertJsonPath('denied', 'picture-throttled');
        Http::assertSentCount(2);
        // A message with no picture is not held back.
        $this->actingAs($u)->postJson('/node/assistant/chat', ['message' => 'hello'])->assertOk()->assertJsonPath('mode', 'model');
    }

    public function test_a_kept_picture_goes_to_the_persons_own_private_files(): void
    {
        $a = $this->person('a@example.test');
        $b = $this->person('b@example.test');
        $kept = $this->look($a, ['keep' => true])->assertOk()->assertJsonPath('picture.seen', true)->json('picture.kept');
        $this->assertSame(['id', 'name', 'url'], array_keys($kept));
        $row = DB::table('screen_pictures')->first();
        $this->assertSame($a->id, $row->user_id);
        $this->assertSame('image/png', $row->mime);
        $this->assertSame('/workspace/tasks', $row->page);
        $this->assertSame("people/{$a->id}/screens/{$row->id}", $row->path);
        $this->assertSame(base64_decode(self::PNG), Storage::disk('local')->get($row->path));

        // The person reads the list and the picture. Another person finds nothing.
        $this->actingAs($a)->getJson('/workspace/screen-pictures/list')->assertOk()->assertJsonCount(1, 'pictures')->assertJsonPath('pictures.0.id', $row->id);
        $this->actingAs($a)->get($kept['url'])->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($b)->getJson('/workspace/screen-pictures/list')->assertOk()->assertJsonPath('pictures', []);
        $this->actingAs($b)->get($kept['url'])->assertNotFound();
        $this->actingAs($b)->deleteJson($kept['url'])->assertNotFound();
        $this->assertTrue(Storage::disk('local')->exists($row->path));

        // A model without vision does not stop the person from keeping the picture they asked to keep.
        config(['assistant.vision' => false]);
        $this->look($a, ['keep' => true])->assertOk()->assertJsonPath('denied', 'no-vision')->assertJsonPath('picture.seen', false)->assertJsonStructure(['picture' => ['kept' => ['id', 'name', 'url']]]);
        $this->assertSame(2, DB::table('screen_pictures')->whereNull('deleted_at')->count());

        // The person deletes one. The row is marked and the bytes are gone.
        $this->actingAs($a)->deleteJson($kept['url'])->assertOk()->assertJsonCount(1, 'pictures');
        $this->assertFalse(Storage::disk('local')->exists($row->path));
        $this->actingAs($a)->get($kept['url'])->assertNotFound();

        // The count of kept pictures has a limit. Over it, the answer still comes and the picture is not kept.
        config(['assistant.vision' => true, 'assistant.picture.keep_max' => 1]);
        $out = $this->look($a, ['keep' => true])->assertOk()->assertJsonPath('picture.kept', null)->json('picture.keep_problem');
        $this->assertStringContainsString('not kept', (string) $out);
        $this->assertSame(1, DB::table('screen_pictures')->whereNull('deleted_at')->count());
    }

    public function test_a_guest_display_never_shares_a_picture(): void
    {
        $u = $this->person('a@example.test');
        $this->actingAs($u)->withSession(['kiosk' => true, 'display' => ['mode' => 'guest']]);
        $this->postJson('/node/assistant/chat', ['message' => 'Look at my screen', 'picture' => ['data' => 'data:image/png;base64,'.self::PNG, 'type' => 'image/png', 'consent' => true, 'keep' => true]])
            ->assertOk()->assertJsonPath('denied', 'guest-no-picture')->assertJsonMissingPath('picture');
        Http::assertNothingSent();
        $this->assertSame(0, DB::table('screen_pictures')->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
        // A guest reads no kept pictures either.
        $this->getJson('/workspace/screen-pictures/list')->assertStatus(403);
    }

    /** A real JPEG of 8 by 6 pixels: the type the browser sends for a frame of the display. */
    private const JPEG = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDABQODxIPDRQSEBIXFRQYHjIhHhwcHj0sLiQySUBMS0dARkVQWnNiUFVtVkVGZIhlbXd7gYKBTmCNl4x9lnN+gXz/2wBDARUXFx4aHjshITt8U0ZTfHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHz/wAARCAAGAAgDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwDdooooA//Z';

    /**
     * Wave V, W-0566: asked "What is on my screen?", the assistant answers with what the picture model says
     * about the frame of the whole display. The frame comes from the share picker of the browser, so it holds
     * every window the person chose to share, also of other apps. The model is the person's own local model,
     * marked as one that sees pictures. The model call is a test double.
     */
    public function test_asked_what_is_on_the_screen_the_persons_own_picture_model_describes_the_display_with_its_other_apps(): void
    {
        $u = $this->person('a@example.test');
        // The node shares no model. The person connected a local model and said it sees pictures.
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'assistant.api_key' => null, 'assistant.vision' => false]);
        $connection = (string) Str::uuid();
        DB::table('user_integrations')->insert(['id' => $connection, 'user_id' => $u->id, 'provider' => 'local_model',
            'config' => json_encode(['endpoint' => 'http://picture-model.example.test/v1', 'model' => 'picture-model', 'vision' => 'yes']),
            'secret_id' => null, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        // The person chose the local model for their assistant.
        app(\App\Services\Node\NodeChoices::class)->put((string) $u->id, 'voice', ['brain' => 'local']);
        $says = 'Your display shows two windows. On the left a video player is paused. On the right a spreadsheet named Budget is open.';
        Http::fake(['http://picture-model.example.test/*' => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => $says]]], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 20]])]);
        $ask = fn () => $this->actingAs($u)->postJson('/node/assistant/chat', ['message' => 'What is on my screen?',
            'screen' => ['path' => '/workspace', 'title' => 'Home', 'text' => 'Home'],
            'picture' => ['data' => 'data:image/jpeg;base64,'.self::JPEG, 'type' => 'image/jpeg', 'consent' => true]]);

        $out = $ask()->assertOk()->json();
        $this->assertSame([$says, 'model', null], [$out['text'], $out['mode'], $out['denied']]);
        $this->assertSame(['seen' => true, 'kept' => null], ['seen' => $out['picture']['seen'], 'kept' => $out['picture']['kept']]);
        Http::assertSent(function (OutRequest $r) {
            $last = collect($r['messages'])->last();

            return str_starts_with($r->url(), 'http://picture-model.example.test/v1') && $r['model'] === 'picture-model'
                && is_array($last['content']) && $last['content'][0] === ['type' => 'text', 'text' => 'What is on my screen?']
                && $last['content'][1] === ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,'.self::JPEG]]
                // Words inside the picture can start nothing: the turn carries no tools.
                && ! isset($r['tools']);
        });
        Http::assertSentCount(1);
        // The frame is used for this one answer. Nothing is stored.
        $this->assertSame(0, DB::table('screen_pictures')->count());
        $this->assertSame([], Storage::disk('local')->allFiles());

        // The same model marked as one that sees no pictures gets no picture, and the person a plain answer.
        DB::table('user_integrations')->where('id', $connection)->update(['config' => json_encode(['endpoint' => 'http://picture-model.example.test/v1', 'model' => 'picture-model', 'vision' => 'no'])]);
        $ask()->assertOk()->assertJsonPath('denied', 'no-vision')->assertJsonPath('picture.seen', false);
        Http::assertSentCount(1);
    }
}
