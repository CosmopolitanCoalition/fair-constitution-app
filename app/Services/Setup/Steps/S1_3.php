<?php

namespace App\Services\Setup\Steps;

use App\Models\InstanceSettings;
use App\Models\User;
use App\Services\Identity\OperatorIdentityService;
use App\Services\Node\FirstRun;
use App\Services\Node\FirstRunLinks;
use App\Services\Node\ReachDocument;
use App\Services\Setup\Rehearsal\SampleAnswers;
use App\Support\DisplaySession;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/**
 * Setup flow S1.3 (W-0773): your account and your box, one page with two halves.
 *
 * The account half (person step P2): name, email, password twice, time zone. It makes the owner
 * account once: a User with is_operator, the owner field (FirstRun::claimOwner) and the operator
 * account, in one transaction. The language chosen at S1.1 goes onto the owner. Then the person is
 * signed in. When the owner exists the account half shows read only and has no rules.
 *
 * The box half: the box name, and the link name other boxes see (in a 'More' fold). The node key is
 * made and links are switched on here, so the later stages can link boxes. A box that cannot make
 * its node key still goes on.
 */
class S1_3 extends BaseStepPage
{
    public function authorize(Request $request, array $ctx): bool
    {
        return DisplaySession::operator($request) || FirstRun::firstVisitor();
    }

    public function props(Request $request, array $ctx): array
    {
        $settings = FirstRun::available() ? FirstRun::peek() : null;
        $user = $request->user();
        $hasOwner = ($settings?->first_run_owner_id !== null) || FirstRun::anyAccount();
        $named = $settings !== null && FirstRun::named($settings);

        return [
            'step' => 'account',
            'steps' => FirstRun::STEPS,
            'has_owner' => $hasOwner,
            'owner' => $user === null ? null : [
                'name' => (string) $user->name,
                'email' => (string) $user->email,
                'timezone' => (string) ($user->timezone ?? 'UTC'),
            ],
            'node_name' => $named ? (string) $settings->instance_name : null,
            'links' => $this->linkProps($request, $named ? (string) $settings->instance_name : null),
        ];
    }

    public function sample(array $ctx): array
    {
        $person = SampleAnswers::person();
        $box = SampleAnswers::box();

        return [
            'step' => 'account',
            'steps' => FirstRun::STEPS,
            'has_owner' => false,
            'owner' => null,
            'node_name' => $box['name'],
            'links' => ['available' => true, 'name' => $box['link_name'], 'saved' => false, 'on' => false],
            'sample_person' => ['name' => $person['name'], 'email' => $person['email'], 'timezone' => $person['timezone']],
        ];
    }

    public function rules(Request $request, array $ctx): array
    {
        $box = [
            'node_name' => ['required', 'string', 'max:120'],
            'link_name' => ['nullable', 'string', 'max:255', function (string $attribute, mixed $value, \Closure $fail) {
                if (trim((string) $value) !== '' && ReachDocument::normalizeName(trim((string) $value)) === null) {
                    $fail(__('Use letters, numbers and hyphens. Put a dot between places.'));
                }
            }],
        ];
        if ($this->ownerExists()) {
            return $box;
        }

        return array_merge([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'timezone' => ['required', 'timezone'],
        ], $box);
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        $firstRun = app(FirstRun::class);
        $reload = false;
        $user = $request->user();

        if (! $this->ownerExists()) {
            // The kind of box comes before the account: it sets the path.
            if (FirstRun::available() && empty(FirstRun::record(InstanceSettings::current())['kind_at'])) {
                throw new HttpResponseException(response()->json(['error' => __('Choose the kind of box first.')], 409));
            }
            $user = $this->makeOwner($request, $data, $firstRun);
            $reload = true;
        } elseif ($user !== null && (bool) $user->is_operator && FirstRun::available() && InstanceSettings::current()->first_run_owner_id === null) {
            // An operator account made outside this page is the node owner.
            $firstRun->claimOwner((string) $user->id);
        }

        $settings = InstanceSettings::current();
        $name = trim((string) $data['node_name']);
        if ($settings->instance_name !== $name) {
            $settings->instance_name = $name;
            $settings->save();
        }

        // The link name and the node key. A box that cannot make its node key still goes on.
        $actor = $user?->id === null ? null : (string) $user->id;
        try {
            $links = app(FirstRunLinks::class);
            $links->saveName($data['link_name'] ?? null, $request->getHost(), $name, $actor);
            $links->turnOn($request->getHost(), $name, $actor);
        } catch (\Throwable) {
            // Links can be turned on later on the node page.
        }

        if (FirstRun::available()) {
            $firstRun->profileDone($settings->refresh());
        }

        return ['next' => '/setup/personal/finish', 'summary' => $name, 'reload' => $reload];
    }

    public function probe(?User $user): ?string
    {
        $settings = FirstRun::available() ? FirstRun::peek() : null;
        if ($settings === null) {
            return 'not_started';
        }

        return $settings->first_run_owner_id !== null && FirstRun::named($settings) ? 'done' : 'not_started';
    }

    /** True when the box has its owner, or any account at all. */
    private function ownerExists(): bool
    {
        $settings = FirstRun::available() ? FirstRun::peek() : null;

        return ($settings?->first_run_owner_id !== null) || FirstRun::anyAccount();
    }

    /** Makes the owner account once and signs the person in. A second request gets 409. */
    private function makeOwner(Request $request, array $data, FirstRun $firstRun): User
    {
        InstanceSettings::current(); // the settings row exists before the owner field is written
        $language = (string) (FirstRun::record(InstanceSettings::current())['language'] ?? '');
        if ($language === '' && $request->hasSession()) {
            $language = (string) $request->session()->get('locale', '');
        }
        if (! in_array($language, \App\Http\Middleware\SetLocale::supported(), true)) {
            $language = '';
        }

        $operatorAccount = null;
        try {
            $owner = DB::transaction(function () use ($data, $firstRun, $language, &$operatorAccount) {
                $owner = User::create([
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'password' => Hash::make($data['password']),
                    'terms_accepted_at' => now(),
                    'is_operator' => true,
                ]);
                // Two visitors can send this form at the same moment. Only one of them writes the owner field.
                if (! $firstRun->claimOwner((string) $owner->id)) {
                    throw new \DomainException('owner_taken');
                }
                $owner->timezone = $data['timezone'];
                if ($language !== '') {
                    $owner->locale = $language;
                }
                $owner->save();
                // The owner also gets the operator account, the same as the founder of a community node.
                if (Schema::hasTable('operator_accounts')) {
                    $operatorAccount = app(OperatorIdentityService::class)->register($data['email'], $data['password']);
                }

                return $owner;
            });
        } catch (\DomainException) {
            throw new HttpResponseException(response()->json(['error' => __('This node already has an owner.')], 409));
        }

        Auth::login($owner);
        if ($operatorAccount !== null) {
            Auth::guard('operator')->login($operatorAccount);
        }
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }
        $request->setUserResolver(fn () => $owner);

        return $owner;
    }

    /**
     * The link name of the box half: whether this box can hold one, the saved name or a default
     * made from the host name, and whether links are on.
     *
     * @return array{available: bool, name: string|null, saved: bool, on: bool}
     */
    private function linkProps(Request $request, ?string $named): array
    {
        if (! FirstRunLinks::available()) {
            return ['available' => false, 'name' => null, 'saved' => false, 'on' => false];
        }
        $saved = app(FirstRunLinks::class)->current();

        return [
            'available' => true,
            'name' => $saved ?? FirstRunLinks::defaultName($request->getHost(), $named),
            'saved' => $saved !== null,
            'on' => (bool) (FirstRun::peek()?->federation_enabled ?? false),
        ];
    }
}
