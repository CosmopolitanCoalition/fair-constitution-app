<?php

namespace App\Http\Controllers\Setup;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SetLocale;
use App\Models\InstanceSettings;
use App\Models\User;
use App\Services\Identity\OperatorIdentityService;
use App\Services\Node\FirstRun;
use App\Services\Node\FirstRunCheck;
use App\Services\Node\FirstRunLinks;
use App\Services\Node\NodeProfileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * W-0559 - the personal first run of a new node.
 *
 * Pages: what the box is for, the hardware and software check, the owner account, the name with
 * time zone and language, and the finish page. A box that hosts a community leaves for the
 * community setup wizard after the check page.
 *
 * Who may act: before any account exists, the first visitor. After that, only the node owner
 * (the operator account). A box that finished setup is sent to the home page.
 */
class PersonalFirstRunController extends Controller
{
    public function __construct(
        private readonly FirstRun $firstRun,
        private readonly NodeProfileService $profile,
    ) {}

    /** GET /setup/personal and /setup/personal/{step} - one page of the first run. */
    public function page(Request $request, ?string $step = null): Response|RedirectResponse
    {
        if (! FirstRun::available()) {
            return redirect('/setup'); // the database update comes first
        }
        $settings = InstanceSettings::current();
        if ($settings->isSetupComplete()) {
            return redirect('/');
        }
        if (! FirstRun::open($settings)) {
            return redirect('/setup'); // the community wizard is running on this box
        }
        if ($this->taken($request)) {
            // A visitor signs in. A signed-in person who is not the owner goes to the cover page.
            return redirect($request->user() === null ? '/login' : '/');
        }

        // An operator account made outside the owner page is the node owner. Without this the
        // owner page would stay open and refuse every form, because an account exists.
        if ($settings->first_run_owner_id === null && $settings->setup_mode === FirstRun::MODE
            && (bool) $request->user()?->is_operator && $this->firstRun->choice($settings)['answered']) {
            $this->firstRun->claimOwner((string) $request->user()->id);
            $settings->refresh();
        }

        $current = $this->firstRun->step($settings);
        if ($step === null || ! $this->firstRun->reachable($step, $settings)) {
            return redirect('/setup/personal/'.$current);
        }

        $choice = $this->firstRun->choice($settings);
        $user = $request->user();

        return Inertia::render('Setup/PersonalFirstRun', [
            'step' => $step,
            'steps' => $choice['community'] ? ['purpose', 'check'] : FirstRun::STEPS,
            'choice' => $choice,
            'node_name' => $settings->instance_name === 'Unnamed Instance' ? null : $settings->instance_name,
            'has_owner' => $settings->first_run_owner_id !== null,
            'owner' => $user === null ? null : [
                'name' => $user->name,
                'timezone' => $user->timezone,
                'locale' => $user->locale,
            ],
            'check' => $step === 'check' ? app(FirstRunCheck::class)->report() : null,
            'locales' => $step === 'profile' ? $this->locales() : [],
            'kits_on' => $step === 'finish' ? $this->profile->read()['hosted'] : [],
            // first-run-links (W-0612): the name other nodes see, with a default made from the host name.
            'links' => $this->linkProps($request, $settings),
            // Lane satellite-node (travel-box-shape): the kind chosen on the first page.
            'node_kind' => \App\Services\Satellite\NodeKind::current(),
        ]);
    }

    /** POST /api/setup/personal/purpose - what this box is for. Sets the kits. */
    public function purpose(Request $request): JsonResponse
    {
        $settings = InstanceSettings::current();
        if (! FirstRun::available() || ! FirstRun::open($settings)) {
            return response()->json(['error' => __('Setup is past this step on this node.')], 409);
        }
        abort_if($this->taken($request), 403);

        $data = $request->validate([
            'uses' => ['present', 'array'],
            'uses.*' => [Rule::in(FirstRun::USES)],
            'community' => ['required', 'boolean'],
            // Lane satellite-node (travel-box-shape): a full node, or a satellite node of a main node. A satellite hosts no community.
            'node_kind' => ['nullable', 'string', 'in:full,satellite'],
        ]);

        $user = $request->user();
        $satellite = ($data['node_kind'] ?? null) === \App\Services\Satellite\NodeKind::SATELLITE;
        $actor = $user?->id === null ? null : (string) $user->id;
        $setKind = isset($data['node_kind']) && \App\Services\Satellite\NodeKind::available();
        // A full node: the kind is set first, so the kits chosen on this step win over the kits a satellite kept.
        if ($setKind && ! $satellite) {
            app(\App\Services\Satellite\NodeKind::class)->set($data['node_kind'], $actor);
        }
        $settings = $this->firstRun->choose($data['uses'], $satellite ? false : (bool) $data['community'], $actor);
        // A satellite: the kind is set last, so its kits are the kits of a satellite.
        if ($setKind && $satellite) {
            app(\App\Services\Satellite\NodeKind::class)->set($data['node_kind'], $actor);
            $settings->refresh();
        }
        // An operator account made before this step is the node owner.
        if ($user !== null && $settings->first_run_owner_id === null) {
            $this->firstRun->claimOwner((string) $user->id);
        }

        return response()->json([
            'choice' => $this->firstRun->choice($settings),
            'next' => '/setup/personal/check',
        ]);
    }

    /**
     * POST /api/setup/personal/owner - the first account. It is the node owner and operator.
     * It is made once. Any later request is refused, signed in or not.
     */
    public function owner(Request $request): JsonResponse
    {
        $settings = InstanceSettings::current();
        if (! FirstRun::available() || $settings->isSetupComplete() || $settings->setup_mode !== FirstRun::MODE) {
            return response()->json(['error' => __('This step is not open on this node.')], 409);
        }
        if ($settings->first_run_owner_id !== null || User::query()->exists()) {
            return response()->json(['error' => __('This node already has an owner.')], 409);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $operatorAccount = null;
        try {
            $user = DB::transaction(function () use ($data, &$operatorAccount) {
                $owner = User::create([
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'password' => Hash::make($data['password']),
                    'terms_accepted_at' => now(),
                    'is_operator' => true,
                ]);
                // Two visitors can send this form at the same moment. Only one of them writes the owner field.
                if (! $this->firstRun->claimOwner((string) $owner->id)) {
                    throw new \DomainException('owner_taken');
                }
                // The owner also gets the operator account, the same as the founder of a community node.
                if (Schema::hasTable('operator_accounts')) {
                    $operatorAccount = app(OperatorIdentityService::class)->register($data['email'], $data['password']);
                }

                return $owner;
            });
        } catch (\DomainException) {
            return response()->json(['error' => __('This node already has an owner.')], 409);
        }

        Auth::login($user);
        if ($operatorAccount !== null) {
            Auth::guard('operator')->login($operatorAccount);
        }
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        return response()->json(['next' => '/setup/personal/profile']);
    }

    /** POST /api/setup/personal/profile - the node name, and the owner's time zone and language. */
    public function saveProfile(Request $request): JsonResponse
    {
        $settings = $this->ownerStep($request);
        if ($settings instanceof JsonResponse) {
            return $settings;
        }

        $data = $request->validate([
            'node_name' => ['required', 'string', 'max:120'],
            'timezone' => ['required', 'timezone'],
            'locale' => ['required', Rule::in(SetLocale::supported())],
            'link_name' => ['nullable', 'string', 'max:255'],
        ]);

        // first-run-links (W-0612): the name other nodes see. An empty field takes the default.
        try {
            app(FirstRunLinks::class)->saveName($data['link_name'] ?? null, $request->getHost(), trim($data['node_name']), (string) $request->user()->id);
        } catch (\InvalidArgumentException) {
            return response()->json([
                'message' => __('Use letters, numbers and hyphens. Put a dot between places.'),
                'errors' => ['link_name' => [__('Use letters, numbers and hyphens. Put a dot between places.')]],
            ], 422);
        }

        $user = $request->user();
        $user->timezone = $data['timezone'];
        $user->locale = $data['locale'];
        $user->save();

        $settings->instance_name = trim($data['node_name']);
        $this->firstRun->profileDone($settings);

        return response()->json(['next' => '/setup/personal/finish']);
    }

    /** POST /api/setup/personal/finish - ends the first run. Setup is complete. */
    public function finish(Request $request): JsonResponse
    {
        $settings = $this->ownerStep($request);
        if ($settings instanceof JsonResponse) {
            return $settings;
        }
        if ($this->firstRun->step($settings) !== 'finish') {
            return response()->json(['error' => __('Give the node a name first.')], 422);
        }

        // first-run-links (W-0612): the node key exists, the node has its link name and links are on.
        // A box that cannot make its node key still finishes setup. Links can be turned on later.
        try {
            $links = app(FirstRunLinks::class)->turnOn($request->getHost(), (string) $settings->instance_name, (string) $request->user()->id);
        } catch (\Throwable) {
            $links = ['name' => null, 'links_on' => false];
        }
        $this->firstRun->finish($settings->refresh());

        return response()->json(['ok' => true, 'next' => '/', 'links' => $links]);
    }

    /**
     * The settings row for a step that belongs to the node owner on the personal path.
     * Anyone else gets status 403. A box off the personal path gets a refusal answer.
     */
    private function ownerStep(Request $request): InstanceSettings|JsonResponse
    {
        abort_unless((bool) $request->user()?->is_operator, 403);

        $settings = InstanceSettings::current();
        if (! FirstRun::available() || $settings->isSetupComplete() || $settings->setup_mode !== FirstRun::MODE) {
            return response()->json(['error' => __('This step is not open on this node.')], 409);
        }

        return $settings;
    }

    /**
     * first-run-links (W-0612). The link step of the profile and finish pages: whether this box can
     * hold a link name, the saved name or a default, and whether links are on.
     *
     * @return array{available: bool, name: string|null, saved: bool, on: bool}
     */
    private function linkProps(Request $request, InstanceSettings $settings): array
    {
        if (! FirstRunLinks::available()) {
            return ['available' => false, 'name' => null, 'saved' => false, 'on' => false];
        }
        $saved = app(FirstRunLinks::class)->current();
        $typed = $settings->instance_name === 'Unnamed Instance' ? null : $settings->instance_name;

        return [
            'available' => true,
            'name' => $saved ?? FirstRunLinks::defaultName($request->getHost(), $typed),
            'saved' => $saved !== null,
            'on' => (bool) $settings->federation_enabled,
        ];
    }

    /** True when an account exists and this request is not the node owner's. */
    private function taken(Request $request): bool
    {
        if ((bool) $request->user()?->is_operator) {
            return false;
        }

        // One existence check. It reads no rows.
        return User::query()->exists();
    }

    /**
     * The languages a person can pick: every language with a catalog.
     *
     * @return list<array{code: string, name: string}>
     */
    private function locales(): array
    {
        $registry = (array) config('locales.locales', []);
        $out = [];
        foreach (SetLocale::supported() as $code) {
            $out[] = ['code' => $code, 'name' => (string) ($registry[$code]['endonym'] ?? $code)];
        }

        return $out;
    }
}
