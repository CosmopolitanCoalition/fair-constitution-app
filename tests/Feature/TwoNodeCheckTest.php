<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Consent\ConsentLedger;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Links\NodeConnect;
use App\Services\Mesh\TwoNodeCheck;
use App\Services\Mesh\TwoNodeRows;
use App\Services\Node\ReachDocument;
use App\Services\Node\RemoteRead;
use App\Services\Replication\CopySeal;
use App\Services\Replication\ReplicationTransport;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0620 - the two-node check. Runs on the sqlite fixture connection. The second node is a key
 * pair, a faked HTTP client that answers as that node would, and a fake holder of sealed copies.
 * Every step passes against a good node, each step fails with a plain reason against a node that
 * refuses, and cleanup leaves no test row.
 */
class TwoNodeCheckTest extends TestCase
{
    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    private TwoNodeFakeHolder $holder;

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed to sign the messages of the check.');
        }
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
        // Stand-ins for the organizations module, in the shape JoinLinks reads.
        Schema::dropIfExists('organizations');
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('agent_user_id')->nullable();
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('org_staff_grants');
        Schema::create('org_staff_grants', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('grantee_user_id');
            $t->string('task');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        // The node's own identity and the nodes it trusts.
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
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
        Schema::dropIfExists('federation_peers');
        Schema::create('federation_peers', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('server_id');
            $t->string('name')->nullable();
            $t->string('url')->nullable();
            $t->text('public_key')->nullable();
            $t->string('status')->default('discovered');
            $t->string('relation')->nullable();
            $t->text('metadata')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['two_node_test_rows', 'two_node_steps', 'two_node_runs', 'node_connections', 'replication_holdings', 'replication_parts', 'replication_copies',
            'consent_grants', 'consent_entries', 'join_link_events', 'peer_links', 'join_requests'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach ([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_12_140000_owned_credentials', '2026_12_13_120000_create_households',
            '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_110000_create_consent_ledger',
            '2026_12_18_130000_create_replication_tables', '2026_12_25_150000_create_node_connections',
            '2026_12_26_190000_create_two_node_checks',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Elm node', 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'federation_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        app(InstanceIdentityService::class)->ensureIdentity();
        config(['replication.part_bytes' => 65536, 'replication.batch_rows' => 3]);
        $this->holder = new TwoNodeFakeHolder;
        $this->app->instance(ReplicationTransport::class, $this->holder);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A second node this node trusts: its row here, and the secret key it signs with. */
    private function otherNode(string $name): array
    {
        $pair = sodium_crypto_sign_keypair();
        $node = [
            'server_id' => (string) Str::uuid(), 'name' => $name, 'url' => 'https://'.Str::slug($name).'.example.test',
            'secret' => sodium_crypto_sign_secretkey($pair),
            'public' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL),
        ];
        DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => $node['server_id'], 'name' => $name, 'url' => $node['url'],
            'public_key' => $node['public'], 'status' => 'trust_established', 'relation' => 'sovereign', 'created_at' => now(), 'updated_at' => now()]);

        return $node;
    }

    /** The record of the number check both owners confirmed. A wrong fingerprint stands for a key that changed. */
    private function confirmed(array $node, User $owner, ?string $fingerprint = null): void
    {
        $id = (string) Str::uuid();
        DB::table('node_connections')->insert([
            'id' => $id, 'wire_id' => $id, 'direction' => 'outgoing', 'peer_server_id' => $node['server_id'], 'peer_name' => $node['name'],
            'peer_url' => $node['url'], 'peer_public_key' => $node['public'],
            'fingerprint' => $fingerprint ?? NodeConnect::fingerprint(app(InstanceIdentityService::class)->publicKey(), $node['public']),
            'status' => 'approved', 'confirmed_here_at' => now(), 'confirmed_by_user_id' => (string) $owner->id, 'confirmed_by_name' => $owner->name,
            'confirmed_there_at' => now(), 'started_by_user_id' => (string) $owner->id, 'decided_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** An approved link from the owner to a person on the other node, with storage. Returns the link id. */
    private function linkTo(User $owner, array $node, string $status = 'active'): string
    {
        $id = (string) Str::uuid();
        DB::table('peer_links')->insert([
            'id' => $id, 'wire_id' => (string) Str::uuid(), 'join_request_id' => (string) Str::uuid(), 'direction' => 'outgoing', 'kind' => 'person',
            'target_label' => 'Kim', 'requester_user_id' => (string) $owner->id, 'requester_name' => $owner->name,
            'peer_server_id' => $node['server_id'], 'peer_name' => $node['name'], 'scopes' => json_encode(['calendar', 'datastore', 'storage']), 'status' => $status,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function note(User $owner): void
    {
        DB::table('personal_notes')->insert(['id' => (string) Str::uuid(), 'user_id' => (string) $owner->id, 'title' => 'Shopping', 'body' => 'Bread and milk.',
            'created_at' => now(), 'updated_at' => now()]);
    }

    private function signed(array $node, array $document, string $protocol): array
    {
        $payload = (string) json_encode($document, self::JSON);

        return ['protocol' => $protocol, 'version' => 1, 'server_id' => $node['server_id'], 'payload' => $payload,
            'signature' => sodium_bin2base64(sodium_crypto_sign_detached($payload, $node['secret']), SODIUM_BASE64_VARIANT_ORIGINAL)];
    }

    /**
     * The other node answers over HTTP. A good node serves its signed document and its signed
     * read, and takes ledger entries after $missFirst failed tries. A refusing node refuses all.
     */
    private function answerAs(array $node, bool $refuse, int $missFirst = 0): void
    {
        $tries = 0;
        Http::fake(function (OutgoingRequest $r) use ($node, $refuse, $missFirst, &$tries) {
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            if ($refuse) {
                return $path === ConsentLedger::WIRE_PATH ? Http::response(['state' => 'no_link'], 409) : Http::response(['message' => 'No.'], 403);
            }
            if ($path === ReachDocument::WELL_KNOWN_PATH) {
                return Http::response($this->signed($node, [
                    'protocol' => 'cga-reach', 'version' => 1, 'server_id' => $node['server_id'], 'public_key' => $node['public'], 'name' => null,
                    'addresses' => [], 'datastores' => ['community_record', 'calendar'], 'peers' => [],
                    'issued_at' => now()->timestamp, 'expires_at' => now()->timestamp + 3600,
                ], 'cga-reach'), 200);
            }
            if ($path === RemoteRead::PATH) {
                parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

                return Http::response($this->signed($node, [
                    'protocol' => 'cga-node-read', 'version' => 1, 'server_id' => $node['server_id'], 'what' => $q['what'] ?? '', 'id' => null,
                    'nonce' => $q['nonce'] ?? '', 'issued_at' => now()->timestamp, 'data' => ['node' => $node['name'], 'communities' => []],
                ], 'cga-node-read'), 200);
            }
            if ($path === ConsentLedger::WIRE_PATH) {
                $tries++;

                return $tries <= $missFirst ? Http::response('', 500) : Http::response(['state' => 'ok'], 200);
            }

            return Http::response(['message' => 'Not found.'], 404);
        });
    }

    /** @return array<string, string> step => status of the newest run */
    private function statuses(array $view): array
    {
        return array_column($view['latest']['steps'], 'status', 'step');
    }

    private function assertNoTestRowLeft(): void
    {
        $this->assertSame(0, DB::table('two_node_test_rows')->whereNull('cleaned_at')->count());
        $this->assertSame(0, DB::table('consent_grants')->count());
        $this->assertSame(0, DB::table('replication_copies')->count());
        $this->assertSame(0, DB::table('replication_parts')->count());
        $this->assertSame(0, DB::table('credential_owner_keys')->where('owner_type', '!=', 'user')->count());
        $this->assertSame(0, app(TwoNodeCheck::class)->leftCount());
    }

    public function test_every_step_passes_against_a_good_node_and_cleanup_leaves_no_test_row(): void
    {
        $owner = $this->person('owner@example.test', true);
        $oak = $this->otherNode('Oak node');
        $this->confirmed($oak, $owner);
        $this->linkTo($owner, $oak);
        $this->note($owner);
        // The first two ledger messages do not arrive, so the delivery step has to retry.
        $this->answerAs($oak, false, 2);

        $view = $this->actingAs($owner)->postJson('/settings/two-node-check/run', ['node' => 'Oak node'])->assertOk()->json();
        $s = $this->statuses($view);
        foreach (['link_state', 'fingerprint', 'reach', 'capability_read', 'ledger_grant', 'delivery_retry', 'sealed_copy', 'cleanup'] as $step) {
            $this->assertSame('seen_working', $s[$step], $step.': '.collect($view['latest']['steps'])->firstWhere('step', $step)['detail']);
        }
        foreach (TwoNodeCheck::PROBES as $step => $class) {
            if (! class_exists($class)) {
                $this->assertSame('not_installed', $s[$step]);
            }
        }
        $this->assertStringContainsString('The retry delivered them', collect($view['latest']['steps'])->firstWhere('step', 'delivery_retry')['detail']);
        // The stored result is said in the language of the person who reads it, not of the one who ran the check.
        $catalogue = json_decode((string) file_get_contents(base_path('lang/en.json')), true);
        \Illuminate\Support\Facades\Lang::setLoaded(['*' => ['*' => ['es' => array_map(
            // A text with plural forms is marked in each form, after its count.
            fn (string $t) => implode('|', array_map(fn (string $f) => (string) preg_replace('/^(\{\d+\} |\[\d+,\*\] )?(.*)$/s', '$1<$2>', $f), preg_match('/^\{\d+\} /', $t) ? explode('|', $t) : [$t])), $catalogue)]]]);
        app()->setLocale('es');
        try {
            $read = app(TwoNodeCheck::class)->view();
            foreach ($read['latest']['steps'] as $step) {
                $this->assertMatchesRegularExpression('/^<.*>$/s', $step['label'], $step['step']);
                $this->assertMatchesRegularExpression('/^<.*>$/s', $step['detail'], $step['step']);
            }
        } finally {
            app()->setLocale('en');
            \Illuminate\Support\Facades\Lang::setLoaded([]);
        }
        $this->assertSame(['Elm node', 'Oak node'], [$view['latest']['here_name'], $view['latest']['peer_name']]);
        $this->assertContains('revoke', $this->holder->log);

        // The test rows are gone. The signed entries of the test grant stay in the chain, and the grant there is withdrawn.
        $this->assertNoTestRowLeft();
        $this->assertSame(['grant', 'withdraw'], DB::table('consent_entries')->orderBy('seq')->pluck('action')->all());
        $this->assertSame(0, DB::table('consent_entries')->whereNotNull('owed_server_id')->count());
        $this->assertSame(2, DB::table('two_node_test_rows')->whereNotNull('cleaned_at')->count());
        // The owner's own data is untouched.
        $this->assertSame(1, DB::table('personal_notes')->count());
        $this->assertSame(1, DB::table('peer_links')->where('status', 'active')->count());

        // The export block is in the form apply_work_changes.py reads, one entry per row.
        $text = $this->actingAs($owner)->get('/settings/two-node-check/export')->assertOk()->getContent();
        $this->assertStringStartsWith("CGA WORK - operator changes\n\n[W-0499] ", $text);
        $this->assertSame(count(TwoNodeRows::ROWS), preg_match_all('/^\[W-\d{4}\] /m', $text));
        $this->assertSame(count(TwoNodeRows::ROWS), preg_match_all('/^  = \(no status change\)$/m', $text));
        $this->assertSame(count(TwoNodeRows::ROWS), preg_match_all('/^  notes: Two-node check \d{4}-\d{2}-\d{2} \d{2}:\d{2} UTC, Elm node with Oak node\./m', $text));
        $this->assertMatchesRegularExpression('/^\[W-0503\] .*\n  = \(no status change\)\n  notes: .*Ledger grant made and withdrawn: seen working\..*Delivery and retry: seen working\./m', $text);
        $this->assertMatchesRegularExpression('/^\[W-0559\] .*\n.*\n  notes: .*No scripted check for this row\./m', $text);
        $this->assertStringNotContainsString('—', $text);
    }

    public function test_each_step_fails_with_a_plain_reason_against_a_node_that_refuses(): void
    {
        $owner = $this->person('owner@example.test', true);
        $pine = $this->otherNode('Pine node');
        $this->confirmed($pine, $owner, '0000 0000 0000 0000 0000 0000');
        $this->linkTo($owner, $pine);
        $this->note($owner);
        $this->answerAs($pine, true);
        $this->holder->refuse = true;

        $view = $this->actingAs($owner)->postJson('/settings/two-node-check/run', ['node' => 'pine-node.example.test'])->assertOk()->json();
        $s = $this->statuses($view);
        $detail = fn (string $step) => (string) collect($view['latest']['steps'])->firstWhere('step', $step)['detail'];
        foreach (['fingerprint', 'reach', 'capability_read', 'ledger_grant', 'delivery_retry', 'sealed_copy'] as $step) {
            $this->assertSame('fault', $s[$step], $step.': '.$detail($step));
        }
        $this->assertStringContainsString('do not match the numbers both owners confirmed', $detail('fingerprint'));
        $this->assertStringContainsString('code 403', $detail('reach'));
        $this->assertStringContainsString('refused to answer', $detail('capability_read'));
        $this->assertStringContainsString('no_link', $detail('ledger_grant'));
        $this->assertStringContainsString('refused the signed entries', $detail('delivery_retry'));
        $this->assertStringContainsString('did not take a sealed part', $detail('sealed_copy'));
        // The link itself is in order on this node, and the cleanup still removes every test row.
        $this->assertSame('seen_working', $s['link_state']);
        $this->assertSame('seen_working', $s['cleanup'], $detail('cleanup'));
        $this->assertNoTestRowLeft();
        $this->assertSame(1, DB::table('personal_notes')->count());
    }

    public function test_an_ended_link_is_a_fault_and_nothing_is_made(): void
    {
        $owner = $this->person('owner@example.test', true);
        $oak = $this->otherNode('Oak node');
        $this->confirmed($oak, $owner);
        $this->linkTo($owner, $oak, 'ended');
        $this->answerAs($oak, false);

        $result = app(TwoNodeCheck::class)->run($oak['server_id'], $owner);
        $this->assertNull($result['error']);
        $s = array_column($result['run']['steps'], 'status', 'step');
        $this->assertSame('fault', $s['link_state']);
        $this->assertSame('fault', $s['ledger_grant']);
        $this->assertSame('skipped', $s['delivery_retry']);
        $this->assertSame('skipped', $s['sealed_copy']);
        $this->assertSame('seen_working', $s['reach']);
        $this->assertSame(0, DB::table('two_node_test_rows')->count());
        $this->assertSame(0, DB::table('consent_entries')->count());
    }

    public function test_with_no_linked_node_the_command_says_so_and_exits(): void
    {
        $this->person('owner@example.test', true);
        $this->artisan('mesh:two-node-check', ['node' => 'Oak node', '--by' => 'owner@example.test'])
            ->expectsOutputToContain('This node has no linked node to check against')
            ->assertExitCode(1);
        $this->assertSame(0, DB::table('two_node_runs')->count());

        // A node that is known but not trusted is not a linked node either.
        DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => (string) Str::uuid(), 'name' => 'Ash node', 'url' => 'https://ash.example.test',
            'status' => 'discovered', 'created_at' => now(), 'updated_at' => now()]);
        $this->artisan('mesh:two-node-check', ['node' => 'Ash node'])->expectsOutputToContain('no linked node')->assertExitCode(1);
        $this->artisan('mesh:two-node-check', ['--list' => true])->expectsOutputToContain('W-0620')->assertExitCode(0);
    }

    public function test_the_command_runs_against_a_named_node_and_prints_the_block(): void
    {
        $owner = $this->person('owner@example.test', true);
        $oak = $this->otherNode('Oak node');
        $this->confirmed($oak, $owner);
        $this->linkTo($owner, $oak);
        $this->note($owner);
        $this->answerAs($oak, false);

        // A node name that is not linked is refused with the names that are.
        $this->artisan('mesh:two-node-check', ['node' => 'Elder node'])->expectsOutputToContain('Linked nodes: Oak node')->assertExitCode(1);
        // The person who confirmed the link runs the check when no person is named.
        $this->artisan('mesh:two-node-check', ['node' => 'oak node', '--export' => true])
            ->expectsOutputToContain('Two-node check: Elm node with Oak node')
            ->expectsOutputToContain('CGA WORK - operator changes')
            ->assertExitCode(0);
        $this->assertSame(1, DB::table('two_node_runs')->where('by_user_id', $owner->id)->count());
        $this->assertNoTestRowLeft();
    }

    public function test_anyone_reads_the_page_and_only_the_owner_runs_the_check(): void
    {
        $owner = $this->person('owner@example.test', true);
        $guest = $this->person('ann@example.test');
        $oak = $this->otherNode('Oak node');
        $this->linkTo($owner, $oak);
        $this->answerAs($oak, false);

        $this->getJson('/settings/two-node-check/data')->assertUnauthorized();
        $this->actingAs($guest)->get('/settings/two-node-check', ['X-Inertia' => 'true'])->assertOk()
            ->assertJsonPath('component', 'Personal/TwoNodeCheck')->assertJsonPath('props.is_operator', false)
            ->assertJsonPath('props.check.ready', true)->assertJsonCount(count(TwoNodeRows::ROWS), 'props.check.rows')
            ->assertJsonPath('props.check.linked.0.name', 'Oak node');
        $this->actingAs($guest)->postJson('/settings/two-node-check/run', ['node' => 'Oak node'])->assertForbidden();
        $this->actingAs($guest)->postJson('/settings/two-node-check/cleanup')->assertForbidden();
        $this->assertSame(0, DB::table('two_node_runs')->count());
        $this->actingAs($guest)->get('/settings/two-node-check/export')->assertOk();

        $this->actingAs($owner)->postJson('/settings/two-node-check/run', ['node' => 'Nowhere'])->assertStatus(422)->assertJsonPath('message', 'No linked node is named "Nowhere". Linked nodes: Oak node.');
        $this->actingAs($owner)->postJson('/settings/two-node-check/run', ['node' => 'Oak node'])->assertOk()->assertJsonPath('latest.peer_name', 'Oak node');
        $this->actingAs($guest)->getJson('/settings/two-node-check/data')->assertOk()->assertJsonCount(1, 'runs');
    }
}

/**
 * The fake holder of sealed copies on the other node. It keeps each part it is given and answers
 * proof questions from the bytes it holds, as a real holder does. With $refuse it refuses all.
 */
class TwoNodeFakeHolder implements ReplicationTransport
{
    /** @var array<string, string> */
    public array $parts = [];

    /** @var list<string> the type of every message sent */
    public array $log = [];

    public bool $refuse = false;

    public function send(string $serverId, array $message): ?array
    {
        $type = (string) ($message['type'] ?? '');
        $this->log[] = $type;
        if ($this->refuse) {
            return ['state' => 'refused'];
        }
        $part = (string) ($message['part'] ?? '');

        return match ($type) {
            'put' => $this->put($part, (string) ($message['data'] ?? '')),
            'prove' => isset($this->parts[$part])
                ? ['state' => 'proof', 'hash' => CopySeal::proofHash((string) $message['nonce'], (int) $message['offset'], (int) $message['length'], $this->parts[$part])]
                : ['state' => 'missing'],
            'fetch' => isset($this->parts[$part]) ? ['state' => 'part', 'data' => base64_encode($this->parts[$part])] : ['state' => 'missing'],
            'drop' => ['state' => 'dropped'],
            'revoke' => $this->forget(),
            default => ['state' => 'invalid'],
        };
    }

    private function put(string $part, string $data): array
    {
        $this->parts[$part] = (string) base64_decode($data, true);

        return ['state' => 'held'];
    }

    private function forget(): array
    {
        $this->parts = [];

        return ['state' => 'deleted'];
    }
}
