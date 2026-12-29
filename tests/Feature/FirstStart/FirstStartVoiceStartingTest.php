<?php

namespace Tests\Feature\FirstStart;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Services\Assistant\Voice\SpeechNotListening;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\FirstStart\Concerns\OnTheFlowEngine;
use Tests\TestCase;

/**
 * A new box shows its first screens before its speech service has started. No connection to the service:
 * for a time after the first failure the speak address says that the voice is still starting and when to
 * ask again; after that time it gives the plain fault. The real client (WyomingSpeech) runs here, against
 * a closed port and against a small speech service in a second process.
 */
class FirstStartVoiceStartingTest extends TestCase
{
    use OnTheFlowEngine;

    private const STARTING = ['state' => 'starting', 'retry_seconds' => 5,
        'message' => 'The voice of this box is still starting. The words stay on the screen until then.'];

    private const DOWN = ['message' => 'The speech service of this box did not answer.'];

    private int $port;

    /** @var resource|null */
    private $service = null;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('node_choices');
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->string('locale')->default('en');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->default('Unnamed Instance');
            $t->integer('setup_step_completed')->default(0);
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        (require base_path('database/migrations/2026_12_17_100000_instance_settings_first_run.php'))->up();
        (require base_path('database/migrations/2026_11_04_200000_create_node_choices_table.php'))->up();
        $this->fsTables();
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class,
            \Illuminate\Routing\Middleware\ThrottleRequests::class]);

        // A port that nothing listens on.
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int) substr(strrchr(stream_socket_get_name($s, false), ':'), 1);
        fclose($s);
        config(['assistant.voice.piper_host' => '127.0.0.1', 'assistant.voice.piper_port' => $this->port, 'assistant.voice.starting_minutes' => 10]);
        Cache::flush();
        $this->freezeTime();
        Exceptions::fake();
    }

    protected function tearDown(): void
    {
        if ($this->service !== null) {
            proc_terminate($this->service);
            proc_close($this->service);
        }
        $this->fsDropTables();
        parent::tearDown();
    }

    private function speak()
    {
        return $this->postJson(self::FS.'/speak', ['text' => 'Hello.', 'lang' => 'en']);
    }

    private function key(): string
    {
        return 'speech-not-listening:127.0.0.1:'.$this->port;
    }

    /** Starts a speech service on the port. It takes connections and closes each one after $reply. */
    private function startService(string $reply): void
    {
        $code = '$s = stream_socket_server("tcp://127.0.0.1:'.$this->port.'"); echo "up\n";'
            .'while ($c = stream_socket_accept($s, 60)) { fgets($c); fwrite($c, base64_decode("'.base64_encode($reply).'")); fclose($c); }';
        $this->service = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w']], $pipes);
        $this->assertSame("up\n", fgets($pipes[1]));
    }

    public function test_the_first_failures_say_the_voice_is_starting_and_a_later_one_gives_the_plain_fault(): void
    {
        $this->speak()->assertStatus(503)->assertExactJson(self::STARTING);
        $this->travel(9)->minutes();
        $this->speak()->assertStatus(503)->assertExactJson(self::STARTING);
        $this->postJson(self::FS.'/speak', ['sample' => true])->assertStatus(503)->assertExactJson(self::STARTING);
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(SpeechNotListening::class);

        $this->travel(1)->minutes();
        $this->speak()->assertStatus(503)->assertExactJson(self::DOWN);
        Exceptions::assertReportedCount(2);
    }

    public function test_the_time_is_a_setting(): void
    {
        config(['assistant.voice.starting_minutes' => 0]);
        $this->speak()->assertStatus(503)->assertExactJson(self::DOWN);
    }

    public function test_an_answer_of_the_service_clears_the_kept_time(): void
    {
        $this->speak()->assertExactJson(self::STARTING);
        $this->assertNotNull(Cache::get($this->key()));
        $this->startService('{"type":"audio-start","data":{"rate":22050,"width":2,"channels":1}}'."\n"
            .'{"type":"audio-chunk","data":{},"payload_length":4}'."\n".'abcd{"type":"audio-stop","data":{}}'."\n");
        $this->travel(20)->minutes();
        $r = $this->speak()->assertOk();
        $this->assertSame('audio/wav', $r->headers->get('Content-Type'));
        $this->assertNull(Cache::get($this->key()));

        proc_terminate($this->service);
        proc_close($this->service);
        $this->service = null;
        $this->speak()->assertStatus(503)->assertExactJson(self::STARTING);
    }

    public function test_an_error_after_a_connection_is_not_a_start(): void
    {
        $this->startService('');
        $this->speak()->assertStatus(503)->assertExactJson(self::DOWN);
        $this->assertNull(Cache::get($this->key()));
    }
}
