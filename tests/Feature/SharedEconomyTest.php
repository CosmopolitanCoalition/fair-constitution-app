<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Consent\ConsentLedger;
use App\Services\Economy\AccountService;
use App\Services\Economy\LedgerService;
use App\Services\Economy\Mesh\SharedAccounts;
use App\Services\Economy\Mesh\SharedLedger;
use App\Services\Economy\Mesh\SharedLedgerReconcile;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Federation\PeerSignatureV2;
use App\Services\Notifications\AppNotificationService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Lane shared-economy (W-0704) - the economy shared between two linked nodes, with the owner of an
 * account kept private.
 *
 * Two nodes run in one test, each on its own sqlite database: node A on the default connection,
 * node B on a second in-memory connection. Each node has its own key pair, minted by the real
 * identity service. A message from one node to the other is signed by the real FederationClient;
 * the HTTP layer is faked so that the signed request is handed to the other node's own routes,
 * middleware and services on its own database. Nothing leaves the machine.
 *
 * The ledger writer is a recorder: the real one takes a Postgres advisory lock. It writes the
 * same balanced legs and keeps treasury balances. The audit writer and the notice outbox are
 * stand-ins that keep what each node gave them.
 */
class SharedEconomyTest extends TestCase
{
    private const B = 'sec_node_b';

    private const WIRE = '/api/federation/shared-ledger';

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    private string $a = '';

    /** The identity of each node: server id and public key. */
    private array $ids = [];

    /** The people and the link of each node. */
    private array $nodes = [];

    private string $currency = '';

    private string $root = '';

    private string $place = '';

    /** Audit payloads and notices, per database connection. */
    private array $audits = [];

    private array $notices = [];

    /** Every signed request one node sent to the other: node, method, target, headers, body. */
    private array $wire = [];

    /** A node set here answers nothing, as if it were switched off. */
    private array $offline = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed for the node keys.');
        }
        $this->a = DB::getDefaultConnection();
        config(['database.connections.'.self::B => array_merge((array) config('database.connections.'.$this->a), ['database' => ':memory:'])]);

        $this->mock(AuditService::class, function ($m) {
            $m->shouldReceive('append')->andReturnUsing(function (...$args) {
                $this->audits[DB::getDefaultConnection()][] = $args;

                return new AuditEntry;
            });
        });
        $this->mock(AppNotificationService::class, function ($m) {
            $m->shouldReceive('toPerson')->andReturnUsing(function (...$args) {
                $this->notices[DB::getDefaultConnection()][] = $args;

                return 1;
            });
        });
        $this->app->instance(LedgerService::class, new SecLedgerRecorder);
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        $this->currency = (string) Str::uuid();
        $this->root = (string) Str::uuid();
        $this->place = (string) Str::uuid();
        $this->build('Node A');
        $this->onNode('b', fn () => $this->build('Node B'));
        $this->ids['a'] = $this->identity('a');
        $this->ids['b'] = $this->identity('b');

        // Each node trusts the other with its real public key.
        $this->onNode('a', fn () => $this->trust('b', 'Node B'));
        $this->onNode('b', fn () => $this->trust('a', 'Node A'));
        // The place is held by node B. Node A knows it as held elsewhere.
        $this->onNode('a', fn () => DB::table('jurisdictions')->where('id', $this->place)->update(['authoritative_server_id' => $this->ids['b']['server_id']]));

        // The people. The payer on node A has a name, an e-mail and a wallet of 100.
        $this->nodes['a'] = $this->onNode('a', function () {
            $op = $this->person('olive.operator@node-a.example.test', 'Olive Operator', true);
            $payer = $this->person('quillon.marrowfield@private.example.test', 'Quillon Marrowfield');
            $wallet = app(AccountService::class)->open('users', (string) $payer->id, $this->currency);
            DB::table('economic_accounts')->where('id', $wallet->id)->update(['balance' => 100]);

            return ['op' => $op, 'payer' => $payer, 'wallet' => (string) $wallet->id];
        });
        $this->nodes['b'] = $this->onNode('b', function () {
            $op = $this->person('bea.operator@node-b.example.test', 'Bea Operator', true);
            $bo = $this->person('bo@node-b.example.test', 'Bo Recipient');
            $wallet = app(AccountService::class)->open('users', (string) $bo->id, $this->currency);
            $treasury = (string) Str::uuid();
            DB::table('treasury_accounts')->insert(['id' => $treasury, 'owner_type' => 'jurisdictions', 'owner_id' => $this->place,
                'currency_id' => $this->currency, 'balance' => 0, 'public' => true, 'created_at' => now(), 'updated_at' => now()]);

            return ['op' => $op, 'payer' => $bo, 'wallet' => (string) $wallet->id, 'treasury' => $treasury];
        });

        // One community link with the economy scope, held by both nodes with the same wire id.
        $wire = (string) Str::uuid();
        $this->nodes['a']['link'] = $this->onNode('a', fn () => $this->link($wire, 'outgoing', 'b', $this->nodes['a']['op']));
        $this->nodes['b']['link'] = $this->onNode('b', fn () => $this->link($wire, 'incoming', 'a', null));

        Http::fake(function (OutgoingRequest $r) {
            $host = (string) parse_url($r->url(), PHP_URL_HOST);
            $node = match ($host) {
                'node-a.example.test' => 'a',
                'node-b.example.test' => 'b',
                default => null,
            };
            if ($node === null || ($this->offline[$node] ?? false)) {
                return Http::response(['state' => 'down'], 503);
            }
            $query = (string) parse_url($r->url(), PHP_URL_QUERY);
            $sent = [
                'node' => $node, 'method' => strtoupper($r->method()),
                'target' => (string) parse_url($r->url(), PHP_URL_PATH).($query !== '' ? '?'.$query : ''),
                'headers' => array_map(fn ($v) => is_array($v) ? (string) ($v[0] ?? '') : (string) $v, $r->headers()),
                'body' => $r->body(),
            ];
            $this->wire[] = $sent;
            $response = $this->forward($sent);

            return Http::response((string) $response->getContent(), $response->getStatusCode(), ['Content-Type' => 'application/json']);
        });

        // Both owners switch the economy on with the other node.
        $this->assertNull($this->onNode('a', fn () => app(ConsentLedger::class)->grant($this->nodes['a']['op'], $this->nodes['a']['link'], 'kind', 'economy', ['sync'], null)));
        $this->assertNull($this->onNode('b', fn () => app(ConsentLedger::class)->grant($this->nodes['b']['op'], $this->nodes['b']['link'], 'kind', 'economy', ['sync'], null)));
    }

    // ── The two nodes ────────────────────────────────────────────────────────────────────────

    /** Runs $fn with the database of one node as the default connection. */
    private function onNode(string $node, \Closure $fn): mixed
    {
        $before = DB::getDefaultConnection();
        DB::setDefaultConnection($node === 'b' ? self::B : $this->a);
        $this->forgetNodeState();
        try {
            return $fn();
        } finally {
            DB::setDefaultConnection($before);
            $this->forgetNodeState();
        }
    }

    /**
     * Both nodes run in one process here. A route keeps its controller, and the controller keeps services
     * that remember which node they serve (the consent ledger remembers its own node id). A real box holds
     * one node, so this is forgotten at every switch.
     */
    private function forgetNodeState(): void
    {
        foreach (app('router')->getRoutes() as $route) {
            $route->controller = null;
        }
        foreach ([ConsentLedger::class, SharedLedger::class] as $class) {
            app()->forgetInstance($class);
        }
    }

    /** The tables of one node, on the current default connection. */
    private function build(string $name): void
    {
        $make = function (string $table, \Closure $columns): void {
            Schema::dropIfExists($table);
            Schema::create($table, $columns);
        };
        $make('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->uuid('home_server_id')->nullable();
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $make('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('agent_user_id')->nullable();
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $make('org_staff_grants', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('grantee_user_id');
            $t->string('task');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $make('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->string('map_mode')->nullable();
            $t->string('time_mode')->nullable();
            $t->integer('setup_step_completed')->default(0);
            $t->uuid('server_id')->nullable();
            $t->text('public_key')->nullable();
            $t->text('private_key_encrypted')->nullable();
            $t->timestampTz('signing_key_generated_at')->nullable();
            $t->boolean('federation_enabled')->default(false);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $make('federation_peers', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('server_id');
            $t->string('name')->nullable();
            $t->string('url')->nullable();
            $t->text('public_key')->nullable();
            $t->string('status')->default('discovered');
            $t->string('relation')->nullable();
            $t->text('metadata')->nullable();
            $t->timestampTz('last_heartbeat_at')->nullable();
            $t->timestampTz('trust_established_at')->nullable();
            $t->bigInteger('last_synced_seq')->nullable();
            $t->bigInteger('peer_head_seq')->nullable();
            $t->string('constitutional_version')->nullable();
            $t->string('app_release')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        // The economy tables, in the shape of the real ones.
        $make('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('parent_id')->nullable();
            $t->string('name');
            $t->string('slug')->nullable()->unique();
            $t->uuid('authoritative_server_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $make('currencies', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('name', 64);
            $t->string('code', 8);
            $t->string('symbol', 8);
            $t->smallInteger('precision')->default(2);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $make('treasury_accounts', function ($t) {
            $t->uuid('id')->primary();
            $t->string('owner_type', 24);
            $t->uuid('owner_id');
            $t->uuid('currency_id');
            $t->decimal('balance', 24, 6)->default(0);
            $t->boolean('public')->default(true);
            $t->string('label', 128)->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
            $t->unique(['owner_type', 'owner_id', 'currency_id']);
        });
        $make('economic_accounts', function ($t) {
            $t->uuid('id')->primary();
            $t->string('kind', 16);
            $t->uuid('currency_id');
            $t->decimal('balance', 24, 6)->default(0);
            $t->string('status', 16)->default('open');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $make('economic_account_bindings', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('account_id')->unique();
            $t->string('owner_type', 16);
            $t->uuid('owner_id');
            $t->timestampsTz();
        });
        $make('market_transactions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('from_account_id')->nullable();
            $t->uuid('to_account_id')->nullable();
            $t->uuid('currency_id');
            $t->decimal('amount', 24, 6);
            $t->string('kind', 24);
            $t->string('memo', 240)->nullable();
            $t->uuid('entry_group')->nullable();
            $t->timestampTz('created_at');
        });
        $make('ledger_entries', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('entry_group');
            $t->string('account_type', 24);
            $t->uuid('account_id');
            $t->uuid('currency_id');
            $t->string('direction', 6);
            $t->decimal('amount', 24, 6);
            $t->string('kind', 32);
            $t->string('ref_type', 48)->nullable();
            $t->uuid('ref_id')->nullable();
            $t->timestampTz('created_at');
        });
        foreach (['peer_refusals', 'replication_holdings', 'replication_parts', 'replication_copies', 'join_approval_settings', 'consent_grants', 'consent_entries',
            'join_link_events', 'peer_links', 'join_requests', 'node_connections', 'economy_account_addresses', 'shared_ledger_transfers', 'shared_ledger_reconciliations'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach ([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_12_140000_owned_credentials',
            '2026_12_12_200000_create_user_sessions_table', '2026_12_13_120000_create_households', '2026_12_14_100000_household_decision_rule_and_successor',
            '2026_12_15_110000_household_relationship_roles_and_link_invites', '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_110000_create_consent_ledger',
            '2026_12_18_130000_create_replication_tables', '2026_12_25_150000_create_node_connections', '2026_12_25_160000_join_approval',
            '2026_12_26_120000_peer_contact_times', '2027_01_05_130000_create_peer_refusals', '2027_01_07_140000_create_shared_economy_tables',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => $name, 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'federation_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        // The same world on both nodes: the same root, the same currency, the same place.
        DB::table('jurisdictions')->insert([
            ['id' => $this->root, 'parent_id' => null, 'name' => 'Earth', 'slug' => 'earth', 'authoritative_server_id' => null, 'created_at' => now(), 'updated_at' => now()],
            ['id' => $this->place, 'parent_id' => $this->root, 'name' => 'Riverton', 'slug' => 'riverton', 'authoritative_server_id' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('currencies')->insert(['id' => $this->currency, 'jurisdiction_id' => $this->root, 'name' => 'Credit', 'code' => 'CR', 'symbol' => 'C',
            'precision' => 2, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** The server id and public key of one node, minted by the real identity service. */
    private function identity(string $node): array
    {
        return $this->onNode($node, function () {
            $settings = app(InstanceIdentityService::class)->ensureIdentity();

            return ['server_id' => strtolower((string) $settings->server_id), 'public_key' => (string) $settings->public_key];
        });
    }

    /** The other node, trusted on the current node with its real key. */
    private function trust(string $other, string $name): void
    {
        DB::table('federation_peers')->insert([
            'id' => (string) Str::uuid(), 'server_id' => $this->ids[$other]['server_id'], 'name' => $name, 'url' => 'https://node-'.$other.'.example.test',
            'public_key' => $this->ids[$other]['public_key'], 'status' => 'trust_established', 'relation' => 'sovereign', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function person(string $email, string $name, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator,
            'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** One end of the community link between the nodes. Returns the link id on this node. */
    private function link(string $wire, string $direction, string $other, ?User $requester): string
    {
        $id = (string) Str::uuid();
        DB::table('peer_links')->insert([
            'id' => $id, 'wire_id' => $wire, 'join_request_id' => (string) Str::uuid(), 'direction' => $direction, 'kind' => 'community',
            'target_label' => 'Node B community', 'requester_user_id' => $requester?->id,
            'requester_name' => $requester !== null ? $requester->name : 'Operator of node A',
            'peer_server_id' => $this->ids[$other]['server_id'], 'peer_name' => $other === 'a' ? 'Node A' : 'Node B',
            'scopes' => json_encode(['members', 'economy']), 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** Hands one signed request to the routes of a node, on that node's database. */
    private function forward(array $sent): TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($sent['headers'] as $name => $value) {
            if (str_starts_with(strtolower($name), 'x-federation-')) {
                $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
            }
        }

        return $this->onNode($sent['node'], fn () => $this->call($sent['method'], $sent['target'], [], [], [], $server, $sent['method'] === 'GET' ? null : $sent['body']));
    }

    /** Node A signs a message to node B with its own key (or another key) and node B takes it. */
    private function fromA(array $body, ?string $secret = null): TestResponse
    {
        $raw = (string) json_encode($body, self::JSON);
        $at = now()->timestamp;
        $message = FederationClient::signingString('POST', self::WIRE, $at, $raw);
        $signature = $secret !== null
            ? sodium_bin2base64(sodium_crypto_sign_detached($message, $secret), SODIUM_BASE64_VARIANT_ORIGINAL)
            : $this->onNode('a', fn () => app(InstanceIdentityService::class)->sign($message));

        return $this->onNode('b', fn () => $this->call('POST', self::WIRE, [], [], [], [
            'HTTP_X_FEDERATION_SERVER_ID' => $this->ids['a']['server_id'], 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at,
            'HTTP_X_FEDERATION_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], $raw));
    }

    /** A transfer message as node A would send it, to an address on node B. */
    private function message(string $to, string $amount = '5'): array
    {
        return [
            'type' => 'transfer', 'entry' => (string) Str::uuid(),
            'link' => (string) $this->onNode('a', fn () => DB::table('peer_links')->where('id', $this->nodes['a']['link'])->value('wire_id')),
            'from' => 'aaaaaaaaaaaaaaaa', 'to' => $to, 'currency' => $this->currency, 'amount' => $amount, 'sent_at' => SharedLedger::now(),
        ];
    }

    /** The open address of Bo's wallet on node B. */
    private function boAddress(): array
    {
        return $this->onNode('b', function () {
            [$problem, $address] = app(SharedAccounts::class)->openForPerson($this->nodes['b']['payer']);
            $this->assertNull($problem);

            return $address;
        });
    }

    private function pay(string $to, string $amount): array
    {
        return $this->onNode('a', fn () => app(SharedLedger::class)->pay($this->nodes['a']['payer'], $this->nodes['a']['link'], $to, $amount));
    }

    private function balance(string $node, string $table, string $id): string
    {
        return $this->onNode($node, fn () => SharedLedger::trim(SharedLedger::dec(DB::table($table)->where('id', $id)->value('balance'))));
    }

    private function transfer(string $node, string $id): ?object
    {
        return $this->onNode($node, fn () => DB::table('shared_ledger_transfers')->where('id', $id)->first());
    }

    private function settlement(string $node, string $kind): string
    {
        $peer = $node === 'a' ? $this->ids['b']['server_id'] : $this->ids['a']['server_id'];

        return $this->onNode($node, function () use ($kind, $peer) {
            $id = DB::table('treasury_accounts')->where('owner_type', $kind)->where('owner_id', $peer)->value('id');

            return $id === null ? '0' : SharedLedger::trim(SharedLedger::dec(DB::table('treasury_accounts')->where('id', $id)->value('balance')));
        });
    }

    /** The ledger legs one node wrote for one entry, as kind => count. */
    private function legs(string $node, string $entry): array
    {
        $legs = $this->onNode($node, fn () => DB::table('ledger_entries')->where('ref_type', SharedLedger::REF_TYPE)->where('ref_id', $entry)
            ->get()->groupBy('kind')->map->count()->all());
        ksort($legs);

        return $legs;
    }

    // ── 1. One entry on both nodes, equal balances ───────────────────────────────────────────

    public function test_a_payment_is_one_entry_on_both_nodes_with_equal_balances(): void
    {
        $to = $this->boAddress();
        [$problem, $entry] = $this->pay($to['address'], '30');
        $this->assertNull($problem);

        // Node A posted its side and settled it after node B confirmed.
        $here = $this->transfer('a', $entry);
        $there = $this->transfer('b', $entry);
        $this->assertSame(['out', 'settled'], [$here->direction, $here->status]);
        $this->assertSame(['in', 'settled'], [$there->direction, $there->status]);
        // The same entry on both: id, amount, time, currency and both addresses.
        $this->assertSame(SharedLedger::wireRow($here), SharedLedger::wireRow($there));
        $this->assertSame($to['address'], SharedLedger::wireRow($here)['to']);

        // The money: 70 left on A, 30 arrived on B. Nothing is held. The settlement accounts mirror each other.
        $this->assertSame('70', $this->balance('a', 'economic_accounts', $this->nodes['a']['wallet']));
        $this->assertSame('30', $this->balance('b', 'economic_accounts', $this->nodes['b']['wallet']));
        $this->assertSame('0', $this->settlement('a', 'mesh_holds'));
        $this->assertSame('30', $this->settlement('a', 'mesh_peers'));
        $this->assertSame('-30', $this->settlement('b', 'mesh_peers'));
        // Every posting is linked to the entry id, on both nodes.
        $this->assertSame(['mesh_hold' => 2, 'mesh_settle' => 2], $this->legs('a', $entry));
        $this->assertSame(['mesh_credit' => 2], $this->legs('b', $entry));

        // Both nodes show the same balances for the two accounts.
        [$p1, $fromA] = $this->onNode('a', fn () => app(SharedLedger::class)->bothSides($this->nodes['a']['payer'], $entry));
        [$p2, $fromB] = $this->onNode('b', fn () => app(SharedLedger::class)->bothSides($this->nodes['b']['payer'], $entry));
        $this->assertNull($p1);
        $this->assertNull($p2);
        $this->assertSame(['70', '30'], [$fromA['here']['balance'], $fromA['there']['balance']]);
        $this->assertSame(['30', '70'], [$fromB['here']['balance'], $fromB['there']['balance']]);
        $this->assertSame($fromA['here']['address'], $fromB['there']['address']);
        $this->assertSame($fromB['here']['address'], $fromA['there']['address']);

        // The owner on node A sees the entry, with the other side as its address only.
        $view = $this->onNode('a', fn () => app(SharedLedger::class)->view($this->nodes['a']['payer']));
        $this->assertSame([$entry, 'out', $to['address'], '30', 'settled'],
            [$view['entries'][0]['entry'], $view['entries'][0]['direction'], $view['entries'][0]['other'], $view['entries'][0]['amount'], $view['entries'][0]['status']]);
        $this->assertStringNotContainsString('Bo Recipient', (string) json_encode($view));
    }

    public function test_two_nodes_with_their_own_currency_ids_pay_each_other_in_the_same_money(): void
    {
        // Each node made its own id for the money of the root place. Node B's id differs from node A's.
        $otherId = (string) Str::uuid();
        $this->onNode('b', function () use ($otherId) {
            DB::table('currencies')->where('id', $this->currency)->update(['id' => $otherId]);
            DB::table('economic_accounts')->where('currency_id', $this->currency)->update(['currency_id' => $otherId]);
            DB::table('treasury_accounts')->where('currency_id', $this->currency)->update(['currency_id' => $otherId]);
        });
        $to = $this->boAddress();
        [$problem, $entry] = $this->pay($to['address'], '12');
        $this->assertNull($problem);

        // The message names the issuer and the code. Node B takes it in its own currency.
        $sent = collect($this->wire)->first(fn ($w) => $w['target'] === self::WIRE && $w['method'] === 'POST');
        $body = json_decode((string) $sent['body'], true);
        $this->assertSame([$this->currency, strtolower($this->root), 'CR'], [$body['currency'], $body['issuer'], $body['code']]);
        $here = $this->transfer('a', $entry);
        $there = $this->transfer('b', $entry);
        $this->assertSame(['settled', 'settled'], [$here->status, $there->status]);
        $this->assertSame($otherId, strtolower((string) $there->currency_id));
        // Both nodes describe the same entry the same way, and the balances match.
        // Each node reads its own row with its own currency table.
        $rowA = $this->onNode('a', fn () => SharedLedger::wireRow($here));
        $rowB = $this->onNode('b', fn () => SharedLedger::wireRow($there));
        $this->assertSame($rowA, $rowB);
        $this->assertSame('CR@'.strtolower($this->root), $rowB['currency']);
        $this->assertSame('88', $this->balance('a', 'economic_accounts', $this->nodes['a']['wallet']));
        $this->assertSame('12', $this->balance('b', 'economic_accounts', $this->nodes['b']['wallet']));
        // The same message again gets the same answer and posts nothing again.
        $this->forward($sent)->assertOk()->assertJsonPath('state', 'settled');
        $this->assertSame(['mesh_credit' => 2], $this->legs('b', $entry));

        // Money of another issuer or code is not this node's money: refused, and nothing is posted.
        $message = $this->message($to['handle'], '3');
        $this->fromA($message + ['issuer' => (string) Str::uuid(), 'code' => 'CR'])->assertStatus(409)->assertJsonPath('reason', 'unknown_currency');
        $message = $this->message($to['handle'], '3');
        $this->fromA($message + ['issuer' => strtolower($this->root), 'code' => 'XX'])->assertStatus(409)->assertJsonPath('reason', 'unknown_currency');
        $this->fromA($this->message($to['handle'], '3') + ['issuer' => strtolower($this->root), 'code' => ['CR']])->assertStatus(422);
        $this->assertSame('12', $this->balance('b', 'economic_accounts', $this->nodes['b']['wallet']));
    }

    // ── 2. A repeated delivery posts once ────────────────────────────────────────────────────

    public function test_a_repeated_delivery_posts_once(): void
    {
        $to = $this->boAddress();
        [, $entry] = $this->pay($to['address'], '25');
        $sent = collect($this->wire)->first(fn ($w) => $w['target'] === self::WIRE && $w['method'] === 'POST');
        $this->assertNotNull($sent);

        // The same signed message again: the same answer, nothing posted again.
        $this->forward($sent)->assertOk()->assertJsonPath('state', 'settled')->assertJsonPath('entry', $entry);
        $this->forward($sent)->assertOk()->assertJsonPath('state', 'settled');
        $this->assertSame(1, $this->onNode('b', fn () => DB::table('shared_ledger_transfers')->where('id', $entry)->count()));
        $this->assertSame(['mesh_credit' => 2], $this->legs('b', $entry));
        $this->assertSame('25', $this->balance('b', 'economic_accounts', $this->nodes['b']['wallet']));

        // A message with the same id and another amount is refused as a conflict and changes nothing.
        $changed = json_decode($sent['body'], true);
        $changed['amount'] = '99';
        $this->fromA($changed)->assertStatus(409)->assertJsonPath('state', 'conflict');
        $this->assertSame('25', $this->balance('b', 'economic_accounts', $this->nodes['b']['wallet']));

        // Node A has nothing left to send.
        $this->assertSame(0, $this->onNode('a', fn () => app(SharedLedger::class)->resend()));
        $this->assertSame(['mesh_hold' => 2, 'mesh_settle' => 2], $this->legs('a', $entry));
    }

    // ── 3. A refusal reverses and tells the payer ────────────────────────────────────────────

    public function test_a_refusal_reverses_the_payment_and_tells_the_payer(): void
    {
        // An address node B does not know.
        [$problem, $entry] = $this->pay('abcdef0123456789@'.$this->ids['b']['server_id'], '40');
        $this->assertNull($problem);
        $row = $this->transfer('a', $entry);
        $this->assertSame(['reversed', 'unknown_account'], [$row->status, $row->reason]);
        $this->assertNotNull($row->reverse_group);
        $this->assertSame('100', $this->balance('a', 'economic_accounts', $this->nodes['a']['wallet']));
        $this->assertSame('0', $this->settlement('a', 'mesh_holds'));
        $this->assertSame(['mesh_hold' => 2, 'mesh_reverse' => 2], $this->legs('a', $entry));
        // Node B keeps the refusal and posts nothing.
        $this->assertSame(['refused', 'unknown_account'], [$this->transfer('b', $entry)->status, $this->transfer('b', $entry)->reason]);
        $this->assertSame([], $this->legs('b', $entry));
        // The payer is told, on node A only.
        $this->assertCount(1, $this->notices[$this->a] ?? []);
        $this->assertSame((string) $this->nodes['a']['payer']->id, $this->notices[$this->a][0][0]);
        $this->assertSame([], $this->notices[self::B] ?? []);
        $this->assertNotNull($row->notified_at);

        // A closed address is refused.
        $to = $this->boAddress();
        $this->assertNull($this->onNode('b', fn () => app(SharedAccounts::class)->close($this->nodes['b']['payer'], $to['handle'])));
        [, $closed] = $this->pay($to['address'], '10');
        $this->assertSame(['reversed', 'closed_account'], [$this->transfer('a', $closed)->status, $this->transfer('a', $closed)->reason]);

        // A rule of node B: a limit for one payment from another node.
        $open = $this->boAddress();
        config(['cga.shared_economy_max_amount' => '5']);
        [, $over] = $this->pay($open['address'], '10');
        $this->assertSame(['reversed', 'over_limit'], [$this->transfer('a', $over)->status, $this->transfer('a', $over)->reason]);
        config(['cga.shared_economy_max_amount' => null]);
        $this->assertSame('100', $this->balance('a', 'economic_accounts', $this->nodes['a']['wallet']));
        $this->assertSame('0', $this->balance('b', 'economic_accounts', $this->nodes['b']['wallet']));
        $this->assertCount(3, $this->notices[$this->a]);
    }

    // ── 4. A held amount cannot be spent twice ───────────────────────────────────────────────

    public function test_a_held_amount_cannot_be_spent_twice(): void
    {
        $to = $this->boAddress();
        $this->offline['b'] = true;
        [$problem, $entry] = $this->pay($to['address'], '80');
        $this->assertNull($problem);
        $this->assertSame(['held', 'send'], [$this->transfer('a', $entry)->status, $this->transfer('a', $entry)->owed]);
        $this->assertSame('20', $this->balance('a', 'economic_accounts', $this->nodes['a']['wallet']));
        $this->assertSame('80', $this->settlement('a', 'mesh_holds'));

        // The held amount is not in the wallet any more: a second payment and a local transfer are refused.
        [$again, $none] = $this->pay($to['address'], '30');
        $this->assertNotNull($again);
        $this->assertNull($none);
        $this->onNode('a', function () {
            $other = app(AccountService::class)->open('users', (string) $this->nodes['a']['op']->id, $this->currency);
            try {
                app(AccountService::class)->transfer($this->nodes['a']['wallet'], (string) $other->id, $this->currency, '50');
                $this->fail('A held amount must not be spendable.');
            } catch (\InvalidArgumentException) {
                // Refused: the wallet holds 20.
            }
        });
        $this->assertSame(1, $this->onNode('a', fn () => DB::table('shared_ledger_transfers')->count()));
        $this->assertSame(0, $this->onNode('b', fn () => DB::table('shared_ledger_transfers')->count()));

        // Node B is back. The resend settles the held payment.
        $this->offline['b'] = false;
        $this->assertSame(1, $this->onNode('a', fn () => app(SharedLedger::class)->resend()));
        $this->assertSame('settled', $this->transfer('a', $entry)->status);
        $this->assertSame('20', $this->balance('a', 'economic_accounts', $this->nodes['a']['wallet']));
        $this->assertSame('80', $this->balance('b', 'economic_accounts', $this->nodes['b']['wallet']));
        $this->assertSame('0', $this->settlement('a', 'mesh_holds'));
    }

    // ── 5. Privacy: node B holds nothing of the owner on node A ──────────────────────────────

    public function test_node_b_holds_nothing_of_the_owner_of_the_node_a_account(): void
    {
        $to = $this->boAddress();
        [, $settled] = $this->pay($to['address'], '12.5');
        [, $refused] = $this->pay('abcdef0123456789', '3');
        $this->assertSame('settled', $this->transfer('b', $settled)->status);
        $this->assertSame('refused', $this->transfer('b', $refused)->status);
        $this->onNode('b', fn () => app(SharedLedger::class)->bothSides($this->nodes['b']['payer'], $settled));

        $payer = $this->nodes['a']['payer'];
        $secrets = [
            (string) $payer->id, 'Quillon', 'Marrowfield', 'quillon.marrowfield', 'private.example.test', $this->nodes['a']['wallet'],
            (string) $this->onNode('a', fn () => DB::table('economic_account_bindings')->where('account_id', $this->nodes['a']['wallet'])->value('id')),
        ];

        // Every row of every table on node B.
        $tables = $this->onNode('b', fn () => collect(DB::select("SELECT name FROM sqlite_master WHERE type = 'table'"))->pluck('name')->all());
        $this->assertContains('shared_ledger_transfers', $tables);
        $scanned = 0;
        foreach ($tables as $table) {
            $rows = $this->onNode('b', fn () => DB::table($table)->get()->all());
            $text = (string) json_encode($rows, self::JSON);
            $scanned += count($rows);
            foreach ($secrets as $secret) {
                $this->assertStringNotContainsStringIgnoringCase($secret, $text, "Node B table $table holds a detail of the payer.");
            }
        }
        $this->assertGreaterThan(10, $scanned);
        // Every audit payload and every notice node B made, and every message node A sent.
        $records = (string) json_encode([$this->audits[self::B] ?? [], $this->notices[self::B] ?? []], self::JSON);
        $this->assertNotSame('[[],[]]', $records);
        $messages = (string) json_encode(array_map(fn ($w) => [$w['target'], $w['body']], $this->wire), self::JSON);
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsStringIgnoringCase($secret, $records);
            $this->assertStringNotContainsStringIgnoringCase($secret, $messages);
        }
        // The audit records of node A carry no actor and name no person either.
        foreach ($this->audits[$this->a] ?? [] as $args) {
            if (($args[0] ?? null) === 'economy') {
                $this->assertNull($args[4] ?? null);
                $this->assertStringNotContainsString((string) $payer->id, (string) json_encode($args[2]));
            }
        }

        // On node A the owner sees both entries, with the other side as an address.
        $view = $this->onNode('a', fn () => app(SharedLedger::class)->view($payer));
        $this->assertCount(2, $view['entries']);
        foreach ($view['entries'] as $line) {
            $this->assertStringEndsWith('@'.$this->ids['b']['server_id'], $line['other']);
        }
    }

    // ── 6. The reconciliation lists a difference and changes nothing ─────────────────────────

    public function test_the_reconciliation_lists_a_made_up_difference_and_changes_nothing(): void
    {
        $to = $this->boAddress();
        [, $first] = $this->pay($to['address'], '10');
        [, $second] = $this->pay($to['address'], '15');
        // A made-up difference: node B holds another amount for the first entry, node A holds an entry B never saw.
        $this->onNode('b', fn () => DB::table('shared_ledger_transfers')->where('id', $first)->update(['amount' => 11]));
        $ghost = (string) Str::uuid();
        $this->onNode('a', function () use ($second, $ghost) {
            $copy = (array) DB::table('shared_ledger_transfers')->where('id', $second)->first();
            DB::table('shared_ledger_transfers')->insert(array_merge($copy, ['id' => $ghost, 'sent_at' => SharedLedger::now()]));
        });
        $counts = fn () => [DB::table('ledger_entries')->count(), DB::table('shared_ledger_transfers')->count(), DB::table('economic_accounts')->sum('balance')];
        $beforeA = $this->onNode('a', $counts);
        $beforeB = $this->onNode('b', $counts);

        $reconcile = fn () => app(SharedLedgerReconcile::class);
        $run = $this->onNode('a', fn () => $reconcile()->start($this->ids['b']['server_id'], '2000-01-01T00:00:00.000000Z', '2100-01-01T00:00:00.000000Z'));
        // Two pages of one entry, then it stops: the run is resumable from its cursor.
        $run = $this->onNode('a', fn () => $reconcile()->work((string) $run->id, 1, 2));
        $this->assertSame('running', $run->status);
        $this->assertSame(2, (int) $run->pages);
        $this->assertNotNull($run->cursor_at);
        // Started again with the same node and range, it is the same run, and it goes on to the end.
        $same = $this->onNode('a', fn () => $reconcile()->start($this->ids['b']['server_id'], '2000-01-01T00:00:00.000000Z', '2100-01-01T00:00:00.000000Z'));
        $this->assertSame((string) $run->id, (string) $same->id);
        $run = $this->onNode('a', fn () => $reconcile()->work((string) $run->id, 1, 50));
        $this->assertSame('done', $run->status);
        $this->assertSame(3, (int) $run->compared);

        $found = collect(SharedLedgerReconcile::differences($run))->keyBy('entry');
        $this->assertSame(2, (int) $run->difference_count);
        $this->assertSame('field', $found[$first]['kind']);
        $this->assertSame(['amount'], $found[$first]['fields']);
        $this->assertSame('missing_there', $found[$ghost]['kind']);
        $this->assertArrayNotHasKey($second, $found->all());

        // Nothing changed on either node.
        $this->assertEquals($beforeA, $this->onNode('a', $counts));
        $this->assertEquals($beforeB, $this->onNode('b', $counts));

        // The command lists the same.
        $this->artisan('economy:reconcile', ['node' => 'Node B', '--from' => '2000-01-01', '--to' => '2100-01-01', '--page' => 50])
            ->expectsOutputToContain('Differences: 2')->assertSuccessful();
    }

    // ── 7. The routes refuse what they must ──────────────────────────────────────────────────

    public function test_the_routes_refuse_no_signature_a_wrong_signature_an_ended_link_and_a_replay(): void
    {
        $to = $this->boAddress();
        $count = fn () => $this->onNode('b', fn () => DB::table('shared_ledger_transfers')->count());

        // No signature.
        $this->onNode('b', fn () => $this->call('POST', self::WIRE, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            (string) json_encode($this->message($to['handle']))))->assertUnauthorized();
        $this->onNode('b', fn () => $this->getJson(self::WIRE.'?view=entries'))->assertUnauthorized();
        $this->assertSame(0, $count());

        // A wrong signature: another key under node A's name. It is recorded.
        $stranger = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $this->fromA($this->message($to['handle']), $stranger)->assertUnauthorized();
        $this->assertSame(0, $count());
        $this->assertSame(1, $this->onNode('b', fn () => DB::table('peer_refusals')->where('reason', 'bad_signature')->where('server_id', $this->ids['a']['server_id'])->count()));

        // A good signature is taken.
        $this->fromA($this->message($to['handle']))->assertOk()->assertJsonPath('state', 'settled');
        $this->assertSame(1, $count());

        // A replay in the second signed form: the nonce is taken once only.
        config(['cga.federation_sign_v2' => true]);
        [, $entry] = $this->pay($to['address'], '7');
        $this->assertSame('settled', $this->transfer('a', $entry)->status);
        $sent = collect($this->wire)->last(fn ($w) => $w['target'] === self::WIRE && $w['method'] === 'POST');
        $this->assertArrayHasKey(PeerSignatureV2::NONCE_HEADER, $sent['headers']);
        $this->forward($sent)->assertUnauthorized();
        $this->assertSame(1, $this->onNode('b', fn () => DB::table('peer_refusals')->where('reason', 'replayed')->count()));
        $this->assertSame(['mesh_credit' => 2], $this->legs('b', $entry));
        config(['cga.federation_sign_v2' => false]);

        // No grant: node B withdraws its consent. A new payment is refused and node A gives the money back.
        $grant = $this->onNode('b', fn () => (string) DB::table('consent_grants')->where('what_id', 'economy')->where('grantor_server_id', $this->ids['b']['server_id'])->value('id'));
        $this->assertNull($this->onNode('b', fn () => app(ConsentLedger::class)->withdraw($this->nodes['b']['op'], $grant)));
        $this->fromA($this->message($to['handle']))->assertForbidden()->assertJsonPath('state', 'no_grant');
        $this->onNode('b', fn () => $this->getJson(self::WIRE))->assertUnauthorized();

        // An ended link: node B ends it. A new message is refused, recorded, and node A gives the money back.
        $this->onNode('b', fn () => DB::table('peer_links')->where('id', $this->nodes['b']['link'])->update(['status' => 'ended']));
        $before = $count();
        $this->fromA($this->message($to['handle']))->assertForbidden()->assertJsonPath('state', 'no_link');
        $this->assertSame($before, $count());
        $this->assertGreaterThan(0, $this->onNode('b', fn () => DB::table('peer_refusals')->where('reason', 'refused_entry')->where('path', 'api/federation/shared-ledger')->count()));
        $wallet = $this->balance('a', 'economic_accounts', $this->nodes['a']['wallet']);
        [, $late] = $this->pay($to['address'], '4');
        $this->assertSame(['reversed', 'no_link'], [$this->transfer('a', $late)->status, $this->transfer('a', $late)->reason]);
        $this->assertSame($wallet, $this->balance('a', 'economic_accounts', $this->nodes['a']['wallet']));

        // A read by the node at the other end of an ended link is refused too.
        $at = now()->timestamp;
        $target = self::WIRE.'?view=entries&from=2000-01-01T00%3A00%3A00.000000Z&to=2100-01-01T00%3A00%3A00.000000Z';
        $signature = $this->onNode('a', fn () => app(InstanceIdentityService::class)->sign(FederationClient::signingString('GET', $target, $at, '')));
        $this->onNode('b', fn () => $this->call('GET', $target, [], [], [], [
            'HTTP_X_FEDERATION_SERVER_ID' => $this->ids['a']['server_id'], 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at,
            'HTTP_X_FEDERATION_SIGNATURE' => $signature, 'HTTP_ACCEPT' => 'application/json',
        ]))->assertForbidden();
    }

    // ── 8. A place treasury follows the node that holds the place ────────────────────────────

    public function test_a_place_treasury_follows_the_node_that_holds_the_place(): void
    {
        // Node A does not hold the place: it gives its treasury no address.
        [$problem] = $this->onNode('a', fn () => app(SharedAccounts::class)->openForPlace($this->nodes['a']['op'], 'riverton'));
        $this->assertSame('Another node holds this place. Its treasury is named on that node.', $problem);
        // Node B holds it. Only its owner gives the treasury an address.
        [$refused] = $this->onNode('b', fn () => app(SharedAccounts::class)->openForPlace($this->nodes['b']['payer'], 'riverton'));
        $this->assertNotNull($refused);
        [$none, $treasury] = $this->onNode('b', fn () => app(SharedAccounts::class)->openForPlace($this->nodes['b']['op'], 'riverton'));
        $this->assertNull($none);

        [, $entry] = $this->pay($treasury['address'], '9');
        $this->assertSame('settled', $this->transfer('a', $entry)->status);
        $this->assertSame('9', $this->balance('b', 'treasury_accounts', $this->nodes['b']['treasury']));

        // The place moves to another node. Node B no longer takes payments for its treasury.
        $this->onNode('b', fn () => DB::table('jurisdictions')->where('id', $this->place)->update(['authoritative_server_id' => (string) Str::uuid()]));
        [, $moved] = $this->pay($treasury['address'], '9');
        $this->assertSame(['reversed', 'not_authoritative'], [$this->transfer('a', $moved)->status, $this->transfer('a', $moved)->reason]);
        $this->assertSame('9', $this->balance('b', 'treasury_accounts', $this->nodes['b']['treasury']));
    }

    // ── 9. The page ──────────────────────────────────────────────────────────────────────────

    public function test_the_page_shows_the_wallet_address_and_takes_a_payment_that_waits(): void
    {
        $to = $this->boAddress();
        $this->offline['b'] = true;
        $payer = $this->nodes['a']['payer'];

        $this->getJson('/economy/linked/data')->assertUnauthorized();
        $this->postJson('/economy/linked/pay', ['link_id' => $this->nodes['a']['link'], 'to' => $to['address'], 'amount' => '5'])->assertUnauthorized();

        $this->actingAs($payer)->get('/economy/linked', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('component', 'Economy/Linked');
        $this->actingAs($payer)->postJson('/economy/linked/addresses')->assertOk()->assertJsonPath('addresses.0.kind', 'wallet');
        $data = $this->actingAs($payer)->getJson('/economy/linked/data')->assertOk()
            ->assertJsonPath('nodes.0.link_id', $this->nodes['a']['link'])->assertJsonPath('nodes.0.on', true)->json();
        $this->assertStringEndsWith('@'.$this->ids['a']['server_id'], $data['addresses'][0]['address']);

        // A wrong amount and an address on another node are refused with a plain sentence.
        $this->actingAs($payer)->postJson('/economy/linked/pay', ['link_id' => $this->nodes['a']['link'], 'to' => $to['address'], 'amount' => '-3'])->assertStatus(422);
        $this->actingAs($payer)->postJson('/economy/linked/pay', ['link_id' => $this->nodes['a']['link'], 'to' => $to['handle'].'@'.Str::uuid(), 'amount' => '3'])
            ->assertStatus(422)->assertJsonPath('message', 'This address is on another node than the one you chose.');
        // A payment to a node that does not answer waits, held.
        $this->actingAs($payer)->postJson('/economy/linked/pay', ['link_id' => $this->nodes['a']['link'], 'to' => $to['address'], 'amount' => '5'])->assertOk()
            ->assertJsonPath('entries.0.status', 'held')->assertJsonPath('entries.0.other', $to['address'])->assertJsonPath('wallet.balance', '95');
        // Only the owner of the node switches the economy on with a node.
        $this->actingAs($payer)->postJson('/economy/linked/share', ['link_id' => $this->nodes['a']['link']])->assertStatus(422);
        app('auth')->forgetGuards();
    }
}

/**
 * The ledger writer of this test. The real LedgerService takes a Postgres advisory lock. This one
 * refuses an unbalanced posting, writes the same legs on the current connection, and keeps the
 * treasury balances the way the real one does.
 */
class SecLedgerRecorder extends LedgerService
{
    public function post(string $kind, array $legs, ?string $refType = null, ?string $refId = null, bool $allowUnbalanced = false): string
    {
        $sum = '0';
        foreach ($legs as $leg) {
            $sum = $leg['direction'] === self::DIRECTION_DEBIT ? bcadd($sum, (string) $leg['amount'], 6) : bcsub($sum, (string) $leg['amount'], 6);
        }
        if (! $allowUnbalanced && bccomp($sum, '0', 6) !== 0) {
            throw new \InvalidArgumentException('Unbalanced posting.');
        }
        $group = (string) Str::uuid();
        foreach ($legs as $leg) {
            DB::table('ledger_entries')->insert([
                'id' => (string) Str::uuid(), 'entry_group' => $group, 'account_type' => $leg['account_type'], 'account_id' => $leg['account_id'],
                'currency_id' => $leg['currency_id'], 'direction' => $leg['direction'], 'amount' => $leg['amount'], 'kind' => $kind,
                'ref_type' => $refType, 'ref_id' => $refId, 'created_at' => now(),
            ]);
            if ($leg['account_type'] === 'treasury_accounts') {
                $current = SharedLedger::dec(DB::table('treasury_accounts')->where('id', $leg['account_id'])->value('balance') ?? '0');
                $next = $leg['direction'] === self::DIRECTION_CREDIT ? bcadd($current, (string) $leg['amount'], 6) : bcsub($current, (string) $leg['amount'], 6);
                DB::table('treasury_accounts')->where('id', $leg['account_id'])->update(['balance' => $next]);
            }
        }

        return $group;
    }
}
