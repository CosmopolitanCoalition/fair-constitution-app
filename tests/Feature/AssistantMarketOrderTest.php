<?php

namespace Tests\Feature;

use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\Assistant\Approvals;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\Forms\FormFields;
use App\Services\Assistant\Forms\FormTools;
use App\Services\AuditService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Work row W-0910: the typed and spoken paths of the market, the exchange and transfers.
 *
 * The five economy forms (F-IND-021 share trade, F-IND-022 market listing and order, F-IND-023
 * funds transfer, F-IND-024 asset registration, F-ORG-008 share issuance) have a field list. A
 * filing of any of them waits on a high risk card. A spoken yes alone decides nothing: the card
 * is approved on a screen, or it is read back in full first and then confirmed by a clear yes
 * (rulings flow-voice-only-acts and voice-real-civic-act, 2026-12-19).
 *
 * A confirmation by voice after the read-back is allowed also for these important acts. It files
 * once, and the record carries the voice mark.
 *
 * A market order is placed by typed words against the real handler and the real market service.
 * The order row is equal to the row the market page writes. Each of the five forms is filed by voice
 * after the read-back: an order and an asset registration land; a share trade, a transfer and a share
 * issuance reach their handler, which refuses on the facts of this fixture, and the refusal is the one
 * record with the voice mark.
 *
 * Runs on the sqlite fixture connection with tables made by hand, as OrgProceedingsTest does: the
 * economy migration holds PostgreSQL statements. Two parts are doubles: the audit append writes
 * one plain row, and every signed-in person holds R-01 (the handler asks for no other role).
 * The capture of a demo session is a PostgreSQL trigger. Its test is AssistantMarketOrderDemoCaptureTest.
 */
class AssistantMarketOrderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cga.demo_session_capture' => false]);
        foreach (['asset_transfers', 'assets', 'share_offers', 'organizations', 'marketplace_orders', 'marketplace_listings', 'economic_account_bindings', 'economic_accounts', 'currencies', 'jurisdictions', 'instance_settings', 'audit_log', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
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
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->string('map_mode')->nullable();
            $t->string('time_mode')->nullable();
            $t->integer('setup_step_completed')->default(0);
            $t->string('instance_class')->default('production');
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->uuid('mirror_of_server_id')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Test node', 'created_at' => now(), 'updated_at' => now()]);
        Schema::create('audit_log', function ($t) {
            $t->increments('seq');
            $t->uuid('id');
            $t->string('module');
            $t->string('event');
            $t->text('payload')->nullable();
            $t->string('ref')->nullable();
            $t->uuid('actor_user_id')->nullable();
            $t->boolean('rejected')->default(false);
            $t->text('blocked_reason')->nullable();
        });
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('parent_id')->nullable();
            $t->string('name');
            $t->softDeletesTz();
        });
        Schema::create('currencies', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('name');
            $t->string('code');
            $t->string('symbol')->nullable();
            $t->integer('precision')->default(2);
            $t->string('unit_kind')->default('abstract');
            $t->text('worth_basis')->nullable();
            $t->text('subdivisions')->nullable();
            $t->uuid('created_by_act_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('economic_accounts', function ($t) {
            $t->uuid('id')->primary();
            $t->string('kind')->default('user');
            $t->uuid('currency_id');
            $t->string('status')->default('open');
            $t->string('balance')->default('0');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('economic_account_bindings', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('account_id');
            $t->string('owner_type');
            $t->uuid('owner_id');
            $t->timestampsTz();
        });
        Schema::create('marketplace_listings', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('seller_account_id');
            $t->string('kind');
            $t->uuid('asset_id')->nullable();
            $t->string('title');
            $t->text('description')->nullable();
            $t->string('quantity')->default('1');
            $t->string('price');
            $t->uuid('currency_id');
            $t->string('status')->default('open');
            $t->timestampsTz();
        });
        Schema::create('marketplace_orders', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('listing_id');
            $t->uuid('buyer_account_id');
            $t->string('quantity');
            $t->string('price');
            $t->string('status')->default('placed');
            $t->timestampsTz();
        });

        // Work row W-0910: the tables the other economy forms read before they act or refuse.
        Schema::create('assets', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('owner_account_id');
            $t->string('kind', 16);
            $t->string('name', 160);
            $t->text('description')->nullable();
            $t->text('attributes')->nullable();
            $t->string('quantity')->default('1');
            $t->string('origin', 16)->default('crafted');
            $t->uuid('created_by_account_id')->nullable();
            $t->uuid('jurisdiction_id')->nullable();
            $t->string('status', 16)->default('held');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('asset_transfers', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('asset_id');
            $t->uuid('from_account_id')->nullable();
            $t->uuid('to_account_id');
            $t->string('quantity');
            $t->uuid('order_id')->nullable();
            $t->uuid('contract_id')->nullable();
            $t->timestampTz('created_at');
        });
        Schema::create('share_offers', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->string('status')->default('open');
            $t->timestampsTz();
        });
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });

        $this->app->instance(AuditService::class, new class extends AuditService
        {
            public function append(string $module, string $event, array $payload, ?string $ref = null, ?string $actorId = null, ?string $jurisdictionId = null, bool $rejected = false, ?string $blockedReason = null): AuditEntry
            {
                $id = (string) Str::uuid();
                $seq = DB::table('audit_log')->insertGetId(['id' => $id, 'module' => $module, 'event' => $event, 'payload' => json_encode($payload), 'ref' => $ref,
                    'actor_user_id' => $actorId, 'rejected' => $rejected, 'blocked_reason' => $blockedReason], 'seq');

                return (new AuditEntry)->forceFill(['seq' => $seq, 'id' => $id, 'module' => $module, 'event' => $event, 'rejected' => $rejected]);
            }
        });
        $this->app->bind(ResolvesRoles::class, fn () => new class implements ResolvesRoles
        {
            public function rolesFor(?User $user): array
            {
                return $user === null ? [] : ['R-01'];
            }
        });
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private string $currency;

    /** A person with a wallet in the currency of this world. */
    private function person(string $name): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => Str::lower($name).'-'.Str::lower(Str::random(6)).'@example.test',
            'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);
        $account = (string) Str::uuid();
        DB::table('economic_accounts')->insert(['id' => $account, 'kind' => 'user', 'currency_id' => $this->currency, 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('economic_account_bindings')->insert(['id' => (string) Str::uuid(), 'account_id' => $account, 'owner_type' => 'users', 'owner_id' => $id]);

        return User::query()->findOrFail($id);
    }

    /** A world with one currency and one open listing of a seller. Returns the listing id. */
    private function listing(): string
    {
        $world = (string) Str::uuid();
        $this->currency = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $world, 'name' => 'Earth']);
        DB::table('currencies')->insert(['id' => $this->currency, 'jurisdiction_id' => $world, 'name' => 'Credit', 'code' => 'CRD', 'created_at' => now(), 'updated_at' => now()]);
        $seller = $this->person('Sal');
        $listing = (string) Str::uuid();
        DB::table('marketplace_listings')->insert(['id' => $listing, 'seller_account_id' => DB::table('economic_account_bindings')->where('owner_id', $seller->id)->value('account_id'),
            'kind' => 'good', 'title' => 'Garden bench', 'quantity' => '5', 'price' => '12.50', 'currency_id' => $this->currency, 'status' => 'open',
            'created_at' => now(), 'updated_at' => now()]);

        return $listing;
    }

    /** One tool call of the assistant, through the one permission check. */
    private function tool(string $uid, array $values): array
    {
        $m = new \ReflectionMethod(AssistantService::class, 'runTool');

        return $m->invoke(app(AssistantService::class), $uid, FormTools::FILE_TOOL, ['form_id' => 'F-IND-022', 'values' => $values], 'model');
    }

    /** The order of one buyer, without the columns that differ by person and by time. */
    private function orderOf(User $buyer): ?array
    {
        $account = DB::table('economic_account_bindings')->where('owner_id', $buyer->id)->value('account_id');
        $row = DB::table('marketplace_orders')->where('buyer_account_id', $account)->first();
        if ($row === null) {
            return null;
        }
        $row = (array) $row;
        unset($row['id'], $row['buyer_account_id'], $row['created_at'], $row['updated_at']);

        return $row;
    }

    public function test_each_economy_form_has_a_field_list_and_no_refusal(): void
    {
        foreach (['F-IND-021', 'F-IND-022', 'F-IND-023', 'F-IND-024', 'F-ORG-008'] as $form) {
            $entry = FormFields::for($form);
            $this->assertNotNull($entry, $form);
            $this->assertNotSame([], $entry['fields'], $form);
            $this->assertNull(FormFields::refusal($form), $form);
        }
        // The market form asks in plain words, and it does not ask for the currency of this world.
        $fields = array_column(FormFields::for('F-IND-022')['fields'], null, 'name');
        $this->assertFalse((bool) $fields['currency_id']['required']);
        $this->assertSame('Listing you order from', $fields['listing_id']['label']);
    }

    public function test_a_market_order_by_typed_words_is_equal_to_the_order_of_the_page(): void
    {
        $listing = $this->listing();
        [$ann, $bo] = [$this->person('Ann'), $this->person('Bo')];

        // Typed words, one value at a time: without the listing the assistant asks for it and makes no card.
        $said = $this->tool($ann->id, ['action' => 'order']);
        $this->assertNull($said['denied']);
        $this->assertStringContainsString('- Listing you order from.', (string) $said['text']);
        $this->assertSame(0, DB::table('assistant_approvals')->count());

        // With the listing: a high risk card. A spoken yes alone decides nothing, and nothing is ordered.
        $asked = $this->tool($ann->id, ['action' => 'order', 'listing_id' => $listing]);
        $this->assertSame('approval-pending', $asked['denied'], (string) $asked['text']);
        $this->assertSame('high', $asked['approval']['risk']);
        $this->assertStringContainsString('Form: Marketplace Listing / Order (F-IND-022)', (string) $asked['approval']['detail']);
        $approvals = app(Approvals::class);
        $this->assertNull($approvals->spoken($ann->id, 'yes', 'key-one'));
        $this->assertSame(0, DB::table('marketplace_orders')->count());

        // The card is approved on a screen. The order is placed once.
        $id = (string) DB::table('assistant_approvals')->where('user_id', $ann->id)->where('status', 'pending')->value('id');
        $this->assertTrue($approvals->decide($ann->id, $id, true, 'screen'));
        $ran = (string) app(AssistantService::class)->runApproved($ann->id, $id);
        $this->assertStringContainsString('Filed: Marketplace Listing / Order', $ran);
        $this->assertNull(app(AssistantService::class)->runApproved($ann->id, $id));

        // The page: the same order by another buyer, through the route the market page posts to.
        $this->actingAs($bo)->post('/economy/market/'.$listing.'/order')->assertRedirect();

        $byAssistant = $this->orderOf($ann);
        $byPage = $this->orderOf($bo);
        $this->assertNotNull($byAssistant);
        $this->assertNotNull($byPage);
        $this->assertSame($byPage, $byAssistant, 'The order of the assistant is equal to the order of the page.');
        $this->assertSame([$listing, '1', 'placed'], [$byAssistant['listing_id'], (string) $byAssistant['quantity'], $byAssistant['status']]);
        $this->assertSame(12.5, (float) $byAssistant['price']);
        $this->assertSame(2, DB::table('marketplace_orders')->count());
        $this->assertSame(2, DB::table('audit_log')->where('ref', 'F-IND-022')->where('rejected', false)->count());
        // Nothing moved: the seller settles an order, and that is a second act.
        $this->assertSame('open', DB::table('marketplace_listings')->where('id', $listing)->value('status'));
    }

    public function test_the_seller_cannot_order_the_own_listing_through_the_assistant(): void
    {
        $listing = $this->listing();
        $sal = User::query()->where('name', 'Sal')->firstOrFail();
        $this->tool($sal->id, ['action' => 'order', 'listing_id' => $listing]);
        $id = (string) DB::table('assistant_approvals')->where('user_id', $sal->id)->where('status', 'pending')->value('id');
        $this->assertTrue(app(Approvals::class)->decide($sal->id, $id, true, 'screen'));
        $ran = (string) app(AssistantService::class)->runApproved($sal->id, $id);
        $this->assertStringContainsString('was refused.', $ran);
        $this->assertStringContainsString('You cannot buy your own listing.', $ran);
        $this->assertSame(0, DB::table('marketplace_orders')->count());
    }

    /** One filing of any form through the assistant tool. */
    private function form(string $uid, string $form, array $values): array
    {
        $m = new \ReflectionMethod(AssistantService::class, 'runTool');

        return $m->invoke(app(AssistantService::class), $uid, FormTools::FILE_TOOL, ['form_id' => $form, 'values' => $values], 'model');
    }

    /** The records of one form on the chain: [rejected, the mark of the confirmation]. */
    private function records(string $form): array
    {
        return DB::table('audit_log')->where('ref', $form)->orderBy('seq')->get()
            ->map(fn ($e) => [(bool) $e->rejected, json_decode((string) $e->payload, true)['_confirmed_by'] ?? null])->all();
    }

    /**
     * The voice gate of one card: a bare yes decides nothing, the read-back says the form and the plain
     * label, words that are not a clear yes and a yes of another key decide nothing, the clear yes of
     * the same key approves. Returns the approval id.
     */
    private function byVoice(User $u, string $formName, string $label): string
    {
        $approvals = app(Approvals::class);
        $id = (string) DB::table('assistant_approvals')->where('user_id', $u->id)->where('status', 'pending')->value('id');
        $this->assertSame('high', DB::table('assistant_approvals')->where('id', $id)->value('risk'));
        $this->assertNull($approvals->spoken($u->id, 'yes', 'key-one'), 'a yes before the read-back decides nothing');
        $read = (string) $approvals->spoken($u->id, 'approve', 'key-one');
        $this->assertStringContainsString('Form: '.$formName.'.', $read);
        $this->assertStringContainsString($label, $read);
        $this->assertStringEndsWith('Shall I do it?', $read);
        foreach ([['okay', 'key-one'], ['yes', 'key-two']] as [$words, $key]) {
            $this->assertNull($approvals->spoken($u->id, $words, $key));
        }
        $this->assertSame('pending', DB::table('assistant_approvals')->where('id', $id)->value('status'));
        $this->assertSame('Approved.', $approvals->spoken($u->id, 'Yes.', 'key-one'));

        return $id;
    }

    public function test_a_market_order_by_voice_after_the_read_back_files_once_with_the_voice_mark(): void
    {
        // Rulings flow-voice-only-acts and voice-real-civic-act (2026-12-19): a yes after the read-back confirms an important act.
        $listing = $this->listing();
        $ann = $this->person('Ann');
        $this->tool($ann->id, ['action' => 'order', 'listing_id' => $listing]);
        $id = $this->byVoice($ann, 'Marketplace Listing / Order', 'Listing you order from');
        $this->assertSame(0, DB::table('marketplace_orders')->count(), 'the approval itself orders nothing');
        $ran = (string) app(AssistantService::class)->runApproved($ann->id, $id);
        $this->assertStringContainsString('Filed: Marketplace Listing / Order', $ran);
        $this->assertNull(app(AssistantService::class)->runApproved($ann->id, $id));
        $this->assertSame([$listing, 'placed'], [(string) $this->orderOf($ann)['listing_id'], $this->orderOf($ann)['status']]);
        $this->assertSame(1, DB::table('marketplace_orders')->count());
        $this->assertSame([[false, 'voice']], $this->records('F-IND-022'));
    }

    public function test_an_asset_registration_by_voice_files_once_with_the_voice_mark(): void
    {
        $this->listing();
        $ann = $this->person('Ann');
        $asked = $this->form($ann->id, 'F-IND-024', ['name' => 'Oak table', 'kind' => 'physical']);
        $this->assertSame('approval-pending', $asked['denied'], (string) $asked['text']);
        $this->assertStringContainsString('Name of the thing you register: Oak table', (string) $asked['approval']['detail']);
        $id = $this->byVoice($ann, 'Asset Registration / Transfer', 'Name of the thing you register');
        $ran = (string) app(AssistantService::class)->runApproved($ann->id, $id);
        $this->assertStringContainsString('Filed: Asset Registration', $ran);
        $this->assertNull(app(AssistantService::class)->runApproved($ann->id, $id));
        $account = DB::table('economic_account_bindings')->where('owner_id', $ann->id)->value('account_id');
        $this->assertSame([['Oak table', $account, 'physical']], DB::table('assets')->get()->map(fn ($a) => [$a->name, $a->owner_account_id, $a->kind])->all());
        $this->assertSame(1, DB::table('asset_transfers')->count());
        $this->assertSame([[false, 'voice']], $this->records('F-IND-024'));
    }

    public function test_a_share_trade_a_transfer_and_a_share_issuance_by_voice_reach_the_handler_once_with_the_voice_mark(): void
    {
        // The handler of each form decides. Here each refuses on the facts (no such offer, no money in the wallet, no role of
        // the organization's agent), and the refusal is the record: one entry, with the mark that the yes was spoken after the read-back.
        $this->listing();
        [$ann, $bo] = [$this->person('Ann'), $this->person('Bo')];
        $boAccount = (string) DB::table('economic_account_bindings')->where('owner_id', $bo->id)->value('account_id');
        $cases = [
            'F-IND-021' => ['Share Trade', ['action' => 'buy_shares', 'offer_id' => (string) Str::uuid()], 'Offer you buy from or cancel', 'Unknown share offer.'],
            'F-IND-023' => ['Funds Transfer', ['to_account_id' => $boAccount, 'amount' => '5'], 'Account you send to', 'Insufficient balance'],
            'F-ORG-008' => ['Organization Market Participation', ['action' => 'issue_shares', 'organization_id' => (string) Str::uuid(), 'holder_type' => 'users', 'holder_id' => (string) $ann->id, 'units' => '10'],
                'Organization that issues the shares', 'requires role R-23 or R-31'],
        ];
        foreach ($cases as $form => [$name, $values, $label, $why]) {
            $asked = $this->form($ann->id, $form, $values);
            $this->assertSame('approval-pending', $asked['denied'], $form.': '.$asked['text']);
            $this->assertSame('high', $asked['approval']['risk'], $form);
            $id = $this->byVoice($ann, $name, $label);
            $ran = (string) app(AssistantService::class)->runApproved($ann->id, $id);
            $this->assertStringContainsString('was refused.', $ran, $form);
            $this->assertStringContainsString($why, $ran, $form);
            $this->assertNull(app(AssistantService::class)->runApproved($ann->id, $id), $form.' runs once');
            $this->assertSame([[true, 'voice']], $this->records($form), $form);
        }
        $this->assertSame('0', (string) DB::table('economic_accounts')->where('id', $boAccount)->value('balance'), 'no money moved');
    }

    public function test_a_spoken_no_files_none_of_the_economy_forms(): void
    {
        $listing = $this->listing();
        $ann = $this->person('Ann');
        $this->tool($ann->id, ['action' => 'order', 'listing_id' => $listing]);
        $approvals = app(Approvals::class);
        $approvals->spoken($ann->id, 'approve', 'key-one');
        $this->assertNotNull($approvals->spoken($ann->id, 'no', 'key-one'));
        $this->assertSame('rejected', DB::table('assistant_approvals')->value('status'));
        $this->assertNull(app(AssistantService::class)->runApproved($ann->id, (string) DB::table('assistant_approvals')->value('id')));
        $this->assertSame(0, DB::table('marketplace_orders')->count());
        $this->assertSame([], $this->records('F-IND-022'));
    }
}
