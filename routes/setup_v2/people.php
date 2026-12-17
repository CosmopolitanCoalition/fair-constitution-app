<?php

use App\Http\Controllers\Personal\HouseholdController;
use App\Services\Invites\OrganizationInvites;
use App\Services\Node\BoxAddress;
use App\Support\CommunityMode;
use App\Support\HomePage;
use App\Support\RegistrationGate;
use App\Support\SetupSteps;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * Setup flow wave V2, lane people (W-0778, W-0789): the later-person flow (design S9).
 * Plain Route:: calls with their own middleware. routes/web.php loads this file in the web group.
 */

// S9.1, S9.8: what the cover page names. The box or community name, the community mode (read
// only) and the registration mode. Public: the cover page is shown before any sign-in.
Route::get('/api/setup/people/cover', function () {
    $row = rescue(fn () => Schema::hasTable('instance_settings') ? DB::table('instance_settings')->whereNull('deleted_at')->first() : null, null, false);
    $scopes = is_string($row->node_scopes ?? null) ? json_decode($row->node_scopes, true) : (array) ($row->node_scopes ?? []);
    $scope = trim((string) ($scopes['community']['scope'] ?? ''));
    $place = null;
    if ($scope !== '') {
        // The community scope names a place by its id or by its words. An id reads the place name.
        $place = Str::isUuid($scope)
            ? rescue(fn () => DB::table('jurisdictions')->where('id', $scope)->value('name'), null, false)
            : $scope;
    }
    // The mode in force: the owner's stored choice (S6.1), else the settings file.
    $registration = RegistrationGate::mode();

    return response()->json([
        'name' => (string) (($row->instance_name ?? null) ?: config('app.name')),
        'place' => $place,
        'mode' => rescue(fn () => CommunityMode::current(), null, false),
        'registration' => in_array($registration, ['open', 'invite', 'closed'], true) ? $registration : 'open',
        'join_url' => '/setup/people/join',
    ]);
})->middleware('throttle:60,1,spp-cover')->name('setup.people.cover');

// S9.8: 'Join' on the cover page. The sign-up that starts here goes to 'Find your home' (S8.4)
// first, when that page exists on this box. Otherwise the sign-up keeps its usual destination.
Route::get('/setup/people/join', function (Request $request) {
    if ($request->user() !== null) {
        return redirect(HomePage::PATH);
    }
    $home = SetupSteps::handler('S8.4');
    if ($home !== null && $home->component() !== '') {
        $request->session()->put('url.intended', '/setup/walk/S8.4');
    }

    return redirect('/register');
})->name('setup.people.join');

// S9.11: the address the QR hand-off card shows ('Continue on another device'). It starts with the
// box address (BoxAddress), never the address the page was opened at when a better one is known.
// The second device has its own session. So the address carries the destination this visitor is
// headed to (through /continue), and the card is not offered for a sign-up the second device
// cannot make: a box that takes no sign-up, or one that takes it by invite only, and a visitor who
// came through an invite link (the link is not shown again, and a one-time link would be used up).
Route::get('/api/setup/people/handoff', function (Request $request) {
    $kind = (string) $request->query('to', 'register');
    $to = ['register' => '/register', 'login' => '/login', 'finish' => HomePage::PATH][$kind] ?? '/register';
    $signUp = $to === '/register';
    if ($signUp) {
        $pending = $request->session()->get('pending_invite');
        if (RegistrationGate::mode() !== 'open' || (is_string($pending) && $pending !== '')) {
            return response()->json(['url' => null, 'note' => null]);
        }
    }
    $intended = $request->session()->get('url.intended');
    // The same-origin rule of /continue: an app path only, never another host.
    $sameOrigin = is_string($intended) && str_starts_with($intended, '/') && ! str_starts_with($intended, '//')
        && ! str_contains($intended, '\\') && ! str_contains($intended, '..')
        && parse_url($intended, PHP_URL_HOST) === null && parse_url($intended, PHP_URL_SCHEME) === null;
    if ($sameOrigin && $to !== HomePage::PATH) {
        $to = '/continue?'.http_build_query(['to' => $intended] + ($signUp ? [] : ['mode' => 'login']));
    }

    return response()->json(['url' => BoxAddress::link($to, $request), 'note' => BoxAddress::note($request)]);
})->middleware('throttle:60,1,spp-handoff')->name('setup.people.handoff');

// The register page asks this after the form came back with an email error, to tell 'this email
// already has an account here' from a typing error. It answers only what the sign-up form itself
// tells (the email is taken), and nothing while this box takes no sign-up from this visitor.
Route::post('/api/setup/people/email-known', function (Request $request) {
    if (RegistrationGate::refusal($request) !== null) {
        return response()->json(['known' => null], 403);
    }
    $email = mb_strtolower(trim((string) $request->input('email', '')));
    if ($email === '' || strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return response()->json(['known' => false]);
    }

    return response()->json(['known' => DB::table('users')->where('email', $email)->exists()]);
})->middleware('throttle:10,1,spp-email')->name('setup.people.email_known');

// W-0789: the claim link of a household person record. Public: the person may have no account yet.
Route::get('/household/claim/{code}', [HouseholdController::class, 'claimLanding'])
    ->where('code', '[A-Za-z0-9_-]{3,40}')->middleware('throttle:20,1,spp-claim')->name('household.people.claim_landing');

Route::middleware('auth')->group(function () {
    $h = HouseholdController::class;
    // W-0789: a person with no email, added by the head; the claim link; the box owner's claim.
    Route::post('/household/{id}/people', [$h, 'addPerson'])->whereUuid('id')->middleware('throttle:20,1,spp-person')->name('household.people.store');
    Route::delete('/household/{id}/people/{record}', [$h, 'removePerson'])->whereUuid(['id', 'record'])->name('household.people.destroy');
    Route::post('/household/{id}/people/{record}/link', [$h, 'claimLink'])->whereUuid(['id', 'record'])->middleware('throttle:20,1,spp-person')->name('household.people.link');
    Route::post('/household/{id}/people/{record}/claim', [$h, 'claimForAccount'])->whereUuid(['id', 'record'])->middleware('throttle:20,1,spp-person')->name('household.people.claim');
    // S9.5: the head switches a step on or off for the children of the household.
    Route::post('/household/{id}/setup-shown', [$h, 'setupShown'])->whereUuid('id')->middleware('throttle:30,1,spp-shown')->name('household.setup_shown');

    // S9.7: an officer of an organization makes a link that files a request to join.
    Route::post('/organizations/{organization}/member-link', function (Request $request, string $organization) {
        $d = $request->validate(['max_uses' => 'sometimes|nullable|integer|min:1|max:10000', 'ttl_days' => 'sometimes|nullable|integer|min:1|max:365']);
        try {
            $made = app(OrganizationInvites::class)->create($request->user(), $organization, $d, $request);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['url' => $made['url'], 'note' => BoxAddress::note($request), 'code' => $made['code'],
            'expires_at' => $made['invite']->expires_at?->toIso8601String()]);
    })->whereUuid('organization')->middleware('throttle:20,1,spp-org-link')->name('organizations.member_link');
});
