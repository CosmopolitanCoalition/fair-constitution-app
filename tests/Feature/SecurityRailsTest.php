<?php

namespace Tests\Feature;

use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\Assistant\AssistantAccess;
use App\Services\AuditService;
use App\Services\Credentials\CredentialAccess;
use App\Services\Display\ScreenGuard;
use App\Services\Monitoring\MonitorSources;
use App\Services\Organizations\OrgDelegationService;
use App\Services\Sharing\Audience;
use App\Support\ApiKeys;
use App\Support\LockedArea;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * W-0656 - every permission rail of the node, as a data table, and one refused attempt for each.
 *
 * RAILS is the list of rails: its name, the class that decides, what it guards, the test below that
 * makes the attempt, the attempt, the refusal and where the refusal is recorded. OPEN_WRITES is the
 * short list of routes that change data and are open by design. The sweep test reads the route
 * table and fails for any other write route that has no sign-in, signature or secret check.
 * scripts/ops/security_rails_doc.py writes both lists into docs/operations/SECURITY_RUN.md, and a
 * test here checks that the document still matches this file.
 * Runs on the sqlite fixture connection with hand-made tables. Nothing here leaves the machine.
 */
class SecurityRailsTest extends TestCase
{
    /**
     * The rails. Values are plain text: no apostrophe, no vertical bar, so the document script reads them as written.
     *
     * @var list<array{rail: string, decides: string, guards: string, test: string, attempt: string, refusal: string, records: string}>
     */
    public const RAILS = [
        ['rail' => 'Roles', 'decides' => 'App\Http\Middleware\EnsureRole over App\Services\RoleService (ResolvesRoles)', 'guards' => 'route middleware role:R-xx; no route uses it today, the engine reads the same derived roles', 'test' => 'test_role_rail_refuses_a_person_without_the_role', 'attempt' => 'a signed-in person without R-09 posts to a route that needs R-09', 'refusal' => '403', 'records' => 'nothing'],
        ['rail' => 'Node kits', 'decides' => 'App\Services\Node\NodeKits via App\Http\Middleware\EnforceNodeKits', 'guards' => 'every path of a kit, for example POST /household', 'test' => 'test_kit_rail_refuses_a_page_of_a_kit_that_is_off', 'attempt' => 'a signed-in person makes a household while the household kit is off', 'refusal' => '403 with kit household', 'records' => 'nothing'],
        ['rail' => 'Audience rings', 'decides' => 'App\Services\Sharing\Audience::may and ::set', 'guards' => 'PUT /settings/audience/item and every shared read (notes, calendars, contacts, files)', 'test' => 'test_audience_rail_refuses_a_person_who_is_not_the_owner', 'attempt' => 'a person opens the note of another person to the public', 'refusal' => '422 and may() stays false', 'records' => 'nothing; item_audiences stays empty'],
        ['rail' => 'Credential grants', 'decides' => 'App\Services\Credentials\CredentialAccess::mayUse and ::open', 'guards' => 'every use of a stored credential; the /connections/secrets routes', 'test' => 'test_credential_rail_refuses_and_records_a_use_without_a_grant', 'attempt' => 'a person without a grant opens and deletes the credential of another person', 'refusal' => 'open() returns null; the delete answers 404', 'records' => 'credential_uses row with outcome refused'],
        ['rail' => 'Organization staff tasks', 'decides' => 'App\Services\Organizations\OrgDelegationService::mayPerform', 'guards' => 'share issue, hiring, organization credentials, broadcasts and household acts of an organization', 'test' => 'test_org_task_rail_refuses_a_person_without_a_grant', 'attempt' => 'a person who is not the agent and holds no grant asks for the shares task', 'refusal' => 'false', 'records' => 'nothing'],
        ['rail' => 'Household acts', 'decides' => 'App\Services\Household\HouseholdKit::refusal and ::gate', 'guards' => 'invite, remove, roles, rename, toolkit, preset and rules of a household', 'test' => 'test_household_rail_refuses_a_person_who_is_not_a_member', 'attempt' => 'a person who is not a member invites someone into the household', 'refusal' => '422 with the head-only sentence', 'records' => 'nothing'],
        ['rail' => 'Locked folder', 'decides' => 'App\Support\LockedArea (checkPin, exclude, hides) and LockedAreaController::unlock', 'guards' => 'POST /locked-area/unlock; every list and read of a locked item; readers with no session such as the assistant and API keys', 'test' => 'test_locked_folder_refuses_a_wrong_pin_and_keeps_a_reader_without_a_session_out', 'attempt' => 'a wrong PIN on the owner session, then a read with no session', 'refusal' => '422; the locked note stays out of the list and out of a read with no session', 'records' => 'locked_area_pins.failed counts the wrong try; blocked_until is set after too many'],
        ['rail' => 'Assistant tools', 'decides' => 'App\Services\Assistant\AssistantAccess::call', 'guards' => 'every tool call of the assistant (AssistantService::runTool) and every store it reads', 'test' => 'test_assistant_rail_refuses_and_records_a_tool_of_a_role_not_held', 'attempt' => 'a person with no organization role calls my_organizations', 'refusal' => 'allowed false, reason role-not-held', 'records' => 'assistant_refusals row'],
        ['rail' => 'Operator gate (is_operator)', 'decides' => 'is_operator checks in the handlers and App\Support\DisplaySession::operator', 'guards' => 'POST /node/kits and every operator write of the setup, map and node pages', 'test' => 'test_operator_gate_refuses_a_person_who_is_not_the_operator', 'attempt' => 'a signed-in person who is not the operator switches a kit off', 'refusal' => '403', 'records' => 'nothing'],
        ['rail' => 'Operator guard (auth:operator)', 'decides' => 'App\Auth\NodeOperatorGuard with App\Services\Identity\NodeOperators: the person signed in at /login and the node operator permission of that person', 'guards' => 'the operator plane, for example POST /api/simworld/halt', 'test' => 'test_operator_guard_refuses_a_person_without_the_permission', 'attempt' => 'a signed-in person without the node operator permission halts the simulation; then a guest; then an operator at a display that a short PIN opened', 'refusal' => '403 for the person and for the PIN display; 401 for the guest', 'records' => 'nothing'],
        ['rail' => 'Display guest mode', 'decides' => 'App\Http\Middleware\ScopeSharedDisplay with App\Support\DisplaySession', 'guards' => 'every address except the picker and the guest pages, while a display is in guest mode or locked', 'test' => 'test_display_guest_mode_refuses_a_write', 'attempt' => 'a guest on a shared display saves a note', 'refusal' => '403', 'records' => 'nothing'],
        ['rail' => 'Screen takeover', 'decides' => 'App\Services\Display\ScreenGuard::mayTakeScreen', 'guards' => 'the notifier before it shows a notice in full screen', 'test' => 'test_screen_guard_refuses_a_notice_below_top_priority', 'attempt' => 'a notice of normal priority asks to take the screen', 'refusal' => 'false', 'records' => 'nothing'],
        ['rail' => 'Box service secret (stream server)', 'decides' => 'App\Http\Controllers\Broadcast\StreamServerController (X-Broadcast-Secret)', 'guards' => 'GET /internal/broadcast/jobs, POST /internal/broadcast/auth and POST /internal/broadcast/arrival', 'test' => 'test_stream_server_secret_refuses_a_wrong_secret', 'attempt' => 'a caller with a wrong secret asks for the jobs, for a relay sign-in and says that a stream arrives', 'refusal' => '403 and 401', 'records' => 'nothing'],
        ['rail' => 'Box service secret (device control)', 'decides' => 'device-control/device_control.py H._auth (X-Device-Token)', 'guards' => 'every call to the device-control service on the box', 'test' => 'device-control/test_removable.py test_a_call_without_the_token_is_refused', 'attempt' => 'a call with no token and with a wrong token', 'refusal' => '401', 'records' => 'nothing; the answer waits half a second'],
        ['rail' => 'Monitor push secret', 'decides' => 'App\Services\Monitoring\MonitorSources::pushAllowed', 'guards' => 'POST /api/v1/monitor/{source}/push', 'test' => 'test_monitor_push_refuses_a_wrong_secret', 'attempt' => 'a push with a wrong secret', 'refusal' => '404, the same answer as an unknown source', 'records' => 'nothing'],
        ['rail' => 'Owner-only pages', 'decides' => 'is_operator in BackupsController; App\Services\Admin\AdminCommands::mayUse for the change lab and the admin commands', 'guards' => 'POST /node/backups/check and the /node/lab/changes writes', 'test' => 'test_owner_only_pages_refuse_a_person_who_is_not_the_owner', 'attempt' => 'a signed-in person who is not the owner starts a backup check and switches the change lab on', 'refusal' => '403; no job is queued', 'records' => 'nothing'],
        ['rail' => 'Peer signature', 'decides' => 'App\Http\Middleware\VerifyPeerSignature', 'guards' => 'every /api/federation write, for example POST /api/federation/join-link', 'test' => 'test_peer_signature_refuses_and_records_a_forged_message', 'attempt' => 'a known peer sends a message with a forged signature', 'refusal' => '401', 'records' => 'audit chain entry peer.signature_rejected (rejected)'],
        ['rail' => 'API key scope', 'decides' => 'App\Http\Middleware\AuthenticateApiKey', 'guards' => 'every /api/v1 route, for example PATCH /api/v1/notes/{id}', 'test' => 'test_api_key_scope_refuses_a_write_with_a_read_key', 'attempt' => 'a key with notes:read only changes a note', 'refusal' => '403', 'records' => 'nothing'],
        ['rail' => 'District map editor', 'decides' => 'App\Http\Middleware\EnsureMapEditor', 'guards' => 'the district map writes under /api/legislatures/{legislature_id}', 'test' => 'test_map_editor_rail_refuses_a_person_off_the_board', 'attempt' => 'a signed-in person who is not the operator and holds no board seat makes a map', 'refusal' => '403', 'records' => 'nothing'],
        ['rail' => 'Row owner', 'decides' => 'the own() and owned() loaders of each controller', 'guards' => 'every route that takes the id of a row, for example PATCH /workspace/api/notes/{id}', 'test' => 'test_row_owner_rail_refuses_the_id_of_another_person_row', 'attempt' => 'one person changes and deletes the note of another person by its id', 'refusal' => '404', 'records' => 'nothing'],
    ];

    /**
     * Routes that change data with no sign-in, signature or secret middleware, and why each is open.
     * Each one checks its own token, run id or state in the handler, or is a public form by design.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const OPEN_WRITES = [
        'register' => ['sign-in', 'registration; the node setting decides if it is open'],
        'login' => ['sign-in', 'password sign-in, throttled'],
        'phone-step/{link}' => ['sign-in', 'the one step a phone does for the screen (W-1108); the 48 character link lasts ten minutes and works one time, throttled'],
        'phone-step/leave' => ['sign-in', 'ends the one step of this phone; only a session that holds a phone step is signed out'],
        'login/verify' => ['sign-in', 'the second factor step after a right password'],
        'login/passkey/options' => ['sign-in', 'passkey challenge'],
        'login/passkey' => ['sign-in', 'passkey sign-in'],
        'reset/{token}' => ['sign-in', 'reset link; the 48 character token is the guard'],
        'forgot' => ['sign-in', 'asks for a reset link by mail; the same answer for every address, limited per address and per sender'],
        'internal/mail/check' => ['inbound hook', 'the mail container asks about a recipient; the shared secret is checked in the controller'],
        'internal/mail/inbound' => ['inbound hook', 'the mail container hands a message over; the shared secret is checked in the controller'],
        'dev/login-as' => ['sign-in', 'local dev only; DevToolsEnabled; never registered outside the local environment'],
        'api/setup/mode' => ['first run', 'the first question of an empty node; settles once, atomically'],
        'api/setup/bootstrap/migrate' => ['first run', 'open before the founder exists; after that the handler needs the operator'],
        'api/setup/bootstrap/create-founder' => ['first run', 'refused once any account exists'],
        'api/setup/personal/purpose' => ['first run', 'retired; answers 410 and writes nothing'],
        'api/setup/personal/owner' => ['first run', 'retired; answers 410 and writes nothing'],
        'api/setup/step/{step}' => ['first run', 'the one save address of the setup flow; before any account exists only the first visitor answers, after that the step list filter and the step handler decide who answers each step'],
        'api/setup/wizard/step1/detect' => ['first run', 'reads counts only; writes nothing'],
        'site/{slug}/forms/{block}' => ['public form', 'a visitor sends the form of a published site; the site and the block are looked up, the fields come from the block, throttled per sender'],
        'api/setup/people/email-known' => ['public form', 'the sign-up form asks if an email has an account; answers nothing while this visitor may not sign up; throttled; writes nothing'],
        'api/flows/{flow}/answer' => ['first run', 'a guided flow (FlowController): the holder comes from the session; a guest only for a flow held by the box (the first start) while the box has no account, and only from the one device that holds the run (BoxClaim); the handler refuses everyone else'],
        'api/flows/{flow}/position' => ['first run', 'a guided flow (FlowController): the holder comes from the session; a guest only for a flow held by the box (the first start) while the box has no account, and only from the one device that holds the run (BoxClaim); the handler refuses everyone else'],
        'api/flows/{flow}/next' => ['first run', 'a guided flow (FlowController): the holder comes from the session; a guest only for a flow held by the box (the first start) while the box has no account, and only from the one device that holds the run (BoxClaim); the handler refuses everyone else'],
        'api/flows/{flow}/back' => ['first run', 'a guided flow (FlowController): the holder comes from the session; a guest only for a flow held by the box (the first start) while the box has no account, and only from the one device that holds the run (BoxClaim); the handler refuses everyone else'],
        'api/flows/{flow}/restart' => ['first run', 'a guided flow (FlowController): the holder comes from the session; a guest only for a flow held by the box (the first start) while the box has no account, and only from the one device that holds the run (BoxClaim); the handler refuses everyone else'],
        'api/flows/{flow}/finish' => ['first run', 'a guided flow (FlowController): the holder comes from the session; a guest only for a flow held by the box (the first start) while the box has no account, and only from the one device that holds the run (BoxClaim); the handler refuses everyone else'],
        'api/flows/{flow}/acts/{step}' => ['first run', 'a guided flow (FlowController): the holder comes from the session; a guest only for a flow held by the box (the first start) while the box has no account, and only from the one device that holds the run (BoxClaim); the handler refuses everyone else'],
        'api/flows/{flow}/handover' => ['first run', 'a guided flow (FlowController): a guest only for a flow held by the box (the first start) while the box has no account; only a device on the home network that has or may take the run gets a code (BoxClaim::offer)'],
        'api/flows/{flow}/handover/take' => ['first run', 'a guided flow (FlowController): a guest only for a flow held by the box (the first start) while the box has no account; only a device on the home network with the short-lived, single-use code (BoxClaim::takeOver); throttled'],
        'api/flows/{flow}/handover/back' => ['first run', 'a guided flow (FlowController): a guest only for a flow held by the box (the first start) while the box has no account; only the screen that offered the run, by its token (BoxClaim::goOnHere)'],
        'api/box-control/remote-login' => ['first run', 'before any account, only the device on the home network that runs the first start (StartPointAccess::local, BoxClaim); after that, only the signed-in node operator (BoxControlController); throttled'],
        'api/box-control/listen' => ['first run', 'opens the door for a login without a password, for 150 seconds; before any account, only the device on the home network that runs the first start (StartPointAccess::local, BoxClaim); after that, only the signed-in node operator (BoxControlController); throttled'],
        'api/box-control/let-in' => ['first run', 'the yes or no to a computer that asks for the login; before any account, only the device on the home network that runs the first start (StartPointAccess::local, BoxClaim); after that, only the signed-in node operator (BoxControlController); throttled'],
        'api/box-control/knock' => ['first run', 'a computer on the home network hands over its public key and asks (StartPointAccess::local); only while the box screen listens; nothing opens before the owner says yes on that screen; throttled'],
        'api/box-control/level' => ['the box itself', 'the volume of the box; only a signed-in person on the home network (StartPointAccess::local in BoxControlController), throttled'],
        'api/box-control/mic' => ['the box itself', 'mutes or opens the microphone; only a signed-in person at the screen of the box itself (BoxControl::ownScreen), throttled'],
        'api/box-control/power' => ['the box itself', 'sleep, restart or shut down; only on the home network (StartPointAccess::local) and only for a short time after a real press of the power key of a remote on the box, throttled'],
        'api/box-control/sound' => ['first run', 'before any account, only the device on the home network that runs the first start (StartPointAccess::local, BoxClaim); after that, only the signed-in node operator (BoxControlController); throttled'],
        'api/flows/{flow}/speak' => ['first run', 'a guided flow (FlowController): the holder comes from the session; a guest only for a flow held by the box (the first start) while the box has no account, and only from the one device that holds the run (BoxClaim); the handler refuses everyone else'],
        'first-start/start-point/find' => ['first run', 'the start point of the first start (StartPointAccess): only the first visitor of a box with no account, from the home network, or the signed-in owner'],
        'first-start/start-point/join' => ['first run', 'the start point of the first start (StartPointAccess): only the first visitor of a box with no account, from the home network, or the signed-in owner'],
        'first-start/start-point/join/{id}/confirm' => ['first run', 'the start point of the first start (StartPointAccess): only the first visitor of a box with no account, from the home network, or the signed-in owner'],
        'first-start/start-point/join/{id}/cancel' => ['first run', 'the start point of the first start (StartPointAccess): only the first visitor of a box with no account, from the home network, or the signed-in owner'],
        'first-start/start-point/backups/upload' => ['first run', 'the start point of the first start (StartPointAccess): only the first visitor of a box with no account, from the home network, or the signed-in owner'],
        'first-start/start-point/restore' => ['first run', 'the start point of the first start (StartPointAccess): only the first visitor of a box with no account, from the home network, or the signed-in owner'],
        'first-start/who/state' => ['first run', 'the first start step who and where (WhoWhereController): the first visitor of a box with no account, or a signed-in person'],
        'first-start/who' => ['first run', 'the first start step who and where (WhoWhereController): the first visitor of a box with no account, or a signed-in person; who only while the box has no owner'],
        'first-start/where/search' => ['first run', 'the first start step who and where (WhoWhereController): the first visitor of a box with no account, or a signed-in person'],
        'first-start/where/locate' => ['first run', 'the first start step who and where (WhoWhereController): the first visitor of a box with no account, or a signed-in person'],
        'i/{token}/guest' => ['guest call', 'a guest with no account joins one call; the guest call link is the guard'],
        'guest-call/walk-in/{kind}/{id}' => ['guest call', 'a guest with no account joins a public meeting; refused unless the owner turned walk-in guests on'],
        'guest-call/token' => ['guest call', 'the call pass of the guest seat in this session; no seat, no pass'],
        'guest-call/hand' => ['guest call', 'the guest seat in this session raises or lowers its hand; no seat, refused'],
        'guest-call/message' => ['guest call', 'the guest seat in this session writes in the call chat; no seat, refused'],
        'guest-call/leave' => ['guest call', 'the guest seat in this session leaves the call'],
        'locale' => ['public form', 'the language of a guest session; writes the session only'],
        'articles/{slug}/mail' => ['public form', 'asks for article mail; a confirm mail is sent first'],
        'article-mail/{reader}/confirm' => ['public form', 'confirms article mail from the link in the mail'],
        'pay/{button}/checkout' => ['public form', 'a public pay button'],
        'receipt-check' => ['public form', 'checks a ballot receipt; reads only'],
        'pair/enter' => ['public form', 'a new screen collects its approved pairing; the poll token is the guard'],
        'api/v1/devices/pair' => ['public form', 'a new device asks for a pairing code; a person approves it'],
        'api/v1/devices/pair/poll' => ['public form', 'the device polls with its own secret'],
        'api/legislatures/{legislature_id}/population-probe' => ['read by POST', 'a read-only probe of the draw tool'],
        'api/legislatures/{legislature_id}/subdivisions/remainder' => ['read by POST', 'a read-only probe of the draw tool'],
        'api/legislatures/{legislature_id}/split-probe' => ['read by POST', 'a read-only probe of the draw tool'],
        'api/legislatures/{legislature_id}/autoseed-lines/preview' => ['read by POST', 'a read-only preview of the draw tool'],
        'api/legislatures/{legislature_id}/split-balance' => ['read by POST', 'a read-only balance of a drawn line'],
        'pay/notice/{token}' => ['inbound hook', 'payment notice; the 48 character token names the account'],
        'hooks/routines/{secret}' => ['inbound hook', 'routine hook; the 48 character secret is the guard'],
        'api/v1/outside/hook/{token}' => ['inbound hook', 'telephone provider text; token and provider signature'],
        'api/v1/outside/twilio/{token}/{event}/{call?}' => ['inbound hook', 'Twilio; token and X-Twilio-Signature'],
        'api/v1/outside/phone-stream/{call}/turn' => ['inbound hook', 'the stream bridge of this box posts the sound of a call; the one-call mark in the header is the guard'],
        'api/v1/outside/phone-stream/{call}/room' => ['inbound hook', 'the stream bridge of this box brings a caller into a call and asks if the caller may stay (W-1118); the one-call mark in the header is the guard'],
        'api/v1/monitor/{source}/push' => ['inbound hook', 'monitor push; the secret of the source is the guard'],
        'signing/webhook' => ['inbound hook', 'DocuSeal says that a signer did something; the shared secret is checked in the controller, and the state is read from DocuSeal again'],
        'internal/broadcast/arrival' => ['inbound hook', 'the stream server; the shared secret (X-Broadcast-Secret), checked in the handler'],
        'internal/broadcast/auth' => ['inbound hook', 'the stream server; the shared secret or a push token'],
        'api/etl/geodata/pump-kick' => ['inbound hook', 'the geodata worker; only an active run id advances the pump'],
        'api/etl/geodata/chain-kick' => ['inbound hook', 'the geodata supervisor; a bounded, idempotent kick of a scheduled command'],
        'ap/inbox' => ['inbound hook', 'the open social protocol (SocialInbox); the message counts only with the fresh signature of the account it names, checked before anything changes; throttled'],
        'ap/profiles/{profile}/inbox' => ['inbound hook', 'the open social protocol (SocialInbox); the message counts only with the fresh signature of the account it names, checked before anything changes; throttled'],
        'oauth/token' => ['inbound hook', 'OIDC token; client secret and PKCE'],
        'oauth/userinfo' => ['inbound hook', 'OIDC userinfo; the bearer access token'],
        'storage/{path}' => ['framework', 'the file address of the local disk (serve on); the framework takes a write only with a signed, timed address'],
    ];

    /** URI starts of a package with its own guard: Horizon checks its viewHorizon gate in its own controllers. */
    public const OPEN_PREFIXES = ['horizon/'];

    private const WORKSPACE = '2026_11_02_120000_create_personal_workspace_tables';

    private const NOTES = '2026_12_03_120000_create_personal_notes_table';

    private const HOUSEHOLDS = '2026_12_13_120000_create_households';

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
        // A box with no application key still runs these tests: the session cookie needs one.
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
    }

    // ── The lists ────────────────────────────────────────────────────────────

    public function test_every_rail_names_a_test_that_exists(): void
    {
        $this->assertGreaterThanOrEqual(12, count(self::RAILS));
        foreach (self::RAILS as $rail) {
            foreach (['rail', 'decides', 'guards', 'test', 'attempt', 'refusal', 'records'] as $key) {
                $this->assertNotSame('', trim((string) ($rail[$key] ?? '')), "{$rail['rail']}: {$key} is empty.");
                $this->assertStringNotContainsString('|', (string) $rail[$key]);
                $this->assertStringNotContainsString("'", (string) $rail[$key]);
            }
            if (str_starts_with($rail['test'], 'test_')) {
                $this->assertTrue(method_exists($this, $rail['test']), "{$rail['rail']}: no test named {$rail['test']}.");
            } else {
                // A rail outside PHP names its own test file.
                $this->assertFileExists(base_path(strtok($rail['test'], ' ')));
            }
        }
    }

    /** The document lists every rail and every open write route as this file does. */
    public function test_the_security_run_document_matches_the_data_table(): void
    {
        $doc = (string) file_get_contents(base_path('docs/operations/SECURITY_RUN.md'));
        $this->assertStringContainsString('## Permission rails', $doc);
        foreach (self::RAILS as $r) {
            $row = '| '.implode(' | ', [$r['rail'], $r['decides'], $r['guards'], $r['test'], $r['attempt'], $r['refusal'], $r['records']]).' | ';
            $this->assertStringContainsString($row, $doc, "The document is out of date for rail {$r['rail']}. Run python scripts/ops/security_rails_doc.py.");
        }
        foreach (self::OPEN_WRITES as $uri => [$group, $reason]) {
            $this->assertStringContainsString('| /'.$uri.' | '.$group.' | '.$reason.' |', $doc, "The document is out of date for /{$uri}. Run python scripts/ops/security_rails_doc.py.");
        }
    }

    /**
     * Every route that changes data has a sign-in, a signature or secret check, or a reason in OPEN_WRITES.
     * The route's own and group middleware are read; a check that lives only in the handler does not count.
     */
    public function test_every_write_route_has_a_guard_or_a_reason(): void
    {
        $open = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $writes = array_values(array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']));
            if ($writes === []) {
                continue;
            }
            $middleware = array_values(array_diff(array_filter($route->middleware(), 'is_string'), array_filter($route->excludedMiddleware(), 'is_string')));
            if (self::guardOf($middleware) !== null) {
                continue;
            }
            $uri = $route->uri();
            if (isset(self::OPEN_WRITES[$uri])) {
                continue;
            }
            foreach (self::OPEN_PREFIXES as $prefix) {
                if (str_starts_with($uri, $prefix)) {
                    continue 2;
                }
            }
            $open[] = implode('|', $writes).' /'.$uri;
        }
        sort($open);
        $this->assertSame([], $open, "These routes change data and have no sign-in, signature or secret check.\nGuard each one by the rail that owns it, or add it to OPEN_WRITES with its reason.");
    }

    /** The name of the guard among this middleware, or null when there is none. */
    private static function guardOf(array $middleware): ?string
    {
        foreach ($middleware as $m) {
            $name = explode(':', $m, 2)[0];
            if ($name === 'auth' || $name === \Illuminate\Auth\Middleware\Authenticate::class) {
                return 'sign-in';
            }
            if (in_array($name, ['federation.signed', \App\Http\Middleware\VerifyPeerSignature::class], true)) {
                return 'peer signature';
            }
            if (in_array($name, ['matrix.appservice', \App\Http\Middleware\VerifyMatrixAppService::class], true)) {
                return 'appservice token';
            }
            if (in_array($name, ['api.key', \App\Http\Middleware\AuthenticateApiKey::class], true)) {
                return 'API key';
            }
            if (in_array($name, ['map.editor', \App\Http\Middleware\EnsureMapEditor::class], true)) {
                return 'map editor';
            }
            if (in_array($name, ['role', \App\Http\Middleware\EnsureRole::class], true)) {
                return 'role';
            }
            if ($name === \App\Http\Middleware\AuthenticateDavPassword::class) {
                return 'app password';
            }
            if ($name === \App\Http\Middleware\ProveDeviceLevel::class) {
                return 'device proof';
            }
            if ($name === 'signed') {
                return 'signed address';
            }
        }

        return null;
    }

    // ── One refused attempt for each rail ───────────────────────────────────

    public function test_role_rail_refuses_a_person_without_the_role(): void
    {
        $this->rolesAre(['R-01']);
        Route::middleware(['web', 'auth', 'role:R-09'])->post('/srl-role-probe', fn () => response()->json(['ok' => true]));
        $u = $this->person('rosa@example.test');

        $this->actingAs($u)->postJson('/srl-role-probe')->assertForbidden();

        // The same person with the role passes, so the refusal came from the role.
        $this->rolesAre(['R-01', 'R-09']);
        $this->actingAs($u)->postJson('/srl-role-probe')->assertOk()->assertJsonPath('ok', true);
    }

    public function test_kit_rail_refuses_a_page_of_a_kit_that_is_off(): void
    {
        $this->migrate(self::WORKSPACE, '2026_11_04_200000_create_node_choices_table', self::NOTES, self::HOUSEHOLDS);
        $this->settings(['hosted_node_types' => json_encode(['individual']), 'setup_completed_at' => now()]);
        $u = $this->person('kim@example.test');

        $this->actingAs($u)->postJson('/household', ['name' => 'Second home'])->assertStatus(403)->assertJsonPath('kit', 'household');
        $this->assertSame(0, DB::table('households')->count());
    }

    public function test_audience_rail_refuses_a_person_who_is_not_the_owner(): void
    {
        $this->migrate(self::WORKSPACE, '2026_11_04_200000_create_node_choices_table', self::NOTES, '2026_12_03_130000_create_assistant_conversations_and_questions',
            self::HOUSEHOLDS, '2026_12_16_110000_create_assistant_refusals_table', '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_100000_create_item_audiences');
        $this->orgTables();
        $this->rolesAre(['R-01']);
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $note = $this->note($a, 'Mine');

        $this->actingAs($b)->putJson('/settings/audience/item', ['kind' => 'note', 'id' => $note, 'rings' => [['ring' => 'public']]])->assertStatus(422);
        $this->actingAs($b)->getJson("/settings/audience/item?kind=note&id=$note")->assertNotFound();
        $this->assertFalse(app(Audience::class)->may($b->id, 'note', $note));
        $this->assertSame(0, DB::table('item_audiences')->count());
    }

    public function test_credential_rail_refuses_and_records_a_use_without_a_grant(): void
    {
        $this->orgTables();
        $this->migrate(self::WORKSPACE, '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor');
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $value = 'srl-'.'value-'.'778899';
        $this->actingAs($a)->postJson('/connections/secrets', ['name' => 'graph', 'provider' => 'microsoft', 'value' => $value])->assertCreated();
        $row = DB::table('user_secrets')->where('user_id', $a->id)->where('name', 'graph')->first();

        $access = app(CredentialAccess::class);
        $this->assertFalse($access->mayUse((string) $b->id, $row, 'connect'));
        $this->assertNull($access->open((string) $b->id, $row, 'connect'));
        $this->assertTrue(DB::table('credential_uses')->where('credential_id', $row->id)->where('actor_id', $b->id)->where('outcome', 'refused')->exists());

        // The id of the row of another person finds nothing.
        $this->actingAs($b)->deleteJson("/connections/secrets/{$row->id}")->assertNotFound();
        $this->actingAs($b)->postJson("/connections/secrets/{$row->id}/reveal", ['password' => 'pw'])->assertNotFound();
        $this->assertTrue(DB::table('user_secrets')->where('id', $row->id)->exists());
    }

    public function test_org_task_rail_refuses_a_person_without_a_grant(): void
    {
        $this->orgTables();
        $a = $this->person('agent@example.test');
        $b = $this->person('bo@example.test');
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'River Cooperative', 'agent_user_id' => $a->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $rail = app(OrgDelegationService::class);

        $this->assertFalse($rail->mayPerform($org, $b, 'shares'));
        $this->assertTrue($rail->mayPerform($org, $a, 'shares'), 'The agent may.');

        // A grant opens that one task and no other.
        DB::table('org_staff_grants')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'grantee_user_id' => $b->id, 'task' => 'shares', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertTrue($rail->mayPerform($org, $b, 'shares'));
        $this->assertFalse($rail->mayPerform($org, $b, 'hiring'));
    }

    public function test_household_rail_refuses_a_person_who_is_not_a_member(): void
    {
        $this->migrate(self::WORKSPACE, self::NOTES, self::HOUSEHOLDS);
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $c = $this->person('cy@example.test');
        $h = $this->household($a);

        $this->actingAs($b)->postJson("/household/$h/invite", ['email' => $c->email, 'role' => 'adult'])->assertStatus(422);
        $this->assertFalse(DB::table('household_members')->where('household_id', $h)->where('user_id', $c->id)->exists());
    }

    public function test_locked_folder_refuses_a_wrong_pin_and_keeps_a_reader_without_a_session_out(): void
    {
        $this->migrate(self::WORKSPACE, self::NOTES, self::HOUSEHOLDS, '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor',
            '2026_12_12_180000_passkeys_and_reset_links', '2026_12_24_140000_create_locked_areas');
        $a = $this->person('ann@example.test');
        $this->actingAs($a)->putJson('/locked-area/pin', ['pin' => '493817', 'password' => 'pw'])->assertOk();
        $this->note($a, 'Open note');
        $locked = $this->note($a, 'Secret title');
        $this->postJson('/locked-area/items', ['kind' => 'note', 'id' => $locked])->assertOk();

        $this->postJson('/locked-area/unlock', ['method' => 'pin', 'code' => '493818'])->assertStatus(422);
        $this->assertSame(1, (int) DB::table('locked_area_pins')->where('user_id', $a->id)->value('failed'));
        $titles = array_column($this->getJson('/workspace/api/notes')->assertOk()->json('data'), 'title');
        $this->assertSame(['Open note'], $titles);

        // A reader with no session of its own, such as the assistant, never sees the locked note.
        $query = DB::table('personal_notes')->where('personal_notes.user_id', $a->id);
        $this->assertSame(['Open note'], LockedArea::exclude($query, null, $a->id, 'note', 'personal_notes.id', 'personal_notes.user_id')->pluck('title')->all());
        $this->assertTrue(LockedArea::hides(null, $a->id, $a->id, 'note', $locked));
    }

    public function test_assistant_rail_refuses_and_records_a_tool_of_a_role_not_held(): void
    {
        $this->migrate(self::WORKSPACE, '2026_11_04_200000_create_node_choices_table', self::NOTES, '2026_12_03_130000_create_assistant_conversations_and_questions',
            '2026_12_03_140000_create_user_integrations_table', '2026_12_09_120000_create_assistant_approvals_table', self::HOUSEHOLDS,
            '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_16_110000_create_assistant_refusals_table');
        $this->orgTables();
        $this->rolesAre(['R-01']);
        $u = $this->person('lena@example.test');

        $d = app(AssistantAccess::class)->call($u->id, 'my_organizations');
        $this->assertFalse($d['allowed']);
        $this->assertSame('role-not-held', $d['reason']);
        $this->assertNull($d['permit']);
        $row = DB::table('assistant_refusals')->where('user_id', $u->id)->first();
        $this->assertNotNull($row);
        $this->assertSame(['my_organizations', 'role-not-held'], [$row->tool, $row->reason]);
    }

    public function test_operator_gate_refuses_a_person_who_is_not_the_operator(): void
    {
        $this->migrate(self::WORKSPACE, '2026_11_04_200000_create_node_choices_table', self::NOTES, self::HOUSEHOLDS);
        $this->settings(['hosted_node_types' => json_encode(['individual', 'household']), 'setup_completed_at' => now()]);
        $u = $this->person('dana@example.test');

        $this->actingAs($u)->postJson('/node/kits', ['kit' => 'household', 'on' => false])->assertForbidden();
        $this->assertSame(['individual', 'household'], json_decode((string) DB::table('instance_settings')->value('hosted_node_types'), true));
    }

    /**
     * W-0666 (one sign-in): the operator guard reads the person signed in at /login. It refuses a
     * person without the node operator permission (403: signing in again changes nothing), a guest
     * (401) and an operator whose display a short PIN opened (403). No route takes an operator password.
     */
    public function test_operator_guard_refuses_a_person_without_the_permission(): void
    {
        $member = $this->person('cit@example.test');
        $owner = $this->person('owner@example.test', true);

        $this->postJson('/api/simworld/halt')->assertUnauthorized();
        $this->actingAs($member, 'web')->postJson('/api/simworld/halt')->assertForbidden();
        $this->actingAs($owner, 'web')->withSession(['display.opened_by' => 'pin'])->postJson('/api/simworld/halt')->assertForbidden();

        $writes = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (in_array($route->uri(), ['operator/login', 'operator/logout'], true)) {
                $writes = array_merge($writes, array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']));
            }
        }
        $this->assertSame([], $writes, 'No route takes an operator name and password: the one sign-in is /login.');
    }

    public function test_display_guest_mode_refuses_a_write(): void
    {
        $this->migrate(self::WORKSPACE, self::NOTES, self::HOUSEHOLDS);
        $u = $this->person('ann@example.test');

        $this->actingAs($u)->withSession(['display.mode' => 'guest'])->postJson('/workspace/api/notes', ['section' => 'note', 'body' => 'From a guest'])->assertForbidden();
        $this->assertSame(0, DB::table('personal_notes')->count());
    }

    public function test_screen_guard_refuses_a_notice_below_top_priority(): void
    {
        foreach ([null, '', 'low', 'normal', '2', 'p2', 'high'] as $priority) {
            $this->assertFalse(ScreenGuard::mayTakeScreen($priority), 'Priority '.var_export($priority, true).' may not take the screen.');
        }
        $this->assertTrue(ScreenGuard::mayTakeScreen('urgent'));
    }

    public function test_stream_server_secret_refuses_a_wrong_secret(): void
    {
        config(['room_broadcast.secret' => 'srl-'.Str::random(24)]);

        $this->getJson('/internal/broadcast/jobs', ['X-Broadcast-Secret' => 'wrong-'.Str::random(8)])->assertForbidden();
        $this->getJson('/internal/broadcast/jobs')->assertForbidden();
        $this->postJson('/internal/broadcast/auth', ['user' => 'relay', 'password' => 'wrong-'.Str::random(8)])->assertUnauthorized();
        $this->postJson('/internal/broadcast/arrival', ['id' => (string) Str::uuid()], ['X-Broadcast-Secret' => 'wrong-'.Str::random(8)])->assertForbidden();
        $this->postJson('/internal/broadcast/arrival', ['id' => (string) Str::uuid()])->assertForbidden();
    }

    public function test_monitor_push_refuses_a_wrong_secret(): void
    {
        MonitorSources::reset();
        $source = (string) Str::uuid();

        $this->postJson("/api/v1/monitor/$source/push", ['event_id' => '1'], ['X-Monitor-Secret' => 'wrong'])->assertNotFound();
        $row = (object) ['push_hash' => hash('sha256', 'right-'.'one')];
        $this->assertFalse(MonitorSources::pushAllowed($row, 'wrong'));
        $this->assertFalse(MonitorSources::pushAllowed($row, ''));
        $this->assertTrue(MonitorSources::pushAllowed($row, 'right-'.'one'));
    }

    public function test_owner_only_pages_refuse_a_person_who_is_not_the_owner(): void
    {
        Queue::fake();
        $u = $this->person('dana@example.test');

        $this->actingAs($u)->postJson('/node/backups/check')->assertForbidden();
        $this->actingAs($u)->postJson('/node/lab/changes/settings', ['enabled' => true])->assertForbidden();
        Queue::assertNothingPushed();
    }

    public function test_peer_signature_refuses_and_records_a_forged_message(): void
    {
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed for the peer signature check.');
        }
        $this->settings(['federation_enabled' => true]);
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
        $pair = sodium_crypto_sign_keypair();
        $serverId = (string) Str::uuid();
        DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => $serverId, 'name' => 'Oak node', 'url' => 'https://oak-node.example.test',
            'public_key' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL), 'status' => 'trust_established', 'relation' => 'sovereign',
            'created_at' => now(), 'updated_at' => now()]);
        // The audit chain is written with PostgreSQL statements, so the record is caught here instead of written.
        $seen = [];
        $this->mock(AuditService::class, function (MockInterface $m) use (&$seen) {
            $m->shouldReceive('append')->andReturnUsing(function (...$args) use (&$seen) {
                $seen[] = $args;

                return new AuditEntry;
            });
        });
        // A signature made with another key: the message is forged.
        $forger = sodium_crypto_sign_keypair();
        $raw = (string) json_encode(['type' => 'request', 'wire_id' => (string) Str::uuid()]);
        $at = now()->timestamp;
        $signature = sodium_bin2base64(sodium_crypto_sign_detached(\App\Services\Federation\FederationClient::signingString('POST', '/api/federation/join-link', $at, $raw), sodium_crypto_sign_secretkey($forger)), SODIUM_BASE64_VARIANT_ORIGINAL);

        $this->call('POST', '/api/federation/join-link', server: [
            'HTTP_X_FEDERATION_SERVER_ID' => $serverId, 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at, 'HTTP_X_FEDERATION_SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], content: $raw)->assertUnauthorized();

        $events = array_map(fn ($args) => [$args[0] ?? null, $args[1] ?? null, $args[6] ?? null], $seen);
        $this->assertContains(['federation', 'peer.signature_rejected', true], $events);
    }

    public function test_api_key_scope_refuses_a_write_with_a_read_key(): void
    {
        $this->migrate(self::WORKSPACE, self::NOTES, self::HOUSEHOLDS);
        $a = $this->person('ann@example.test');
        $note = $this->note($a, 'Kept');
        $key = ['Authorization' => 'Bearer '.ApiKeys::issue($a->id, 'reader', ['notes:read'])['key'], 'Accept' => 'application/json'];

        $this->patchJson("/api/v1/notes/$note", ['title' => 'Changed'], $key)->assertForbidden();
        $this->assertSame('Kept', DB::table('personal_notes')->where('id', $note)->value('title'));
    }

    public function test_map_editor_rail_refuses_a_person_off_the_board(): void
    {
        Schema::dropIfExists('legislatures');
        Schema::create('legislatures', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('election_boards');
        Schema::create('election_boards', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $legislature = (string) Str::uuid();
        DB::table('legislatures')->insert(['id' => $legislature, 'jurisdiction_id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        $u = $this->person('dana@example.test');

        $this->actingAs($u)->postJson("/api/legislatures/$legislature/maps", ['name' => 'Mine'])->assertForbidden();
    }

    public function test_row_owner_rail_refuses_the_id_of_another_person_row(): void
    {
        $this->migrate(self::WORKSPACE, self::NOTES, self::HOUSEHOLDS);
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $note = $this->note($a, 'Mine');

        $this->actingAs($b)->patchJson("/workspace/api/notes/$note", ['title' => 'Taken'])->assertNotFound();
        $this->actingAs($b)->deleteJson("/workspace/api/notes/$note")->assertNotFound();
        $row = DB::table('personal_notes')->where('id', $note)->first();
        $this->assertSame('Mine', $row->title);
        $this->assertNull($row->deleted_at);
    }

    // ── Fixture helpers ─────────────────────────────────────────────────────

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function migrate(string ...$names): void
    {
        foreach ($names as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
    }

    /** The derived roles every person holds in this test. */
    private function rolesAre(array $roles): void
    {
        $this->app->bind(ResolvesRoles::class, fn () => new class($roles) implements ResolvesRoles
        {
            public function __construct(private readonly array $roles) {}

            public function rolesFor(?User $user): array
            {
                return $user === null ? [] : $this->roles;
            }
        });
    }

    /** The one settings row of the node, with only the columns the rails here read. */
    private function settings(array $values): void
    {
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
            $t->boolean('federation_enabled')->default(false);
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        DB::table('instance_settings')->insert($values + ['id' => (string) Str::uuid(), 'instance_name' => 'Test node', 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'created_at' => now(), 'updated_at' => now()]);
    }

    /** Stand-ins for the organization tables, with only the columns the rails read. */
    private function orgTables(): void
    {
        foreach (['org_staff_grants', 'org_memberships', 'organizations'] as $table) {
            Schema::dropIfExists($table);
        }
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
            $t->timestampTz('ended_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_staff_grants', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('grantee_user_id');
            $t->string('task');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
    }

    private function note(User $u, string $title): string
    {
        $id = (string) Str::uuid();
        DB::table('personal_notes')->insert(['id' => $id, 'user_id' => $u->id, 'section' => 'note', 'title' => $title, 'body' => $title.' body', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** A household that $head heads. Returns its id. */
    private function household(User $head): string
    {
        $h = (string) Str::uuid();
        DB::table('households')->insert(['id' => $h, 'name' => 'Home', 'created_by' => $head->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $h, 'user_id' => $head->id, 'role' => 'head',
            'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return $h;
    }
}
