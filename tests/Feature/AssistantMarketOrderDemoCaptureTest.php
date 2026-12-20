<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Assistant\Approvals;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\Forms\FormTools;
use App\Services\Demo\DemoSessionService;
use App\Support\DemoMode;
use App\Support\InstanceClass;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\LivePgConnection;
use Tests\TestCase;

/**
 * Work row W-0910, the demo-mode part. POSTGRESQL ONLY: the capture of a demo session is the
 * PostgreSQL trigger cga_demo_capture, so this test runs on the live PostgreSQL connection
 * (LivePgConnection, the DemoSessionVoidTest posture) inside one transaction that is always rolled
 * back. It is skipped where PostgreSQL is not reachable.
 *
 * On a demo box, a market order placed by typed words through the assistant lands for real, its
 * row is captured against the demo session, and logout voids it, the same as an order from the
 * market page. The sqlite test of the same order by typed words is AssistantMarketOrderTest.
 */
#[Group('pgsql')]
class AssistantMarketOrderDemoCaptureTest extends TestCase
{
    use LivePgConnection;

    private const LIVE_CONNECTION = 'pgsql_assistant_market_demo';

    public function test_a_market_order_by_typed_words_on_a_demo_box_is_captured_and_voided_at_logout(): void
    {
        $this->onLivePg(function (): void {
            DB::table('instance_settings')->whereNull('deleted_at')->update(['instance_class' => InstanceClass::SCALE_DEMO]);
            InstanceClass::flush();
            config(['cga.demo_session_capture' => true]);
            $this->assertTrue(DemoMode::active(), 'the box reads as scale_demo inside the transaction');
            $this->session([]);

            $root = (string) DB::table('jurisdictions')->whereNull('parent_id')->whereNull('deleted_at')->value('id');
            $currency = (string) DB::table('currencies')->where('jurisdiction_id', $root)->whereNull('deleted_at')->value('id');
            $this->assertNotSame('', $currency, 'the world has a currency');

            [$seller, $buyer] = [User::factory()->create(), User::factory()->create()];
            $sellerAccount = $this->wallet($seller, $currency);
            $this->wallet($buyer, $currency);
            $listing = (string) Str::uuid();
            DB::table('marketplace_listings')->insert(['id' => $listing, 'seller_account_id' => $sellerAccount, 'kind' => 'good', 'title' => 'Garden bench '.Str::random(4),
                'quantity' => 5, 'price' => '12.50', 'currency_id' => $currency, 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);

            // Typed words: the card, then the approval on the screen, then the filing once.
            $m = new \ReflectionMethod(AssistantService::class, 'runTool');
            $asked = $m->invoke(app(AssistantService::class), (string) $buyer->id, FormTools::FILE_TOOL,
                ['form_id' => 'F-IND-022', 'values' => ['action' => 'order', 'listing_id' => $listing]], 'model');
            $this->assertSame('approval-pending', $asked['denied'], (string) $asked['text']);
            $id = (string) $asked['approval']['id'];
            $this->assertTrue(app(Approvals::class)->decide((string) $buyer->id, $id, true, 'screen'));
            $this->actingAs($buyer);
            $ran = (string) app(AssistantService::class)->runApproved((string) $buyer->id, $id);
            $this->assertStringContainsString('Filed: Marketplace Listing / Order', $ran);

            $order = DB::table('marketplace_orders')->where('listing_id', $listing)->first();
            $this->assertNotNull($order, 'the order landed for real');
            $demoId = app('session')->get(DemoMode::SESSION_KEY);
            $this->assertNotEmpty($demoId, 'the filing opened the demo session');
            $this->assertSame(1, (int) DB::table('demo_session_writes')->where('demo_session_id', $demoId)
                ->where('table_name', 'marketplace_orders')->where('op', 'INSERT')->count(), 'the order row is captured against the session');

            $r = app(DemoSessionService::class)->endCurrent('logout');
            $this->assertGreaterThanOrEqual(1, $r['reversed']);
            $this->assertNull(DB::table('marketplace_orders')->where('id', $order->id)->first(), 'logout voids the order (the table has no deleted_at, so the unreferenced row is removed)');
        });
    }

    private function wallet(User $u, string $currency): string
    {
        $account = (string) Str::uuid();
        DB::table('economic_accounts')->insert(['id' => $account, 'kind' => 'user', 'currency_id' => $currency, 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('economic_account_bindings')->insert(['id' => (string) Str::uuid(), 'account_id' => $account, 'owner_type' => 'users', 'owner_id' => $u->id, 'created_at' => now(), 'updated_at' => now()]);

        return $account;
    }

    private function onLivePg(callable $body): void
    {
        $conn = $this->livePg(self::LIVE_CONNECTION);
        $original = DB::getDefaultConnection();
        DB::setDefaultConnection(self::LIVE_CONNECTION);
        $conn->beginTransaction();

        try {
            $body();
        } finally {
            $conn->rollBack();
            DB::setDefaultConnection($original);
            InstanceClass::flush();
        }
    }
}
