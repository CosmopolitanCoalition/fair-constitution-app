<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Account\AccountPurge;
use App\Services\Account\ExportSections;
use App\Services\Feed\CommunityGate;
use App\Services\Feed\LocalScopes;
use App\Services\Feed\ScopeReader;
use App\Services\Import\ImportTools;
use App\Services\OutsideArchive\ArchiveFiles;
use App\Services\OutsideArchive\ArchiveReader;
use App\Services\OutsideArchive\CsvItems;
use App\Services\OutsideArchive\ExportRefused;
use App\Services\OutsideArchive\ExportSource;
use App\Services\OutsideArchive\JsonItems;
use App\Services\OutsideArchive\OutsideArchive;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1114: the archive of own posts from other platforms: an export arrives in pieces, is read in
 * bounded runs, stays with its owner, and opens to others only by the owner's choice.
 */
class OutsideArchiveTest extends TestCase
{
    use OutsideArchiveFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootArchive();
        $this->app->instance(ScopeReader::class, new OutsideArchiveTestScopes);
        $this->app->instance(CommunityGate::class, new OutsideArchiveTestGate);
    }

    protected function tearDown(): void
    {
        $this->clearArchive();
        parent::tearDown();
    }

    /** A made-up X export with $n posts, each with one picture. */
    private function export(int $n = 3, string $name = 'x.zip'): string
    {
        $tweets = [];
        $files = [];
        for ($i = 1; $i <= $n; $i++) {
            $tweets[] = ['tweet' => ['id_str' => (string) (1000 + $i), 'created_at' => gmdate('D M d H:i:s O Y', gmmktime(20, 19, 24, 10, $i, 2018)), 'full_text' => "Post $i",
                'extended_entities' => ['media' => [['url' => 'https://t.co/p', 'media_url_https' => "https://pbs.example.org/media/pic$i.jpg"]]]]];
            $files['data/tweets_media/'.(1000 + $i)."-pic$i.jpg"] = str_repeat((string) $i, 10);
        }

        return $this->zip(['data/tweets.js' => 'window.YTD.tweets.part0 = '.json_encode($tweets)] + $files, $name);
    }

    public function test_a_file_arrives_in_pieces_and_goes_on_from_the_byte_that_is_missing(): void
    {
        $ann = $this->person('ann');
        $bytes = (string) file_get_contents($path = $this->export());
        $begin = fn () => $this->actingAs($ann)->postJson('/posts/archive/uploads', ['name' => 'x.zip', 'bytes' => strlen($bytes)])->assertOk()->json();
        $id = $begin()['id'];
        $piece = fn (int $at, string $part) => $this->actingAs($ann)->post("/posts/archive/uploads/$id/pieces", ['offset' => $at, 'piece' => UploadedFile::fake()->createWithContent('p', $part)], ['Accept' => 'application/json']);
        $piece(0, substr($bytes, 0, 100))->assertOk()->assertJson(['state' => 'open', 'received_bytes' => 100]);
        // A piece sent twice, or out of order, is not written: the answer names the byte the box waits for.
        $piece(0, substr($bytes, 0, 100))->assertStatus(409)->assertJson(['expected' => 100]);
        $piece(100, str_repeat('x', strlen($bytes)))->assertStatus(422);
        // The same file chosen again after a lost connection goes on.
        $this->assertSame([$id, 100], [$begin()['id'], $begin()['received_bytes']]);
        $this->assertFalse(ArchiveFiles::waits());
        $piece(100, substr($bytes, 100))->assertOk()->assertJson(['state' => 'waiting']);
        $this->assertTrue(ArchiveFiles::waits());
        $this->assertSame(hash_file('sha256', $path), hash_file('sha256', ArchiveFiles::folder().'/'.$id.'.zip'));

        // Another person does not see the file and cannot touch it.
        $bo = $this->person('bo');
        $this->actingAs($bo)->getJson('/posts/archive/uploads')->assertOk()->assertJson(['data' => []]);
        $this->actingAs($bo)->deleteJson("/posts/archive/uploads/$id")->assertNotFound();
        $this->actingAs($bo)->postJson("/posts/archive/uploads/$id/again")->assertNotFound();

        // The clock does not wait for the reader, so a long export holds no other entry back.
        $entry = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->first(fn ($e) => str_ends_with((string) $e->command, 'archive:read'));
        $this->assertTrue(\App\Support\Clock\ClockGuard::isNoWait($entry));
        $this->assertTrue($entry->filtersPass($this->app));

        // The scheduled command reads it, and removes the export, which holds more than the posts.
        Artisan::call('archive:read');
        $this->assertSame(3, DB::table('outside_archive_posts')->where('owner_id', $ann->id)->count());
        $this->assertFileDoesNotExist(ArchiveFiles::folder().'/'.$id.'.zip');
        $runs = app(ImportTools::class)->view($ann, false)['runs'];
        $this->assertSame(['archive', 'done', 3], [$runs[0]['kind'], $runs[0]['state'], $runs[0]['written']]);

        // A file that is no zip is refused at the first piece, and a cancelled one is gone.
        $other = $this->actingAs($ann)->postJson('/posts/archive/uploads', ['name' => 'a.zip', 'bytes' => 100])->json('id');
        $this->actingAs($ann)->post("/posts/archive/uploads/$other/pieces", ['offset' => 0, 'piece' => UploadedFile::fake()->createWithContent('p', 'MZ not a zip')], ['Accept' => 'application/json'])->assertStatus(422);
        $this->actingAs($ann)->deleteJson("/posts/archive/uploads/$other")->assertOk();
        $this->assertFileDoesNotExist(ArchiveFiles::folder().'/'.$other.'.zip');
    }

    public function test_stated_sizes_do_not_fill_the_box_and_a_done_run_stays_done(): void
    {
        $ann = $this->person('ann');
        $begin = fn (User $u, string $name, int $bytes = 100) => $this->actingAs($u)->postJson('/posts/archive/uploads', ['name' => $name, 'bytes' => $bytes]);
        for ($i = 0; $i < ArchiveFiles::MOST_OPEN; $i++) {
            $last = $begin($ann, "$i.zip")->assertOk()->json('id');
        }
        $begin($ann, 'more.zip')->assertStatus(422);
        $begin($ann, '0.zip')->assertOk(); // the same file goes on
        $this->deleteJson("/posts/archive/uploads/$last")->assertOk();
        $begin($ann, 'more.zip')->assertOk();

        // A file as large as the disk was announced and never came: it holds nobody back after an hour.
        $bo = $this->person('bo');
        $free = (int) disk_free_space(ArchiveFiles::folder());
        DB::table(ArchiveFiles::TABLE)->where('created_by', $ann->id)->update(['total_bytes' => $free]);
        $begin($bo, 'b.zip')->assertStatus(422);
        $this->travel(61)->minutes();
        $begin($bo, 'b.zip')->assertOk();

        // The file of a finished read is removed from the list. The import run keeps its true end.
        $id = $this->bring($this->person('cat'), $this->export())['id'];
        $row = DB::table(ArchiveFiles::TABLE)->where('id', $id)->first();
        $this->assertSame('done', $row->state);
        app(ArchiveFiles::class)->drop($row, 'cancelled');
        $this->assertSame('done', DB::table('import_runs')->where('id', $row->run_id)->value('state'));
    }

    public function test_a_read_stops_at_its_time_and_goes_on_from_its_place(): void
    {
        $ann = $this->person('ann');
        $id = $this->send($ann, $this->export(6));
        $reader = app(ArchiveReader::class);
        // No time at all: each run does one post or one file, saves its place and ends.
        $runs = 0;
        do {
            $state = $reader->work($id, 0.0);
            $runs++;
            $this->assertLessThan(40, $runs);
            if ($runs === 2) {
                $this->assertSame(2, DB::table('outside_archive_posts')->count());
            }
        } while ($state === 'reading');
        $this->assertSame('done', $state);
        $this->assertGreaterThanOrEqual(12, $runs);
        $counts = json_decode((string) DB::table('outside_archive_files')->where('id', $id)->value('counts'), true);
        $this->assertSame([6, 0, 6, 0], [$counts['new'], $counts['known'], $counts['files_new'], $counts['files_missing']]);
        $this->assertSame(6, (int) DB::table('import_runs')->value('written'));

        // While one run holds a file no other run reads it. When its lease ends the next one takes over.
        $id = $this->send($ann, $this->export(2, 'y.zip'));
        DB::table('outside_archive_files')->where('id', $id)->update(['state' => 'reading', 'lease_until' => now()->addMinute()]);
        $this->assertSame('busy', $reader->work($id, 5));
        $this->travel(5)->minutes();
        $this->assertSame('done', $reader->work($id, 5));
    }

    public function test_a_read_that_is_killed_again_and_again_at_one_place_ends_and_the_owner_can_order_it_again(): void
    {
        $ann = $this->person('ann');
        $id = $this->send($ann, $this->export(3));
        $reader = app(ArchiveReader::class);
        $file = fn () => DB::table('outside_archive_files')->where('id', $id);
        $this->assertSame('reading', $reader->work($id, 0.0));
        $kill = fn (int $times) => $file()->update(['state' => 'reading', 'lease_until' => now()->subMinute(),
            'resume' => json_encode(array_filter(['killed' => $times]) + json_decode((string) $file()->value('resume'), true))]);
        // Killed twice before: the third time ends it, and the posts that came in stay.
        $kill(2);
        $this->assertSame('failed', $reader->work($id, 0.0));
        $this->assertStringContainsString('go on from the same place', $this->actingAs($ann)->getJson('/posts/archive/uploads')->json('data.0.reason'));
        $this->assertSame(1, DB::table('outside_archive_posts')->count());
        $this->actingAs($ann)->postJson("/posts/archive/uploads/$id/again")->assertOk();
        $this->assertSame('reading', $reader->work($id, 0.0));
        // A run that gets on writes the number away, so three restarts of the box do not end a long read.
        $kill(1);
        $this->assertSame('reading', $reader->work($id, 0.0));
        $this->assertArrayNotHasKey('killed', json_decode((string) $file()->value('resume'), true));
        $this->assertSame('done', $reader->work($id, 30));
        $this->assertSame(3, DB::table('outside_archive_posts')->count());
    }

    public function test_one_post_the_database_does_not_take_does_not_hold_back_the_others(): void
    {
        $ann = $this->person('ann');
        $tweet = fn (int $id, string $text) => ['tweet' => ['id_str' => (string) $id, 'created_at' => 'Wed Oct 10 20:19:24 +0000 2018', 'full_text' => $text]];
        $path = $this->zip(['data/tweets.js' => 'window.YTD.tweets.part0 = '.json_encode([$tweet(1, "One\0 word"), $tweet(2, 'poison'), $tweet(3, 'Last')])]);
        DB::unprepared("create trigger oa_poison before insert on outside_archive_posts when new.body = 'poison' begin select raise(abort, 'not taken'); end");
        $run = $this->bring($ann, $path);
        $this->assertSame(['done', 2, 1], [$run['state'], $run['counts']['new'], $run['counts']['refused']]);
        $this->assertStringContainsString('could not be saved', $run['problems'][0]);
        // PostgreSQL refuses a text with a NUL character, so none is kept.
        $this->assertEqualsCanonicalizing(['One word', 'Last'], DB::table('outside_archive_posts')->pluck('body')->all());
        // The refused post is not noted as brought in: a later read takes it.
        DB::unprepared('drop trigger oa_poison');
        $this->assertSame([1, 2], [($again = $this->bring($ann, $path))['counts']['new'], $again['counts']['known']]);
    }

    public function test_a_full_disk_stops_the_read_and_the_owner_goes_on_later(): void
    {
        $ann = $this->person('ann');
        $id = $this->send($ann, $this->export(2));
        config(['import_tools.keep_free_min_mb' => 1024 * 1024 * 1024]);
        $this->assertSame('stopped', app(ArchiveReader::class)->work($id, 30));
        $row = $this->actingAs($ann)->getJson('/posts/archive/uploads')->json('data.0');
        $this->assertStringContainsString('free space', $row['reason']);
        $this->assertSame(2, $row['counts']['new']);
        config(['import_tools.keep_free_min_mb' => 0]);
        $this->actingAs($ann)->postJson("/posts/archive/uploads/$id/again")->assertOk()->assertJson(['state' => 'waiting', 'reason' => null]);
        $this->assertSame('done', app(ArchiveReader::class)->work($id, 30));
        $this->assertSame(2, DB::table('outside_archive_media')->where('state', 'kept')->count());

        // A file nobody went on with is removed after the set days.
        $old = $this->send($ann, $this->export(1, 'old.zip'));
        DB::table('outside_archive_files')->where('id', $old)->update(['state' => 'failed', 'updated_at' => now()->subDays(8)]);
        Artisan::call('archive:read', ['--sweep' => true]);
        $this->assertSame('cancelled', DB::table('outside_archive_files')->where('id', $old)->value('state'));
        $this->assertFileDoesNotExist(ArchiveFiles::folder().'/'.$old.'.zip');
    }

    public function test_only_the_owner_reads_the_archive_until_the_owner_opens_a_post(): void
    {
        $ann = $this->person('ann');
        $bo = $this->person('bo');
        $this->bring($ann, $this->export(2));
        $post = $this->actingAs($ann)->getJson('/posts/archive')->assertOk()->json('data.1');
        $this->assertSame(['Post 1', '2018-10-01T20:19:24+00:00', 'owner', true], [$post['text'], $post['posted_at'], $post['visibility'], $post['can_open']]);
        $url = $post['files'][0]['url'];
        $this->assertSame('1111111111', $this->actingAs($ann)->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->baseResponse->getFile()->getContent());
        foreach ([$url, '/posts/archive/'.$post['id']] as $address) {
            $this->actingAs($bo)->getJson($address)->assertNotFound();
        }
        $this->assertSame([], $this->actingAs($bo)->getJson('/posts/archive')->json('data'));
        $this->actingAs($bo)->putJson('/posts/archive/'.$post['id'], ['visibility' => 'public'])->assertNotFound();
        $this->assertSame([], $this->actingAs($bo)->getJson('/posts/feed')->json('data'));

        // Opened: the post stands in the feed at its original date, with its picture. A second order makes no second post.
        $this->actingAs($ann)->putJson('/posts/archive/'.$post['id'], ['visibility' => 'public'])->assertOk()->assertJson(['visibility' => 'public', 'files_left' => 0]);
        $this->actingAs($ann)->putJson('/posts/archive/'.$post['id'], ['visibility' => 'public'])->assertOk();
        $feed = $this->actingAs($bo)->getJson('/posts/feed')->json('data');
        $this->assertSame([['Post 1', '2018-10-01T20:19:24']], array_map(fn ($p) => [$p['body'], substr($p['at'], 0, 19)], $feed));
        $this->assertSame(1, DB::table('feed_post_files')->whereNull('deleted_at')->count());
        // Closed again: it leaves the feed, and the archive keeps it with its picture.
        $this->actingAs($ann)->putJson('/posts/archive/'.$post['id'], ['visibility' => 'owner'])->assertOk()->assertJson(['feed_post_id' => null]);
        $this->assertSame([], $this->actingAs($bo)->getJson('/posts/feed')->json('data'));
        $this->actingAs($ann)->get($url)->assertOk();

        // A post that is only a file the feed does not take is not opened as an empty post. The answer says why.
        DB::table('outside_archive_posts')->where('id', $post['id'])->update(['body' => '']);
        DB::table('outside_archive_media')->where('post_id', $post['id'])->update(['name' => 'a.heic']);
        $this->assertNotSame('', (string) $this->actingAs($ann)->putJson('/posts/archive/'.$post['id'], ['visibility' => 'public'])->assertStatus(422)->json('message'));
        $this->assertSame([], $this->actingAs($bo)->getJson('/posts/feed')->json('data'));
        $this->assertNull(DB::table('outside_archive_posts')->where('id', $post['id'])->value('feed_post_id'));

        // A private message and a text of another person never open.
        foreach ([['kind' => 'message'], ['kind' => 'post', 'by_other' => true]] as $change) {
            DB::table('outside_archive_posts')->where('id', $post['id'])->update($change);
            $this->actingAs($ann)->putJson('/posts/archive/'.$post['id'], ['visibility' => 'public'])->assertStatus(422);
        }
        $this->assertSame('owner', DB::table('outside_archive_posts')->where('id', $post['id'])->value('visibility'));
    }

    public function test_a_removed_post_stays_away_and_a_removed_platform_can_come_back(): void
    {
        $ann = $this->person('ann');
        $path = $this->export(3);
        $this->bring($ann, $path);
        $post = $this->actingAs($ann)->getJson('/posts/archive')->json('data.0');
        $kept = OutsideArchive::full((string) DB::table('outside_archive_media')->where('post_id', $post['id'])->value('path'));
        $this->assertFileExists($kept);
        $this->actingAs($ann)->deleteJson('/posts/archive/'.$post['id'])->assertOk();
        $this->assertFileDoesNotExist($kept);
        $this->assertSame(0, $this->bring($ann, $path)['counts']['new']);
        $this->assertSame(2, DB::table('outside_archive_posts')->count());

        $this->actingAs($ann)->deleteJson('/posts/archive', ['platform' => 'x'])->assertOk()->assertJson(['removed' => 2, 'more' => false]);
        $this->assertSame([0, 0], [DB::table('outside_archive_posts')->count(), DB::table('outside_archive_media')->count()]);
        $this->assertSame(2, $this->bring($ann, $path)['counts']['new']);
    }

    public function test_an_organization_has_its_own_archive(): void
    {
        [$ann, $bo, $cy] = [$this->person('ann'), $this->person('bo'), $this->person('cy')];
        $org = $this->organization($ann, $ann, $bo);
        $path = $this->export(2);
        // A member who does not publish for the organization, and a stranger, cannot bring posts in.
        foreach ([$bo, $cy] as $who) {
            $this->actingAs($who)->postJson('/posts/archive/uploads', ['owner' => $org, 'name' => 'x.zip', 'bytes' => 100])->assertNotFound();
        }
        $this->assertSame(2, $this->bring($ann, $path, ['owner' => $org])['counts']['new']);
        // The archive of the person is another one: the same file comes in there too.
        $this->assertSame(2, $this->bring($ann, $path)['counts']['new']);
        $list = fn ($who) => $this->actingAs($who)->getJson('/posts/archive?owner='.$org)->assertOk()->json('data');
        $this->assertSame([2, 0, 0], [count($list($ann)), count($list($bo)), count($list($cy))]);
        [$first, $second] = $list($ann);
        $this->actingAs($ann)->putJson('/posts/archive/'.$first['id'], ['visibility' => 'members'])->assertOk();
        $this->actingAs($ann)->putJson('/posts/archive/'.$second['id'], ['visibility' => 'public'])->assertOk();
        $this->assertSame([2, 1], [count($list($bo)), count($list($cy))]);
        $this->actingAs($cy)->get($second['files'][0]['url'])->assertOk();
        $this->actingAs($cy)->get($first['files'][0]['url'])->assertNotFound();
        // A reader does not see what only the owner needs.
        $this->assertArrayNotHasKey('outside_audience', $list($cy)[0]);
        $this->actingAs($bo)->deleteJson('/posts/archive/'.$first['id'])->assertNotFound();
        // The posts of an organization are not put in the feed of the officer.
        $this->assertSame(0, DB::table('feed_posts')->count());
    }

    public function test_the_line_on_the_box_reads_a_zip_or_a_folder_and_never_changes_it(): void
    {
        $ann = $this->person('ann');
        $path = $this->export(3);
        $sum = hash_file('sha256', $path);
        $this->assertSame(0, Artisan::call('import:archive', ['email' => 'ann@example.test', 'source' => $path, '--dry-run' => true]));
        $this->assertStringContainsString('Posts new 3', Artisan::output());
        $this->assertSame([0, 0, 0], [DB::table('outside_archive_posts')->count(), DB::table('outside_archive_files')->count(), DB::table('import_runs')->count()]);
        $this->assertSame(0, Artisan::call('import:archive', ['email' => 'ann@example.test', 'source' => $path]));
        $this->assertSame([3, 3], [DB::table('outside_archive_posts')->count(), DB::table('outside_archive_media')->where('state', 'kept')->count()]);
        $this->assertSame($sum, hash_file('sha256', $path));

        $dir = $this->tmp.'/unpacked';
        $zip = new \ZipArchive;
        $zip->open($path);
        $zip->extractTo($dir);
        $zip->close();
        $this->assertSame(0, Artisan::call('import:archive', ['email' => 'ann@example.test', 'source' => $dir]));
        $this->assertSame(3, DB::table('outside_archive_posts')->count());
        $this->assertSame(1, Artisan::call('import:archive', ['email' => 'ann@example.test', 'source' => 'https://example.org/x.zip']));
        $this->assertSame(1, Artisan::call('import:archive', ['email' => 'ann@example.test', 'source' => $path, '--platform' => 'other']));
        $this->assertContains('import:archive', array_column(ImportTools::COMMANDS, 'command'));
        Http::assertNothingSent();
    }

    public function test_a_zip_that_points_outside_or_lies_about_a_size_is_refused(): void
    {
        foreach (['../out.jpg', '/etc/x', 'a/../../b', 'C:/x', "a\0b", 'a\\b', ''] as $name) {
            $this->assertTrue(ExportSource::unsafe($name), $name);
        }
        $this->assertFalse(ExportSource::unsafe('media/a..b.jpg'));
        $ann = $this->person('ann');
        $bad = $this->bring($ann, $this->zip(['data/tweets.js' => 'window.x = []', '../../evil.jpg' => 'x']));
        $this->assertSame('failed', $bad['state']);
        $this->assertStringContainsString('outside the zip', $bad['reason']);

        config(['outside_archive.max_entries' => 2]);
        $this->assertStringContainsString('more files', $this->bring($ann, $this->export(3))['reason']);
        config(['outside_archive.max_entries' => 1000]);

        // A linked entry is not a file of the export.
        $path = $this->export(1, 'link.zip');
        $zip = new \ZipArchive;
        $zip->open($path);
        $zip->addFromString('data/link.jpg', '/etc/passwd');
        $zip->setExternalAttributesName('data/link.jpg', \ZipArchive::OPSYS_UNIX, 0120777 << 16);
        $zip->close();
        $source = ExportSource::open($path);
        $this->assertNull($source->find('data/link.jpg'));
        $this->assertNull($source->find('../x'));
        $source->close();
    }

    public function test_the_items_of_a_json_and_a_csv_file_come_out_one_by_one(): void
    {
        $stream = function (string $text) {
            $s = fopen('php://memory', 'w+b');
            fwrite($s, $text);
            rewind($s);

            return $s;
        };
        // A text as long as several reads, with brackets, quotation marks and backslashes in it.
        $long = str_repeat('a"}]\\', 120000);
        $doc = json_encode(['skip' => [1, ['x' => '}']], 'a' => ['list' => [['n' => 1, 't' => $long], 'two', 3, null, ['n' => 5]]], 'b' => ['k1' => [1], 'k2' => [2]]]);
        $read = fn (array $paths, int $from = 0, int $max = 1 << 24) => array_map(fn ($i) => [$i[1] === null ? null : json_decode($i[1], true), $i[2]], iterator_to_array(JsonItems::read($stream($doc), $paths, $from, $max)));
        $this->assertSame([[['n' => 1, 't' => $long], null], ['two', null], [3, null], [null, null], [['n' => 5], null]], $read(['a.list']));
        $this->assertSame([3 => [null, null], 4 => [['n' => 5], null]], $read(['a.list'], 3));
        $this->assertSame([[[1], 'k1'], [[2], 'k2']], $read(['b.{}']));
        // An item over the bound comes out as null and the next ones are read.
        $this->assertSame([null, 'two'], array_column(array_slice($read(['a.list'], 0, 1000), 0, 2), 0));
        foreach (['[1, 2', '{"a": ', '[{"a": "x', ''] as $cut) {
            try {
                iterator_to_array(JsonItems::read($stream($cut), [''], 0, 1000));
                $this->fail('A cut file must be refused: '.$cut);
            } catch (ExportRefused $e) {
                $this->assertSame('damaged', $e->getMessage());
            }
        }
        $this->assertSame([1 => ['date' => 'x', 'my text' => "two\nlines"]], iterator_to_array(CsvItems::read($stream("\xEF\xBB\xBFDate,My Text\na,b\nx,\"two\nlines\"\n"), 1, 1000)));
    }

    public function test_the_archive_is_in_the_export_of_the_account_and_goes_with_a_closed_account(): void
    {
        [$ann, $bo] = [$this->person('ann'), $this->person('bo')];
        $this->bring($ann, $this->export(2));
        $this->bring($bo, $this->export(1));
        $unread = $this->send($ann, $this->export(3, 'later.zip'));
        $sections = app(ExportSections::class);
        $this->assertCount(2, json_decode($sections->build('archive', (string) $ann->id)['posts/archive.json'], true)['posts']);
        $this->assertCount(2, array_filter($sections->files((string) $ann->id, false), fn ($f) => str_contains(json_encode($f), 'files\/archive\/x')));

        (require base_path('database/migrations/2027_01_06_130000_create_account_exports_and_closures.php'))->up();
        DB::table('account_closures')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'status' => 'closed', 'closed_at' => now()->subDays(40), 'purge_after' => now()->subDay(),
            'created_at' => now(), 'updated_at' => now()]);
        $file = ArchiveFiles::folder().'/'.$unread.'.zip';
        $this->assertFileExists($file);
        $paths = DB::table('outside_archive_media')->where('owner_id', $ann->id)->pluck('path')->all();
        app(AccountPurge::class)->work(20);
        foreach (['posts', 'media', 'files'] as $t) {
            $this->assertSame(0, DB::table('outside_archive_'.$t)->where('owner_id', $ann->id)->count(), $t);
        }
        $this->assertSame(0, DB::table('import_items')->where('user_id', $ann->id)->count());
        $this->assertFileDoesNotExist($file);
        foreach ($paths as $p) {
            $this->assertFileDoesNotExist(OutsideArchive::full((string) $p));
        }
        $this->assertSame(1, DB::table('outside_archive_posts')->where('owner_id', $bo->id)->count());
        $this->assertSame(1, DB::table('outside_archive_media')->where('owner_id', $bo->id)->where('state', 'kept')->count());
    }
}

/** A feed with no organizations and no communities. */
class OutsideArchiveTestScopes extends LocalScopes
{
    public function organizations(string $userId): array
    {
        return [];
    }

    public function communities(string $userId): array
    {
        return [];
    }
}

class OutsideArchiveTestGate implements CommunityGate
{
    public function file(User $actor, string $communityId, string $body, ?string $threadId): array
    {
        return ['thread_id' => null, 'post_id' => null, 'author_display' => 'Resident-test'];
    }
}
