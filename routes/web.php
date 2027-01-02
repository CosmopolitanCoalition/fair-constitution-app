<?php

use App\Http\Controllers\AutoscaleLaneController;
use App\Http\Controllers\Civic\HomeController;
use App\Http\Controllers\Civic\IdentityVerificationController;
use App\Http\Controllers\Civic\MyRecordController;
use App\Http\Controllers\Civic\PingController;
use App\Http\Controllers\Civic\ResidencyController;
use App\Http\Controllers\CosmicAddressController;
use App\Http\Controllers\Dev\ElectoralKitController;
use App\Http\Controllers\Dev\ExecutiveOrgKitController;
use App\Http\Controllers\Dev\ImpersonationController;
use App\Http\Controllers\Dev\JudiciaryKitController;
use App\Http\Controllers\Dev\LegislatureKitController;
use App\Http\Controllers\Dev\ResidencyGrantController;
use App\Http\Controllers\Elections\ApprovalController;
use App\Http\Controllers\Elections\BallotController;
use App\Http\Controllers\Elections\BoardConsoleController;
use App\Http\Controllers\Elections\CandidacyController;
use App\Http\Controllers\Elections\ElectionController;
use App\Http\Controllers\Elections\ResultsController;
use App\Http\Controllers\Elections\VacancyController;
use App\Http\Controllers\Invites\InviteController;
use App\Http\Controllers\JurisdictionController;
use App\Http\Controllers\Legislature\BillController;
use App\Http\Controllers\Legislature\ChamberController;
use App\Http\Controllers\Legislature\ChamberResolverController;
use App\Http\Controllers\Legislature\SessionController;
use App\Http\Controllers\Legislature\SettingsController;
use App\Http\Controllers\Legislature\TypeBMapController;
use App\Http\Controllers\LegislatureController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\MapsController;
use App\Http\Controllers\Oidc\OidcAuthorizationController;
use App\Http\Controllers\RasterTileController;
use App\Http\Controllers\SetupController;
use App\Http\Controllers\System\AuditChainController;
use App\Http\Middleware\DevTimeControlsEnabled;
use App\Http\Middleware\DevToolsEnabled;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/system/app', [\App\Http\Controllers\System\AppPermissionsController::class, 'show'])->name('app.settings');
Route::middleware(['auth', 'throttle:30,1,push-settings'])->prefix('app-notifications')->group(function () {
    Route::post('/subscriptions', [\App\Http\Controllers\System\AppPermissionsController::class, 'subscribe']);
    Route::put('/subscriptions/{id}', [\App\Http\Controllers\System\AppPermissionsController::class, 'preferences'])->whereUuid('id');
    Route::delete('/subscriptions/{id}', [\App\Http\Controllers\System\AppPermissionsController::class, 'remove'])->whereUuid('id');
    Route::post('/subscriptions/{id}/test', [\App\Http\Controllers\System\AppPermissionsController::class, 'test'])->whereUuid('id')->middleware('throttle:3,1,push-test');
});
// The phone app (W-0548): a person's notification choices, the devices that get notifications, the badge, ringing a private room, and text shared into the app.
Route::middleware('auth')->group(function () {
    $phn = \App\Http\Controllers\Personal\PhoneAppController::class;
    Route::get('/settings/notifications', [$phn, 'page'])->name('settings.notifications');
    Route::get('/settings/notifications/data', [$phn, 'data'])->middleware('throttle:60,1,phn-data')->name('settings.notifications.data');
    Route::put('/settings/notifications', [$phn, 'save'])->middleware('throttle:30,1,phn-save')->name('settings.notifications.save');
    Route::delete('/settings/notifications/devices/{id}', [$phn, 'removeDevice'])->whereUuid('id')->middleware('throttle:30,1,phn-device')->name('settings.notifications.devices.remove');
    Route::post('/app-notifications/seen', [$phn, 'seen'])->middleware('throttle:30,1,phn-seen')->name('app-notifications.seen');
    Route::post('/app-notifications/ring', [$phn, 'ring'])->middleware('throttle:12,1,phn-ring')->name('app-notifications.ring');
    Route::get('/share-in', [$phn, 'share'])->middleware('throttle:60,1,phn-share')->name('share.in');
});
// Lane notifier (W-0736): the Notifier page of Settings. Quiet hours, digest times, channels per priority, the record, a test signal, home or away, and a call on the display.
Route::middleware('auth')->prefix('settings/notifier')->group(function () {
    $ntf = \App\Http\Controllers\Personal\NotifierController::class;
    Route::get('/', [$ntf, 'page'])->name('settings.notifier');
    Route::get('/data', [$ntf, 'data'])->middleware('throttle:60,1,ntf-data')->name('settings.notifier.data');
    Route::put('/', [$ntf, 'save'])->middleware('throttle:30,1,ntf-save')->name('settings.notifier.save');
    Route::post('/test', [$ntf, 'test'])->middleware('throttle:10,1,ntf-test')->name('settings.notifier.test');
    Route::post('/presence', [$ntf, 'presence'])->middleware('throttle:30,1,ntf-presence')->name('settings.notifier.presence');
    Route::post('/busy', [$ntf, 'busy'])->middleware('throttle:60,1,ntf-busy')->name('settings.notifier.busy');
});
// Lane notifier-join: timers and alarms in quiet hours, presence read from the person's Home Assistant, and the hand switch back to automatic.
Route::middleware('auth')->prefix('settings/notifier')->group(function () {
    $ntj = \App\Http\Controllers\Personal\NotifierJoinController::class;
    Route::put('/join', [$ntj, 'save'])->middleware('throttle:30,1,ntj-save')->name('settings.notifier.join');
    Route::post('/presence/auto', [$ntj, 'automatic'])->middleware('throttle:30,1,ntj-auto')->name('settings.notifier.presence.auto');
});
// Lane watches (W-0737): the Watches page of Settings. The person's watches in one sentence each, a new watch from typed words, and cancel.
Route::middleware('auth')->prefix('settings/watches')->group(function () {
    $wch = \App\Http\Controllers\Personal\WatchesController::class;
    Route::get('/', [$wch, 'page'])->name('settings.watches');
    Route::get('/data', [$wch, 'data'])->middleware('throttle:60,1,wch-data')->name('settings.watches.data');
    Route::post('/', [$wch, 'store'])->middleware('throttle:20,1,wch-store')->name('settings.watches.store');
    Route::delete('/{id}', [$wch, 'cancel'])->whereUuid('id')->middleware('throttle:30,1,wch-cancel')->name('settings.watches.cancel');
});

// Lane monitoring (W-0724, W-0739): the Machines and network page. Zabbix problems, UniFi devices and the topology tree of the sources a person sees.
Route::middleware('auth')->prefix('machines')->group(function () {
    $mon = \App\Http\Controllers\Personal\MachinesController::class;
    Route::get('/', [$mon, 'page'])->name('machines');
    Route::get('/data', [$mon, 'data'])->middleware('throttle:60,1,mon-data')->name('machines.data');
    Route::get('/{source}', [$mon, 'one'])->whereUuid('source')->middleware('throttle:60,1,mon-one')->name('machines.one');
    Route::put('/{source}/priorities', [$mon, 'priorities'])->whereUuid('source')->middleware('throttle:30,1,mon-save')->name('machines.priorities');
    Route::put('/{source}/owner', [$mon, 'owner'])->whereUuid('source')->middleware('throttle:30,1,mon-owner')->name('machines.owner');
    Route::put('/{source}/networks', [$mon, 'networks'])->whereUuid('source')->middleware('throttle:30,1,mon-networks')->name('machines.networks');
    Route::post('/{source}/clients/{client}/known', [$mon, 'known'])->whereUuid(['source', 'client'])->middleware('throttle:60,1,mon-known')->name('machines.known');
    Route::post('/{source}/push-secret', [$mon, 'pushSecret'])->whereUuid('source')->middleware('throttle:10,1,mon-push-secret')->name('machines.push-secret');
    Route::delete('/{source}/push-secret', [$mon, 'dropPush'])->whereUuid('source')->middleware('throttle:10,1,mon-push-drop')->name('machines.push-drop');
    Route::post('/{source}/poll', [$mon, 'poll'])->whereUuid('source')->middleware('throttle:6,1,mon-poll')->name('machines.poll');
});
// Lane network-voice (W-0738): the line chart the assistant drew from the numbers of one Zabbix measure, on the asking person's screen.
Route::middleware('auth')->prefix('machines/graph')->group(function () {
    $nvc = \App\Http\Controllers\Personal\NetworkGraphController::class;
    Route::get('/', [$nvc, 'page'])->name('machines.graph');
    Route::get('/data', [$nvc, 'data'])->middleware('throttle:60,1,nvc-graph-data')->name('machines.graph.data');
});

// ── Game-as-OIDC-provider (K3-C.2) — the AUTHORIZE endpoint is the one OIDC route that needs the citizen's
// session: behind `auth`, an unauthenticated player is sent to the game login (intended preserved) and
// bounces back here once logged in — the player's ONE login. Discovery/JWKS/token/userinfo are stateless
// and live in routes/oidc.php (mounted outside the web group).
Route::get('/oauth/authorize', [OidcAuthorizationController::class, 'authorize'])->middleware('auth');

// W-0593: a signed-in person is sent to the one home page. A guest sees the welcome page.
Route::get('/', function (Request $request) {
    return $request->user() !== null
        ? redirect(\App\Support\HomePage::PATH)
        : Inertia::render('Home');
});

// Guided-tour index (design contract: mockups/v3/tour.html). Public, no auth: a first-visit preview,
// reachable before a session. Work row W-0579: /launchpad showed the same welcome as the front page
// and leads to it now, with its query (the place a link carries).
Route::get('/launchpad', fn (Request $request) => redirect('/'.($request->query() ? '?'.http_build_query($request->query()) : '')))->name('launchpad');
Route::get('/tour', fn () => Inertia::render('Tour/Index'))->name('tour');
// Lane T1: the grand tour of the guided flows (FlowTourController has the contract). The door is open to
// everyone; a flow of the tour plays for a signed-in person (the tour resumes per person).
Route::get('/tour/flows', [\App\Http\Controllers\Flows\FlowTourController::class, 'index'])->name('tour.flows');
Route::get('/tour/flows/{flow}', [\App\Http\Controllers\Flows\FlowTourController::class, 'play'])->where('flow', '[a-z][a-z0-9-]{0,39}')->name('tour.flows.play');
Route::get('/explore', \App\Http\Controllers\Civic\RoleExplorerController::class)->name('roles.explore');

// Guest locale read-back (gap lane fix-guest-locale). A guest's header language
// choice is recorded in the session under the key SetLocale resolves ('locale'),
// so it survives a full reload. No auth: a signed-in viewer files locale through
// POST /civic/record/profile instead. The code is validated against the enabled
// product locales, so an unknown or display-only code is rejected.
Route::post('/locale', [LocaleController::class, 'store'])->name('locale.store');

// Video library (design contract: mockups/v3/shared/video-player.html). Public,
// no auth — the app port of the operator's Coalition multi-track player: one
// silent master + a per-language audio + captions. Distinct /videos path so it
// never collides with the /learn/{track} catch-all below.
Route::get('/videos', [\App\Http\Controllers\Media\VideoLibraryController::class, 'index'])->name('videos');
// One film with its language tables, as JSON. The library page asks for it when the viewer picks a film.
Route::get('/videos/{id}/details', [\App\Http\Controllers\Media\VideoLibraryController::class, 'details'])
    ->where('id', '[A-Za-z0-9_-]{1,80}')->middleware('throttle:240,1,jv-rqp-video-details')->name('videos.details');

// W-0432 — the signed-in viewer's video player preferences (audio/caption
// language, link flag, captions-on, volume, mute). Behind `auth`: a guest has
// no server document and the player falls back to localStorage. One document
// per user; not audit-chained.
Route::middleware('auth')->group(function () {
    Route::get('/api/me/video-prefs', [\App\Http\Controllers\Media\VideoPrefsController::class, 'show'])
        ->name('api.me.video-prefs.show');
    Route::put('/api/me/video-prefs', [\App\Http\Controllers\Media\VideoPrefsController::class, 'update'])
        ->name('api.me.video-prefs.update');
});

// Personal workspace connections — API keys for outside automation, the per-user secret vault and
// the mail-send approval queue. Session auth only; nothing here is reachable with an API key.
Route::get('/settings', [\App\Http\Controllers\Personal\SettingsController::class, 'show'])->middleware('auth')->name('settings.home');
// Lane F1 (the one frame): the space homes, Accounts and keys, and the notices of the frame. Every
// signed-in person reads them; the owner of the box gets the rows of the box itself.
Route::middleware('auth')->group(function () {
    $sp = \App\Http\Controllers\Frame\SpacesController::class;
    Route::get('/spaces/household', [$sp, 'household'])->name('spaces.household');
    Route::get('/spaces/organizations', [$sp, 'organizations'])->name('spaces.organizations');
    Route::get('/spaces/community', [$sp, 'community'])->name('spaces.community');
    Route::get('/spaces/box', [$sp, 'box'])->name('spaces.box');
    Route::get('/spaces/box/setup', [$sp, 'setup'])->name('spaces.box.setup');
    Route::get('/keys', [$sp, 'keys'])->name('spaces.keys');
    Route::get('/frame/notices', [$sp, 'notices'])->middleware('throttle:60,1,frame-notices')->name('frame.notices');
});
// Theme (W-0583): the signed-in person saves light, dark or follow the device. Every page reads the choice from the shared "theme" prop.
Route::put('/settings/theme', [\App\Http\Controllers\Personal\ThemeController::class, 'save'])->middleware(['auth', 'throttle:30,1,lth-save'])->name('settings.theme.save');
// Lane A0: how the app looks (theme, contrast, colour scheme, text size). The person's own, and the box default the owner sets.
Route::middleware('auth')->prefix('settings/appearance')->group(function () {
    $apc = \App\Http\Controllers\Personal\AppearanceController::class;
    Route::get('/', [$apc, 'show'])->middleware('throttle:60,1,apc-read')->name('settings.appearance');
    Route::put('/', [$apc, 'save'])->middleware('throttle:30,1,apc-save')->name('settings.appearance.save');
    Route::get('/clock', [$apc, 'clock'])->middleware('throttle:60,1,apc-clock')->name('settings.appearance.clock');
    Route::put('/clock', [$apc, 'saveClock'])->middleware('throttle:30,1,apc-save-clock')->name('settings.appearance.save-clock');
    Route::put('/box', [$apc, 'saveBox'])->middleware('throttle:30,1,apc-box')->name('settings.appearance.box');
});
// Continue here (W-0589): a person's browser keeps where they are, and another of their devices reads it. Each call touches the signed-in person's rows only.
Route::middleware('auth')->prefix('api/continue-here')->group(function () {
    Route::get('/', [\App\Http\Controllers\Personal\ContinueController::class, 'show'])->middleware('throttle:30,1,cth-read')->name('continue-here.show');
    Route::put('/', [\App\Http\Controllers\Personal\ContinueController::class, 'save'])->middleware('throttle:12,1,cth-save')->name('continue-here.save');
    Route::post('/dismiss', [\App\Http\Controllers\Personal\ContinueController::class, 'dismiss'])->middleware('throttle:30,1,cth-dismiss')->name('continue-here.dismiss');
});
// Assistant tools (W-0525): the page that lists every tool, and the switches of a person, a household head and the node operator.
Route::middleware('auth')->prefix('settings/tools')->group(function () {
    $tc = \App\Http\Controllers\Personal\AssistantToolsController::class;
    Route::get('/', [$tc, 'page'])->name('settings.tools');
    Route::get('/list', [$tc, 'index'])->name('settings.tools.list');
    Route::post('/switch', [$tc, 'set'])->middleware('throttle:60,1,jv-tool-switch')->name('settings.tools.switch');
    // Work row W-0525: the dry run of a tool, and the drafted tools of the person.
    Route::post('/dry', [$tc, 'dry'])->middleware('throttle:30,1,jv-tool-dry')->name('settings.tools.dry');
    Route::post('/drafts', [$tc, 'draft'])->middleware('throttle:20,1,jv-tool-draft')->name('settings.tools.drafts.store');
    Route::post('/drafts/{id}/publish', [$tc, 'publish'])->whereUuid('id')->middleware('throttle:20,1,jv-tool-draft')->name('settings.tools.drafts.publish');
    Route::delete('/drafts/{id}', [$tc, 'withdraw'])->whereUuid('id')->middleware('throttle:20,1,jv-tool-draft')->name('settings.tools.drafts.withdraw');
});
// Store policy (W-0522): a household head or an organization officer sets who the assistant reads a shared store for, and the rule for after a member leaves.
Route::post('/settings/tools/store-policy', [\App\Http\Controllers\Personal\StorePolicyController::class, 'save'])->middleware(['auth', 'throttle:30,1,jv-rolerail-save'])->name('settings.tools.store-policy');
// Interfaces (W-0510, W-0532): install the web app, the person's keys, pair a device by a short code, and the paired devices.
Route::middleware('auth')->prefix('settings/interfaces')->group(function () {
    $ifc = \App\Http\Controllers\Personal\InterfacesController::class;
    Route::get('/', [$ifc, 'show'])->name('settings.interfaces');
    Route::get('/list', [$ifc, 'list'])->name('settings.interfaces.list');
    Route::post('/pair/check', [$ifc, 'check'])->middleware('throttle:20,1,ifc-pair-check')->name('settings.interfaces.pair.check');
    Route::post('/pair', [$ifc, 'approve'])->middleware('throttle:20,1,ifc-pair')->name('settings.interfaces.pair');
    Route::delete('/devices/{id}', [$ifc, 'removeDevice'])->whereUuid('id')->name('settings.interfaces.devices.remove');
    Route::put('/keys/{id}/expiry', [$ifc, 'keyExpiry'])->whereUuid('id')->middleware('throttle:30,1,ifc-key-expiry')->name('settings.interfaces.keys.expiry');
});
// Lane pair-surfaces (W-0510, W-0532): rename, move to a room, set the level or owner, revoke a device, send a page to one screen, and the assistant channels.
Route::middleware('auth')->prefix('settings/interfaces')->group(function () {
    $prs = \App\Http\Controllers\Device\DeviceManageController::class;
    Route::get('/devices', [$prs, 'list'])->middleware('throttle:60,1,prs-devices-list')->name('settings.interfaces.devices.list');
    Route::patch('/devices/{id}', [$prs, 'update'])->whereUuid('id')->middleware('throttle:30,1,prs-devices-update')->name('settings.interfaces.devices.update');
    Route::post('/devices/{id}/revoke', [$prs, 'revoke'])->whereUuid('id')->middleware('throttle:30,1,prs-devices-revoke')->name('settings.interfaces.devices.revoke');
    Route::post('/devices/{id}/show', [$prs, 'show'])->whereUuid('id')->middleware('throttle:30,1,prs-devices-show')->name('settings.interfaces.devices.show');
});
// The device side of pairing (W-0532) and the car layout (W-0549): the page a new screen opens, the call that signs the screen in after approval, and the car home page.
Route::get('/pair', [\App\Http\Controllers\Device\DevicePairController::class, 'page'])->middleware('throttle:30,1,dvs-pair-page')->name('device.pair');
Route::get('/pair/screen', [\App\Http\Controllers\Device\DevicePairController::class, 'screen'])->middleware('throttle:40,1,dvs-pair-screen')->name('device.pair.screen');
Route::post('/pair/enter', [\App\Http\Controllers\Device\DevicePairController::class, 'enter'])->middleware('throttle:40,1,dvs-pair-enter')->name('device.pair.enter');
Route::get('/car', [\App\Http\Controllers\Device\DevicePairController::class, 'car'])->middleware('auth')->name('device.car');
// Work row W-0926: the glance cards of the car home as data, for the voice button of the car bar.
Route::get('/car/data', [\App\Http\Controllers\Device\DevicePairController::class, 'carData'])->middleware(['auth', 'throttle:60,1,dvs-car-data'])->name('device.car.data');
// Work row W-0930: the search of the frame. The page, and the same answer as data for the search field.
Route::middleware('auth')->prefix('search')->group(function () {
    $srch = \App\Http\Controllers\Frame\SearchController::class;
    Route::get('/', [$srch, 'page'])->middleware('throttle:60,1,frm-search')->name('frame.search');
    Route::get('/data', [$srch, 'data'])->middleware('throttle:120,1,frm-search-data')->name('frame.search.data');
});
// Work row W-0923: the phone as a remote and a keyboard for one of the person's own paired screens.
Route::middleware('auth')->prefix('remote')->group(function () {
    $rmt = \App\Http\Controllers\Device\RemoteController::class;
    Route::get('/', [$rmt, 'page'])->name('device.remote');
    Route::post('/{id}', [$rmt, 'send'])->whereUuid('id')->middleware('throttle:600,1,rmt-send')->name('device.remote.send');
});
// Assistant memory: the person reads, edits, pins and deletes what the assistant remembers about them, and switches memory on or off.
Route::middleware('auth')->prefix('settings/memory')->group(function () {
    $m = \App\Http\Controllers\Personal\MemoryController::class;
    Route::get('/', [$m, 'show'])->name('settings.memory');
    Route::get('/list', [$m, 'list'])->name('settings.memory.list');
    Route::post('/', [$m, 'store'])->middleware('throttle:60,1');
    Route::post('/switch', [$m, 'toggle']);
    Route::post('/clear', [$m, 'clear']);
    Route::patch('/{id}', [$m, 'update'])->whereUuid('id');
    Route::post('/{id}/confirm', [$m, 'confirm'])->whereUuid('id');
    Route::delete('/{id}', [$m, 'destroy'])->whereUuid('id');
});
// Lane context-memory (W-0558): the kinds of memory the assistant keeps without asking.
Route::post('/settings/memory/auto', [\App\Http\Controllers\Personal\MemoryController::class, 'auto'])->middleware(['auth', 'throttle:30,1,cxm-auto'])->name('settings.memory.auto');
// Nearest box (W-0500): the signed "where to reach me" document of this node, and the page where a person sees and picks their boxes.
Route::get('/.well-known/cga-reach', [\App\Http\Controllers\Node\ReachController::class, 'wellKnown'])->middleware('throttle:120,1')->name('reach.well-known');
Route::middleware('auth')->prefix('settings/boxes')->group(function () {
    $rc = \App\Http\Controllers\Node\ReachController::class;
    Route::get('/', [$rc, 'page'])->name('settings.boxes');
    Route::get('/list', [$rc, 'list'])->middleware('throttle:60,1')->name('settings.boxes.list');
    Route::get('/find', [$rc, 'find'])->middleware('throttle:20,1')->name('settings.boxes.find');
    Route::post('/name', [$rc, 'name'])->middleware('throttle:20,1')->name('settings.boxes.name');
});
// Who can see this (W-0504): the audience of one item or one profile field, set by its owner and decided at each read.
Route::middleware('auth')->prefix('settings/audience')->group(function () {
    $au = \App\Http\Controllers\Personal\AudienceController::class;
    Route::get('/', [$au, 'page'])->name('settings.audience');
    Route::get('/fields', [$au, 'fields'])->name('settings.audience.fields');
    Route::get('/item', [$au, 'show'])->middleware('throttle:240,1,aur-item')->name('settings.audience.item');
    Route::put('/item', [$au, 'save'])->middleware('throttle:60,1,aur-save')->name('settings.audience.save');
    Route::get('/person/{id}', [$au, 'person'])->whereUuid('id')->middleware('throttle:120,1,aur-person')->name('settings.audience.person');
    // Lane audience-rings: the busy times of a person who opened them to the reader. Start and end only.
    Route::get('/person/{id}/busy', [$au, 'busy'])->whereUuid('id')->middleware('throttle:60,1,aud-busy')->name('settings.audience.busy');
});

// Lane profile-card (W-0679): WebFinger for people who chose to be findable, the profile card as each reader sees it, and the owner's card page (links, proofs, contact exchange).
Route::get('/.well-known/webfinger', [\App\Http\Controllers\ProfileCard\WebFingerController::class, 'show'])->middleware('throttle:60,1,pfc-webfinger')->name('profile-card.webfinger');
Route::get('/people/card', [\App\Http\Controllers\ProfileCard\ProfileCardController::class, 'card'])->middleware('throttle:120,1,pfc-card')->name('profile-card.card');
// W-1103: the account picture of a person, for people who are signed in on this box.
Route::get('/people/{user}/picture', [\App\Http\Controllers\ProfileCard\ProfileCardController::class, 'picture'])->whereUuid('user')->middleware(['auth', 'throttle:600,1,pfc-picture-read'])->name('profile-card.picture');
Route::middleware('auth')->prefix('settings/profile-card')->group(function () {
    $pc = \App\Http\Controllers\ProfileCard\ProfileCardController::class;
    Route::get('/', [$pc, 'page'])->name('settings.profile-card');
    Route::get('/data', [$pc, 'data'])->middleware('throttle:120,1,pfc-data')->name('settings.profile-card.data');
    Route::put('/settings', [$pc, 'saveSettings'])->middleware('throttle:30,1,pfc-settings')->name('settings.profile-card.settings');
    Route::post('/links', [$pc, 'addLink'])->middleware('throttle:30,1,pfc-links')->name('settings.profile-card.links.add');
    Route::patch('/links/{id}', [$pc, 'updateLink'])->whereUuid('id')->middleware('throttle:30,1,pfc-links')->name('settings.profile-card.links.update');
    Route::delete('/links/{id}', [$pc, 'deleteLink'])->whereUuid('id')->middleware('throttle:30,1,pfc-links')->name('settings.profile-card.links.delete');
    Route::post('/links/{id}/check', [$pc, 'check'])->whereUuid('id')->middleware('throttle:10,1,pfc-check')->name('settings.profile-card.links.check');
    Route::post('/exchanges', [$pc, 'ask'])->middleware('throttle:20,1,pfc-exchange')->name('settings.profile-card.exchanges.ask');
    Route::post('/exchanges/{id}/approve', [$pc, 'approve'])->whereUuid('id')->middleware('throttle:20,1,pfc-exchange')->name('settings.profile-card.exchanges.approve');
    Route::post('/exchanges/{id}/decline', [$pc, 'decline'])->whereUuid('id')->middleware('throttle:20,1,pfc-exchange')->name('settings.profile-card.exchanges.decline');
    Route::post('/exchanges/{id}/end', [$pc, 'end'])->whereUuid('id')->middleware('throttle:20,1,pfc-exchange')->name('settings.profile-card.exchanges.end');
    // W-1103: the picture of the person's own account.
    Route::post('/picture', [$pc, 'setPicture'])->middleware('throttle:10,1,pfc-picture')->name('settings.profile-card.picture.set');
    Route::delete('/picture', [$pc, 'removePicture'])->middleware('throttle:10,1,pfc-picture')->name('settings.profile-card.picture.remove');
});

// W-1114: the open profile of a person or an organization, which people on outside social networks can follow. The public side is routes/activitypub.php.
Route::middleware('auth')->prefix('settings/open-social')->group(function () {
    $op = \App\Http\Controllers\OpenSocial\OpenSocialController::class;
    Route::get('/data', [$op, 'show'])->middleware('throttle:120,1,osp-data')->name('open-social.data');
    Route::post('/start', [$op, 'start'])->middleware('throttle:10,1,osp-start')->name('open-social.start');
    Route::put('/settings', [$op, 'change'])->middleware('throttle:30,1,osp-change')->name('open-social.change');
    Route::post('/stop', [$op, 'stop'])->middleware('throttle:10,1,osp-start')->name('open-social.stop');
    Route::get('/followers', [$op, 'followers'])->middleware('throttle:120,1,osp-followers')->name('open-social.followers');
    Route::post('/followers/{follower}/{act}', [$op, 'decide'])->whereUuid('follower')->whereIn('act', ['accept', 'remove', 'block'])->middleware('throttle:120,1,osp-decide')->name('open-social.decide');
    Route::post('/blocks', [$op, 'block'])->middleware('throttle:60,1,osp-block')->name('open-social.block');
    Route::delete('/blocks/{block}', [$op, 'unblock'])->whereUuid('block')->middleware('throttle:60,1,osp-block')->name('open-social.unblock');
    Route::get('/posts/{post}', [$op, 'post'])->whereUuid('post')->middleware('throttle:240,1,osp-post')->name('open-social.post.state');
    Route::put('/posts/{post}', [$op, 'choose'])->whereUuid('post')->middleware('throttle:60,1,osp-choose')->name('open-social.post.choose');
});

// Addresses and domains (W-0495, W-0498): a person's mesh addresses, and own domains with their certificates and the boxes that host them.
Route::middleware('auth')->prefix('settings/domains')->group(function () {
    $dc = \App\Http\Controllers\Personal\DomainsController::class;
    Route::get('/', [$dc, 'show'])->name('settings.domains');
    Route::get('/list', [$dc, 'list'])->middleware('throttle:60,1,jv-domains-list')->name('settings.domains.list');
    Route::get('/find', [$dc, 'find'])->middleware('throttle:20,1,jv-domains-find')->name('settings.domains.find');
    Route::post('/addresses', [$dc, 'claimAddress'])->middleware('throttle:30,1,jv-domains-address');
    Route::delete('/addresses/{id}', [$dc, 'releaseAddress'])->whereUuid('id');
    Route::post('/alias', [$dc, 'alias'])->middleware('throttle:30,1,jv-domains-alias');
    Route::post('/', [$dc, 'addDomain'])->middleware('throttle:20,1,jv-domains-add');
    Route::delete('/certificates/{id}', [$dc, 'removeCertificate'])->whereUuid('id');
    Route::post('/{id}/renewal', [$dc, 'renewal'])->whereUuid('id');
    Route::post('/{id}/verify', [$dc, 'verify'])->whereUuid('id')->middleware('throttle:10,1,jv-domains-verify');
    Route::post('/{id}/boxes', [$dc, 'grantBox'])->whereUuid('id')->middleware('throttle:30,1,jv-domains-box');
    Route::delete('/{id}/boxes/{grantId}', [$dc, 'revokeBox'])->whereUuid('id')->whereUuid('grantId');
    Route::post('/{id}/certificates', [$dc, 'certificate'])->whereUuid('id')->middleware('throttle:10,1,jv-domains-cert');
    Route::delete('/{id}', [$dc, 'removeDomain'])->whereUuid('id');
});
// Lane node-mail (W-0501, W-0683): forgot password by mail, the address confirmation link, and the page "Mail on this node".
Route::middleware('guest')->group(function () {
    Route::get('/forgot', [\App\Http\Controllers\Auth\ForgotPasswordController::class, 'create'])->name('password.forgot');
    Route::post('/forgot', [\App\Http\Controllers\Auth\ForgotPasswordController::class, 'store'])->middleware('throttle:10,1,nml-forgot')->name('password.forgot.store');
});
Route::get('/mail-confirm/{token}', [\App\Http\Controllers\Auth\ForgotPasswordController::class, 'confirm'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:20,1,nml-confirm-open')->name('mail.confirm');
Route::middleware('auth')->prefix('settings/mail')->group(function () {
    $nm = \App\Http\Controllers\NodeMail\NodeMailSettingsController::class;
    Route::get('/', [$nm, 'show'])->name('settings.mail');
    Route::get('/data', [$nm, 'data'])->middleware('throttle:60,1,nml-data')->name('settings.mail.data');
    Route::post('/', [$nm, 'save'])->middleware('throttle:20,1,nml-save')->name('settings.mail.save');
    Route::post('/server', [$nm, 'server'])->middleware('throttle:10,1,nml-server')->name('settings.mail.server');
    Route::post('/keys', [$nm, 'makeKey'])->middleware('throttle:10,1,nml-keys')->name('settings.mail.keys');
    Route::post('/check', [$nm, 'check'])->middleware('throttle:10,1,nml-check')->name('settings.mail.check');
    Route::post('/address', [$nm, 'confirmAddress'])->middleware('throttle:10,1,nml-address')->name('settings.mail.address');
    Route::post('/hosted', [$nm, 'hosted'])->middleware('throttle:20,1,nml-hosted')->name('settings.mail.hosted');
    Route::post('/host', [$nm, 'host'])->middleware('throttle:20,1,nml-host')->name('settings.mail.host');
    // W-0501: the port 25 test, the path through a linked box or a relay service, and the DNS records.
    Route::post('/line', [$nm, 'line'])->middleware('throttle:12,1,nml-line')->name('settings.mail.line');
    Route::get('/files/{id}', [$nm, 'file'])->whereUuid('id')->middleware('throttle:60,1,nml-file')->name('settings.mail.file');
});
// Lane dav-sync (W-0680): calendar and contact sync with phone apps. The setup card and the person's app passwords.
Route::middleware('auth')->prefix('settings/calendar-sync')->group(function () {
    $dav = \App\Http\Controllers\Personal\DavSyncController::class;
    Route::get('/', [$dav, 'show'])->name('settings.dav');
    Route::post('/passwords', [$dav, 'store'])->middleware('throttle:10,1,dav-pw-make')->name('settings.dav.store');
    Route::delete('/passwords/{id}', [$dav, 'revoke'])->whereUuid('id')->middleware('throttle:30,1,dav-pw-revoke')->name('settings.dav.revoke');
});
// Lane account-close-export (W-0651): My data. A person exports their data and closes their account. The operator reopens a closed account inside the waiting period.
Route::middleware('auth')->prefix('settings/my-data')->group(function () {
    $acx = \App\Http\Controllers\Personal\MyDataController::class;
    Route::get('/', [$acx, 'page'])->name('settings.my-data');
    Route::get('/data', [$acx, 'data'])->middleware('throttle:60,1,ace-data')->name('settings.my-data.data');
    Route::post('/estimate', [$acx, 'estimate'])->middleware('throttle:20,1,ace-estimate')->name('settings.my-data.estimate');
    Route::post('/exports', [$acx, 'start'])->middleware('throttle:5,1,ace-start')->name('settings.my-data.start');
    Route::post('/exports/{id}/link', [$acx, 'link'])->whereUuid('id')->middleware('throttle:10,1,ace-auth')->name('settings.my-data.link');
    Route::get('/exports/{id}/download', [$acx, 'download'])->whereUuid('id')->middleware('throttle:30,1,ace-download')->name('settings.my-data.download');
    Route::delete('/exports/{id}', [$acx, 'remove'])->whereUuid('id')->middleware('throttle:30,1,ace-remove')->name('settings.my-data.remove');
    Route::post('/close', [$acx, 'closeAccount'])->middleware('throttle:5,1,ace-close')->name('settings.my-data.close');
    Route::post('/reopen', [$acx, 'reopen'])->middleware('throttle:20,1,ace-reopen')->name('settings.my-data.reopen');
});
// Lane sites (W-0748): websites on a node. /site/<name> is the public front door, open signed out; /settings/sites is the editor.
Route::middleware('throttle:120,1,sit-public')->prefix('site')->group(function () {
    $sp = \App\Http\Controllers\Sites\SitePublicController::class;
    Route::get('/{slug}', [$sp, 'front'])->where('slug', '[a-z0-9-]{3,40}')->name('sites.public');
    Route::get('/{slug}/files/{file}', [$sp, 'file'])->where('slug', '[a-z0-9-]{3,40}')->whereUuid('file')->name('sites.public.file');
    Route::get('/{slug}/{page}', [$sp, 'page'])->where(['slug' => '[a-z0-9-]{3,40}', 'page' => '[a-z0-9-]{1,40}'])->name('sites.public.page');
    // Wave V, lane 10: an event page (W-1048), a form entry (W-1049) and a video of the owner's library (W-1051).
    Route::get('/{slug}/events/{event}', [$sp, 'event'])->where('slug', '[a-z0-9-]{3,40}')->whereUuid('event')->name('sites.public.event');
    Route::post('/{slug}/forms/{block}', [$sp, 'form'])->where('slug', '[a-z0-9-]{3,40}')->whereUuid('block')->middleware('throttle:30,1,sit-form')->name('sites.public.form');
    Route::get('/{slug}/videos/{file}', [$sp, 'video'])->where('slug', '[a-z0-9-]{3,40}')->whereUuid('file')->name('sites.public.video');
    // W-1035: the sitemap and the robots file of a published site.
    Route::get('/{slug}/sitemap.xml', [$sp, 'sitemap'])->where('slug', '[a-z0-9-]{3,40}')->name('sites.public.sitemap');
    Route::get('/{slug}/robots.txt', [$sp, 'robots'])->where('slug', '[a-z0-9-]{3,40}')->name('sites.public.robots');
    // W-1034: an old address of the site, with any number of parts (a WordPress post or picture).
    Route::get('/{slug}/{path}', [$sp, 'old'])->where(['slug' => '[a-z0-9-]{3,40}', 'path' => '.{1,255}'])->name('sites.public.old');
});
// W-1050: the toolkit requests of a site and how the toolkits are made and sent.
Route::get('/settings/toolkits', [\App\Http\Controllers\Personal\SitesController::class, 'toolkits'])->middleware('auth')->name('toolkits.index');
Route::middleware('auth')->prefix('settings/sites')->group(function () {
    $st = \App\Http\Controllers\Personal\SitesController::class;
    Route::get('/', [$st, 'index'])->name('sites.index');
    Route::get('/list', [$st, 'list'])->middleware('throttle:60,1,sit-list')->name('sites.list');
    Route::post('/', [$st, 'create'])->middleware('throttle:20,1,sit-create')->name('sites.create');
    // W-1034 and W-1047: bring a WordPress site or a LifterLMS course in, as drafts.
    $si = \App\Http\Controllers\Personal\SiteImportsController::class;
    Route::post('/imports', [$si, 'start'])->middleware('throttle:10,1,sit-import')->name('sites.imports.start');
    Route::get('/imports/{id}', [$si, 'show'])->whereUuid('id')->middleware('throttle:120,1,sit-import-show')->name('sites.imports.show');
    Route::get('/imports/{id}/lines', [$si, 'lines'])->whereUuid('id')->middleware('throttle:120,1,sit-import-lines')->name('sites.imports.lines');
    Route::post('/imports/{id}/media', [$si, 'media'])->whereUuid('id')->middleware('throttle:600,1,sit-import-media')->name('sites.imports.media');
    Route::post('/imports/{id}/run', [$si, 'run'])->whereUuid('id')->middleware('throttle:10,1,sit-import-run')->name('sites.imports.run');
    // W-1037: the move of a site from one box to another, in one file.
    $sm = \App\Http\Controllers\Personal\SiteMovesController::class;
    Route::get('/moves', [$sm, 'index'])->middleware('throttle:60,1,sit-move-list')->name('sites.moves.index');
    Route::post('/moves', [$sm, 'start'])->middleware('throttle:20,1,sit-move-start')->name('sites.moves.start');
    Route::get('/moves/{id}', [$sm, 'show'])->whereUuid('id')->middleware('throttle:120,1,sit-move-show')->name('sites.moves.show');
    Route::post('/moves/{id}/piece', [$sm, 'piece'])->whereUuid('id')->middleware('throttle:1200,1,sit-move-piece')->name('sites.moves.piece');
    Route::post('/moves/{id}/run', [$sm, 'run'])->whereUuid('id')->middleware('throttle:10,1,sit-move-run')->name('sites.moves.run');
    Route::post('/moves/{id}/products', [$sm, 'products'])->whereUuid('id')->middleware('throttle:10,1,sit-move-products')->name('sites.moves.products');
    Route::get('/moves/{id}/file', [$sm, 'file'])->whereUuid('id')->middleware('throttle:30,1,sit-move-file')->name('sites.moves.file');
    Route::delete('/moves/{id}', [$sm, 'destroy'])->whereUuid('id')->name('sites.moves.remove');
    Route::post('/{id}/move', [$sm, 'out'])->whereUuid('id')->middleware('throttle:10,1,sit-move-out')->name('sites.move');
    Route::get('/{id}', [$st, 'edit'])->whereUuid('id')->name('sites.edit');
    Route::get('/{id}/data', [$st, 'data'])->whereUuid('id')->middleware('throttle:60,1,sit-data')->name('sites.data');
    Route::put('/{id}', [$st, 'settings'])->whereUuid('id')->middleware('throttle:60,1,sit-save')->name('sites.settings');
    Route::delete('/{id}', [$st, 'destroy'])->whereUuid('id')->name('sites.destroy');
    Route::post('/{id}/pages', [$st, 'addPage'])->whereUuid('id')->middleware('throttle:30,1,sit-page-add')->name('sites.pages.add');
    // W-1037: one page of a large site, and more of its pictures or old addresses.
    Route::get('/{id}/pages/{page}', [$st, 'page'])->whereUuid('id')->whereUuid('page')->middleware('throttle:240,1,sit-page-read')->name('sites.pages.read');
    Route::get('/{id}/find', [$st, 'find'])->whereUuid('id')->middleware('throttle:120,1,sit-find')->name('sites.find');
    Route::put('/{id}/pages/{page}', [$st, 'savePage'])->whereUuid('id')->whereUuid('page')->middleware('throttle:60,1,sit-page-save')->name('sites.pages.save');
    Route::delete('/{id}/pages/{page}', [$st, 'removePage'])->whereUuid('id')->whereUuid('page')->name('sites.pages.remove');
    Route::put('/{id}/menu', [$st, 'menu'])->whereUuid('id')->middleware('throttle:60,1,sit-menu')->name('sites.menu');
    Route::post('/{id}/publish', [$st, 'publish'])->whereUuid('id')->middleware('throttle:30,1,sit-publish')->name('sites.publish');
    Route::post('/{id}/unpublish', [$st, 'unpublish'])->whereUuid('id')->name('sites.unpublish');
    Route::get('/{id}/preview/files/{file}', [$st, 'previewFile'])->whereUuid('id')->whereUuid('file')->middleware('throttle:240,1,sit-preview-file')->name('sites.preview.file');
    Route::get('/{id}/preview/{page?}', [$st, 'preview'])->whereUuid('id')->where('page', '[a-z0-9-]{1,40}')->middleware('throttle:60,1,sit-preview')->name('sites.preview');
    Route::post('/{id}/files', [$st, 'upload'])->whereUuid('id')->middleware('throttle:30,1,sit-upload')->name('sites.files.add');
    Route::put('/{id}/files/{file}', [$st, 'fileMedia'])->whereUuid('id')->whereUuid('file')->middleware('throttle:60,1,sit-file')->name('sites.files.media');
    Route::delete('/{id}/files/{file}', [$st, 'removeFile'])->whereUuid('id')->whereUuid('file')->name('sites.files.remove');
    Route::post('/{id}/hosts', [$st, 'addHost'])->whereUuid('id')->middleware('throttle:20,1,sit-host-add')->name('sites.hosts.add');
    // W-1037: the main host name of a site. Every other verified host name of the site redirects to it.
    Route::post('/{id}/hosts/main', [$st, 'mainHost'])->whereUuid('id')->middleware('throttle:20,1,zo-sit-host-main')->name('sites.hosts.main');
    Route::post('/{id}/hosts/{host}/check', [$st, 'checkHost'])->whereUuid('id')->whereUuid('host')->middleware('throttle:12,1,sit-host-check')->name('sites.hosts.check');
    Route::put('/{id}/hosts/{host}', [$st, 'hostShare'])->whereUuid('id')->whereUuid('host')->middleware('throttle:30,1,sit-host-share')->name('sites.hosts.share');
    Route::delete('/{id}/hosts/{host}', [$st, 'removeHost'])->whereUuid('id')->whereUuid('host')->name('sites.hosts.remove');
    // W-1035: the old addresses the owner keeps.
    Route::post('/{id}/redirects', [$st, 'addRedirect'])->whereUuid('id')->middleware('throttle:60,1,sit-redirect')->name('sites.redirects.add');
    Route::delete('/{id}/redirects/{redirect}', [$st, 'removeRedirect'])->whereUuid('id')->whereUuid('redirect')->name('sites.redirects.remove');
    Route::put('/{id}/analytics', [$st, 'analytics'])->whereUuid('id')->middleware('throttle:30,1,sit-analytics')->name('sites.analytics');
    // Wave V, lane 10: who an event is for (W-1048), the form entries (W-1049) and the edge cache (W-1053).
    Route::put('/{id}/events/{event}', [$st, 'eventRule'])->whereUuid('id')->whereUuid('event')->middleware('throttle:60,1,sit-event')->name('sites.events.rule');
    Route::post('/{id}/entries', [$st, 'formEntries'])->whereUuid('id')->middleware('throttle:60,1,sit-entries')->name('sites.entries');
    Route::delete('/{id}/entries/{entry}', [$st, 'removeFormEntry'])->whereUuid('id')->whereUuid('entry')->name('sites.entries.remove');
    Route::put('/{id}/edge', [$st, 'edge'])->whereUuid('id')->middleware('throttle:30,1,sit-edge')->name('sites.edge');
    // W-1107: the verification marks of the search services, the search data connection and the figures.
    Route::put('/{id}/search-marks', [$st, 'searchMarks'])->whereUuid('id')->middleware('throttle:30,1,sit-search-marks')->name('sites.search.marks');
    Route::put('/{id}/search-connection', [$st, 'searchConnection'])->whereUuid('id')->middleware('throttle:30,1,sit-search-conn')->name('sites.search.connection');
    // W-1050: the toolkit requests of a site, for its officers.
    Route::get('/{id}/toolkit-requests', [$st, 'toolkitRequests'])->whereUuid('id')->middleware('throttle:60,1,sit-toolkit')->name('sites.toolkit.list');
    Route::post('/{id}/toolkit-requests/import', [$st, 'toolkitImport'])->whereUuid('id')->middleware('throttle:120,1,sit-toolkit-import')->name('sites.toolkit.import');
    Route::put('/{id}/toolkit-requests/{toolkit}', [$st, 'toolkitState'])->whereUuid('id')->whereUuid('toolkit')->middleware('throttle:120,1,sit-toolkit-save')->name('sites.toolkit.state');
    Route::post('/{id}/toolkit-requests/{toolkit}/send', [$st, 'toolkitSend'])->whereUuid('id')->whereUuid('toolkit')->middleware('throttle:30,1,sit-toolkit-send')->name('sites.toolkit.send');
    // The parcel address, the way of the printing, the state of the orders, a cancelled order and the list for a print shop.
    Route::put('/{id}/toolkit-requests/{toolkit}/parcel', [$st, 'toolkitParcel'])->whereUuid('id')->whereUuid('toolkit')->middleware('throttle:120,1,sit-toolkit-parcel')->name('sites.toolkit.parcel');
    Route::post('/{id}/toolkit-requests/{toolkit}/release', [$st, 'toolkitRelease'])->whereUuid('id')->whereUuid('toolkit')->middleware('throttle:30,1,sit-toolkit-release')->name('sites.toolkit.release');
    Route::put('/{id}/toolkit-print', [$st, 'toolkitPrint'])->whereUuid('id')->middleware('throttle:30,1,sit-toolkit-print')->name('sites.toolkit.print');
    Route::post('/{id}/toolkit-print/check', [$st, 'toolkitCheck'])->whereUuid('id')->middleware('throttle:6,1,sit-toolkit-check')->name('sites.toolkit.check');
    Route::post('/{id}/toolkit-print/list', [$st, 'toolkitList'])->whereUuid('id')->middleware('throttle:12,1,sit-toolkit-list')->name('sites.toolkit.printlist');
    Route::post('/{id}/search-figures', [$st, 'searchFigures'])->whereUuid('id')->middleware('throttle:6,1,sit-search-figures')->name('sites.search.figures');
});
// Lane long-posts (W-0749): articles. /articles/<name> is the article page, open signed out for a public article; /settings/articles is the writer's page.
Route::middleware('throttle:120,1,lpo-public')->group(function () {
    $ap = \App\Http\Controllers\Articles\ArticlePublicController::class;
    Route::get('/articles/{slug}', [$ap, 'show'])->where('slug', '[a-z0-9-]{1,90}')->name('articles.public');
    Route::get('/articles/{slug}/files/{file}', [$ap, 'file'])->where('slug', '[a-z0-9-]{1,90}')->whereUuid('file')->middleware('throttle:240,1,lpo-public-file')->name('articles.public.file');
    Route::post('/articles/{slug}/mail', [$ap, 'ask'])->where('slug', '[a-z0-9-]{1,90}')->middleware('throttle:6,1,lpo-mail-ask')->name('articles.mail.ask');
    Route::post('/articles/{slug}/follow', [$ap, 'follow'])->where('slug', '[a-z0-9-]{1,90}')->middleware(['auth', 'throttle:30,1,lpo-follow-form'])->name('articles.follow.form');
    Route::get('/article-mail/{reader}/confirm', [$ap, 'confirmForm'])->whereUuid('reader')->name('articles.mail.confirm');
    Route::post('/article-mail/{reader}/confirm', [$ap, 'confirm'])->whereUuid('reader')->middleware('throttle:20,1,lpo-mail-confirm')->name('articles.mail.confirm.do');
    Route::get('/article-mail/{reader}/stop', [$ap, 'stop'])->whereUuid('reader')->middleware('throttle:20,1,lpo-mail-stop')->name('articles.mail.stop');
});
Route::middleware('auth')->prefix('settings/articles')->group(function () {
    $ar = \App\Http\Controllers\Personal\ArticlesController::class;
    Route::get('/', [$ar, 'index'])->name('articles.index');
    Route::get('/data', [$ar, 'data'])->middleware('throttle:60,1,lpo-data')->name('articles.data');
    Route::get('/followers', [$ar, 'followers'])->middleware('throttle:60,1,lpo-followers')->name('articles.followers');
    Route::get('/following', [$ar, 'following'])->middleware('throttle:60,1,lpo-following')->name('articles.following');
    Route::post('/follow', [$ar, 'follow'])->middleware('throttle:30,1,lpo-follow')->name('articles.follow');
    Route::delete('/follow', [$ar, 'unfollow'])->middleware('throttle:30,1,lpo-unfollow')->name('articles.unfollow');
    Route::post('/', [$ar, 'create'])->middleware('throttle:20,1,lpo-create')->name('articles.create');
    Route::get('/{id}', [$ar, 'show'])->whereUuid('id')->middleware('throttle:60,1,lpo-show')->name('articles.show');
    Route::put('/{id}', [$ar, 'save'])->whereUuid('id')->middleware('throttle:60,1,lpo-save')->name('articles.save');
    Route::post('/{id}/publish', [$ar, 'publish'])->whereUuid('id')->middleware('throttle:20,1,lpo-publish')->name('articles.publish');
    Route::post('/{id}/unpublish', [$ar, 'unpublish'])->whereUuid('id')->middleware('throttle:20,1,lpo-unpublish')->name('articles.unpublish');
    Route::delete('/{id}', [$ar, 'destroy'])->whereUuid('id')->middleware('throttle:20,1,lpo-delete')->name('articles.destroy');
});
// Households: members, invitations and what is shared.
Route::middleware('auth')->prefix('household')->group(function () {
    $h = \App\Http\Controllers\Personal\HouseholdController::class;
    Route::get('/', [$h, 'show'])->name('household.show');
    Route::get('/list', [$h, 'list'])->name('household.list');
    Route::post('/', [$h, 'create'])->middleware('throttle:10,1');
    Route::patch('/{id}', [$h, 'rename'])->whereUuid('id');
    Route::post('/{id}/invite', [$h, 'invite'])->whereUuid('id')->middleware('throttle:20,1');
    Route::post('/{id}/respond', [$h, 'respond'])->whereUuid('id');
    Route::post('/{id}/members/{user}', [$h, 'member'])->whereUuid(['id', 'user']);
    Route::delete('/{id}/members/{user}', [$h, 'remove'])->whereUuid(['id', 'user']);
    Route::post('/{id}/spaces', [$h, 'space'])->whereUuid('id');
    // Household registration with a community, the decision rule, and who takes over as head.
    Route::get('/places', [$h, 'places'])->name('household.places');
    Route::post('/{id}/register', [$h, 'register'])->whereUuid('id')->middleware('throttle:10,1');
    Route::delete('/{id}/register', [$h, 'withdraw'])->whereUuid('id')->middleware('throttle:10,1');
    Route::post('/{id}/rule', [$h, 'rule'])->whereUuid('id');
    Route::post('/{id}/successor', [$h, 'successor'])->whereUuid('id');
});
// household-of-one lane (W-0491): after joining another household a person keeps or leaves their household of one.
Route::middleware('auth')->prefix('household/home')->group(function () {
    $hm = \App\Http\Controllers\Personal\HouseholdHomeController::class;
    Route::post('/keep', [$hm, 'keep'])->middleware('throttle:20,1,jv-hoo-home')->name('household.home.keep');
    Route::post('/leave', [$hm, 'leave'])->middleware('throttle:20,1,jv-hoo-home')->name('household.home.leave');
});
// powers-age lane (W-0715, W-0716): the powers page of a place (public), the reserved-power acts a serving member files, and household birth dates.
Route::get('/jurisdictions/{slug}/powers', [\App\Http\Controllers\Jurisdictions\PowersController::class, 'show'])->name('jurisdictions.powers');
Route::middleware('auth')->group(function () {
    Route::post('/legislatures/{legislature}/powers/{act}', [\App\Http\Controllers\Jurisdictions\PowersController::class, 'file'])
        ->whereUuid('legislature')->whereIn('act', ['war', 'allocation', 'age'])->middleware('throttle:20,1,pwa-file')->name('legislatures.powers.file');
    Route::get('/household/{id}/ages', [\App\Http\Controllers\Personal\HouseholdAgeController::class, 'show'])->whereUuid('id')->name('household.ages.show');
    Route::post('/household/{id}/ages/{user}', [\App\Http\Controllers\Personal\HouseholdAgeController::class, 'update'])
        ->whereUuid(['id', 'user'])->middleware('throttle:30,1,pwa-age-save')->name('household.ages.update');
});
// W-1113: the public record of the assistants of a community. Anyone reads it.
Route::get('/jurisdictions/{slug}/assistants', [\App\Http\Controllers\Jurisdictions\AssistantRecordController::class, 'show'])
    ->middleware('throttle:60,1,ast-record')->name('jurisdictions.assistants');
// authority-handover lane (W-0690): the handover page of a place (public), and the ask, vote, board, complete and undo actions.
Route::get('/jurisdictions/{slug}/handover', [\App\Http\Controllers\Jurisdictions\AuthorityHandoverController::class, 'show'])
    ->middleware('throttle:60,1,ahv-page')->name('jurisdictions.handover');
Route::middleware('auth')->group(function () {
    $ahv = \App\Http\Controllers\Jurisdictions\AuthorityHandoverController::class;
    Route::post('/jurisdictions/{slug}/handover/ask', [$ahv, 'ask'])->middleware('throttle:10,1,ahv-ask')->name('jurisdictions.handover.ask');
    Route::post('/handovers/{id}/vote', [$ahv, 'vote'])->whereUuid('id')->middleware('throttle:20,1,ahv-vote')->name('handovers.vote');
    Route::post('/handovers/{id}/board', [$ahv, 'board'])->whereUuid('id')->middleware('throttle:20,1,ahv-board')->name('handovers.board');
    Route::post('/handovers/{id}/complete', [$ahv, 'complete'])->whereUuid('id')->middleware('throttle:20,1,ahv-complete')->name('handovers.complete');
    Route::post('/handovers/{id}/undo', [$ahv, 'undo'])->whereUuid('id')->middleware('throttle:20,1,ahv-undo')->name('handovers.undo');
});
// Household invite links: the head makes and cancels a one-time link for a person with no account yet.
Route::middleware('auth')->prefix('household/{id}/links')->group(function () {
    $h = \App\Http\Controllers\Personal\HouseholdController::class;
    Route::post('/', [$h, 'link'])->whereUuid('id')->middleware('throttle:20,1')->name('household.links.store');
    Route::delete('/{link}', [$h, 'cancelLink'])->whereUuid(['id', 'link'])->name('household.links.destroy');
});
// Household files: every member reads and downloads; a member who is not a guest adds; the uploader or the head renames and deletes.
Route::middleware('auth')->prefix('household/{id}/files')->group(function () {
    $f = \App\Http\Controllers\Personal\HouseholdFilesController::class;
    Route::get('/', [$f, 'index'])->whereUuid('id')->name('household.files.index');
    Route::post('/', [$f, 'store'])->whereUuid('id')->middleware('throttle:30,1')->name('household.files.store');
    Route::get('/{file}', [$f, 'download'])->whereUuid(['id', 'file'])->name('household.files.download');
    Route::patch('/{file}', [$f, 'rename'])->whereUuid(['id', 'file'])->name('household.files.rename');
    Route::delete('/{file}', [$f, 'destroy'])->whereUuid(['id', 'file'])->name('household.files.destroy');
});
// Household kit (household-kit lane, W-0493): answers to proposals, the organization toolkit switch, and succession triggers.
Route::middleware('auth')->prefix('household/{id}/kit')->group(function () {
    $k = \App\Http\Controllers\Personal\HouseholdKitController::class;
    Route::post('/proposals/{proposal}/agree', [$k, 'agree'])->whereUuid(['id', 'proposal'])->middleware('throttle:30,1,jv-hkt-answer')->name('household.kit.agree');
    Route::post('/proposals/{proposal}/refuse', [$k, 'refuse'])->whereUuid(['id', 'proposal'])->middleware('throttle:30,1,jv-hkt-answer')->name('household.kit.refuse');
    Route::post('/toolkit', [$k, 'toolkit'])->whereUuid('id')->middleware('throttle:20,1,jv-hkt-toolkit')->name('household.kit.toolkit');
    Route::post('/succession', [$k, 'name'])->whereUuid('id')->middleware('throttle:20,1,jv-hkt-succession')->name('household.kit.succession.store');
    Route::delete('/succession/{trigger}', [$k, 'drop'])->whereUuid(['id', 'trigger'])->name('household.kit.succession.destroy');
    Route::post('/succession/{trigger}/record', [$k, 'record'])->whereUuid(['id', 'trigger'])->middleware('throttle:20,1,jv-hkt-succession')->name('household.kit.succession.record');
    Route::post('/succession/{trigger}/cancel', [$k, 'cancel'])->whereUuid(['id', 'trigger'])->name('household.kit.succession.cancel');
    Route::post('/succession/{trigger}/hand-over', [$k, 'handOver'])->whereUuid(['id', 'trigger'])->middleware('throttle:20,1,jv-hkt-succession')->name('household.kit.succession.hand-over');
});
// household-rules lane (W-0719): one person or two people per household setting, the request time, and asking a second adult to go ahead.
Route::middleware('auth')->prefix('household/{id}/rules')->group(function () {
    $hr = \App\Http\Controllers\Personal\HouseholdRulesController::class;
    Route::post('/', [$hr, 'save'])->whereUuid('id')->middleware('throttle:30,1,jv-hrl-save')->name('household.rules.save');
    Route::post('/days', [$hr, 'days'])->whereUuid('id')->middleware('throttle:30,1,jv-hrl-save')->name('household.rules.days');
    Route::post('/ask', [$hr, 'ask'])->whereUuid('id')->middleware('throttle:20,1,jv-hrl-ask')->name('household.rules.ask');
});
// household-rules lane (W-0720): the agent and holders of the credentials task grant and withdraw use of the organization's credentials.
Route::middleware('auth')->prefix('organizations/{organization}/credential-grants')->group(function () {
    $ocg = \App\Http\Controllers\Organizations\OrgCredentialGrantsController::class;
    Route::get('/', [$ocg, 'index'])->whereUuid('organization')->middleware('throttle:60,1,jv-hrl-ocg-read')->name('organizations.credential-grants.index');
    Route::post('/', [$ocg, 'store'])->whereUuid('organization')->middleware('throttle:30,1,jv-hrl-ocg-save')->name('organizations.credential-grants.store');
    Route::delete('/{grant}', [$ocg, 'destroy'])->whereUuid(['organization', 'grant'])->middleware('throttle:30,1,jv-hrl-ocg-save')->name('organizations.credential-grants.destroy');
});
// household-two-box lane (W-0618): proposals of households on other nodes for this person, and members who live on other nodes.
Route::middleware('auth')->prefix('household')->group(function () {
    $x = \App\Http\Controllers\Personal\HouseholdAcrossController::class;
    Route::get('/across', [$x, 'show'])->name('household.across.show');
    Route::post('/across/votes/{vote}/answer', [$x, 'answer'])->whereUuid('vote')->middleware('throttle:30,1,jv-htb-answer')->name('household.across.answer');
    Route::post('/{id}/across/members', [$x, 'admit'])->whereUuid('id')->middleware('throttle:20,1,jv-htb-admit')->name('household.across.admit');
});
// W-0667: the home cut-over list. Each device of the home is moved only after it was seen working on this box.
Route::middleware('auth')->prefix('household/cutover')->group(function () {
    $hc = \App\Http\Controllers\Personal\HomeCutoverController::class;
    Route::get('/', [$hc, 'page'])->name('household.cutover');
    Route::get('/data', [$hc, 'data'])->middleware('throttle:60,1,hco-data')->name('household.cutover.data');
    Route::post('/', [$hc, 'store'])->middleware('throttle:30,1,hco-save')->name('household.cutover.store');
    Route::put('/{device}/seen', [$hc, 'seen'])->whereUuid('device')->middleware('throttle:60,1,hco-save')->name('household.cutover.seen');
    Route::post('/{device}/check', [$hc, 'check'])->whereUuid('device')->middleware('throttle:20,1,hco-check')->name('household.cutover.check');
    Route::put('/{device}/moved', [$hc, 'moved'])->whereUuid('device')->middleware('throttle:60,1,hco-save')->name('household.cutover.moved');
    Route::delete('/{device}', [$hc, 'destroy'])->whereUuid('device')->middleware('throttle:30,1,hco-save')->name('household.cutover.destroy');
});
// room-behaviour lane (W-0560, W-0562, W-0563): the rooms of a household with their screens, microphones and speakers, each room's rules, and the room state a screen shows.
Route::middleware('auth')->prefix('household/rooms')->group(function () {
    $rm = \App\Http\Controllers\Personal\HomeRoomsController::class;
    Route::get('/', [$rm, 'show'])->name('household.rooms.show');
    Route::get('/screen', [$rm, 'screen'])->middleware('throttle:120,1,jv-rmb-screen')->name('household.rooms.screen');
    Route::post('/', [$rm, 'store'])->middleware('throttle:30,1,jv-rmb-save')->name('household.rooms.store');
    Route::patch('/{room}', [$rm, 'update'])->whereUuid('room')->middleware('throttle:60,1,jv-rmb-save')->name('household.rooms.update');
    Route::delete('/{room}', [$rm, 'destroy'])->whereUuid('room')->middleware('throttle:30,1,jv-rmb-save')->name('household.rooms.destroy');
    Route::post('/{room}/devices', [$rm, 'addDevice'])->whereUuid('room')->middleware('throttle:60,1,jv-rmb-save')->name('household.rooms.devices.store');
    Route::delete('/{room}/devices/{device}', [$rm, 'removeDevice'])->whereUuid(['room', 'device'])->middleware('throttle:60,1,jv-rmb-save')->name('household.rooms.devices.destroy');
});
// Organization assets (W-0603): members read the calendars, task lists, notes, files and media libraries an organization owns; an officer adds and removes.
Route::middleware('auth')->prefix('organizations')->group(function () {
    $a = \App\Http\Controllers\Organizations\OrgAssetsController::class;
    Route::get('/assets/mine', [$a, 'mine'])->name('organizations.assets.mine');
    Route::get('/{organization}/assets', [$a, 'index'])->whereUuid('organization')->name('organizations.assets.index');
    Route::post('/{organization}/assets', [$a, 'store'])->whereUuid('organization')->middleware('throttle:30,1,jv-oas-save')->name('organizations.assets.store');
    Route::get('/{organization}/assets/files/{file}', [$a, 'file'])->whereUuid(['organization', 'file'])->name('organizations.assets.file');
    Route::post('/{organization}/assets/{kind}/{id}/items', [$a, 'storeItem'])->whereUuid(['organization', 'id'])->whereIn('kind', ['calendar', 'task_list', 'media_library'])->middleware('throttle:60,1,jv-oas-item')->name('organizations.assets.items.store');
    Route::delete('/{organization}/assets/{kind}/{id}', [$a, 'destroy'])->whereUuid(['organization', 'id'])->whereIn('kind', ['calendar', 'task_list', 'note', 'file', 'media_library', 'event', 'task'])->name('organizations.assets.destroy');
});
// Lane org-accounts (W-0641): outside accounts connected in the name of an organization; members read the list, officers connect, change, remove and read the use log.
Route::middleware('auth')->prefix('organizations/{organization}/accounts')->group(function () {
    $oac = \App\Http\Controllers\Organizations\OrgAccountsController::class;
    Route::get('/', [$oac, 'index'])->whereUuid('organization')->middleware('throttle:60,1,oac-read')->name('organizations.accounts.index');
    Route::post('/', [$oac, 'store'])->whereUuid('organization')->middleware('throttle:20,1,oac-save')->name('organizations.accounts.store');
    Route::get('/{account}/connect', [$oac, 'connect'])->whereUuid(['organization', 'account'])->middleware('throttle:20,1,oac-connect')->name('organizations.accounts.connect');
    Route::patch('/{account}', [$oac, 'update'])->whereUuid(['organization', 'account'])->middleware('throttle:30,1,oac-save')->name('organizations.accounts.update');
    Route::delete('/{account}', [$oac, 'destroy'])->whereUuid(['organization', 'account'])->middleware('throttle:20,1,oac-save')->name('organizations.accounts.destroy');
    Route::post('/{account}/check', [$oac, 'check'])->whereUuid(['organization', 'account'])->middleware('throttle:20,1,oac-check')->name('organizations.accounts.check');
    Route::get('/{account}/log', [$oac, 'log'])->whereUuid(['organization', 'account'])->middleware('throttle:60,1,oac-log')->name('organizations.accounts.log');
    // Lane guide-core: the lists of the guided setup (Pages, channels), read through the organization's own account.
    Route::get('/{account}/choices', [$oac, 'choices'])->whereUuid(['organization', 'account'])->middleware('throttle:60,1,oac-choices')->name('organizations.accounts.choices');
});
// Lane follower-counts: "Our reach" of an organization, and "My reach" of the signed-in person.
Route::middleware('auth')->group(function () {
    $flc = \App\Http\Controllers\Followers\FollowerCountsController::class;
    Route::prefix('organizations/{organization}/reach')->whereUuid('organization')->group(function () use ($flc) {
        Route::get('/', [$flc, 'index'])->middleware('throttle:60,1,flc-list')->name('organizations.reach');
        Route::post('/', [$flc, 'store'])->middleware('throttle:10,1,flc-read')->name('organizations.reach.follow');
        Route::post('/{id}/read', [$flc, 'read'])->whereUuid('id')->middleware('throttle:10,1,flc-read')->name('organizations.reach.read');
        Route::patch('/{id}', [$flc, 'update'])->whereUuid('id')->middleware('throttle:30,1,flc-save')->name('organizations.reach.update');
        Route::delete('/{id}', [$flc, 'destroy'])->whereUuid('id')->middleware('throttle:30,1,flc-save')->name('organizations.reach.stop');
    });
    Route::prefix('connections/reach')->group(function () use ($flc) {
        Route::get('/', [$flc, 'index'])->middleware('throttle:60,1,flc-list')->name('connections.reach');
        Route::post('/{id}/read', [$flc, 'read'])->whereUuid('id')->middleware('throttle:10,1,flc-read')->name('connections.reach.read');
        Route::patch('/{id}', [$flc, 'update'])->whereUuid('id')->middleware('throttle:30,1,flc-save')->name('connections.reach.update');
    });
});
// Lane body-homes (W-0624): the menu entries of a person's households and organizations, and the parts their home pages add.
Route::middleware('auth')->group(function () {
    $bh = \App\Http\Controllers\Bodies\BodyHomeController::class;
    Route::get('/homes/menu', [$bh, 'menu'])->name('bodies.menu');
    Route::get('/household/{id}/home', [$bh, 'household'])->whereUuid('id')->name('bodies.household');
    Route::get('/organizations/mine', [$bh, 'organizations'])->name('bodies.organizations');
    Route::get('/organizations/{organization}/members', [$bh, 'members'])->whereUuid('organization')->name('bodies.organization.members');
});
// W-1045: membership levels, a member list from a CSV file, and the offers a person answers.
Route::middleware('auth')->group(function () {
    $ml = \App\Http\Controllers\Organizations\OrgMemberLevelsController::class;
    Route::get('/organizations/{organization}/levels', [$ml, 'index'])->whereUuid('organization')->name('organizations.levels');
    Route::post('/organizations/{organization}/levels', [$ml, 'store'])->whereUuid('organization')->middleware('throttle:30,1,org-levels')->name('organizations.levels.store');
    Route::post('/organizations/{organization}/members/import', [$ml, 'import'])->whereUuid('organization')->middleware('throttle:10,1,org-member-import')->name('organizations.members.import');
    Route::get('/membership-offers', [$ml, 'offers'])->name('membership.offers');
    Route::post('/membership-offers/{offer}/accept', [$ml, 'accept'])->whereUuid('offer')->middleware('throttle:30,1,org-offer')->name('membership.offers.accept');
    Route::post('/membership-offers/{offer}/decline', [$ml, 'decline'])->whereUuid('offer')->middleware('throttle:30,1,org-offer')->name('membership.offers.decline');
    // Wave W (W-1095 to W-1101): the card, the seats, the levels a joiner reads, the report and the reason on leaving.
    Route::get('/organizations/{organization}/join-levels', [$ml, 'joinLevels'])->whereUuid('organization')->middleware('throttle:120,1,org-join-levels')->name('organizations.join-levels');
    Route::put('/organizations/{organization}/levels/{level}', [$ml, 'update'])->whereUuid(['organization', 'level'])->middleware('throttle:60,1,org-levels')->name('organizations.levels.update');
    // W-1104: the price of a level, by place or chosen by the member, and the dues a member pays at the organization's own provider.
    Route::get('/organizations/{organization}/level-dues', [$ml, 'dues'])->whereUuid('organization')->middleware('throttle:120,1,org-dues')->name('organizations.level-dues');
    Route::post('/organizations/{organization}/level-dues/pay', [$ml, 'payDues'])->whereUuid('organization')->middleware('throttle:10,1,org-dues-pay')->name('organizations.level-dues.pay');
    Route::post('/organizations/{organization}/level-dues/stop', [$ml, 'stopDues'])->whereUuid('organization')->middleware('throttle:10,1,org-dues-stop')->name('organizations.level-dues.stop');
    Route::get('/organizations/{organization}/level-prices', [$ml, 'levelPrices'])->whereUuid('organization')->middleware('throttle:60,1,org-level-prices')->name('organizations.level-prices');
    Route::put('/organizations/{organization}/levels/{level}/price', [$ml, 'savePrice'])->whereUuid(['organization', 'level'])->middleware('throttle:60,1,org-levels')->name('organizations.levels.price');
    Route::delete('/organizations/{organization}/levels/{level}/price', [$ml, 'clearPrice'])->whereUuid(['organization', 'level'])->name('organizations.levels.price.clear');
    // W-1105: the link of a member that invites others, and the switch and the counts for an officer.
    Route::get('/organizations/{organization}/my-link', [$ml, 'myLink'])->whereUuid('organization')->middleware('throttle:120,1,org-my-link')->name('organizations.my-link');
    Route::post('/organizations/{organization}/my-link', [$ml, 'makeMyLink'])->whereUuid('organization')->middleware('throttle:10,1,org-my-link-make')->name('organizations.my-link.make');
    Route::get('/organizations/{organization}/referrals', [$ml, 'referrals'])->whereUuid('organization')->middleware('throttle:60,1,org-referrals')->name('organizations.referrals');
    Route::put('/organizations/{organization}/referrals', [$ml, 'allowLinks'])->whereUuid('organization')->middleware('throttle:20,1,org-referrals-set')->name('organizations.referrals.allow');
    Route::get('/organizations/{organization}/level-members', [$ml, 'levelMembers'])->whereUuid('organization')->middleware('throttle:60,1,org-level-members')->name('organizations.level-members');
    Route::put('/organizations/{organization}/members/{user}/level', [$ml, 'memberLevel'])->whereUuid(['organization', 'user'])->middleware('throttle:60,1,org-levels')->name('organizations.members.level');
    Route::get('/organizations/{organization}/card', [$ml, 'card'])->whereUuid('organization')->middleware('throttle:120,1,org-card')->name('organizations.card');
    Route::post('/organizations/{organization}/leave', [$ml, 'leave'])->whereUuid('organization')->middleware('throttle:10,1,org-leave')->name('organizations.leave');
    Route::get('/organizations/{organization}/leave-notes', [$ml, 'leaveNotes'])->whereUuid('organization')->middleware('throttle:60,1,org-leave-notes')->name('organizations.leave-notes');
    Route::get('/organizations/{organization}/member-report', [$ml, 'report'])->whereUuid('organization')->middleware('throttle:60,1,org-member-report')->name('organizations.member-report');
    Route::get('/organizations/{organization}/seats', [$ml, 'seats'])->whereUuid('organization')->middleware('throttle:120,1,org-seats')->name('organizations.seats');
    Route::post('/organizations/{organization}/seats', [$ml, 'openSeats'])->whereUuid('organization')->middleware('throttle:20,1,org-seats-save')->name('organizations.seats.open');
    Route::post('/organizations/{organization}/seats/give', [$ml, 'giveSeat'])->whereUuid('organization')->middleware('throttle:30,1,org-seats-save')->name('organizations.seats.give');
    Route::delete('/organizations/{organization}/seats/{seat}', [$ml, 'takeSeat'])->whereUuid(['organization', 'seat'])->middleware('throttle:30,1,org-seats-save')->name('organizations.seats.take');
    // W-1106: a Discord role given and taken with a membership level.
    $dr = \App\Http\Controllers\Organizations\OrgDiscordRolesController::class;
    Route::get('/organizations/{organization}/discord-roles', [$dr, 'show'])->whereUuid('organization')->middleware('throttle:120,1,org-discord')->name('organizations.discord-roles');
    Route::get('/organizations/{organization}/discord-roles/choices', [$dr, 'choices'])->whereUuid('organization')->middleware('throttle:60,1,org-discord-choices')->name('organizations.discord-roles.choices');
    Route::put('/organizations/{organization}/discord-roles/me', [$dr, 'mine'])->whereUuid('organization')->middleware('throttle:20,1,org-discord-save')->name('organizations.discord-roles.mine');
    Route::put('/organizations/{organization}/discord-roles/levels/{level}', [$dr, 'level'])->whereUuid(['organization', 'level'])->middleware('throttle:30,1,org-discord-save')->name('organizations.discord-roles.level');
    Route::post('/organizations/{organization}/discord-roles/check', [$dr, 'check'])->whereUuid('organization')->middleware('throttle:6,1,org-discord-check')->name('organizations.discord-roles.check');
    // W-1114: groups and rooms of an organization, and the setup of both from a Discord server.
    Route::prefix('/organizations/{organization}')->whereUuid(['organization', 'group', 'member', 'room', 'setup', 'link'])->group(function () {
        $og = \App\Http\Controllers\Organizations\OrgGroupsController::class;
        Route::get('/groups', [$og, 'show'])->middleware('throttle:120,1,org-groups')->name('organizations.groups');
        Route::post('/groups', [$og, 'create'])->middleware('throttle:60,1,org-groups-save')->name('organizations.groups.create');
        Route::put('/groups/{group}', [$og, 'change'])->middleware('throttle:60,1,org-groups-save')->name('organizations.groups.change');
        Route::delete('/groups/{group}', [$og, 'remove'])->middleware('throttle:60,1,org-groups-save')->name('organizations.groups.remove');
        Route::get('/groups/{group}/members', [$og, 'members'])->middleware('throttle:120,1,org-group-members')->name('organizations.groups.members');
        Route::put('/groups/{group}/members/{member}', [$og, 'add'])->middleware('throttle:120,1,org-group-people')->name('organizations.groups.members.add');
        Route::delete('/groups/{group}/members/{member}', [$og, 'take'])->middleware('throttle:120,1,org-group-people')->name('organizations.groups.members.take');
        Route::post('/rooms', [$og, 'createRoom'])->middleware('throttle:60,1,org-rooms-save')->name('organizations.rooms.create');
        Route::put('/rooms/{room}', [$og, 'changeRoom'])->middleware('throttle:60,1,org-rooms-save')->name('organizations.rooms.change');
        Route::delete('/rooms/{room}', [$og, 'closeRoom'])->middleware('throttle:60,1,org-rooms-save')->name('organizations.rooms.close');
        Route::post('/rooms/{room}/enter', [$og, 'enterRoom'])->middleware('throttle:60,1,org-rooms-enter')->name('organizations.rooms.enter');

        $ds = \App\Http\Controllers\Organizations\OrgDiscordSetupController::class;
        Route::get('/discord-setup', [$ds, 'show'])->middleware('throttle:120,1,org-dsetup')->name('organizations.discord-setup');
        Route::post('/discord-setup', [$ds, 'read'])->middleware('throttle:10,1,org-dsetup-read')->name('organizations.discord-setup.read');
        Route::get('/discord-setup/waiting', [$ds, 'waiting'])->middleware('throttle:10,1,org-dsetup-waiting')->name('organizations.discord-setup.waiting');
        Route::post('/discord-setup/waiting/{member}', [$ds, 'confirm'])->middleware('throttle:60,1,org-dsetup-save')->name('organizations.discord-setup.confirm');
        Route::post('/discord-setup/invite', [$ds, 'invite'])->middleware('throttle:10,1,org-dsetup-invite')->name('organizations.discord-setup.invite');
        Route::post('/discord-setup/ask', [$ds, 'ask'])->middleware('throttle:10,1,org-dsetup-invite')->name('organizations.discord-setup.ask');
        Route::post('/discord-setup/me/{way}', [$ds, 'prove'])->whereIn('way', ['code', 'check', 'account'])->middleware('throttle:20,1,org-dsetup-me')->name('organizations.discord-setup.prove');
        Route::delete('/discord-setup/links/{link}', [$ds, 'unlink'])->middleware('throttle:60,1,org-dsetup-save')->name('organizations.discord-setup.unlink');
        Route::get('/discord-setup/{setup}', [$ds, 'preview'])->middleware('throttle:120,1,org-dsetup')->name('organizations.discord-setup.preview');
        Route::put('/discord-setup/{setup}', [$ds, 'choose'])->middleware('throttle:120,1,org-dsetup-choose')->name('organizations.discord-setup.choose');
        Route::post('/discord-setup/{setup}/apply', [$ds, 'apply'])->middleware('throttle:10,1,org-dsetup-apply')->name('organizations.discord-setup.apply');
        Route::delete('/discord-setup/{setup}', [$ds, 'forget'])->middleware('throttle:30,1,org-dsetup-save')->name('organizations.discord-setup.forget');
    });
});
// W-1120: who gets the credit when a person signs up at an outside service: the choice of the person, the codes and the
// default of this box (its owner), and the codes of an organization (an officer).
Route::middleware('auth')->group(function () {
    $suc = \App\Http\Controllers\Personal\SignupCreditsController::class;
    Route::get('/settings/sign-up-credits', [$suc, 'show'])->middleware('throttle:120,1,suc-show')->name('settings.signup-credits');
    Route::put('/settings/sign-up-credits/choice', [$suc, 'choose'])->middleware('throttle:60,1,suc-choose')->name('settings.signup-credits.choice');
    Route::put('/settings/sign-up-credits/default', [$suc, 'setDefault'])->middleware('throttle:30,1,suc-default')->name('settings.signup-credits.default');
    Route::put('/settings/sign-up-credits/code', [$suc, 'saveCode'])->middleware('throttle:30,1,suc-code')->name('settings.signup-credits.code');
    Route::put('/settings/sign-up-credits/organizations/{organization}', [$suc, 'showOrganization'])->whereUuid('organization')->middleware('throttle:30,1,suc-org')->name('settings.signup-credits.organization');
    Route::get('/organizations/{organization}/sign-up-credits', [$suc, 'organization'])->whereUuid('organization')->middleware('throttle:120,1,suc-org-show')->name('organizations.signup-credits');
    Route::put('/organizations/{organization}/sign-up-credits', [$suc, 'saveOrganizationCode'])->whereUuid('organization')->middleware('throttle:30,1,suc-org-code')->name('organizations.signup-credits.code');
});
// W-1120: the open accounts of an organization. Everybody reads them while they are open.
Route::prefix('organizations/{organization}/open-accounts')->whereUuid('organization')->group(function () {
    $obk = \App\Http\Controllers\Organizations\OpenBooksController::class;
    Route::get('/', [$obk, 'show'])->middleware('throttle:120,1,org-books')->name('organizations.books');
    Route::put('/', [$obk, 'save'])->middleware(['auth', 'throttle:20,1,org-books-save'])->name('organizations.books.save');
    Route::post('/lines', [$obk, 'add'])->middleware(['auth', 'throttle:60,1,org-books-add'])->name('organizations.books.add');
    Route::delete('/lines/{entry}', [$obk, 'takeBack'])->whereUuid('entry')->middleware(['auth', 'throttle:60,1,org-books-back'])->name('organizations.books.back');
    Route::post('/read', [$obk, 'read'])->middleware(['auth', 'throttle:6,1,org-books-read'])->name('organizations.books.read');
});
// Lane org-proceedings (W-0697, W-0699): the motions, meetings and internal disputes of an organization or a household.
Route::get('/organizations/{organization}/proceedings', [\App\Http\Controllers\Proceedings\BodyProceedingsController::class, 'organization'])
    ->whereUuid('organization')->middleware('throttle:60,1,opr-read')->name('proceedings.organization');
Route::post('/organizations/{organization}/proceedings', [\App\Http\Controllers\Proceedings\BodyProceedingsController::class, 'actOrganization'])
    ->whereUuid('organization')->middleware(['auth', 'throttle:30,1,opr-act'])->name('proceedings.organization.act');
// Work row W-0892: the meetings and motions of the board of an organization.
Route::get('/organizations/{organization}/board-proceedings', [\App\Http\Controllers\Proceedings\BodyProceedingsController::class, 'board'])
    ->whereUuid('organization')->middleware('throttle:60,1,opr-read')->name('proceedings.board');
Route::post('/organizations/{organization}/board-proceedings', [\App\Http\Controllers\Proceedings\BodyProceedingsController::class, 'actBoard'])
    ->whereUuid('organization')->middleware(['auth', 'throttle:30,1,opr-act'])->name('proceedings.board.act');
// Every /household route needs sign-in (NodeSurfacePagesTest). A household that chose public shows its record to signed-in non-members.
Route::get('/household/{household}/proceedings', [\App\Http\Controllers\Proceedings\BodyProceedingsController::class, 'household'])
    ->whereUuid('household')->middleware(['auth', 'throttle:60,1,opr-read'])->name('proceedings.household');
Route::post('/household/{household}/proceedings', [\App\Http\Controllers\Proceedings\BodyProceedingsController::class, 'actHousehold'])
    ->whereUuid('household')->middleware(['auth', 'throttle:30,1,opr-act'])->name('proceedings.household.act');
// Posts with a chosen audience (W-0541): the home feed, replies, reactions, circles, hide and report.
Route::middleware('auth')->prefix('posts')->group(function () {
    $p = \App\Http\Controllers\Personal\PostsController::class;
    Route::get('/', [$p, 'page'])->name('posts.page');
    Route::get('/feed', [$p, 'feed'])->name('posts.feed');
    Route::get('/audiences', [$p, 'audiences'])->name('posts.audiences');
    Route::post('/', [$p, 'store'])->middleware('throttle:30,1,posts-store')->name('posts.store');
    Route::get('/reports', [$p, 'reports'])->name('posts.reports');
    Route::post('/reports/{report}', [$p, 'decide'])->whereUuid('report')->name('posts.reports.decide');
    Route::get('/circles', [$p, 'circles'])->name('posts.circles');
    Route::post('/circles', [$p, 'circleStore'])->middleware('throttle:20,1,posts-circle')->name('posts.circles.store');
    Route::patch('/circles/{circle}', [$p, 'circleRename'])->whereUuid('circle')->name('posts.circles.rename');
    Route::delete('/circles/{circle}', [$p, 'circleDestroy'])->whereUuid('circle')->name('posts.circles.destroy');
    Route::post('/circles/{circle}/members', [$p, 'circleAdd'])->whereUuid('circle')->middleware('throttle:30,1,posts-circle-member')->name('posts.circles.members.store');
    Route::delete('/circles/{circle}/members/{user}', [$p, 'circleRemove'])->whereUuid(['circle', 'user'])->name('posts.circles.members.destroy');
    Route::get('/{post}', [$p, 'show'])->whereUuid('post')->name('posts.show');
    Route::patch('/{post}', [$p, 'narrow'])->whereUuid('post')->name('posts.narrow');
    Route::delete('/{post}', [$p, 'destroy'])->whereUuid('post')->name('posts.destroy');
    Route::post('/{post}/replies', [$p, 'reply'])->whereUuid('post')->middleware('throttle:60,1,posts-reply')->name('posts.replies.store');
    Route::post('/{post}/react', [$p, 'react'])->whereUuid('post')->name('posts.react');
    Route::post('/{post}/hide', [$p, 'hide'])->whereUuid('post')->name('posts.hide');
    Route::delete('/{post}/hide', [$p, 'unhide'])->whereUuid('post')->name('posts.unhide');
    Route::post('/{post}/report', [$p, 'report'])->whereUuid('post')->middleware('throttle:20,1,posts-report')->name('posts.report');
});

// Lane post-kinds (W-0751): the live view of the posts page, the rooms live now that the person may enter.
Route::middleware('auth')->get('/posts/live', [\App\Http\Controllers\Personal\PostKindsController::class, 'live'])
    ->middleware('throttle:60,1,jv-pkd-live')->name('posts.live');

// Lane feed-sources (W-0752): the sources of the feed with the person's names for them, and the last choice.
Route::middleware('auth')->prefix('posts/sources')->group(function () {
    $fs = \App\Http\Controllers\Personal\FeedSourcesController::class;
    Route::get('/', [$fs, 'index'])->middleware('throttle:60,1,jv-fsr-list')->name('posts.sources');
    Route::put('/', [$fs, 'remember'])->middleware('throttle:60,1,jv-fsr-save')->name('posts.sources.remember');
});

// W-1114: the pages of the social media manager.
Route::middleware('auth')->group(function () {
    $sp = \App\Http\Controllers\Social\SocialPagesController::class;
    Route::get('/workspace/post-archive', [$sp, 'archive'])->name('workspace.post-archive');
    Route::get('/workspace/ads', [$sp, 'ads'])->name('workspace.ads');
    Route::get('/workspace/post-figures', [$sp, 'figures'])->name('workspace.post-figures');
    Route::get('/settings/open-profile', [$sp, 'openProfile'])->name('settings.open-profile');
    Route::get('/organizations/{organization}/groups-rooms', [$sp, 'rooms'])->whereUuid('organization')->name('organizations.groups-rooms');
    Route::get('/organizations/{organization}/discord', [$sp, 'discord'])->whereUuid('organization')->name('organizations.discord');
});

// W-1114: the archive of own posts from other platforms, and the export files on their way in.
Route::middleware('auth')->prefix('posts/archive')->group(function () {
    $oa = \App\Http\Controllers\Personal\OutsideArchiveController::class;
    Route::get('/', [$oa, 'index'])->middleware('throttle:120,1,jv-oa-list')->name('posts.archive');
    Route::delete('/', [$oa, 'destroyPlatform'])->middleware('throttle:60,1,jv-oa-clear')->name('posts.archive.clear');
    Route::get('/uploads', [$oa, 'uploads'])->middleware('throttle:120,1,jv-oa-uploads')->name('posts.archive.uploads');
    Route::post('/uploads', [$oa, 'begin'])->middleware('throttle:30,1,jv-oa-begin')->name('posts.archive.uploads.store');
    Route::post('/uploads/{upload}/pieces', [$oa, 'piece'])->whereUuid('upload')->middleware('throttle:1200,1,jv-oa-piece')->name('posts.archive.uploads.piece');
    Route::post('/uploads/{upload}/again', [$oa, 'again'])->whereUuid('upload')->middleware('throttle:30,1,jv-oa-again')->name('posts.archive.uploads.again');
    Route::delete('/uploads/{upload}', [$oa, 'cancel'])->whereUuid('upload')->name('posts.archive.uploads.destroy');
    Route::get('/accounts', [$oa, 'accounts'])->middleware('throttle:120,1,jv-oa-accounts')->name('posts.archive.accounts');
    Route::put('/accounts/{account}', [$oa, 'account'])->whereUuid('account')->middleware('throttle:30,1,jv-oa-account')->name('posts.archive.accounts.update');
    Route::post('/accounts/{account}/now', [$oa, 'accountNow'])->whereUuid('account')->middleware('throttle:12,1,jv-oa-account-now')->name('posts.archive.accounts.now');
    Route::get('/{post}', [$oa, 'show'])->whereUuid('post')->middleware('throttle:120,1,jv-oa-show')->name('posts.archive.show');
    Route::put('/{post}', [$oa, 'open'])->whereUuid('post')->middleware('throttle:60,1,jv-oa-open')->name('posts.archive.open');
    Route::delete('/{post}', [$oa, 'destroy'])->whereUuid('post')->middleware('throttle:120,1,jv-oa-remove')->name('posts.archive.destroy');
    Route::get('/{post}/files/{file}', [$oa, 'file'])->whereUuid(['post', 'file'])->middleware('throttle:600,1,jv-oa-file')->name('posts.archive.file');
});

// W-1114: paid ads for own posts on the owner's own ad account, and the figures of each post in each place. A stop has no throttle and waits for nothing.
Route::middleware('auth')->prefix('posts/ads')->group(function () {
    $ad = \App\Http\Controllers\Ads\AdsController::class;
    Route::get('/', [$ad, 'index'])->middleware('throttle:120,1,ads-list')->name('posts.ads');
    Route::post('/', [$ad, 'store'])->middleware('throttle:30,1,ads-save')->name('posts.ads.store');
    Route::get('/accounts/{account}', [$ad, 'choices'])->whereUuid('account')->middleware('throttle:20,1,ads-choices')->name('posts.ads.accounts.show');
    Route::put('/accounts/{account}', [$ad, 'turn'])->whereUuid('account')->middleware('throttle:30,1,ads-turn')->name('posts.ads.accounts.update');
    Route::get('/{ad}', [$ad, 'show'])->whereUuid('ad')->middleware('throttle:240,1,ads-show')->name('posts.ads.show');
    Route::put('/{ad}', [$ad, 'update'])->whereUuid('ad')->middleware('throttle:30,1,ads-save')->name('posts.ads.update');
    Route::post('/{ad}/make', [$ad, 'make'])->whereUuid('ad')->middleware('throttle:20,1,ads-make')->name('posts.ads.make');
    Route::post('/{ad}/start', [$ad, 'start'])->whereUuid('ad')->middleware('throttle:10,1,ads-start')->name('posts.ads.start');
    Route::post('/{ad}/stop', [$ad, 'stop'])->whereUuid('ad')->name('posts.ads.stop');
    Route::delete('/{ad}', [$ad, 'destroy'])->whereUuid('ad')->middleware('throttle:60,1,ads-remove')->name('posts.ads.destroy');
});
Route::middleware('auth')->prefix('posts/figures')->group(function () {
    $ad = \App\Http\Controllers\Ads\AdsController::class;
    Route::get('/', [$ad, 'figures'])->middleware('throttle:120,1,ads-figures')->name('posts.figures');
    Route::post('/{post}', [$ad, 'read'])->whereUuid('post')->middleware('throttle:60,1,ads-read')->name('posts.figures.read');
});

// W-1114: the repost of an archived post or a feed post. It only fills drafts of the outside posts queue.
Route::middleware('auth')->prefix('posts/repost')->group(function () {
    $oa = \App\Http\Controllers\Personal\OutsideArchiveController::class;
    Route::get('/', [$oa, 'repostPreview'])->middleware('throttle:60,1,jv-oa-repost-look')->name('posts.repost');
    Route::post('/', [$oa, 'repost'])->middleware('throttle:30,1,jv-oa-repost')->name('posts.repost.store');
});

// Lane posts-reach (W-0541): files of a post read only by its audience, and posts kept from linked nodes.
Route::middleware('auth')->prefix('posts')->group(function () {
    $pr = \App\Http\Controllers\Personal\PostReachController::class;
    // W-0827: a person brings their own posts in from the export file of another platform, at the original dates.
    Route::post('/import', [\App\Http\Controllers\Personal\PostImportController::class, 'store'])->middleware('throttle:6,1,jv-post-import')->name('posts.import');
    Route::get('/linked', [$pr, 'linked'])->name('posts.linked');
    Route::post('/linked/pull', [$pr, 'pull'])->middleware('throttle:10,1,jv-prc-pull')->name('posts.linked.pull');
    Route::get('/linked/{copy}/files/{file}', [$pr, 'linkedFile'])->whereUuid(['copy', 'file'])->middleware('throttle:120,1,jv-prc-linked-file')->name('posts.linked.file');
    Route::post('/circles/{circle}/links', [$pr, 'circleAdd'])->whereUuid('circle')->middleware('throttle:30,1,jv-prc-circle-link')->name('posts.circles.links.store');
    Route::delete('/circles/{circle}/links/{link}', [$pr, 'circleRemove'])->whereUuid(['circle', 'link'])->name('posts.circles.links.destroy');
    Route::post('/{post}/files', [$pr, 'upload'])->whereUuid('post')->middleware('throttle:30,1,jv-prc-upload')->name('posts.files.store');
    Route::get('/{post}/files/{file}', [$pr, 'file'])->whereUuid(['post', 'file'])->name('posts.files.show');
    Route::delete('/{post}/files/{file}', [$pr, 'removeFile'])->whereUuid(['post', 'file'])->name('posts.files.destroy');
});

// Lane media-copies (W-0754): which nodes hold a copy of your post media, "ask them to remove it now", and the copy store of this node.
Route::middleware('auth')->prefix('settings/post-copies')->group(function () {
    $mdc = \App\Http\Controllers\Personal\PostCopiesController::class;
    Route::get('/', [$mdc, 'page'])->name('settings.post-copies');
    Route::get('/data', [$mdc, 'data'])->middleware('throttle:60,1,jv-mdc-data')->name('settings.post-copies.data');
    Route::put('/', [$mdc, 'save'])->middleware('throttle:20,1,jv-mdc-save')->name('settings.post-copies.save');
    Route::post('/posts/{post}/remove', [$mdc, 'remove'])->whereUuid('post')->middleware('throttle:20,1,jv-mdc-remove')->name('settings.post-copies.remove');
});

// Shared display: the person picker, unlock by display PIN or passkey, guest mode, and the person's own display PIN.
Route::middleware('auth')->prefix('display')->group(function () {
    $d = \App\Http\Controllers\Personal\DisplayController::class;
    Route::get('/', [$d, 'show'])->name('display.picker');
    Route::get('/people', [$d, 'people'])->middleware('throttle:60,1,jv-display-people')->name('display.people');
    Route::post('/unlock', [$d, 'unlock'])->middleware('throttle:30,1,jv-display-unlock')->name('display.unlock');
    Route::post('/passkey/options', [$d, 'passkeyOptions'])->middleware('throttle:20,1,jv-display-passkey-options')->name('display.passkey.options');
    Route::post('/passkey', [$d, 'passkey'])->middleware('throttle:20,1,jv-display-passkey')->name('display.passkey');
    Route::post('/guest', [$d, 'guest'])->middleware('throttle:20,1,jv-display-guest')->name('display.guest.start');
    Route::get('/guest', [$d, 'guestPage'])->name('display.guest');
    Route::get('/guest/data', [$d, 'guestData'])->middleware('throttle:60,1,jv-display-guest-data')->name('display.guest.data');
    Route::post('/guest/leave', [$d, 'leaveGuest'])->name('display.guest.leave');
    Route::put('/pin', [$d, 'setPin'])->middleware('throttle:10,1,jv-display-pin')->name('display.pin.set');
    Route::delete('/pin', [$d, 'clearPin'])->name('display.pin.clear');
    // The idle timer: the wait, the lock when nobody used the display, and the operator's setting.
    Route::get('/idle', [$d, 'idle'])->middleware('throttle:60,1,jv-display-idle')->name('display.idle');
    Route::post('/idle/lock', [$d, 'idleLock'])->middleware('throttle:20,1,jv-display-idle-lock')->name('display.idle.lock');
    Route::put('/idle', [$d, 'setIdle'])->middleware('throttle:10,1,jv-display-idle-set')->name('display.idle.set');
});

// The display shell (W-0555): the display home page, tab groups, the app launcher, alerts and the device panel.
Route::middleware('auth')->prefix('display')->group(function () {
    $s = \App\Http\Controllers\Personal\DisplayShellController::class;
    Route::get('/home', [$s, 'home'])->name('display.home');
    Route::get('/shell', [$s, 'state'])->middleware('throttle:60,1,jv-scp-state')->name('display.shell');
    Route::post('/shell/groups', [$s, 'createGroup'])->middleware('throttle:30,1,jv-scp-group-new')->name('display.shell.groups.create');
    Route::put('/shell/groups/order', [$s, 'orderGroups'])->middleware('throttle:60,1,jv-scp-group-order')->name('display.shell.groups.order');
    Route::put('/shell/groups/{id}', [$s, 'updateGroup'])->whereUuid('id')->middleware('throttle:60,1,jv-scp-group-save')->name('display.shell.groups.update');
    Route::delete('/shell/groups/{id}', [$s, 'closeGroup'])->whereUuid('id')->middleware('throttle:30,1,jv-scp-group-close')->name('display.shell.groups.close');
    Route::get('/shell/alerts', [$s, 'alerts'])->middleware('throttle:60,1,jv-scp-alerts')->name('display.shell.alerts');
    Route::get('/shell/alerts/history', [$s, 'alertHistory'])->middleware('throttle:30,1,jv-scp-alert-history')->name('display.shell.alerts.history');
    Route::post('/shell/alerts', [$s, 'raiseAlert'])->middleware('throttle:10,1,jv-scp-alert-raise')->name('display.shell.alerts.raise');
    Route::post('/shell/alerts/{id}/dismiss', [$s, 'dismissAlert'])->whereUuid('id')->middleware('throttle:60,1,jv-scp-alert-dismiss')->name('display.shell.alerts.dismiss');
    Route::get('/shell/devices', [$s, 'devices'])->middleware('throttle:60,1,jv-scp-devices')->name('display.shell.devices');
    Route::post('/shell/devices/act', [$s, 'deviceAct'])->middleware('throttle:60,1,jv-scp-device-act')->name('display.shell.devices.act');
});

// Lane display-box (W-0740, W-0741): the touch settings of displays, and the USB drives and Bluetooth of the display box.
Route::middleware('auth')->prefix('display/box')->group(function () {
    $dbx = \App\Http\Controllers\Personal\DisplayBoxController::class;
    Route::get('/', [$dbx, 'page'])->name('display.box');
    Route::get('/touch', [$dbx, 'touch'])->middleware('throttle:60,1,dbx-touch')->name('display.box.touch');
    Route::put('/touch', [$dbx, 'saveTouch'])->middleware('throttle:20,1,dbx-touch-save')->name('display.box.touch.save');
    Route::get('/drives', [$dbx, 'drives'])->middleware('throttle:60,1,dbx-drives')->name('display.box.drives');
    Route::post('/drives/mount', [$dbx, 'mount'])->middleware('throttle:20,1,dbx-drive-mount')->name('display.box.drives.mount');
    Route::post('/drives/eject', [$dbx, 'eject'])->middleware('throttle:20,1,dbx-drive-eject')->name('display.box.drives.eject');
    Route::get('/drives/files', [$dbx, 'files'])->middleware('throttle:120,1,dbx-drive-files')->name('display.box.drives.files');
    Route::get('/bluetooth', [$dbx, 'bluetooth'])->middleware('throttle:60,1,dbx-bt')->name('display.box.bluetooth');
    Route::post('/bluetooth/scan', [$dbx, 'scan'])->middleware('throttle:10,1,dbx-bt-scan')->name('display.box.bluetooth.scan');
    Route::post('/bluetooth/act', [$dbx, 'btAct'])->middleware('throttle:30,1,dbx-bt-act')->name('display.box.bluetooth.act');
    Route::put('/guest-pairing', [$dbx, 'guestPairing'])->middleware('throttle:20,1,dbx-guest-pair')->name('display.box.guest_pairing');
});

// Lane box-files (W-0741): browse, play and copy the files of a USB drive of the display box, and pair a Bluetooth device with a PIN.
Route::middleware('auth')->prefix('display/box')->group(function () {
    $bxf = \App\Http\Controllers\Personal\BoxFilesController::class;
    Route::get('/drives/page', [$bxf, 'page'])->middleware('throttle:120,1,bxf-page')->name('display.box.drives.page');
    Route::get('/drives/stream', [$bxf, 'stream'])->middleware('throttle:900,1,bxf-stream')->name('display.box.drives.stream');
    Route::get('/copies', [$bxf, 'copies'])->middleware('throttle:120,1,bxf-copies')->name('display.box.copies');
    Route::post('/copies', [$bxf, 'copyStart'])->middleware('throttle:20,1,bxf-copy-start')->name('display.box.copies.start');
    Route::post('/copies/{id}/stop', [$bxf, 'copyStop'])->whereUuid('id')->middleware('throttle:30,1,bxf-copy-stop')->name('display.box.copies.stop');
    Route::post('/copies/{id}/resume', [$bxf, 'copyResume'])->whereUuid('id')->middleware('throttle:30,1,bxf-copy-resume')->name('display.box.copies.resume');
    Route::post('/bluetooth/pin', [$bxf, 'pinStart'])->middleware('throttle:10,1,bxf-pin-start')->name('display.box.bluetooth.pin');
    Route::get('/bluetooth/pin', [$bxf, 'pinState'])->middleware('throttle:240,1,bxf-pin-state')->name('display.box.bluetooth.pin.state');
    Route::post('/bluetooth/pin/answer', [$bxf, 'pinAnswer'])->middleware('throttle:30,1,bxf-pin-answer')->name('display.box.bluetooth.pin.answer');
    Route::post('/bluetooth/pin/stop', [$bxf, 'pinStop'])->middleware('throttle:30,1,bxf-pin-stop')->name('display.box.bluetooth.pin.stop');
});

// Lane people-at-screen (W-0538): each person's place on a display, who is speaking at it, and the person's own voice print.
Route::middleware('auth')->group(function () {
    $pas = \App\Http\Controllers\Personal\PeopleAtScreenController::class;
    Route::get('/display/place', [$pas, 'place'])->middleware('throttle:60,1,pas-place')->name('display.place');
    Route::put('/display/place', [$pas, 'savePlace'])->middleware('throttle:120,1,pas-place-save')->name('display.place.save');
    Route::get('/display/speaker', [$pas, 'speaker'])->middleware('throttle:120,1,pas-speaker')->name('display.speaker');
    Route::post('/display/speaker/answer', [$pas, 'answer'])->middleware('throttle:30,1,pas-speaker-answer')->name('display.speaker.answer');
    Route::get('/settings/voice-print', [$pas, 'page'])->name('settings.voice-print');
    Route::get('/settings/voice-print/data', [$pas, 'printData'])->middleware('throttle:60,1,pas-print-data')->name('settings.voice-print.data');
    Route::post('/settings/voice-print/start', [$pas, 'start'])->middleware('throttle:10,1,pas-print-start')->name('settings.voice-print.start');
    Route::post('/settings/voice-print/meetings', [$pas, 'meetings'])->middleware('throttle:20,1,pas-print-meetings')->name('settings.voice-print.meetings');
    Route::delete('/settings/voice-print', [$pas, 'delete'])->middleware('throttle:20,1,pas-print-delete')->name('settings.voice-print.delete');
});

// Lane voice-sounds (W-0731, W-0743): confirmation sounds and sentences for a person and a room, the wake words of each room box, and the sound files for a display.
Route::middleware('auth')->group(function () {
    $vsn = \App\Http\Controllers\Personal\VoiceSoundsController::class;
    Route::get('/settings/voice-sounds', [$vsn, 'page'])->name('settings.voice-sounds');
    Route::get('/settings/voice-sounds/data', [$vsn, 'data'])->middleware('throttle:60,1,jv-vsn-data')->name('settings.voice-sounds.data');
    Route::put('/settings/voice-sounds', [$vsn, 'savePerson'])->middleware('throttle:30,1,jv-vsn-save')->name('settings.voice-sounds.save');
    // Lane voice-quality: the person's speed, speech volume and voice, and one sample sentence in a voice.
    Route::put('/settings/voice-sounds/speech', [$vsn, 'saveSpeech'])->middleware('throttle:30,1,jv-vsn-speech')->name('settings.voice-sounds.speech');
    Route::post('/settings/voice-sounds/hear', [$vsn, 'hear'])->middleware('throttle:10,1,jv-vsn-hear')->name('settings.voice-sounds.hear');
    // W-0743: the word of a room box is a setting of the box; a person chooses it here and the box takes it.
    Route::put('/settings/voice-sounds/boxes/{box}/wake-word', [$vsn, 'saveWakeWord'])->where('box', '[a-f0-9]{16}')->middleware('throttle:30,1,jv-vsn-word')->name('settings.voice-sounds.wake-word');
    Route::put('/settings/voice-sounds/rooms/{room}', [$vsn, 'saveRoom'])->whereUuid('room')->middleware('throttle:30,1,jv-vsn-room')->name('settings.voice-sounds.room');
    Route::get('/voice-sounds/{name}.wav', [$vsn, 'sound'])->where('name', 'wake|acknowledge|done|error|notice|dictation_start|dictation_end')->middleware('throttle:120,1,jv-vsn-sound')->name('voice-sounds.file');
});

// Lane brain-voices (W-0732, W-0744): the voice, the spoken name, the paid mark and the keep-loaded time of each brain of the person's assistant.
Route::middleware('auth')->group(function () {
    $bvc = \App\Http\Controllers\Personal\BrainVoicesController::class;
    Route::get('/settings/assistant-voices', [$bvc, 'page'])->name('settings.assistant-voices');
    Route::get('/settings/assistant-voices/data', [$bvc, 'data'])->middleware('throttle:60,1,bvc-data')->name('settings.assistant-voices.data');
    Route::put('/settings/assistant-voices', [$bvc, 'save'])->middleware('throttle:30,1,bvc-save')->name('settings.assistant-voices.save');
});

// Lane assistant-modes (W-0733): the modes settings page, and the mode of this display by a key or by touch.
Route::middleware('auth')->group(function () {
    $amd = \App\Http\Controllers\Personal\AssistantModesController::class;
    Route::get('/settings/assistant-modes', [$amd, 'page'])->name('settings.assistant-modes');
    Route::get('/settings/assistant-modes/data', [$amd, 'data'])->middleware('throttle:60,1,amd-data')->name('settings.assistant-modes.data');
    Route::put('/settings/assistant-modes/idle', [$amd, 'setIdle'])->middleware('throttle:10,1,amd-idle')->name('settings.assistant-modes.idle');
    Route::put('/settings/assistant-modes/{key}', [$amd, 'save'])->where('key', '[a-z][a-z0-9_]{1,39}')->middleware('throttle:30,1,amd-save')->name('settings.assistant-modes.save');
    Route::delete('/settings/assistant-modes/{key}', [$amd, 'remove'])->where('key', '[a-z][a-z0-9_]{1,39}')->middleware('throttle:30,1,amd-remove')->name('settings.assistant-modes.remove');
    Route::put('/display/mode', [$amd, 'choose'])->middleware('throttle:60,1,amd-use')->name('display.mode.use');
    Route::put('/display/mode/default', [$amd, 'setDefault'])->middleware('throttle:20,1,amd-default')->name('display.mode.default');
    Route::post('/display/mode/touch', [$amd, 'touch'])->middleware('throttle:30,1,amd-touch')->name('display.mode.touch');
});

// Lane voice-join: the default mode of a room, which each of its screens follows unless the screen set its own.
Route::middleware('auth')->group(function () {
    $vcj = \App\Http\Controllers\Personal\RoomModesController::class;
    Route::get('/settings/assistant-modes/rooms', [$vcj, 'data'])->middleware('throttle:60,1,vcj-rooms')->name('settings.assistant-modes.rooms');
    Route::put('/settings/assistant-modes/rooms/{room}', [$vcj, 'setRoom'])->whereUuid('room')->middleware('throttle:30,1,vcj-room-save')->name('settings.assistant-modes.room');
    Route::delete('/display/mode/default', [$vcj, 'followRoom'])->middleware('throttle:20,1,vcj-follow')->name('display.mode.follow-room');
});

// Send to screen (W-0591): a screen takes its next act, once. The same call marks a paired screen as online.
Route::middleware('auth')->prefix('display')->group(function () {
    Route::post('/acts/take', [\App\Http\Controllers\Device\ScreenActController::class, 'take'])->middleware('throttle:120,1,jv-sts-take')->name('display.acts.take');
});

// Lane layouts-undo (W-0734, W-0735): the screens page of a display (layouts of tiles), back to the earlier layout, and undo.
Route::middleware('auth')->prefix('display')->group(function () {
    $lay = \App\Http\Controllers\Personal\DisplayLayoutController::class;
    Route::get('/screens', [$lay, 'show'])->name('display.screens');
    Route::get('/layout', [$lay, 'state'])->middleware('throttle:120,1,lay-state')->name('display.layout');
    Route::put('/layout', [$lay, 'setLayout'])->middleware('throttle:60,1,lay-set')->name('display.layout.set');
    Route::put('/layout/viewport', [$lay, 'viewport'])->middleware('throttle:60,1,lay-viewport')->name('display.layout.viewport');
    Route::put('/layout/focus', [$lay, 'focus'])->middleware('throttle:120,1,lay-focus')->name('display.layout.focus');
    Route::post('/layout/back', [$lay, 'back'])->middleware('throttle:60,1,lay-back')->name('display.layout.back');
    Route::put('/layout/tiles/{n}', [$lay, 'place'])->whereNumber('n')->middleware('throttle:60,1,lay-place')->name('display.layout.place');
    Route::delete('/layout/tiles/{n}', [$lay, 'close'])->whereNumber('n')->middleware('throttle:60,1,lay-close')->name('display.layout.close');
    Route::post('/undo', [$lay, 'undo'])->middleware('throttle:30,1,lay-undo')->name('display.undo');
});

// Room broadcasts: a person in a live room sends it out through this node's stream server.
Route::middleware('auth')->prefix('broadcasts')->group(function () {
    $b = \App\Http\Controllers\Broadcast\BroadcastController::class;
    Route::get('/', [$b, 'index'])->name('broadcasts.index');
    Route::post('/', [$b, 'start'])->middleware('throttle:20,1')->name('broadcasts.start');
    Route::get('/{id}', [$b, 'show'])->whereUuid('id')->name('broadcasts.show');
    Route::post('/{id}/chunk', [$b, 'chunk'])->whereUuid('id')->name('broadcasts.chunk');
    Route::post('/{id}/stop', [$b, 'stop'])->whereUuid('id')->name('broadcasts.stop');
    // Work row W-0545: the host of a private room lets a person whose broadcast the host ended start again.
    Route::delete('/refusals/{id}', [$b, 'allow'])->whereUuid('id')->middleware('throttle:60,1,zo-refusal')->name('broadcasts.refusals.allow');
});
// A stream sent in by another tool or node: the page that starts one, and the person's own list of broadcasts.
Route::middleware('auth')->prefix('broadcasts')->group(function () {
    $b = \App\Http\Controllers\Broadcast\BroadcastController::class;
    Route::get('/send', [$b, 'sendPage'])->name('broadcasts.send');
    Route::get('/mine', [$b, 'mine'])->name('broadcasts.mine');
    // Work row W-0544: the box a person's streams go through, and the boxes that may send through this one.
    Route::put('/repeater', [\App\Http\Controllers\Broadcast\RepeatersController::class, 'choose'])->middleware('throttle:30,1,zx-rep-choose')->name('broadcasts.repeater.choose');
    Route::post('/repeater/permissions', [\App\Http\Controllers\Broadcast\RepeatersController::class, 'permit'])->middleware('throttle:30,1,zx-rep-permit')->name('broadcasts.repeater.permit');
    Route::delete('/repeater/permissions/{id}', [\App\Http\Controllers\Broadcast\RepeatersController::class, 'withdraw'])->whereUuid('id')->middleware('throttle:30,1,zx-rep-withdraw')->name('broadcasts.repeater.withdraw');
    // Work row W-0545, between two boxes: a person asks the host of a room on another box; the host of a room here allows, refuses or ends.
    $c = \App\Http\Controllers\Broadcast\CohostsController::class;
    Route::get('/rooms', [$c, 'page'])->name('broadcasts.rooms');
    Route::get('/rooms/{id}', [$c, 'page'])->whereUuid('id')->name('broadcasts.rooms.show');
    Route::get('/cohosts', [$c, 'mine'])->middleware('throttle:120,1,zz-coh-mine')->name('broadcasts.cohosts.index');
    Route::post('/cohosts/{id}/call-token', [$c, 'pass'])->whereUuid('id')->middleware('throttle:60,1,zz-coh-pass')->name('broadcasts.cohosts.pass');
    Route::post('/cohosts', [$c, 'ask'])->middleware('throttle:20,1,zz-coh-ask')->name('broadcasts.cohosts.ask');
    Route::delete('/cohosts/{id}', [$c, 'withdraw'])->whereUuid('id')->middleware('throttle:30,1,zz-coh-withdraw')->name('broadcasts.cohosts.withdraw');
    Route::post('/cohosts/{id}/allow', [$c, 'allow'])->whereUuid('id')->middleware('throttle:60,1,zz-coh-decide')->name('broadcasts.cohosts.allow');
    Route::post('/cohosts/{id}/refuse', [$c, 'refuse'])->whereUuid('id')->middleware('throttle:60,1,zz-coh-decide')->name('broadcasts.cohosts.refuse');
    Route::post('/cohosts/{id}/end', [$c, 'end'])->whereUuid('id')->middleware('throttle:60,1,zz-coh-end')->name('broadcasts.cohosts.end');
});
// Broadcast scenes: a person's own layouts, title and name strips, and overlay picture for a room broadcast.
Route::middleware('auth')->prefix('broadcasts/scenes')->group(function () {
    $s = \App\Http\Controllers\Broadcast\BroadcastScenesController::class;
    Route::get('/', [$s, 'show'])->name('broadcasts.scenes.show');
    Route::put('/', [$s, 'save'])->middleware('throttle:60,1')->name('broadcasts.scenes.save');
    Route::get('/picture', [$s, 'picture'])->name('broadcasts.scenes.picture');
    Route::post('/picture', [$s, 'upload'])->middleware('throttle:20,1')->name('broadcasts.scenes.picture.upload');
    Route::delete('/picture', [$s, 'removePicture'])->name('broadcasts.scenes.picture.remove');
});
// Lane scheduled-stream (W-0645): scheduled broadcasts of a room. The scheduler starts and stops them.
Route::middleware('auth')->prefix('broadcasts/schedules')->group(function () {
    $sc = \App\Http\Controllers\Broadcast\BroadcastSchedulesController::class;
    Route::get('/', [$sc, 'index'])->middleware('throttle:60,1,sst-read')->name('broadcasts.schedules.index');
    Route::post('/', [$sc, 'store'])->middleware('throttle:20,1,sst-save')->name('broadcasts.schedules.store');
    Route::post('/{id}/cancel', [$sc, 'cancel'])->whereUuid('id')->middleware('throttle:30,1,sst-cancel')->name('broadcasts.schedules.cancel');
});
// Anyone with the link watches a broadcast that its owner put on this node.
// Lane qr-short-links (W-0698): the watch page opens by its short code or by the old long id.
Route::get('/live/{id}', [\App\Http\Controllers\Broadcast\BroadcastController::class, 'watch'])->where('id', \App\Support\ShortLinks::ROUTE_PATTERN)->middleware(\App\Http\Middleware\ShortLinkAddress::class.':broadcast,id')->name('live.watch');
Route::get('/live/{id}/state', [\App\Http\Controllers\Broadcast\BroadcastController::class, 'watchState'])->whereUuid('id')->middleware('throttle:60,1');

// W-0547 - people outside the mesh: a person's email and telephone threads, the reply that waits for their yes, and their channels.
Route::middleware('auth')->prefix('outside')->group(function () {
    $oc = \App\Http\Controllers\Personal\OutsideController::class;
    Route::get('/', [$oc, 'show'])->name('outside.show');
    Route::get('/list', [$oc, 'list'])->middleware('throttle:60,1,olc-list')->name('outside.list');
    // W-0547, W-0548: the ways to reach somebody, a call to a typed number, and the recent calls. The messages page and the phone page use them.
    Route::get('/ways', [$oc, 'ways'])->middleware('throttle:60,1,olc-ways')->name('outside.ways');
    Route::get('/calls', [$oc, 'calls'])->middleware('throttle:60,1,olc-calls')->name('outside.calls');
    Route::post('/call', [$oc, 'callNumber'])->middleware('throttle:20,1,olc-call-number')->name('outside.call-number');
    Route::get('/threads/{id}', [$oc, 'thread'])->whereUuid('id')->middleware('throttle:120,1,olc-thread')->name('outside.thread');
    Route::post('/threads', [$oc, 'begin'])->middleware('throttle:30,1,olc-begin')->name('outside.begin');
    Route::post('/threads/{id}/reply', [$oc, 'reply'])->whereUuid('id')->middleware('throttle:30,1,olc-reply')->name('outside.reply');
    Route::post('/threads/{id}/call', [$oc, 'call'])->whereUuid('id')->middleware('throttle:20,1,olc-call')->name('outside.call');
    Route::post('/messages/{id}/send', [$oc, 'send'])->whereUuid('id')->middleware('throttle:30,1,olc-send')->name('outside.send');
    Route::post('/messages/{id}/discard', [$oc, 'discard'])->whereUuid('id')->middleware('throttle:30,1,olc-discard')->name('outside.discard');
    Route::post('/channels', [$oc, 'saveChannel'])->middleware('throttle:20,1,olc-channel')->name('outside.channels.save');
    Route::delete('/channels/{id}', [$oc, 'removeChannel'])->whereUuid('id')->middleware('throttle:20,1,olc-channel-remove')->name('outside.channels.remove');
});

// Lane twilio-calls (W-0622) - phone numbers on the page People outside the mesh: a person's Twilio numbers, the rules for incoming calls, and voicemail for the owner only.
Route::middleware('auth')->prefix('outside/phone')->group(function () {
    $pn = \App\Http\Controllers\Personal\PhoneNumbersController::class;
    Route::post('/numbers', [$pn, 'save'])->middleware('throttle:20,1,twl-save')->name('outside.phone.save');
    Route::delete('/numbers/{id}', [$pn, 'remove'])->whereUuid('id')->middleware('throttle:20,1,twl-remove')->name('outside.phone.remove');
    Route::post('/numbers/{id}/routes', [$pn, 'routes'])->whereUuid('id')->middleware('throttle:30,1,twl-routes')->name('outside.phone.routes');
    // W-0622: "check" reads the number at Twilio. "connect" sets the addresses of this box on it.
    Route::post('/numbers/{id}/{act}', [$pn, 'provider'])->whereUuid('id')->whereIn('act', ['check', 'connect'])->middleware('throttle:20,1,twl-provider')->name('outside.phone.provider');
    // The phone assistant of a number (W-0622): its settings, and the words of one call for the owner only.
    Route::post('/numbers/{id}/assistant', [$pn, 'assistant'])->whereUuid('id')->middleware('throttle:30,1,twl-assistant')->name('outside.phone.assistant');
    Route::get('/calls/{id}/words', [$pn, 'words'])->whereUuid('id')->middleware('throttle:60,1,twl-words')->name('outside.phone.words');
    Route::get('/voicemail/{id}', [$pn, 'voicemail'])->whereUuid('id')->middleware('throttle:60,1,twl-voicemail')->name('outside.phone.voicemail');
});

Route::middleware('auth')->prefix('connections')->group(function () {
    $c = \App\Http\Controllers\Personal\ConnectionsController::class;
    Route::get('/', [$c, 'show'])->name('connections');
    Route::post('/keys', [$c, 'issueKey'])->middleware('throttle:20,1,jv-keys')->name('connections.keys.issue');
    Route::delete('/keys/{id}', [$c, 'revokeKey'])->name('connections.keys.revoke');
    Route::post('/secrets', [$c, 'storeSecret'])->middleware('throttle:30,1')->name('connections.secrets.store');
    Route::post('/secrets/{id}/reveal', [$c, 'revealSecret'])->middleware('throttle:6,1')->name('connections.secrets.reveal');
    Route::delete('/secrets/{id}', [$c, 'deleteSecret'])->name('connections.secrets.delete');
    // Owned credentials: who may use a stored secret, the use log, and a change of owner.
    Route::get('/secrets/{id}/access', [$c, 'access'])->whereUuid('id')->middleware('throttle:60,1,jv-cred-access')->name('connections.secrets.access');
    Route::post('/secrets/{id}/grants', [$c, 'grant'])->whereUuid('id')->middleware('throttle:20,1,jv-cred-grant')->name('connections.secrets.grant');
    Route::delete('/secrets/{id}/grants/{grantId}', [$c, 'revokeGrant'])->whereUuid(['id', 'grantId'])->name('connections.secrets.grant.revoke');
    Route::post('/secrets/{id}/transfer', [$c, 'transfer'])->whereUuid('id')->middleware('throttle:10,1,jv-cred-transfer')->name('connections.secrets.transfer');
    Route::post('/secrets/{id}/transfer/{verb}', [$c, 'settleTransfer'])->whereUuid('id')->whereIn('verb', ['accept', 'decline'])->name('connections.secrets.transfer.settle');
    Route::post('/drafts/{id}/approve', [$c, 'approveDraft'])->name('connections.drafts.approve');
    // Sign-in security: second factor, linked outside accounts, and the operator's sign-in providers.
    $sec = \App\Http\Controllers\Personal\SecurityController::class;
    Route::get('/security', [$sec, 'show'])->name('connections.security');
    Route::post('/security/two-factor', [$sec, 'startTwoFactor'])->middleware('throttle:6,1,jv-2fa-start')->name('connections.security.2fa.start');
    Route::post('/security/two-factor/confirm', [$sec, 'confirmTwoFactor'])->middleware('throttle:10,1,jv-2fa-confirm')->name('connections.security.2fa.confirm');
    Route::post('/security/two-factor/stop', [$sec, 'stopTwoFactor'])->middleware('throttle:6,1,jv-2fa-stop')->name('connections.security.2fa.stop');
    Route::delete('/security/identities/{id}', [$sec, 'unlink'])->whereUuid('id')->name('connections.security.unlink');
    Route::post('/security/passkeys/options', [$sec, 'passkeyOptions'])->middleware('throttle:20,1,jv-passkey-options')->name('connections.security.passkeys.options');
    Route::post('/security/passkeys', [$sec, 'addPasskey'])->middleware('throttle:10,1,jv-passkey-add')->name('connections.security.passkeys.add');
    Route::delete('/security/passkeys/{id}', [$sec, 'removePasskey'])->whereUuid('id')->name('connections.security.passkeys.remove');
    Route::delete('/security/sessions/{id?}', [$sec, 'endSession'])->whereUuid('id')->name('connections.security.sessions.end');
    Route::post('/security/reset-links', [$sec, 'issueResetLink'])->middleware('throttle:10,1,jv-reset-issue')->name('connections.security.reset');
    Route::put('/security/providers', [$sec, 'saveProvider'])->middleware('throttle:20,1,jv-sso-save')->name('connections.security.providers.save');
    Route::delete('/security/providers/{id}', [$sec, 'deleteProvider'])->whereUuid('id')->name('connections.security.providers.delete');
    $sv = \App\Http\Controllers\Personal\ServicesController::class;
    Route::get('/services', [$sv, 'show'])->name('connections.services');
    Route::get('/services/home_assistant/entities', [$sv, 'entities'])->middleware('throttle:30,1,jv-ha-entities')->name('connections.services.entities');
    Route::get('/services/{provider}/setup', [$sv, 'setup'])->name('connections.services.setup');
    Route::get('/services/{provider}/setup/choices', [$sv, 'choices'])->middleware('throttle:60,1,jv-guide-choices')->name('connections.services.setup.choices');
    Route::get('/services/{provider}/oauth/start', [$sv, 'oauthStart'])->middleware('throttle:20,1,jv-oauth-start')->name('connections.services.oauth.start');
    Route::get('/services/{provider}/oauth/callback', [$sv, 'oauthCallback'])->middleware('throttle:20,1,jv-oauth-callback')->name('connections.services.oauth.callback');
    Route::post('/services/{provider}/run/{action}', [$sv, 'run'])->middleware('throttle:30,1,jv-connector-run')->name('connections.services.run');
    Route::post('/services/{provider}/sync', [$sv, 'sync'])->middleware('throttle:6,1,jv-account-sync')->name('connections.services.sync');
    Route::put('/services/{provider}', [$sv, 'save'])->middleware('throttle:30,1')->name('connections.services.save');
    Route::post('/services/{provider}/test', [$sv, 'test'])->middleware('throttle:12,1')->name('connections.services.test');
    Route::delete('/services/{provider}', [$sv, 'remove'])->name('connections.services.remove');
    Route::post('/drafts/{id}/reject', [$c, 'rejectDraft'])->name('connections.drafts.reject');
});
// Lane many-accounts (W-0606): the names of a person's accounts for the lists, and adding one more account of a service.
Route::middleware('auth')->prefix('connections')->group(function () {
    $ma = \App\Http\Controllers\Personal\AccountsController::class;
    Route::get('/services/list', [$ma, 'names'])->middleware('throttle:120,1,jv-mac-names')->name('connections.accounts.names');
    Route::post('/accounts', [$ma, 'store'])->middleware('throttle:20,1,jv-mac-add')->name('connections.accounts.store');
});
// W-0568: a person changes or deletes a draft of their own, and opens the files of a mail. A key does not reach these.
Route::middleware('auth')->prefix('connections')->group(function () {
    $mi = \App\Http\Controllers\Personal\MailItemsController::class;
    Route::patch('/drafts/{id}', [$mi, 'updateDraft'])->whereUuid('id')->middleware('throttle:60,1,mbx-draft')->name('connections.drafts.update');
    Route::delete('/drafts/{id}', [$mi, 'deleteDraft'])->whereUuid('id')->middleware('throttle:60,1,mbx-draft-delete')->name('connections.drafts.delete');
    Route::get('/mail/{id}/files', [$mi, 'files'])->whereUuid('id')->middleware('throttle:60,1,mbx-files')->name('connections.mail.files');
    Route::get('/mail/{id}/files/{place}', [$mi, 'file'])->whereUuid('id')->whereNumber('place')->middleware('throttle:20,1,mbx-file')->name('connections.mail.file');
});
// W-0568, W-0547: the plain mailboxes (IMAP and SMTP) of the signed-in person.
Route::middleware('auth')->prefix('connections/mailboxes')->group(function () {
    $mbx = \App\Http\Controllers\Personal\MailboxController::class;
    Route::get('/', [$mbx, 'index'])->middleware('throttle:120,1,mbx-list')->name('connections.mailboxes');
    Route::post('/', [$mbx, 'store'])->middleware('throttle:12,1,mbx-add')->name('connections.mailboxes.store');
    Route::post('/{id}/copy', [$mbx, 'copy'])->whereUuid('id')->middleware('throttle:12,1,mbx-copy')->name('connections.mailboxes.copy');
    Route::patch('/{id}', [$mbx, 'update'])->whereUuid('id')->middleware('throttle:30,1,mbx-switch')->name('connections.mailboxes.update');
    Route::delete('/{id}', [$mbx, 'destroy'])->whereUuid('id')->middleware('throttle:20,1,mbx-remove')->name('connections.mailboxes.destroy');
});
// Lane setup-recipes (W-0561): the check step of a guided setup, and the guided setups of the services of the node itself.
Route::middleware('auth')->prefix('connections')->group(function () {
    $srp = \App\Http\Controllers\Personal\SetupRecipesController::class;
    Route::post('/services/{provider}/setup/check', [$srp, 'serviceCheck'])->middleware('throttle:12,1,jv-srp-service-check')->name('connections.services.setup.check');
    Route::get('/setup/{recipe}', [$srp, 'nodePage'])->where('recipe', '[a-z_]+')->name('connections.setup.node');
    Route::put('/setup/{recipe}', [$srp, 'saveMailbox'])->whereIn('recipe', ['mail_imap', 'mail_smtp'])->middleware('throttle:20,1,jv-srp-mailbox')->name('connections.setup.mailbox.save');
    Route::post('/setup/{recipe}/check', [$srp, 'nodeCheck'])->where('recipe', '[a-z_]+')->middleware('throttle:6,1,jv-srp-node-check')->name('connections.setup.node.check');
});
// W-0527: the help document of an outside service people connect (docs/guides/setup).
Route::middleware('auth')->get('/help/setup/{service}', [\App\Http\Controllers\Personal\SetupHelpController::class, 'show'])->where('service', '[a-z_]+')->name('help.setup');
// Work row W-1108: every connection of the one list (ConnectionList) with what is connected, put off and refused; the answer "later" or "no"; the code that opens one step on a phone. Taking an answer back and taking the code away have no tight throttle (escape hatch).
Route::middleware('auth')->prefix('connections')->group(function () {
    $cof = \App\Http\Controllers\Personal\ConnectionOfferController::class;
    Route::get('/offer', [$cof, 'show'])->name('connections.offer');
    Route::get('/offer/data', [$cof, 'read'])->middleware('throttle:120,1,cnl-read')->name('connections.offer.data');
    Route::put('/offer/{service}', [$cof, 'choose'])->where('service', '[a-z][a-z0-9_]{0,23}')->middleware('throttle:120,1,cnl-choose')->name('connections.offer.choose');
    Route::post('/phone', [$cof, 'phone'])->middleware('throttle:12,1,cnl-phone')->name('connections.phone');
    Route::get('/phone/{step}', [$cof, 'phoneState'])->whereUuid('step')->middleware('throttle:120,1,cnl-phone-state')->name('connections.phone.state');
    Route::delete('/phone/{step}', [$cof, 'phoneClose'])->whereUuid('step')->name('connections.phone.close');
});
// W-1118: the page Outside chats. A person links an own WhatsApp, Signal or Telegram account or an own Discord bot. The page asks again every two seconds while a code waits. Ending a sign-in and taking an account away have no tight throttle (escape hatch).
Route::middleware('auth')->prefix('connections/chats')->group(function () {
    $clk = \App\Http\Controllers\Personal\ChatLinksController::class;
    Route::get('/', [$clk, 'page'])->name('connections.chats');
    Route::get('/data', [$clk, 'data'])->middleware('throttle:60,1,clk-data')->name('connections.chats.data');
    Route::get('/needs', [$clk, 'needs'])->middleware('throttle:20,1,clk-needs')->name('connections.chats.needs');
    Route::get('/servers', [$clk, 'servers'])->middleware('throttle:30,1,clk-servers')->name('connections.chats.servers');
    Route::post('/servers/{server}', [$clk, 'bring'])->where('server', '[0-9]{5,25}')->middleware('throttle:20,1,clk-bring')->name('connections.chats.bring');
    Route::delete('/accounts/{account}', [$clk, 'unlink'])->whereUuid('account')->name('connections.chats.unlink');
    $services = array_keys(\App\Services\Matrix\Bridges\BridgeCatalog::SERVICES);
    Route::post('/{service}/link', [$clk, 'start'])->whereIn('service', $services)->middleware('throttle:12,1,clk-start')->name('connections.chats.start');
    Route::post('/{service}/wait', [$clk, 'wait'])->whereIn('service', $services)->middleware('throttle:120,1,clk-wait')->name('connections.chats.wait');
    Route::post('/{service}/answer', [$clk, 'answer'])->whereIn('service', $services)->middleware('throttle:12,1,clk-answer')->name('connections.chats.answer');
    Route::delete('/{service}/link', [$clk, 'cancel'])->whereIn('service', $services)->name('connections.chats.cancel');
    Route::delete('/{service}/stored', [$clk, 'forget'])->whereIn('service', $services)->name('connections.chats.forget');
});
// Work row W-1108: the phone side. The link of the code lasts ten minutes and works one time; it signs the phone in for that one step (KeepPhoneStep).
Route::prefix('phone-step')->group(function () {
    $pst = \App\Http\Controllers\Auth\PhoneStepController::class;
    Route::get('/', [$pst, 'show'])->name('phone-step');
    Route::get('/over', [$pst, 'over'])->name('phone-step.over');
    Route::post('/leave', [$pst, 'leave'])->name('phone-step.leave');
    Route::get('/{link}', [$pst, 'ask'])->where('link', '[A-Za-z0-9]{48}')->middleware('throttle:20,1,cnl-phone-ask')->name('phone-step.ask');
    Route::post('/{link}', [$pst, 'enter'])->where('link', '[A-Za-z0-9]{48}')->middleware('throttle:20,1,cnl-phone-enter')->name('phone-step.enter');
});
// Lane connections-scopes (W-0509): every outside service with its owner, scopes, uses and last use; stop has no throttle (escape hatch).
Route::middleware('auth')->prefix('connections')->group(function () {
    $cns = \App\Http\Controllers\Personal\ServiceScopesController::class;
    Route::get('/scopes', [$cns, 'index'])->middleware('throttle:60,1,jv-cns-list')->name('connections.scopes');
    Route::post('/services/{provider}/stop', [$cns, 'stop'])->name('connections.services.stop');
    Route::post('/services/{provider}/start', [$cns, 'start'])->middleware('throttle:30,1,jv-cns-start')->name('connections.services.start');
    Route::put('/services/{provider}/uses', [$cns, 'uses'])->middleware('throttle:30,1,jv-cns-uses')->name('connections.services.uses');
});
// Lane credential-homes (W-0681): homes for my credentials on my own linked nodes; adding one asks for the password again; remove has no throttle (escape hatch).
Route::middleware('auth')->prefix('connections/homes')->group(function () {
    $crh = \App\Http\Controllers\Personal\CredentialHomesController::class;
    Route::get('/', [$crh, 'show'])->name('connections.homes');
    Route::get('/data', [$crh, 'read'])->middleware('throttle:60,1,crh-view')->name('connections.homes.data');
    Route::post('/', [$crh, 'add'])->middleware('throttle:10,1,crh-add')->name('connections.homes.add');
    Route::delete('/{home}', [$crh, 'remove'])->whereUuid('home')->name('connections.homes.remove');
    Route::put('/renewer/{credential}', [$crh, 'renewer'])->whereUuid('credential')->middleware('throttle:30,1,crh-renewer')->name('connections.homes.renewer');
});
// Lane pay-connections (W-0750): payment handles, the owner's own payment provider, pay buttons and reports; the public pay pages and the provider's signed notice (no CSRF: the provider has no session, the signature is the guard).
Route::middleware('auth')->prefix('connections/payments')->group(function () {
    $pc = \App\Http\Controllers\Personal\PaymentsController::class;
    Route::get('/', [$pc, 'show'])->name('connections.payments');
    Route::get('/data', [$pc, 'read'])->middleware('throttle:60,1,jv-pay-view')->name('connections.payments.data');
    Route::post('/handles', [$pc, 'addHandle'])->middleware('throttle:30,1,jv-pay-handle')->name('connections.payments.handles.add');
    Route::post('/handles/{handle}/audience', [$pc, 'handleAudience'])->whereUuid('handle')->middleware('throttle:30,1,jv-pay-handle-aud')->name('connections.payments.handles.audience');
    Route::delete('/handles/{handle}', [$pc, 'removeHandle'])->whereUuid('handle')->name('connections.payments.handles.remove');
    // W-1117: the id of any provider of the one list (config/money.php). The controller answers 404 for another one.
    Route::get('/{provider}/setup', [$pc, 'guide'])->where('provider', '[a-z][a-z0-9_]{0,15}')->name('connections.payments.setup');
    Route::put('/accounts/{provider}', [$pc, 'saveAccount'])->where('provider', '[a-z][a-z0-9_]{0,15}')->middleware('throttle:20,1,jv-pay-account')->name('connections.payments.accounts.save');
    Route::post('/accounts/{provider}/check', [$pc, 'checkAccount'])->where('provider', '[a-z][a-z0-9_]{0,15}')->middleware('throttle:20,1,jv-pay-check')->name('connections.payments.accounts.check');
    Route::delete('/accounts/{account}', [$pc, 'removeAccount'])->whereUuid('account')->name('connections.payments.accounts.remove');
    Route::post('/buttons', [$pc, 'addButton'])->middleware('throttle:30,1,jv-pay-button')->name('connections.payments.buttons.add');
    Route::post('/buttons/{button}', [$pc, 'changeButton'])->whereUuid('button')->middleware('throttle:30,1,jv-pay-button-change')->name('connections.payments.buttons.change');
    Route::delete('/buttons/{button}', [$pc, 'removeButton'])->whereUuid('button')->name('connections.payments.buttons.remove');
});
// W-1117: what the box reads from the banks and exchanges of an owner. "approved" is where a person comes back to from the bank.
Route::middleware('auth')->prefix('connections/outside-money')->group(function () {
    $om = \App\Http\Controllers\Personal\OutsideMoneyController::class;
    Route::get('/', [$om, 'show'])->name('connections.outside-money');
    Route::get('/data', [$om, 'read'])->middleware('throttle:60,1,omy-view')->name('connections.outside-money.data');
    Route::get('/approved', [$om, 'approved'])->middleware('throttle:20,1,omy-approved')->name('connections.outside-money.approved');
    Route::post('/{account}/read', [$om, 'ask'])->whereUuid('account')->middleware('throttle:10,1,omy-read')->name('connections.outside-money.read');
    Route::get('/{account}/banks', [$om, 'banks'])->whereUuid('account')->middleware('throttle:30,1,omy-banks')->name('connections.outside-money.banks');
    Route::post('/{account}/approve', [$om, 'approve'])->whereUuid('account')->middleware('throttle:10,1,omy-approve')->name('connections.outside-money.approve');
    Route::delete('/{account}', [$om, 'disconnect'])->whereUuid('account')->name('connections.outside-money.disconnect');
    Route::delete('/copies/{provider}', [$om, 'forget'])->where('provider', '[a-z][a-z0-9_]{0,15}')->name('connections.outside-money.forget');
});
Route::prefix('pay')->group(function () {
    $pay = \App\Http\Controllers\Payments\PayController::class;
    Route::get('/support/{type}/{id}', [$pay, 'support'])->whereIn('type', ['user', 'household', 'organization', 'community'])->where('id', '[A-Za-z0-9-]{1,64}')->middleware('throttle:60,1,pay-support')->name('pay.support');
    Route::post('/notice/{token}', [$pay, 'notice'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:120,1,pay-notice')
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class])->name('pay.notice');
    Route::get('/{button}', [$pay, 'page'])->whereUuid('button')->middleware('throttle:60,1,pay-page')->name('pay.page');
    Route::post('/{button}/checkout', [$pay, 'checkout'])->whereUuid('button')->middleware('throttle:10,1,pay-checkout')->name('pay.checkout');
    Route::get('/{button}/back', [$pay, 'back'])->whereUuid('button')->middleware('throttle:20,1,pay-back')->name('pay.back');
});
// Assistant keys: the order of a person's model sources, and shared model keys with limits (issue, see, end, use log).
Route::middleware('auth')->prefix('assistant-keys')->group(function () {
    $k = \App\Http\Controllers\Personal\AssistantKeysController::class;
    Route::get('/', [$k, 'show'])->name('assistant-keys.show');
    Route::get('/list', [$k, 'list'])->name('assistant-keys.list');
    Route::put('/order', [$k, 'order'])->middleware('throttle:30,1,jv-akeys-order')->name('assistant-keys.order');
    Route::post('/subkeys', [$k, 'issue'])->middleware('throttle:20,1,jv-akeys-issue')->name('assistant-keys.subkeys.issue');
    Route::delete('/subkeys/{id}', [$k, 'revoke'])->whereUuid('id')->name('assistant-keys.subkeys.revoke');
    Route::get('/subkeys/{id}/uses', [$k, 'uses'])->whereUuid('id')->middleware('throttle:60,1,jv-akeys-uses')->name('assistant-keys.subkeys.uses');
});
// Lane subkeys (W-0530): share a model key with a linked node, tell that node again, and stop using a key another node shares.
Route::middleware('auth')->prefix('assistant-keys')->group(function () {
    $nk = \App\Http\Controllers\Personal\NodeSubkeysController::class;
    Route::post('/node-subkeys', [$nk, 'issue'])->middleware('throttle:20,1,jv-sbk-issue')->name('assistant-keys.node-subkeys.issue');
    Route::post('/node-subkeys/{id}/tell', [$nk, 'tell'])->whereUuid('id')->middleware('throttle:20,1,jv-sbk-tell')->name('assistant-keys.node-subkeys.tell');
    Route::post('/peer-subkeys/{id}/accept', [$nk, 'accept'])->whereUuid('id')->middleware('throttle:20,1,jv-sbk-accept')->name('assistant-keys.peer-subkeys.accept');
    Route::post('/peer-subkeys/{id}/release', [$nk, 'release'])->whereUuid('id')->middleware('throttle:20,1,jv-sbk-release')->name('assistant-keys.peer-subkeys.release');
});
// W-0588 - the person's one conversation with the assistant: the drawer on any device reads it, starts a new one, or deletes it.
Route::middleware('auth')->prefix('assistant-conversation')->group(function () {
    $oc = \App\Http\Controllers\Node\AssistantConversationController::class;
    Route::get('/', [$oc, 'show'])->middleware('throttle:60,1,jv-ocv-read')->name('assistant-conversation.show');
    Route::post('/new', [$oc, 'fresh'])->middleware('throttle:20,1,jv-ocv-new')->name('assistant-conversation.new');
    Route::delete('/{id}', [$oc, 'destroy'])->whereUuid('id')->middleware('throttle:20,1,jv-ocv-delete')->name('assistant-conversation.destroy');
});
// Lane convo-upkeep (W-0631): the conversation meter, the summaries of older turns (open, delete), a fold on request, and the person's upkeep settings.
Route::middleware('auth')->prefix('assistant-conversation')->group(function () {
    $cu = \App\Http\Controllers\Node\ConversationUpkeepController::class;
    Route::get('/upkeep', [$cu, 'show'])->middleware('throttle:60,1,jv-cvu-read')->name('assistant-conversation.upkeep');
    Route::post('/upkeep/fold', [$cu, 'fold'])->middleware('throttle:10,1,jv-cvu-fold')->name('assistant-conversation.upkeep.fold');
    Route::post('/upkeep/settings', [$cu, 'settings'])->middleware('throttle:30,1,jv-cvu-save')->name('assistant-conversation.upkeep.settings');
    Route::get('/summaries/{id}', [$cu, 'open'])->whereUuid('id')->middleware('throttle:60,1,jv-cvu-open')->name('assistant-conversation.summaries.open');
    Route::delete('/summaries/{id}', [$cu, 'destroy'])->whereUuid('id')->middleware('throttle:20,1,jv-cvu-delete')->name('assistant-conversation.summaries.destroy');
});
// W-0602 - the assistant's ballot cards: the person reads the waiting cards with every choice, then approves or refuses one. Read with POST, so no choice rides in an address.
Route::middleware('auth')->prefix('assistant-ballot-cards')->group(function () {
    $bc = \App\Http\Controllers\Personal\BallotCardController::class;
    Route::post('/', [$bc, 'open'])->middleware('throttle:120,1,jv-blt-open')->name('assistant-ballot-cards.open');
    Route::post('/{id}/approve', [$bc, 'approve'])->whereUuid('id')->middleware('throttle:20,1,jv-blt-approve')->name('assistant-ballot-cards.approve');
    Route::post('/{id}/refuse', [$bc, 'refuse'])->whereUuid('id')->middleware('throttle:20,1,jv-blt-refuse')->name('assistant-ballot-cards.refuse');
});

// The floating messenger and call dock — JSON for the shell, signed-in session only.
Route::middleware('auth')->prefix('messenger')->group(function () {
    $m = \App\Http\Controllers\Messenger\MessengerController::class;
    $key = '(private|commons):[0-9a-fA-F-]{36}';
    Route::get('/state', [$m, 'state'])->middleware('throttle:120,1');
    Route::put('/state', [$m, 'saveState'])->middleware('throttle:120,1');
    Route::get('/conversations', [$m, 'conversations'])->middleware('throttle:120,1');
    Route::get('/public-options', [$m, 'publicOptions'])->middleware('throttle:30,1');
    // The thread read has its own count, so a busy dock poll cannot use up the limit of other pages.
    Route::get('/conversations/{key}/messages', [$m, 'messages'])->where('key', $key)->middleware('throttle:240,1,jv-rqp-msg-thread');
    Route::post('/conversations/{key}/messages', [$m, 'send'])->where('key', $key)->middleware('throttle:30,1');
});

// Person-to-person messages (W-0546): the list of conversations, one conversation, files, calls, mute, block and report. Signed-in session only.
Route::middleware('auth')->prefix('messages')->group(function () {
    $d = \App\Http\Controllers\Personal\DirectMessagesController::class;
    Route::get('/', [$d, 'page'])->name('messages.page');
    Route::get('/list', [$d, 'index'])->middleware('throttle:120,1,dmx-list')->name('messages.list');
    Route::post('/', [$d, 'start'])->middleware('throttle:20,1,dmx-start')->name('messages.start');
    Route::delete('/blocks/{block}', [$d, 'unblock'])->whereUuid('block')->middleware('throttle:30,1,dmx-unblock')->name('messages.unblock');
    Route::post('/reports/{report}', [$d, 'closeReport'])->whereUuid('report')->middleware('throttle:30,1,dmx-report-close')->name('messages.reports.close');
    Route::get('/{id}', [$d, 'show'])->whereUuid('id')->middleware('throttle:240,1,dmx-show')->name('messages.show');
    Route::post('/{id}/messages', [$d, 'send'])->whereUuid('id')->middleware('throttle:60,1,dmx-send')->name('messages.send');
    Route::post('/{id}/messages/{message}/retry', [$d, 'retry'])->whereUuid(['id', 'message'])->middleware('throttle:30,1,dmx-retry')->name('messages.retry');
    Route::delete('/{id}/messages/{message}', [$d, 'destroy'])->whereUuid(['id', 'message'])->middleware('throttle:60,1,dmx-delete')->name('messages.destroy');
    Route::get('/{id}/files/{file}', [$d, 'file'])->whereUuid(['id', 'file'])->middleware('throttle:120,1,dmx-file')->name('messages.file');
    Route::post('/{id}/read', [$d, 'read'])->whereUuid('id')->middleware('throttle:240,1,dmx-read')->name('messages.read');
    Route::post('/{id}/mute', [$d, 'mute'])->whereUuid('id')->middleware('throttle:30,1,dmx-mute')->name('messages.mute');
    Route::post('/{id}/leave', [$d, 'leave'])->whereUuid('id')->middleware('throttle:30,1,dmx-leave')->name('messages.leave');
    // W-0504: an admin of a group sets who reads the earlier messages and who the admins are.
    Route::post('/{id}/rules', [$d, 'rules'])->whereUuid('id')->middleware('throttle:30,1,dmx-rules')->name('messages.rules');
    Route::post('/{id}/block', [$d, 'block'])->whereUuid('id')->middleware('throttle:30,1,dmx-block')->name('messages.block');
    Route::post('/{id}/report', [$d, 'report'])->whereUuid('id')->middleware('throttle:10,1,dmx-report')->name('messages.report');
    Route::post('/{id}/call', [$d, 'call'])->whereUuid('id')->middleware('throttle:20,1,dmx-call')->name('messages.call');
    Route::post('/{id}/call/token', [$d, 'callToken'])->whereUuid('id')->middleware('throttle:60,1,dmx-call-token')->name('messages.call.token');
});

// W-1118: the chats of WhatsApp, Signal, Telegram and Discord of a person, one chat, its messages and files. Signed-in session only; each chat belongs to one person.
Route::middleware('auth')->prefix('bridge-chats')->group(function () {
    $bc = \App\Http\Controllers\Personal\BridgeChatsController::class;
    Route::get('/', [$bc, 'index'])->middleware('throttle:120,1,bch-list')->name('bridge-chats.list');
    Route::get('/files/{message}', [$bc, 'file'])->whereUuid('message')->middleware('throttle:240,1,bch-file')->name('bridge-chats.file');
    Route::get('/{id}', [$bc, 'show'])->whereUuid('id')->middleware('throttle:240,1,bch-show')->name('bridge-chats.show');
    Route::post('/{id}/messages', [$bc, 'send'])->whereUuid('id')->middleware('throttle:60,1,bch-send')->name('bridge-chats.send');
    Route::post('/{id}/messages/{message}/again', [$bc, 'again'])->whereUuid(['id', 'message'])->middleware('throttle:30,1,bch-again')->name('bridge-chats.again');
    Route::put('/{id}/messages/{message}', [$bc, 'edit'])->whereUuid(['id', 'message'])->middleware('throttle:30,1,bch-edit')->name('bridge-chats.edit');
    Route::delete('/{id}/messages/{message}', [$bc, 'destroy'])->whereUuid(['id', 'message'])->middleware('throttle:60,1,bch-delete')->name('bridge-chats.destroy');
    Route::post('/{id}/messages/{message}/mark', [$bc, 'react'])->whereUuid(['id', 'message'])->middleware('throttle:60,1,bch-mark')->name('bridge-chats.mark');
    Route::post('/{id}/read', [$bc, 'read'])->whereUuid('id')->middleware('throttle:240,1,bch-read')->name('bridge-chats.read');
    Route::post('/{id}/mute', [$bc, 'mute'])->whereUuid('id')->middleware('throttle:30,1,bch-mute')->name('bridge-chats.mute');
    // A call with the people of the chat: the link goes out when the person presses Send. Ending it has no tight throttle (escape hatch).
    Route::post('/{id}/call', [$bc, 'call'])->whereUuid('id')->middleware('throttle:20,1,bch-call')->name('bridge-chats.call');
    Route::delete('/{id}/call', [$bc, 'endCall'])->whereUuid('id')->name('bridge-chats.call.end');
});

// Lane translate-button (W-0694): the translate control on messages in rooms and direct conversations. Signed-in session only.
Route::middleware('auth')->prefix('message-translation')->group(function () {
    $mt = \App\Http\Controllers\Personal\MessageTranslationController::class;
    Route::get('/status', [$mt, 'status'])->middleware('throttle:120,1,trb-status')->name('message-translation.status');
    Route::post('/', [$mt, 'translate'])->middleware('throttle:30,1,trb-translate')->name('message-translation.translate');
    Route::post('/always', [$mt, 'always'])->middleware('throttle:30,1,trb-always')->name('message-translation.always');
});

// Drafts that follow the person (W-0592): the unsent text of a message, a post or a mail. Signed-in session only.
Route::middleware('auth')->prefix('drafts')->group(function () {
    $df = \App\Http\Controllers\Personal\DraftsController::class;
    Route::get('/', [$df, 'show'])->middleware('throttle:120,1,jv-drf-read')->name('drafts.show');
    Route::get('/list', [$df, 'index'])->middleware('throttle:30,1,jv-drf-list')->name('drafts.list');
    Route::put('/', [$df, 'save'])->middleware('throttle:30,1,jv-drf-save')->name('drafts.save');
    Route::delete('/', [$df, 'destroy'])->middleware('throttle:90,1,jv-drf-clear')->name('drafts.destroy');
});

// Work row W-0922: the QR hand-off. The address of the page in front, at the address a phone reaches.
Route::get('/handoff/link', \App\Http\Controllers\Node\PhoneHandoffController::class)->middleware(['auth', 'throttle:60,1,jv-handoff'])->name('handoff.link');

// Locked area (W-0607, lane locked-area): mark items locked, set the PIN, and the second unlock of this session.
Route::middleware('auth')->group(function () {
    $lk = \App\Http\Controllers\Personal\LockedAreaController::class;
    Route::get('/settings/locked-area', [$lk, 'page'])->name('settings.locked-area');
    Route::get('/locked-area/state', [$lk, 'state'])->middleware('throttle:120,1,lck-state')->name('locked-area.state');
    Route::post('/locked-area/items', [$lk, 'lock'])->middleware('throttle:60,1,lck-lock')->name('locked-area.lock');
    Route::delete('/locked-area/items', [$lk, 'release'])->middleware('throttle:60,1,lck-release')->name('locked-area.release');
    Route::put('/locked-area/pin', [$lk, 'setPin'])->middleware('throttle:6,1,lck-pin-set')->name('locked-area.pin.set');
    Route::delete('/locked-area/pin', [$lk, 'clearPin'])->middleware('throttle:6,1,lck-pin-clear')->name('locked-area.pin.clear');
    Route::post('/locked-area/unlock', [$lk, 'unlock'])->middleware('throttle:10,1,lck-unlock')->name('locked-area.unlock');
    Route::post('/locked-area/passkey/options', [$lk, 'passkeyOptions'])->middleware('throttle:20,1,lck-passkey-options')->name('locked-area.passkey.options');
    Route::post('/locked-area/passkey', [$lk, 'passkey'])->middleware('throttle:10,1,lck-passkey')->name('locked-area.passkey');
    Route::post('/locked-area/close', [$lk, 'close'])->middleware('throttle:60,1,lck-close')->name('locked-area.close');
    Route::post('/locked-area/media/open', [$lk, 'openLibraries'])->middleware('throttle:10,1,lck-media-open')->name('locked-area.media.open');
    Route::post('/locked-area/media/hide', [$lk, 'hideMedia'])->middleware('throttle:120,1,lck-media-hide')->name('locked-area.media.hide');
});

// My workspace screens (calendar, tasks, contacts, inbox). The pages call the same API as outside
// automation, here under the signed-in session (AuthenticateApiKey accepts a session).
Route::middleware('auth')->get('/jarvis/bar/{state}', [\App\Http\Controllers\Personal\JarvisController::class, 'bar'])->name('jarvis.bar');
Route::middleware('auth')->prefix('workspace')->group(function () {
    $w = \App\Http\Controllers\Personal\WorkspaceController::class;
    $jv = \App\Http\Controllers\Personal\JarvisController::class;
    // W-0593: the one home page that every sign-in opens, on every kind of screen.
    Route::get('/', [\App\Http\Controllers\Personal\HomeController::class, 'show'])->name('workspace.home');
    $dv = \App\Http\Controllers\Personal\DeviceController::class;
    Route::get('/device', [$dv, 'state'])->middleware('throttle:60,1,jv-device')->name('workspace.device');
    Route::post('/device', [$dv, 'act'])->middleware('throttle:60,1,jv-device-act')->name('workspace.device.act');
    Route::get('/voice', [$jv, 'voice'])->name('workspace.voice');
    Route::get('/calendar', [$w, 'calendar'])->name('workspace.calendar');
    Route::get('/tasks', [$w, 'tasks'])->name('workspace.tasks');
    // W-1109: a task list that holds a list of work, and the page that brings one in from a file.
    Route::get('/tasks/lists', [$w, 'taskLists'])->name('workspace.tasks.lists');
    Route::get('/tasks/lists/{list}', [$w, 'taskList'])->name('workspace.tasks.list');
    Route::get('/tasks/import', [$w, 'taskImport'])->name('workspace.tasks.import');
    // Work row W-0557: the dashboards of the person, worked out from the records of this node.
    Route::get('/dashboards', [\App\Http\Controllers\Personal\DashboardsController::class, 'page'])->name('workspace.dashboards');
    Route::get('/contacts', [$w, 'contacts'])->name('workspace.contacts');
    Route::get('/inbox', [$w, 'inbox'])->name('workspace.inbox');
    Route::get('/notes', [$w, 'notes'])->name('workspace.notes');
    Route::get('/jarvis', [$w, 'jarvis'])->name('workspace.jarvis');
    Route::get('/pipelines', [$w, 'pipelines'])->name('workspace.pipelines');
    Route::get('/devices', [$w, 'devices'])->name('workspace.devices');
    Route::get('/texts', [$w, 'texts'])->name('workspace.texts');
    Route::get('/phone', [$w, 'phone'])->name('workspace.phone');
    Route::get('/receptionist', [$w, 'receptionist'])->name('workspace.receptionist');
    $md = \App\Http\Controllers\Personal\MediaController::class;
    Route::get('/media', [$md, 'page'])->name('workspace.media');
    Route::get('/media/browse', [$md, 'browse'])->middleware('throttle:120,1,jv-media-browse')->name('workspace.media.browse');
    Route::get('/media/stream', [$md, 'stream'])->name('workspace.media.stream');
    Route::get('/media/picture', [$md, 'picture'])->name('workspace.media.picture');
    Route::get('/media/subtitles', [$md, 'subtitles'])->name('workspace.media.subtitles');
    // Lane main-media: on a helper box, the owner lists and plays their own library on the main box. The service refuses anybody else.
    Route::get('/media/main/browse', [\App\Http\Controllers\Personal\MainBoxMediaController::class, 'browse'])->middleware('throttle:120,1,sat-main-media-browse')->name('workspace.media.main.browse');
    Route::get('/media/main/open', [\App\Http\Controllers\Personal\MainBoxMediaController::class, 'open'])->middleware('throttle:300,1,sat-main-media-open')->name('workspace.media.main.open');
    Route::post('/media/main/play', [\App\Http\Controllers\Personal\MainBoxMediaController::class, 'play'])->middleware('throttle:60,1,sat-main-media-play')->name('workspace.media.main.play');
    Route::get('/questions', [$w, 'questions'])->name('workspace.questions');
    // The one list of work, readable from anywhere by a signed-in person.
    Route::get('/rubric', fn () => response()->file(base_path('docs/plans/ui/tools/app_progress_rubric.html'), ['Content-Type' => 'text/html; charset=utf-8']))->name('workspace.rubric');
    // The pages kept beside the rubric (grand plan, walk list, setup flow design). Source: docs/plans/ui/tools/pages.
    Route::get('/rubric/{page}', fn (string $page) => response()->file(base_path('docs/plans/ui/tools/pages/'.$page.'/index.html'), ['Content-Type' => 'text/html; charset=utf-8']))->whereIn('page', ['grand_plan', 'walk_list', 'setup_flow'])->name('workspace.rubric.page');
    // The overlay of the Jarvis shell. Deciding an approval is a signed-in screen act, never a key act.
    $ov = \App\Http\Controllers\Personal\OverlayController::class;
    Route::get('/overlay', [$ov, 'state'])->middleware('throttle:240,1,jv-overlay')->name('workspace.overlay');
    Route::post('/overlay/ui', [$ov, 'screen'])->middleware('throttle:60,1,jv-overlay-ui')->name('workspace.overlay.ui');
    Route::post('/overlay/decide', [$ov, 'decide'])->middleware('throttle:60,1,jv-overlay-decide')->name('workspace.overlay.decide');
    // Work row W-0916: one waiting card of the person, so the phone notice of a new card opens the drawer on it.
    Route::get('/overlay/card/{id}', [$ov, 'card'])->whereUuid('id')->middleware('throttle:60,1,jv-overlay-card')->name('workspace.overlay.card');
    // Work row W-1080: approve with the person's own passkey; the device checks the person. The act is recorded as biometric.
    Route::post('/overlay/decide/passkey/options', [$ov, 'passkeyOptions'])->middleware('throttle:30,1,jv-overlay-pk')->name('workspace.overlay.decide.passkey.options');
    Route::post('/overlay/decide/passkey', [$ov, 'decidePasskey'])->middleware('throttle:30,1,jv-overlay-pk')->name('workspace.overlay.decide.passkey');
    Route::prefix('api')->middleware('throttle:240,1,jv-wapi')->group(base_path('routes/personal.php'));
    // W-0590 change feed: what changed for the signed-in person since a sequence number (ids and kinds only).
    Route::get('/changes', [\App\Http\Controllers\Personal\ChangeFeedController::class, 'since'])->middleware('throttle:120,1,jv-chf-read')->name('workspace.changes');
});
// Lane timers (W-0623): the signed-in person's timers and alarms, the read every screen makes, and the ring choices.
Route::middleware('auth')->prefix('workspace/timers')->group(function () {
    $tmr = \App\Http\Controllers\Personal\TimersController::class;
    Route::get('/', [$tmr, 'page'])->name('workspace.timers');
    Route::get('/data', [$tmr, 'live'])->middleware('throttle:180,1,jv-tmr-live')->name('workspace.timers.data');
    Route::post('/', [$tmr, 'start'])->middleware('throttle:30,1,jv-tmr-start')->name('workspace.timers.start');
    Route::post('/settings', [$tmr, 'saveSettings'])->middleware('throttle:30,1,jv-tmr-settings')->name('workspace.timers.settings');
    Route::post('/{id}', [$tmr, 'act'])->whereUuid('id')->middleware('throttle:60,1,jv-tmr-act')->name('workspace.timers.act');
});
// W-0605 note folders, contact books and media libraries of the signed-in person: the list, the saves and the move of one item.
Route::middleware('auth')->prefix('workspace/groupings/{kind}')->where(['kind' => 'note_folder|contact_book|media_library'])->group(function () {
    $fld = \App\Http\Controllers\Personal\GroupingsController::class;
    Route::get('/', [$fld, 'index'])->middleware('throttle:120,1,jv-fld-list')->name('workspace.groupings.list');
    Route::post('/', [$fld, 'store'])->middleware('throttle:30,1,jv-fld-add')->name('workspace.groupings.store');
    Route::post('/move', [$fld, 'move'])->middleware('throttle:120,1,jv-fld-move')->name('workspace.groupings.move');
    Route::patch('/{id}', [$fld, 'update'])->whereUuid('id')->middleware('throttle:30,1,jv-fld-rename')->name('workspace.groupings.update');
    Route::delete('/{id}', [$fld, 'destroy'])->whereUuid('id')->middleware('throttle:30,1,jv-fld-delete')->name('workspace.groupings.destroy');
});

// W-0604 labels, tags and projects: one label model on notes, contacts, tasks, mail and media, the filter of each list, and the page of one project.
Route::middleware('auth')->prefix('labels')->group(function () {
    $lb = \App\Http\Controllers\Personal\LabelsController::class;
    Route::get('/', [$lb, 'page'])->name('labels.page');
    Route::get('/list', [$lb, 'index'])->middleware('throttle:120,1,lbl-list')->name('labels.list');
    Route::post('/', [$lb, 'store'])->middleware('throttle:30,1,lbl-make')->name('labels.store');
    Route::post('/lookup', [$lb, 'lookup'])->middleware('throttle:240,1,lbl-lookup')->name('labels.lookup');
    Route::patch('/{id}', [$lb, 'update'])->whereUuid('id')->middleware('throttle:60,1,lbl-change')->name('labels.update');
    Route::delete('/{id}', [$lb, 'destroy'])->whereUuid('id')->middleware('throttle:30,1,lbl-remove')->name('labels.destroy');
    Route::post('/{id}/items', [$lb, 'attach'])->whereUuid('id')->middleware('throttle:120,1,lbl-attach')->name('labels.attach');
    Route::post('/{id}/items/remove', [$lb, 'detach'])->whereUuid('id')->middleware('throttle:120,1,lbl-detach')->name('labels.detach');
    Route::get('/projects/{id}', [$lb, 'project'])->whereUuid('id')->name('labels.project');
    Route::get('/projects/{id}/items', [$lb, 'projectItems'])->whereUuid('id')->middleware('throttle:120,1,lbl-project')->name('labels.project.items');
});

// W-0554 sound and tracks: where sound plays (this screen or a speaker), the player's track choices, and one file for a speaker.
Route::middleware('auth')->group(function () {
    $so = \App\Http\Controllers\Personal\SoundController::class;
    Route::get('/settings/sound', [$so, 'page'])->name('settings.sound');
    Route::get('/settings/sound/list', [$so, 'state'])->middleware('throttle:60,1,mdp-sound-list')->name('settings.sound.list');
    Route::get('/settings/sound/now', [$so, 'now'])->middleware('throttle:30,1,mdp-sound-now')->name('settings.sound.now');
    Route::post('/settings/sound/find', [$so, 'find'])->middleware('throttle:6,1,mdp-sound-find')->name('settings.sound.find');
    Route::put('/settings/sound/choices', [$so, 'saveChoices'])->middleware('throttle:60,1,mdp-sound-choices')->name('settings.sound.choices');
    Route::post('/settings/sound/output', [$so, 'saveOutput'])->middleware('throttle:30,1,mdp-sound-output')->name('settings.sound.output');
    Route::post('/settings/sound/act', [$so, 'act'])->middleware('throttle:120,1,mdp-sound-act')->name('settings.sound.act');
    Route::post('/settings/sound/play', [$so, 'play'])->middleware('throttle:60,1,mdp-sound-play')->name('settings.sound.play');
    Route::get('/workspace/media/tracks', [\App\Http\Controllers\Personal\MediaController::class, 'tracks'])->middleware('throttle:120,1,mdp-media-tracks')->name('workspace.media.tracks');
});
// W-0594 the player position follows the person: the resume offer, the save, start again, and the continue list for the home page.
Route::middleware('auth')->group(function () {
    $pp = \App\Http\Controllers\Personal\PlayPositionController::class;
    Route::get('/workspace/media/position', [$pp, 'offer'])->middleware('throttle:60,1,jv-plf-offer')->name('workspace.media.position');
    Route::put('/workspace/media/position', [$pp, 'save'])->middleware('throttle:30,1,jv-plf-save')->name('workspace.media.position.save');
    Route::delete('/workspace/media/position', [$pp, 'forget'])->middleware('throttle:30,1,jv-plf-forget')->name('workspace.media.position.forget');
    Route::get('/workspace/media/continue', [$pp, 'continueList'])->middleware('throttle:30,1,jv-plf-continue')->name('workspace.media.continue');
});
Route::get('/sound/out/{token}', [\App\Http\Controllers\Personal\MediaController::class, 'out'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:600,1,mdp-sound-out')->name('sound.out');
// Lane music-library (W-0621, W-0554): the music page, the scan, search, playlists, rooms, the queue of each room and the stream of one track.
Route::middleware('auth')->prefix('workspace/music')->group(function () {
    $mus = \App\Http\Controllers\Personal\MusicController::class;
    Route::get('/', [$mus, 'page'])->name('workspace.music');
    Route::get('/state', [$mus, 'state'])->middleware('throttle:60,1,mus-state')->name('workspace.music.state');
    Route::post('/scan', [$mus, 'scan'])->middleware('throttle:10,1,mus-scan')->name('workspace.music.scan');
    Route::get('/search', [$mus, 'search'])->middleware('throttle:120,1,mus-search')->name('workspace.music.search');
    Route::get('/stream/{track}', [$mus, 'stream'])->whereUuid('track')->middleware('throttle:600,1,mus-stream')->name('workspace.music.stream');
    Route::put('/share', [$mus, 'share'])->middleware('throttle:30,1,mus-share')->name('workspace.music.share');
    Route::post('/playlists', [$mus, 'createPlaylist'])->middleware('throttle:30,1,mus-list-make')->name('workspace.music.playlists.store');
    Route::get('/playlists/{id}', [$mus, 'playlist'])->whereUuid('id')->middleware('throttle:120,1,mus-list-read')->name('workspace.music.playlists.show');
    Route::patch('/playlists/{id}', [$mus, 'updatePlaylist'])->whereUuid('id')->middleware('throttle:30,1,mus-list-change')->name('workspace.music.playlists.update');
    Route::delete('/playlists/{id}', [$mus, 'deletePlaylist'])->whereUuid('id')->middleware('throttle:30,1,mus-list-delete')->name('workspace.music.playlists.destroy');
    Route::post('/playlists/{id}/tracks', [$mus, 'addTracks'])->whereUuid('id')->middleware('throttle:120,1,mus-list-add')->name('workspace.music.playlists.add');
    Route::delete('/playlists/{id}/tracks/{item}', [$mus, 'removeTrack'])->whereUuid('id')->whereUuid('item')->middleware('throttle:120,1,mus-list-remove')->name('workspace.music.playlists.remove');
    Route::post('/rooms', [$mus, 'saveRoom'])->middleware('throttle:30,1,mus-room-save')->name('workspace.music.rooms.save');
    Route::delete('/rooms/{id}', [$mus, 'deleteRoom'])->whereUuid('id')->middleware('throttle:30,1,mus-room-delete')->name('workspace.music.rooms.destroy');
    Route::post('/play', [$mus, 'play'])->middleware('throttle:60,1,mus-play')->name('workspace.music.play');
    Route::post('/control', [$mus, 'control'])->middleware('throttle:120,1,mus-control')->name('workspace.music.control');
    Route::get('/queue', [$mus, 'queue'])->middleware('throttle:120,1,mus-queue')->name('workspace.music.queue');
    Route::post('/queue/report', [$mus, 'report'])->middleware('throttle:120,1,mus-report')->name('workspace.music.report');
});
// Lane media-details (W-0727): film, show and album details and art from an online catalogue, the lookup run, and the wrong-match action.
Route::middleware('auth')->prefix('workspace/media/details')->group(function () {
    $mdt = \App\Http\Controllers\Personal\MediaDetailsController::class;
    Route::get('/', [$mdt, 'page'])->name('workspace.media.details');
    Route::get('/state', [$mdt, 'state'])->middleware('throttle:60,1,mdt-state')->name('workspace.media.details.state');
    Route::post('/start', [$mdt, 'start'])->middleware('throttle:10,1,mdt-start')->name('workspace.media.details.start');
    Route::post('/stop', [$mdt, 'stop'])->middleware('throttle:10,1,mdt-stop')->name('workspace.media.details.stop');
    Route::post('/source', [$mdt, 'source'])->middleware('throttle:20,1,mdt-source')->name('workspace.media.details.source');
    Route::get('/{id}', [$mdt, 'show'])->whereUuid('id')->middleware('throttle:120,1,mdt-show')->name('workspace.media.details.show');
    Route::get('/{id}/art/{which}', [$mdt, 'art'])->whereUuid('id')->where('which', 'poster|backdrop')->middleware('throttle:600,1,mdt-art')->name('workspace.media.details.art');
    Route::get('/{id}/candidates', [$mdt, 'candidates'])->whereUuid('id')->middleware('throttle:20,1,mdt-find')->name('workspace.media.details.candidates');
    Route::post('/{id}/match', [$mdt, 'match'])->whereUuid('id')->middleware('throttle:20,1,mdt-match')->name('workspace.media.details.match');
    Route::post('/{id}/clear', [$mdt, 'clear'])->whereUuid('id')->middleware('throttle:30,1,mdt-clear')->name('workspace.media.details.clear');
});
// Lane workout-model (W-0625, W-0626, W-0627): the workouts page, the exercise library, programs (write, copy, export, import) and sessions with their sets.
Route::middleware('auth')->prefix('workspace/workouts')->group(function () {
    $wk = \App\Http\Controllers\Personal\WorkoutsController::class;
    Route::get('/', [$wk, 'page'])->name('workspace.workouts');
    Route::get('/state', [$wk, 'state'])->middleware('throttle:60,1,wkm-state')->name('workspace.workouts.state');
    Route::post('/exercises', [$wk, 'storeExercise'])->middleware('throttle:30,1,wkm-ex-save')->name('workspace.workouts.exercises.store');
    Route::patch('/exercises/{id}', [$wk, 'updateExercise'])->whereUuid('id')->middleware('throttle:30,1,wkm-ex-save')->name('workspace.workouts.exercises.update');
    Route::delete('/exercises/{id}', [$wk, 'destroyExercise'])->whereUuid('id')->middleware('throttle:30,1,wkm-ex-delete')->name('workspace.workouts.exercises.destroy');
    Route::put('/exercises/{id}/link', [$wk, 'saveLink'])->whereUuid('id')->middleware('throttle:60,1,wkm-ex-link')->name('workspace.workouts.exercises.link');
    Route::post('/programs', [$wk, 'storeProgram'])->middleware('throttle:30,1,wkm-prog-save')->name('workspace.workouts.programs.store');
    Route::post('/programs/import', [$wk, 'importProgram'])->middleware('throttle:10,1,wkm-prog-import')->name('workspace.workouts.programs.import');
    Route::get('/programs/{id}', [$wk, 'program'])->whereUuid('id')->middleware('throttle:120,1,wkm-prog-read')->name('workspace.workouts.programs.show');
    Route::put('/programs/{id}', [$wk, 'updateProgram'])->whereUuid('id')->middleware('throttle:30,1,wkm-prog-save')->name('workspace.workouts.programs.update');
    Route::delete('/programs/{id}', [$wk, 'destroyProgram'])->whereUuid('id')->middleware('throttle:30,1,wkm-prog-delete')->name('workspace.workouts.programs.destroy');
    Route::post('/programs/{id}/copy', [$wk, 'copyProgram'])->whereUuid('id')->middleware('throttle:20,1,wkm-prog-copy')->name('workspace.workouts.programs.copy');
    Route::post('/programs/{id}/shared', [$wk, 'sharedProgram'])->whereUuid('id')->middleware('throttle:30,1,wkm-prog-shared')->name('workspace.workouts.programs.shared');
    Route::get('/programs/{id}/export', [$wk, 'exportProgram'])->whereUuid('id')->middleware('throttle:30,1,wkm-prog-export')->name('workspace.workouts.programs.export');
    Route::post('/sessions', [$wk, 'startSession'])->middleware('throttle:30,1,wkm-sess-start')->name('workspace.workouts.sessions.start');
    Route::get('/sessions/{id}', [$wk, 'session'])->whereUuid('id')->middleware('throttle:120,1,wkm-sess-read')->name('workspace.workouts.sessions.show');
    Route::post('/sessions/{id}/sets', [$wk, 'recordSet'])->whereUuid('id')->middleware('throttle:240,1,wkm-sess-set')->name('workspace.workouts.sessions.sets');
    Route::post('/sessions/{id}/finish', [$wk, 'finishSession'])->whereUuid('id')->middleware('throttle:30,1,wkm-sess-finish')->name('workspace.workouts.sessions.finish');
    Route::delete('/sessions/{id}', [$wk, 'destroySession'])->whereUuid('id')->middleware('throttle:30,1,wkm-sess-delete')->name('workspace.workouts.sessions.destroy');
});
// Lane workout-mode (W-0628, W-0630): workout mode on the TV and the phone (one live workout, its steps) and the progress page of one exercise.
Route::middleware('auth')->prefix('workspace/workouts')->group(function () {
    $wm = \App\Http\Controllers\Personal\WorkoutModeController::class;
    Route::get('/live', [$wm, 'page'])->name('workspace.workouts.live');
    Route::get('/live/state', [$wm, 'state'])->middleware('throttle:240,1,wkt-live-state')->name('workspace.workouts.live.state');
    Route::post('/live/start', [$wm, 'start'])->middleware('throttle:30,1,wkt-live-start')->name('workspace.workouts.live.start');
    Route::post('/live/act', [$wm, 'act'])->middleware('throttle:240,1,wkt-live-act')->name('workspace.workouts.live.act');
    Route::get('/exercises/{id}', [$wm, 'exercise'])->whereUuid('id')->name('workspace.workouts.exercise');
    Route::get('/exercises/{id}/progress', [$wm, 'progress'])->whereUuid('id')->middleware('throttle:60,1,wkt-progress')->name('workspace.workouts.exercise.progress');
});

// Routines: a person's own named lists of steps. The page, the saves and the run button.
Route::middleware('auth')->prefix('workspace/routines')->group(function () {
    $rt = \App\Http\Controllers\Personal\RoutinesController::class;
    Route::get('/', [$rt, 'page'])->name('workspace.routines');
    Route::get('/list', [$rt, 'index'])->name('workspace.routines.list');
    Route::post('/', [$rt, 'store'])->middleware('throttle:30,1,jv-routines-save')->name('workspace.routines.store');
    Route::patch('/{id}', [$rt, 'update'])->whereUuid('id')->middleware('throttle:30,1,jv-routines-save')->name('workspace.routines.update');
    Route::delete('/{id}', [$rt, 'destroy'])->whereUuid('id')->name('workspace.routines.destroy');
    Route::post('/{id}/run', [$rt, 'run'])->whereUuid('id')->middleware('throttle:20,1,jv-routines-run')->name('workspace.routines.run');
    // W-0601: the owner decides the step a run waits at, and the page looks again at waiting runs.
    Route::post('/runs/{run}/decide', [$rt, 'decide'])->whereUuid('run')->middleware('throttle:30,1,jv-routines-decide')->name('workspace.routines.decide');
    Route::post('/check', [$rt, 'check'])->middleware('throttle:30,1,jv-routines-check')->name('workspace.routines.check');
});

// Lane workflow-editor (W-0755): the workflow editor (chart, dry run, run, file in and out, hook address, answers) and the incoming hook address.
Route::middleware('auth')->prefix('workspace/routines')->group(function () {
    $we = \App\Http\Controllers\Personal\WorkflowEditorController::class;
    Route::get('/editor', [$we, 'page'])->name('workspace.routines.editor');
    Route::get('/flow/{id}', [$we, 'show'])->whereUuid('id')->name('workspace.routines.flow.show');
    Route::post('/flow', [$we, 'store'])->middleware('throttle:30,1,wfe-save')->name('workspace.routines.flow.store');
    Route::put('/flow/{id}', [$we, 'update'])->whereUuid('id')->middleware('throttle:30,1,wfe-save')->name('workspace.routines.flow.update');
    Route::delete('/flow/{id}', [$we, 'destroy'])->whereUuid('id')->middleware('throttle:30,1,wfe-save')->name('workspace.routines.flow.destroy');
    Route::post('/flow/{id}/run', [$we, 'run'])->whereUuid('id')->middleware('throttle:20,1,wfe-run')->name('workspace.routines.flow.run');
    Route::post('/flow/{id}/dry', [$we, 'dry'])->whereUuid('id')->middleware('throttle:30,1,wfe-dry')->name('workspace.routines.flow.dry');
    Route::get('/flow/{id}/export', [$we, 'export'])->whereUuid('id')->middleware('throttle:30,1,wfe-export')->name('workspace.routines.flow.export');
    Route::post('/flow/import', [$we, 'import'])->middleware('throttle:10,1,wfe-import')->name('workspace.routines.flow.import');
    Route::post('/flow/{id}/hook', [$we, 'hook'])->whereUuid('id')->middleware('throttle:10,1,wfe-hook')->name('workspace.routines.flow.hook');
    Route::delete('/flow/{id}/hook', [$we, 'unhook'])->whereUuid('id')->middleware('throttle:10,1,wfe-hook')->name('workspace.routines.flow.unhook');
    Route::post('/runs/{run}/answer', [$we, 'answer'])->whereUuid('run')->middleware('throttle:30,1,wfe-answer')->name('workspace.routines.answer');
});
Route::post('/hooks/routines/{secret}', [\App\Http\Controllers\Personal\WorkflowEditorController::class, 'incoming'])->where('secret', '[A-Za-z0-9]{48}')
    ->middleware('throttle:60,1,wfe-hook-in')->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class])->name('routines.hook');

// Lane routine-pack (W-0677): the built-in routine templates, the fill of open placeholders, and the import of the flows of a feature package.
Route::middleware('auth')->prefix('workspace/routines/pack')->group(function () {
    $rp = \App\Http\Controllers\Personal\RoutinePackController::class;
    Route::get('/templates', [$rp, 'templates'])->middleware('throttle:60,1,rpk-read')->name('workspace.routines.pack.templates');
    Route::post('/templates/{id}', [$rp, 'add'])->where('id', '[a-z_]{1,40}')->middleware('throttle:30,1,rpk-add')->name('workspace.routines.pack.add');
    Route::get('/fills/{id}', [$rp, 'open'])->whereUuid('id')->middleware('throttle:60,1,rpk-read')->name('workspace.routines.pack.open');
    Route::post('/fills/{id}', [$rp, 'fill'])->whereUuid('id')->middleware('throttle:30,1,rpk-fill')->name('workspace.routines.pack.fill');
    Route::post('/import', [$rp, 'import'])->middleware('throttle:10,1,rpk-import')->name('workspace.routines.pack.import');
});

// Kept screen pictures: the pictures of the screen a person told the assistant to keep. Their own list, one picture, delete.
Route::middleware('auth')->prefix('workspace/screen-pictures')->group(function () {
    $sp = \App\Http\Controllers\Personal\ScreenPicturesController::class;
    Route::get('/', [$sp, 'page'])->name('workspace.screen-pictures');
    Route::get('/list', [$sp, 'index'])->name('workspace.screen-pictures.list');
    Route::get('/{id}', [$sp, 'show'])->whereUuid('id')->name('workspace.screen-pictures.show');
    Route::delete('/{id}', [$sp, 'destroy'])->whereUuid('id')->name('workspace.screen-pictures.destroy');
});

// My node: what this box hosts, the datastores and who may use them, sharing with peers, tools
// to add, and the assistant with its tools and surfaces. Read pages for any signed-in user.
Route::middleware('auth')->prefix('node')->group(function () {
    $n = \App\Http\Controllers\Node\NodeController::class;
    Route::get('/', [$n, 'home'])->name('node.home');
    Route::get('/people', [\App\Http\Controllers\Node\PeopleController::class, 'show'])->name('node.people');
    // Lane P1: the owner adds a person (RelationshipBook::invite, the call of the add-person guide) and cancels an open invite link.
    Route::post('/people/invite', [\App\Http\Controllers\Node\PeopleController::class, 'invite'])->middleware('throttle:20,1,jv-node-people-invite')->name('node.people.invite');
    // W-0666 (one sign-in): an owner gives or takes the node-operator permission of another account. Each act is recorded.
    Route::post('/people/{id}/operator', [\App\Http\Controllers\Node\PeopleController::class, 'givePermission'])->whereUuid('id')->middleware('throttle:20,1,osi-node-people-operator')->name('node.people.operator.give');
    Route::delete('/people/{id}/operator', [\App\Http\Controllers\Node\PeopleController::class, 'takePermission'])->whereUuid('id')->middleware('throttle:20,1,osi-node-people-operator')->name('node.people.operator.take');
    // Work row W-1069: the owner verifies a person of this box (F-IND-030).
    Route::post('/people/{id}/verify', [\App\Http\Controllers\Node\PeopleController::class, 'verify'])->whereUuid('id')->middleware('throttle:30,1,jv-node-people-verify')->name('node.people.verify');
    Route::delete('/people/invites/{id}', [\App\Http\Controllers\Node\PeopleController::class, 'cancel'])->whereUuid('id')->middleware('throttle:30,1,jv-node-people-invite')->name('node.people.invites.destroy');
    Route::get('/health', [\App\Http\Controllers\Node\HostHealthController::class, 'page'])->name('node.health');
    Route::get('/health/data', [\App\Http\Controllers\Node\HostHealthController::class, 'data'])->middleware('throttle:60,1,jv-node-health-data')->name('node.health.data');
    // W-0514 - the last stored measurement of what each service of this node uses. Read only.
    Route::get('/health/measure', [\App\Http\Controllers\Node\HostHealthController::class, 'measure'])->middleware('throttle:60,1,jv-node-health-measure')->name('node.health.measure');
    // Backups: when each kind was last made, checked and sent. The operator sets the target and starts a check.
    Route::get('/backups', [\App\Http\Controllers\Node\BackupsController::class, 'page'])->name('node.backups');
    Route::get('/backups/data', [\App\Http\Controllers\Node\BackupsController::class, 'data'])->middleware('throttle:60,1,jv-node-backups-data')->name('node.backups.data');
    Route::post('/backups/target', [\App\Http\Controllers\Node\BackupsController::class, 'target'])->middleware('throttle:20,1,jv-node-backups-target')->name('node.backups.target');
    Route::delete('/backups/target', [\App\Http\Controllers\Node\BackupsController::class, 'forget'])->middleware('throttle:20,1,jv-node-backups-target')->name('node.backups.forget');
    Route::post('/backups/check', [\App\Http\Controllers\Node\BackupsController::class, 'check'])->middleware('throttle:6,1,jv-node-backups-check')->name('node.backups.check');
    // Lane P1: Back up now (BackupRequests::make, the call of the back-up-box guide and the admin action).
    Route::post('/backups/make', [\App\Http\Controllers\Node\BackupsController::class, 'make'])->middleware('throttle:6,1,jv-node-backups-make')->name('node.backups.make');
    // W-0511, W-0513: how often each kind runs and how long copies stay, a restore test now, and letting the drive go before it is unplugged.
    Route::post('/backups/plan', [\App\Http\Controllers\Node\BackupsController::class, 'plan'])->middleware('throttle:30,1,jv-node-backups-plan')->name('node.backups.plan');
    Route::post('/backups/test', [\App\Http\Controllers\Node\BackupsController::class, 'test'])->middleware('throttle:6,1,jv-node-backups-test')->name('node.backups.test');
    Route::post('/backups/drive/rest', [\App\Http\Controllers\Node\BackupsController::class, 'rest'])->middleware('throttle:20,1,jv-node-backups-rest')->name('node.backups.drive.rest');
    Route::get('/data', [$n, 'data'])->name('node.data');
    Route::get('/sharing', [$n, 'sharing'])->name('node.sharing');
    Route::get('/bundles', [$n, 'bundles'])->name('node.bundles');
    Route::get('/assistant', [$n, 'assistant'])->name('node.assistant');
    Route::get('/assistant/tools', [$n, 'tools'])->name('node.assistant.tools');
    Route::get('/assistant/surfaces', [$n, 'surfaces'])->name('node.assistant.surfaces');
    // W-0523 - the assistant behind the drawer. W-0522 - every tool run passes AssistantAccess.
    Route::post('/assistant/chat', [\App\Http\Controllers\Node\AssistantChatController::class, 'chat'])
        // Lane voice-sounds (W-0731): a spoken turn on a display gets the confirm field (a sound, a sentence or both).
        ->middleware(['throttle:40,1', \App\Http\Middleware\AttachVoiceConfirm::class.':display'])->name('node.assistant.chat');
    // W-0524: the drawer reads one reply aloud on request, in the box's own voice. The browser's voice reads when the box has none.
    Route::post('/assistant/speak', [\App\Http\Controllers\Node\AssistantChatController::class, 'speak'])->middleware('throttle:60,1,jv-assistant-speak')->name('node.assistant.speak');
    // W-0519 - the assistant from the first login: the first-login step, and the model the operator shares with everyone.
    Route::get('/assistant/start', [\App\Http\Controllers\Node\NodeAssistantController::class, 'start'])->name('node.assistant.start');
    Route::post('/assistant/start/done', [\App\Http\Controllers\Node\NodeAssistantController::class, 'finish'])->middleware('throttle:20,1,jv-node-assistant-start')->name('node.assistant.start.done');
    Route::get('/assistant/shared', [\App\Http\Controllers\Node\NodeAssistantController::class, 'page'])->name('node.assistant.shared');
    Route::get('/assistant/shared/data', [\App\Http\Controllers\Node\NodeAssistantController::class, 'data'])->middleware('throttle:60,1,jv-node-assistant-shared-data')->name('node.assistant.shared.data');
    Route::post('/assistant/shared', [\App\Http\Controllers\Node\NodeAssistantController::class, 'save'])->middleware('throttle:20,1,jv-node-assistant-shared')->name('node.assistant.shared.save');
    Route::delete('/assistant/shared', [\App\Http\Controllers\Node\NodeAssistantController::class, 'forget'])->middleware('throttle:20,1,jv-node-assistant-shared')->name('node.assistant.shared.forget');
    // W-0521 - the choices on these screens are saved on the node, per person.
    Route::get('/choices', [\App\Http\Controllers\Node\NodeChoicesController::class, 'index'])->name('node.choices');
    Route::put('/choices/{key}', [\App\Http\Controllers\Node\NodeChoicesController::class, 'update'])->name('node.choices.save');
    // W-0526 - a person adds or removes a bundle, the node operator sets the node's choice, and the check says what works.
    Route::post('/bundles/set', [\App\Http\Controllers\Node\NodeBundlesController::class, 'set'])->middleware('throttle:30,1,jv-node-bundles-set')->name('node.bundles.set');
    Route::post('/bundles/check', [\App\Http\Controllers\Node\NodeBundlesController::class, 'check'])->middleware('throttle:12,1,jv-node-bundles-check')->name('node.bundles.check');
    // Lane bundles (W-0526): the operator asks the host to start, stop or check a bundle program; anyone signed in checks its health.
    Route::post('/bundles/programs/request', [\App\Http\Controllers\Node\BundleProgramsController::class, 'request'])->middleware('throttle:20,1,jv-bundles-programs-request')->name('node.bundles.programs.request');
    Route::post('/bundles/programs/check', [\App\Http\Controllers\Node\BundleProgramsController::class, 'check'])->middleware('throttle:12,1,jv-bundles-programs-check')->name('node.bundles.programs.check');
    // W-1118 - the owner of the box saves the Telegram app of the box for the bridge to Telegram.
    Route::post('/bundles/bridges/telegram', [\App\Http\Controllers\Node\ChatBridgesController::class, 'telegram'])->middleware('throttle:10,1,jv-bridges-telegram')->name('node.bundles.bridges.telegram');
    // Lane bundle-check (W-0747): the check before an install or a removal, the decision on it, and the separate removal of the data.
    Route::post('/bundles/checks/install', [\App\Http\Controllers\Node\BundleCheckController::class, 'install'])->middleware('throttle:30,1,jv-bck-install')->name('node.bundles.checks.install');
    Route::post('/bundles/checks/remove', [\App\Http\Controllers\Node\BundleCheckController::class, 'removal'])->middleware('throttle:30,1,jv-bck-remove')->name('node.bundles.checks.remove');
    Route::post('/bundles/checks/{id}/decide', [\App\Http\Controllers\Node\BundleCheckController::class, 'decide'])->whereUuid('id')->middleware('throttle:30,1,jv-bck-decide')->name('node.bundles.checks.decide');
    Route::post('/bundles/checks/{id}/remove-data', [\App\Http\Controllers\Node\BundleCheckController::class, 'removeData'])->whereUuid('id')->middleware('throttle:10,1,jv-bck-remove-data')->name('node.bundles.checks.remove-data');
    // W-0533 - the node operator switches a kit on or off for the whole node.
    Route::post('/kits', [\App\Http\Controllers\Node\NodeKitsController::class, 'set'])->middleware('throttle:30,1,jv-node-kits')->name('node.kits.set');
    // W-0494 - the node operator runs the Community kit as the simulation or as a real community.
    Route::post('/community-mode', [\App\Http\Controllers\Node\CommunityModeController::class, 'set'])->middleware('throttle:30,1,jv-node-community-mode')->name('node.community-mode.set');
    // W-0828 - the node operator turns the display-only community demo on or off.
    Route::post('/community-demo', [\App\Http\Controllers\Node\DemoDisplayController::class, 'set'])->middleware('throttle:30,1,jv-node-community-demo')->name('node.community-demo.set');
    // W-0564 - the coding agent as the assistant brain. Anyone signed in opens the page. Only the node owner sees and saves its settings and its runs.
    Route::get('/assistant/agent', [\App\Http\Controllers\Node\CodingAgentController::class, 'page'])->name('node.assistant.agent');
    Route::get('/assistant/agent/data', [\App\Http\Controllers\Node\CodingAgentController::class, 'data'])->middleware('throttle:60,1,jv-node-agent-data')->name('node.assistant.agent.data');
    Route::get('/assistant/agent/runs/{id}', [\App\Http\Controllers\Node\CodingAgentController::class, 'run'])->whereUuid('id')->middleware('throttle:120,1,jv-node-agent-run')->name('node.assistant.agent.run');
    Route::put('/assistant/agent', [\App\Http\Controllers\Node\CodingAgentController::class, 'save'])->middleware('throttle:20,1,jv-node-agent-save')->name('node.assistant.agent.save');
    // W-0552, W-0553 - maintenance actions from a fixed catalogue and the assistant lab notes. Both are for the node owner only.
    Route::get('/commands', [\App\Http\Controllers\Node\AdminCommandsController::class, 'page'])->name('node.commands');
    Route::get('/commands/data', [\App\Http\Controllers\Node\AdminCommandsController::class, 'data'])->middleware('throttle:60,1,jv-node-commands-data')->name('node.commands.data');
    Route::post('/commands/run', [\App\Http\Controllers\Node\AdminCommandsController::class, 'run'])->middleware('throttle:20,1,jv-node-commands-run')->name('node.commands.run');
    Route::get('/lab', [\App\Http\Controllers\Node\AssistantLabController::class, 'page'])->name('node.lab');
    Route::get('/lab/export', [\App\Http\Controllers\Node\AssistantLabController::class, 'export'])->middleware('throttle:20,1,jv-node-lab-export')->name('node.lab.export');
    Route::post('/lab', [\App\Http\Controllers\Node\AssistantLabController::class, 'store'])->middleware('throttle:30,1,jv-node-lab-save')->name('node.lab.store');
    Route::patch('/lab/{id}', [\App\Http\Controllers\Node\AssistantLabController::class, 'update'])->whereUuid('id')->middleware('throttle:60,1,jv-node-lab-save')->name('node.lab.update');
});
// Lane improve-lab (W-0553, W-0564) - the owner's change lab: stage a change in a separate working copy, read it, approve that exact diff, roll back the last one. Node owner only.
Route::middleware('auth')->prefix('node/lab/changes')->group(function () {
    $cl = \App\Http\Controllers\Node\ChangeLabController::class;
    Route::get('/', [$cl, 'page'])->name('node.changelab');
    Route::get('/data', [$cl, 'data'])->middleware('throttle:60,1,iml-data')->name('node.changelab.data');
    Route::post('/settings', [$cl, 'settings'])->middleware('throttle:10,1,iml-settings')->name('node.changelab.settings');
    Route::post('/open', [$cl, 'open'])->middleware('throttle:10,1,iml-open')->name('node.changelab.open');
    Route::post('/stage', [$cl, 'stage'])->middleware('throttle:10,1,iml-stage')->name('node.changelab.stage');
    Route::post('/agent', [$cl, 'agent'])->middleware('throttle:6,1,iml-agent')->name('node.changelab.agent');
    Route::post('/rollback', [$cl, 'rollback'])->middleware('throttle:6,1,iml-rollback')->name('node.changelab.rollback');
    Route::post('/{id}/approve', [$cl, 'approve'])->whereUuid('id')->middleware('throttle:10,1,iml-approve')->name('node.changelab.approve');
    Route::post('/{id}/reject', [$cl, 'reject'])->whereUuid('id')->middleware('throttle:20,1,iml-reject')->name('node.changelab.reject');
});
// W-1111 - code changes by several developers and agents: a change request with its own working copy and branch, live progress, reviews,
// approval of the exact diff, the join queue, the offer to linked boxes and the rollback. Node owner or operator only.
Route::middleware('auth')->prefix('node/code')->group(function () {
    $cw = \App\Http\Controllers\Node\CodeWorkController::class;
    Route::get('/', [$cw, 'page'])->name('node.code');
    Route::get('/data', [$cw, 'data'])->middleware('throttle:60,1,cdw-data')->name('node.code.data');
    Route::post('/ask', [$cw, 'ask'])->middleware('throttle:10,1,cdw-ask')->name('node.code.ask');
    Route::post('/tell', [$cw, 'tell'])->middleware('throttle:20,1,cdw-tell')->name('node.code.tell');
    Route::post('/settings', [$cw, 'settings'])->middleware('throttle:10,1,cdw-settings')->name('node.code.settings');
    Route::post('/agent', [$cw, 'agent'])->middleware('throttle:20,1,cdw-agent')->name('node.code.agent');
    Route::post('/rollback', [$cw, 'rollback'])->middleware('throttle:6,1,cdw-rollback')->name('node.code.rollback');
    Route::get('/{id}/progress', [$cw, 'progress'])->whereUuid('id')->middleware('throttle:120,1,cdw-progress')->name('node.code.progress');
    Route::post('/{id}/more', [$cw, 'more'])->whereUuid('id')->middleware('throttle:10,1,cdw-more')->name('node.code.more');
    Route::post('/{id}/review', [$cw, 'review'])->whereUuid('id')->middleware('throttle:10,1,cdw-review')->name('node.code.review');
    Route::post('/{id}/approve', [$cw, 'approve'])->whereUuid('id')->middleware('throttle:10,1,cdw-approve')->name('node.code.approve');
    Route::post('/{id}/reject', [$cw, 'reject'])->whereUuid('id')->middleware('throttle:20,1,cdw-reject')->name('node.code.reject');
    Route::post('/{id}/offer', [$cw, 'offer'])->whereUuid('id')->middleware('throttle:10,1,cdw-offer')->name('node.code.offer');
    Route::post('/{id}/take', [$cw, 'take'])->whereUuid('id')->middleware('throttle:10,1,cdw-take')->name('node.code.take');
});
// Lane node-update (W-0650) - update and roll back this node from a page. Node owner only; Update and Roll back ask for the password or the second factor again.
Route::middleware('auth')->prefix('node/update')->group(function () {
    $nu = \App\Http\Controllers\Node\NodeUpdateController::class;
    Route::get('/', [$nu, 'page'])->name('node.update');
    Route::get('/data', [$nu, 'data'])->middleware('throttle:120,1,nup-data')->name('node.update.data');
    Route::post('/check', [$nu, 'check'])->middleware('throttle:10,1,nup-check')->name('node.update.check');
    Route::post('/settings', [$nu, 'settings'])->middleware('throttle:20,1,nup-settings')->name('node.update.settings');
    Route::post('/start', [$nu, 'start'])->middleware('throttle:6,1,nup-start')->name('node.update.start');
    Route::post('/rollback', [$nu, 'rollback'])->middleware('throttle:6,1,nup-rollback')->name('node.update.rollback');
});
// Lane voice-loop (W-0551) - the newest speech accuracy measurement of the room voice loop, for the system page. Read only.
Route::middleware('auth')->get('/node/health/voice-accuracy', [\App\Http\Controllers\Node\VoiceAccuracyController::class, 'latest'])->middleware('throttle:60,1,vlp-accuracy')->name('node.health.voice-accuracy');
// W-0539 - reach this node from outside: anyone signed in reads the page, the node operator saves the address and the tunnel token and starts the address check. The last line is the open path the check asks for.
Route::middleware('auth')->prefix('node/reach')->group(function () {
    $p = \App\Http\Controllers\Node\PublicAccessController::class;
    Route::get('/', [$p, 'page'])->name('node.reach');
    Route::get('/data', [$p, 'data'])->middleware('throttle:60,1,jv-node-reach-data')->name('node.reach.data');
    Route::post('/', [$p, 'save'])->middleware('throttle:20,1,jv-node-reach-save')->name('node.reach.save');
    Route::delete('/', [$p, 'forget'])->middleware('throttle:20,1,jv-node-reach-save')->name('node.reach.forget');
    Route::post('/address-check', [$p, 'check'])->middleware('throttle:6,1,jv-node-reach-check')->name('node.reach.address-check');
    // W-0616 - the node operator asks the box to start or stop the tunnel. The host step of the box carries it out.
    Route::post('/tunnel', [$p, 'tunnel'])->middleware('throttle:12,1,jv-node-reach-tunnel')->name('node.reach.tunnel');
    // W-0539 - the box makes the tunnel at the provider by itself, with the DNS key it keeps or a key pasted one time.
    Route::post('/make', [$p, 'make'])->middleware('throttle:6,1,jv-node-reach-make')->name('node.reach.make');
    // W-0673 - the direct path at home: the node operator asks the box to start or stop port 443, and runs one check from inside the box.
    Route::post('/direct', [$p, 'direct'])->middleware('throttle:12,1,zo-node-reach-direct')->name('node.reach.direct');
    Route::post('/direct/check', [$p, 'directCheck'])->middleware('throttle:6,1,zo-node-reach-direct-check')->name('node.reach.direct.check');
    // Lane S2 (wn-reach-check) - the network check: the node operator starts a run on the queue, anyone signed in reads it.
    $nc = \App\Http\Controllers\Node\NetworkCheckController::class;
    Route::post('/check', [$nc, 'start'])->middleware('throttle:6,1,wn-reach-net-check')->name('node.reach.check');
    Route::get('/check/{id}', [$nc, 'show'])->whereUuid('id')->middleware('throttle:120,1,wn-reach-net-read')->name('node.reach.check.show');
});
Route::get('/reach-check', [\App\Http\Controllers\Node\PublicAccessController::class, 'answer'])->middleware('throttle:30,1,jv-reach-check')->name('reach.check');
// W-1037 - the TLS front of a public box asks here before it gets a certificate for a host name: yes only for a host name a site serves on this box, or a verified own domain. It answers a caller inside the box only.
Route::get('/tls-ask', [\App\Http\Controllers\Node\TlsAskController::class, 'ask'])->middleware('throttle:120,1,zo-tls-ask')->name('tls.ask');

// Join requests and peer links (W-0528): my links, my requests, the requests that wait for me, and the send, decide, withdraw and end actions.
Route::middleware('auth')->prefix('node/links')->group(function () {
    $jl = \App\Http\Controllers\Node\JoinLinksController::class;
    Route::get('/', [$jl, 'index'])->middleware('throttle:60,1,jv-node-links-data')->name('node.links');
    Route::post('/requests', [$jl, 'store'])->middleware('throttle:20,1,jv-node-links-send')->name('node.links.request');
    Route::post('/requests/{id}/decide', [$jl, 'decide'])->whereUuid('id')->middleware('throttle:30,1,jv-node-links-decide')->name('node.links.decide');
    Route::post('/requests/{id}/withdraw', [$jl, 'withdraw'])->whereUuid('id')->middleware('throttle:30,1,jv-node-links-decide')->name('node.links.withdraw');
    Route::post('/{id}/end', [$jl, 'end'])->whereUuid('id')->middleware('throttle:30,1,jv-node-links-end')->name('node.links.end');
});

// Lane satellite-node (W-0722, W-0723, W-0726): the kind of this node (full or satellite), joining a box to its main node as the person's own box, the catch-up and the voice setting. Anyone signed in reads; the owner sets the voice.
// Operator correction 2026-12-14: the kind is chosen at the first setup (PersonalFirstRunController). No route changes it after.
Route::middleware('auth')->prefix('node/kind')->group(function () {
    $sat = \App\Http\Controllers\Node\SatelliteController::class;
    Route::get('/', [$sat, 'page'])->name('node.kind');
    Route::get('/data', [$sat, 'data'])->middleware('throttle:60,1,sat-kind-data')->name('node.kind.data');
    Route::post('/join', [$sat, 'join'])->middleware('throttle:10,1,sat-kind-join')->name('node.kind.join');
    Route::post('/voice', [$sat, 'voice'])->middleware('throttle:20,1,sat-kind-voice')->name('node.kind.voice');
});

// Lane connect-node (W-0614): connect to another node. Anyone signed in reads the list. The owner switches links on, enters an address, confirms or refuses after comparing the numbers, and sends again.
Route::middleware('auth')->prefix('node/connect')->group(function () {
    $cn = \App\Http\Controllers\Node\ConnectNodeController::class;
    Route::get('/', [$cn, 'index'])->middleware('throttle:60,1,jv-node-connect-data')->name('node.connect');
    Route::post('/', [$cn, 'start'])->middleware('throttle:10,1,jv-node-connect-start')->name('node.connect.start');
    Route::post('/allow', [$cn, 'allow'])->middleware('throttle:10,1,jv-node-connect-allow')->name('node.connect.allow');
    Route::post('/{id}/confirm', [$cn, 'confirm'])->whereUuid('id')->middleware('throttle:30,1,jv-node-connect-decide')->name('node.connect.confirm');
    Route::post('/{id}/refuse', [$cn, 'refuse'])->whereUuid('id')->middleware('throttle:30,1,jv-node-connect-decide')->name('node.connect.refuse');
    Route::post('/{id}/resend', [$cn, 'resend'])->whereUuid('id')->middleware('throttle:20,1,jv-node-connect-resend')->name('node.connect.resend');
});

// join-approval lane (W-0615): the page "Who may join". Anyone signed in reads it; the service lets only an owner change a place's setting.
Route::middleware('auth')->prefix('settings/join-approval')->group(function () {
    $ja = \App\Http\Controllers\Personal\JoinApprovalController::class;
    Route::get('/', [$ja, 'page'])->name('settings.join-approval');
    Route::get('/data', [$ja, 'data'])->middleware('throttle:60,1,jv-join-approval-data')->name('settings.join-approval.data');
    Route::post('/', [$ja, 'save'])->middleware('throttle:30,1,jv-join-approval-save')->name('settings.join-approval.save');
});

// relationship-roles lane (W-0492): the Relationships page. Invite a person and name the relationship, answer, rename or end a tie, own words, household word rules.
Route::middleware('auth')->prefix('settings/relationships')->group(function () {
    $rl = \App\Http\Controllers\Personal\RelationshipsController::class;
    Route::get('/', [$rl, 'page'])->name('settings.relationships');
    Route::get('/data', [$rl, 'data'])->middleware('throttle:60,1,jv-rrl-data')->name('settings.relationships.data');
    Route::post('/invite', [$rl, 'invite'])->middleware('throttle:20,1,jv-rrl-invite')->name('settings.relationships.invite');
    Route::post('/words', [$rl, 'addWord'])->middleware('throttle:30,1,jv-rrl-words')->name('settings.relationships.words.store');
    Route::post('/words/remove', [$rl, 'removeWord'])->middleware('throttle:30,1,jv-rrl-words')->name('settings.relationships.words.remove');
    Route::post('/requests/{id}/answer', [$rl, 'answer'])->whereUuid('id')->middleware('throttle:30,1,jv-rrl-answer')->name('settings.relationships.answer');
    Route::post('/requests/{id}/withdraw', [$rl, 'withdraw'])->whereUuid('id')->middleware('throttle:30,1,jv-rrl-answer')->name('settings.relationships.withdraw');
    Route::post('/ties/{id}/name', [$rl, 'rename'])->whereUuid('id')->middleware('throttle:30,1,jv-rrl-name')->name('settings.relationships.rename');
    Route::delete('/ties/{id}', [$rl, 'end'])->whereUuid('id')->middleware('throttle:30,1,jv-rrl-end')->name('settings.relationships.end');
    Route::delete('/links/{id}', [$rl, 'cancelLink'])->whereUuid('id')->middleware('throttle:30,1,jv-rrl-end')->name('settings.relationships.links.destroy');
    Route::post('/households/{id}/rules', [$rl, 'householdRule'])->whereUuid('id')->middleware('throttle:30,1,jv-rrl-rules')->name('settings.relationships.rules');
    Route::post('/organizations/{id}/members/{user}', [$rl, 'memberWord'])->whereUuid(['id', 'user'])->middleware('throttle:30,1,jv-rrl-org')->name('settings.relationships.org-member');
});

// Consent ledger (W-0503): the page "What I share and what is shared with me", and the share, change, withdraw, give back and history actions.
Route::middleware('auth')->prefix('settings/sharing')->group(function () {
    $cn = \App\Http\Controllers\Personal\ConsentController::class;
    Route::get('/', [$cn, 'page'])->name('settings.sharing');
    Route::get('/list', [$cn, 'data'])->middleware('throttle:60,1,jv-consent-data')->name('settings.sharing.list');
    Route::post('/', [$cn, 'store'])->middleware('throttle:20,1,jv-consent-share')->name('settings.sharing.store');
    Route::post('/{id}', [$cn, 'update'])->whereUuid('id')->middleware('throttle:30,1,jv-consent-change')->name('settings.sharing.update');
    Route::post('/{id}/withdraw', [$cn, 'withdraw'])->whereUuid('id')->middleware('throttle:30,1,jv-consent-end')->name('settings.sharing.withdraw');
    Route::post('/{id}/release', [$cn, 'release'])->whereUuid('id')->middleware('throttle:30,1,jv-consent-end')->name('settings.sharing.release');
    Route::get('/{id}/history', [$cn, 'history'])->whereUuid('id')->middleware('throttle:60,1,jv-consent-data')->name('settings.sharing.history');
});

// Lane linked-shares (W-0617): share one calendar, note or file with a person on a linked node, and read what linked nodes share with me (marked, read-only).
Route::middleware('auth')->group(function () {
    $lsh = \App\Http\Controllers\Personal\LinkedSharesController::class;
    Route::get('/settings/linked-shares', [$lsh, 'shareable'])->middleware('throttle:60,1,lsh-shareable')->name('settings.linked-shares');
    Route::post('/settings/linked-shares', [$lsh, 'share'])->middleware('throttle:20,1,lsh-share')->name('settings.linked-shares.share');
    Route::get('/workspace/linked-shares', [$lsh, 'index'])->middleware('throttle:60,1,lsh-list')->name('workspace.linked-shares');
    Route::post('/workspace/linked-shares/refresh', [$lsh, 'refresh'])->middleware('throttle:10,1,lsh-refresh')->name('workspace.linked-shares.refresh');
    Route::get('/workspace/linked-shares/files/{id}', [$lsh, 'file'])->whereUuid('id')->middleware('throttle:30,1,lsh-file')->name('workspace.linked-shares.file');
});

// Resource offers (W-0506, W-0507, W-0529): what this node offers, what a person uses from others, the community shares and the relationship chart. Anyone signed in reads. The service checks each action.
Route::middleware('auth')->prefix('node/offers')->group(function () {
    $ro = \App\Http\Controllers\Node\ResourceOffersController::class;
    Route::get('/', [$ro, 'index'])->middleware('throttle:60,1,jv-node-offers-data')->name('node.offers');
    Route::post('/', [$ro, 'store'])->middleware('throttle:30,1,jv-node-offers-save')->name('node.offers.store');
    Route::post('/allotments', [$ro, 'allot'])->middleware('throttle:60,1,jv-node-offers-save')->name('node.offers.allot');
    Route::post('/uses/{id}/decide', [$ro, 'decide'])->whereUuid('id')->middleware('throttle:60,1,jv-node-offers-use')->name('node.offers.decide');
    Route::post('/uses/{id}/end', [$ro, 'end'])->whereUuid('id')->middleware('throttle:60,1,jv-node-offers-use')->name('node.offers.end');
    Route::post('/{id}', [$ro, 'change'])->whereUuid('id')->middleware('throttle:60,1,jv-node-offers-save')->name('node.offers.change');
    Route::post('/{id}/ask', [$ro, 'ask'])->whereUuid('id')->middleware('throttle:30,1,jv-node-offers-use')->name('node.offers.ask');
});

// resource-offers lane (W-0506): offers sent to and taken from linked nodes, the community targets, the own limits and the roles of member nodes. Anyone signed in reads. The services check each action.
Route::middleware('auth')->prefix('node/offers')->group(function () {
    $rw = \App\Http\Controllers\Node\ResourceOfferWireController::class;
    Route::get('/wire', [$rw, 'index'])->middleware('throttle:60,1,jv-rof-data')->name('node.offers.wire');
    Route::post('/settings', [$rw, 'settings'])->middleware('throttle:30,1,jv-rof-save')->name('node.offers.settings');
    Route::post('/roles', [$rw, 'roles'])->middleware('throttle:30,1,jv-rof-save')->name('node.offers.roles');
    Route::post('/{id}/send', [$rw, 'send'])->whereUuid('id')->middleware('throttle:20,1,jv-rof-send')->name('node.offers.send');
    Route::post('/received/{id}/answer', [$rw, 'reply'])->whereUuid('id')->middleware('throttle:30,1,jv-rof-answer')->name('node.offers.received.answer');
    Route::post('/wire/{id}/end', [$rw, 'end'])->whereUuid('id')->middleware('throttle:30,1,jv-rof-answer')->name('node.offers.wire.end');
});

// Copies on other boxes (W-0505): the page, its lists, and the start, send, check, move and stop actions on a copy of my data.
Route::middleware('auth')->prefix('settings/copies')->group(function () {
    $cp = \App\Http\Controllers\Personal\CopiesController::class;
    Route::get('/', [$cp, 'page'])->name('settings.copies');
    Route::get('/data', [$cp, 'data'])->middleware('throttle:60,1,jv-copies-data')->name('settings.copies.data');
    Route::post('/', [$cp, 'store'])->middleware('throttle:20,1,jv-copies-start')->name('settings.copies.store');
    Route::post('/{id}/send', [$cp, 'send'])->whereUuid('id')->middleware('throttle:12,1,jv-copies-send')->name('settings.copies.send');
    Route::post('/{id}/check', [$cp, 'check'])->whereUuid('id')->middleware('throttle:12,1,jv-copies-check')->name('settings.copies.check');
    Route::post('/{id}/move', [$cp, 'move'])->whereUuid('id')->middleware('throttle:12,1,jv-copies-move')->name('settings.copies.move');
    Route::post('/{id}/stop', [$cp, 'stop'])->whereUuid('id')->middleware('throttle:20,1,jv-copies-stop')->name('settings.copies.stop');
    // Work row W-1093: the owner's choice (closed or open) and what this box keeps for other boxes.
    Route::post('/{id}/sealing', [$cp, 'sealing'])->whereUuid('id')->middleware('throttle:20,1,jv-copies-sealing')->name('settings.copies.sealing');
    Route::post('/accepts', [$cp, 'accepts'])->middleware('throttle:20,1,jv-copies-accepts')->name('settings.copies.accepts');
});

// Lane copies-restore (W-0505): read a copy back into the tables (preview, then confirm), the list of restores, and the key file out and in.
Route::middleware('auth')->prefix('settings/copies')->group(function () {
    $cr = \App\Http\Controllers\Personal\CopyRestoreController::class;
    Route::get('/restores', [$cr, 'list'])->middleware('throttle:60,1,jv-cpr-list')->name('settings.copies.restores');
    Route::post('/{id}/restore', [$cr, 'preview'])->whereUuid('id')->middleware('throttle:6,1,jv-cpr-preview')->name('settings.copies.restore.preview');
    Route::post('/restores/{id}/confirm', [$cr, 'confirm'])->whereUuid('id')->middleware('throttle:6,1,jv-cpr-confirm')->name('settings.copies.restore.confirm');
    Route::post('/{id}/key', [$cr, 'exportKey'])->whereUuid('id')->middleware('throttle:6,1,jv-cpr-key-out')->name('settings.copies.key.export');
    Route::post('/import', [$cr, 'importKey'])->middleware('throttle:6,1,jv-cpr-key-in')->name('settings.copies.key.import');
});

// Node capability (W-0550): the "What runs where" page, the map behind it, and the person's communities read from the node that serves them. Every route is a read.
Route::middleware('auth')->prefix('settings/runs-where')->group(function () {
    $cp = \App\Http\Controllers\Node\CapabilityController::class;
    Route::get('/', [$cp, 'page'])->name('settings.runs-where');
    Route::get('/data', [$cp, 'data'])->middleware('throttle:30,1,jv-runs-where-data')->name('settings.runs-where.data');
    Route::get('/communities', [$cp, 'communities'])->middleware('throttle:30,1,jv-runs-where-communities')->name('settings.runs-where.communities');
    Route::get('/communities/{id}', [$cp, 'community'])->whereUuid('id')->middleware('throttle:60,1,jv-runs-where-community')->name('settings.runs-where.community');
});

// mesh-health lane (W-0619): the mesh health page. Anyone signed in reads the linked nodes and the deliveries that wait; the node operator presses Retry for one node or for all.
Route::middleware('auth')->prefix('settings/mesh-health')->group(function () {
    $mh = \App\Http\Controllers\Node\MeshHealthController::class;
    Route::get('/', [$mh, 'page'])->name('settings.mesh-health');
    Route::get('/data', [$mh, 'data'])->middleware('throttle:60,1,jv-mesh-health-data')->name('settings.mesh-health.data');
    // W-1116: the short form for the Box health page, and the question to every linked node now.
    Route::get('/brief', [$mh, 'brief'])->middleware('throttle:60,1,mesh-health-brief')->name('settings.mesh-health.brief');
    Route::post('/check', [$mh, 'check'])->middleware('throttle:6,1,mesh-health-check')->name('settings.mesh-health.check');
    Route::post('/retry', [$mh, 'retryAll'])->middleware('throttle:12,1,jv-mesh-health-retry')->name('settings.mesh-health.retry');
    Route::post('/{id}/retry', [$mh, 'retry'])->whereUuid('id')->middleware('throttle:30,1,jv-mesh-health-retry-one')->name('settings.mesh-health.retry-one');
    // Work rows W-0996 and W-0998 (rulings of 2026-12-19, night): a resync with one node, the wait of the mesh that the node operators agree on, and opening a place from the copy when its node does not answer. The node operator only.
    Route::post('/{id}/resync', [$mh, 'resync'])->whereUuid('id')->middleware('throttle:12,1,yq-mesh-resync')->name('settings.mesh-health.resync');
    Route::post('/wait', [$mh, 'proposeWait'])->middleware('throttle:12,1,yq-mesh-wait')->name('settings.mesh-health.wait');
    Route::post('/wait/{id}/answer', [$mh, 'answerWait'])->whereUuid('id')->middleware('throttle:30,1,yq-mesh-wait-answer')->name('settings.mesh-health.wait-answer');
    Route::post('/{id}/open-copy', [$mh, 'openCopy'])->whereUuid('id')->middleware('throttle:12,1,yq-mesh-open-copy')->name('settings.mesh-health.open-copy');
});

// Lane node-block-receipts (W-0691, W-0695): the operator blocks or asks to unblock a linked node after the password again; a person reads, files and retries filings carried to another node.
Route::middleware('auth')->group(function () {
    $nb = \App\Http\Controllers\Node\PeerBlockController::class;
    Route::post('/settings/mesh-health/{id}/block', [$nb, 'block'])->whereUuid('id')->middleware('throttle:10,1,jv-nbr-block')->name('settings.mesh-health.block');
    Route::post('/settings/mesh-health/{id}/unblock', [$nb, 'unblock'])->whereUuid('id')->middleware('throttle:10,1,jv-nbr-unblock')->name('settings.mesh-health.unblock');
    $cf = \App\Http\Controllers\Civic\CarriedFilingsController::class;
    Route::get('/civic/carried-filings', [$cf, 'index'])->middleware('throttle:60,1,jv-nbr-list')->name('civic.carried-filings');
    Route::post('/civic/carried-filings', [$cf, 'store'])->middleware('throttle:20,1,jv-nbr-file')->name('civic.carried-filings.store');
    Route::post('/civic/carried-filings/{id}/retry', [$cf, 'retry'])->whereUuid('id')->middleware('throttle:10,1,jv-nbr-retry')->name('civic.carried-filings.retry');
});

// Lane node-watch-copies (W-0742, W-0668): the watch and copies page. Anyone signed in reads it; only the node operator asks for a watch, decides one, names a copy home, removes a copy or runs a drill.
Route::middleware('auth')->prefix('settings/node-care')->group(function () {
    $nc = \App\Http\Controllers\Node\NodeCareController::class;
    Route::get('/', [$nc, 'page'])->name('settings.node-care');
    Route::get('/data', [$nc, 'data'])->middleware('throttle:60,1,jv-nwc-data')->name('settings.node-care.data');
    Route::post('/watches', [$nc, 'ask'])->middleware('throttle:12,1,jv-nwc-ask')->name('settings.node-care.watches.ask');
    Route::post('/watches/{id}/decide', [$nc, 'decide'])->whereUuid('id')->middleware('throttle:30,1,jv-nwc-decide')->name('settings.node-care.watches.decide');
    Route::post('/watches/{id}/end', [$nc, 'endWatch'])->whereUuid('id')->middleware('throttle:30,1,jv-nwc-end')->name('settings.node-care.watches.end');
    Route::post('/quiet', [$nc, 'quiet'])->middleware('throttle:12,1,jv-nwc-quiet')->name('settings.node-care.quiet');
    Route::post('/homes', [$nc, 'chooseHome'])->middleware('throttle:12,1,jv-nwc-home')->name('settings.node-care.homes');
    Route::post('/homes/{id}/stop', [$nc, 'stopHome'])->whereUuid('id')->middleware('throttle:20,1,jv-nwc-home-stop')->name('settings.node-care.homes.stop');
    Route::post('/send', [$nc, 'sendNow'])->middleware('throttle:6,1,jv-nwc-send')->name('settings.node-care.send');
    Route::post('/copies/{id}/remove', [$nc, 'removeCopy'])->whereUuid('id')->middleware('throttle:20,1,jv-nwc-remove')->name('settings.node-care.copies.remove');
    Route::post('/copies/{id}/drill', [$nc, 'drill'])->whereUuid('id')->middleware('throttle:6,1,jv-nwc-drill')->name('settings.node-care.copies.drill');
    Route::post('/hold', [$nc, 'holdSettings'])->middleware('throttle:20,1,jv-nwc-hold')->name('settings.node-care.hold');
});

// Lane two-node-check (W-0620): the two-node check page. Anyone signed in reads the results and the export block; only the node owner runs the check or removes left test rows.
Route::middleware('auth')->prefix('settings/two-node-check')->group(function () {
    $tn = \App\Http\Controllers\Node\TwoNodeCheckController::class;
    Route::get('/', [$tn, 'page'])->name('settings.two-node-check');
    Route::get('/data', [$tn, 'data'])->middleware('throttle:60,1,jv-two-node-check-data')->name('settings.two-node-check.data');
    Route::get('/export', [$tn, 'export'])->middleware('throttle:60,1,jv-two-node-check-export')->name('settings.two-node-check.export');
    Route::post('/run', [$tn, 'run'])->middleware('throttle:6,1,jv-two-node-check-run')->name('settings.two-node-check.run');
    Route::post('/cleanup', [$tn, 'cleanup'])->middleware('throttle:10,1,jv-two-node-check-cleanup')->name('settings.two-node-check.cleanup');
});

// Map data sources (W-0610, map-sources lane): the map data section of the "What runs where" page. Anyone signed in reads where the map comes from; the node operator asks for or stops a copy from a linked node.
Route::middleware('auth')->prefix('settings/map-sources')->group(function () {
    $ms = \App\Http\Controllers\Node\MapSourcesController::class;
    Route::get('/data', [$ms, 'data'])->middleware('throttle:60,1,jv-map-sources-data')->name('settings.map-sources.data');
    Route::get('/linked', [$ms, 'linked'])->middleware('throttle:20,1,jv-map-sources-linked')->name('settings.map-sources.linked');
    Route::post('/copy', [$ms, 'copy'])->middleware('throttle:10,1,jv-map-sources-copy')->name('settings.map-sources.copy');
    Route::post('/copy/{id}/stop', [$ms, 'stop'])->whereUuid('id')->middleware('throttle:20,1,jv-map-sources-stop')->name('settings.map-sources.stop');
});

// Lane import-tools (W-0665): the import page. It shows the import commands and the last runs; it starts nothing, an import runs only on the box.
Route::middleware('auth')->prefix('settings/import')->group(function () {
    $imp = \App\Http\Controllers\Personal\ImportToolsController::class;
    Route::get('/', [$imp, 'page'])->name('settings.import');
    Route::get('/data', [$imp, 'data'])->middleware('throttle:60,1,jv-import-tools-data')->name('settings.import.data');
});

// Lane atlas-boot (W-0693, W-0718, W-0721): the Map settings page (on the Atlas or off, organization and node points, the map background, the people-layer grid), the public background choice, and the boot state a waiting place polls.
Route::middleware('auth')->prefix('settings/map')->group(function () {
    $atb = \App\Http\Controllers\Personal\MapSettingsController::class;
    Route::get('/', [$atb, 'page'])->name('settings.map');
    Route::get('/data', [$atb, 'data'])->middleware('throttle:60,1,atb-map-data')->name('settings.map.data');
    Route::post('/presence', [$atb, 'presence'])->middleware('throttle:20,1,atb-map-presence')->name('settings.map.presence');
    Route::put('/background', [$atb, 'saveBackground'])->middleware('throttle:20,1,atb-map-background')->name('settings.map.background');
    Route::put('/layer', [$atb, 'saveLayer'])->middleware('throttle:20,1,atb-map-layer')->name('settings.map.layer');
    Route::post('/organizations/{org}', [$atb, 'organization'])->whereUuid('org')->middleware('throttle:20,1,atb-map-org')->name('settings.map.organization');
    Route::post('/node', [$atb, 'node'])->middleware('throttle:20,1,atb-map-node')->name('settings.map.node');
    // W-1116: how a person, an organization or this node shows on the map. A square is three whole numbers; no position is sent.
    Route::put('/choice', [$atb, 'choice'])->middleware('throttle:20,1,map-choice-save')->name('settings.map.choice');
    Route::post('/choice/square', [$atb, 'square'])->middleware('throttle:60,1,map-choice-square')->name('settings.map.choice.square');
    Route::post('/choice/preview', [$atb, 'preview'])->middleware('throttle:60,1,map-choice-preview')->name('settings.map.choice.preview');
});
Route::get('/api/maps/background', [\App\Http\Controllers\Personal\MapSettingsController::class, 'background'])->middleware('throttle:120,1,atb-map-bg')->name('maps.background');
Route::get('/api/jurisdictions/{place}/boot-state', [\App\Http\Controllers\System\BootFrontController::class, 'state'])->whereUuid('place')->middleware('throttle:60,1,atb-boot-state')->name('jurisdictions.boot-state');
// W-1094: the answer of a place to a founding notice (accept the suggested founding map, or make its own through the election board).
Route::post('/api/jurisdictions/{place}/founding-notices/{notice}/accept', [\App\Http\Controllers\Jurisdictions\FoundingNoticeController::class, 'accept'])->whereUuid(['place', 'notice'])->middleware('auth')->name('jurisdictions.founding-notices.accept');
Route::post('/api/jurisdictions/{place}/founding-notices/{notice}/own-map', [\App\Http\Controllers\Jurisdictions\FoundingNoticeController::class, 'ownMap'])->whereUuid(['place', 'notice'])->middleware('auth')->name('jurisdictions.founding-notices.own-map');

// Names of this box (W-0497, W-0499): anyone signed in reads the DNS zone and the relays, the node operator saves addresses and offers, asks for or ends a relay.
Route::middleware('auth')->prefix('node/zone')->group(function () {
    $zr = \App\Http\Controllers\Node\ZoneRelayController::class;
    Route::get('/', [$zr, 'page'])->name('node.zone');
    Route::get('/data', [$zr, 'data'])->middleware('throttle:60,1,jv-node-zone-data')->name('node.zone.data');
    Route::post('/', [$zr, 'save'])->middleware('throttle:20,1,jv-node-zone-save')->name('node.zone.save');
    Route::post('/relay/offer', [$zr, 'offer'])->middleware('throttle:20,1,jv-node-zone-relay')->name('node.zone.relay.offer');
    Route::post('/relay/ask', [$zr, 'ask'])->middleware('throttle:10,1,jv-node-zone-relay')->name('node.zone.relay.ask');
    Route::post('/relay/{id}/end', [$zr, 'end'])->whereUuid('id')->middleware('throttle:20,1,jv-node-zone-relay')->name('node.zone.relay.end');
});

// W-0673, W-0824 - names at home: the entries for the DNS server of the home network (pfSense host overrides). Anyone signed in reads the page; the addresses and the check are for the node operator.
Route::middleware('auth')->prefix('node/local-names')->group(function () {
    $ln = \App\Http\Controllers\Node\LocalNamesController::class;
    Route::get('/', [$ln, 'page'])->name('node.local-names');
    Route::post('/check', [$ln, 'check'])->middleware('throttle:6,1,jv-node-local-names')->name('node.local-names.check');
});

// W-1112 - what is open: the services of this box that listen, what the firewall helper sees, and the switch that closes the box. Anyone signed in reads the list; what the box really does, and every act, are for the node operator.
Route::middleware('auth')->prefix('node/exposed')->group(function () {
    $xp = \App\Http\Controllers\Node\ExposedController::class;
    Route::get('/', [$xp, 'page'])->name('node.exposed');
    Route::get('/data', [$xp, 'data'])->middleware('throttle:90,1,jv-node-exposed-data')->name('node.exposed.data');
    Route::post('/firewall', [$xp, 'firewall'])->middleware('throttle:20,1,jv-node-exposed')->name('node.exposed.firewall');
    Route::post('/reach', [$xp, 'reach'])->middleware('throttle:30,1,jv-node-exposed')->name('node.exposed.reach');
});

// Remote login and sound of this box (BoxControl): the page for the node operator, and the addresses that the page and the first start use.
// Before any account exists, only the device at home that runs the first start may call them (BoxControlController::admit).
Route::get('/node/controls', [\App\Http\Controllers\Node\BoxControlController::class, 'page'])->middleware('auth')->name('node.controls');
Route::get('/settings/box-sound', [\App\Http\Controllers\Node\BoxControlController::class, 'page'])->middleware('auth')->name('settings.box-sound');
Route::prefix('api/box-control')->group(function () {
    $bc = \App\Http\Controllers\Node\BoxControlController::class;
    Route::get('/', [$bc, 'state'])->middleware('throttle:120,1,box-control-state')->name('api.box-control');
    Route::get('/level', [$bc, 'level'])->middleware('throttle:600,1,box-control-level')->name('api.box-control.level');
    Route::post('/level', [$bc, 'setLevel'])->middleware('throttle:600,1,box-control-set-level')->name('api.box-control.set-level');
    Route::get('/power', [$bc, 'power'])->middleware('throttle:120,1,box-control-power')->name('api.box-control.power');
    Route::post('/power', [$bc, 'setPower'])->middleware('throttle:20,1,box-control-set-power')->name('api.box-control.set-power');
    Route::get('/corner', [$bc, 'corner'])->middleware('throttle:240,1,box-control-corner')->name('api.box-control.corner');
    Route::post('/mic', [$bc, 'setMic'])->middleware('throttle:60,1,box-control-mic')->name('api.box-control.mic');
    Route::post('/remote-login', [$bc, 'remoteLogin'])->middleware('throttle:10,1,box-control-login')->name('api.box-control.remote-login');
    // A computer at home asks to log in, and the person at the box lets it in (LoginDoor).
    Route::post('/listen', [$bc, 'listen'])->middleware('throttle:30,1,box-control-listen')->name('api.box-control.listen');
    Route::post('/let-in', [$bc, 'letIn'])->middleware('throttle:20,1,box-control-let-in')->name('api.box-control.let-in');
    Route::post('/knock', [$bc, 'knock'])->middleware('throttle:10,1,box-control-knock')->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class)->name('api.box-control.knock');
    Route::get('/knock/{id}', [$bc, 'knocked'])->whereUuid('id')->middleware('throttle:120,1,box-control-knocked')->name('api.box-control.knocked');
    Route::post('/sound', [$bc, 'sound'])->middleware('throttle:90,1,box-control-sound')->name('api.box-control.sound');
    Route::post('/voice', [$bc, 'voice'])->middleware(['auth', 'throttle:20,1,box-control-voice'])->name('api.box-control.voice');
});

// W-1112 - the private network between linked boxes: the meeting point, the boxes on it, and the switches. Anyone signed in reads whether this box is on it; the rest is for the node operator.
Route::middleware('auth')->prefix('node/network')->group(function () {
    $pn = \App\Http\Controllers\Node\PrivateNetworkController::class;
    Route::get('/', [$pn, 'page'])->name('node.network');
    Route::get('/data', [$pn, 'data'])->middleware('throttle:60,1,jv-node-network-data')->name('node.network.data');
    Route::post('/act', [$pn, 'act'])->middleware('throttle:20,1,jv-node-network')->name('node.network.act');
});

// W-1112 - the phones and computers of the household on that network. Each person adds and removes their own; the switches are for the node operator.
Route::middleware('auth')->prefix('node/my-devices')->group(function () {
    $md = \App\Http\Controllers\Node\MyDevicesController::class;
    Route::get('/', [$md, 'page'])->name('node.my-devices');
    Route::get('/data', [$md, 'data'])->middleware('throttle:60,1,jv-node-my-devices-data')->name('node.my-devices.data');
    Route::post('/act', [$md, 'act'])->middleware('throttle:20,1,jv-node-my-devices')->name('node.my-devices.act');
});

// Row W-1115 - the signing program (DocuSeal): its name, its door and its connection. Anyone signed in reads whether it is ready; the rest is for the owner of the box.
Route::middleware('auth')->prefix('node/signing')->group(function () {
    $sg = \App\Http\Controllers\Node\SigningController::class;
    Route::get('/', [$sg, 'page'])->name('node.signing');
    Route::get('/data', [$sg, 'data'])->middleware('throttle:60,1,sgn-data')->name('node.signing.data');
    Route::get('/open', [$sg, 'open'])->middleware('throttle:20,1,sgn-open')->name('node.signing.open');
    Route::post('/program', [$sg, 'program'])->middleware('throttle:12,1,sgn-program')->name('node.signing.program');
    Route::post('/address', [$sg, 'address'])->middleware('throttle:20,1,sgn-address')->name('node.signing.address');
    Route::post('/tunnel', [$sg, 'tunnel'])->middleware('throttle:6,1,sgn-tunnel')->name('node.signing.tunnel');
    Route::post('/check', [$sg, 'check'])->middleware('throttle:6,1,sgn-check')->name('node.signing.check');
    Route::post('/test', [$sg, 'test'])->middleware('throttle:12,1,sgn-test')->name('node.signing.test');
    Route::post('/sheet', [$sg, 'sheet'])->middleware('throttle:12,1,sgn-sheet')->name('node.signing.sheet');
    Route::post('/webhook', [$sg, 'webhook'])->middleware('throttle:6,1,sgn-webhook')->name('node.signing.webhook');
});
// Row W-1115 - what docker/nginx/signing.conf asks at the name of the signing program. That name has no session of the app, so these have none.
Route::withoutMiddleware('web')->prefix('signing')->group(function () {
    $sd = \App\Http\Controllers\Node\SigningDoorController::class;
    Route::get('/door', [$sd, 'door'])->middleware('throttle:30,1,sgn-door')->name('signing.door');
    Route::get('/pass', [$sd, 'pass'])->name('signing.pass');
    Route::get('/closed', [$sd, 'closed'])->name('signing.closed');
    Route::get('/off', [$sd, 'off'])->name('signing.off');
    Route::post('/webhook', \App\Http\Controllers\Signing\SigningWebhookController::class)->middleware('throttle:120,1,sgn-call')->name('signing.webhook');
});
// Row W-1115 - documents out for signature: agreements, contracts and documents of an organization. Each answer is for the people who sign and the parties only.
Route::middleware('auth')->prefix('signatures')->group(function () {
    $sr = \App\Http\Controllers\Signing\SignatureRequestController::class;
    Route::get('/', [$sr, 'page'])->name('signatures.page');
    Route::get('/members/{subject}', [$sr, 'members'])->whereUuid('subject')->middleware('throttle:60,1,sgr-read')->name('signatures.members');
    Route::get('/waiting', [$sr, 'waiting'])->middleware('throttle:60,1,sgr-read')->name('signatures.waiting');
    Route::get('/sheet.pdf', [$sr, 'sheet'])->middleware('throttle:20,1,sgr-sheet')->name('signatures.sheet');
    Route::get('/for/{type}/{subject}', [$sr, 'subject'])->whereIn('type', \App\Services\Signing\SignatureSubjects::TYPES)->whereUuid('subject')->middleware('throttle:60,1,sgr-read')->name('signatures.subject');
    Route::post('/', [$sr, 'send'])->middleware('throttle:10,1,sgr-send')->name('signatures.send');
    Route::get('/{signature}', [$sr, 'show'])->whereUuid('signature')->middleware('throttle:60,1,sgr-read')->name('signatures.show');
    Route::post('/{signature}/check', [$sr, 'check'])->whereUuid('signature')->middleware('throttle:12,1,sgr-check')->name('signatures.check');
    Route::post('/{signature}/confirm', [$sr, 'confirm'])->whereUuid('signature')->middleware('throttle:12,1,sgr-confirm')->name('signatures.confirm');
    Route::post('/{signature}/cancel', [$sr, 'cancel'])->whereUuid('signature')->middleware('throttle:12,1,sgr-cancel')->name('signatures.cancel');
    Route::get('/{signature}/files/{file}', [$sr, 'file'])->whereUuid('signature')->whereIn('file', \App\Services\Signing\SignatureRequests::FILES)->middleware('throttle:60,1,sgr-file')->name('signatures.file');
});

// Row W-1115 - the page of a guest who signs with no account. No sign-in: the address is signed by this box and only the sender and the guest have it.
Route::middleware(['signed:relative', 'throttle:60,1,sgr-guest'])->prefix('signatures/guest')->group(function () {
    $sr = \App\Http\Controllers\Signing\SignatureRequestController::class;
    Route::get('/{signer}', [$sr, 'guest'])->whereUuid('signer')->name('signatures.guest');
    Route::get('/{signer}/{file}', [$sr, 'guestFile'])->whereUuid('signer')->whereIn('file', \App\Services\Signing\SignatureRequests::FILES)->name('signatures.guest.file');
});

// Lane parity-page (W-0632, W-0536): the home assistant parity page. Anyone signed in reads it; only the node operator sets a mark.
Route::middleware('auth')->prefix('node/parity')->group(function () {
    $pp = \App\Http\Controllers\Node\ParityController::class;
    Route::get('/', [$pp, 'page'])->name('node.parity');
    Route::post('/mark', [$pp, 'mark'])->middleware('throttle:60,1,pty-mark')->name('node.parity.mark');
});

// Lane media-worker (W-0633, W-0634): the media worker page of the node (anyone signed in reads it, only the node operator switches it), and content projects of a person or an organization.
Route::middleware('auth')->group(function () {
    $mw = \App\Http\Controllers\Node\MediaWorkerController::class;
    Route::get('/node/media-worker', [$mw, 'page'])->name('node.media-worker');
    Route::get('/node/media-worker/data', [$mw, 'data'])->middleware('throttle:60,1,mwk-data')->name('node.media-worker.data');
    Route::post('/node/media-worker/switch', [$mw, 'toggle'])->middleware('throttle:20,1,mwk-switch')->name('node.media-worker.switch');
    $cp = \App\Http\Controllers\Personal\ContentProjectsController::class;
    Route::get('/workspace/content', [$cp, 'index'])->name('workspace.content');
    Route::get('/workspace/content/list', [$cp, 'listing'])->middleware('throttle:60,1,mwk-list')->name('workspace.content.list');
    Route::post('/workspace/content', [$cp, 'store'])->middleware('throttle:20,1,mwk-create')->name('workspace.content.store');
    Route::post('/workspace/content/jobs/{job}/{action}', [$cp, 'job'])->whereUuid('job')->where('action', 'pause|resume|cancel')->middleware('throttle:60,1,mwk-job')->name('workspace.content.job');
    Route::get('/workspace/content/{id}', [$cp, 'show'])->whereUuid('id')->name('workspace.content.show');
    Route::get('/workspace/content/{id}/data', [$cp, 'data'])->whereUuid('id')->middleware('throttle:120,1,mwk-read')->name('workspace.content.data');
    Route::patch('/workspace/content/{id}', [$cp, 'update'])->whereUuid('id')->middleware('throttle:30,1,mwk-change')->name('workspace.content.update');
    Route::post('/workspace/content/{id}/archive', [$cp, 'archive'])->whereUuid('id')->middleware('throttle:30,1,mwk-change')->name('workspace.content.archive');
    Route::get('/workspace/content/{id}/library', [$cp, 'library'])->whereUuid('id')->middleware('throttle:120,1,mwk-library')->name('workspace.content.library');
    Route::post('/workspace/content/{id}/items/library', [$cp, 'addFromLibrary'])->whereUuid('id')->middleware('throttle:60,1,mwk-add')->name('workspace.content.items.library');
    Route::post('/workspace/content/{id}/items/upload', [$cp, 'upload'])->whereUuid('id')->middleware('throttle:20,1,mwk-upload')->name('workspace.content.items.upload');
    Route::delete('/workspace/content/{id}/items/{item}', [$cp, 'removeItem'])->whereUuid('id')->whereUuid('item')->middleware('throttle:60,1,mwk-add')->name('workspace.content.items.remove');
    Route::post('/workspace/content/{id}/jobs', [$cp, 'queue'])->whereUuid('id')->middleware('throttle:30,1,mwk-queue')->name('workspace.content.jobs');
});

// Lane raw-recording (W-0635): the products of one raw recording in a content project (transcript, repeated lines, trimmed master, audio, captions, thumbnails).
Route::middleware('auth')->group(function () {
    $rr = \App\Http\Controllers\Personal\RawRecordingController::class;
    Route::get('/workspace/content/{id}/recording/{item}', [$rr, 'status'])->whereUuid('id')->whereUuid('item')->middleware('throttle:120,1,rrc-read')->name('workspace.content.recording');
    Route::post('/workspace/content/{id}/recording/{item}/prepare', [$rr, 'prepare'])->whereUuid('id')->whereUuid('item')->middleware('throttle:20,1,rrc-prepare')->name('workspace.content.recording.prepare');
    Route::post('/workspace/content/{id}/recording/{item}/run/{stage}', [$rr, 'runStage'])->whereUuid('id')->whereUuid('item')->where('stage', 'transcript|takes|trim|audio|captions|thumbnails')->middleware('throttle:30,1,rrc-run')->name('workspace.content.recording.run');
    Route::get('/workspace/content/{id}/takes/{takes}', [$rr, 'review'])->whereUuid('id')->whereUuid('takes')->middleware('throttle:120,1,rrc-review')->name('workspace.content.takes');
    Route::post('/workspace/content/{id}/takes/{takes}', [$rr, 'accept'])->whereUuid('id')->whereUuid('takes')->middleware('throttle:30,1,rrc-accept')->name('workspace.content.takes.accept');
});

// Lane cuts-formats (W-0636): the cut page of a content project, and its files and caption files for the player. Read through the project's audience; cuts are queued on the project's job route.
Route::middleware('auth')->group(function () {
    $cc = \App\Http\Controllers\Personal\ContentCutsController::class;
    Route::get('/workspace/content/{id}/cuts', [$cc, 'page'])->whereUuid('id')->name('workspace.content.cuts');
    Route::get('/workspace/content/{id}/items/{item}/file', [$cc, 'file'])->whereUuid('id')->whereUuid('item')->middleware('throttle:600,1,cut-file')->name('workspace.content.items.file');
    Route::get('/workspace/content/{id}/items/{item}/captions.vtt', [$cc, 'captions'])->whereUuid('id')->whereUuid('item')->middleware('throttle:240,1,cut-captions')->name('workspace.content.items.captions');
});

// Lane project-files: a large recording sent into a content project in pieces (start, read the count, one piece, stop). Only a person who changes the project sends.
Route::middleware('auth')->group(function () {
    $pu = \App\Http\Controllers\Personal\ProjectUploadsController::class;
    Route::post('/workspace/content/{id}/uploads', [$pu, 'start'])->whereUuid('id')->middleware('throttle:60,1,pjf-upload-start')->name('workspace.content.uploads.start');
    Route::get('/workspace/content/{id}/uploads/{upload}', [$pu, 'show'])->whereUuid('id')->whereUuid('upload')->middleware('throttle:240,1,pjf-upload-show')->name('workspace.content.uploads.show');
    Route::post('/workspace/content/{id}/uploads/{upload}/chunk', [$pu, 'chunk'])->whereUuid('id')->whereUuid('upload')->middleware('throttle:600,1,pjf-upload-chunk')->name('workspace.content.uploads.chunk');
    Route::delete('/workspace/content/{id}/uploads/{upload}', [$pu, 'destroy'])->whereUuid('id')->whereUuid('upload')->middleware('throttle:60,1,pjf-upload-stop')->name('workspace.content.uploads.stop');
});

// Lane text-translation (W-0637): translation of caption files and transcripts of a content project, the page beside the source, and the glossary of an owner.
Route::middleware('auth')->group(function () {
    $tr = \App\Http\Controllers\Personal\ContentTranslationController::class;
    Route::get('/workspace/content/glossary', [$tr, 'glossaryPage'])->name('workspace.content.glossary');
    Route::get('/workspace/content/glossary/terms', [$tr, 'glossaryList'])->middleware('throttle:120,1,ttr-gread')->name('workspace.content.glossary.terms');
    Route::post('/workspace/content/glossary/terms', [$tr, 'glossaryAdd'])->middleware('throttle:60,1,ttr-gsave')->name('workspace.content.glossary.add');
    Route::delete('/workspace/content/glossary/terms/{term}', [$tr, 'glossaryRemove'])->whereUuid('term')->middleware('throttle:60,1,ttr-gsave')->name('workspace.content.glossary.remove');
    Route::get('/workspace/content/{id}/translations', [$tr, 'overview'])->whereUuid('id')->middleware('throttle:120,1,ttr-read')->name('workspace.content.translations');
    Route::post('/workspace/content/{id}/translations', [$tr, 'queue'])->whereUuid('id')->middleware('throttle:30,1,ttr-queue')->name('workspace.content.translations.queue');
    Route::post('/workspace/content/{id}/captions/upload', [$tr, 'upload'])->whereUuid('id')->middleware('throttle:20,1,ttr-upload')->name('workspace.content.captions.upload');
    Route::get('/workspace/content/{id}/translations/{item}', [$tr, 'show'])->whereUuid('id')->whereUuid('item')->name('workspace.content.translation');
    Route::get('/workspace/content/{id}/translations/{item}/data', [$tr, 'data'])->whereUuid('id')->whereUuid('item')->middleware('throttle:120,1,ttr-read')->name('workspace.content.translation.data');
    Route::patch('/workspace/content/{id}/translations/{item}/lines', [$tr, 'saveLines'])->whereUuid('id')->whereUuid('item')->middleware('throttle:60,1,ttr-lines')->name('workspace.content.translation.lines');
    Route::post('/workspace/content/{id}/translations/{item}/review', [$tr, 'review'])->whereUuid('id')->whereUuid('item')->middleware('throttle:30,1,ttr-review')->name('workspace.content.translation.review');
});

// Lane content-board (W-0639): the content board of a person or of an organization the person belongs to. Read only.
Route::middleware('auth')->group(function () {
    Route::get('/workspace/content/board', [\App\Http\Controllers\Personal\ContentBoardController::class, 'page'])->name('workspace.content.board');
    Route::get('/workspace/content/board/data', [\App\Http\Controllers\Personal\ContentBoardController::class, 'data'])->middleware('throttle:120,1,cbd-read')->name('workspace.content.board.data');
});

// Lane deck-factory (W-0646): pitch decks of a content project. Read through the project's audience; only the owner or an officer of the owning organization changes a deck.
Route::middleware('auth')->group(function () {
    $dk = \App\Http\Controllers\Personal\ContentDecksController::class;
    Route::get('/workspace/content/{id}/decks', [$dk, 'listing'])->whereUuid('id')->middleware('throttle:120,1,dck-list')->name('workspace.content.decks');
    Route::post('/workspace/content/{id}/decks', [$dk, 'store'])->whereUuid('id')->middleware('throttle:10,1,dck-build')->name('workspace.content.decks.store');
    Route::get('/workspace/content/{id}/decks/{deck}', [$dk, 'page'])->whereUuid('id')->whereUuid('deck')->name('workspace.content.decks.show');
    Route::get('/workspace/content/{id}/decks/{deck}/data', [$dk, 'data'])->whereUuid('id')->whereUuid('deck')->middleware('throttle:120,1,dck-read')->name('workspace.content.decks.data');
    Route::get('/workspace/content/{id}/decks/{deck}/present', [$dk, 'present'])->whereUuid('id')->whereUuid('deck')->name('workspace.content.decks.present');
    Route::get('/workspace/content/{id}/decks/{deck}/print', [$dk, 'printView'])->whereUuid('id')->whereUuid('deck')->name('workspace.content.decks.print');
    Route::get('/workspace/content/{id}/decks/{deck}/pdf', [$dk, 'pdf'])->whereUuid('id')->whereUuid('deck')->middleware('throttle:30,1,dck-pdf')->name('workspace.content.decks.pdf');
    Route::patch('/workspace/content/{id}/decks/{deck}', [$dk, 'rename'])->whereUuid('id')->whereUuid('deck')->middleware('throttle:60,1,dck-save')->name('workspace.content.decks.rename');
    Route::post('/workspace/content/{id}/decks/{deck}/slides', [$dk, 'addSlide'])->whereUuid('id')->whereUuid('deck')->middleware('throttle:60,1,dck-save')->name('workspace.content.decks.slides.add');
    Route::post('/workspace/content/{id}/decks/{deck}/order', [$dk, 'reorder'])->whereUuid('id')->whereUuid('deck')->middleware('throttle:60,1,dck-save')->name('workspace.content.decks.order');
    Route::get('/workspace/content/{id}/decks/{deck}/pictures', [$dk, 'pictures'])->whereUuid('id')->whereUuid('deck')->middleware('throttle:120,1,dck-pictures')->name('workspace.content.decks.pictures');
    Route::patch('/workspace/content/{id}/decks/{deck}/slides/{slide}', [$dk, 'saveSlide'])->whereUuid('id')->whereUuid('deck')->whereUuid('slide')->middleware('throttle:120,1,dck-save')->name('workspace.content.decks.slides.save');
    Route::delete('/workspace/content/{id}/decks/{deck}/slides/{slide}', [$dk, 'removeSlide'])->whereUuid('id')->whereUuid('deck')->whereUuid('slide')->middleware('throttle:60,1,dck-save')->name('workspace.content.decks.slides.remove');
    Route::get('/workspace/content/{id}/decks/{deck}/slides/{slide}/picture', [$dk, 'picture'])->whereUuid('id')->whereUuid('deck')->whereUuid('slide')->middleware('throttle:600,1,dck-picture')->name('workspace.content.decks.slides.picture');
});

// Lane post-org-join: removing a whole deck asks for a confirmation and removes its slides in the same act.
Route::middleware('auth')->delete('/workspace/content/{id}/decks/{deck}', \App\Http\Controllers\Personal\DeckRemoveController::class)
    ->whereUuid('id')->whereUuid('deck')->middleware('throttle:30,1,poj-deck-remove')->name('workspace.content.decks.remove');

// Lane player-gaps (W-0745): how a library file plays (directly, or from a browser-playable copy the media worker makes), and the copy of the person's own file.
Route::middleware('auth')->group(function () {
    $plg = \App\Http\Controllers\Personal\PlayCopyController::class;
    Route::post('/workspace/media/play', [$plg, 'open'])->middleware('throttle:120,1,plg-open')->name('workspace.media.play');
    Route::get('/workspace/media/play/look', [$plg, 'look'])->middleware('throttle:120,1,plg-look')->name('workspace.media.play.look');
    Route::get('/workspace/media/play/live', [$plg, 'stream'])->middleware('throttle:120,1,plg-live')->name('workspace.media.play.live');
    Route::get('/workspace/media/play/copy/{id}', [$plg, 'copy'])->whereUuid('id')->name('workspace.media.play.copy');
});

// Lane post-queue (W-0642, W-0644): the queue of outside posts of a person or an organization, the approval of each post, and the platform rules (the node operator changes them).
Route::middleware('auth')->group(function () {
    $opq = \App\Http\Controllers\Personal\OutsidePostsController::class;
    Route::get('/workspace/posts', [$opq, 'page'])->name('workspace.posts');
    Route::get('/workspace/posts/data', [$opq, 'data'])->middleware('throttle:120,1,opq-read')->name('workspace.posts.data');
    Route::get('/workspace/posts/files', [$opq, 'files'])->middleware('throttle:60,1,opq-files')->name('workspace.posts.files');
    Route::post('/workspace/posts', [$opq, 'store'])->middleware('throttle:60,1,opq-save')->name('workspace.posts.store');
    Route::post('/workspace/posts/check', [$opq, 'check'])->middleware('throttle:120,1,opq-check')->name('workspace.posts.check');
    Route::patch('/workspace/posts/{id}', [$opq, 'update'])->whereUuid('id')->middleware('throttle:60,1,opq-save')->name('workspace.posts.update');
    Route::post('/workspace/posts/{id}/ask', [$opq, 'ask'])->whereUuid('id')->middleware('throttle:60,1,opq-act')->name('workspace.posts.ask');
    Route::post('/workspace/posts/{id}/approve', [$opq, 'approve'])->whereUuid('id')->middleware('throttle:60,1,opq-act')->name('workspace.posts.approve');
    Route::post('/workspace/posts/{id}/cancel', [$opq, 'cancel'])->whereUuid('id')->middleware('throttle:60,1,opq-act')->name('workspace.posts.cancel');
    Route::post('/workspace/posts/rules/{platform}', [$opq, 'rules'])->where('platform', '[a-z][a-z0-9_]{0,23}')->middleware('throttle:30,1,opq-rules')->name('workspace.posts.rules');
    Route::delete('/workspace/posts/rules/{platform}', [$opq, 'resetRules'])->where('platform', '[a-z][a-z0-9_]{0,23}')->middleware('throttle:30,1,opq-rules')->name('workspace.posts.rules.reset');
});

// Lane platform-posts (W-0643): one file of an outside post, fetched by Instagram or Threads through a short-lived signed link while the post is being sent. No session: the platform has none.
Route::get('/outside-posts/file/{id}/{n}', [\App\Http\Controllers\Personal\OutsidePostFileController::class, 'show'])->whereUuid('id')->whereNumber('n')->middleware(['signed:relative', 'throttle:120,1,opp-file'])->name('outside-posts.file');

// Coverage instruments (design contracts: mockups/v3/shared/coverage.html,
// coverage-ops.html). "For the build team" QA — public read (surface names +
// route paths only, no user data). They cross-check the JS nav registry against
// the routes the app serves and the surfaces it registers, and go red on drift.
Route::get('/coverage', [\App\Http\Controllers\System\CoverageController::class, 'index'])->name('coverage');
Route::get('/coverage-ops', [\App\Http\Controllers\System\CoverageController::class, 'ops'])->name('coverage-ops');

// Phase K-3 — Matrix .well-known delegation (public, no auth). Served dynamically so
// MATRIX_DOMAIN/APP_URL resolve per instance (nginx cannot env-substitute a JSON body).
Route::get('/.well-known/matrix/server', [\App\Http\Controllers\Matrix\WellKnownController::class, 'server']);
Route::get('/.well-known/matrix/client', [\App\Http\Controllers\Matrix\WellKnownController::class, 'client']);

// Roles-campaign — zero-foreknowledge discovery descriptor (public, no auth). How a cold node (or the
// canonical front door) self-identifies as a CGA federation entry point. Public facts only, never a secret.
Route::get('/.well-known/cga-federation', [\App\Http\Controllers\Federation\WellKnownFederationController::class, 'descriptor']);

// Setup wizard — WordPress-style install flow.
Route::get('/setup', [SetupController::class, 'index'])->name('setup.index');
Route::get('/setup/step/{n}', [SetupController::class, 'step'])
    ->where('n', '[0-6]')
    ->name('setup.step');

// Lane S1: the first start, a full-screen flow outside the app shell.
// Lane GF7: it is a guided flow now (resources/flows/first-start.json). The flow page serves it at this address,
// and its API is the flow API below (/api/flows/first-start/...). FirstStartHost has the contract.
Route::get('/first-start', [\App\Http\Controllers\Flows\FlowController::class, 'page'])->defaults('flow', 'first-start')->name('first-start');

// Lane GF1: one page and one API for every guided flow (resources/flows/<id>.json; FlowController has the contract).
// Lane GF4: the launch cards of the guided flows (FlowLaunchController has the contract).
Route::get('/api/flows', [\App\Http\Controllers\Flows\FlowLaunchController::class, 'index'])->middleware('throttle:120,1,flow-launch')->name('api.flows.index');
// Lane GF13: find a guide from free text (FlowFindController). Before the /api/flows/{flow} group.
Route::get('/api/flows/find', \App\Http\Controllers\Flows\FlowFindController::class)->middleware('throttle:120,1,flow-find')->name('api.flows.find');
// Lane GF8: the guides offered to a person now, before the flow routes (FlowOffers has the contract).
Route::get('/api/flows/offers', [\App\Http\Controllers\Flows\FlowLaunchController::class, 'offers'])->middleware('throttle:120,1,flow-offers')->name('api.flows.offers');
Route::post('/api/flows/offers/seen', [\App\Http\Controllers\Flows\FlowLaunchController::class, 'seen'])->middleware(['auth', 'throttle:60,1,flow-offers-seen'])->name('api.flows.offers.seen');
Route::post('/api/flows/offers/{flow}/dismiss', [\App\Http\Controllers\Flows\FlowLaunchController::class, 'dismiss'])->where('flow', '[a-z][a-z0-9-]{0,39}')->middleware(['auth', 'throttle:60,1,flow-offers-dismiss'])->name('api.flows.offers.dismiss');
Route::get('/flows/{flow}', [\App\Http\Controllers\Flows\FlowController::class, 'page'])->where('flow', '[a-z][a-z0-9-]{0,39}')->name('flows.show');
Route::get('/api/flow-runs/{run}', [\App\Http\Controllers\Flows\FlowController::class, 'run'])->middleware('throttle:120,1,flow-run')->name('api.flow-runs.show');
Route::prefix('api/flows/{flow}')->where(['flow' => '[a-z][a-z0-9-]{0,39}'])->group(function () {
    $fl = \App\Http\Controllers\Flows\FlowController::class;
    $step = '[a-z][a-z0-9-]{0,39}';
    Route::get('/', [$fl, 'state'])->middleware('throttle:120,1,flow-read')->name('api.flows.state');
    Route::put('/answer', [$fl, 'answer'])->middleware('throttle:120,1,flow-answer')->name('api.flows.answer');
    Route::put('/position', [$fl, 'position'])->middleware('throttle:240,1,flow-position')->name('api.flows.position');
    Route::post('/next', [$fl, 'next'])->middleware('throttle:120,1,flow-move')->name('api.flows.next');
    Route::post('/back', [$fl, 'back'])->middleware('throttle:120,1,flow-move')->name('api.flows.back');
    Route::post('/restart', [$fl, 'restart'])->middleware('throttle:30,1,flow-restart')->name('api.flows.restart');
    Route::post('/finish', [$fl, 'finish'])->middleware('throttle:30,1,flow-finish')->name('api.flows.finish');
    // The first start goes on, on a phone (App\Services\Flows\BoxClaim has the rules).
    Route::post('/handover', [$fl, 'handover'])->middleware('throttle:30,1,flow-handover')->name('api.flows.handover');
    Route::post('/handover/take', [$fl, 'takeOver'])->middleware('throttle:10,1,flow-handover-take')->name('api.flows.handover.take');
    Route::post('/handover/back', [$fl, 'goOnHere'])->middleware('throttle:10,1,flow-handover-back')->name('api.flows.handover.back');
    Route::post('/acts/{step}', [$fl, 'act'])->where('step', $step)->middleware('throttle:30,1,flow-act')->name('api.flows.act');
    Route::get('/steps/{step}', [$fl, 'stepData'])->where('step', $step)->middleware('throttle:120,1,flow-step-read')->name('api.flows.step');
    Route::post('/speak', [$fl, 'speak'])->middleware('throttle:60,1,flow-speak')->name('api.flows.speak');
});

// W-0559 - the personal first run of a new node: what the box is for, the check, the owner account, the name, the finish page.
Route::get('/setup/personal/{step?}', [\App\Http\Controllers\Setup\PersonalFirstRunController::class, 'page'])->where('step', '[a-z]+')->name('setup.personal');
Route::post('/api/setup/personal/purpose', [\App\Http\Controllers\Setup\PersonalFirstRunController::class, 'purpose'])->middleware('throttle:30,1,fno-purpose')->name('api.setup.personal.purpose');
Route::post('/api/setup/personal/owner', [\App\Http\Controllers\Setup\PersonalFirstRunController::class, 'owner'])->middleware('throttle:10,1,fno-owner')->name('api.setup.personal.owner');
Route::post('/api/setup/personal/profile', [\App\Http\Controllers\Setup\PersonalFirstRunController::class, 'saveProfile'])->middleware(['auth', 'throttle:30,1,fno-profile'])->name('api.setup.personal.profile');
Route::post('/api/setup/personal/finish', [\App\Http\Controllers\Setup\PersonalFirstRunController::class, 'finish'])->middleware(['auth', 'throttle:30,1,fno-finish'])->name('api.setup.personal.finish');

// Setup flow wave V1 (W-0766, W-0767, W-0768): the step list, the rehearsal, the one real save address and the Finish card.
// The rehearsal shows every step with sample answers and saves nothing (SetupRehearsal pins it). The real save has no auth
// middleware: the step handler authorizes, because the owner account step runs before any account exists.
Route::get('/setup/rehearsal/{step?}', [\App\Http\Controllers\Setup\RehearsalController::class, 'page'])->where('step', '[A-Za-z0-9.]+')->middleware(['auth', \App\Http\Middleware\SetupRehearsal::class])->name('setup.rehearsal');
Route::post('/api/setup/rehearsal/check/{step}', [\App\Http\Controllers\Setup\RehearsalController::class, 'check'])->where('step', '[A-Za-z0-9.]+')->middleware(['auth', \App\Http\Middleware\SetupRehearsal::class, 'throttle:120,1,srh-check'])->name('api.setup.rehearsal.check');
Route::post('/api/setup/step/{step}', [\App\Http\Controllers\Setup\StepController::class, 'save'])->where('step', '[A-Za-z0-9.]+')->middleware('throttle:30,1,sfl-step')->name('api.setup.step');
// The real page of one step (?run=again for 'Run this stage again'). /setup/stage/{id} is the address of a STAGE, never of a step.
Route::get('/setup/walk/{step}', [\App\Http\Controllers\Setup\StepController::class, 'page'])->where('step', '[A-Za-z0-9.]+')->name('setup.walk');
Route::get('/setup/stage/{id}', [\App\Http\Controllers\Setup\StageController::class, 'page'])->where('id', '[A-Za-z0-9.]+')->middleware('auth')->name('setup.stage');
Route::get('/api/setup/steps', [\App\Http\Controllers\Setup\SetupStepsController::class, 'index'])->middleware('auth')->name('api.setup.steps');
Route::post('/api/setup/steps/{step}/state', [\App\Http\Controllers\Setup\SetupStepsController::class, 'mark'])->where('step', '[A-Za-z0-9.]+')->middleware(['auth', 'throttle:60,1,sfl-mark'])->name('api.setup.steps.mark');

// Setup flow wave V2: each lane of the wave keeps its routes in its own file routes/setup_v2/<lane>.php.
// This loader requires every such file, in name order, at the top level of this file.
foreach (glob(__DIR__.'/setup_v2/*.php') ?: [] as $laneRoutes) {
    require $laneRoutes;
}

// Roles-campaign Phase 1 — the SOLO/JOIN fork (first question after the operator account) + the
// JOIN (mirror-onboarding) screen. SOLO falls through to the build steps above; JOIN connects to a host.
Route::get('/setup/mode', [SetupController::class, 'mode'])->name('setup.mode');
// START-path operator bootstrap (operator account + node address + founding roles) — after the fork, before cosmic.
Route::get('/setup/operator', [SetupController::class, 'operatorSetupPage'])->name('setup.operator');
Route::get('/setup/join', [SetupController::class, 'join'])->name('setup.join');
Route::post('/api/setup/mode', [SetupController::class, 'setMode'])->name('api.setup.mode');
Route::post('/api/setup/join', [SetupController::class, 'joinFromSetup'])
    ->middleware('auth')->name('api.setup.join'); // adopts this box as a mirror; auth + operator check in the handler
// Zero-foreknowledge auto-discovery — the JOIN screen asks the node to FIND a federation (front door +
// opt-in LAN sweep) instead of the operator having to know a host address up front. AUTH-gated: this
// drives server-side outbound probing (incl. an opt-in LAN sweep), so it must never be an unauthenticated
// trigger — the operator already has a session (createFounder logs them in). Throttled against retry loops.
Route::post('/api/setup/discover', [SetupController::class, 'discover'])
    ->middleware(['auth', 'throttle:10,1'])
    ->name('api.setup.discover');

// Phase M — self-bootstrap (schema migrations + founder account).
// /setup/bootstrap is reachable even when the schema is empty — the page
// itself is what walks the operator through getting it ready.
Route::get('/setup/bootstrap', [SetupController::class, 'bootstrapPage'])
    ->name('setup.bootstrap');
Route::get('/api/setup/bootstrap/status', [SetupController::class, 'bootstrapStatusEndpoint'])
    ->name('api.setup.bootstrap.status');
Route::post('/api/setup/bootstrap/migrate', [SetupController::class, 'runMigrations'])
    ->name('api.setup.bootstrap.migrate');
Route::post('/api/setup/bootstrap/create-founder', [SetupController::class, 'createFounder'])
    ->name('api.setup.bootstrap.create-founder');

Route::get('/api/setup/state', [SetupController::class, 'state'])->name('api.setup.state');
// Setup-loop audit (2026-08-23, ahead of the first public/cloud box): every
// MUTATING post-founder wizard endpoint is AUTH-gated here and is_operator-
// gated in its handler — the posture pull-start/constants/game-mode already
// had. The setup window is a public surface; reads (state, progress, summary,
// review drills) stay open, writes belong to the founder alone. Pre-founder
// endpoints (mode, join, bootstrap/migrate, create-founder) cannot be
// auth-gated — nobody can log in to an empty box — and guard themselves.
Route::post('/api/setup/cosmic-address', [SetupController::class, 'saveCosmicAddress'])
    ->middleware('auth')->name('api.setup.cosmic-address');
// Setup v2 — the founding constitution + economy defaults. AUTH-gated for the
// same reason game-mode is: this writes constitutional_settings RAW, bypassing
// F-LEG-031 / EnactmentService, so it must never be a guest trigger. The handler
// additionally requires is_operator + refuses once setup is complete (post-
// founding, settings move only by act of a legislature).
Route::post('/api/setup/constants', [SetupController::class, 'saveConstants'])
    ->middleware('auth')->name('api.setup.constants');
// Setup v2 — world game mode (production | sandbox) chosen at the defaults step.
// AUTH-gated: flipping to sandbox unlocks the dev toolbox, so it must never be a
// guest trigger (the founder is logged in from createFounder onward); the handler
// additionally requires is_operator + refuses once setup is complete.
Route::post('/api/setup/game-mode', [SetupController::class, 'saveGameMode'])
    ->middleware('auth')->name('api.setup.game-mode');
// Setup v2 — operator profile (instance name + peer-reachable self-URL) writes .env; auth + is_operator gated.
Route::post('/api/setup/operator/profile', [SetupController::class, 'saveOperatorProfile'])
    ->middleware('auth')->name('api.setup.operator.profile');
// Setup v2 — establish founding operator roles inline from the operator-setup step (no console jump).
Route::post('/api/setup/operator/roles/establish', [SetupController::class, 'establishFoundingRoles'])
    ->middleware('auth')->name('api.setup.operator.roles.establish');
Route::post('/api/setup/wizard/step1/detect', [SetupController::class, 'detectStep1'])->name('api.setup.step1.detect');
Route::post('/api/setup/wizard/step1/activate', [SetupController::class, 'activateStep1'])
    ->middleware('auth')->name('api.setup.step1.activate');
// Setup v2 — detect which map datasets are staged, and point the ETL at a local folder.
Route::get('/api/setup/wizard/step2/sources', [SetupController::class, 'mapDataSources'])->name('api.setup.step2.sources');
// AUTH-gated: writes .env (ARCHIVE_PATH / PROTOMAPS_DIR); handler requires is_operator.
Route::post('/api/setup/wizard/step2/archive-path', [SetupController::class, 'saveArchivePath'])
    ->middleware('auth')->name('api.setup.step2.archive-path');
Route::post('/api/setup/wizard/step2/start', [SetupController::class, 'startMapData'])
    ->middleware('auth')->name('api.setup.step2.start');
Route::get('/api/setup/wizard/step2/progress', [SetupController::class, 'mapDataProgress'])->name('api.setup.step2.progress');
Route::post('/api/setup/wizard/step2/control', [SetupController::class, 'controlMapData'])
    ->middleware('auth')->name('api.setup.step2.control');

// Geodata pull engine (multithreaded ingestion) — start / progress / control.
Route::post('/api/setup/wizard/step2/pull-start', [SetupController::class, 'startGeodataPull'])
    ->middleware('auth')->name('api.setup.step2.pull-start');
Route::post('/api/setup/wizard/step2/pull-option', [SetupController::class, 'setGeodataPullOption'])
    ->middleware('auth')->name('api.setup.step2.pull-option');
Route::get('/api/setup/wizard/step2/pull-progress', [SetupController::class, 'geodataPullProgress'])->name('api.setup.step2.pull-progress');
Route::post('/api/setup/wizard/step2/pull-control', [SetupController::class, 'geodataPullControl'])
    ->middleware('auth')->name('api.setup.step2.pull-control');

// Video library ingestion (W-0448) — status poll + start / control / local-path
// write, the same posture as the geodata pull above. status is a public GET
// (read-everywhere); start/control/path write and are auth-gated (the handler
// additionally requires is_operator, same as saveArchivePath). Lane A fills the
// controller; the routes are stubbed here so lanes never edit this file at once.
Route::get('/api/setup/wizard/step2/media', [\App\Http\Controllers\Setup\MediaLibrarySetupController::class, 'status'])
    ->name('api.setup.step2.media');
Route::post('/api/setup/wizard/step2/media/pull', [\App\Http\Controllers\Setup\MediaLibrarySetupController::class, 'start'])
    ->middleware('auth')->name('api.setup.step2.media.pull');
Route::post('/api/setup/wizard/step2/media/control', [\App\Http\Controllers\Setup\MediaLibrarySetupController::class, 'control'])
    ->middleware('auth')->name('api.setup.step2.media.control');
Route::post('/api/setup/wizard/step2/media/path', [\App\Http\Controllers\Setup\MediaLibrarySetupController::class, 'savePath'])
    ->middleware('auth')->name('api.setup.step2.media.path');
// Video library (W-0448): the presence check (a public read) and the download address (an operator write).
Route::get('/api/setup/wizard/step2/media/check', [\App\Http\Controllers\Setup\MediaLibrarySetupController::class, 'check'])
    ->middleware('throttle:30,1,vin-media-check')->name('api.setup.step2.media.check');
Route::post('/api/setup/wizard/step2/media/source', [\App\Http\Controllers\Setup\MediaLibrarySetupController::class, 'saveSource'])
    ->middleware(['auth', 'throttle:20,1,vin-media-source'])->name('api.setup.step2.media.source');
// Setup v2 — download the pre-baked deployment script package (per OS × solo/join).
Route::get('/api/setup/deploy-package', [SetupController::class, 'deployPackage'])
    ->middleware('auth')->name('api.setup.deploy-package');
// Lane we-slow-reads: the summary scans every legislature, so it is an operator read with a throttle. No page calls it.
Route::get('/api/setup/wizard/step3/summary', [SetupController::class, 'step3Summary'])
    ->middleware(['auth', 'throttle:30,1,wiz-step3-summary'])->name('api.setup.step3.summary');
Route::post('/api/setup/wizard/step3/complete', [SetupController::class, 'completeStep3'])
    ->middleware('auth')->name('api.setup.step3.complete');
// Autoscale (2026-07-18) — the Step-3 dashboard's poll target + operator
// halt/resume for the full-scale run. Halt/resume are AUTH-gated (handlers
// additionally require is_operator, same posture as accept-maps).
Route::get('/api/setup/wizard/step3/autoscale-progress', [SetupController::class, 'autoscaleProgress'])->name('api.setup.step3.autoscale-progress');
Route::post('/api/setup/wizard/step3/autoscale-halt', [SetupController::class, 'autoscaleHalt'])
    ->middleware('auth')->name('api.setup.step3.autoscale-halt');
Route::post('/api/setup/wizard/step3/autoscale-resume', [SetupController::class, 'autoscaleResume'])
    ->middleware('auth')->name('api.setup.step3.autoscale-resume');
// Requeue review maps (one or all) mid-run; recheck drift maps after a manual
// fix (operator order 2026-09-03). Both operator-gated in the controller.
Route::post('/api/setup/wizard/step3/requeue-review', [SetupController::class, 'autoscaleRequeueReview'])
    ->middleware('auth')->name('api.setup.step3.requeue-review');
Route::post('/api/setup/wizard/step3/recheck-drift', [SetupController::class, 'autoscaleRecheckDrift'])
    ->middleware('auth')->name('api.setup.step3.recheck-drift');
// The Step-3 "Rewind mapping" control — UI door to the autoscale:revert CLI
// (operator-gated in the controller; the confirm dialog is the deliberate
// -intent gate the CLI's --force represents).
Route::post('/api/setup/wizard/step3/autoscale-revert', [SetupController::class, 'autoscaleRevert'])
    ->middleware('auth')->name('api.setup.step3.autoscale-revert');
// Lane kill controls (operator order 2026-09-02): deadlines are warnings,
// kills are manual (per lane) or opt-in automatic (per run). Operator-gated
// in the controller, the same posture as halt / resume.
Route::post('/api/setup/wizard/step3/lanes/{lease}/kill', [AutoscaleLaneController::class, 'kill'])
    ->middleware('auth')->name('api.setup.step3.lane-kill');
Route::post('/api/setup/wizard/step3/auto-kill', [AutoscaleLaneController::class, 'autoKill'])
    ->middleware('auth')->name('api.setup.step3.auto-kill');
// Wave 6 — Step 4 (Scale Up Institutions): the page triggers the engine; the
// pump owns liveness; halt / resume / rollback are operator controls.
Route::get('/api/setup/wizard/step4/progress', [SetupController::class, 'step4Progress'])->name('api.setup.step4.progress');
Route::post('/api/setup/wizard/step4/start', [SetupController::class, 'step4Start'])
    ->middleware('auth')->name('api.setup.step4.start');
Route::post('/api/setup/wizard/step4/halt', [SetupController::class, 'step4Halt'])
    ->middleware('auth')->name('api.setup.step4.halt');
Route::post('/api/setup/wizard/step4/resume', [SetupController::class, 'step4Resume'])
    ->middleware('auth')->name('api.setup.step4.resume');
Route::post('/api/setup/wizard/step4/rollback', [SetupController::class, 'step4Rollback'])
    ->middleware('auth')->name('api.setup.step4.rollback');
Route::post('/api/setup/wizard/step4/complete', [SetupController::class, 'completeStep4'])
    ->middleware('auth')->name('api.setup.step4.complete');
Route::get('/api/setup/wizard/step5/progress', [SetupController::class, 'step5Progress'])->name('api.setup.step5.progress');
Route::post('/api/setup/wizard/step5/start', [SetupController::class, 'step5Start'])
    ->middleware('auth')->name('api.setup.step5.start');
Route::post('/api/setup/wizard/step5/halt', [SetupController::class, 'step5Halt'])
    ->middleware('auth')->name('api.setup.step5.halt');
Route::post('/api/setup/wizard/step5/resume', [SetupController::class, 'step5Resume'])
    ->middleware('auth')->name('api.setup.step5.resume');
Route::post('/api/setup/wizard/step5/rollback', [SetupController::class, 'step5Rollback'])
    ->middleware('auth')->name('api.setup.step5.rollback');
Route::post('/api/setup/wizard/step5/complete', [SetupController::class, 'completeStep5'])
    ->middleware('auth')->name('api.setup.step5.complete');
Route::post('/api/setup/wizard/step6/complete', [SetupController::class, 'completeStep6'])
    ->middleware('auth')->name('api.setup.step6.complete');

// Lane setup-flow (W-0611): setup as one flow. Review and lock the geography, then generate the district maps. Reads are public; acts are operator-only in the controller.
Route::get('/setup/flow', [\App\Http\Controllers\Setup\SetupFlowController::class, 'page'])->name('setup.flow');
Route::get('/api/setup/flow', [\App\Http\Controllers\Setup\SetupFlowController::class, 'state'])->middleware('throttle:120,1,sfl-state')->name('api.setup.flow');
Route::post('/api/setup/flow/lock', [\App\Http\Controllers\Setup\SetupFlowController::class, 'lock'])->middleware(['auth', 'throttle:20,1,sfl-lock'])->name('api.setup.flow.lock');
Route::post('/api/setup/flow/lift', [\App\Http\Controllers\Setup\SetupFlowController::class, 'lift'])->middleware(['auth', 'throttle:20,1,sfl-lift'])->name('api.setup.flow.lift');
Route::post('/api/setup/flow/generate', [\App\Http\Controllers\Setup\SetupFlowController::class, 'generate'])->middleware(['auth', 'throttle:20,1,sfl-generate'])->name('api.setup.flow.generate');

// Step 2 manual data review — surfaces post-ETL discrepancies BEFORE the user
// clicks Continue (which fires apportionment). Reviewing after districting
// would be too late: apportionment + districts already use the populations.
// No autofix anywhere — operator records decisions, future remediation acts.
// Lane we-slow-reads: the drills run long queries over the whole map, so they are
// operator reads with a shared throttle, the same sign-in as the decision write.
// The founder is signed in from step 1 on, so first setup is not blocked.
Route::get('/api/setup/wizard/step2/review/population_gaps', [SetupController::class, 'reviewPopulationGaps'])
    ->middleware(['auth', 'throttle:60,1,wiz-review'])->name('api.setup.step2.review.population_gaps');
Route::get('/api/setup/wizard/step2/review/aggregation_discrepancies', [SetupController::class, 'reviewAggregationDiscrepancies'])
    ->middleware(['auth', 'throttle:60,1,wiz-review'])->name('api.setup.step2.review.aggregation_discrepancies');
Route::get('/api/setup/wizard/step2/review/orphans', [SetupController::class, 'reviewOrphans'])
    ->middleware(['auth', 'throttle:60,1,wiz-review'])->name('api.setup.step2.review.orphans');
Route::get('/api/setup/wizard/step2/review/sovereign_territories', [SetupController::class, 'reviewSovereignTerritories'])
    ->middleware(['auth', 'throttle:60,1,wiz-review'])->name('api.setup.step2.review.sovereign_territories');

// Phase JK assignment-audit drill endpoints
Route::get('/api/setup/wizard/step2/review/parent_assignment_audit', [SetupController::class, 'reviewParentAssignmentAudit'])
    ->middleware(['auth', 'throttle:60,1,wiz-review'])->name('api.setup.step2.review.parent_assignment_audit');
Route::get('/api/setup/wizard/step2/review/population_assignment_audit', [SetupController::class, 'reviewPopulationAssignmentAudit'])
    ->middleware(['auth', 'throttle:60,1,wiz-review'])->name('api.setup.step2.review.population_assignment_audit');

// Per-row review detail + decision capture (manual resolution, no autofix)
Route::get('/api/setup/wizard/step2/review/{category}/{jurisdiction}/detail',
    [SetupController::class, 'reviewDetail'])
    ->where(['category' => '[a-z_]+', 'jurisdiction' => '[a-f0-9\-]+'])
    ->middleware(['auth', 'throttle:60,1,wiz-review'])
    ->name('api.setup.step2.review.detail');
Route::post('/api/setup/wizard/step2/review/{category}/{jurisdiction}/decision',
    [SetupController::class, 'reviewDecision'])
    ->where(['category' => '[a-z_]+', 'jurisdiction' => '[a-f0-9\-]+'])
    ->middleware('auth')
    ->name('api.setup.step2.review.decision');

Route::get('/api/cosmic-addresses/default-path', [CosmicAddressController::class, 'defaultPath'])->name('api.cosmic-addresses.default-path');
Route::get('/api/cosmic-addresses/{id}/children', [CosmicAddressController::class, 'children'])->name('api.cosmic-addresses.children');

// Jurisdiction viewer
//
// The public-facing show route binds by SLUG (the `{jurisdiction:slug}`
// syntax) rather than UUID — slugs are human-readable, link-shareable,
// and the operator asked them surfaced in the URL bar so the sidebar can
// drop its dedicated "slug" stat card. UUID-bound API endpoints below
// stay unchanged because they're internal JS-driven calls where slugs
// would only add lookup cost.
Route::get('/jurisdictions', [JurisdictionController::class, 'index'])->name('jurisdictions.index');

// ── The jurisdiction LIFECYCLE pages (Wave 2, V3 §6) — STATIC paths, so they must be
// registered BEFORE the {jurisdiction:slug} catch-all or a slug lookup swallows them.
// Reads are public (Art. II §2 — anyone may watch the machinery). The two write doors
// are chamber PROPOSALS (F-LEG-029 / F-LEG-030): auth here, the seat requirement and
// every constitutional guard in the service/engine — never route middleware alone.
Route::get('/jurisdictions/bootstrap', [\App\Http\Controllers\Jurisdictions\LifecycleController::class, 'bootstrap'])
    ->name('jurisdictions.bootstrap');
Route::get('/jurisdictions/union-formation', [\App\Http\Controllers\Jurisdictions\LifecycleController::class, 'union'])
    ->name('jurisdictions.union');
Route::get('/jurisdictions/disintermediation', [\App\Http\Controllers\Jurisdictions\LifecycleController::class, 'disintermediation'])
    ->name('jurisdictions.disintermediation');
Route::get('/jurisdictions/restoration', [\App\Http\Controllers\Jurisdictions\LifecycleController::class, 'restoration'])
    ->name('jurisdictions.restoration');
Route::middleware('auth')->group(function () {
    Route::post('/jurisdictions/union-formation/propose', [\App\Http\Controllers\Jurisdictions\LifecycleController::class, 'proposeUnion'])
        ->name('jurisdictions.union.propose');
    // S2 union lifecycle doors: applicant referendum → per-constituent consent
    // (opens a peg-quorum chamber vote) → finalize (both meters).
    Route::post('/jurisdictions/union-formation/{unionProcess}/applicant-referendum', [\App\Http\Controllers\Jurisdictions\LifecycleController::class, 'unionApplicantReferendum'])
        ->whereUuid('unionProcess')->name('jurisdictions.union.applicant-referendum');
    Route::post('/jurisdictions/union-formation/{unionProcess}/consent', [\App\Http\Controllers\Jurisdictions\LifecycleController::class, 'unionConsent'])
        ->whereUuid('unionProcess')->name('jurisdictions.union.consent');
    Route::post('/jurisdictions/union-formation/{unionProcess}/finalize', [\App\Http\Controllers\Jurisdictions\LifecycleController::class, 'unionFinalize'])
        ->whereUuid('unionProcess')->name('jurisdictions.union.finalize');

    Route::post('/jurisdictions/disintermediation/propose', [\App\Http\Controllers\Jurisdictions\LifecycleController::class, 'proposeDisintermediation'])
        ->name('jurisdictions.disintermediation.propose');
    // S2 disintermediation doors: encompassing consent, per-constituent consent
    // (opens a peg-quorum chamber vote), finalize (unanimity + encompassing).
    Route::post('/jurisdictions/disintermediation/{disintermediationProcess}/encompassing-consent', [\App\Http\Controllers\Jurisdictions\LifecycleController::class, 'disintermediationEncompassingConsent'])
        ->whereUuid('disintermediationProcess')->name('jurisdictions.disintermediation.encompassing-consent');
    Route::post('/jurisdictions/disintermediation/{disintermediationProcess}/consent', [\App\Http\Controllers\Jurisdictions\LifecycleController::class, 'disintermediationConsent'])
        ->whereUuid('disintermediationProcess')->name('jurisdictions.disintermediation.consent');
    Route::post('/jurisdictions/disintermediation/{disintermediationProcess}/finalize', [\App\Http\Controllers\Jurisdictions\LifecycleController::class, 'disintermediationFinalize'])
        ->whereUuid('disintermediationProcess')->name('jurisdictions.disintermediation.finalize');

    // S2 restoration doors: declare → confirm (finding read from the tied case)
    // → tier (ordered cascade) → complete / abandon (the terminal transitions).
    Route::post('/jurisdictions/restoration/declare', [\App\Http\Controllers\Jurisdictions\LifecycleController::class, 'restorationDeclare'])
        ->name('jurisdictions.restoration.declare');
    Route::post('/jurisdictions/restoration/{restorationEvent}/confirm', [\App\Http\Controllers\Jurisdictions\LifecycleController::class, 'restorationConfirm'])
        ->whereUuid('restorationEvent')->name('jurisdictions.restoration.confirm');
    Route::post('/jurisdictions/restoration/{restorationEvent}/tier', [\App\Http\Controllers\Jurisdictions\LifecycleController::class, 'restorationTier'])
        ->whereUuid('restorationEvent')->name('jurisdictions.restoration.tier');
    Route::post('/jurisdictions/restoration/{restorationEvent}/complete', [\App\Http\Controllers\Jurisdictions\LifecycleController::class, 'restorationComplete'])
        ->whereUuid('restorationEvent')->name('jurisdictions.restoration.complete');
    Route::post('/jurisdictions/restoration/{restorationEvent}/abandon', [\App\Http\Controllers\Jurisdictions\LifecycleController::class, 'restorationAbandon'])
        ->whereUuid('restorationEvent')->name('jurisdictions.restoration.abandon');
});
// Lane middle-layer (W-0710): the closing of a dissolved middle layer. Anyone reads the page; a signed-in person may ask the job to continue; a justice files the venue order (F-JDG-021).
Route::get('/jurisdictions/disintermediation/{process}/closing', [\App\Http\Controllers\Jurisdictions\LayerClosingController::class, 'show'])
    ->whereUuid('process')->name('jurisdictions.disintermediation.closing');
Route::middleware('auth')->group(function () {
    Route::post('/jurisdictions/disintermediation/{process}/closing/continue', [\App\Http\Controllers\Jurisdictions\LayerClosingController::class, 'resume'])
        ->whereUuid('process')->middleware('throttle:6,1,mdl-continue')->name('jurisdictions.disintermediation.closing.continue');
    Route::post('/jurisdictions/disintermediation/closing-cases/{case}/venue', [\App\Http\Controllers\Jurisdictions\LayerClosingController::class, 'venue'])
        ->whereUuid('case')->middleware('throttle:30,1,mdl-venue')->name('jurisdictions.disintermediation.closing.venue');
});

// A place's own page; the full-bleed map viewer moved to /map (operator 2026-09-10:
// the breadcrumb and every jurisdiction link land on the place, not the map).
Route::get('/jurisdictions/{jurisdiction:slug}', [JurisdictionController::class, 'home'])->name('jurisdictions.show');
Route::get('/jurisdictions/{jurisdiction:slug}/map', [JurisdictionController::class, 'show'])->name('jurisdictions.map');

// Lane exec-articles (W-0686, W-0714): additional articles of a place (public read), member
// proposals, constituent decisions, and the alteration of an elected executive office.
Route::get('/jurisdictions/{jurisdiction:slug}/articles', [\App\Http\Controllers\Jurisdictions\ArticleController::class, 'show'])->name('jurisdictions.articles');
Route::middleware('auth')->group(function () {
    Route::post('/jurisdictions/{jurisdiction}/articles', [\App\Http\Controllers\Jurisdictions\ArticleController::class, 'store'])
        ->whereUuid('jurisdiction')->middleware('throttle:20,1,exa-article')->name('jurisdictions.articles.store');
    Route::post('/constituent-votes/{process}/open', [\App\Http\Controllers\Jurisdictions\ArticleController::class, 'openConsent'])
        ->whereUuid('process')->middleware('throttle:20,1,exa-consent')->name('constituent-votes.open');
    Route::post('/executives/{executive}/alterations', [\App\Http\Controllers\Executive\ExecutiveAlterationController::class, 'store'])
        ->whereUuid('executive')->middleware('throttle:20,1,exa-alter')->name('executives.alterations.store');
});

// ── The build screen — how much of this world exists yet ────────────────────────────────
// Watched while a fresh box builds itself, the way Step-3 is watched while the district
// mapper works. Public-read like /federation and /simworld (Art. II §2 — a citizen may watch
// the machinery); it exposes counts only, never a person's row. Derived from what exists
// rather than from a job's worklist, so it answers "is this world finished?" at rest and a
// crashed run cannot misreport it.
// NOTE the path: `/build` cannot be used — `public/build/` is Vite's output
// directory, so nginx serves it as a static path and 301s before Laravel ever
// sees the request.
Route::get('/building', [\App\Http\Controllers\BuildProgressController::class, 'show'])->name('build.progress');
Route::get('/api/build/progress', [\App\Http\Controllers\BuildProgressController::class, 'progress'])->name('api.build.progress');
Route::post('/building/provision', [\App\Http\Controllers\BuildProgressController::class, 'provision'])->middleware('auth')->name('build.provision'); // UI twin of institutions:provision (own operator gate; sec-rails: auth added, W-0656)

// ── Phase I: Reach — the enrolment gauge ────────────────────────────────────────────────
// READ-ONLY by design. Reach is a gauge and never a lever (CI-1), so this surface offers no
// action at all — no form, no POST, nothing that could turn a measurement into a power. It
// renders the nightly snapshot's published state and never counts residents live, because a
// live count would hand an observer sub-minute resolution on a number k-anonymity publishes
// once a day.
Route::get('/reach', [\App\Http\Controllers\ReachController::class, 'index'])->name('reach.index');

// ── The Atlas — the whole world on one screen (lane 4, W4①; ATLAS_DESIGN.md) ────────────
// PUBLIC READ, never operator-walled: watching the world is a citizen's business. Same rail
// as /reach and for the same reason — a gauge, never a lever (CI-1). It reads the nightly
// `world_stats` rollup and NEVER counts the world live: computing the vital signs per request
// is the ~75s SimConsoleController::world() aggregate, and a live headcount would defeat the
// k-anonymity the nightly snapshot exists to protect. A withheld figure renders as a gap,
// never a zero — which is also why the page is honest before the rollup has ever run.
Route::get('/atlas', [\App\Http\Controllers\System\AtlasController::class, 'index'])->name('atlas.index');
// W-1116: the people, organizations and nodes in view that this reader may see. A public read; MapLayer filters each entry by its audience.
Route::get('/atlas/entries', [\App\Http\Controllers\System\MapEntriesController::class, 'index'])->middleware('throttle:60,1,atlas-entries')->name('atlas.entries');

// ── The public person profile — the ?who= page (v3.2 0a: one person = one profile) ──────
// PUBLIC read: a profile is the person shown the same way everyone is — candidacy and
// office are tabs, never separate identities. Pseudonymity end-to-end (Art. I); the old
// /candidates/{candidacy} route 302s onto the Candidacy tab here. Follows are LOCAL-ONLY
// rows (never audited, never federated, never published — SocialFollow docblock).
// Throttled like the other public probe surfaces (invite.land): handle/uuid
// probing gets a rate wall, ordinary browsing never notices.
Route::get('/people', [\App\Http\Controllers\Social\PersonProfileController::class, 'show'])
    ->middleware('throttle:60,1')->name('people.show');
Route::middleware('auth')->group(function () {
    // The self-edit door (F-IND-002) — no {user}: you edit only your own.
    Route::post('/people/profile', [\App\Http\Controllers\Social\PersonProfileController::class, 'updateProfile'])
        ->name('people.profile.update');
    Route::post('/people/{user}/follow', [\App\Http\Controllers\Social\PersonProfileController::class, 'follow'])
        ->whereUuid('user')->name('people.follow');
    Route::delete('/people/{user}/follow', [\App\Http\Controllers\Social\PersonProfileController::class, 'unfollow'])
        ->whereUuid('user')->name('people.unfollow');
    // Open a direct message with someone you found through their public acts.
    Route::post('/people/{user}/message', [\App\Http\Controllers\Social\PersonProfileController::class, 'message'])
        ->whereUuid('user')->name('people.message');
    // Lane R6: the people search of a nomination form (public names of residents only, read only).
    Route::get('/nominations/{jurisdiction}/people', \App\Http\Controllers\Civic\NomineeSearchController::class)
        ->whereUuid('jurisdiction')->middleware('throttle:60,1,nominee-search')->name('nominations.people');
});

// ── The achievements page — the full catalog over the sealed ledger (K-2) ───────────────
// READ-ONLY like /reach: decorative never power (CI-1), a list never a score (PI-6).
// Public read; the earned overlay is the signed-in viewer's own ledger rows.
Route::get('/achievements', [\App\Http\Controllers\Social\AchievementsController::class, 'index'])->name('achievements.index');

// Lane milestones (W-0706): the public milestone wall of a place and of its child places (open to visitors), and a person's own economy achievements with the choice to show one on the profile.
Route::get('/jurisdictions/{slug}/milestones', [\App\Http\Controllers\Social\PlaceMilestonesController::class, 'page'])->name('milestones.place');
Route::get('/jurisdictions/{slug}/milestones/data', [\App\Http\Controllers\Social\PlaceMilestonesController::class, 'data'])->middleware('throttle:60,1,mls-wall')->name('milestones.place.data');
Route::middleware('auth')->group(function () {
    $mls = \App\Http\Controllers\Personal\EconomyAchievementsController::class;
    Route::get('/settings/economy-achievements', [$mls, 'page'])->name('settings.economy-achievements');
    Route::get('/settings/economy-achievements/data', [$mls, 'data'])->middleware('throttle:60,1,mls-eco-data')->name('settings.economy-achievements.data');
    Route::put('/settings/economy-achievements/{key}', [$mls, 'display'])->where('key', 'ACH-ECO-[0-9]{3}')->middleware('throttle:30,1,mls-eco-save')->name('settings.economy-achievements.display');
});

// Lane shared-economy (W-0704): pay an account on a linked node and see one's own payments between nodes. Each act is checked in SharedLedger and SharedAccounts.
Route::middleware('auth')->group(function () {
    $sec = \App\Http\Controllers\Economy\LinkedEconomyController::class;
    Route::get('/economy/linked', [$sec, 'page'])->name('economy.linked');
    Route::get('/economy/linked/data', [$sec, 'data'])->middleware('throttle:60,1,sec-data')->name('economy.linked.data');
    Route::post('/economy/linked/addresses', [$sec, 'openAddress'])->middleware('throttle:20,1,sec-address')->name('economy.linked.address');
    Route::delete('/economy/linked/addresses/{handle}', [$sec, 'closeAddress'])->where('handle', '[a-z0-9]{8,40}')->middleware('throttle:20,1,sec-address-close')->name('economy.linked.address.close');
    Route::post('/economy/linked/pay', [$sec, 'pay'])->middleware('throttle:20,1,sec-pay')->name('economy.linked.pay');
    Route::get('/economy/linked/entries/{entry}/sides', [$sec, 'bothSides'])->whereUuid('entry')->middleware('throttle:30,1,sec-sides')->name('economy.linked.sides');
    Route::post('/economy/linked/share', [$sec, 'share'])->middleware('throttle:10,1,sec-share')->name('economy.linked.share');
});

// ── Learn — the graded education plane (K-2, ruling A5) ─────────────────────────────────
// READING IS OPEN TO EVERYONE, guests included (§5.0.2: no role gate exists or can be
// asked for). The CHECK is authed (a pass files F-EDU-001 on the record) and throttled
// on the house sensitive-path rate (§3.5: throttle the guessing, never gate the learner
// — retakes stay unlimited; the limit protects the item bank from brute force).
Route::get('/learn', [\App\Http\Controllers\Education\LearnController::class, 'home'])->name('learn.home');
Route::get('/learn/guides', [\App\Http\Controllers\Education\LearnController::class, 'guides'])->name('learn.guides');
// Lane GF4: Learn by doing, every guided flow by role. Before the /learn/{track} catch-all.
Route::get('/learn/flows', [\App\Http\Controllers\Flows\FlowLaunchController::class, 'learn'])->name('learn.flows');
// The material manager (F-EDU-002). Reading is open (the read-everywhere rule);
// filing is R-23's, enforced by the engine on store. These sit BEFORE the
// /learn/{track}/{module?} catch-all so "manage" is never read as a track.
Route::get('/learn/manage', [\App\Http\Controllers\Education\MaterialController::class, 'index'])->name('learn.manage');
Route::get('/learn/manage/{module}', [\App\Http\Controllers\Education\MaterialController::class, 'edit'])
    ->where('module', '[a-z0-9_-]+')
    ->name('learn.manage.edit');
Route::post('/learn/manage', [\App\Http\Controllers\Education\MaterialController::class, 'store'])
    ->middleware(['auth', 'throttle:30,1'])
    ->name('learn.manage.store');
// The video manager (W-0449). Reading is open to everyone. Every change is checked in its handler (operator or R-23 holder).
Route::get('/videos/manage', [\App\Http\Controllers\Media\VideoManagerController::class, 'index'])->name('videos.manage');
Route::post('/videos/manage', [\App\Http\Controllers\Media\VideoManagerController::class, 'store'])
    ->middleware(['auth', 'throttle:30,1,jv-vmg-store'])->name('videos.manage.store');
Route::post('/videos/manage/assign', [\App\Http\Controllers\Media\VideoManagerController::class, 'assign'])
    ->middleware(['auth', 'throttle:30,1,jv-vmg-assign'])->name('videos.manage.assign');
Route::post('/videos/manage/remove', [\App\Http\Controllers\Media\VideoManagerController::class, 'remove'])
    ->middleware(['auth', 'throttle:30,1,jv-vmg-remove'])->name('videos.manage.remove');
Route::post('/videos/manage/hide', [\App\Http\Controllers\Media\VideoManagerController::class, 'hide'])
    ->middleware(['auth', 'throttle:60,1,jv-vmg-hide'])->name('videos.manage.hide');
Route::post('/videos/manage/uploads', [\App\Http\Controllers\Media\VideoUploadController::class, 'start'])
    ->middleware(['auth', 'throttle:120,1,jv-vmg-upload-start'])->name('videos.manage.uploads.start');
Route::get('/videos/manage/uploads/{upload}', [\App\Http\Controllers\Media\VideoUploadController::class, 'show'])
    ->whereUuid('upload')->middleware(['auth', 'throttle:240,1,jv-vmg-upload-show'])->name('videos.manage.uploads.show');
Route::post('/videos/manage/uploads/{upload}/chunk', [\App\Http\Controllers\Media\VideoUploadController::class, 'chunk'])
    ->whereUuid('upload')->middleware(['auth', 'throttle:600,1,jv-vmg-upload-chunk'])->name('videos.manage.uploads.chunk');
Route::delete('/videos/manage/uploads/{upload}', [\App\Http\Controllers\Media\VideoUploadController::class, 'destroy'])
    ->whereUuid('upload')->middleware(['auth', 'throttle:60,1,jv-vmg-upload-stop'])->name('videos.manage.uploads.stop');
Route::get('/learn/{track}/{module?}', [\App\Http\Controllers\Education\LearnController::class, 'lesson'])
    ->where(['track' => '[a-z0-9_-]+', 'module' => '[a-z0-9_-]+'])
    ->name('learn.lesson');
Route::post('/learn/{track}/{module}/check', [\App\Http\Controllers\Education\LearnController::class, 'check'])
    ->where(['track' => '[a-z0-9_-]+', 'module' => '[a-z0-9_-]+'])
    ->middleware(['auth', 'throttle:10,1'])
    ->name('learn.check');

// ── Invites — the share-to-signup growth loop ───────────────────────────────────────────
// PUBLIC landing: a friend opens the link with no account. If signed in they redeem +
// continue; if a guest they preview it and sign up (the destination is carried across signup).
// The token is a short code (8 URL-safe characters or a custom name). Throttled, and a miss lockout per
// address sits in the controller. A dot is still matched so an old long link reaches the front door.
Route::get('/i/{token}', [InviteController::class, 'land'])
    ->where('token', '[A-Za-z0-9._-]+')
    ->middleware('throttle:30,1')
    ->name('invite.land');
// AUTH: mint a shareable link for a destination the inviter can already reach.
Route::middleware('auth')->group(function () {
    Route::post('/invites', [InviteController::class, 'store'])
        ->middleware('throttle:30,1')
        ->name('invites.store');
});

// PUBLIC: a guest on a public page (a proceeding, the commons) taps "Sign up to take part" — capture
// where they were so signup/login continues there. SAME-ORIGIN app paths only (no open redirect).
Route::get('/continue', function (Request $request) {
    $to = (string) $request->query('to', '');
    $sameOrigin = $to !== '' && str_starts_with($to, '/') && ! str_starts_with($to, '//')
        && ! str_contains($to, '\\') && ! str_contains($to, '..')
        && parse_url($to, PHP_URL_HOST) === null && parse_url($to, PHP_URL_SCHEME) === null;
    if ($sameOrigin) {
        $request->session()->put('url.intended', $to);
    }

    return redirect($request->query('mode') === 'login' ? '/login' : '/register');
})->name('continue');

// GeoJSON API endpoints
Route::get('/api/jurisdictions/{jurisdiction}/children.geojson', [JurisdictionController::class, 'childrenGeoJson'])->name('jurisdictions.children.geojson');
Route::get('/api/jurisdictions/{jurisdiction}/self.geojson', [JurisdictionController::class, 'selfGeoJson'])->name('jurisdictions.self.geojson');
Route::get('/api/jurisdictions/{jurisdiction}/siblings.geojson', [JurisdictionController::class, 'siblingsGeoJson'])->name('jurisdictions.siblings.geojson');
Route::get('/api/jurisdictions/{jurisdiction}/ancestors', [JurisdictionController::class, 'ancestors'])->name('jurisdictions.ancestors');

// WorldPop raster as Leaflet TileLayer (Web Mercator XYZ scheme). Replaces
// the per-jurisdiction ImageOverlay served from JurisdictionController::rasterPng
// — see RasterTileController docblock for why.
Route::get('/api/rasters/{z}/{x}/{y}.png', [RasterTileController::class, 'tile'])
    ->where(['z' => '\d+', 'x' => '\d+', 'y' => '\d+'])
    ->name('rasters.tile');

// Latest Protomaps PMTiles bundle in the bind-mounted basemap directory.
// Frontend hits this on map init to pick up newly-dropped dated bundles
// without code changes.
Route::get('/api/maps/latest-pmtiles', [MapsController::class, 'latestPmtiles'])
    ->name('maps.latest-pmtiles');

// P.6: operator-facing acceptance gate. Posted from the planet-scope
// jurisdiction viewer's "Accept Map Data & Continue" button.
// Lane sec-rails (W-0656): these operator writes also need a session, as the route sweep in SecurityRailsTest requires.
Route::post('/api/jurisdictions/accept-maps', [JurisdictionController::class, 'acceptMaps'])->middleware('auth')->name('jurisdictions.accept-maps');
Route::post('/api/jurisdictions/{jurisdiction}/activate-legislature', [JurisdictionController::class, 'activateLegislature'])->middleware('auth')->name('jurisdictions.activate-legislature');
Route::post('/api/jurisdictions/{jurisdiction}/simulate', [JurisdictionController::class, 'simulateJurisdiction'])->middleware('auth')->name('jurisdictions.simulate');
Route::post('/api/jurisdictions/finish-activations', [JurisdictionController::class, 'finishActivations'])->middleware('auth')->name('jurisdictions.finish-activations');
// Lane we-slow-reads: the handler already refuses a non-operator. The route now asks for a session and caps the poll (one call each 2.5 s).
Route::get('/api/jurisdictions/activation-status', [JurisdictionController::class, 'activationStatus'])->middleware(['auth', 'throttle:60,1,jur-activation-status'])->name('jurisdictions.activation-status');
Route::get('/api/jurisdictions/{jurisdiction}/subtree-progress', [JurisdictionController::class, 'subtreeProgress'])->name('jurisdictions.subtree-progress');
// W-0253: the boot escape hatch. Seizes and clears a wedged subtree boot.
Route::post('/api/jurisdictions/{jurisdiction}/reset-subtree-boot', [JurisdictionController::class, 'resetSubtreeBoot'])->middleware('auth')->name('jurisdictions.reset-subtree-boot'); // sec-rails: auth added

// P.9: export/import endpoints for the portable-archive paradigm. Export
// streams a tar.gz of jurisdictions + worldpop + meta tables; import
// accepts the same shape and runs pg_restore against a freshly truncated
// schema.
//
// Sync vs async exports:
//   - `GET  /api/export/jurisdictions`               — synchronous (default)
//     or queue an async job with `?async=1` (returns export_id + status_url).
//     `?skip_rasters=1` drops the ~7 GB worldpop_rasters table.
//   - `GET  /api/export/jurisdictions/list`          — directory listing
//     of in-progress + completed exports for the wizard's status panel.
//   - `GET  /api/export/jurisdictions/download/{f}`  — fetch a built tarball.
//   - `DEL  /api/export/jurisdictions/{exportId}`    — delete a past export.
//   - `POST /api/export/jurisdictions/{exportId}/halt` — request halt of a
//     running export. Sets a cache flag the job polls; pg_dump receives
//     SIGTERM, the partial dump is unlinked, status flips to "halted".
// GET for the legacy sync-download path (browser navigates → file streams back).
// POST for the new dispatch path so the form-encoded `tables[]` array travels
// in the body rather than as bracketed query params.
// Lane sec-rails (W-0656): an export, its list and its download are the operator's (auth here, is_operator in the handler).
Route::match(['get', 'post'], '/api/export/jurisdictions', [JurisdictionController::class, 'exportMaps'])
    ->middleware('auth')->name('jurisdictions.export');
Route::get('/api/export/jurisdictions/list', [JurisdictionController::class, 'exportMapsList'])->middleware('auth')->name('jurisdictions.export.list');
Route::get('/api/export/jurisdictions/tables', [JurisdictionController::class, 'exportMapsTables'])->name('jurisdictions.export.tables');
Route::get('/api/export/jurisdictions/download/{filename}', [JurisdictionController::class, 'exportMapsDownload'])
    ->where('filename', '[A-Za-z0-9._-]+\.tar\.gz')
    ->middleware('auth')->name('jurisdictions.export.download');
Route::post('/api/export/jurisdictions/{exportId}/halt', [JurisdictionController::class, 'exportMapsHalt'])
    ->where('exportId', '[A-Za-z0-9._-]+')
    ->name('jurisdictions.export.halt')->middleware('auth');
Route::delete('/api/export/jurisdictions/{exportId}', [JurisdictionController::class, 'exportMapsDelete'])
    ->where('exportId', '[A-Za-z0-9._-]+')
    ->name('jurisdictions.export.delete')->middleware('auth');
Route::post('/api/import/jurisdictions', [JurisdictionController::class, 'importMaps'])
    ->middleware('auth')->name('jurisdictions.import'); // restore runs pg_restore; auth + operator check in the handler

// W-0828: the legislature, executive and court detail pages of the display-only demo (public read; 404 with the demo off).
Route::get('/demo/{kind}', [\App\Http\Controllers\Demo\DemoInstitutionController::class, 'show'])
    ->where('kind', 'legislature|executive|court')->middleware('throttle:120,1,demo-detail')->name('demo.institution');

// Legislature browser
// WI-9: /legislatures is the multi-legislature index (the sidebar's entry
// point — no UUID memorization). Registered before the {legislature_id}
// catch-all; same public posture as show().
Route::get('/legislatures', [LegislatureController::class, 'index'])->name('legislatures.index');
Route::get('/legislatures/{legislature_id}', [LegislatureController::class, 'show'])->name('legislatures.show');
// Phase 3e monolith retirement: the district mapper extracted from show()
// onto its own surface. Same public posture + dual-accept (UUID|slug) as
// show(); pre-split mapper deep links (?scope/?map/?setup/?compare) on the
// show route 302 here with the query preserved.
Route::get('/legislatures/{legislature_id}/districts', [LegislatureController::class, 'districts'])->name('legislatures.districts');

// Type B district mapper VIEW (Phase 1, 2026-09-04) — the flat, read-only
// clumping inspection surface. Dual-accept (jurisdiction slug|UUID or
// legislature UUID). No scope stepping: a Type B map is a grouping of the
// parent's direct children, not a composite.
Route::get('/legislatures/{legislature_id}/panels', [TypeBMapController::class, 'show'])->name('legislatures.panels');
// Legacy path — redirect the old /type-b-map URL to /panels so saved links keep working.
Route::get('/legislatures/{legislature_id}/type-b-map', function (string $legislature_id) {
    return redirect()->route('legislatures.panels', array_merge(['legislature_id' => $legislature_id], request()->query()));
});

// Type B mass-ops parity (the cloned mapper's autoseed / status / halt /
// disband bindings). Type B clumping is synchronous arithmetic, so status is
// always not-running and halt is a no-op that reports cleared.
Route::post('/api/legislatures/{legislature_id}/type-b-map/autoseed', [TypeBMapController::class, 'autoseed'])->name('legislatures.type-b-map.autoseed')->middleware('auth');
Route::get('/api/legislatures/{legislature_id}/type-b-map/status', [TypeBMapController::class, 'status'])->name('legislatures.type-b-map.status');
Route::post('/api/legislatures/{legislature_id}/type-b-map/halt', [TypeBMapController::class, 'halt'])->name('legislatures.type-b-map.halt')->middleware('auth');
Route::post('/api/legislatures/{legislature_id}/type-b-map/clear', [TypeBMapController::class, 'clear'])->name('legislatures.type-b-map.clear')->middleware('auth');
Route::post('/api/legislatures/{legislature_id}/type-b-map/deactivate', [TypeBMapController::class, 'deactivate'])->name('legislatures.type-b-map.deactivate')->middleware('auth');
Route::get('/api/legislatures/{legislature_id}/type-b-map/revealed.geojson', [TypeBMapController::class, 'revealedGeoJson'])->name('legislatures.type-b-map.revealed');

// Type B grouping ("map") management — parity with the Type A map selector.
Route::post('/api/legislatures/{legislature_id}/type-b-map/maps', [TypeBMapController::class, 'createMap'])->name('legislatures.type-b-map.maps.create')->middleware('auth');
Route::patch('/api/legislatures/{legislature_id}/type-b-map/maps/{map_id}', [TypeBMapController::class, 'updateMap'])->name('legislatures.type-b-map.maps.update')->middleware('auth');
Route::post('/api/legislatures/{legislature_id}/type-b-map/maps/{map_id}/copy', [TypeBMapController::class, 'copyMap'])->name('legislatures.type-b-map.maps.copy')->middleware('auth');
Route::post('/api/legislatures/{legislature_id}/type-b-map/maps/{map_id}/activate', [TypeBMapController::class, 'activateMap'])->name('legislatures.type-b-map.maps.activate')->middleware('auth');
Route::delete('/api/legislatures/{legislature_id}/type-b-map/maps/{map_id}', [TypeBMapController::class, 'deleteMap'])->name('legislatures.type-b-map.maps.delete')->middleware('auth');

// Type B panel ("district") editing — DRAFT groupings only (active is seated).
Route::post('/api/legislatures/{legislature_id}/type-b-map/panels', [TypeBMapController::class, 'createPanel'])->name('legislatures.type-b-map.panels.create')->middleware('auth');
Route::patch('/api/legislatures/{legislature_id}/type-b-map/panels/{district_id}/members', [TypeBMapController::class, 'updatePanelMembers'])->name('legislatures.type-b-map.panels.members')->middleware('auth');
Route::delete('/api/legislatures/{legislature_id}/type-b-map/panels/{district_id}', [TypeBMapController::class, 'deletePanel'])->name('legislatures.type-b-map.panels.delete')->middleware('auth');

// Legislature district editing API
Route::post('/api/legislatures/{legislature_id}/districts', [LegislatureController::class, 'createDistrict'])->name('legislatures.districts.create')->middleware('map.editor');
Route::patch('/api/legislatures/{legislature_id}/districts/{district_id}/members', [LegislatureController::class, 'updateDistrictMembers'])->name('legislatures.districts.members')->middleware('map.editor');
Route::delete('/api/legislatures/{legislature_id}/districts/{district_id}', [LegislatureController::class, 'deleteDistrict'])->name('legislatures.districts.delete')->middleware('map.editor');

// Legislature GeoJSON + auto-composite
Route::get('/api/legislatures/{legislature_id}/revealed.geojson', [LegislatureController::class, 'revealedGeoJson'])->name('legislatures.revealed.geojson');
Route::post('/api/legislatures/{legislature_id}/auto-composite', [LegislatureController::class, 'autoComposite'])->name('legislatures.auto-composite')->middleware('map.editor');
// mass-reseed requires a session (mixed autoseed 2026-07-17): the sweep now
// files F-ELB-008 line-split districts for childless leaf giants AS the
// initiating operator, and a guest POST must never reach that filing path
// (a null actor is the system path — the engine bypasses the role gate).
Route::post('/api/legislatures/{legislature_id}/mass-reseed', [LegislatureController::class, 'massReseed'])->name('legislatures.mass-reseed')->middleware('auth');
Route::post('/api/legislatures/{legislature_id}/mass-disband', [LegislatureController::class, 'massDisband'])->name('legislatures.mass-disband')->middleware('map.editor');
Route::get('/api/legislatures/{legislature_id}/mass-status', [LegislatureController::class, 'massStatus'])->name('legislatures.mass-status');
Route::post('/api/legislatures/{legislature_id}/mass-halt', [LegislatureController::class, 'massHalt'])->name('legislatures.mass-halt')->middleware('map.editor');
Route::get('/api/legislatures/{legislature_id}/districts-at', [LegislatureController::class, 'districtsAt'])->name('legislatures.districts-at');
// Lane districts-read (W-0670): the districts map page's child shapes, one bounded page per answer.
Route::get('/api/district-shapes', [\App\Http\Controllers\Legislature\DistrictShapesController::class, 'page'])->name('district-shapes.page')->middleware('throttle:300,1,dsr-shapes');

// Phase H — manual district drawing for a childless leaf giant. probe is the
// read-only live readout behind the draw tool; draw files F-ELB-008 (audited).
// The MUTATING endpoints (draw / split-commit / autoseed commit) require a
// session: F-ELB-008's role gate + board provenance key on the ACTOR, and a
// null actor is the system path (engine bypasses the role gate) — a guest
// POST must never ride it. Probes/preview/balance stay public (read-only).
Route::post('/api/legislatures/{legislature_id}/population-probe', [\App\Http\Controllers\Legislature\SubdivisionDrawController::class, 'probe'])->name('legislatures.population-probe');
Route::post('/api/legislatures/{legislature_id}/subdivisions/draw', [\App\Http\Controllers\Legislature\SubdivisionDrawController::class, 'draw'])->name('legislatures.subdivisions.draw')->middleware('auth');
// Remainder probe (read-only, public like the other probes): the giant minus
// its live drawn districts. The UI's Fill-remainder stages the result like a
// hand draw and commits through the NORMAL draw endpoint — no new filing path.
Route::post('/api/legislatures/{legislature_id}/subdivisions/remainder', [\App\Http\Controllers\Legislature\SubdivisionDrawController::class, 'remainder'])->name('legislatures.subdivisions.remainder');
// Split-line bisection: draw a line, see the population each side, commit both districts.
Route::post('/api/legislatures/{legislature_id}/split-probe', [\App\Http\Controllers\Legislature\SubdivisionDrawController::class, 'splitProbe'])->name('legislatures.split-probe');
Route::post('/api/legislatures/{legislature_id}/split-commit', [\App\Http\Controllers\Legislature\SubdivisionDrawController::class, 'splitCommit'])->name('legislatures.split-commit')->middleware('auth');
// AUTOSEED for a childless leaf giant (Phase 5 design §3, template-aware):
// preview computes the full deterministic plan (read-only) under the chosen
// template (shortest / strips / community_cells), commit recomputes it
// server-side and files one F-ELB-008 per leaf district, and split-balance
// slides a hand-placed line to the nearest in-band seat balance without
// changing its angle.
Route::post('/api/legislatures/{legislature_id}/autoseed-lines/preview', [\App\Http\Controllers\Legislature\SubdivisionDrawController::class, 'autoseedPreview'])->name('legislatures.autoseed-lines.preview');
Route::post('/api/legislatures/{legislature_id}/autoseed-lines/commit', [\App\Http\Controllers\Legislature\SubdivisionDrawController::class, 'autoseedCommit'])->name('legislatures.autoseed-lines.commit')->middleware('auth');
Route::post('/api/legislatures/{legislature_id}/split-balance', [\App\Http\Controllers\Legislature\SubdivisionDrawController::class, 'splitBalance'])->name('legislatures.split-balance');

// Auto-seed stepper: post-order DFS walk of giant scopes (constitutional
// giant_threshold-aware). Returns { steps: [{ scope_id, scope_name }, ...],
// current_index } so the District Mapper can step through every drillable
// jurisdiction in the legislature's giant tree.
Route::get('/api/legislatures/{legislature_id}/wizard-steps', [LegislatureController::class, 'wizardSteps'])->name('legislatures.wizard-steps');

// The district mapper is a long-lived tab (drawing sessions run hours). Its
// heartbeat keeps the session warm so the CSRF token baked into the page at
// render never dies mid-draw (an expired session turns every probe/commit
// POST into an HTML 419 the fetch helpers could only report generically),
// and returns the CURRENT token so a tab revived after laptop sleep can
// re-arm its headers without a reload.
Route::get('/api/session/heartbeat', function () {
    return response()->json([
        'csrf' => csrf_token(),
        'auth' => \Illuminate\Support\Facades\Auth::check(),
    ]);
})->name('session.heartbeat');

// District map management
Route::get('/api/legislatures/{legislature_id}/maps', [LegislatureController::class, 'listMaps'])->name('legislatures.maps.list');
Route::post('/api/legislatures/{legislature_id}/maps', [LegislatureController::class, 'createMap'])->name('legislatures.maps.create')->middleware('map.editor');
Route::patch('/api/legislatures/{legislature_id}/maps/{map_id}', [LegislatureController::class, 'updateMap'])->name('legislatures.maps.update')->middleware('map.editor');
Route::delete('/api/legislatures/{legislature_id}/maps/{map_id}', [LegislatureController::class, 'deleteMap'])->name('legislatures.maps.delete')->middleware('map.editor');
Route::post('/api/legislatures/{legislature_id}/maps/{map_id}/activate', [LegislatureController::class, 'activateMap'])->name('legislatures.maps.activate')->middleware('map.editor');
Route::post('/api/legislatures/{legislature_id}/maps/{map_id}/copy', [LegislatureController::class, 'copyMap'])->name('legislatures.maps.copy')->middleware('map.editor');

/*
|--------------------------------------------------------------------------
| Phase B — election surfaces (FE-B2…B8 route table)
|--------------------------------------------------------------------------
| The COMPLETE per-design route table (PHASE_B_DESIGN_frontend.md §B),
| registered up front for both Phase B page batches:
|   FE-B2/B3/B4 → Elections\{ElectionController,CandidacyController,
|                 ApprovalController} (this batch)
|   FE-B5…B8   → Elections\{BallotController,ResultsController,
|                 BoardConsoleController,VacancyController} (parallel batch
|                 — routes point at them before the classes exist; Laravel
|                 only resolves controllers at dispatch, so the routes are
|                 inert until those WIs land).
|
| Election records are public to authenticated residents (R-01+); writes
| are guarded by the constitutional engine (role gates + phase windows),
| never by route middleware alone. /receipt-check is deliberately OUTSIDE
| 'auth': the lookup is anonymized by design (design §D — anyone may check
| any hash against ballots.ballot_hash).
*/
Route::middleware('auth')->group(function () {
    // Jurisdiction-scoped resolver: finds the viewer's election (or renders
    // the CLK-01 empty state). The nav entry points below resolve the same
    // way, then forward to the election-scoped page.
    Route::get('/elections', [ElectionController::class, 'index'])->name('elections.index');
    Route::get('/elections/open-ballot', [ElectionController::class, 'entry'])->defaults('target', 'open-ballot')->name('elections.entry.open-ballot');
    Route::get('/elections/candidacy', [ElectionController::class, 'entry'])->defaults('target', 'candidacy')->name('elections.entry.candidacy');
    Route::get('/elections/ranked-ballot', [ElectionController::class, 'entry'])->defaults('target', 'ranked-ballot')->name('elections.entry.ranked-ballot');
    Route::get('/elections/results', [ElectionController::class, 'entry'])->defaults('target', 'results')->name('elections.entry.results');
    // nav.js points the R-08 section at /elections/board + /elections/countback;
    // the canonical surfaces live at /board (vacancy links render per-id).
    Route::redirect('/elections/board', '/board');
    Route::redirect('/elections/countback', '/board');

    // FE-B2 — ElectionDetail
    Route::get('/elections/{election}', [ElectionController::class, 'show'])
        // Lane qr-short-links (W-0698): the short code or the old long id opens the page.
        ->where('election', \App\Support\ShortLinks::ROUTE_PATTERN)->middleware(\App\Http\Middleware\ShortLinkAddress::class.':election,election')->name('elections.show');

    // FE-B3 — CandidacyRegistration (F-IND-011); the candidate profile is absorbed into social/profile (A4)
    Route::get('/elections/{election}/candidacy', [CandidacyController::class, 'create'])
        ->whereUuid('election')->name('elections.candidacy.create');
    Route::post('/elections/{election}/candidacy', [CandidacyController::class, 'store'])
        ->whereUuid('election')->name('elections.candidacy.store');
    // 302 → the person profile's Candidacy tab (v3.2 0a — one person, one
    // profile). Guest-reachable like its target: the forward names only
    // public record (which person a public candidacy belongs to), and the
    // /people page it lands on is public (the /support/report GET pattern).
    Route::get('/candidates/{candidacy}', [CandidacyController::class, 'show'])
        ->whereUuid('candidacy')->withoutMiddleware('auth')->name('candidates.show');
    Route::patch('/candidates/{candidacy}', [CandidacyController::class, 'update'])
        ->whereUuid('candidacy')->name('candidates.update');                     // F-CAN-001
    Route::post('/candidates/{candidacy}/withdraw', [CandidacyController::class, 'withdraw'])
        ->whereUuid('candidacy')->name('candidates.withdraw');                   // F-CAN-003
    Route::post('/candidates/{candidacy}/endorsement-requests', [CandidacyController::class, 'requestEndorsement'])
        ->whereUuid('candidacy')->name('candidates.endorsement-requests.store'); // F-CAN-002
    // EO-5 — a resident's own endorsement of a candidacy (default private) and its withdrawal.
    Route::post('/candidates/{candidacy}/endorsement', [CandidacyController::class, 'endorse'])
        ->whereUuid('candidacy')->name('candidates.endorsement.store');          // F-IND-025
    Route::post('/candidates/{candidacy}/organization-endorsement', [CandidacyController::class, 'endorseForOrganization'])
        ->whereUuid('candidacy')->name('candidates.organization-endorsement.store'); // F-ORG-002 'endorse'
    Route::post('/candidates/{candidacy}/endorsement/withdraw', [CandidacyController::class, 'withdrawEndorsement'])
        ->whereUuid('candidacy')->name('candidates.endorsement.withdraw');       // F-IND-026
    // Lane civic-endorse (W-0700): public endorsements of a bill, a law, a referendum, a petition or a chamber vote. Anyone reads; F-IND-025/026 write.
    Route::get('/civic-endorsements/given/{type}/{id}', [\App\Http\Controllers\Civic\CivicEndorsementController::class, 'given'])->where('type', 'user|organization')->whereUuid('id')->withoutMiddleware('auth')->middleware('throttle:120,1,cen-given')->name('civic-endorsements.given');
    Route::get('/civic-endorsements/{kind}/{id}', [\App\Http\Controllers\Civic\CivicEndorsementController::class, 'index'])->where('kind', 'bill|law|referendum|petition|chamber_vote')->whereUuid('id')->withoutMiddleware('auth')->middleware('throttle:120,1,cen-list')->name('civic-endorsements.index');
    Route::post('/civic-endorsements/{kind}/{id}', [\App\Http\Controllers\Civic\CivicEndorsementController::class, 'store'])->where('kind', 'bill|law|referendum|petition|chamber_vote')->whereUuid('id')->middleware('throttle:30,1,cen-endorse')->name('civic-endorsements.store');
    Route::post('/civic-endorsements/{kind}/{id}/withdraw', [\App\Http\Controllers\Civic\CivicEndorsementController::class, 'withdraw'])->where('kind', 'bill|law|referendum|petition|chamber_vote')->whereUuid('id')->middleware('throttle:30,1,cen-withdraw')->name('civic-endorsements.withdraw');

    // FE-B4 — OpenBallot + approve/revoke (engine actions, no F-ID — design §C)
    Route::get('/elections/{election}/open-ballot', [ApprovalController::class, 'show'])
        ->whereUuid('election')->name('elections.open-ballot');
    Route::post('/elections/{election}/approvals', [ApprovalController::class, 'store'])
        ->whereUuid('election')->name('elections.approvals.store');
    Route::delete('/elections/{election}/approvals/{candidacy}', [ApprovalController::class, 'destroy'])
        ->whereUuid(['election', 'candidacy'])->name('elections.approvals.destroy');

    // FE-B5 — RankedBallot (parallel batch: BallotController)
    Route::get('/elections/{election}/ranked-ballot', [BallotController::class, 'show'])
        ->whereUuid('election')->name('elections.ranked-ballot');
    Route::post('/elections/{election}/races/{race}/ballots', [BallotController::class, 'store'])
        ->whereUuid(['election', 'race'])->name('elections.ballots.store');           // F-IND-007
    // F-IND-008 — QUESTION-scoped, not race-scoped (Phase C C-8: the
    // referendum envelope/ballot pair carries referendum_question_id;
    // race_id is NULL on the referendum kind). Body: {question_id, choice}.
    Route::post('/elections/{election}/referendum-ballots', [BallotController::class, 'storeReferendum'])
        ->whereUuid('election')->name('elections.referendum-ballots.store'); // F-IND-008

    // FE-B6 — Results (parallel batch: ResultsController)
    Route::get('/elections/{election}/results', [ResultsController::class, 'show'])
        ->whereUuid('election')->name('elections.results');
    Route::get('/elections/{election}/results.csv', [ResultsController::class, 'csv'])
        ->whereUuid('election')->name('elections.results.csv');
    // W-0760: the published count record, from which anybody recounts the race.
    Route::get('/elections/{election}/count-record.json', [ResultsController::class, 'countRecord'])
        ->whereUuid('election')->name('elections.results.count-record');

    // FE-B7 — BoardConsole (parallel batch: BoardConsoleController)
    Route::get('/board', [BoardConsoleController::class, 'show'])->middleware('office.training:election_board')->name('board.show');
    Route::post('/board/scheduling-orders', [BoardConsoleController::class, 'schedule'])
        ->name('board.scheduling-orders.store');                                  // F-ELB-001
    Route::post('/board/validations/{candidacy}', [BoardConsoleController::class, 'decideValidation'])
        ->whereUuid('candidacy')->name('board.validations.decide');               // F-ELB-002
    Route::post('/board/petition-audits/{petition}', [BoardConsoleController::class, 'auditPetition'])
        ->whereUuid('petition')->name('board.petition-audits.run');               // F-ELB-005 (FE-C10 — panel live)
    Route::post('/elections/{election}/certify', [BoardConsoleController::class, 'certify'])
        ->whereUuid('election')->name('elections.certify');                       // F-ELB-004
    Route::post('/elections/{election}/recount', [BoardConsoleController::class, 'recount'])
        ->whereUuid('election')->name('elections.recount');                       // F-ELB-006

    // FE-B8 — VacancyCountback (parallel batch: VacancyController)
    Route::get('/vacancies/{vacancy}', [VacancyController::class, 'show'])
        ->whereUuid('vacancy')->name('vacancies.show');
    Route::post('/vacancies/{vacancy}/certify', [VacancyController::class, 'certify'])
        ->whereUuid('vacancy')->name('vacancies.certify');                        // F-ELB-004
    Route::post('/vacancies/{vacancy}/special-election', [VacancyController::class, 'scheduleSpecial'])
        ->whereUuid('vacancy')->name('vacancies.special-election');               // F-ELB-001
});

// Receipt self-audit — public, unauthenticated-OK (anonymized by design).
Route::post('/receipt-check', [BallotController::class, 'receiptCheck'])->name('receipt-check');

/*
|--------------------------------------------------------------------------
| Phase C — legislature / civic / system surfaces (FE-C2…C11 route table)
|--------------------------------------------------------------------------
| The COMPLETE per-design route table (PHASE_C_DESIGN_frontend.md §B),
| registered up front for all three Phase C page batches — the same
| pattern Phase B used:
|   FE-C2…C5  → Legislature\{ChamberResolverController,ChamberController,
|               SessionController,BillController,SettingsController}
|               (this batch)
|   FE-C6…C8  → Legislature\{CommitteeController,SpeakerController,
|               OversightController} (parallel batch — routes point at
|               them before the classes exist; Laravel resolves
|               controllers at dispatch, so the routes are inert until
|               those WIs land)
|   FE-C9…C11 → Legislature\{ReferendumController,EmergencyPowerController},
|               Civic\{PetitionController,RelocationController},
|               System\{PublicRecordsController,TermSyncController}
|               (batch 3 — same posture)
|
| Reads are public-to-authenticated (legislature business is public
| record — Art. II §2); every WRITE is one ConstitutionalEngine filing —
| role gates + state guards live in the engine, never in route
| middleware alone. ConstitutionalViolation → 422 with the citation
| verbatim (errors.constitution).
*/
// ── RULED §10 item 9 — /federation is the read-only CITIZEN view ("Between
// governments": border settlement, Art. V §2/§7). The operator console that
// lived here moved to /operator/federation below — placement only, no
// behavior change; every /federation/* action route keeps its address.
Route::get('/federation', [\App\Http\Controllers\Jurisdictions\LifecycleController::class, 'federation'])
    ->name('federation.between');

Route::middleware('auth')->group(function () {
    // S2 border settlement (Art. V §2) — a between-governments act, opened from
    // the Between Governments page (no chamber proposal kind): propose, then
    // the affected-area referendum, then adopt on the affected-area
    // supermajority. Guards live in BorderSettlementService.
    Route::post('/federation/border/propose', [\App\Http\Controllers\Jurisdictions\LifecycleController::class, 'borderPropose'])
        ->name('federation.border.propose');
    Route::post('/federation/border/{borderSettlement}/referendum', [\App\Http\Controllers\Jurisdictions\LifecycleController::class, 'borderReferendum'])
        ->whereUuid('borderSettlement')->name('federation.border.referendum');
    Route::post('/federation/border/{borderSettlement}/adopt', [\App\Http\Controllers\Jurisdictions\LifecycleController::class, 'borderAdopt'])
        ->whereUuid('borderSettlement')->name('federation.border.adopt');
});

Route::middleware('auth')->group(function () {
    // ── FE-F — Federation console (Phase F, WF-JUR-06): peers, FF&C sync
    // history, head checkpoints, authority claims. Public-read (Art. II §2).
    // Moved from /federation (ruling §10 item 9) — the join-a-cluster wizard
    // and mesh tooling live under the operator plane now.
    Route::get('/operator/federation', [\App\Http\Controllers\Federation\FederationConsoleController::class, 'show'])
        ->name('federation.show')->withoutMiddleware('auth'); // public read (Art. II §2) (host block is operator-gated inside)
    // ── Phase O — the simulated-world populate console. The surface an
    // operator leaves OPEN while a generation run happens, the way Step-3 is
    // left open while the district mapper works. Public-read like /federation
    // (Art. II §2 — a citizen may watch the machinery); it exposes counts and
    // place names only, never a synthetic person's row.
    Route::get('/simworld', [\App\Http\Controllers\Demo\SimConsoleController::class, 'show'])
        ->name('simworld.console')->withoutMiddleware('auth'); // public read (Art. II §2) (drive endpoints stay operator-gated)
    Route::get('/api/simworld/progress', [\App\Http\Controllers\Demo\SimConsoleController::class, 'progress'])
        ->name('api.simworld.progress')->withoutMiddleware('auth'); // read poll; counts and place names only
    Route::get('/api/simworld/rails', [\App\Http\Controllers\Demo\SimConsoleController::class, 'rails'])
        ->name('api.simworld.rails')->withoutMiddleware('auth'); // W-0443: the honesty rails, fetched once after mount, index reads only

    // Operator Operations console (Phase 1, read-only): the infra & identity inventory.
    // Public shell; the inventory is operator-gated inside the controller (like the
    // host block on /federation) — a citizen sees only a sign-in prompt.
    Route::get('/operator/operations', [\App\Http\Controllers\Operator\OperatorConsoleController::class, 'operations'])
        ->name('operator.operations')->withoutMiddleware('auth'); // public shell; inventory is operator-gated inside
    // G3b — "Join a cluster": adopt this instance as a read-only mirror, or leave.
    Route::post('/federation/cluster/join', [\App\Http\Controllers\Federation\FederationConsoleController::class, 'join'])
        ->name('federation.cluster.join');
    Route::post('/federation/cluster/leave', [\App\Http\Controllers\Federation\FederationConsoleController::class, 'leave'])
        ->name('federation.cluster.leave');
    // G3b — live seed/drain progress poll for the "Join a cluster" panel (public-read
    // mesh state, Art. II §2; byte + record counts only, no secrets).
    Route::get('/federation/cluster/sync-progress', [\App\Http\Controllers\Federation\FederationConsoleController::class, 'syncProgress'])
        ->name('federation.cluster.sync-progress')->withoutMiddleware('auth'); // public-read mesh state (Art. II §2)

    // The /legislature/* resolver prefix: nav hrefs stay literal while the
    // canonical surfaces are legislature-scoped (§B shared conventions).
    Route::get('/legislature/{sub?}', ChamberResolverController::class)->middleware('office.training:legislature')
        ->where('sub', '|session|bills|committees|referendums|emergency-powers|oversight|settings|speaker-tools')
        ->name('legislature.resolve');

    // ── FE-C2 — Chamber (legislature/legislature-home) ──────────────────────
    Route::get('/legislatures/{legislature}/chamber', [ChamberController::class, 'show'])
        ->whereUuid('legislature')->name('chamber.show')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::post('/members/{member}/oath', [ChamberController::class, 'oath'])
        ->whereUuid('member')->name('members.oath');                          // F-LEG-001

    // ── FE-C3 — SessionConsole (legislature/session-console) ────────────────
    Route::get('/legislatures/{legislature}/session', [SessionController::class, 'show'])
        ->whereUuid('legislature')->name('session.show')->withoutMiddleware('auth'); // §10-1 public read — a session is a civic proceeding (gallery)
    Route::get('/legislatures/{legislature}/sessions', [SessionController::class, 'index'])
        ->whereUuid('legislature')->name('sessions.index')->withoutMiddleware('auth');
    Route::post('/legislatures/{legislature}/sessions', [SessionController::class, 'store'])
        ->whereUuid('legislature')->name('sessions.store');                   // F-SPK-001
    Route::post('/legislatures/{legislature}/speaker-ballot', [SessionController::class, 'launchSpeakerBallot'])
        ->whereUuid('legislature')->name('sessions.speaker-ballot');          // F-LEG-008 (open)
    Route::post('/sessions/{session}/attendance', [SessionController::class, 'attendance'])
        ->whereUuid('session')->name('sessions.attendance');                  // F-LEG-002
    Route::post('/sessions/{session}/quorum', [SessionController::class, 'quorum'])
        ->whereUuid('session')->name('sessions.quorum');                      // F-SPK-003
    Route::post('/sessions/{session}/agenda', [SessionController::class, 'agenda'])
        ->whereUuid('session')->name('sessions.agenda');                      // F-SPK-002
    Route::post('/sessions/{session}/motions', [SessionController::class, 'motion'])
        ->whereUuid('session')->name('sessions.motions');                     // F-LEG-007
    Route::post('/sessions/{session}/statements', [SessionController::class, 'statement'])
        ->whereUuid('session')->name('sessions.statements');                  // F-LEG-006
    Route::post('/sessions/{session}/compel', [SessionController::class, 'compel'])
        ->whereUuid('session')->name('sessions.compel');                      // F-SPK-008
    Route::post('/sessions/{session}/adjourn', [SessionController::class, 'adjourn'])
        ->whereUuid('session')->name('sessions.adjourn');                     // F-SPK-009

    // ONE cast endpoint for every chamber decision — the vote row resolves
    // the canonical form (F-LEG-004 floor / F-LEG-005 committee /
    // F-LEG-008 speaker RCV / F-LEG-011 chair RCV).
    Route::post('/votes/{vote}/cast', [SessionController::class, 'cast'])
        ->whereUuid('vote')->name('votes.cast');
    Route::post('/votes/{vote}/tiebreak', [SessionController::class, 'tiebreak'])
        ->whereUuid('vote')->name('votes.tiebreak');                          // F-SPK-004
    Route::post('/motions/{motion}/put', [SessionController::class, 'putQuestion'])
        ->whereUuid('motion')->name('motions.put');                           // F-SPK-011
    Route::post('/votes/{vote}/close', [SessionController::class, 'closeVote'])
        ->whereUuid('vote')->name('votes.close');                             // F-SPK-012
    Route::post('/votes/{vote}/end', [SessionController::class, 'endVote'])
        ->whereUuid('vote')->name('votes.end');                               // F-SPK-012 (action end)
    Route::post('/votes/{vote}/move', [SessionController::class, 'moveVote'])
        ->whereUuid('vote')->name('votes.move');                              // F-SPK-012 (action move)
    Route::post('/motions/{motion}/demand', [SessionController::class, 'demandQuestion'])
        ->whereUuid('motion')->name('motions.demand');                        // F-LEG-053
    Route::post('/legislatures/{legislature}/waiting-questions', [SessionController::class, 'arrangeQuestions'])
        ->whereUuid('legislature')->name('legislatures.waiting-questions');   // F-SPK-013

    Route::get('/legislatures/{legislature}/institution-acts', [\App\Http\Controllers\Legislature\InstitutionActController::class, 'show'])
        ->whereUuid('legislature')->name('institution-acts.show')->withoutMiddleware('auth');
    Route::post('/legislatures/{legislature}/institution-acts', [\App\Http\Controllers\Legislature\InstitutionActController::class, 'store'])
        ->whereUuid('legislature')->name('institution-acts.store');
    Route::post('/legislatures/{legislature}/institution-acts/consents/{process}', [\App\Http\Controllers\Legislature\InstitutionActController::class, 'consent'])
        ->whereUuid('legislature')->whereUuid('process')->name('institution-acts.consent');

    // ── FE-C4 — Bills + BillDetail (legislature/bills, bill-detail) ─────────
    Route::get('/legislatures/{legislature}/bills', [BillController::class, 'index'])
        ->whereUuid('legislature')->name('bills.index')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::post('/legislatures/{legislature}/bills', [BillController::class, 'store'])
        ->whereUuid('legislature')->name('bills.store');                      // F-LEG-003
    Route::post('/legislatures/{legislature}/bills/validate', [BillController::class, 'validateSetting'])
        ->whereUuid('legislature')->name('bills.validate');                   // pure pre-flight
    Route::post('/legislatures/{legislature}/cultural-institutions', [BillController::class, 'proposeCulturalInstitution'])
        ->whereUuid('legislature')->name('cultural-institutions.propose');    // F-LEG-028
    Route::get('/bills/{bill}', [BillController::class, 'show'])
        // Lane qr-short-links (W-0698): the short code or the old long id opens the page.
        ->where('bill', \App\Support\ShortLinks::ROUTE_PATTERN)->middleware(\App\Http\Middleware\ShortLinkAddress::class.':bill,bill')->name('bills.show')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::post('/bills/{bill}/refer', [BillController::class, 'refer'])
        ->whereUuid('bill')->name('bills.refer');                             // F-LEG-007 / F-CHR-003
    Route::post('/bills/{bill}/readings', [BillController::class, 'reading'])
        ->whereUuid('bill')->name('bills.readings');                          // F-LEG-052 (ruling 2026-12-19)
    Route::get('/bills/{bill}/conversation', [\App\Http\Controllers\Legislature\BillConversationController::class, 'show'])
        ->whereUuid('bill')->name('bills.conversation')->withoutMiddleware('auth'); // public read — the conversation face
    Route::post('/bills/{bill}/comments', [\App\Http\Controllers\Legislature\BillConversationController::class, 'comment'])
        ->whereUuid('bill')->name('bills.comment');                           // F-SOC-001 on the bill's bound subforum

    // ── Phase L+M — the economy ─────────────────────────────────────────────
    // Prop shapes are published BEFORE these controllers in
    // docs/archive/2026-09/plans/economy/ECONOMY_PROP_CONTRACT.md and pinned by
    // EconomyPropContractTest, so @lane-06's pages can be built against a
    // contract that cannot silently drift.
    Route::get('/economy', [\App\Http\Controllers\Economy\EconomyController::class, 'home'])->name('economy.home')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::get('/economy/wallet', [\App\Http\Controllers\Economy\EconomyController::class, 'wallet'])->name('economy.wallet')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::get('/economy/market', [\App\Http\Controllers\Economy\EconomyController::class, 'market'])->name('economy.market')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::get('/economy/work', [\App\Http\Controllers\Economy\WorkController::class, 'index'])->name('economy.work')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::get('/economy/help', [\App\Http\Controllers\Economy\AssistanceController::class, 'index'])->name('economy.help')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::post('/economy/help', [\App\Http\Controllers\Economy\AssistanceController::class, 'store'])->name('economy.help.store');
    Route::get('/economy/help/{assistance}', [\App\Http\Controllers\Economy\AssistanceController::class, 'show'])->whereUuid('assistance')->name('economy.help.show')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::post('/economy/help/{assistance}/publish', [\App\Http\Controllers\Economy\AssistanceController::class, 'publish'])->whereUuid('assistance')->name('economy.help.publish');
    Route::post('/economy/help/{assistance}/withdraw', [\App\Http\Controllers\Economy\AssistanceController::class, 'withdraw'])->whereUuid('assistance')->name('economy.help.withdraw');
    Route::post('/economy/help/{assistance}/resolve', [\App\Http\Controllers\Economy\AssistanceController::class, 'resolve'])->whereUuid('assistance')->name('economy.help.resolve');
    Route::post('/economy/help/{assistance}/responses', [\App\Http\Controllers\Economy\AssistanceController::class, 'respond'])->whereUuid('assistance')->name('economy.help.respond');
    Route::post('/economy/help/{assistance}/responses/{response}/accept', [\App\Http\Controllers\Economy\AssistanceController::class, 'match'])->whereUuid(['assistance', 'response'])->name('economy.help.match');
    Route::post('/economy/help/{assistance}/responses/{response}/withdraw', [\App\Http\Controllers\Economy\AssistanceController::class, 'withdrawResponse'])->whereUuid(['assistance', 'response'])->name('economy.help.response-withdraw');
    Route::post('/economy/work/organizations/{organization}/postings', [\App\Http\Controllers\Economy\WorkController::class, 'postJob'])
        ->whereUuid('organization')->name('economy.work.post');
    Route::post('/economy/work/postings/{posting}/close', [\App\Http\Controllers\Economy\WorkController::class, 'closePosting'])
        ->whereUuid('posting')->name('economy.work.close');
    Route::post('/economy/work/applications/{application}/offer', [\App\Http\Controllers\Economy\WorkController::class, 'offer'])
        ->whereUuid('application')->name('economy.work.offer');
    Route::post('/economy/work/applications/{application}/decline', [\App\Http\Controllers\Economy\WorkController::class, 'decline'])
        ->whereUuid('application')->name('economy.work.decline');
    Route::post('/economy/work/applications/{application}/accept', [\App\Http\Controllers\Economy\WorkController::class, 'accept'])
        ->whereUuid('application')->name('economy.work.accept');
    Route::post('/economy/work/applications/{application}/withdraw', [\App\Http\Controllers\Economy\WorkController::class, 'withdraw'])
        ->whereUuid('application')->name('economy.work.withdraw');
    Route::get('/economy/market/{listing}', [\App\Http\Controllers\Economy\EconomyController::class, 'listing'])
        ->whereUuid('listing')->name('economy.listing')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::get('/economy/treasury', [\App\Http\Controllers\Economy\EconomyController::class, 'treasury'])->name('economy.treasury')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::get('/economy/units', [\App\Http\Controllers\Economy\EconomyController::class, 'units'])->name('economy.units')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::post('/economy/units/report', [\App\Http\Controllers\Economy\EconomyController::class, 'refreshReport'])
        ->middleware('throttle:6,1')->name('economy.units.report');
    Route::get('/economy/stipend', [\App\Http\Controllers\Economy\EconomyController::class, 'stipend'])->name('economy.stipend')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::get('/economy/requests/{posting}', [\App\Http\Controllers\Economy\EconomyController::class, 'workPosting'])
        ->whereUuid('posting')->name('economy.request')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::get('/economy/agreements', [\App\Http\Controllers\Economy\EconomyController::class, 'agreements'])->name('economy.agreements')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::get('/economy/agreements/{contract}', [\App\Http\Controllers\Economy\EconomyController::class, 'agreement'])
        ->whereUuid('contract')->name('economy.agreement')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::get('/economy/joint-ledgers', [\App\Http\Controllers\Economy\EconomyController::class, 'jointLedgers'])->name('economy.joint')->withoutMiddleware('auth'); // public read (Art. II §2)
    // Design Round 2 build: the exchange (① instruments venue) and the resident
    // consent plane (③ person-to-person / N-party agreements + redlines).
    Route::get('/economy/exchange', [\App\Http\Controllers\Economy\EconomyController::class, 'exchange'])->name('economy.exchange')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::get('/economy/resident-agreements', [\App\Http\Controllers\Economy\EconomyController::class, 'residentAgreements'])->name('economy.resident-agreements')->withoutMiddleware('auth'); // public read (Art. II §2)

    // Lane public-finance (W-0703): the public finance page of a place (public read) and its forms (F-TRE-005..008, F-IND-018).
    Route::get('/public-finance/{jurisdiction}', [\App\Http\Controllers\PublicFinance\PublicFinanceController::class, 'show'])
        ->middleware('throttle:120,1,pfi-read')->name('public-finance.show')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::middleware('throttle:30,1,pfi-act')->prefix('public-finance')->group(function () {
        $pfi = \App\Http\Controllers\PublicFinance\PublicFinanceController::class;
        Route::post('/returns/{filing}/settle', [$pfi, 'settleReturn'])->whereUuid('filing')->name('public-finance.returns.settle');
        Route::post('/borrowings/{borrowing}/{action}', [$pfi, 'borrowing'])->whereUuid('borrowing')->whereIn('action', ['lend', 'draw', 'repay'])->name('public-finance.borrowings.act');
        Route::post('/budget-lines/{appropriation}/programmes', [$pfi, 'openProgramme'])->whereUuid('appropriation')->name('public-finance.programmes.open');
        Route::post('/programmes/{programme}/close', [$pfi, 'closeProgramme'])->whereUuid('programme')->name('public-finance.programmes.close');
        Route::post('/programmes/{programme}/applications', [$pfi, 'apply'])->whereUuid('programme')->name('public-finance.programmes.apply');
        Route::post('/applications/{application}/{action}', [$pfi, 'decide'])->whereUuid('application')->whereIn('action', ['award', 'decline', 'disburse'])->name('public-finance.applications.decide');
        Route::post('/{jurisdiction}/acts', [$pfi, 'act'])->name('public-finance.acts');
        Route::post('/{jurisdiction}/returns', [$pfi, 'fileReturn'])->name('public-finance.returns');
    });

    // The write path (F-IND-022/023/024). These POST to the ENGINE, not to a
    // REST resource — EconomyActionController validates shape and files, and
    // holds no economic logic at all. There is deliberately no economy write
    // API: a second write path is a second set of rails to keep honest, and
    // the day the two disagree, the page and the ledger tell different
    // stories about the same money.
    Route::post('/economy/transfer', [\App\Http\Controllers\Economy\EconomyActionController::class, 'transfer'])
        ->name('economy.transfer');
    Route::post('/economy/wallet/open', [\App\Http\Controllers\Economy\EconomyActionController::class, 'openWallet'])
        ->name('economy.wallet.open');
    Route::post('/economy/assets', [\App\Http\Controllers\Economy\EconomyActionController::class, 'registerAsset'])
        ->name('economy.assets.register');
    Route::post('/economy/market', [\App\Http\Controllers\Economy\EconomyActionController::class, 'listOffer'])
        ->name('economy.market.list');
    Route::post('/economy/market/{listing}/order', [\App\Http\Controllers\Economy\EconomyActionController::class, 'order'])
        ->whereUuid('listing')->name('economy.market.order');
    Route::post('/economy/orders/{order}/settle', [\App\Http\Controllers\Economy\EconomyActionController::class, 'settle'])
        ->whereUuid('order')->name('economy.market.settle');
    Route::post('/economy/requests/{posting}/apply', [\App\Http\Controllers\Economy\EconomyActionController::class, 'applyForWork'])
        ->whereUuid('posting')->name('economy.request.apply');
    Route::post('/economy/joint-ledgers', [\App\Http\Controllers\Economy\EconomyActionController::class, 'jointOpen'])
        ->name('economy.joint.open');
    Route::post('/economy/joint-ledgers/{ledger}/propose', [\App\Http\Controllers\Economy\EconomyActionController::class, 'jointPropose'])
        ->whereUuid('ledger')->name('economy.joint.propose');
    Route::post('/economy/joint-movements/{movement}/approve', [\App\Http\Controllers\Economy\EconomyActionController::class, 'jointApprove'])
        ->whereUuid('movement')->name('economy.joint.approve');
    // F-IND-020 — resident agreements + clause redlines (Design Round 2 ③).
    Route::post('/economy/resident-agreements', [\App\Http\Controllers\Economy\EconomyActionController::class, 'createAgreement'])
        ->name('economy.resident-agreements.create');
    Route::post('/economy/resident-agreements/{agreement}/sign', [\App\Http\Controllers\Economy\EconomyActionController::class, 'signAgreement'])
        ->whereUuid('agreement')->name('economy.resident-agreements.sign');
    Route::post('/economy/redlines', [\App\Http\Controllers\Economy\EconomyActionController::class, 'proposeRedline'])
        ->name('economy.redlines.propose');
    Route::post('/economy/redlines/{redline}/{how}', [\App\Http\Controllers\Economy\EconomyActionController::class, 'resolveRedline'])
        ->whereUuid('redline')->name('economy.redlines.resolve');

    // Wave 4 ② — secondary share trading (F-IND-021): offer / buy / cancel.
    Route::post('/economy/shares/offer', [\App\Http\Controllers\Economy\EconomyActionController::class, 'offerShares'])
        ->name('economy.shares.offer');
    Route::post('/economy/shares/{offer}/buy', [\App\Http\Controllers\Economy\EconomyActionController::class, 'buyShares'])
        ->whereUuid('offer')->name('economy.shares.buy');
    Route::post('/economy/shares/{offer}/cancel', [\App\Http\Controllers\Economy\EconomyActionController::class, 'cancelOffer'])
        ->whereUuid('offer')->name('economy.shares.cancel');

    // ── FE-C5 — Settings register (legislature/settings) ────────────────────
    Route::get('/legislatures/{legislature}/settings', [SettingsController::class, 'show'])
        ->whereUuid('legislature')->name('settings.show');
    Route::post('/legislatures/{legislature}/settings/amend', [SettingsController::class, 'amend'])
        ->whereUuid('legislature')->name('settings.amend');                   // F-LEG-031 (R-C)

    // ── FE-C6 — Committees + CommitteeDetail (parallel batch) ───────────────
    Route::get('/legislatures/{legislature}/committees', [\App\Http\Controllers\Legislature\CommitteeController::class, 'index'])
        ->whereUuid('legislature')->name('committees.index')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::post('/legislatures/{legislature}/committees', [\App\Http\Controllers\Legislature\CommitteeController::class, 'store'])
        ->whereUuid('legislature')->name('committees.store');                 // F-LEG-009
    Route::post('/legislatures/{legislature}/committee-preferences', [\App\Http\Controllers\Legislature\CommitteeController::class, 'storePreferences'])
        ->whereUuid('legislature')->name('committees.preferences');           // F-LEG-010
    Route::post('/legislatures/{legislature}/committees/assign', [\App\Http\Controllers\Legislature\CommitteeController::class, 'assign'])
        ->whereUuid('legislature')->name('committees.assign');                // F-SPK-005
    Route::get('/committees/{committee}', [\App\Http\Controllers\Legislature\CommitteeController::class, 'show'])
        ->whereUuid('committee')->name('committees.show')->withoutMiddleware('auth'); // public read (Art. II §2)
    // F-LEG-039 budget act doors (draft, then move to enactment).
    Route::post('/legislatures/{legislature}/budgets', [\App\Http\Controllers\Legislature\BudgetController::class, 'draft'])
        ->whereUuid('legislature')->name('budgets.draft');                    // F-LEG-039 (draft)
    Route::post('/legislatures/{legislature}/budgets/{budget}/enact', [\App\Http\Controllers\Legislature\BudgetController::class, 'enact'])
        ->whereUuid(['legislature', 'budget'])->name('budgets.enact');        // F-LEG-039 (enact)
    // Slice 6 — THE LIVE CIVIC ROOM (committee variant; the exit-test path). Public
    // gallery read — a committee hearing is a public proceeding (Art. II §2).
    Route::get('/rooms', [\App\Http\Controllers\Rooms\RoomDirectoryController::class, 'index'])
        ->name('rooms.index')->withoutMiddleware('auth');
    Route::get('/rooms/chamber/{legislature}', [\App\Http\Controllers\Rooms\InstitutionRoomController::class, 'chamber'])
        ->whereUuid('legislature')->name('rooms.chamber')->withoutMiddleware('auth');
    Route::get('/rooms/court/{case}', [\App\Http\Controllers\Rooms\InstitutionRoomController::class, 'court'])
        ->whereUuid('case')->name('rooms.court')->withoutMiddleware('auth');
    Route::get('/rooms/board/{board}', [\App\Http\Controllers\Rooms\InstitutionRoomController::class, 'board'])
        ->whereUuid('board')->name('rooms.board')->withoutMiddleware('auth'); // lane org-proceedings (W-0697): the controller refuses a guest on a private board
    Route::post('/rooms/chamber/{legislature}/floor', [\App\Http\Controllers\Rooms\RoomFloorController::class, 'chamber'])
        ->whereUuid('legislature')->name('rooms.chamber.floor');
    Route::post('/rooms/court/{case}/floor', [\App\Http\Controllers\Rooms\RoomFloorController::class, 'court'])
        ->whereUuid('case')->name('rooms.court.floor');
    Route::post('/rooms/board/{board}/floor', [\App\Http\Controllers\Rooms\RoomFloorController::class, 'board'])
        ->whereUuid('board')->name('rooms.board.floor');
    Route::post('/rooms/chamber/{legislature}/participants', [\App\Http\Controllers\Rooms\RoomParticipantController::class, 'chamber'])
        ->whereUuid('legislature')->name('rooms.chamber.participants');
    Route::post('/rooms/court/{case}/participants', [\App\Http\Controllers\Rooms\RoomParticipantController::class, 'court'])
        ->whereUuid('case')->name('rooms.court.participants');
    Route::post('/rooms/board/{board}/participants', [\App\Http\Controllers\Rooms\RoomParticipantController::class, 'board'])
        ->whereUuid('board')->name('rooms.board.participants');
    Route::post('/rooms/board/{board}/call-token', [\App\Http\Controllers\Rooms\InstitutionRoomController::class, 'boardToken'])
        ->whereUuid('board')->name('rooms.board.call-token');
    Route::post('/rooms/chamber/{legislature}/messages', [\App\Http\Controllers\Rooms\InstitutionRoomController::class, 'chamberMessages'])
        ->whereUuid('legislature')->name('rooms.chamber.messages');
    Route::post('/rooms/court/{case}/messages', [\App\Http\Controllers\Rooms\InstitutionRoomController::class, 'courtMessages'])
        ->whereUuid('case')->name('rooms.court.messages');
    Route::post('/rooms/board/{board}/messages', [\App\Http\Controllers\Rooms\InstitutionRoomController::class, 'boardMessages'])
        ->whereUuid('board')->name('rooms.board.messages');
    Route::get('/rooms/committee/{meeting}', [\App\Http\Controllers\Rooms\LiveRoomController::class, 'committee'])
        ->whereUuid('meeting')->name('rooms.committee')->withoutMiddleware('auth');
    // The live floor — recognition write-path (auth-gated; a resident raises, the chair recognizes).
    Route::post('/rooms/committee/{meeting}/raise-hand', [\App\Http\Controllers\Rooms\LiveRoomController::class, 'raiseHand'])
        ->whereUuid('meeting')->name('rooms.committee.raise-hand');
    Route::post('/rooms/committee/{meeting}/messages', [\App\Http\Controllers\Rooms\LiveRoomController::class, 'messages'])
        ->whereUuid('meeting')->name('rooms.committee.messages');
    Route::post('/rooms/committee/{meeting}/recognize', [\App\Http\Controllers\Rooms\LiveRoomController::class, 'recognize'])
        ->whereUuid('meeting')->name('rooms.committee.recognize');
    Route::post('/rooms/committee/{meeting}/advance', [\App\Http\Controllers\Rooms\LiveRoomController::class, 'advance'])
        ->whereUuid('meeting')->name('rooms.committee.advance');
    // Lane minutes-rooms (W-0692, W-0696): draft minutes and the record check of a session (open to read), and an institution's own standing rooms (open to read; changes file F-SPK-010).
    Route::get('/sessions/{session}/minutes-draft', [\App\Http\Controllers\Legislature\SessionMinutesController::class, 'draft'])
        ->whereUuid('session')->middleware('throttle:30,1,mnr-draft')->name('sessions.minutes-draft')->withoutMiddleware('auth');
    Route::get('/sessions/{session}/record-check', [\App\Http\Controllers\Legislature\SessionMinutesController::class, 'check'])
        ->whereUuid('session')->middleware('throttle:30,1,mnr-check')->name('sessions.record-check')->withoutMiddleware('auth');
    Route::get('/rooms/institution/{type}/{institution}', [\App\Http\Controllers\Rooms\StandingRoomController::class, 'show'])
        ->where('type', 'legislature|judiciary')->whereUuid('institution')->name('rooms.institution')->withoutMiddleware('auth');
    Route::post('/rooms/institution/{type}/{institution}', [\App\Http\Controllers\Rooms\StandingRoomController::class, 'store'])
        ->where('type', 'legislature|judiciary')->whereUuid('institution')->middleware('throttle:30,1,mnr-rooms-save')->name('rooms.institution.store'); // F-SPK-010
    Route::post('/committees/{committee}/meetings', [\App\Http\Controllers\Legislature\CommitteeController::class, 'storeMeeting'])
        ->whereUuid('committee')->name('committees.meetings');                // F-CHR-001
    Route::post('/committees/{committee}/meetings/open-now', [\App\Http\Controllers\Legislature\CommitteeController::class, 'openMeetingNow'])
        ->whereUuid('committee')->name('committees.meetings.open-now');       // F-CHR-005 (a meeting opened now, also only for a vote)
    Route::post('/committees/{committee}/present', [\App\Http\Controllers\Legislature\CommitteeController::class, 'markPresent'])
        ->whereUuid('committee')->name('committees.present');                 // F-LEG-002 (presence at a committee for today)
    Route::post('/meetings/{meeting}/agenda', [\App\Http\Controllers\Legislature\CommitteeController::class, 'meetingAgenda'])
        ->whereUuid('meeting')->name('meetings.agenda');                      // F-CHR-002
    Route::post('/meetings/{meeting}/open', [\App\Http\Controllers\Legislature\CommitteeController::class, 'openMeeting'])
        ->whereUuid('meeting')->name('meetings.open');                        // F-CHR-005
    Route::post('/meetings/{meeting}/adjourn', [\App\Http\Controllers\Legislature\CommitteeController::class, 'adjournMeeting'])
        ->whereUuid('meeting')->name('meetings.adjourn');                     // F-CHR-006
    Route::post('/meetings/{meeting}/testimony', [\App\Http\Controllers\Legislature\CommitteeController::class, 'testimony'])
        ->whereUuid('meeting')->name('meetings.testimony');                   // → public_records
    Route::post('/committees/{committee}/reports', [\App\Http\Controllers\Legislature\CommitteeController::class, 'storeReport'])
        ->whereUuid('committee')->name('committees.reports');                 // F-CHR-004
    Route::post('/bills/{bill}/refer-to-floor', [\App\Http\Controllers\Legislature\CommitteeController::class, 'referToFloor'])
        ->whereUuid('bill')->name('bills.refer-to-floor');                    // F-CHR-003
    Route::post('/committees/{committee}/chair-ballot', [\App\Http\Controllers\Legislature\CommitteeController::class, 'openChairBallot'])
        ->whereUuid('committee')->name('committees.chair-ballot');            // F-LEG-011 (re-ballot)

    // ── FE-C7 — SpeakerTools (parallel batch) ───────────────────────────────
    Route::get('/legislatures/{legislature}/speaker', [\App\Http\Controllers\Legislature\SpeakerController::class, 'show'])
        ->whereUuid('legislature')->name('speaker.show')->withoutMiddleware('auth');
    Route::post('/legislatures/{legislature}/priorities', [\App\Http\Controllers\Legislature\SpeakerController::class, 'storePriority'])
        ->whereUuid('legislature')->name('speaker.priorities');               // F-SPK-006

    // Work row W-1072: the guided step that names the members of the election board (F-LEG-012 on the forming board).
    Route::get('/legislatures/{legislature}/election-board', [\App\Http\Controllers\Legislature\ElectionBoardStepController::class, 'show'])
        ->whereUuid('legislature')->name('election-board-step.show')->withoutMiddleware('auth');
    Route::get('/legislatures/{legislature}/election-board/people', [\App\Http\Controllers\Legislature\ElectionBoardStepController::class, 'people'])
        ->whereUuid('legislature')->middleware('throttle:60,1,election-board-people')->name('election-board-step.people');
    Route::post('/legislatures/{legislature}/election-board', [\App\Http\Controllers\Legislature\ElectionBoardStepController::class, 'file'])
        ->whereUuid('legislature')->name('election-board-step.file');                 // F-LEG-012

    // ── FE-C8 — Oversight (parallel batch) ──────────────────────────────────
    Route::get('/legislatures/{legislature}/oversight', [\App\Http\Controllers\Legislature\OversightController::class, 'show'])
        ->whereUuid('legislature')->name('oversight.show')->withoutMiddleware('auth'); // §10 A1 public read — oversight is a government proceeding (gallery)
    Route::post('/legislatures/{legislature}/investigations', [\App\Http\Controllers\Legislature\OversightController::class, 'intake'])
        ->whereUuid('legislature')->name('oversight.intake');                 // I-ADM intake (audited non-form action)
    Route::post('/investigations/{investigation}/refer', [\App\Http\Controllers\Legislature\OversightController::class, 'referInvestigation'])
        ->whereUuid('investigation')->name('investigations.refer');           // R-29
    Route::post('/legislatures/{legislature}/removal-proceedings', [\App\Http\Controllers\Legislature\OversightController::class, 'openProceeding'])
        ->whereUuid('legislature')->name('oversight.removal-proceedings');    // F-SPK-007 + F-LEG-022
    Route::post('/legislatures/{legislature}/vacancies', [\App\Http\Controllers\Legislature\OversightController::class, 'declareVacancy'])
        ->whereUuid('legislature')->name('oversight.vacancies');              // F-LEG-036
    Route::post('/legislatures/{legislature}/admin-office', [\App\Http\Controllers\Legislature\OversightController::class, 'createOffice'])
        ->whereUuid('legislature')->name('oversight.admin-office');           // F-LEG-013

    // ── FE-C9 — Referendums + EmergencyPowers (batch 3) ─────────────────────
    Route::get('/legislatures/{legislature}/referendums', [\App\Http\Controllers\Legislature\ReferendumController::class, 'index'])
        ->whereUuid('legislature')->name('referendums.index')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::post('/legislatures/{legislature}/referendums', [\App\Http\Controllers\Legislature\ReferendumController::class, 'store'])
        ->whereUuid('legislature')->name('referendums.store');                // F-LEG-023
    // Work row W-0711: the maps of a legislature, a court, a municipal area or an organization.
    Route::get('/institution-maps/{type}/{id}', [\App\Http\Controllers\InstitutionMapController::class, 'show'])
        ->whereIn('type', \App\Models\InstitutionMap::HOLDERS)->whereUuid('id')->name('institution-maps.show')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::post('/institution-maps/{type}/{id}', [\App\Http\Controllers\InstitutionMapController::class, 'store'])
        ->whereIn('type', \App\Models\InstitutionMap::HOLDERS)->whereUuid('id')->name('institution-maps.store');
    // Work row W-0700: the page of one law, with its public endorsements.
    Route::get('/laws/{law}', [\App\Http\Controllers\Legislature\LawController::class, 'show'])
        ->whereUuid('law')->name('laws.show')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::post('/laws/{law}/referendum-modification', [\App\Http\Controllers\Legislature\ReferendumController::class, 'modify'])
        ->whereUuid('law')->name('laws.referendum-modification');             // F-LEG-034 (CLK-19 gate)
    Route::get('/legislatures/{legislature}/emergency-powers', [\App\Http\Controllers\Legislature\EmergencyPowerController::class, 'index'])
        ->whereUuid('legislature')->name('emergency-powers.index')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::post('/legislatures/{legislature}/emergency-powers', [\App\Http\Controllers\Legislature\EmergencyPowerController::class, 'store'])
        ->whereUuid('legislature')->name('emergency-powers.store');           // F-LEG-024
    Route::post('/emergency-powers/{power}/renewals', [\App\Http\Controllers\Legislature\EmergencyPowerController::class, 'renew'])
        ->whereUuid('power')->name('emergency-powers.renew');                 // F-LEG-025

    // ── FE-C10 — Petitions + PetitionDetail + Relocation (batch 3) ──────────
    Route::get('/civic/petitions', [\App\Http\Controllers\Civic\PetitionController::class, 'index'])
        ->name('civic.petitions.index');
    Route::post('/civic/petitions', [\App\Http\Controllers\Civic\PetitionController::class, 'store'])
        ->name('civic.petitions.store');                                      // F-IND-009
    Route::get('/civic/petitions/{petition}', [\App\Http\Controllers\Civic\PetitionController::class, 'show'])
        ->whereUuid('petition')->name('civic.petitions.show');
    Route::post('/petitions/{petition}/signatures', [\App\Http\Controllers\Civic\PetitionController::class, 'sign'])
        ->whereUuid('petition')->name('petitions.signatures.store');          // F-IND-010
    Route::delete('/petitions/{petition}/signatures', [\App\Http\Controllers\Civic\PetitionController::class, 'revoke'])
        ->whereUuid('petition')->name('petitions.signatures.revoke');         // F-IND-010 (revocable)
    Route::get('/civic/relocation', [\App\Http\Controllers\Civic\RelocationController::class, 'show'])
        ->name('civic.relocation');
    Route::post('/civic/relocation/travelling', [\App\Http\Controllers\Civic\RelocationController::class, 'travelling'])
        ->name('civic.relocation.travelling');                                // audited engine action, no F-ID

    // ── FE-C11 — PublicRecords + TermSync (batch 3) ─────────────────────────
    Route::get('/system/public-records', [\App\Http\Controllers\System\PublicRecordsController::class, 'index'])
        ->name('system.public-records')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::get('/api/public-records/legislatures', [\App\Http\Controllers\System\PublicRecordsController::class, 'legislatureSearch'])
        ->name('system.public-records.legislatures')->withoutMiddleware('auth'); // W-0440 typed search, public read
    Route::post('/system/public-records/statements', [\App\Http\Controllers\System\PublicRecordsController::class, 'statement'])
        ->name('system.public-records.statements');                           // F-LEG-006
    // Lane record-translation (W-0705): a public record in the reader's language, segment review, and the node's record languages.
    Route::get('/records/{seq}', [\App\Http\Controllers\System\RecordTranslationController::class, 'show'])->whereNumber('seq')->withoutMiddleware('auth')->middleware('throttle:120,1,rtr-page')->name('records.read');
    Route::get('/records/{seq}/read', [\App\Http\Controllers\System\RecordTranslationController::class, 'read'])->whereNumber('seq')->withoutMiddleware('auth')->middleware('throttle:120,1,rtr-read')->name('records.read.data');
    Route::post('/records/translations/{id}/review', [\App\Http\Controllers\System\RecordTranslationController::class, 'review'])->whereUuid('id')->middleware('throttle:30,1,rtr-review')->name('records.translations.review');
    Route::get('/records/translations/{id}/history', [\App\Http\Controllers\System\RecordTranslationController::class, 'history'])->whereUuid('id')->middleware('throttle:60,1,rtr-history')->name('records.translations.history');
    Route::get('/settings/record-translation', [\App\Http\Controllers\System\RecordTranslationController::class, 'settingsPage'])->name('settings.record-translation');
    Route::get('/settings/record-translation/data', [\App\Http\Controllers\System\RecordTranslationController::class, 'settingsData'])->middleware('throttle:60,1,rtr-data')->name('settings.record-translation.data');
    Route::put('/settings/record-translation', [\App\Http\Controllers\System\RecordTranslationController::class, 'save'])->middleware('throttle:20,1,rtr-save')->name('settings.record-translation.save');
    Route::post('/settings/record-translation/retry', [\App\Http\Controllers\System\RecordTranslationController::class, 'retry'])->middleware('throttle:10,1,rtr-retry')->name('settings.record-translation.retry');
    Route::get('/system/term-sync', [\App\Http\Controllers\System\TermSyncController::class, 'show'])
        ->name('system.term-sync')->withoutMiddleware('auth');

    // ════════════════════════════════════════════════════════════════════════
    // PHASE D — Executive & Organizations (FE-D2..D9). Public read across the
    // board (orders, departments, boards, registry, IP register are public
    // record — Art. II §2 · Art. III); *actions* gate by derived role + engine
    // 422. POSTs run through ConstitutionalEngine::file().
    // ════════════════════════════════════════════════════════════════════════

    // ── FE-D0 — /executive[/{sub}] resolver (nav hrefs → exec-scoped surfaces) ─
    Route::get('/executive/{sub?}', \App\Http\Controllers\Executive\ExecutiveResolverController::class)->middleware('office.training:executive')
        ->where('sub', 'departments|actions|reporting')->name('executive.resolve');

    // ── FE-D2 — Executive/Home ──────────────────────────────────────────────
    Route::get('/executives/{executive}', [\App\Http\Controllers\Executive\ExecutiveController::class, 'show'])
        ->whereUuid('executive')->name('executives.show')->withoutMiddleware('auth'); // public read (Art. II §2)

    // ── FE-D3 — Departments + DepartmentDetail (BoG-consent exit surface) ────
    Route::get('/executives/{executive}/departments', [\App\Http\Controllers\Executive\DepartmentController::class, 'index'])
        ->whereUuid('executive')->name('executive.departments')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::get('/departments/{department}', [\App\Http\Controllers\Executive\DepartmentController::class, 'show'])
        ->whereUuid('department')->name('executive.department-detail')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::post('/departments/{department}/nominations', [\App\Http\Controllers\Executive\DepartmentController::class, 'nominate'])
        ->whereUuid('department')->name('executive.departments.nominate');         // F-EXE-001
    Route::post('/departments/{department}/removal-requests', [\App\Http\Controllers\Executive\DepartmentController::class, 'requestRemoval'])
        ->whereUuid('department')->name('executive.departments.removal');          // F-EXE-003

    // ── FE-D5 — DepartmentReporting ─────────────────────────────────────────
    // Work row W-0963: the page where a governor files rules and reports starts the training of an untrained governor
    // (office.training). A person with no seat on a department board, and a visitor, read the page as before.
    Route::get('/departments/{department}/reporting', [\App\Http\Controllers\Executive\DepartmentReportingController::class, 'show'])
        ->middleware('office.training:board_of_governors')
        ->whereUuid('department')->name('departments.reporting')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::post('/departments/{department}/rules', [\App\Http\Controllers\Executive\DepartmentReportingController::class, 'fileRule'])
        ->whereUuid('department')->name('departments.rules');                      // F-BOG-001
    Route::post('/departments/{department}/reports', [\App\Http\Controllers\Executive\DepartmentReportingController::class, 'fileReport'])
        ->whereUuid('department')->name('departments.reports');                    // F-BOG-002

    // ── FE-D4 — Actions (order-rejection exit surface) ──────────────────────
    Route::get('/executives/{executive}/actions', [\App\Http\Controllers\Executive\ExecutiveActionController::class, 'index'])
        ->whereUuid('executive')->name('executive.actions')->withoutMiddleware('auth'); // public read (Art. II §2)
    // The grant form's applicant search: signed-in, 2+ characters, prefix match on the name index, 20 rows at most.
    Route::get('/executives/{executive}/organization-lookup', [\App\Http\Controllers\Executive\ExecutiveActionController::class, 'organizationLookup'])
        ->whereUuid('executive')->middleware('throttle:60,1,exe-org-lookup')->name('executive.organization-lookup');
    Route::post('/executives/{executive}/orders', [\App\Http\Controllers\Executive\ExecutiveActionController::class, 'storeOrder'])
        ->whereUuid('executive')->name('executive.orders.store');                  // F-EXE-005
    // Ruling 2026-12-19 (`legislature-answers-order`): a member of the legislature of the order's place moves to strike it.
    Route::post('/executive-orders/{order}/strike', [\App\Http\Controllers\Legislature\OrderStrikeController::class, 'store'])
        ->whereUuid('order')->middleware('throttle:20,1,leg-order-strike')->name('executive.orders.strike'); // F-LEG-051
    Route::post('/executives/{executive}/policy-proposals', [\App\Http\Controllers\Executive\ExecutiveActionController::class, 'storeProposal'])
        ->whereUuid('executive')->name('executive.proposals.store');               // F-EXE-002
    Route::post('/executives/{executive}/investigations', [\App\Http\Controllers\Executive\ExecutiveActionController::class, 'storeInvestigation'])
        ->whereUuid('executive')->name('executive.investigations.store');          // F-EXE-004
    Route::post('/appropriations/{appropriation}/applications', [\App\Http\Controllers\Executive\ExecutiveActionController::class, 'storeApplication'])
        ->whereUuid('appropriation')->name('executive.appropriations.applications.store');

    // ── FE-D6/D7/D9 — Organizations: STATIC paths BEFORE the {organization} wildcard ─
    Route::get('/organizations', [\App\Http\Controllers\Organizations\OrganizationController::class, 'index'])
        ->name('organizations.index')->withoutMiddleware('auth');            // public read (operator ruling 2026-09-10, W-0444)
    Route::post('/organizations', [\App\Http\Controllers\Organizations\OrganizationController::class, 'store'])
        ->name('organizations.store');                                             // F-IND-012
    Route::get('/organizations/co-determination', [\App\Http\Controllers\Organizations\CoDeterminationController::class, 'show'])
        ->name('organizations.co-determination');                                  // FE-D7 (CLK-13 exit surface)
    Route::get('/organizations/transfers-conversions', [\App\Http\Controllers\Organizations\TransferController::class, 'index'])
        ->name('organizations.transfers-conversions');                             // FE-D9

    Route::get('/organizations/{organization}', [\App\Http\Controllers\Organizations\OrganizationController::class, 'show'])
        // Lane qr-short-links (W-0698): the short code or the old long id opens the page.
        ->where('organization', \App\Support\ShortLinks::ROUTE_PATTERN)->middleware(\App\Http\Middleware\ShortLinkAddress::class.':organization,organization')->name('organizations.show')->withoutMiddleware('auth'); // 302s is_cgc → /cgc; public read (W-0444)
    // Design Round 2 ② — the org's economic control panel (dues policy + cap table).
    Route::get('/organizations/{organization}/economy', [\App\Http\Controllers\Organizations\OrgEconomyController::class, 'show'])
        ->whereUuid('organization')->name('organizations.economy');
    Route::post('/organizations/{organization}/shares', [\App\Http\Controllers\Organizations\OrgEconomyController::class, 'issueShares'])
        ->whereUuid('organization')->name('organizations.shares.issue');
    // A member pays membership dues (F-IND-023, kind='dues').
    Route::post('/organizations/{organization}/dues', [\App\Http\Controllers\Organizations\OrgEconomyController::class, 'payDues'])
        ->whereUuid('organization')->name('organizations.dues.pay');
    Route::patch('/organizations/{organization}', [\App\Http\Controllers\Organizations\OrganizationController::class, 'update'])
        ->whereUuid('organization')->name('organizations.update');                 // F-ORG-001
    Route::get('/organizations/{organization}/cgc', [\App\Http\Controllers\Organizations\CgcController::class, 'show'])
        ->whereUuid('organization')->name('organizations.cgc.show')->withoutMiddleware('auth'); // FE-D9; public read (W-0444)
    Route::post('/organizations/{organization}/ip-register', [\App\Http\Controllers\Organizations\CgcController::class, 'registerIp'])
        ->whereUuid('organization')->name('organizations.ip-register');            // CGC public-domain dedication (additive only)
    Route::post('/organizations/{organization}/memberships', [\App\Http\Controllers\Organizations\OrganizationController::class, 'storeMembership'])
        ->whereUuid('organization')->name('organizations.memberships.store');      // F-IND-013
    Route::post('/organizations/{organization}/memberships/{membership}/decision', [\App\Http\Controllers\Organizations\OrganizationController::class, 'decideMembership'])
        ->whereUuid('organization')->whereUuid('membership')->name('organizations.memberships.decide'); // F-ORG-001 accept/decline
    Route::post('/organizations/{organization}/agent', [\App\Http\Controllers\Organizations\OrganizationController::class, 'reassignAgent'])
        ->whereUuid('organization')->name('organizations.agent.reassign');         // F-ORG-001 reassign_agent
    // IO-5 — scoped staff delegation (F-ORG-011). Grant/revoke are agent-only,
    // audited acts; the active list rides on the org detail page.
    Route::get('/organizations/{organization}/delegations', [\App\Http\Controllers\Organizations\OrgDelegationController::class, 'index'])
        ->whereUuid('organization')->name('organizations.delegations.index');
    Route::post('/organizations/{organization}/delegations', [\App\Http\Controllers\Organizations\OrgDelegationController::class, 'store'])
        ->whereUuid('organization')->name('organizations.delegations.store');       // F-ORG-011 grant_task
    Route::delete('/organizations/{organization}/delegations/{grant}', [\App\Http\Controllers\Organizations\OrgDelegationController::class, 'destroy'])
        ->whereUuid('organization')->whereUuid('grant')->name('organizations.delegations.destroy'); // F-ORG-011 revoke_task
    Route::post('/organizations/{organization}/workers', [\App\Http\Controllers\Organizations\OrganizationController::class, 'storeWorker'])
        ->whereUuid('organization')->name('organizations.workers.store');          // F-IND-014 (the headcount feed)
    Route::post('/organizations/{organization}/documents', [\App\Http\Controllers\Organizations\OrganizationController::class, 'storeDocument'])
        ->whereUuid('organization')->name('organizations.documents.store');        // F-ORG-001
    Route::post('/organizations/{organization}/endorsements/{endorsementRequest}/grant', [\App\Http\Controllers\Organizations\OrganizationController::class, 'grantEndorsement'])
        ->whereUuid('organization')->whereUuid('endorsementRequest')->name('organizations.endorsements.grant'); // F-ORG-002
    Route::post('/organizations/{organization}/endorsements/{endorsementRequest}/withdraw', [\App\Http\Controllers\Organizations\OrganizationController::class, 'withdrawEndorsement'])
        ->whereUuid('organization')->whereUuid('endorsementRequest')->name('organizations.endorsements.withdraw'); // F-ORG-002 withdraw
    Route::post('/organizations/{organization}/endorsements/{endorsementRequest}/re-endorse', [\App\Http\Controllers\Organizations\OrganizationController::class, 'reEndorse'])
        ->whereUuid('organization')->whereUuid('endorsementRequest')->name('organizations.endorsements.re-endorse'); // F-ORG-002 re-endorse
    Route::post('/contracts/{contract}/cosign', [\App\Http\Controllers\Organizations\OrganizationController::class, 'cosignContract'])
        ->whereUuid('contract')->name('contracts.cosign');                         // F-ORG-001 (countersign)

    // ── FE-D8 — BoardElections (owner/worker tracks + joint chair) ──────────
    Route::get('/organizations/{organization}/board-elections', [\App\Http\Controllers\Organizations\BoardElectionController::class, 'show'])
        ->whereUuid('organization')->name('organizations.board-elections');
    Route::post('/organizations/{organization}/board-elections', [\App\Http\Controllers\Organizations\BoardElectionController::class, 'store'])
        ->whereUuid('organization')->name('organizations.board-elections.store');  // F-ORG-003 / F-ORG-004
    Route::post('/organizations/{organization}/board-chair', [\App\Http\Controllers\Organizations\BoardElectionController::class, 'chairAction'])
        ->whereUuid('organization')->name('organizations.board-chair');
    Route::post('/organizations/{organization}/governor-nominations', [\App\Http\Controllers\Organizations\BoardElectionController::class, 'nominateGovernor'])
        ->whereUuid('organization')->name('organizations.governor-nominations');
    Route::post('/organizations/{organization}/governor-removals', [\App\Http\Controllers\Organizations\CgcController::class, 'requestRemoval'])
        ->whereUuid('organization')->name('organizations.governor-removals.store'); // F-EXE-003 (ordinary majority through the creating legislature)

    // ── FE-D9 — Transfers / conversions / dissolution ───────────────────────
    Route::post('/organizations/{organization}/transfers', [\App\Http\Controllers\Organizations\TransferController::class, 'transfer'])
        ->whereUuid('organization')->name('organizations.transfers');             // F-ORG-005
    Route::post('/transfers/{transfer}/consent', [\App\Http\Controllers\Organizations\TransferController::class, 'consent'])
        ->whereUuid('transfer')->name('transfers.consent');                       // F-ORG-005 (counterparty)
    Route::post('/organizations/{organization}/conversion-requests', [\App\Http\Controllers\Organizations\TransferController::class, 'conversionRequest'])
        ->whereUuid('organization')->name('organizations.conversion-requests');   // F-ORG-006
    Route::post('/organizations/{organization}/dissolution', [\App\Http\Controllers\Organizations\TransferController::class, 'dissolution'])
        ->whereUuid('organization')->name('organizations.dissolution');           // F-ORG-007
    Route::post('/organizations/{organization}/restructures', [\App\Http\Controllers\Organizations\TransferController::class, 'restructure'])
        ->whereUuid('organization')->name('organizations.restructures');          // F-ORG-009 propose
    Route::post('/restructures/{restructure}/consent', [\App\Http\Controllers\Organizations\TransferController::class, 'restructureConsent'])
        ->whereUuid('restructure')->name('restructures.consent');                 // F-ORG-009 consent (per holder)
    Route::post('/organizations/{organization}/settings', [\App\Http\Controllers\Organizations\OrganizationController::class, 'updateSettings'])
        ->whereUuid('organization')->name('organizations.settings');              // F-ORG-001 update_settings (v3.2 0d)

    // ════════════════════════════════════════════════════════════════════════
    // PHASE E — Judiciary & Law (FE-E2..E6). Dockets/opinions/challenges are
    // public record (Art. II §2); actions gate by role + engine 422.
    // ════════════════════════════════════════════════════════════════════════

    // ── FE-E0 — per-viewer surfaces (specific routes FIRST) + the resolver ──
    Route::get('/judiciary/advocate', [\App\Http\Controllers\Judiciary\AdvocateController::class, 'show'])->middleware('office.training:advocate')
        ->name('judiciary.advocate');
    Route::post('/advocate/registration', [\App\Http\Controllers\Judiciary\AdvocateController::class, 'register'])
        ->name('judiciary.advocate.register');                                    // F-IND-015
    Route::get('/judiciary/jury/{summons}', [\App\Http\Controllers\Judiciary\JurorController::class, 'show'])
        ->whereUuid('summons')->name('judiciary.juror.show');
    Route::post('/judiciary/jury/{summons}/screening', [\App\Http\Controllers\Judiciary\JurorController::class, 'screening'])
        ->whereUuid('summons')->name('judiciary.juror.screening');                // voir-dire (no F-* form)
    Route::post('/judiciary/jury/{summons}/vote', [\App\Http\Controllers\Judiciary\JurorController::class, 'vote'])
        ->whereUuid('summons')->name('judiciary.juror.vote');                     // a seated juror's vote (ruling 2026-12-19)
    // The per-viewer WHOLE-CHAIN docket — registered before the {sub?} resolver
    // so it wins for /judiciary/docket (the resolver still handles ''/challenges/jury).
    Route::get('/judiciary/docket', [\App\Http\Controllers\Judiciary\DocketController::class, 'mine'])
        ->name('judiciary.docket.mine');
    Route::get('/judiciary/{sub?}', \App\Http\Controllers\Judiciary\JudiciaryResolverController::class)->middleware('office.training:judiciary')
        ->where('sub', 'docket|challenges|jury')->name('judiciary.resolve');

    // ── FE-E2 — Judiciary/Home ──────────────────────────────────────────────
    Route::get('/judiciaries/{judiciary}', [\App\Http\Controllers\Judiciary\JudiciaryController::class, 'show'])
        ->whereUuid('judiciary')->name('judiciaries.show')->withoutMiddleware('auth'); // public read (Art. II §2)

    Route::post('/judiciaries/{judiciary}/nomination-proposals', [\App\Http\Controllers\Judiciary\JudicialNominationController::class, 'nominate'])
        ->whereUuid('judiciary')->name('judiciaries.nominate');
    Route::post('/judiciaries/{judiciary}/judicial-committee', [\App\Http\Controllers\Judiciary\JudicialNominationController::class, 'designate'])
        ->whereUuid('judiciary')->name('judiciaries.designate-committee');

    // ── FE-E3 — Docket + CaseDetail ─────────────────────────────────────────
    Route::get('/judiciaries/{judiciary}/docket', [\App\Http\Controllers\Judiciary\DocketController::class, 'index'])
        ->whereUuid('judiciary')->name('judiciary.docket')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::post('/judiciaries/{judiciary}/cases', [\App\Http\Controllers\Judiciary\DocketController::class, 'store'])
        ->whereUuid('judiciary')->name('judiciary.cases.store');                  // F-IND-017 / F-ADV-001
    Route::get('/cases/{case}', [\App\Http\Controllers\Judiciary\CaseController::class, 'show'])
        // Lane qr-short-links (W-0698): the short code or the old long id opens the page.
        ->where('case', \App\Support\ShortLinks::ROUTE_PATTERN)->middleware(\App\Http\Middleware\ShortLinkAddress::class.':case,case')->name('judiciary.cases.show')->withoutMiddleware('auth'); // public read (Art. II §2)
    Route::post('/cases/{case}/acceptance', [\App\Http\Controllers\Judiciary\CaseController::class, 'acceptance'])
        ->whereUuid('case')->name('judiciary.cases.acceptance');                  // F-JDG-001
    Route::post('/cases/{case}/jury-orders', [\App\Http\Controllers\Judiciary\CaseController::class, 'juryOrder'])
        ->whereUuid('case')->name('judiciary.cases.jury-orders');                 // F-JDG-002
    Route::post('/cases/{case}/opinions', [\App\Http\Controllers\Judiciary\CaseController::class, 'opinion'])
        ->whereUuid('case')->name('judiciary.cases.opinions');                    // F-JDG-003
    Route::post('/cases/{case}/sentencing', [\App\Http\Controllers\Judiciary\CaseController::class, 'sentencing'])
        ->whereUuid('case')->name('judiciary.cases.sentencing');                  // F-JDG-009
    Route::post('/cases/{case}/warrants', [\App\Http\Controllers\Judiciary\CaseController::class, 'warrant'])
        ->whereUuid('case')->name('judiciary.cases.warrants');                    // F-JDG-010
    Route::post('/cases/{case}/filings', [\App\Http\Controllers\Judiciary\CaseController::class, 'filing'])
        ->whereUuid('case')->name('judiciary.cases.filings.store');               // F-ADV-002/003/004
    // Work row W-0936: one file of the docket. The docket of a case is public (Art. II §2), and so is a file on it.
    Route::get('/cases/{case}/attachments/{attachment}', [\App\Http\Controllers\Judiciary\CaseController::class, 'attachment'])
        ->whereUuid(['case', 'attachment'])->middleware('throttle:120,1,case-attachment')->name('judiciary.cases.attachments.show')->withoutMiddleware('auth');
    Route::post('/cases/{case}/hearing', [\App\Http\Controllers\Judiciary\CaseController::class, 'hearing'])
        ->whereUuid('case')->name('judiciary.cases.hearing');                     // F-JDG-011
    Route::post('/cases/{case}/deliberation', [\App\Http\Controllers\Judiciary\CaseController::class, 'deliberation'])
        ->whereUuid('case')->name('judiciary.cases.deliberation');               // F-JDG-012
    Route::post('/cases/{case}/dismissal', [\App\Http\Controllers\Judiciary\CaseController::class, 'dismissal'])
        ->whereUuid('case')->name('judiciary.cases.dismissal');                  // F-JDG-013
    Route::post('/cases/{case}/rulings', [\App\Http\Controllers\Judiciary\CaseController::class, 'ruling'])
        ->whereUuid('case')->name('judiciary.cases.rulings');                    // F-JDG-014
    Route::post('/cases/{case}/verdict', [\App\Http\Controllers\Judiciary\CaseController::class, 'verdict'])
        ->whereUuid('case')->name('judiciary.cases.verdict');                    // verdict transition (judge-only; not a form)
    Route::post('/cases/{case}/jury-seating', [\App\Http\Controllers\Judiciary\CaseController::class, 'jurySeating'])
        ->whereUuid('case')->name('judiciary.cases.jury-seating');               // F-JDG-016 (ruling 2026-12-19)
    Route::post('/cases/{case}/testimony', [\App\Http\Controllers\Judiciary\CaseController::class, 'testimony'])
        ->whereUuid('case')->name('judiciary.cases.testimony');                  // F-JDG-017 (ruling 2026-12-19)
    Route::post('/cases/{case}/advocates', [\App\Http\Controllers\Judiciary\CaseController::class, 'advocateJoinder'])
        ->whereUuid('case')->name('judiciary.cases.advocates');                  // F-ADV-005 / F-IND-028 (ruling 2026-12-19)
    Route::post('/cases/{case}/jury-disagreement', [\App\Http\Controllers\Judiciary\CaseController::class, 'juryDisagreement'])
        ->whereUuid('case')->name('judiciary.cases.jury-disagreement');          // F-JDG-018 (ruling 2026-12-19, typed)
    Route::post('/cases/{case}/double-jeopardy-claims', [\App\Http\Controllers\Judiciary\CaseController::class, 'doubleJeopardyClaim'])
        ->whereUuid('case')->name('judiciary.cases.double-jeopardy-claims');     // F-IND-029 (ruling 2026-12-19, typed)
    Route::post('/cases/{case}/double-jeopardy-votes', [\App\Http\Controllers\Judiciary\CaseController::class, 'doubleJeopardyVote'])
        ->whereUuid('case')->name('judiciary.cases.double-jeopardy-votes');      // F-JDG-019 (ruling 2026-12-19, typed)
    Route::post('/cases/{case}/appeals', [\App\Http\Controllers\Judiciary\CaseController::class, 'appeal'])
        ->whereUuid('case')->name('judiciary.cases.appeals.store');              // F-IND-027 (IO-2)

    // ── FE-E5 — Constitutional challenges (Art. IV §5 — the exit surface) ────
    Route::get('/constitutional-challenges', [\App\Http\Controllers\Judiciary\ChallengeController::class, 'index'])
        ->name('judiciary.challenges.index');
    Route::get('/constitutional-challenges/{challenge}', [\App\Http\Controllers\Judiciary\ChallengeController::class, 'show'])
        ->whereUuid('challenge')->name('judiciary.challenges.show');
    Route::post('/constitutional-challenges', [\App\Http\Controllers\Judiciary\ChallengeController::class, 'file'])
        ->name('judiciary.challenges.file');                                      // F-IND-016
    // IO-3 — the four outcome doors (operator ruling 2026-09-13). Each enabled
    // only in its lawful state; the engine is the 422 boundary, never the door.
    Route::post('/constitutional-challenges/{challenge}/finding', [\App\Http\Controllers\Judiciary\ChallengeController::class, 'finding'])
        ->whereUuid('challenge')->name('judiciary.challenges.finding');           // F-JDG-004
    Route::post('/constitutional-challenges/{challenge}/remedy-recommendation', [\App\Http\Controllers\Judiciary\ChallengeController::class, 'recommend'])
        ->whereUuid('challenge')->name('judiciary.challenges.remedy-recommendation'); // F-JDG-005
    Route::post('/constitutional-challenges/{challenge}/override', [\App\Http\Controllers\Judiciary\ChallengeController::class, 'override'])
        ->whereUuid('challenge')->name('judiciary.challenges.override');          // F-LEG-035
    Route::post('/constitutional-challenges/{challenge}/remedy', [\App\Http\Controllers\Judiciary\ChallengeController::class, 'remedy'])
        ->whereUuid('challenge')->name('judiciary.challenges.remedy');            // F-JDG-006
});

// WI-5/WI-8 — Civic module: dashboard, record, identity, residency claim
// lifecycle + location pings.
Route::middleware('auth')->prefix('civic')->name('civic.')->group(function () {
    Route::get('', [HomeController::class, 'show'])->name('home');
    Route::get('/record', [MyRecordController::class, 'show'])->name('record');
    Route::post('/record/profile', [MyRecordController::class, 'updateProfile'])->name('record.profile');
    Route::get('/identity', [IdentityVerificationController::class, 'show'])->name('identity');
    Route::post('/identity/request', [IdentityVerificationController::class, 'requestAttestation'])->name('identity.request');
    Route::get('/jurisdictions/search', [ResidencyController::class, 'searchJurisdictions'])->name('jurisdictions.search');
    Route::get('/residency', [ResidencyController::class, 'show'])->name('residency');
    // Point-first declare preview: smallest containing jurisdiction + chain.
    Route::post('/residency/locate', [ResidencyController::class, 'locate'])->name('residency.locate');
    Route::post('/residency/address', [ResidencyController::class, 'address'])->middleware('throttle:10,1,residency-address')->name('residency.address');
    Route::post('/residency/declare', [ResidencyController::class, 'declare'])->name('residency.declare');
    Route::post('/residency/confirm', [ResidencyController::class, 'confirm'])->name('residency.confirm');
    Route::post('/residency/redeclare', [ResidencyController::class, 'redeclare'])->name('residency.redeclare');
    // Work row W-1069: a verified resident vouches for a person who claims a home in the same place (F-IND-031), and takes the vouch back (F-IND-032).
    Route::post('/residency/vouch', [ResidencyController::class, 'vouch'])->middleware('throttle:30,1,residency-vouch')->name('residency.vouch');
    Route::post('/residency/vouch/withdraw', [ResidencyController::class, 'withdrawVouch'])->middleware('throttle:30,1,residency-vouch')->name('residency.vouch.withdraw');
    Route::post('/pings', [PingController::class, 'store'])->name('pings.store');

    // G-ID (Phase G) — the person manages their own device signing keys and mints
    // the short-lived attestation a client attaches to a forwarded write. Acts on
    // the authenticated user only.
    Route::post('/actor/devices', [\App\Http\Controllers\Identity\ActorIdentityController::class, 'enrollDevice'])->name('actor.devices.enroll');
    Route::post('/actor/attestations', [\App\Http\Controllers\Identity\ActorIdentityController::class, 'issueAttestation'])->name('actor.attestations.issue');

    // Phase K-1 — the public square + halls (the civic record plane). Posting (F-SOC-001) is OPEN to
    // any player (Art. I — corrected 2026-06-27); filing testimony (F-SOC-002) stays residency-gated
    // (a governance seal). There is NO removal route — the square is uncensorable; carve-out removals
    // are the judicial F-SOC-003 path elsewhere.
    Route::get('/square', [\App\Http\Controllers\Civic\PublicSquareController::class, 'index'])->name('square');
    Route::post('/square', [\App\Http\Controllers\Civic\PublicSquareController::class, 'store'])->name('square.store');
    Route::get('/halls', [\App\Http\Controllers\Civic\HallsController::class, 'index'])->name('halls');
    Route::post('/halls', [\App\Http\Controllers\Civic\HallsController::class, 'store'])->name('halls.store');
    Route::post('/halls/testimony', [\App\Http\Controllers\Civic\HallsController::class, 'fileTestimony'])->name('halls.testimony');

    // Phase K-3 (K3-L) — the embedded LIVE commons over the Matrix mesh (Plane B). Reads are
    // appservice-backed + degrade to empty when the homeserver is down; posting is OPEN to any player
    // (room-scoped to the jurisdiction's square/halls), testimony stays residency-gated — same rule as
    // the Plane-A views (corrected 2026-06-27).
    Route::get('/commons/square', [\App\Http\Controllers\Civic\MatrixCommonsController::class, 'square'])->name('commons.square')->withoutMiddleware('auth');
    Route::get('/commons/halls', [\App\Http\Controllers\Civic\MatrixCommonsController::class, 'halls'])->name('commons.halls')->withoutMiddleware('auth');
    Route::post('/commons/post', [\App\Http\Controllers\Civic\MatrixCommonsController::class, 'post'])->name('commons.post');
    Route::post('/commons/testimony', [\App\Http\Controllers\Civic\MatrixCommonsController::class, 'fileTestimony'])->name('commons.testimony');

    // Phase K-3 (K3-K) — server-side in-conversation translation. The TranslationGate PRIVACY RAIL is
    // enforced here regardless of client: a private room is never cloud-translated (fail-closed).
    Route::post('/matrix/translate', \App\Http\Controllers\Matrix\MatrixTranslationController::class)->name('matrix.translate');

    // Phase K-3 (K3-J) — request a LiveKit (Element Call) join token for the OPEN public commons. Any
    // player may join (Art. I — corrected 2026-06-27); the gate fails closed unless the room is the
    // jurisdiction's square/halls. The token is room-scoped, short-lived, pseudonymous, appservice-signed.
    Route::post('/matrix/call-token', \App\Http\Controllers\Matrix\CallTokenController::class)->name('matrix.call-token');

    // Private rooms (groups / DMs) — the "Art. I private half". A player owns a room + invites friends;
    // MEMBER-gated (never residency), off the civic plane (no testimony, no public record). The call token
    // is the private counterpart to /civic/matrix/call-token — gated on membership, minted locally.
    Route::get('/rooms', [\App\Http\Controllers\Civic\PrivateRoomController::class, 'index'])->name('rooms.index');
    Route::post('/rooms', [\App\Http\Controllers\Civic\PrivateRoomController::class, 'store'])->name('rooms.store');
    Route::get('/rooms/new', [\App\Http\Controllers\Civic\PrivateRoomController::class, 'create'])->name('rooms.create');
    // W-0579: the rooms of the person as data. The Messages page (/messages) shows them; GET /civic/rooms redirects there.
    Route::get('/rooms/list', [\App\Http\Controllers\Civic\PrivateRoomController::class, 'list'])->middleware('throttle:60,1,prm-list')->name('rooms.list');
    // Work row W-0545: the person's own personal room. It is made on the first open. "mine" is no short code (a code has 8 to 10 marks).
    Route::get('/rooms/mine', [\App\Http\Controllers\Civic\PrivateRoomController::class, 'mine'])->middleware('throttle:30,1,personal-room')->name('rooms.mine');
    Route::get('/rooms/{space}', [\App\Http\Controllers\Civic\PrivateRoomController::class, 'show'])
        // Lane qr-short-links (W-0698): the short code or the old long id opens the page. The member gate stays in the controller.
        ->where('space', \App\Support\ShortLinks::ROUTE_PATTERN)->middleware(\App\Http\Middleware\ShortLinkAddress::class.':room,space')->name('rooms.show');
    Route::post('/rooms/{space}/post', [\App\Http\Controllers\Civic\PrivateRoomController::class, 'post'])
        ->whereUuid('space')->name('rooms.post');
    Route::post('/rooms/{space}/leave', [\App\Http\Controllers\Civic\PrivateRoomController::class, 'leave'])
        ->whereUuid('space')->name('rooms.leave');
    // W-0504: an admin of the room sets who reads the earlier messages and who the admins are.
    Route::post('/rooms/{space}/rules', [\App\Http\Controllers\Civic\PrivateRoomController::class, 'rules'])
        ->whereUuid('space')->middleware('throttle:30,1,room-rules')->name('rooms.rules');
    // W-1113: the assistants of a private room. Members read the terms and answer them; an admin adds and removes.
    Route::controller(\App\Http\Controllers\Civic\RoomAssistantsController::class)->prefix('/rooms/{space}/assistants')->whereUuid(['space', 'seat'])
        ->middleware('throttle:60,1,room-assistants')->name('rooms.assistants.')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::post('/rule', 'rule')->name('rule');
            Route::patch('/{seat}', 'update')->name('update');
            Route::post('/{seat}/answer', 'answer')->name('answer');
            Route::delete('/{seat}', 'destroy')->name('destroy');
        });
    Route::post('/matrix/private-call-token', \App\Http\Controllers\Matrix\PrivateCallTokenController::class)
        ->name('matrix.private-call-token');

    // Phase 5 — foci AV reach. The MIXED-ENVIRONMENT voice endpoint: resolve where voice is served (local
    // SFU, else a capable peer reached via an attested envelope), and return {token, sfu_url} to dial. The
    // commons is OPEN (coarse gate); the client supplies its device-signed proof. Degrades to no-voice when
    // nothing reachable hosts an SFU.
    Route::post('/matrix/voice-reach', \App\Http\Controllers\Matrix\VoiceReachController::class)->name('matrix.voice-reach');
});

// mockups-v3-wiring Phase 3c — the journeys engine: guided learn-by-doing
// arcs with durable per-user completion + profile medals. Reading is public;
// personal progress writes require auth and validate config/cga/journeys.php in
// JourneyService (planned journeys reject; completed journeys freeze).
Route::get('/journeys', [\App\Http\Controllers\Civic\JourneysController::class, 'index'])
    ->name('journeys.index');
Route::get('/journeys/{id}', [\App\Http\Controllers\Civic\JourneysController::class, 'show'])
    ->where('id', '[a-z0-9\-]+')->name('journeys.show');
Route::middleware('auth')->group(function () {
    Route::post('/journeys/{id}/steps', [\App\Http\Controllers\Civic\JourneysController::class, 'step'])
        ->where('id', '[a-z0-9\-]+')->name('journeys.step');
    Route::delete('/journeys/{id}/steps', [\App\Http\Controllers\Civic\JourneysController::class, 'unstep'])
        ->where('id', '[a-z0-9\-]+')->name('journeys.unstep');
});

// WI-8 — System of record: read-only audit-chain viewer (auth — the chain
// is the shared public record of the instance) + operator-triggered verify.
Route::middleware('auth')->prefix('system')->name('system.')->group(function () {
    Route::get('/audit-chain', [AuditChainController::class, 'show'])->name('audit-chain');
    Route::post('/audit-chain/verify', [AuditChainController::class, 'verify'])->name('audit-chain.verify');
    Route::post('/audit-chain/reconcile', [AuditChainController::class, 'reconcile'])->name('audit-chain.reconcile'); // UI twin of audit:reconcile
    // mockups-v3-wiring Phase 2 — read-only registry/ledger pages over
    // EXISTING services (design contracts: mockups/v3/shared/clocks.html,
    // mockups/v3/system/amendments.html). Zero actions by design.
    Route::get('/clocks', [\App\Http\Controllers\System\ClocksController::class, 'show'])
        ->name('clocks')->withoutMiddleware('auth'); // public read (RULED §10-8) — the clock is a public record
    Route::get('/amendments', [\App\Http\Controllers\System\AmendmentsController::class, 'show'])->name('amendments');
    // Static contract pages (design contracts: mockups/v3/shared/accessibility.html,
    // shared/constitutional-questions.html). Public read (withoutMiddleware) — the footer
    // Accessibility link and every `· as implemented` citation can render before a session
    // exists, so these honest public documents must be reachable without one. Surface ids are
    // `shared/…` (matching the authored Learn copy + the mockup CGA_PAGE ids); the routes live
    // under /system with the other read-only ledger pages.
    Route::get('/accessibility', [\App\Http\Controllers\System\AccessibilityController::class, 'show'])
        ->name('accessibility')->withoutMiddleware('auth');
    Route::get('/constitutional-questions', [\App\Http\Controllers\System\ConstitutionalQuestionsController::class, 'show'])
        ->name('constitutional-questions')->withoutMiddleware('auth');
    // Phase N (lane 5) — translation status board. Read-only; the numbers are
    // the coverage artifact scripts/i18n/check.mjs writes, never a second
    // computation that could disagree with the gate.
    Route::get('/translations', [\App\Http\Controllers\System\TranslationCoverageController::class, 'show'])->name('translations');
    // Live run deck — polled every 2s while a translation run is in flight,
    // the same contract Step-3's district mapper uses. Halt/resume are
    // operator-only (enforced in the controller): they stop real work.
    Route::get('/translations/progress', [\App\Http\Controllers\System\TranslationCoverageController::class, 'progress'])->name('translations.progress');
    Route::post('/translations/halt', [\App\Http\Controllers\System\TranslationCoverageController::class, 'halt'])->name('translations.halt');
    Route::post('/translations/resume', [\App\Http\Controllers\System\TranslationCoverageController::class, 'resume'])->name('translations.resume');
    // The human half — where a person reads a machine draft and rules on it.
    // Verification is gated to READERS of the language (enforced in the
    // controller), because someone who cannot read it cannot confirm it.
    Route::get('/translations/review/{locale}', [\App\Http\Controllers\System\TranslationReviewController::class, 'show'])->name('translations.review');
    Route::post('/translations/review/{locale}', [\App\Http\Controllers\System\TranslationReviewController::class, 'store'])->name('translations.review.store');

    // W-0446 — language packages (operator ruling 2026-09-15). Export a target
    // locale's outstanding strings as a zip, import a translated package back,
    // request a language nobody has opened yet. Every action and the download
    // are operator-only (enforced in the controller, the halt/resume gate); the
    // scripts run only in the queued jobs, never in the web request.
    Route::get('/translations/packages', [\App\Http\Controllers\System\TranslationPackageController::class, 'status'])->name('translations.packages');
    Route::post('/translations/packages/export', [\App\Http\Controllers\System\TranslationPackageController::class, 'export'])->name('translations.packages.export');
    Route::post('/translations/packages/import', [\App\Http\Controllers\System\TranslationPackageController::class, 'import'])->name('translations.packages.import');
    Route::post('/translations/packages/{run}/confirm', [\App\Http\Controllers\System\TranslationPackageController::class, 'confirm'])->name('translations.packages.confirm');
    // The escape hatch (2026-09-15): a failed or stale run is retried or discarded, never left stuck.
    Route::post('/translations/packages/{run}/retry', [\App\Http\Controllers\System\TranslationPackageController::class, 'retry'])->name('translations.packages.retry');
    Route::post('/translations/packages/{run}/discard', [\App\Http\Controllers\System\TranslationPackageController::class, 'discard'])->name('translations.packages.discard');
    Route::get('/translations/packages/{run}/{locale}/download', [\App\Http\Controllers\System\TranslationPackageController::class, 'download'])->name('translations.packages.download');
    Route::post('/translations/languages/request', [\App\Http\Controllers\System\TranslationPackageController::class, 'requestLanguage'])->name('translations.languages.request');
});

// mockups-v3-wiring Phase 1 — /support/report intake. Anyone may SEE the form
// (public read); FILING is attributed, so the POST stays auth-gated. The intake
// routes a request — it removes nothing (carve-out removals are the judicial
// F-SOC-003 path).
Route::middleware('auth')->group(function () {
    Route::get('/support/report', [\App\Http\Controllers\Support\SupportReportController::class, 'create'])
        ->name('support.report')->withoutMiddleware('auth'); // public read
    Route::post('/support/report', [\App\Http\Controllers\Support\SupportReportController::class, 'store'])
        ->name('support.report.store');
    // Lifecycle (ruling §10 item 7) — the read/triage door. Auth-gated; the
    // controller further scopes each view to the report's own reporter or an
    // operator (triage is operator-only). No withoutMiddleware here.
    Route::get('/support/tickets', [\App\Http\Controllers\Support\SupportReportController::class, 'index'])
        ->name('support.tickets');
    Route::get('/support/ticket/{ref}', [\App\Http\Controllers\Support\SupportReportController::class, 'show'])
        ->name('support.ticket');
    Route::post('/support/ticket/{ref}', [\App\Http\Controllers\Support\SupportReportController::class, 'update'])
        ->name('support.ticket.update');
});

// WI-4 — dev tooling: impersonation + ping simulator. Registered ONLY in
// the local environment; DevToolsEnabled additionally 404s at runtime when
// config('cga.impersonation') is off (instant toggle, and testable —
// boot-time registration can't be flipped inside a test). It runs BEFORE
// 'auth' so disabled tooling is indistinguishable from a missing route.
if (app()->environment('local') && config('cga.impersonation', true)) {
    Route::middleware([DevToolsEnabled::class, 'auth'])->prefix('dev')->name('dev.')->group(function () {
        Route::get('/users', [ImpersonationController::class, 'index'])->name('users');
        Route::post('/impersonate/stop', [ImpersonationController::class, 'stop'])->name('impersonate.stop');
        Route::post('/impersonate/{user}', [ImpersonationController::class, 'start'])->name('impersonate');
        Route::post('/pings/simulate', [PingController::class, 'simulate'])->name('pings.simulate');
        // UI twin of jurisdiction:activate — dev-gated exactly like the command's --force bootstrap.
        Route::post('/jurisdictions/{jurisdiction}/activate', [\App\Http\Controllers\Dev\JurisdictionActivateController::class, 'activate'])
            ->name('jurisdictions.activate');

        // ── Playtest time controls (P1, P2) ──────────────────────────────
        // A SECOND gate on top of DevToolsEnabled: impersonation READS the
        // world from someone else's seat, these WRITE constitutional deadlines
        // and fire real acts. DevTimeControlsEnabled derives from the founding
        // choice (RULED 2026-07-28 §10 item 4: a Demo-founded world gets the
        // clocks, no env key) and refuses when connected to any NON-demo node
        // — a node real nodes trust must never be able to time-travel; a mesh
        // made only of declared demo instances may.
        Route::middleware([DevTimeControlsEnabled::class])->prefix('clock')->name('clock.')->group(function () {
            // Dry run by default; ?apply=1 is the deliberate second step. On a
            // coordinator/solo node ?apply publishes the mesh record followers
            // replay; on a follower it is refused (422) with the coordinator
            // named — the plan still returns so the UI shows it (DEMO_MESH §3).
            Route::post('/advance', [\App\Http\Controllers\Dev\DevClockController::class, 'advance'])->name('advance');
            Route::post('/fire/{timer}', [\App\Http\Controllers\Dev\DevClockController::class, 'fire'])->name('fire');
            // Demo-mesh time coordinator designation + §4 skew tolerance — the UI
            // twin of dev:mesh-time. Same gate; only answers on a demo node.
            Route::post('/coordinator', [\App\Http\Controllers\Dev\DevClockController::class, 'coordinator'])->name('coordinator');
        });
        // The Demo flyout's one state read (D2/D3): may the playtest controls
        // run (the refusal sentence VERBATIM when not — the server is the
        // truth, the UI never second-guesses it), the soonest armed timers,
        // and the open chamber votes a bloc cast could ballot. Deliberately
        // OUTSIDE DevTimeControlsEnabled: this route only READS, and it must
        // answer precisely when the controls refuse or the UI could never
        // show why. The lists are withheld until the gate opens.
        Route::get('/playtest/state', \App\Http\Controllers\Dev\PlaytestStateController::class)->name('playtest.state');
        // D5 — the scenario panel's poll: what presets CAN run, what IS
        // running, each run's live tail. Same read-only posture as
        // playtest/state (answers when the gate refuses, carrying the
        // refusal sentence; lists withheld until it opens).
        Route::get('/scenario/state', [\App\Http\Controllers\Dev\ScenarioController::class, 'state'])->name('scenario.state');
        // Dev residency bypass: declare → simulated pings → verify, all
        // through the real engine, in one request (dev-only relocation).
        Route::post('/residency/grant', [ResidencyGrantController::class, 'grant'])->name('residency.grant');
        // FE-B1 — fixture-first harness: every Electoral component in every state.
        Route::get('/electoral-kit', [ElectoralKitController::class, 'show'])->name('electoral-kit');
        // FE-C1 — fixture-first harness: every Phase C legislature component.
        Route::get('/legislature-kit', [LegislatureKitController::class, 'show'])->name('legislature-kit');
        // FE-D1 — fixture-first harness: every Phase D executive/orgs component.
        Route::get('/executive-kit', [ExecutiveOrgKitController::class, 'show'])->name('executive-kit');
        // FE-E1 — fixture-first harness: every Phase E judiciary component.
        Route::get('/judiciary-kit', [JudiciaryKitController::class, 'show'])->name('judiciary-kit');
        // Phase 5 — one-click R-08 for districting walkthroughs: seat/unseat
        // the CURRENT user on the active election board of a legislature's
        // jurisdiction (the posture the now-auth-gated draw commits require).
        Route::post('/board/seat', [\App\Http\Controllers\Dev\BoardSeatController::class, 'seat'])->name('board.seat');
        Route::post('/board/unseat', [\App\Http\Controllers\Dev\BoardSeatController::class, 'unseat'])->name('board.unseat');
    });

    // Dev login-as: a passwordless web session for any user — the
    // operator-driven persona switch for live walkthroughs (the chamber
    // needs many distinct members). Reachable WITHOUT a prior session (no
    // 'auth' gate) so it can establish the first one; still local-only +
    // DevToolsEnabled-gated like the rest of the dev tooling.
    Route::middleware(DevToolsEnabled::class)->prefix('dev')->name('dev.')->group(function () {
        Route::post('/login-as', \App\Http\Controllers\Dev\LoginAsController::class)->name('login-as');
    });

    // P4 — playtest chamber cast (DEV_TIME_AND_ROLE_CONTROLS.md §P4).
    // Walking "a bill becomes law" by hand is 58 persona switches; this gives
    // that journey a door. It files ballots as real seated members through the
    // real engine and NEVER touches a tally or an outcome — if a vote fails,
    // it fails. Its own gate (DevTimeControlsEnabled) rides the founding
    // choice (RULED 2026-07-28 §10 item 4) and refuses when connected to any
    // NON-demo node, because Full Faith & Credit means a peer takes this
    // node's records on trust rather than re-deriving them.
    Route::middleware([DevTimeControlsEnabled::class, 'auth'])->prefix('dev')->name('dev.')->group(function () {
        Route::post('/chamber/cast', \App\Http\Controllers\Dev\ChamberCastController::class)->name('chamber.cast');
        // D4 — assume a resident/role of a place: find → (maybe dev-relocate)
        // → become, one composed act. The strong gate because the relocation
        // half writes residency records on demand; the service never creates
        // users and never seats anyone — a refusal is an answer.
        Route::post('/assume', \App\Http\Controllers\Dev\AssumeController::class)->name('assume');
        // D5 — queue one scenario preset (ruling 10). The button IS the
        // terminal command: the job shells the real seeder, which carries
        // GuardsSyntheticData like every demo command. One run at a time.
        Route::post('/scenario/{preset}', [\App\Http\Controllers\Dev\ScenarioController::class, 'queue'])->name('scenario.queue');
    });
}

// ── W-0666 (operator order 2026-12-23): ONE sign-in. The auth:operator guard has no sign-in of
// its own: it reads the person signed in at /login and that person's node-operator permission
// (App\Auth\NodeOperatorGuard). A guest goes to /login; a signed-in person without the permission
// gets 403 (bootstrap/app.php). The old address /operator/login asks for nothing: it sends a guest
// to /login and a signed-in person to the operator pages.
// Below: the host adoption console actions (mint/approve invite keys in the browser).
Route::get('/operator/login', [\App\Http\Controllers\Auth\OperatorSessionController::class, 'create'])->name('operator.login');
Route::middleware('auth:operator')->group(function () {

    // Operator Operations console (Phase 2) — instant-tier knob edits (operator-gated).
    // Overrides overlay onto config and apply on the next request — no restart.
    Route::post('/operator/operations/tuning', [\App\Http\Controllers\Operator\OperatorConsoleController::class, 'setTuning'])
        ->name('operator.operations.tuning');
    Route::post('/operator/operations/tuning/reset', [\App\Http\Controllers\Operator\OperatorConsoleController::class, 'resetTuning'])
        ->name('operator.operations.tuning.reset');
    // The instance class act (operator ruling 2026-09-17): production <-> scale_demo,
    // recorded on the audit log. Operator-only in the handler.
    // W-0490 - which node kits this box runs, and the scope of each (audited).
    Route::post('/operator/node', [\App\Http\Controllers\Operator\NodeProfileController::class, 'save'])
        ->name('operator.node.save');
    Route::post('/operator/operations/instance-class', [\App\Http\Controllers\Operator\OperatorConsoleController::class, 'setInstanceClass'])
        ->name('operator.operations.instance-class');

    // Operator Operations console (Phase 3) — restart-tier host-apply (LiveKit ICE
    // networking). The POST stages a desired-state control file; the host supervisor
    // applies it + recreates the container; the GET polls the apply lifecycle.
    Route::post('/operator/operations/apply', [\App\Http\Controllers\Operator\OperatorConsoleController::class, 'applyInfra'])
        ->name('operator.operations.apply');
    Route::get('/operator/operations/apply-status', [\App\Http\Controllers\Operator\OperatorConsoleController::class, 'applyStatus'])
        ->name('operator.operations.apply-status');

    Route::post('/federation/host/keys', [\App\Http\Controllers\Federation\FederationHostController::class, 'mintKey'])
        ->name('federation.host.keys.mint');
    Route::post('/federation/host/keys/revoke', [\App\Http\Controllers\Federation\FederationHostController::class, 'revokeKey'])
        ->name('federation.host.keys.revoke');
    Route::post('/federation/host/requests/{id}/approve', [\App\Http\Controllers\Federation\FederationHostController::class, 'approveRequest'])
        ->name('federation.host.requests.approve');
    Route::post('/federation/host/requests/{id}/reject', [\App\Http\Controllers\Federation\FederationHostController::class, 'rejectRequest'])
        ->name('federation.host.requests.reject');
    Route::post('/federation/host/rw/{id}/deny', [\App\Http\Controllers\Federation\FederationHostController::class, 'denyReadWrite'])
        ->name('federation.host.rw.deny');

    // G3c — MIRROR side: petition the host for read-write authority (the GUI
    // front door to the governed Art. V §7 flip). Operator-grade; grants nothing.
    Route::post('/federation/cluster/request-read-write', [\App\Http\Controllers\Federation\FederationConsoleController::class, 'requestReadWrite'])
        ->name('federation.cluster.rw-request');

    // G8b — the operator's two-way mesh setup + verification actions (the GUI front doors
    // to federation:peer:discover / :handshake + mesh:doctor). Operator-grade.
    Route::post('/federation/mesh/discover', [\App\Http\Controllers\Federation\FederationConsoleController::class, 'discoverPeer'])
        ->name('federation.mesh.discover');
    Route::post('/federation/mesh/handshake', [\App\Http\Controllers\Federation\FederationConsoleController::class, 'handshakePeer'])
        ->name('federation.mesh.handshake');
    Route::post('/federation/mesh/probe', [\App\Http\Controllers\Federation\FederationConsoleController::class, 'probePeer'])
        ->name('federation.mesh.probe');

    // Mesh Roles ★15 — the capability lifecycle controls (the GUI front doors to mesh:role +
    // transport:register). Operator-grade; a governed channel still routes through the dual-meter consent.
    Route::post('/federation/roles/establish', [\App\Http\Controllers\Federation\FederationConsoleController::class, 'establishChannel'])
        ->name('federation.roles.establish');
    Route::post('/federation/roles/request', [\App\Http\Controllers\Federation\FederationConsoleController::class, 'requestChannel'])
        ->name('federation.roles.request');
    Route::post('/federation/roles/approve', [\App\Http\Controllers\Federation\FederationConsoleController::class, 'approveChannel'])
        ->name('federation.roles.approve');
    Route::post('/federation/roles/revoke', [\App\Http\Controllers\Federation\FederationConsoleController::class, 'revokeChannel'])
        ->name('federation.roles.revoke');
    Route::post('/federation/transports/register', [\App\Http\Controllers\Federation\FederationConsoleController::class, 'registerTransport'])
        ->name('federation.transports.register');
    Route::post('/federation/transports/disable', [\App\Http\Controllers\Federation\FederationConsoleController::class, 'disableTransport'])
        ->name('federation.transports.disable');

    // Mesh Roles — broker credential input (the operator drops the Cloudflare token for a domain into the
    // local, encrypted, never-federated store). Write-only: the token is never read back to the UI.
    Route::post('/federation/broker/credentials', [\App\Http\Controllers\Federation\FederationConsoleController::class, 'setBrokerCredential'])
        ->name('federation.broker.credentials.set');
    Route::post('/federation/broker/credentials/forget', [\App\Http\Controllers\Federation\FederationConsoleController::class, 'forgetBrokerCredential'])
        ->name('federation.broker.credentials.forget');
    // W-0498, W-0824: the owner sets the certificate service of the box (none, test or real; contact address; challenge zone).
    Route::post('/operator/dns/certificate-service', [\App\Http\Controllers\Operator\DnsConsoleController::class, 'saveService'])
        ->middleware('throttle:20,1,jv-dns-service')->name('operator.dns.service');

    // G-OP / G3c — Flow B: link THIS operator account to an existing mesh identity
    // by device-possession proof (the proof string targets POST /operator/link).
    Route::post('/operator/link', [\App\Http\Controllers\Federation\OperatorLinkController::class, 'link'])
        ->name('operator.link');
});

// ── mockups-v3-wiring Phase 4 — the operator/* console suite (PHASE_4_DESIGN_peerage.md
// §3.1) + the traveling-write receipt (§4). READS gate like /operator/operations: the
// page shell is reachable by any authenticated user, the operator data block is built
// only when the operator guard answers (W-0666: the signed-in person holds the node operator
// permission; anyone else reads who gives it). The role-lifecycle
// ACTIONS ride auth:operator, wrapping the mesh:role CLI verbs one-for-one. The G3c
// read-write petition ladder is NOT presented here (design flag 1 — /federation keeps it).
Route::middleware('auth')->group(function () {
    Route::get('/operator', [\App\Http\Controllers\Operator\MeshConsoleController::class, 'home'])
        ->name('operator.home');
    Route::get('/operator/console', [\App\Http\Controllers\Operator\MeshConsoleController::class, 'console'])
        ->name('operator.console');
    Route::get('/operator/node', [\App\Http\Controllers\Operator\NodeProfileController::class, 'show'])
        ->name('operator.node');
    Route::get('/operator/roles', [\App\Http\Controllers\Operator\MeshConsoleController::class, 'roles'])
        ->name('operator.roles');
    Route::get('/operator/mesh', [\App\Http\Controllers\Operator\MeshConsoleController::class, 'mesh'])
        ->name('operator.mesh');
    Route::get('/operator/identity', [\App\Http\Controllers\Operator\MeshConsoleController::class, 'identity'])
        ->name('operator.identity');
    Route::get('/operator/versioning', [\App\Http\Controllers\Operator\MeshConsoleController::class, 'versioning'])
        ->name('operator.versioning');
    // Wave 2 (lane 2) — the two missing operator pages, same citizen-shell +
    // operator-data-block pattern as the rest of the suite.
    Route::get('/operator/dns', [\App\Http\Controllers\Operator\DnsConsoleController::class, 'dns'])
        ->name('operator.dns');
    Route::get('/operator/moderation', [\App\Http\Controllers\Operator\ModerationConsoleController::class, 'moderation'])
        ->name('operator.moderation');

    // The traveling-write receipt: poll the ForwardedWrite outcome for a write YOU
    // filed (own-writes only, determined through the sealed audit row; else 404).
    Route::get('/api/federation/write-status/{origin}/{key}', \App\Http\Controllers\Federation\WriteStatusController::class)
        ->whereUuid('origin')->where('key', '[A-Za-z0-9_\-]{1,128}')
        ->name('federation.write-status');
});

// Phase 4 — the qualify → request → approve → join lifecycle over the wall the
// /operator/operations POSTs use (auth:operator; thin wrappers over the services).
Route::middleware('auth:operator')->group(function () {
    Route::post('/operator/roles/qualify', [\App\Http\Controllers\Operator\MeshRolesController::class, 'qualify'])
        ->name('operator.roles.qualify');
    Route::post('/operator/roles/request', [\App\Http\Controllers\Operator\MeshRolesController::class, 'request'])
        ->name('operator.roles.request');
    Route::post('/operator/roles/approve', [\App\Http\Controllers\Operator\MeshRolesController::class, 'approve'])
        ->name('operator.roles.approve');
    Route::post('/operator/roles/revoke', [\App\Http\Controllers\Operator\MeshRolesController::class, 'revoke'])
        ->name('operator.roles.revoke');
});

// ── Phase O — the simulated-world DRIVE controls (operator plane). The
// /simworld console is public-read (Art. II §2 — a citizen may watch the
// machinery); DRIVING a run is not. Start / halt / resume ride auth:operator and
// each calls SimRunControl, where the synthetic-data guard, the single-run law
// and the audit mark live ONCE — so this door and the sim:halt / sim:resume CLI
// verbs carry the identical guards (parity of capability, guards travel with the
// pair). Halt/resume are instant flag writes the pump already honours; start
// queues the real sim:start command so enumeration never blocks the request.
Route::middleware('auth:operator')->group(function () {
    Route::post('/api/simworld/repair', [\App\Http\Controllers\Demo\SimConsoleController::class, 'repair']);
    Route::get('/api/simworld/repair/{run}', [\App\Http\Controllers\Demo\SimConsoleController::class, 'repairReport']);
    Route::post('/api/simworld/start', [\App\Http\Controllers\Demo\SimConsoleController::class, 'start'])
        ->name('api.simworld.start');
    Route::post('/api/simworld/halt', [\App\Http\Controllers\Demo\SimConsoleController::class, 'halt'])
        ->name('api.simworld.halt');
    Route::post('/api/simworld/resume', [\App\Http\Controllers\Demo\SimConsoleController::class, 'resume'])
        ->name('api.simworld.resume');
});

// ── Geodata repair plane (setup-time acceptance gate) ───────────────────────────────────
// Flags come from the detector sweep (geodata:scan / GeodataScanJob); repairs are the
// operator's remediation actions on the Jurisdiction Viewer's flag queue. Reads follow
// the step-2 review endpoints' public posture (read-only, setup-window surface); every
// MUTATING endpoint rides the setup-tool idiom — auth middleware here + the is_operator
// check inside the controller (same as saveGameMode). The repair WINDOW itself (setup
// incomplete + map data not yet accepted) is enforced in GeodataRemediationService, so
// none of these routes needs window logic of its own.
// B4 background-job monitor feed (operator ruling 2026-08-29): public read —
// government is public; the floating widget polls this for honest bars.
Route::get('/api/background-jobs', [\App\Http\Controllers\BackgroundJobsController::class, 'active'])
    ->name('api.background-jobs');
Route::get('/api/geodata/flags', [\App\Http\Controllers\GeodataRepairController::class, 'flags'])
    ->name('api.geodata.flags');
Route::get('/api/geodata/scan/status', [\App\Http\Controllers\GeodataRepairController::class, 'scanStatus'])
    ->name('api.geodata.scan.status');
Route::get('/api/geodata/repairs', [\App\Http\Controllers\GeodataRepairController::class, 'repairs'])
    ->name('api.geodata.repairs');
Route::middleware('auth')->group(function () {
    Route::post('/api/geodata/scan', [\App\Http\Controllers\GeodataRepairController::class, 'scan'])
        ->name('api.geodata.scan');
    Route::post('/api/geodata/flags/{flag}/accept', [\App\Http\Controllers\GeodataRepairController::class, 'acceptFlag'])
        ->whereUuid('flag')
        ->name('api.geodata.flags.accept');
    Route::post('/api/geodata/repairs/reparent', [\App\Http\Controllers\GeodataRepairController::class, 'reparent'])
        ->name('api.geodata.repairs.reparent');
    Route::post('/api/geodata/repairs/synthesize-anchor', [\App\Http\Controllers\GeodataRepairController::class, 'synthesizeAnchor'])
        ->name('api.geodata.repairs.synthesize-anchor');
    Route::post('/api/geodata/repairs/merge-chain', [\App\Http\Controllers\GeodataRepairController::class, 'mergeChain'])
        ->name('api.geodata.repairs.merge-chain');
    Route::post('/api/geodata/repairs/prune', [\App\Http\Controllers\GeodataRepairController::class, 'prune'])
        ->name('api.geodata.repairs.prune');
    Route::post('/api/geodata/repairs/recompute-population', [\App\Http\Controllers\GeodataRepairController::class, 'recomputePopulation'])
        ->name('api.geodata.repairs.recompute-population');
    Route::post('/api/geodata/repairs/{repair}/revert', [\App\Http\Controllers\GeodataRepairController::class, 'revert'])
        ->whereUuid('repair')
        ->name('api.geodata.repairs.revert');
});
// Reopen the map-acceptance gate: clears map_accepted_at so the repair window reopens.
// Operator-gated in the controller (like accept-maps and the repair POSTs — both flip
// the repair-window gate); additionally 403s once setup is complete (after that the
// gate is locked for good).
Route::post('/api/jurisdictions/reopen-maps', [JurisdictionController::class, 'reopenMaps'])
    ->middleware('auth')->name('jurisdictions.reopen-maps'); // sec-rails: auth added
// ── End geodata repair plane ─────────────────────────────────────────────────────────────

// Lane light-install (W-0722): the page of the dormant community part on a light install. Anyone signed in reads it.
Route::get('/node/community-dormant', [\App\Http\Controllers\Node\LightInstallController::class, 'community'])->middleware('auth')->name('node.community-dormant');

// Lane home-shares (W-0729, W-0723): the home folders page (share password, addresses, household share rules, own folder files) and the sync of calendar and tasks with another node of the same person (allow, run, choose on a card).
Route::middleware('auth')->group(function () {
    $hsf = \App\Http\Controllers\Personal\FolderSharesController::class;
    Route::get('/settings/folders', [$hsf, 'page'])->name('settings.folders');
    Route::get('/settings/folders/data', [$hsf, 'data'])->middleware('throttle:60,1,jv-hsh-folders-data')->name('settings.folders.data');
    Route::post('/settings/folders/password', [$hsf, 'make'])->middleware('throttle:10,1,jv-hsh-folders-make')->name('settings.folders.password');
    Route::delete('/settings/folders/password', [$hsf, 'revoke'])->middleware('throttle:20,1,jv-hsh-folders-revoke')->name('settings.folders.revoke');
    Route::post('/settings/folders/households/{id}', [$hsf, 'household'])->whereUuid('id')->middleware('throttle:20,1,jv-hsh-folders-rules')->name('settings.folders.household');
    Route::get('/settings/folders/file', [$hsf, 'file'])->middleware('throttle:120,1,jv-hsh-folders-file')->name('settings.folders.file');
    $hss = \App\Http\Controllers\Personal\OwnSyncController::class;
    Route::get('/settings/own-sync', [$hss, 'page'])->name('settings.own-sync');
    Route::get('/settings/own-sync/data', [$hss, 'data'])->middleware('throttle:60,1,jv-hsh-sync-data')->name('settings.own-sync.data');
    Route::post('/settings/own-sync/{link}/allow', [$hss, 'allow'])->whereUuid('link')->middleware('throttle:20,1,jv-hsh-sync-allow')->name('settings.own-sync.allow');
    Route::post('/settings/own-sync/{link}/run', [$hss, 'run'])->whereUuid('link')->middleware('throttle:10,1,jv-hsh-sync-run')->name('settings.own-sync.run');
    Route::post('/settings/own-sync/cards/{card}', [$hss, 'choose'])->whereUuid('card')->middleware('throttle:60,1,jv-hsh-sync-choose')->name('settings.own-sync.choose');
});

// Session auth — register / login / logout (WI-3).
// TV kiosk mode: a node's own display signs in through a one-time signed link (see KioskTicketApiController).
Route::get('/kiosk/enter', [\App\Http\Controllers\Auth\KioskEntryController::class, 'enter'])
    ->middleware(['signed', 'throttle:20,1,jv-kiosk-enter'])->name('kiosk.enter');

require __DIR__.'/auth.php';

// Polish lane two: an address no route answers gets the Error page inside the web group, so a
// signed-in person sees it in the frame (MissingPageController; the renderer is in bootstrap/app.php).
Route::fallback(\App\Http\Controllers\MissingPageController::class);
