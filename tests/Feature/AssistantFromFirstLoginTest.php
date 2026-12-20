<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\EngineResult;
use App\Http\Middleware\BoundPageWork;
use App\Http\Middleware\EnforceNodeKits;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KeepCarLayout;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Http\Middleware\ScopeSharedDisplay;
use App\Http\Middleware\ServeSiteHost;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\ShortLinkAddress;
use App\Http\Middleware\TrackSignedInSession;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\NodeAssistant;
use App\Services\Assistant\SetupGuide;
use App\Services\Notifications\NotificationSettings;
use App\Services\Setup\Steps\S1_4;
use App\Support\CredentialVault;
use App\Support\SecretVault;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0519 - the assistant from the first login, on the operator's key.
 *
 * Done-when, one test per sentence:
 *   1. After account creation the operator's key offers the assistant at once, including in the
 *      from-scratch flow (test_a_new_account_meets_the_assistant_on_the_operator_key_at_once,
 *      test_the_from_scratch_owner_meets_the_assistant_at_once).
 *   2. The assistant guides setup (test_the_assistant_guides_setup_with_no_model,
 *      test_with_a_model_a_setup_question_carries_the_open_steps).
 *   3. The user can move to their own or a community key later
 *      (test_the_person_moves_to_their_own_key_and_to_a_community_key_later).
 *
 * No real model is called: every outgoing call is a pretend answer. Runs on the sqlite fixture
 * connection with a minimal users table.
 */
class AssistantFromFirstLoginTest extends TestCase
{
    /** Pretend values. No real key is used. */
    private const NODE_SECRET = 'pretend-node-value-0001';

    private const OWN_SECRET = 'pretend-own-value-0002';

    private const SHARED_SECRET = 'pretend-shared-value-0003';

    protected function setUp(): void
    {
        parent::setUp();
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        foreach (['users', 'organizations', 'org_memberships'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->string('locale')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('agent_user_id')->nullable();
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('user_id');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_16_100000_create_assistant_memories',
            '2026_12_16_120000_create_setup_progress', '2026_12_16_130000_create_assistant_keyset', '2026_12_16_140000_create_node_assistant_tables',
            '2026_12_19_120000_phone_app_notifications', '2027_01_09_140000_assistant_first_steps_help_tiles',
            '2027_01_09_140200_assistant_first_steps_interview_memories', '2027_01_10_120000_assistant_first_steps_day_start'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        NotificationSettings::reset();
        Cache::flush();
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'assistant.api_key' => null]);
        $this->withoutVite();
        $this->withoutMiddleware([
            RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, EnforceNodeKits::class,
            TrackSignedInSession::class, ScopeSharedDisplay::class, KeepCarLayout::class, SetLocale::class, ServeSiteHost::class,
            BoundPageWork::class, ShortLinkAddress::class,
        ]);
        Http::fake(['*' => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Hello from the model.']]], 'usage' => ['prompt_tokens' => 4, 'completion_tokens' => 2]])]);
    }

    protected function tearDown(): void
    {
        NotificationSettings::reset();
        parent::tearDown();
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** The operator saves the node's model: the operator's key. */
    private function operatorKey(User $operator): void
    {
        $this->actingAs($operator)->postJson('/node/assistant/shared', ['enabled' => true, 'endpoint' => 'http://node-model.example.org/v1',
            'model' => 'node-model', 'key' => self::NODE_SECRET, 'daily_requests' => 10])->assertOk();
    }

    /** A sign-up through the real controller. The engine form that records the person is a pretend one. */
    private function signUp(string $email): User
    {
        $engine = $this->createMock(ConstitutionalEngine::class);
        $engine->method('file')->willReturnCallback(function (string $form, $by, array $payload) {
            $id = (string) Str::uuid();
            DB::table('users')->insert(['id' => $id, 'name' => $payload['name'], 'email' => $payload['email'], 'password' => $payload['password_hash'],
                'created_at' => now(), 'updated_at' => now()]);

            return new EngineResult($form, new AuditEntry, ['user_id' => $id]);
        });
        $this->app->instance(ConstitutionalEngine::class, $engine);
        config(['cga.registration' => 'open']);
        // The person who signs up is not signed in yet.
        auth()->logout();
        $this->app['auth']->forgetGuards();
        $this->post('/register', ['name' => 'Sam', 'email' => $email, 'password' => 'correct horse battery', 'password_confirmation' => 'correct horse battery', 'terms' => true])
            ->assertRedirect('/setup/walk/S1.5');
        $this->assertAuthenticated();

        return User::query()->where('email', $email)->firstOrFail();
    }

    /** @return array{0: string, 1: string} the address and the Authorization header of the last outgoing call */
    private function lastCall(): array
    {
        /** @var OutRequest $request */
        $request = Http::recorded()->last()[0];

        return [$request->url(), (string) ($request->header('Authorization')[0] ?? '')];
    }

    private function ask(User $u, string $words = 'Tell me a short story about the sea'): array
    {
        return app(AssistantService::class)->reply((string) $u->id, $words);
    }

    public function test_a_new_account_meets_the_assistant_on_the_operator_key_at_once(): void
    {
        $op = $this->person('op@example.org', true);
        $this->operatorKey($op);

        // Account creation lands on "Meet your assistant". The page says the node's model answers.
        $sam = $this->signUp('sam@example.org');
        $this->actingAs($sam)->get('/setup/walk/S1.5')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Node/AssistantStart')
            ->where('status.source', 'node')->where('status.daily_requests', 10)->where('status.used', 0)->where('interview.assistant_set_up', true));

        // The first question is answered by the operator's model with the operator's key. Nothing else is set up first.
        $reply = $this->actingAs($sam)->postJson('/node/assistant/chat', ['message' => 'Tell me a short story about the sea'])->assertOk()->json();
        $this->assertSame('model', $reply['mode']);
        $this->assertSame('Hello from the model.', $reply['text']);
        $this->assertSame(['http://node-model.example.org/v1/chat/completions', 'Bearer '.self::NODE_SECRET], $this->lastCall());
        $this->assertSame(1, app(NodeAssistant::class)->used((string) $sam->id));
    }

    public function test_the_from_scratch_owner_meets_the_assistant_at_once(): void
    {
        // The from-scratch flow: the first start of a new box shows the assistant step to the box run itself.
        $flow = json_decode((string) file_get_contents(resource_path('flows/first-start.json')), true);
        $assistant = collect($flow['steps'])->firstWhere('id', 'assistant');
        $this->assertNotNull($assistant, 'the first start has an assistant step');
        $this->assertTrue(empty($assistant['variants']) || in_array('box', (array) $assistant['variants'], true), 'the box run of a new box shows it');

        // On the setup path the account step ("Your box is ready") leads on to "Meet your assistant".
        $this->assertSame('/setup/walk/S1.5', S1_4::nextAddress());

        // The owner of a box whose installer wrote the model into its settings file is answered at once.
        $owner = $this->person('owner@example.org', true);
        config(['assistant.endpoint' => 'http://installer-model.example.org/v1', 'assistant.model' => 'box-model', 'assistant.api_key' => self::NODE_SECRET]);
        $this->assertSame('model', $this->ask($owner)['mode']);
        $this->assertSame(['http://installer-model.example.org/v1/chat/completions', 'Bearer '.self::NODE_SECRET], $this->lastCall());

        // The owner saves the operator's key on the page in the same flow: the next person is answered on it at once.
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'assistant.api_key' => null]);
        $this->operatorKey($owner);
        $first = $this->person('first@example.org');
        $this->assertSame('model', $this->ask($first)['mode']);
        $this->assertSame('http://node-model.example.org/v1/chat/completions', $this->lastCall()[0]);
    }

    public function test_the_assistant_guides_setup_with_no_model(): void
    {
        $sam = $this->person('sam@example.org');
        $this->actingAs($sam);
        Http::fake();

        $this->assertTrue(SetupGuide::asks('help me set up'));
        $this->assertTrue(SetupGuide::asks('can you guide me through the setup please'));
        $this->assertFalse(SetupGuide::asks('set up a meeting with ana'));

        $reply = $this->ask($sam, 'Help me set up');
        $this->assertSame(['setup_guide', 'router'], [$reply['tool'], $reply['mode']]);
        $this->assertStringContainsString('Here is what is next in your setup.', $reply['text']);
        // The steps come from the Finish setting up list, with their titles and addresses.
        $open = app(SetupGuide::class)->open((string) $sam->id);
        $this->assertNotSame([], $open);
        $this->assertContains('S1.5', array_column($open, 'id'));
        $this->assertStringContainsString('1. '.$open[0]['title'].': '.$open[0]['href'], $reply['text']);
        $this->assertSame('Meet your assistant', app(SetupGuide::class)->title('S1.5'));
        Http::assertNothingSent();

        // A step the person finished leaves the list.
        app(NodeAssistant::class)->finishFirstStep((string) $sam->id);
        $this->assertNotContains('S1.5', array_column(app(SetupGuide::class)->open((string) $sam->id), 'id'));

        // A guest on a shared display gets no setup list.
        $guest = app(AssistantService::class)->reply((string) $sam->id, 'Help me set up', [], ['guest_household' => (string) Str::uuid()]);
        $this->assertNotSame('setup_guide', $guest['tool'] ?? null);
    }

    public function test_with_a_model_a_setup_question_carries_the_open_steps(): void
    {
        $op = $this->person('op@example.org', true);
        $this->operatorKey($op);
        $sam = $this->person('sam@example.org');
        $this->actingAs($sam);

        $this->assertSame('model', $this->ask($sam, 'What should I do next to finish my setup?')['mode']);
        $body = json_encode(Http::recorded()->last()[0]->data(), JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString("setup steps that are still open", $body);
        $this->assertStringContainsString('Meet your assistant (/setup/walk/S1.5)', $body);

        // A question about something else does not carry the list.
        $this->ask($sam);
        $this->assertStringNotContainsString('setup steps that are still open', json_encode(Http::recorded()->last()[0]->data()));
    }

    public function test_the_person_moves_to_their_own_key_and_to_a_community_key_later(): void
    {
        $op = $this->person('op@example.org', true);
        $this->operatorKey($op);
        $sam = $this->person('sam@example.org');

        // Day one: the operator's key.
        $this->ask($sam);
        $this->assertSame('http://node-model.example.org/v1/chat/completions', $this->lastCall()[0]);
        $this->assertSame('node', app(NodeAssistant::class)->statusFor((string) $sam->id)['source']);

        // Later the person adds their own key. It answers, and the node's daily number is no longer used.
        $own = (string) Str::uuid();
        DB::table('user_secrets')->insert(CredentialVault::seal('user', (string) $sam->id, $own, self::OWN_SECRET) + [
            'id' => $own, 'user_id' => $sam->id, 'name' => 'my key', 'provider' => 'model', 'hint' => SecretVault::hint(self::OWN_SECRET),
            'owner_type' => 'user', 'owner_id' => (string) $sam->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $sam->id, 'provider' => 'model',
            'config' => json_encode(['endpoint' => 'https://own.example.org/v1', 'model' => 'own-model']), 'secret_id' => $own, 'enabled' => true,
            'created_at' => now(), 'updated_at' => now()]);
        $used = app(NodeAssistant::class)->used((string) $sam->id);
        $this->ask($sam);
        $this->assertSame(['https://own.example.org/v1/chat/completions', 'Bearer '.self::OWN_SECRET], $this->lastCall());
        $this->assertSame('own', app(NodeAssistant::class)->statusFor((string) $sam->id)['source']);
        $this->assertSame($used, app(NodeAssistant::class)->used((string) $sam->id));

        // The community of this box shares a key (its operator issues a share), and the person puts it first.
        $cred = (string) Str::uuid();
        DB::table('user_secrets')->insert(CredentialVault::seal('user', (string) $op->id, $cred, self::SHARED_SECRET) + [
            'id' => $cred, 'user_id' => $op->id, 'name' => 'community key', 'provider' => 'model', 'hint' => SecretVault::hint(self::SHARED_SECRET),
            'owner_type' => 'user', 'owner_id' => (string) $op->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($op)->postJson('/assistant-keys/subkeys', ['credential_id' => $cred, 'as' => 'operator', 'email' => $sam->email, 'label' => 'Community model',
            'endpoint' => 'https://community.example.org/v1', 'model' => 'community-model', 'requests_per_day' => 50])->assertCreated();
        $this->actingAs($sam)->putJson('/assistant-keys/order', ['order' => ['subkey', 'own_key']])->assertOk();
        $this->ask($sam);
        $this->assertSame(['https://community.example.org/v1/chat/completions', 'Bearer '.self::SHARED_SECRET], $this->lastCall());
    }
}
