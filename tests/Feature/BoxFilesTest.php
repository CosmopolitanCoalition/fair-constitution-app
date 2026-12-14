<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Jobs\Display\BoxCopyStep;
use App\Models\User;
use App\Services\Display\BoxCopies;
use App\Services\Display\DiskSpace;
use App\Services\Household\Households;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0741 (lane box-files): the files of a USB drive of the display box, and the PIN pairing.
 * The box's device service is faked with Http::fake, and the free space with a fake DiskSpace.
 * Pins: a folder is listed in pages; a video is streamed in ranges; a file kind outside the list and a
 * path with a dot-dot part never reach the box; a copy resumes after a stop from where it stopped, and
 * is refused when space is short; a PIN pairing passes the PIN and the answer; a guest cannot copy or pair.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class BoxFilesTest extends TestCase
{
    private const BOX = 'http://device.test';

    /** The media folder of the test person. */
    private ?string $folder = null;

    /** The files of the fake drive, by path. */
    private array $drive = [];

    /** The most bytes the fake box gives in one read, as the real box caps a range. */
    private int $boxCap = 4;

    /** Called by the fake box before each read, with the number of reads so far. */
    private $onRead = null;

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
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_02_130000_create_dock_states_table', '2026_11_04_200000_create_node_choices_table',
            '2026_12_03_120000_create_personal_notes_table', '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials', '2026_12_13_120000_create_households',
            '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_14_140000_create_display_pins_table', '2026_12_15_170000_create_display_settings_table',
            '2026_12_16_120000_create_assistant_tool_switches', '2026_12_19_140000_create_display_shell_tables', '2027_01_02_210000_create_box_copies'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'services.device.url' => self::BOX, 'services.device.token' => 'test-device-token',
            'display.copy_reserve_bytes' => 0]);
        $this->freeSpace(10_000_000_000);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        if ($this->folder !== null && is_dir($this->folder)) {
            $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->folder, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($items as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir($this->folder);
        }
        parent::tearDown();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function displayKey(User $owner): string
    {
        $id = (string) Str::uuid();
        DB::table('api_keys')->insert(['id' => $id, 'user_id' => $owner->id, 'name' => 'Display', 'key_hash' => hash('sha256', $id), 'key_prefix' => 'cga_test',
            'scopes' => json_encode(['kiosk:login']), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function onDisplay(User $u, string $key, string $household, array $more = []): static
    {
        return $this->actingAs($u)->withSession(['kiosk' => true, 'display' => ['device' => $key, 'household' => $household] + $more]);
    }

    /** A media folder connected for the person. */
    private function mediaFolder(User $u): string
    {
        $this->folder = sys_get_temp_dir().DIRECTORY_SEPARATOR.'bxf-'.Str::lower(Str::random(10));
        mkdir($this->folder);
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => 'media', 'config' => json_encode(['root_path' => $this->folder]),
            'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);

        return (string) realpath($this->folder);
    }

    private function freeSpace(?int $bytes): void
    {
        $this->app->instance(DiskSpace::class, new class($bytes) extends DiskSpace
        {
            public function __construct(private readonly ?int $bytes) {}

            public function free(string $path): ?int
            {
                return $this->bytes;
            }
        });
    }

    /** The fake box: drives (files, tree), the byte reads in ranges, and the PIN pairing. */
    private function fakeBox(): void
    {
        $reads = 0;
        Http::fake(function (HttpRequest $req) use (&$reads) {
            $body = $req->data();
            if (str_ends_with($req->url(), '/drives/read')) {
                $data = $this->drive[$body['path'] ?? ''] ?? null;
                if ($data === null) {
                    return Http::response(['error' => 'That file is not on the drive.'], 404);
                }
                $reads++;
                if ($this->onRead !== null) {
                    ($this->onRead)($reads);
                }
                $range = $req->header('Range')[0] ?? '';
                if (! preg_match('/^bytes=(\d+)-(\d*)$/', $range, $m)) {
                    return Http::response($data, 200, ['Content-Type' => 'video/mp4', 'Content-Length' => (string) strlen($data)]);
                }
                $start = (int) $m[1];
                $end = min(strlen($data) - 1, $m[2] === '' ? strlen($data) - 1 : (int) $m[2], $start + $this->boxCap - 1);

                return Http::response(substr($data, $start, $end - $start + 1), 206, ['Content-Type' => 'video/mp4', 'Accept-Ranges' => 'bytes',
                    'Content-Range' => 'bytes '.$start.'-'.$end.'/'.strlen($data), 'Content-Length' => (string) ($end - $start + 1)]);
            }
            if (str_ends_with($req->url(), '/drives')) {
                return match ($body['action'] ?? '') {
                    'files' => Http::response(['id' => 'sdb1', 'path' => $body['path'], 'entries' => [['name' => 'b.mp4', 'folder' => false, 'size' => 9, 'kind' => 'video']],
                        'offset' => $body['offset'], 'size' => 1, 'total' => 3, 'more' => true, 'cut' => false]),
                    'tree' => Http::response(['id' => 'sdb1', 'label' => 'STICK', 'name' => 'Holiday', 'folder' => true,
                        'files' => [['path' => 'a.mp4', 'size' => 10], ['path' => 'sub/b.mp3', 'size' => 6]], 'bytes' => 16]),
                    default => Http::response(['error' => 'Unknown action.'], 400),
                };
            }
            if (str_ends_with($req->url(), '/bluetooth')) {
                return match ($body['action'] ?? '') {
                    'pin_pair' => Http::response(['session' => 'abcdef0123456789', 'address' => $body['address'], 'state' => 'confirm', 'pin' => '482913', 'question' => true, 'seconds_left' => 59]),
                    'pin_state' => Http::response(['session' => $body['session'], 'state' => 'confirm', 'pin' => '482913', 'question' => true, 'seconds_left' => 50]),
                    'pin_answer' => Http::response(['session' => $body['session'], 'state' => $body['answer'] === 'yes' ? 'waiting' : 'refused', 'pin' => null, 'question' => false, 'seconds_left' => 0]),
                    'pin_stop' => Http::response(['session' => $body['session'], 'state' => 'stopped', 'pin' => null, 'question' => false, 'seconds_left' => 0]),
                    default => Http::response(['error' => 'Unknown action.'], 400),
                };
            }

            return Http::response([], 404);
        });
    }

    /** @return array{0: User, 1: string, 2: string} the owner, the display key and the household */
    private function display(): array
    {
        $ann = $this->person('ann@example.test');
        $h = (string) app(Households::class)->home($ann->id)->id;

        return [$ann, $this->displayKey($ann), $h];
    }

    public function test_a_folder_is_listed_in_pages(): void
    {
        $this->fakeBox();
        [$ann, $key, $h] = $this->display();
        $this->onDisplay($ann, $key, $h)->getJson('/display/box/drives/page?id=sdb1&path=Films&offset=2')->assertOk()
            ->assertJsonPath('entries.0.name', 'b.mp4')->assertJsonPath('entries.0.kind', 'video')->assertJsonPath('offset', 2)->assertJsonPath('more', true);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::BOX.'/drives' && $r['action'] === 'files' && $r['path'] === 'Films' && $r['offset'] === 2
            && $r['display'] === $key && $r['caller']['level'] === 'manager');
        $this->onDisplay($ann, $key, $h)->getJson('/display/box/drives/page?id=sdb1&path=Films/../..')->assertUnprocessable();
        $this->onDisplay($ann, $key, $h, ['mode' => 'guest'])->getJson('/display/box/drives/page?id=sdb1')->assertForbidden();
    }

    public function test_a_video_is_streamed_in_ranges_and_other_kinds_never_reach_the_box(): void
    {
        $this->fakeBox();
        $this->drive = ['Films/b.mp4' => 'abcdefghij'];
        [$ann, $key, $h] = $this->display();

        // A kind outside the list, a path with a dot-dot part and a guest never reach the box.
        $this->onDisplay($ann, $key, $h)->get('/display/box/drives/stream?id=sdb1&path=tools/run.sh')->assertStatus(415);
        $this->onDisplay($ann, $key, $h)->get('/display/box/drives/stream?id=sdb1&path=../etc/a.mp4')->assertStatus(422);
        $this->onDisplay($ann, $key, $h, ['mode' => 'guest'])->getJson('/display/box/drives/stream?id=sdb1&path=Films/b.mp4')->assertForbidden();
        Http::assertNothingSent();

        $res = $this->onDisplay($ann, $key, $h)->withHeaders(['Range' => 'bytes=2-'])->get('/display/box/drives/stream?id=sdb1&path=Films/b.mp4');
        $res->assertStatus(206);
        $this->assertSame('bytes 2-5/10', $res->headers->get('Content-Range'));
        $this->assertSame('video/mp4', $res->headers->get('Content-Type'));
        $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
        $this->assertSame('cdef', $res->streamedContent());
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::BOX.'/drives/read' && $r->header('Range') === ['bytes=2-'] && $r['path'] === 'Films/b.mp4'
            && $r['display'] === $key && $r['caller']['level'] === 'manager' && $r->hasHeader('X-Device-Token', 'test-device-token'));
    }

    public function test_a_copy_resumes_after_a_stop_from_where_it_stopped(): void
    {
        Queue::fake();
        $this->fakeBox();
        [$ann, $key, $h] = $this->display();
        $root = $this->mediaFolder($ann);
        $this->drive = ['Holiday/a.mp4' => '0123456789', 'Holiday/sub/b.mp3' => 'ABCDEF'];

        $out = $this->onDisplay($ann, $key, $h)->postJson('/display/box/copies', ['id' => 'sdb1', 'path' => 'Holiday'])->assertOk()
            ->assertJsonPath('status', 'running')->assertJsonPath('files_total', 2)->assertJsonPath('bytes_total', 16)->json();
        Queue::assertPushed(BoxCopyStep::class, fn (BoxCopyStep $j) => $j->copyId === $out['id']);
        $chain = (string) DB::table('box_copies')->where('id', $out['id'])->value('chain');

        // The person presses Stop after the second read. The step ends after that read.
        $this->onRead = function (int $n) use ($out) {
            if ($n === 2) {
                DB::table('box_copies')->where('id', $out['id'])->update(['status' => 'stopped']);
            }
        };
        $this->assertSame('stopped', app(BoxCopies::class)->step($out['id'], $chain, 30));
        $dest = $root.DIRECTORY_SEPARATOR.BoxCopies::FOLDER.DIRECTORY_SEPARATOR.'STICK'.DIRECTORY_SEPARATOR.'Holiday';
        $this->assertSame('01234567', file_get_contents($dest.DIRECTORY_SEPARATOR.'a.mp4.part'));
        $this->assertFileDoesNotExist($dest.DIRECTORY_SEPARATOR.'a.mp4');
        $this->onDisplay($ann, $key, $h)->getJson('/display/box/copies')->assertOk()->assertJsonPath('copies.0.status', 'stopped')->assertJsonPath('copies.0.bytes_done', 8);

        // Go on: a new chain, and the next read starts at byte 8, not at the start.
        $this->onRead = null;
        $this->onDisplay($ann, $key, $h)->postJson('/display/box/copies/'.$out['id'].'/resume')->assertOk()->assertJsonPath('status', 'running');
        $next = (string) DB::table('box_copies')->where('id', $out['id'])->value('chain');
        $this->assertNotSame($chain, $next);
        // A step of the old chain does nothing.
        $this->assertSame('stale', app(BoxCopies::class)->step($out['id'], $chain, 30));
        $this->assertSame('01234567', file_get_contents($dest.DIRECTORY_SEPARATOR.'a.mp4.part'));
        $this->assertSame('done', app(BoxCopies::class)->step($out['id'], $next, 30));
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/drives/read') && $r->header('Range') === ['bytes=8-9']);
        $this->assertSame('0123456789', file_get_contents($dest.DIRECTORY_SEPARATOR.'a.mp4'));
        $this->assertSame('ABCDEF', file_get_contents($dest.DIRECTORY_SEPARATOR.'sub'.DIRECTORY_SEPARATOR.'b.mp3'));
        $this->assertFileDoesNotExist($dest.DIRECTORY_SEPARATOR.'a.mp4.part');
        $this->onDisplay($ann, $key, $h)->getJson('/display/box/copies')->assertOk()->assertJsonPath('copies.0.status', 'done')
            ->assertJsonPath('copies.0.files_done', 2)->assertJsonPath('copies.0.bytes_done', 16)->assertJsonPath('copies.0.percent', 100);
    }

    public function test_a_copy_is_refused_when_space_is_short(): void
    {
        Queue::fake();
        $this->fakeBox();
        [$ann, $key, $h] = $this->display();
        $this->mediaFolder($ann);
        $this->freeSpace(15);

        $this->onDisplay($ann, $key, $h)->postJson('/display/box/copies', ['id' => 'sdb1', 'path' => 'Holiday'])->assertStatus(507)
            ->assertJsonPath('message', fn ($m) => str_contains((string) $m, 'not enough free space'));
        $this->assertSame(0, DB::table('box_copies')->count());
        Queue::assertNothingPushed();

        // With room the copy starts. Stopped, it goes on only while the rest still fits.
        $this->freeSpace(1000);
        $id = $this->onDisplay($ann, $key, $h)->postJson('/display/box/copies', ['id' => 'sdb1', 'path' => 'Holiday'])->assertOk()->json('id');
        $this->onDisplay($ann, $key, $h)->postJson('/display/box/copies/'.$id.'/stop')->assertOk()->assertJsonPath('status', 'stopped');
        $this->freeSpace(3);
        $this->onDisplay($ann, $key, $h)->postJson('/display/box/copies/'.$id.'/resume')->assertStatus(507);
        $this->assertSame('stopped', DB::table('box_copies')->where('id', $id)->value('status'));
    }

    public function test_a_copy_needs_a_connected_media_folder(): void
    {
        Queue::fake();
        $this->fakeBox();
        [$ann, $key, $h] = $this->display();
        $this->onDisplay($ann, $key, $h)->postJson('/display/box/copies', ['id' => 'sdb1', 'path' => 'Holiday'])->assertStatus(409);
        Queue::assertNothingPushed();
    }

    public function test_a_pin_pairing_passes_the_pin_and_the_answer(): void
    {
        $this->fakeBox();
        [$ann, $key, $h] = $this->display();
        $this->onDisplay($ann, $key, $h)->postJson('/display/box/bluetooth/pin', ['address' => 'aa:bb:cc:dd:ee:07'])->assertOk()
            ->assertJsonPath('pin', '482913')->assertJsonPath('state', 'confirm');
        Http::assertSent(fn (HttpRequest $r) => ($r['action'] ?? '') === 'pin_pair' && $r['address'] === 'AA:BB:CC:DD:EE:07' && $r['caller']['level'] === 'manager');
        $this->onDisplay($ann, $key, $h)->getJson('/display/box/bluetooth/pin?session=abcdef0123456789')->assertOk()->assertJsonPath('pin', '482913');
        $this->onDisplay($ann, $key, $h)->postJson('/display/box/bluetooth/pin/answer', ['session' => 'abcdef0123456789', 'answer' => 'yes'])->assertOk()->assertJsonPath('state', 'waiting');
        $this->onDisplay($ann, $key, $h)->postJson('/display/box/bluetooth/pin/answer', ['session' => 'abcdef0123456789', 'answer' => 'no'])->assertOk()->assertJsonPath('state', 'refused');
        $this->onDisplay($ann, $key, $h)->postJson('/display/box/bluetooth/pin/stop', ['session' => 'abcdef0123456789'])->assertOk()->assertJsonPath('state', 'stopped');
        // An answer that is not yes, no or digits, and a malformed session, never reach the box.
        foreach (['1234; reboot', 'maybe', ''] as $bad) {
            $this->onDisplay($ann, $key, $h)->postJson('/display/box/bluetooth/pin/answer', ['session' => 'abcdef0123456789', 'answer' => $bad])->assertUnprocessable();
        }
        $this->onDisplay($ann, $key, $h)->getJson('/display/box/bluetooth/pin?session=../x')->assertUnprocessable();
        Http::assertNotSent(fn (HttpRequest $r) => in_array($r['answer'] ?? null, ['1234; reboot', 'maybe'], true));
    }

    public function test_a_guest_cannot_copy_or_pair(): void
    {
        Queue::fake();
        $this->fakeBox();
        [$ann, $key, $h] = $this->display();
        $this->mediaFolder($ann);
        $guest = ['mode' => 'guest'];
        $this->onDisplay($ann, $key, $h, $guest)->postJson('/display/box/copies', ['id' => 'sdb1', 'path' => 'Holiday'])->assertForbidden();
        $this->onDisplay($ann, $key, $h, $guest)->postJson('/display/box/bluetooth/pin', ['address' => 'AA:BB:CC:DD:EE:07'])->assertForbidden();
        $this->onDisplay($ann, $key, $h, $guest)->getJson('/display/box/bluetooth/pin?session=abcdef0123456789')->assertForbidden();
        $this->onDisplay($ann, $key, $h, $guest)->postJson('/display/box/bluetooth/pin/answer', ['session' => 'abcdef0123456789', 'answer' => 'yes'])->assertForbidden();
        // Off the display, on a phone: no level, so nothing either.
        $this->actingAs($ann)->withSession(['kiosk' => false])->postJson('/display/box/copies', ['id' => 'sdb1', 'path' => 'Holiday'])->assertForbidden();
        Http::assertNothingSent();
        Queue::assertNothingPushed();
        $this->assertSame(0, DB::table('box_copies')->count());
    }
}
