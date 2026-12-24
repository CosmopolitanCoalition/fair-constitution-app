<?php

namespace App\Http\Controllers\Social;

use App\Domain\Engine\ConstitutionalEngine;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Elections\ElectionController;
use App\Http\Presenters\CandidacyPanel;
use App\Models\Candidacy;
use App\Models\SocialFollow;
use App\Models\SocialMembership;
use App\Models\SocialProfile;
use App\Models\SocialSpace;
use App\Models\User;
use App\Services\JourneyService;
use App\Services\OfficesHeldResolver;
use App\Services\Social\PrivateRoomService;
use App\Support\SurfaceMeta;
use App\Support\PersonProfileHistory;
use App\Support\CandidacyEndorsementDirectory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * THE PUBLIC PERSON PROFILE — the ?who= page (v3 contract
 * mockups/v3/assets/js/profile-v2.js; v3.2 ruling 0a "one person = one
 * profile"). One person, any role: candidacy and office are TABS of the
 * same profile, never separate identities. The retired
 * electoral/candidate-profile contract forwards here
 * (?candidate=<candidacy> → ?who=<person>&tab=candidacy), and the app's
 * old /candidates/{candidacy} route now redirects to this page.
 *
 *   GET    /people?who=<user uuid | @handle>[&tab=][&candidacy=]  public
 *   POST   /people/{user}/follow                                  auth
 *   DELETE /people/{user}/follow                                  auth
 *
 * Rails, in force on this page above all pages:
 *  - Art. I pseudonymity end-to-end: names resolve display_name (the
 *    F-IND-002 choice) → social pseudonym → Resident-hash. users.name
 *    (legal) never appears — no governance-surface fallback here.
 *  - The public/private line is the constitution's, not rank: candidacy
 *    and office tabs are public because seeking/holding public power is
 *    public; bio, follow counts and achievements show only when the
 *    subject's own social profile says visibility=public ("your choice to
 *    show"). 'jurisdiction' visibility is treated as not-public in this
 *    slice (the shared-chain check is a flagged follow-up), never as a
 *    rights gate either way.
 *  - PI-6: no composite score anywhere — achievements arrive as a list;
 *    nothing on this page counts, ranks or percentages a person.
 *  - Follows are LOCAL-ONLY (SocialFollow docblock): a plain row, never
 *    audited, never federated, never published.
 */
class PersonProfileController extends Controller
{
    /** Profile tabs (profile-v2.js tabsFor(), public view). Invalid ?tab= → 'overview'. */
    public const TABS = ['overview', 'record', 'candidacy', 'office', 'achievements'];

    public function __construct(
        private readonly CandidacyPanel $candidacyPanel,
        private readonly JourneyService $journeys,
        private readonly ConstitutionalEngine $engine,
        private readonly PrivateRoomService $rooms,
    ) {
    }

    public function show(Request $request): Response|RedirectResponse
    {
        $who = trim(self::queryString($request, 'who'));

        // Legacy candidate-profile contract: ?candidate=<candidacy uuid>
        // forwards to the person's Candidacy tab (v3.2 item 0a).
        if ($who === '' && Str::isUuid(self::queryString($request, 'candidate'))) {
            $candidacy = Candidacy::query()->find((string) $request->query('candidate'));

            if ($candidacy !== null) {
                return redirect()->route('people.show', [
                    'who' => (string) $candidacy->user_id,
                    'tab' => 'candidacy',
                    'candidacy' => (string) $candidacy->id,
                ]);
            }
        }

        // No subject: your own public profile is the natural landing when
        // signed in; a guest gets the my-record door via login.
        if ($who === '') {
            return $request->user() !== null
                ? redirect()->route('people.show', ['who' => (string) $request->user()->getKey()])
                : redirect()->route('login');
        }

        $subject = $this->resolveSubject($who);

        abort_if($subject === null, 404);

        $viewer = $request->user();
        $isSelf = $viewer !== null && (string) $viewer->getKey() === (string) $subject->getKey();

        $profile = SocialProfile::query()->where('user_id', (string) $subject->getKey())->first();
        $isPublicProfile = $profile !== null && $profile->visibility === SocialProfile::VISIBILITY_PUBLIC;

        $history = app(PersonProfileHistory::class);
        $candidacyRows = $officeRows = $actionRows = null;
        $candidacies = function () use (&$candidacyRows, $subject) { return $candidacyRows ??= $this->candidaciesFor($subject); };
        $offices = function () use (&$officeRows, $subject) { return $officeRows ??= $this->officesFor($subject); };
        $actions = function () use (&$actionRows, $history, $request, $subject) { return $actionRows ??= $history->actions($request, (string) $subject->id); };

        $endorsements = app(CandidacyEndorsementDirectory::class);
        $selectedModel = null;
        $selectedResolved = false;
        $selected = function () use ($request, $subject, &$selectedModel, &$selectedResolved) {
            if (! $selectedResolved) {
                $selectedModel = $request->query('tab') === 'candidacy' ? $this->focusedCandidacy($request, $subject) : null;
                $selectedResolved = true;
            }
            return $selectedModel;
        };
        $givenRows = null;
        $given = function () use (&$givenRows, $endorsements, $request, $subject) {
            return $givenRows ??= $endorsements->given($request, (string) $subject->id);
        };

        // Tab availability mirrors the mockup: candidacy/office tabs exist
        // only when there is something to show; ?tab= off the contract (or
        // pointing at an absent tab) falls back to overview.
        $tabs = function () use ($subject, $history, $isSelf, $isPublicProfile) {
            $result = ['overview', 'record'];
            if (Candidacy::query()->where('user_id', $subject->id)->exists()) $result[] = 'candidacy';
            if ($history->hasOffices((string) $subject->id)) $result[] = 'office';
            if ($isSelf || $isPublicProfile) $result[] = 'achievements';
            return $result;
        };
        $tab = fn () => in_array($request->query('tab'), $tabs(), true) ? $request->query('tab') : 'overview';

        return Inertia::render('Social/PersonProfile', [
            'surface' => SurfaceMeta::for('social/profile'),
            'tab' => $tab,
            'tabs' => $tabs,
            'isSelf' => $isSelf,
            // The message door: you can DM anyone but yourself, once signed
            // in. Reached FROM a profile you found through someone's public
            // acts — never a directory search (Art. I: no user directory).
            'canMessage' => $viewer !== null && ! $isSelf,
            // Raw editable values for the self-edit door (F-IND-002) — self only.
            'editable' => $isSelf ? [
                'display_name' => $subject->display_name,
                'handle'       => $profile?->handle,
                'bio'          => $profile?->bio,
                'visibility'   => $profile?->visibility ?? SocialProfile::VISIBILITY_PUBLIC,
            ] : null,
            'person' => fn () => $this->personFor($subject, $profile, $offices(), $isSelf, $isPublicProfile),
            'follow' => fn () => [
                'canFollow' => $viewer !== null && ! $isSelf,
                'isFollowing' => $viewer !== null && ! $isSelf && SocialFollow::query()
                    ->where('follower_user_id', (string) $viewer->getKey())
                    ->where('target_type', SocialFollow::TARGET_USER)
                    ->where('target_id', (string) $subject->getKey())
                    ->exists(),
            ],
            'candidacies' => $candidacies,
            'candidacyPanel' => fn () => ($model = $selected()) ? $this->candidacyPanel->for($model, $viewer) + ['focus' => (string) $model->id] : null,
            'endorsementOrganizations' => fn () => ($model = $selected()) ? $endorsements->organizations($request, $model) : null,
            'endorsementIndividuals' => fn () => ($model = $selected()) ? $endorsements->individuals($request, $model) : null,
            'endorsementWeb' => fn () => ($model = $selected()) ? $endorsements->web($request, $model) : null,
            'endorsementRequests' => fn () => ($model = $selected()) ? $endorsements->requests($request, $model, $viewer) : null,
            'endorsementsGiven' => $given,
            'offices' => $offices,
            'record' => fn () => $this->recordFor($subject, $isSelf, $isPublicProfile, $actions(), $given()),
            'actionHistory' => $actions,
            'publications' => fn () => $history->publications($request, (string) $subject->id),
            'officeHistory' => fn () => $history->offices($request, (string) $subject->id),
            // null = the subject has not chosen to show them (distinct from []).
            // Lane milestones (W-0706): economy achievements join the list for the person, and for others only the ones the person chose to show.
            'achievements' => fn () => ($isSelf || $isPublicProfile) ? app(\App\Services\Milestones\EconomyAchievements::class)->mergeForProfile($this->journeys->achievementsFor($subject), (string) $subject->id, $isSelf) : null,
        ]);
    }

    /** POST /people/{user}/follow — a LOCAL-ONLY row; never audited, never published. */
    public function follow(Request $request, User $user): RedirectResponse
    {
        abort_if((string) $request->user()->getKey() === (string) $user->getKey(), 422, __('You cannot follow yourself.'));

        $existing = SocialFollow::withTrashed()
            ->where('follower_user_id', (string) $request->user()->getKey())
            ->where('target_type', SocialFollow::TARGET_USER)
            ->where('target_id', (string) $user->getKey())
            ->first();

        if ($existing !== null) {
            $existing->restore();
        } else {
            SocialFollow::query()->create([
                'follower_user_id' => (string) $request->user()->getKey(),
                'target_type' => SocialFollow::TARGET_USER,
                'target_id' => (string) $user->getKey(),
            ]);
        }

        return back()->with('status', __('Following: a private note to yourself; it appears on no record.'));
    }

    /** DELETE /people/{user}/follow. */
    public function unfollow(Request $request, User $user): RedirectResponse
    {
        SocialFollow::query()
            ->where('follower_user_id', (string) $request->user()->getKey())
            ->where('target_type', SocialFollow::TARGET_USER)
            ->where('target_id', (string) $user->getKey())
            ->delete();

        return back()->with('status', __('Unfollowed.'));
    }

    /**
     * POST /people/profile — the self-edit door (F-IND-002 extension, W4
     * §②). Files your public-profile changes through the engine: display
     * name (the user row, chained as today) plus handle / bio / visibility
     * (the social profile, values withheld from the chain — see the handler).
     * Only fields that actually differ are filed — no no-op echo.
     */
    public function updateProfile(Request $request): RedirectResponse
    {
        $user = $request->user();

        // Normalise the handle before the format + uniqueness rules run, so
        // "MyHandle" and "myhandle" collide as they should (we store lower).
        if (is_string($request->input('handle'))) {
            $request->merge(['handle' => mb_strtolower(trim($request->input('handle')))]);
        }

        $validated = $request->validate([
            'display_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'handle'       => [
                'sometimes', 'nullable', 'string',
                'regex:/^[a-z0-9][a-z0-9_-]{2,63}$/',
                Rule::unique('social_profiles', 'handle')
                    ->ignore((string) $user->getKey(), 'user_id')
                    ->whereNull('deleted_at'),
            ],
            'bio'          => ['sometimes', 'nullable', 'string', 'max:2000'],
            'visibility'   => ['sometimes', Rule::in([
                SocialProfile::VISIBILITY_PUBLIC,
                SocialProfile::VISIBILITY_JURISDICTION,
                SocialProfile::VISIBILITY_PRIVATE,
            ])],
        ]);

        $profile = SocialProfile::query()->where('user_id', (string) $user->getKey())->first();
        $payload = [];

        if (array_key_exists('display_name', $validated)
            && $validated['display_name'] !== null
            && $validated['display_name'] !== $user->display_name) {
            $payload['display_name'] = $validated['display_name'];
        }

        if (array_key_exists('handle', $validated) && $validated['handle'] !== null
            && $validated['handle'] !== $profile?->handle) {
            $payload['handle'] = $validated['handle'];
        }

        if (array_key_exists('bio', $validated)
            && trim((string) ($validated['bio'] ?? '')) !== (string) ($profile?->bio ?? '')) {
            $payload['bio'] = trim((string) ($validated['bio'] ?? ''));
        }

        if (array_key_exists('visibility', $validated)
            && $validated['visibility'] !== $profile?->visibility) {
            $payload['visibility'] = $validated['visibility'];
        }

        if ($payload === []) {
            return back()->with('status', __('No changes. Nothing was filed.'));
        }

        $this->engine->file('F-IND-002', $user, $payload);

        return back()->with('status', __('Profile updated.'));
    }

    /**
     * POST /people/{user}/message — open (or reopen) a direct message with
     * this person (W4 §②). A DM is a two-person private room; it reuses the
     * rooms plane, so it appears in both inboxes and both can talk. Bypassing
     * the invite link is legitimate here: you reached this person through
     * their public acts, not a directory the constitution forbids.
     */
    public function message(Request $request, User $user): RedirectResponse
    {
        $me = $request->user();

        abort_if((string) $me->getKey() === (string) $user->getKey(), 422, __('You cannot message yourself.'));

        $space = $this->findDirect($me, $user);

        if ($space === null) {
            $space = $this->rooms->create($me, __('Direct message'));
            $this->rooms->admit($space, $user);
        }

        return redirect('/civic/rooms/' . $space->id)
            ->with('status', __('Conversation opened.'));
    }

    // =========================================================================
    // Internals
    // =========================================================================

    /**
     * An existing direct message between exactly two people — a private
     * group room whose entire membership is {me, them}. Keeps "message this
     * person" idempotent (one DM per pair, not a new room per click).
     */
    private function findDirect(User $me, User $them): ?SocialSpace
    {
        $meId = (string) $me->getKey();
        $themId = (string) $them->getKey();

        $candidateIds = SocialMembership::query()
            ->whereIn('user_id', [$meId, $themId])
            ->whereNull('deleted_at')
            ->groupBy('space_id')
            ->havingRaw('count(distinct user_id) = 2')
            ->pluck('space_id');

        foreach ($candidateIds as $spaceId) {
            $total = SocialMembership::query()
                ->where('space_id', (string) $spaceId)
                ->whereNull('deleted_at')
                ->count();

            if ($total !== 2) {
                continue; // a larger group that happens to contain both — not a DM
            }

            $space = SocialSpace::query()
                ->whereKey((string) $spaceId)
                ->where('space_type', SocialSpace::TYPE_GROUP)
                ->where('is_private', true)
                ->whereNull('deleted_at')
                ->first();

            if ($space !== null) {
                return $space;
            }
        }

        return null;
    }

    /**
     * A query value that is only ever a string: bracketed params
     * (?who[]=x) arrive as arrays, and a (string) cast on an array is a
     * promoted ErrorException — a guest-triggerable 500 on a public route.
     */
    private static function queryString(Request $request, string $key): string
    {
        $value = $request->query($key);

        return is_string($value) ? $value : '';
    }

    /**
     * ?who= accepts a user uuid or a social handle (with or without '@').
     *
     * The handle branch resolves PUBLIC profiles only: a hidden handle is
     * not a public address. Resolving a private/jurisdiction-visibility
     * handle would confirm the handle→person mapping the subject chose to
     * hide, even with the handle nulled in the response — the lookup
     * itself is the leak. (Uuid lookups still work: a uuid names the
     * person, not their pseudonym.)
     */
    private function resolveSubject(string $who): ?User
    {
        if (Str::isUuid($who)) {
            return User::query()->find($who);
        }

        $handle = ltrim(mb_strtolower($who), '@');

        if ($handle === '' || mb_strlen($handle) > 64) {
            return null;
        }

        $profile = SocialProfile::query()
            ->whereRaw('lower(handle) = ?', [$handle])
            ->where('visibility', SocialProfile::VISIBILITY_PUBLIC)
            ->first();

        return $profile === null ? null : User::query()->find((string) $profile->user_id);
    }

    private function personFor(User $subject, ?SocialProfile $profile, array $offices, bool $isSelf, bool $isPublicProfile): array
    {
        $display = CandidacyPanel::displayName($subject);

        $showSocial = $isSelf || $isPublicProfile;

        // The named person→neighborhood mapping is Art. I location-adjacent
        // data — stricter than /reach, which k-anonymizes mere COUNTS. It
        // ships only when the subject chose a public face (or to themself).
        // Candidacy and office jurisdictions stay public on their own tabs:
        // those are the jurisdictions of the PUBLIC ACT, not the home chain.
        $home = $showSocial ? DB::table('residency_confirmations as rc')
            ->join('jurisdictions as j', 'j.id', '=', 'rc.jurisdiction_id')
            ->where('rc.user_id', (string) $subject->getKey())
            ->where('rc.is_active', true)
            ->whereNull('j.deleted_at')
            ->orderByDesc('j.adm_level')
            ->first(['j.id', 'j.name']) : null;

        return [
            'id' => (string) $subject->getKey(),
            'display' => $display,
            'initials' => $this->initials($display),
            'handle' => $showSocial ? $profile?->handle : null,
            'bio' => $showSocial ? $profile?->bio : null,
            'visibility' => $isSelf ? $profile?->visibility : null,
            'office' => $offices[0]['title'] ?? null,
            'home' => $home === null ? null : ['id' => (string) $home->id, 'name' => $home->name],
            // Counts of FOLLOWS (social plane, the subject's chosen public
            // face) — not a civic score. PI-6 governs civic records; these
            // render only when the subject's profile is public.
            'followCounts' => $showSocial && $profile !== null ? [
                'followers' => SocialFollow::query()
                    ->where('target_type', SocialFollow::TARGET_USER)
                    ->where('target_id', (string) $subject->getKey())
                    ->count(),
                'following' => SocialFollow::query()
                    ->where('follower_user_id', (string) $subject->getKey())
                    ->where('target_type', SocialFollow::TARGET_USER)
                    ->count(),
            ] : null,
        ];
    }

    /** @return list<array{id: string, election_id: string, race_label: string, status: string}> */
    private function candidaciesFor(User $subject): array
    {
        return Candidacy::query()
            ->where('user_id', (string) $subject->getKey())
            ->with([
                'election:id,kind,status,jurisdiction_id',
                'election.jurisdiction:id,name',
                'race:id,election_id,jurisdiction_id,district_id,seat_kind,seats,finalist_count,status',
                'race.jurisdiction:id,name',
                'race.district',
            ])
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (Candidacy $c) => [
                'id' => (string) $c->id,
                'election_id' => (string) $c->election_id,
                'race_label' => $c->race !== null
                    ? ElectionController::raceLabel($c->race)
                    : ($c->election?->jurisdiction?->name ?? __('Awaiting race binding')),
                'status' => $c->status,
            ])
            ->values()
            ->all();
    }

    /** Resolve only this person's selected candidacy; partial pages need no history enumeration. */
    private function focusedCandidacy(Request $request, User $subject): ?Candidacy
    {
        $query = Candidacy::query()->where('user_id', $subject->id);
        $requested = self::queryString($request, 'candidacy');
        if (Str::isUuid($requested) && ($selected = (clone $query)->whereKey($requested)->first())) return $selected;

        return $query->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /**
     * Offices held — public power is public (Art. II/III/IV). Legislature
     * seats, executive seats, judicial seats; each row links its
     * institution's own page.
     *
     * @return list<array{kind: string, title: string, jurisdiction: ?string, status: string, since: ?string, until: ?string, is_speaker: bool, href: ?string}>
     */
    private function officesFor(User $subject): array
    {
        // Lifted verbatim into the shared OfficesHeldResolver so the public
        // profile here and the self record at /civic/record read office from
        // ONE place and cannot drift. Kept as a thin wrapper so this call site
        // is untouched.
        return app(OfficesHeldResolver::class)->forUser($subject);
    }

    /**
     * The public Record tab: milestone civic actions off the audit chain,
     * the confirmed associations (subject's-choice gated), and
     * endorsements GIVEN that the endorser chose to make public.
     *
     * The actions slice teaches "residency, participation, offices,
     * filings" (the shipped Learn copy), so it spans the public-act
     * modules — elections, residency, and acts of public office
     * (legislature / judiciary / executive). 'organizations' stays OUT:
     * org membership is private association (Art. I), only endorsements
     * chosen public appear. Location-adjacent events stay off entirely —
     * pings, relocation, TRAVELLING declarations: "this person is away
     * from home, timestamped" is exactly what Art. I refuses to publish
     * about a private person.
     */
    private function recordFor(User $subject, bool $isSelf, bool $isPublicProfile, array $actions, array $given): array
    {
        $userId = (string) $subject->getKey();

        // The full named residency chain is the "your choice to show"
        // class, same gate as the head-card home (Art. I).
        $associations = ($isSelf || $isPublicProfile) ? DB::table('residency_confirmations as rc')
            ->join('jurisdictions as j', 'j.id', '=', 'rc.jurisdiction_id')
            ->where('rc.user_id', $userId)
            ->where('rc.is_active', true)
            ->whereNull('j.deleted_at')
            ->orderBy('j.adm_level')
            ->get(['j.id', 'j.name', 'j.adm_level'])
            ->map(fn ($row) => ['id' => (string) $row->id, 'name' => $row->name, 'adm_level' => (int) $row->adm_level])
            ->all() : [];

        return [
            'actions' => $actions['rows'],
            'actionPages' => $actions['pages'],
            'notice' => $actions['notice'],
            'associations' => $associations,
            'endorsementsGiven' => $given['rows'],
        ];
    }

    private function initials(string $display): string
    {
        $clean = ltrim($display, '@');
        $parts = preg_split('/[\s\-_]+/u', $clean, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $letters = array_map(fn (string $p) => mb_strtoupper(mb_substr($p, 0, 1)), array_slice($parts, 0, 2));

        return $letters === [] ? '?' : implode('', $letters);
    }
}
