<?php

namespace App\Services\FirstStart;

use App\Models\InstanceSettings;
use App\Models\User;
use App\Services\Auth\Passkeys;
use App\Services\Household\HomeHousehold;
use App\Services\Household\HouseholdKit;
use App\Services\Node\FirstRun;
use App\Services\Node\FirstRunLinks;
use App\Services\Node\NodeKits;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;

/**
 * First start (lane S4), the screens "Your name", "First person", "Your home" and "Your box is ready".
 * Each job has one owner and this class only joins them:
 *   the owner account     OwnerAccount::make
 *   the household of one  HomeHousehold::ensure (rename through HouseholdKit::rename)
 *   what you want         FirstStartUses::apply
 *   your places           PersonPlaces::save
 *   the box record        FirstRun (instance_settings.first_run)
 */
class WhoWhere
{
    /** The answers of "Your home". */
    public const MEMBER = ['live', 'guest', 'nohome'];

    public function __construct(
        private readonly OwnerAccount $owners,
        private readonly FirstRun $firstRun,
    ) {}

    /**
     * Who may call the first-start reads before signing in: the first visitor of a box with no
     * account. After that, a signed-in person.
     */
    public static function mayRead(Request $request): bool
    {
        return $request->user() !== null || FirstRun::firstVisitor();
    }

    /** The facts the "Who" screen opens with. Reads only. */
    public function whoProps(Request $request): array
    {
        $settings = FirstRun::available() ? FirstRun::peek() : null;

        return [
            'has_owner' => ! OwnerAccount::open(),
            'signed_in' => $request->user() !== null,
            'box_name' => $settings !== null && FirstRun::named($settings) ? (string) $settings->instance_name : '',
            'sign_in_ways' => OwnerAccount::SIGN_IN,
            'known' => $this->known(),
            'home' => $request->user() === null ? null : app(\App\Services\Satellite\OwnBox::class)->linkedHousehold($request->user()),
            'place' => $request->user() !== null && $this->isOwner($request->user()) && $settings !== null ? (FirstRun::record($settings)['linked_place'] ?? null) : null,
        ];
    }

    /** The person a linked box offers for this new box: the name and the box only (OwnPerson). */
    private function known(): ?array
    {
        $p = app(\App\Services\Satellite\OwnPerson::class)->find();

        return $p === null ? null : ['name' => $p['name'], 'box' => $p['box']];
    }

    /**
     * "Go on as <name>": the person of a linked box becomes the person of this box, and the two boxes are linked as
     * boxes of that person. The facts come from the linked box again here, never from the page.
     */
    public function goOnAs(Request $request, string $boxName, ?string $timezone): array
    {
        $p = app(\App\Services\Satellite\OwnPerson::class)->find();
        if ($p === null) {
            throw new HttpResponseException(response()->json(['error' => __('The linked box did not answer. Try again, or type your name.')], 409));
        }
        // The sign-in makes the household, and it is the same one as on the linked box.
        HomeHousehold::$from = ['id' => $p['household_id'], 'name' => $p['household']];
        try {
            $made = $this->who($request, ['name' => $p['name'], 'email' => $p['email'], 'box_name' => $boxName, 'sign_in' => 'pair',
                'timezone' => $p['timezone'] !== '' ? $p['timezone'] : $timezone]);
            app(HomeHousehold::class)->ensure((string) $request->user()->id);
        } finally {
            HomeHousehold::$from = null;
        }
        // "Where is this box" offers the place of the linked box first.
        if ($p['place_id'] !== '' && FirstRun::available()) {
            $this->firstRun->remember(['linked_place' => ['label' => $p['place'], 'jurisdiction_id' => $p['place_id'], 'box' => $p['box']]]);
        }
        // A box that does not answer at this moment gets the request later (JoinLinks::resend).
        $problem = rescue(fn () => app(\App\Services\Satellite\OwnBox::class)->ask($request->user(), $p['peer_id']), null, true);

        return $made + ['known' => true, 'link_problem' => $problem];
    }

    /**
     * "Your name" and "First person": makes the first person and owner, and names the box.
     * Only while the box has no owner. The box name is the person's own text.
     *
     * @param  array{name: string, box_name: string, sign_in: string, email?: ?string, password?: ?string, timezone?: ?string}  $data
     * @return array{user_id: string, name: string, box_name: string, sign_in: string, placeholder_email: bool}
     */
    public function who(Request $request, array $data): array
    {
        if (FirstRun::wizardRunning()) {
            throw new HttpResponseException(response()->json(['error' => __('The community setup is running on this box.')], 409));
        }
        $owner = $this->owners->make($request, $data);

        $settings = InstanceSettings::current();
        $boxName = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $data['box_name']) ?? ''), 0, 120);
        if ($settings->instance_name !== $boxName) {
            $settings->instance_name = $boxName;
            $settings->save();
        }
        // W-0612: the first start names the node for other nodes and turns links on, the same step the
        // older account page (S1.3) runs. The link name comes from the box address, the machine or the box name.
        // A box that cannot make its node key still goes on: links can be turned on later on the node page.
        try {
            app(FirstRunLinks::class)->turnOn($request->getHost(), $boxName, (string) $owner->id);
        } catch (\Throwable) {
            // Nothing: the first start never stops on the link step.
        }
        if (FirstRun::available()) {
            $this->firstRun->remember(['owner_sign_in' => (string) $data['sign_in']]);
            $this->firstRun->profileDone(InstanceSettings::current());
        }

        return [
            'user_id' => (string) $owner->id,
            'name' => (string) $owner->name,
            'box_name' => $boxName,
            'sign_in' => (string) $data['sign_in'],
            'placeholder_email' => OwnerAccount::placeholderEmail((string) $owner->email),
        ];
    }

    /**
     * "Your home": the person's household of one, made once (ruling 2026-11-02: Individual is
     * the default, Community is optional). A person who lives here may name it.
     *
     * @return array{member: string, household: array{id: string, name: string}, just_you: bool}
     */
    public function home(User $user, string $member, ?string $householdName = null): array
    {
        $homes = app(HomeHousehold::class);
        $household = $homes->ensure((string) $user->id);

        // On the second box of a person the household has its name already.
        $name = trim((string) $householdName) ?: (string) (app(\App\Services\Satellite\OwnBox::class)->linkedHousehold($user)['name'] ?? '');
        if ($member === 'live' && $name !== '' && $name !== (string) $household->name) {
            $problem = app(HouseholdKit::class)->rename((string) $user->id, (string) $household->id, $name);
            if ($problem !== null) {
                throw new HttpResponseException(response()->json(['error' => __($problem)], 422));
            }
            $household = $homes->ensure((string) $user->id);
        }

        if ($this->isOwner($user)) {
            $this->firstRun->remember(['member' => $member]);
        }

        return [
            'member' => $member,
            'household' => ['id' => (string) $household->id, 'name' => (string) $household->name],
            'just_you' => rescue(fn () => $homes->justYou((string) $household->id), true, false),
        ];
    }

    /**
     * How the owner signs in next time. A passkey that was chosen and not added (the person
     * cancelled, or the computer has none) leaves this device signed in, and the page says that.
     */
    private function signIn(User $user, string $chosen): string
    {
        if ($chosen !== 'passkey') {
            return $chosen;
        }

        return rescue(fn () => app(Passkeys::class)->count((string) $user->id) > 0, false, false) ? 'passkey' : 'pair';
    }

    /**
     * "Your box is ready": what is on inside the box. Reads only.
     *
     * @return array<string, mixed>
     */
    public function summary(User $user): array
    {
        $settings = FirstRun::available() ? FirstRun::peek() : null;
        $record = $settings === null ? [] : FirstRun::record($settings);
        $uses = FirstStartUses::stored();
        $kits = array_values(array_map(fn ($r) => $r['id'], array_filter(app(NodeKits::class)->rows(), fn ($r) => $r['on'] && empty($r['dormant']))));
        $household = rescue(fn () => app(HomeHousehold::class)->ensure((string) $user->id), null, false);

        return [
            'box_name' => $settings !== null && FirstRun::named($settings) ? (string) $settings->instance_name : '',
            'person' => (string) $user->name,
            'sign_in' => $this->signIn($user, (string) ($record['owner_sign_in'] ?? '')),
            'uses' => $uses,
            'steps' => FirstStartUses::steps($uses),
            'kits_on' => $kits,
            'household' => $household === null ? null : ['id' => (string) $household->id, 'name' => (string) $household->name],
            'places' => app(PersonPlaces::class)->list($user),
            'box_place' => $record['box_place'] ?? null,
        ];
    }

    /** True when the person is the owner of this box. */
    public function isOwner(User $user): bool
    {
        return FirstStart::isOwner($user);
    }
}
