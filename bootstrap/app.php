<?php

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Engine\TrainingRequired;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Phase F — federation mesh endpoints, registered OUTSIDE the web group
        // (no session, no CSRF). Server-to-server; authenticated by Ed25519 peer
        // signature (VerifyPeerSignature) per route. Rate-limited as a backstop.
        then: function (): void {
            Route::prefix('api/federation')
                ->middleware('throttle:300,1')
                ->group(__DIR__.'/../routes/federation.php');

            // Phase G (G8b / C5) — public nearest-node routing, also OUTSIDE the web
            // group (stateless: no session, no CSRF, no cookie). Tighter throttle than
            // S2S as an anti-enumeration backstop; never persists a supplied coordinate.
            Route::prefix('api/mesh')
                ->middleware('throttle:60,1')
                ->group(__DIR__.'/../routes/mesh.php');

            // Phase K-3 — the CGA appservice AS-API (Synapse → Laravel), OUTSIDE the web group (no
            // session/CSRF); authenticated by the hs_token (VerifyMatrixAppService). nginx routes
            // /_matrix/app/ here. Generous throttle — Synapse batches up to 100 events per transaction.
            Route::middleware(['throttle:600,1', 'matrix.appservice'])
                ->group(__DIR__.'/../routes/matrix.php');

            // Phase 5 / K-3 (K3-C) — the game-as-OIDC-provider STATELESS endpoints MAS consumes
            // (discovery, JWKS, token, userinfo), OUTSIDE the web group (no session/CSRF). The token
            // endpoint authenticates by client secret + PKCE in the service. /oauth/authorize (which
            // needs the citizen's session) is the one OIDC route that stays in the web group.
            Route::middleware('throttle:120,1')
                ->group(__DIR__.'/../routes/oidc.php');

            // Personal workspace API (calendar, tasks, CRM, mail) for outside automation such as n8n.
            // Stateless: no session, no CSRF. Every route sits behind a scoped per-user API key.
            Route::prefix('api/v1')
                ->middleware('throttle:600,1,api-v1')
                ->group(__DIR__.'/../routes/personal.php');

            // Lane dav-sync (W-0680): calendar and contact sync for phone and desktop apps.
            // Stateless: no session, no CSRF. Every /dav address needs an app password.
            Route::group([], __DIR__.'/../routes/dav.php');

            // W-1114: the open social protocol (ActivityPub) for public posts of owners who switched it on.
            // No session, no CSRF, no cookie. A message to an inbox needs the signature of its sender.
            Route::prefix('ap')->middleware(\App\Http\Middleware\SetLocale::class)
                ->group(__DIR__.'/../routes/activitypub.php');

            // W-0779: the map data and communities files of this box, for any box, when the owner allows it.
            // No session, no CSRF, no cookie. Only the names of the list answer. GET only.
            Route::middleware('throttle:600,1,map-bundle')
                ->get('map-bundle/{name}', [\App\Http\Controllers\Node\MapBundleController::class, 'file'])
                ->where('name', '[A-Za-z0-9_.]{1,90}')->name('map-bundle.file');

            // The node's own stream server asks which broadcasts to carry and whether a sender or
            // reader may proceed. No session, no CSRF: the guard is the shared secret.
            Route::middleware('throttle:1200,1')->prefix('internal/broadcast')->group(function (): void {
                Route::get('jobs', [\App\Http\Controllers\Broadcast\StreamServerController::class, 'jobs']);
                Route::post('auth', [\App\Http\Controllers\Broadcast\StreamServerController::class, 'auth']);
                // Work row W-1119: a stream for a call arrives now. The answer says go or stop.
                Route::post('arrival', [\App\Http\Controllers\Broadcast\StreamServerController::class, 'arrival']);
            });

            // Lane node-mail (W-0501): the node's mail container asks about each recipient and hands each
            // received message to the app. No session, no CSRF: the guard is the shared secret.
            Route::middleware('throttle:6000,1,nml-internal')->prefix('internal/mail')->group(function (): void {
                Route::post('check', [\App\Http\Controllers\NodeMail\NodeMailInboundController::class, 'check']);
                Route::post('inbound', [\App\Http\Controllers\NodeMail\NodeMailInboundController::class, 'inbound']);
            });

            // ETL inline pump kick (2026-09-08) — the geodata pull worker POSTs
            // here the instant its phase drains so geodata:pump advances NOW,
            // not on the next scheduled minute (the Step 3/4/5 "last actor
            // signals the pump" pattern, carried across the Python<->PHP
            // boundary). OUTSIDE the web group (no session/CSRF): a Python
            // worker has no cookie. The guard is the active run's UUID plus a
            // bounded, idempotent effect (see SetupController::geodataPumpKick);
            // the scheduled pump is the backstop. Throttled as a floodwall.
            Route::middleware('throttle:120,1')
                ->post('api/etl/geodata/pump-kick', [\App\Http\Controllers\SetupController::class, 'geodataPumpKick']);

            // ETL chain-download kick (2026-09-08, Step 2 relay audit) — the
            // supervisor POSTs here the instant it writes chain_pull.json so the
            // multithreaded pull run starts now, not on the next scheduled minute
            // of geodata:chain-download. Same stateless S2S posture as the pump
            // kick above; the command self-guards and the scheduled tick backstops.
            Route::middleware('throttle:120,1')
                ->post('api/etl/geodata/chain-kick', [\App\Http\Controllers\SetupController::class, 'chainDownloadKick']);
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(
            append: [
                // Phase F — resolve the request locale AFTER StartSession (so a
                // guest's POST /locale choice and the session guard's user are
                // readable) and BEFORE HandleInertiaRequests, so the shared
                // `locale` prop and the blade <html lang/dir> agree on first paint.
                // It sat in prepend until 2026-09-15, which ran it before the
                // session existed: only Accept-Language ever applied (W-0445).
                \App\Http\Middleware\SetLocale::class,
                // The signed-in sessions list. Ends a session its owner signed out elsewhere.
                \App\Http\Middleware\TrackSignedInSession::class,
                // A shared display in guest mode or locked reaches the picker and the guest page only.
                \App\Http\Middleware\ScopeSharedDisplay::class,
                // A screen paired with the car layout opens its short set of pages only (W-0549).
                \App\Http\Middleware\KeepCarLayout::class,
                // W-1108: a phone signed in by the code on a screen reaches the guide of its one connection only.
                \App\Http\Middleware\KeepPhoneStep::class,
                \App\Http\Middleware\HandleInertiaRequests::class,
                // Setup lock — pins every web navigation to the wizard until
                // setup_completed_at is set (allow-listing the setup/operator/auth
                // surfaces). Runs after HandleInertiaRequests so an Inertia visit
                // that gets redirected still carries shared props.
                \App\Http\Middleware\RedirectIfSetupIncomplete::class,
                // W-0533 - the pages of a kit the node operator switched off answer "switched off".
                \App\Http\Middleware\EnforceNodeKits::class,
                // W-0568 - a data address that a browser opens as a page shows the page of that data.
                \App\Http\Middleware\BrowserToPage::class,
            ],
        );

        // Lane sites (W-0748): a request to an owner's verified host name gets that site's public pages
        // only, before any route or session runs. Requests to this node's own address pass at once.
        $middleware->append(\App\Http\Middleware\ServeSiteHost::class);

        // W-1049: a visitor of a public site sends a form with no session of this node. The entry is
        // proven by the stamp of the page (SiteForms), so the session token is not asked for it.
        $middleware->validateCsrfTokens(except: ['site/*/forms/*']);

        // Lane page-abort (W-0672): first for every web request. Sets the request's database
        // statement limit, rolls back a transaction left open, and answers "this page took too long".
        $middleware->prepend(\App\Http\Middleware\BoundPageWork::class);

        // Rig/TLS: behind the tlsproxy terminator (X-Forwarded-Proto https) the app must detect
        // https + the real host so secure-context pages (WebCrypto/getUserMedia for voice) and cookies
        // resolve correctly. The proxy is internal (Docker network); trust all forwarded headers here.
        $middleware->trustProxies(at: '*');

        // WI-5: 'role:R-xx' over the derived role vocabulary (consumers
        // arrive with later phases).
        $middleware->alias([
            'role' => \App\Http\Middleware\EnsureRole::class,
            // Phase F — Ed25519 peer-signature auth for /api/federation/*
            // (modes: public|tofu|pinned). NOT user/session auth.
            'federation.signed' => \App\Http\Middleware\VerifyPeerSignature::class,
            // Phase K-3 — hs_token auth for the appservice AS-API (Synapse → Laravel). NOT user auth.
            'matrix.appservice' => \App\Http\Middleware\VerifyMatrixAppService::class,
            // Personal workspace — per-user bearer API key with a scope (api.key:calendar:read).
            'api.key' => \App\Http\Middleware\AuthenticateApiKey::class,
            // District map write gate: the node operator or a seated election board member.
            'map.editor' => \App\Http\Middleware\EnsureMapEditor::class,
            // Ruling 2026-12-19: an office holder with the training still open is sent to it (office.training:<track>).
            'office.training' => \App\Http\Middleware\StartOfficeTraining::class,
        ]);

        // WI-4: the dev-tools 404 gate must run BEFORE 'auth' (whose
        // CONTRACT sits in the default priority list and would otherwise
        // sort ahead of it) — a disabled toolset must be indistinguishable
        // from a missing route even for guests.
        $middleware->prependToPriorityList(
            before: \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            prepend: \App\Http\Middleware\DevToolsEnabled::class,
        );

        // The setup lock must run BEFORE 'auth' too: on an auth-gated page (e.g.
        // /civic) the priority list otherwise sorts Authenticate ahead of an
        // unprioritized appended middleware, so a guest would bounce to /login
        // instead of into the wizard. Prepending it here keeps the lock ahead of
        // auth for every route, so setup-incomplete always wins.
        $middleware->prependToPriorityList(
            before: \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            prepend: \App\Http\Middleware\RedirectIfSetupIncomplete::class,
        );

        // The language is known before a sign-in check or a model lookup can refuse the request, so the
        // refusal page (a place that does not exist) stands in the reader's language. The session has
        // started at this point.
        $middleware->prependToPriorityList(
            before: \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            prepend: \App\Http\Middleware\SetLocale::class,
        );

        // Lane qr-short-links (W-0698): a short page address is turned into the row id before the
        // route binds its model, so the page's controller and its permission checks run unchanged.
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\SubstituteBindings::class,
            prepend: \App\Http\Middleware\ShortLinkAddress::class,
        );

        // WI-3 session auth: unauthenticated → /login; already-authenticated
        // hitting guest-only routes (login/register) → the civic dashboard
        // (WI-8 — /civic is the post-login landing).
        $middleware->redirectGuestsTo('/login');
        $middleware->redirectUsersTo('/civic');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // W-0666 (one sign-in): the operator guard reads the person signed in at /login. A guest
        // keeps the usual answer (to /login, or 401 for a JSON caller). A signed-in person without
        // the node-operator permission is refused with 403: signing in again would change nothing.
        $exceptions->map(function (\Illuminate\Auth\AuthenticationException $e) {
            if (in_array('operator', $e->guards(), true) && \Illuminate\Support\Facades\Auth::guard('web')->check()) {
                return new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException(
                    \App\Http\Controllers\Auth\OperatorSessionController::noPermission(), $e);
            }

            return $e;
        });

        // The act-gate's refusal is a REDIRECT, not a wall (ruling A5,
        // K2_ENGINE_PLAN §5.2) — registered BEFORE the generic renderer so
        // the subclass match wins. The rejected chain entry is already
        // recorded; JSON callers get the structured payload, browsers land
        // on the track's Learn content directly.
        $exceptions->render(function (TrainingRequired $e, Request $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $e->getMessage(),
                    'citation' => $e->citation,
                    'training_required' => $e->trainingRequired(),
                ], 422);
            }

            return redirect($e->lessonHref)->with(
                'status',
                $e->getMessage().' ('.$e->citationForAPerson().')'
            );
        });

        // Constitutional denials surface as 422s carrying their citation —
        // the engine has already recorded the rejected filing on the audit
        // chain before rethrowing (WF-SYS-04).
        $exceptions->render(function (ConstitutionalViolation $e, Request $request) {
            if ($request->expectsJson()) {
                // The MACHINE value stays exact — audit chain, logs, API
                // consumers and the pins that assert on it all read this.
                return response()->json([
                    // A refusal of a marked file enters the call here. Any other message is worded already and passes unchanged.
                    'message' => \App\Support\MarkedText::of($e->getMessage()),
                    'citation' => $e->citation,
                ], 422);
            }

            return back()->withErrors([
                // The hardened files have a marked text, so their refusals enter the call here.
                'constitution' => __(\App\Support\MarkedText::of($e->getMessage())).' ('.$e->citationForAPerson().')',
            ]);
        });

        // Polish lane two: a missing, closed or failed page is a page in plain words, never bare text.
        // A page request (a browser, or an Inertia visit) gets the Error page: in the frame for a
        // signed-in person, a plain styled page for a guest (resources/js/Pages/Error.vue). A JSON
        // caller keeps the JSON answer. A 500 keeps the debug page while app.debug is on. If the page
        // cannot be drawn, the original answer stands. The status code never changes.
        $exceptions->respond(function (\Symfony\Component\HttpFoundation\Response $response, \Throwable $e, Request $request) {
            $status = $response->getStatusCode();
            if (! in_array($status, [403, 404, 500, 503], true)) {
                return $response;
            }
            $inertia = $request->hasHeader('X-Inertia');
            if (! $inertia && ($request->expectsJson() || ! $request->isMethod('GET'))) {
                return $response;
            }
            if ($status === 500 && config('app.debug')) {
                return $response;
            }
            // A 403 may say who may open the page, when the refusal names it in words for a person.
            $reason = '';
            if ($status === 403 && $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                $message = trim($e->getMessage());
                if ($message !== '' && $message !== 'This action is unauthorized.' && $message !== 'Forbidden') {
                    $reason = $message;
                }
            }
            try {
                return \Inertia\Inertia::render('Error', ['status' => $status, 'reason' => $reason])
                    ->toResponse($request)
                    ->setStatusCode($status);
            } catch (\Throwable) {
                return $response;
            }
        });
    })->create();
