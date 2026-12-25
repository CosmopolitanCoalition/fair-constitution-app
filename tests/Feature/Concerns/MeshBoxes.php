<?php

namespace Tests\Feature\Concerns;

use App\Services\Federation\InstanceIdentityService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Several boxes inside one test, the way MeshRulingsTwoBoxTest does it.
 *
 * Each box is its own sqlite database in this one process, with its own node identity and its
 * own application key. A message one box sends is the real signed request: the faked HTTP client
 * hands it to the application with the other box's database in place, and the real route,
 * signature check and service answer it. A box that is switched off does not answer.
 *
 * The test class gives: boxTables() (makes the tables of one box) and boxServices() (the
 * services that keep state of one box and are forgotten at a switch).
 */
trait MeshBoxes
{
    /** @var array<string, string> box => the address of the box */
    protected array $boxUrls = [];

    protected string $box = '';

    /** @var array<string, string> */
    protected array $boxKeys = [];

    /** @var array<string, array{server_id: string, public: string, name: string, peer_id: string}> */
    protected array $boxIds = [];

    /** @var array<string, bool> a box that is switched off */
    protected array $boxDown = [];

    /** @var array<string, int> a box that is switched off behind a gateway or a tunnel: the status the gateway answers */
    protected array $boxGateway = [];

    /** @var list<string> a message a box answered with a fault of its own. Every test ends with none. */
    protected array $boxFaults = [];

    /** @var list<array{from: string, to: string, method: string, path: string, status: int}> every message carried */
    protected array $carried = [];

    /**
     * Makes the boxes. $boxes is key => [name, address].
     *
     * @param  array<string, array{0: string, 1: string}>  $boxes
     */
    protected function makeBoxes(array $boxes): void
    {
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed for the node keys.');
        }
        foreach ($boxes as $box => [$name, $url]) {
            $this->boxUrls[$box] = $url;
            $this->boxDown[$box] = false;
            config(["database.connections.box_$box" => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
            DB::purge("box_$box");
            $this->boxKeys[$box] = 'base64:'.base64_encode(random_bytes(32));
            $this->useBox($box);
            $this->boxTables($box);
            DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => $name, 'federation_enabled' => true,
                'created_at' => now(), 'updated_at' => now()]);
            $identity = app(InstanceIdentityService::class);
            $this->boxIds[$box] = ['server_id' => $identity->serverId(), 'public' => $identity->publicKey(), 'name' => $name, 'peer_id' => (string) Str::uuid()];
        }
        Http::fake(fn (OutgoingRequest $r) => $this->carry($r));
        $this->useBox(array_key_first($boxes));
    }

    /** Each of the two boxes holds a row for the other and trusts its key. $reach is box => what its reach document said. */
    protected function boxesKnowEachOther(string $one, string $two, array $reach = []): void
    {
        foreach ([$one => $two, $two => $one] as $box => $other) {
            $this->on($box, fn () => DB::table('federation_peers')->insert(['id' => $this->boxIds[$other]['peer_id'], 'server_id' => $this->boxIds[$other]['server_id'],
                'name' => $this->boxIds[$other]['name'], 'url' => $this->boxUrls[$other], 'public_key' => $this->boxIds[$other]['public'],
                'status' => 'trust_established', 'relation' => 'sovereign',
                'metadata' => isset($reach[$other]) ? json_encode(['reach' => $reach[$other]]) : null,
                'created_at' => now(), 'updated_at' => now()]));
        }
    }

    protected function endBoxes(): void
    {
        $this->assertSame([], $this->boxFaults, 'no box answered a message with a fault');
        config(['database.default' => 'sqlite']);
        DB::setDefaultConnection('sqlite');
    }

    /** Puts one box in place: its database and its application key. */
    protected function useBox(string $box): void
    {
        $this->box = $box;
        config(['database.default' => "box_$box", 'app.key' => $this->boxKeys[$box]]);
        DB::setDefaultConnection("box_$box");
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
        foreach (array_merge([InstanceIdentityService::class], $this->boxServices()) as $service) {
            $this->app->forgetInstance($service);
        }
        app('auth')->forgetGuards();
    }

    /** Runs a step on one box and puts the box before it back in place. */
    protected function on(string $box, callable $step): mixed
    {
        $before = $this->box;
        // The person signed in on the box before stays signed in there. The other box does not see that person.
        $signedIn = $before === '' ? null : app('auth')->guard()->user();
        $this->useBox($box);
        try {
            return $step();
        } finally {
            if ($before !== '') {
                $this->useBox($before);
                if ($signedIn !== null) {
                    $this->actingAs($signedIn);
                }
            }
        }
    }

    /** One signed request from a box reaches the box it names, or nothing answers. */
    protected function carry(OutgoingRequest $r): \GuzzleHttp\Promise\PromiseInterface
    {
        $to = null;
        foreach ($this->boxUrls as $box => $url) {
            if (str_starts_with($r->url(), $url) && ($to === null || strlen($url) > strlen($this->boxUrls[$to]))) {
                $to = $box;
            }
        }
        if ($to === null || $this->boxDown[$to]) {
            throw new ConnectionException('The box is switched off.');
        }
        if (isset($this->boxGateway[$to])) {
            return Http::response('error', $this->boxGateway[$to]);
        }
        $server = ['HTTP_ACCEPT' => 'application/json'];
        foreach ($r->headers() as $name => $values) {
            $key = strtoupper(str_replace('-', '_', $name));
            if (stripos($name, 'X-Federation-') === 0 || in_array($key, ['RANGE', 'IF_NONE_MATCH'], true)) {
                $server['HTTP_'.$key] = (string) ($values[0] ?? '');
            }
            if ($key === 'CONTENT_TYPE') {
                $server['CONTENT_TYPE'] = (string) ($values[0] ?? '');
            }
        }
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        $query = (string) parse_url($r->url(), PHP_URL_QUERY);
        $from = $this->box;
        try {
            $answer = $this->on($to, fn () => $this->call($r->method(), $path.($query !== '' ? '?'.$query : ''), server: $server, content: $r->method() === 'GET' ? null : $r->body()));
        } catch (\Throwable $e) {
            $this->boxFaults[] = $path.' on box '.$to.' threw: '.$e->getMessage().' at '.$e->getFile().':'.$e->getLine();
            throw $e;
        }
        $status = $answer->getStatusCode();
        $this->carried[] = ['from' => $from, 'to' => $to, 'method' => $r->method(), 'path' => $path, 'status' => $status];
        if ($status >= 500 && $status !== 503) {
            $this->boxFaults[] = $path.' on box '.$to.': '.($answer->exception?->getMessage() ?? $status).' at '.($answer->exception?->getFile() ?? '').':'.($answer->exception?->getLine() ?? '');
        }
        $body = $answer->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse || $answer->baseResponse instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse
            ? $answer->streamedContent() : (string) $answer->getContent();
        $headers = [];
        foreach ($answer->headers->all() as $name => $values) {
            $headers[$name] = (string) ($values[0] ?? '');
        }

        return Http::response($body, $status, $headers);
    }
}
