<?php

namespace App\Http\Middleware;

use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Http\Controllers\Dev\ImpersonationController;
use App\Models\CosmicAddress;
use App\Models\EmergencyPower;
use App\Models\InstanceSettings;
use App\Models\Jurisdiction;
use App\Models\User;
use App\Services\EmergencyPowerService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Middleware;

/**
 * WI-3/WI-4/WI-5 — Inertia shared props (DESIGN_frontend_port.md §C3).
 *
 * Shape:
 *   auth.user           { id, name, display_name, email, locale } | null
 *   auth.roles          derived role codes via the ResolvesRoles binding
 *                       (WI-5: RoleService — R-01..R-04 derived from real
 *                       residency state, never client-settable). Guests
 *                       share the mockups' 'R-00' visitor code.
 *   auth.impersonating  false, or { active: true, realName } while the
 *                       session carries the WI-4 impersonator_id.
 *   jurisdiction        { current, chain, cosmicPrefix } — current = the
 *                       user's deepest active residency association
 *                       ({id,name,slug,adm_level} | null), chain = its
 *                       ancestors root-first, cosmicPrefix = the enabled
 *                       cosmic-address path ("Observable Universe · … ·
 *                       Earth") for the JurisdictionSwitcher.
 *   instance            { name, setupComplete } — server-side successor of
 *                       AppLayout's fetch('/api/setup/state') round trip.
 *   locale              app locale (chrome i18n arrives with the layout WI).
 *   theme               the person's theme choice: 'light' | 'dark' | 'device', null for a guest.
 *   flash.status        one-shot status line (e.g. post-registration).
 *
 * Role/instance/jurisdiction props are lazy closures: Inertia resolves
 * them per response and partial reloads can skip them.
 */
class HandleInertiaRequests extends Middleware
{
    /** The root template loaded on the first page visit. */
    protected $rootView = 'app';

    public function share(Request $request): array
    {
        /* Pre-schema tolerance (fresh-install walk, 2026-08-02): a stale
           remember-me cookie from a prior install must not 500 a fresh
           database whose `users` table doesn't exist yet — a missing table
           means "nobody is logged in". The setup wizard owns that state. */
        try {
            $user = $request->user();
        } catch (\Illuminate\Database\QueryException) {
            $user = null;
        }
        // A shared display with a guest, or locked, shows no person: the session still belongs to the last member.
        if (\App\Support\DisplaySession::mode($request) !== null) {
            $user = null;
        }

        $instance = null;
        $shellInstance = function () use (&$instance): array {
            return $instance ??= $this->instanceProps();
        };
        // One read of the look per request, for the "theme" and "appearance" props.
        $look = null;
        $appearance = function () use (&$look, $request, $user): array {
            return $look ??= \App\Support\Appearance::shared($request, $user ? (string) $user->getKey() : null);
        };

        return array_merge(parent::share($request), [
            // The Jarvis screen bar: on for a TV kiosk session, or when the person switched it on.
            // Lane F1 (the one frame): the header shows the person, never a role. Roles stay in
            // auth.roles for the pages that gate an action; the frame shows offices in Community.
            'frame' => fn () => self::frameProps($request, $user),
            'jarvis' => fn () => $request->hasSession() && (bool) ($request->session()->get('kiosk') || $request->session()->get('jarvis_shell')),
            'kiosk' => fn () => $request->hasSession() && (bool) $request->session()->get('kiosk'),
            // The mark at the top of every page while private media shows on this screen.
            'privateMedia' => fn () => $user !== null && \App\Support\LockedArea::librariesOpen($request, false),
            // Work row W-0921: on a shared display a ballot or a vote is marked on the person's own phone. The card's address.
            'ownPhone' => fn () => \App\Support\OwnPhone::card($request),
            // W-0994: the speaker, microphone and camera controls are drawn only in the browser on the box itself.
            'roomControls' => fn () => $user !== null && $request->hasSession() && (bool) $request->session()->get('kiosk')
                && app(\App\Services\Assistant\RoomDevices::class)->allowed((string) $user->getKey())
                && app(\App\Services\Assistant\RoomDevices::class)->local($request),
            // A screen paired to this node names itself in the header: its device name and room. Null on every other session.
            'pairedScreen' => fn () => app(\App\Services\Devices\PairedScreen::class)->shared($request),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'display_name' => $user->display_name,
                    'email' => $user->email,
                    'locale' => $user->locale,
                    /* Shared so the dev bar can show its persona switcher to
                       operators only. This is a CLARITY gate, never the
                       security one: impersonation is enforced server-side
                       (ImpersonationController abort_unless is_operator), and
                       the whole /dev route family only registers when
                       app()->environment('local') — a deployed instance does
                       not have these routes at all. Do not weaken the
                       environment check on the strength of this flag. */
                    'is_operator' => (bool) $user->is_operator,
                ] : null,
                // DISPLAY ONLY (navigation). Deriving the roles runs about thirty exists() checks over
                // the seat, candidacy, board and court tables on every page load, each a cold disk
                // read on a slow host. The shell reads a copy kept for a minute. The constitutional
                // engine and every controller gate still call RoleService directly, uncached.
                'roles' => fn () => $user
                    ? \Illuminate\Support\Facades\Cache::remember(
                        'roles.display.'.$user->getKey(),
                        60,
                        fn () => app(ResolvesRoles::class)->rolesFor($user)
                    )
                    : ['R-00'],
                'impersonating' => fn () => $this->impersonationProps($request),
            ],
            'jurisdiction' => fn () => $this->jurisdictionProps($user),
            // The same home chain under a key no page prop shadows (a place
            // page's own `jurisdiction` prop hid the shell's chain, operator
            // 2026-09-10). The shell prefers a page's `jurisdictionContext`
            // (App\Support\JurisdictionContext::for) and falls back to this.
            'homeJurisdiction' => fn () => $this->jurisdictionProps($user),
            // W-0533 - the kits that are on, and the paths the menu hides for a kit that is off.
            'nodeKits' => fn () => app(\App\Services\Node\NodeKits::class)->shared(),
            // Lane body-homes (W-0624): the person's households and organizations for the menu, kept in the cache per person.
            'bodies' => function () use ($user) {
                try {
                    return $user ? app(\App\Services\Bodies\BodyMenu::class)->forPerson((string) $user->getKey()) : null;
                } catch (\Throwable) {
                    return null;
                }
            },
            // W-0494 - simulation or real community, and whether this page shows the simulation banner.
            'communityMode' => fn () => \App\Support\CommunityMode::shared($request->path()),
            // W-0828 - the display-only community demo, and whether this page shows its banner.
            'demoDisplay' => fn () => \App\Support\DemoDisplayMode::shared($request->path()),
            'instance' => $shellInstance,
            // Atlas and federation have their own `instance` page payload.
            // Navigation must retain the box's mode on those pages too.
            'shellInstance' => $shellInstance,
            // Live roadmap phases — the sidebar renders items from later
            // phases as "Planned · Phase X" until their phase ships here.
            // C flipped live with the final FE-C9/C10/C11 batch.
            'app' => [
                'phasesLive' => ['A', 'B', 'C', 'D', 'E', 'F', 'K'],
                // FE-C9 (§A.8): active emergency powers whose area covers
                // the viewer's association chain — the AppShell renders
                // the Art. II §7 banner on EVERY page from this prop.
                'activeEmergencies' => fn () => $this->activeEmergencyProps($user),
            ],
            'locale' => fn () => app()->getLocale(),
            // W-0583 - the person's theme: "light", "dark" or "device". Null for a guest, who follows the device.
            // A paired room display stays dark unless the person chose light: the machine behind a
            // display often reports a light system setting that nobody set.
            // Lane A0: the theme follows the box default too when the person chose none (App\Support\Appearance).
            'theme' => fn () => \App\Support\Appearance::sharedTheme($appearance()),
            // Lane A0 - how the app looks: theme, contrast, colour scheme and text size, with the fields the
            // person chose and the box default. The page template writes the root attributes from it.
            'appearance' => fn () => $appearance(),
            'flash' => [
                'status' => fn () => $request->session()->get('status'),
                // FE-B5 — the one-shot ballot receipt (§D.3): flashed by
                // BallotController@store, rendered exactly once by the
                // redirect-back response, then gone — session flash is
                // single-pull by construction. Never persisted anywhere
                // voter-linked; no GET endpoint ever returns it again.
                // Lane ballot-review (W-0689): the session holds the hash closed under the
                // application key, and the salt is not flashed (ReceiptFlash).
                'receipt_hash' => fn () => \App\Domain\Ballots\ReceiptFlash::hashFor($request),
            ],
        ]);
    }

    /**
     * Lane F1 (the one frame): what the header shows. The person (name, initials, picture) and
     * whether they own this box. No role: a civic office shows in the Community space instead.
     * Null for a guest and for a shared display that a guest uses or a lock holds.
     *
     * @return array{person: array{id: string, name: string, initials: string, picture: ?string}, owner: bool}|null
     */
    public static function frameProps(Request $request, ?User $user): ?array
    {
        if ($user === null) {
            return null;
        }
        $name = trim((string) ($user->display_name ?: $user->name));

        return [
            'person' => ['id' => (string) $user->id, 'name' => $name, 'initials' => \App\Support\PersonName::initials($name), 'picture' => null],
            'owner' => \App\Support\DisplaySession::operator($request),
        ];
    }

    /**
     * WI-4 — { active: true, realName } while impersonating, else false.
     * realName is the OPERATOR behind the curtain (auth.user is already
     * the impersonated person).
     */
    private function impersonationProps(Request $request): array|false
    {
        $impersonatorId = $request->session()->get(ImpersonationController::SESSION_KEY);

        if ($impersonatorId === null) {
            return false;
        }

        return [
            'active' => true,
            'realName' => User::find($impersonatorId)?->name,
        ];
    }

    /**
     * WI-5 — the shell's jurisdiction context (§C3): the user's deepest
     * active residency association, its ancestor chain root-first, and the
     * cosmic-address prefix. Null-safe for guests and for the
     * pre-migration bootstrap flow (tables may not exist yet).
     */
    public function jurisdictionProps(?User $user): array
    {
        $current = null;
        $chain = [];

        if ($user !== null && Schema::hasTable('residency_confirmations')) {
            // Deepest = depth 0 (the declared boundary); legacy rows without
            // depth fall back to the highest adm_level.
            $row = DB::table('residency_confirmations as rc')
                ->join('jurisdictions as j', 'j.id', '=', 'rc.jurisdiction_id')
                ->where('rc.user_id', (string) $user->id)
                ->where('rc.is_active', true)
                ->whereNull('j.deleted_at')
                ->orderByRaw('rc.depth ASC NULLS LAST')
                ->orderByDesc('j.adm_level')
                ->first(['j.id', 'j.name', 'j.slug', 'j.adm_level']);

            if ($row !== null) {
                $current = [
                    'id' => (string) $row->id,
                    'name' => $row->name,
                    'slug' => $row->slug,
                    'adm_level' => (int) $row->adm_level,
                ];

                // Root-first ancestors, then the home place itself, in the
                // switcher's chip shape ({id,name,slug,admLevel}).
                $chain = array_values(array_filter(array_map(
                    [\App\Support\JurisdictionContext::class, 'chip'],
                    Jurisdiction::find($row->id)?->ancestors ?? []
                )));
                $chain[] = \App\Support\JurisdictionContext::chip($current);
            }
        }

        return [
            'current' => $current,
            'chain' => $chain,
            'cosmicPrefix' => $this->cosmicPrefix(),
        ];
    }

    /**
     * FE-C9 — the cross-surface emergency banner feed (Art. II §7 ·
     * CLK-03): live powers whose area of effect intersects the viewer's
     * association chain — the Dorinda pattern (the county sees the
     * state's power; one recursive footprint query via the service, model
     * hydration only when a power actually exists — i.e. almost never).
     *
     * @return list<array<string, mixed>>
     */
    private function activeEmergencyProps(?User $user): array
    {
        if ($user === null || ! Schema::hasTable('emergency_powers')) {
            return [];
        }

        // The deepest active association anchors the footprint walk (its
        // ups+downs cover the whole chain).
        $jurisdictionId = DB::table('residency_confirmations as rc')
            ->join('jurisdictions as j', 'j.id', '=', 'rc.jurisdiction_id')
            ->where('rc.user_id', (string) $user->id)
            ->where('rc.is_active', true)
            ->whereNull('j.deleted_at')
            ->orderByDesc('j.adm_level')
            ->value('j.id');

        if ($jurisdictionId === null) {
            return [];
        }

        $hits = app(EmergencyPowerService::class)->activeInFootprint((string) $jurisdictionId);

        if ($hits === []) {
            return [];
        }

        return EmergencyPower::query()
            ->whereIn('id', array_map(fn ($hit) => (string) $hit->id, $hits))
            ->with(['areaJurisdiction:id,name', 'legislature.jurisdiction:id,name'])
            ->orderBy('starts_at')
            ->get()
            ->map(function (EmergencyPower $power) {
                $starts = CarbonImmutable::parse($power->starts_at);
                $expires = CarbonImmutable::parse($power->expires_at);
                $maxDays = max(1, (int) $starts->diffInDays($expires));

                return [
                    'id' => (string) $power->id,
                    'label' => $power->label,
                    'cause' => $power->cause,
                    'jurisdiction_name' => $power->areaJurisdiction?->name ?? __('this jurisdiction'),
                    'day' => min($maxDays, max(1, (int) $starts->diffInDays(CarbonImmutable::now()) + 1)),
                    'max_days' => $maxDays,
                    'expires_at' => $expires->toIso8601String(),
                    'declared_by_legislature' => $power->legislature?->jurisdiction?->name !== null
                        ? __(':name legislature', ['name' => $power->legislature->jurisdiction->name])
                        : __('declaring legislature'),
                    'under_review' => $power->status === EmergencyPower::STATUS_UNDER_REVIEW,
                    'href' => "/legislatures/{$power->legislature_id}/emergency-powers",
                ];
            })
            ->values()
            ->all();
    }

    /**
     * "Observable Universe · … · Earth" from the enabled cosmic-address
     * leaf world's path (same source as /api/cosmic-addresses/default-path;
     * the Multiverse root is a UI header, not a path segment).
     */
    private function cosmicPrefix(): ?string
    {
        $p = \App\Support\JurisdictionContext::cosmicPrefix();

        return $p === '' ? null : $p;
    }

    /**
     * Instance identity + setup state, shared on every page.
     *
     * Guarded for the pre-migration bootstrap flow (/setup/bootstrap renders
     * before instance_settings exists). Read-only on purpose: the
     * InstanceSettings::current() singleton accessor firstOrCreate()s, and
     * middleware must never write on a GET.
     */
    private function instanceProps(): array
    {
        if (! Schema::hasTable('instance_settings')) {
            return [
                'name' => config('app.name'),
                'setupComplete' => false,
                'sandbox' => false,
                'gameMode' => null,
            ];
        }

        $settings = InstanceSettings::query()->first();
        $gameMode = Schema::hasColumn('instance_settings', 'game_mode') ? $settings?->game_mode : null;

        return [
            'name' => $settings?->instance_name ?: config('app.name'),
            'setupComplete' => $settings?->isSetupComplete() ?? false,
            // The WORLD game mode drives dev-tool visibility everywhere (nav dev
            // group + DevBar) — a runtime property, NOT the build-time
            // import.meta.env.DEV flag that used to leak dev tooling into every
            // `docker compose up` before a mode was chosen.
            'sandbox' => $gameMode === \App\Support\GameMode::SANDBOX,
            'gameMode' => $gameMode,
            'demo' => \App\Support\InstanceClass::isScaleDemo(),
            // True when a declared home of this person is confirmed at once (ResidencyService::confirmedAtOnce).
            'residencyInstant' => \App\Services\ResidencyService::confirmedAtOnce(request()->user()),
            'localTools' => app()->environment('local') && $gameMode === \App\Support\GameMode::SANDBOX,
        ];
    }
}
