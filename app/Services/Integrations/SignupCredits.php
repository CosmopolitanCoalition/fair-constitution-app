<?php

namespace App\Services\Integrations;

use App\Models\User;
use App\Services\Identity\NodeOperators;
use App\Services\Organizations\OrgAccounts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1120: the one owner of every sign-up link to an outside service, and of who gets the credit.
 *
 * Some services pay the owner of a code when a new user signs up through a link with that code.
 * The person who signs up chooses the receiver: the default of the software (codes.json), the owner
 * of this box, an organization, or nobody. "Nobody" is always there and gives the plain link.
 * The receiver that stands first is the choice the person saved, then the default the owner of the
 * box set, then the default of the software. A receiver with no code for the service is left out.
 *
 * No click and no sign-up is recorded, and nothing goes to the receiver. A person gives a code and
 * never an address (SignupProgrammes makes the address and checks its host).
 * This is not OrgReferrals, which is about members who invite members.
 */
final class SignupCredits
{
    /** The kinds of receiver. An organization is written "organization:<id>". */
    public const NOBODY = 'nobody';

    public const DEFAULT = 'default';

    public const NODE = 'node';

    private const ORGANIZATION = 'organization:';

    /** The id of the box in the two tables: a box is one owner with no row of its own. */
    private const BOX = '00000000-0000-0000-0000-000000000000';

    /** The most organizations in one list. */
    private const MOST = 40;

    private const OWNER_ONLY = 'Only the owner of this box does this.';

    private const OFFICERS_ONLY = 'Only an officer of the organization does this.';

    public function __construct(private readonly OrgAccounts $accounts) {}

    private static function ready(): bool
    {
        return Schema::hasTable('signup_credit_codes') && Schema::hasTable('signup_credit_choices');
    }

    // ── The link ─────────────────────────────────────────────────────────────────────────────

    /**
     * What the step "I have no account yet" draws, or null when the service has no known sign-up.
     * With no receiver that has a code, "receivers" is empty and only the plain link is there.
     *
     * Each receiver: key, label, kind, href, paid (does the service pay someone), selected, and
     * "says": the sentences that stand beside the button and are never hidden.
     *
     * @return array{service: string, name: string, href: string, paid: bool, says: list<string>, receivers: list<array<string, mixed>>, terms: ?string}|null
     */
    public function offer(?User $by, string $service): ?array
    {
        $service = Integrations::base($service);
        $plain = SignupProgrammes::plain($service);
        if ($plain === null) {
            return null;
        }
        $name = (string) SignupProgrammes::find($service)['name'];
        $list = [];
        foreach ($this->withCodes($by, $service) as $key => $r) {
            $href = SignupProgrammes::withCode($service, $r['code']);
            if ($href !== null) {
                $list[] = ['key' => $key, 'kind' => $r['kind'], 'label' => $r['label'], 'href' => $href, 'paid' => true, 'says' => self::says($service, $name, $r['label'])];
            }
        }
        if ($list !== []) {
            $list[] = ['key' => self::NOBODY, 'kind' => self::NOBODY, 'label' => __('Nobody'), 'href' => $plain, 'paid' => false,
                'says' => [__('Plain link. :service pays nobody when you sign up here.', ['service' => $name])]];
        }
        $first = $this->first($by, array_column($list, 'key'));
        $list = array_map(fn ($r) => $r + ['selected' => $r['key'] === $first], $list);
        $on = collect($list)->firstWhere('selected', true);

        return ['service' => $service, 'name' => $name, 'href' => $on['href'] ?? $plain, 'paid' => $on['paid'] ?? false, 'says' => $on['says'] ?? [],
            'receivers' => $list, 'terms' => $list === [] ? null : (SignupProgrammes::find($service)['terms'] ?? null)];
    }

    /** The words beside a paid link, in their order. The price stands there only when the terms confirm it. @return list<string> */
    private static function says(string $service, string $name, string $receiver): array
    {
        $gift = SignupProgrammes::said($service, 'new_user');

        return array_values(array_filter([
            __('Paid link.'),
            __('If you sign up here, :service may pay :receiver.', ['service' => $name, 'receiver' => $receiver]),
            SignupProgrammes::find($service)['price_same'] === true ? __('Your price does not change.') : null,
            $gift === null ? null : __('You get :gift.', ['gift' => $gift]),
            __('You can choose another receiver or nobody.'),
        ]));
    }

    /**
     * The receivers that have a working code for a service and that this person may see.
     *
     * @return array<string, array{kind: string, label: string, code: string}>
     */
    private function withCodes(?User $by, string $service): array
    {
        if (! SignupProgrammes::pays($service)) {
            return [];
        }
        $out = [];
        if (($code = SignupProgrammes::defaultCode($service)) !== null) {
            $out[self::DEFAULT] = ['kind' => self::DEFAULT, 'label' => SignupProgrammes::defaultReceiver(), 'code' => $code];
        }
        if (! self::ready()) {
            return $out;
        }
        $own = DB::table('signup_credit_codes')->where('service', $service)->where('owner_type', self::NODE)->where('owner_id', self::BOX)->where('is_on', true)->value('code');
        if ($own !== null) {
            $out[self::NODE] = ['kind' => self::NODE, 'label' => self::boxLabel(), 'code' => (string) $own];
        }
        foreach ($this->organizations($by, $service) as $o) {
            $out[self::ORGANIZATION.$o->owner_id] = ['kind' => 'organization', 'label' => (string) $o->name, 'code' => (string) $o->code];
        }

        return $out;
    }

    /** The codes of the organizations this person belongs to, and of those the owner of the box shows to everybody. */
    private function organizations(?User $by, string $service): array
    {
        if (! Schema::hasTable('organizations')) {
            return [];
        }
        $members = $by !== null && Schema::hasTable('org_memberships');

        return DB::table('signup_credit_codes as c')->join('organizations as o', 'o.id', '=', 'c.owner_id')
            ->where('c.service', $service)->where('c.owner_type', 'organization')->where('c.is_on', true)
            ->where('o.status', '!=', 'dissolved')->when(Schema::hasColumn('organizations', 'deleted_at'), fn ($q) => $q->whereNull('o.deleted_at'))
            ->where(function ($q) use ($by, $members) {
                $q->where('c.shown_to', 'everybody');
                if ($by !== null) {
                    $q->orWhere('o.agent_user_id', (string) $by->id);
                }
                if ($members) {
                    $q->orWhereExists(fn ($m) => $m->selectRaw('1')->from('org_memberships as m')->whereColumn('m.organization_id', 'o.id')
                        ->where('m.user_id', (string) $by->id)->where('m.status', 'active')
                        ->when(Schema::hasColumn('org_memberships', 'deleted_at'), fn ($q) => $q->whereNull('m.deleted_at')));
                }
            })
            ->orderBy('o.name')->orderBy('o.id')->limit(self::MOST)->get(['c.owner_id', 'c.code', 'o.name'])->all();
    }

    /** The receiver that stands first: the choice of the person, the default of the box, the default of the software, then nobody. */
    private function first(?User $by, array $keys): ?string
    {
        if ($keys === []) {
            return null;
        }
        foreach ([$by === null ? null : $this->chosen('person', (string) $by->id), $this->chosen(self::NODE, self::BOX), self::DEFAULT] as $key) {
            if ($key !== null && in_array($key, $keys, true)) {
                return $key;
            }
        }

        return self::NOBODY;
    }

    private static function boxLabel(): string
    {
        $name = Schema::hasTable('instance_settings') ? trim((string) DB::table('instance_settings')->value('instance_name')) : '';

        return $name === '' || $name === 'Unnamed Instance' ? __('the owner of this box') : __('the owner of this box (:name)', ['name' => $name]);
    }

    // ── The choice ───────────────────────────────────────────────────────────────────────────

    /** The receiver the person saved, or null. */
    public function choiceOf(User $by): ?string
    {
        return $this->chosen('person', (string) $by->id);
    }

    /** The default the owner of the box set, or null. */
    public function nodeDefault(): ?string
    {
        return $this->chosen(self::NODE, self::BOX);
    }

    private function chosen(string $type, string $id): ?string
    {
        $row = self::ready() ? DB::table('signup_credit_choices')->where('chooser_type', $type)->where('chooser_id', $id)->first(['receiver', 'organization_id']) : null;

        return $row === null ? null : ($row->receiver === 'organization' ? self::ORGANIZATION.$row->organization_id : (string) $row->receiver);
    }

    /** Keep the receiver for the next time. Null takes the saved choice away. A sentence when it is refused, else null. */
    public function choose(User $by, ?string $receiver): ?string
    {
        // A person may choose only an organization whose code the person can see.
        if ($receiver !== null && str_starts_with($receiver, self::ORGANIZATION) && ! array_key_exists($receiver, $this->seen($by))) {
            return __('Choose a receiver from the list.');
        }

        return $this->keep('person', (string) $by->id, $receiver);
    }

    /** The default receiver of this box, for every person who made no choice. */
    public function setNodeDefault(User $by, ?string $receiver): ?string
    {
        if (! NodeOperators::holds($by)) {
            return __(self::OWNER_ONLY);
        }
        if (! self::ready()) {
            return __('This box needs an update first.');
        }
        if ($receiver !== null && str_starts_with($receiver, self::ORGANIZATION) && ! DB::table('signup_credit_codes')->where('owner_type', 'organization')
            ->where('owner_id', substr($receiver, strlen(self::ORGANIZATION)))->where('shown_to', 'everybody')->exists()) {
            return __('Show this organization to everybody first.');
        }

        // The default of the software is what stands there with no choice of the box.
        return $this->keep(self::NODE, self::BOX, $receiver === self::DEFAULT ? null : $receiver);
    }

    /** Every receiver a person can choose in the settings, for any service: key => label. "Nobody" is always the last. @return array<string, string> */
    public function seen(User $by): array
    {
        $out = [];
        foreach (SignupProgrammes::paying() as $service) {
            $out += array_map(fn ($r) => $r['label'], $this->withCodes($by, $service));
        }

        return $out + [self::NOBODY => __('Nobody')];
    }

    private function keep(string $type, string $id, ?string $receiver): ?string
    {
        if (! self::ready()) {
            return __('This box needs an update first.');
        }
        $of = DB::table('signup_credit_choices')->where('chooser_type', $type)->where('chooser_id', $id);
        if ($receiver === null) {
            $of->delete();

            return null;
        }
        $org = str_starts_with($receiver, self::ORGANIZATION) ? strtolower(substr($receiver, strlen(self::ORGANIZATION))) : null;
        if ($org === null ? ! in_array($receiver, [self::DEFAULT, self::NODE, self::NOBODY], true) : ! Str::isUuid($org)) {
            return __('Choose a receiver from the list.');
        }
        DB::table('signup_credit_choices')->upsert([['id' => (string) Str::uuid(), 'chooser_type' => $type, 'chooser_id' => $id,
            'receiver' => $org === null ? $receiver : 'organization', 'organization_id' => $org, 'created_at' => now(), 'updated_at' => now()]],
            ['chooser_type', 'chooser_id'], ['receiver', 'organization_id', 'updated_at']);

        return null;
    }

    /**
     * Every receiver the owner of the box can make the default: key => label. An organization is there
     * when everybody may see its codes. A receiver with no code yet gives the plain link until it has one.
     *
     * @return array<string, string>
     */
    public function defaults(User $by): array
    {
        $out = SignupProgrammes::defaultReceiver() === '' ? [] : [self::DEFAULT => SignupProgrammes::defaultReceiver()];
        $out[self::NODE] = self::boxLabel();
        foreach ($this->organizationsForOwner($by) ?? [] as $o) {
            if ($o['everybody']) {
                $out[self::ORGANIZATION.$o['id']] = $o['name'];
            }
        }

        return $out + [self::NOBODY => __('Nobody')];
    }

    /**
     * What the page Sign-up credits draws. "owner" is null for a person who does not own the box.
     *
     * @return array<string, mixed>
     */
    public function settings(User $by): array
    {
        $rows = fn (array $list) => array_map(fn ($key, $label) => ['key' => (string) $key, 'label' => $label], array_keys($list), $list);
        $seen = $this->seen($by);
        $choice = $this->choiceOf($by);

        return [
            'ready' => self::ready(),
            // A receiver whose code is gone is no choice any more: the default stands in its place, as in a guide.
            'choice' => $choice !== null && isset($seen[$choice]) ? $choice : null,
            'receivers' => $rows($seen),
            // The same order as in a guide (first): a default of the box with no code gives its place to the default of the software.
            'default_label' => $seen[$this->nodeDefault() ?? self::DEFAULT] ?? $seen[self::DEFAULT] ?? $seen[self::NOBODY],
            'programmes' => array_map(fn (string $s) => ['service' => $s, 'name' => (string) SignupProgrammes::find($s)['name'], 'receiver' => SignupProgrammes::said($s, 'receiver'),
                'new_user' => SignupProgrammes::said($s, 'new_user'), 'terms' => SignupProgrammes::find($s)['terms'], 'checked' => SignupProgrammes::find($s)['checked']], SignupProgrammes::paying()),
            'owner' => ! NodeOperators::holds($by) ? null : [
                'codes' => $this->codes($by, null), 'default' => $this->nodeDefault(), 'defaults' => $rows($this->defaults($by)), 'organizations' => $this->organizationsForOwner($by),
            ],
        ];
    }

    // ── The codes ────────────────────────────────────────────────────────────────────────────

    /** May this person write the code of the box (null) or of an organization? */
    public function mayManage(User $by, ?string $organizationId): bool
    {
        return $organizationId === null ? NodeOperators::holds($by) : $this->accounts->mayManage($by, $organizationId);
    }

    /**
     * The codes of the box (null) or of an organization: one line for each service that can pay.
     * Null when the person does not manage them.
     *
     * @return list<array<string, mixed>>|null
     */
    public function codes(User $by, ?string $organizationId): ?array
    {
        if (! $this->mayManage($by, $organizationId)) {
            return null;
        }
        $rows = self::ready() ? $this->owned($organizationId)->get()->keyBy('service') : collect();

        return array_map(function (string $service) use ($rows) {
            $p = SignupProgrammes::find($service);
            $row = $rows[$service] ?? null;

            return ['service' => $service, 'name' => (string) $p['name'], 'code' => (string) ($row->code ?? ''), 'on' => (bool) ($row->is_on ?? false),
                'shown_to' => (string) ($row->shown_to ?? 'members'), 'where' => SignupProgrammes::said($service, 'code_where'),
                'new_user' => SignupProgrammes::said($service, 'new_user'), 'receiver' => SignupProgrammes::said($service, 'receiver'), 'terms' => $p['terms'], 'checked' => $p['checked']];
        }, SignupProgrammes::paying());
    }

    /** Save the code of the box (null) or of an organization. An empty code takes it away. A sentence when it is refused, else null. */
    public function saveCode(User $by, ?string $organizationId, string $service, string $code, bool $on = true): ?string
    {
        if (! $this->mayManage($by, $organizationId)) {
            return __($organizationId === null ? self::OWNER_ONLY : self::OFFICERS_ONLY);
        }
        if (! self::ready()) {
            return __('This box needs an update first.');
        }
        if (! SignupProgrammes::pays($service)) {
            return __('This service has no programme with a code.');
        }
        $code = trim($code);
        if ($code === '') {
            $this->owned($organizationId)->where('service', $service)->delete();

            return null;
        }
        if (preg_match('~[/:.?&=\s]~', $code) === 1) {
            return __('Write only the code. Do not write the whole address.');
        }
        if (! SignupProgrammes::codeOk($service, $code)) {
            return __('This code does not have the form :service uses.', ['service' => SignupProgrammes::find($service)['name']]);
        }
        // Who sees the codes of an organization is the word of the owner of the box. A changed code and a
        // code for one more service keep it.
        $everybody = $organizationId === null || $this->owned($organizationId)->where('shown_to', 'everybody')->exists();
        DB::table('signup_credit_codes')->upsert([['id' => (string) Str::uuid(), 'service' => $service, 'owner_type' => $organizationId === null ? self::NODE : 'organization',
            'owner_id' => strtolower($organizationId ?? self::BOX), 'code' => $code, 'is_on' => $on, 'shown_to' => $everybody ? 'everybody' : 'members',
            'added_by' => (string) $by->id, 'created_at' => now(), 'updated_at' => now()]],
            ['service', 'owner_type', 'owner_id'], ['code', 'is_on', 'added_by', 'updated_at']);

        return null;
    }

    /**
     * The organizations with a code, for the owner of the box, who decides which ones everybody may see.
     *
     * @return list<array{id: string, name: string, everybody: bool, services: list<string>}>|null
     */
    public function organizationsForOwner(User $by): ?array
    {
        if (! NodeOperators::holds($by)) {
            return null;
        }
        if (! self::ready()) {
            return [];
        }
        $rows = DB::table('signup_credit_codes as c')->join('organizations as o', 'o.id', '=', 'c.owner_id')->where('c.owner_type', 'organization')
            ->where('o.status', '!=', 'dissolved')->when(Schema::hasColumn('organizations', 'deleted_at'), fn ($q) => $q->whereNull('o.deleted_at'))
            ->orderBy('o.name')->orderBy('c.service')->limit(self::MOST * 10)->get(['c.owner_id', 'c.service', 'c.shown_to', 'o.name']);

        return $rows->groupBy('owner_id')->map(fn ($g, $id) => ['id' => (string) $id, 'name' => (string) $g[0]->name,
            'everybody' => $g->every(fn ($r) => $r->shown_to === 'everybody'), 'services' => $g->map(fn ($r) => (string) (SignupProgrammes::find((string) $r->service)['name'] ?? $r->service))->all()])->values()->all();
    }

    /** The owner of the box shows the codes of an organization to everybody, or to its members only. */
    public function showToEverybody(User $by, string $organizationId, bool $everybody): ?string
    {
        if (! NodeOperators::holds($by)) {
            return __(self::OWNER_ONLY);
        }
        $n = self::ready() && Str::isUuid($organizationId) ? $this->owned($organizationId)->update(['shown_to' => $everybody ? 'everybody' : 'members', 'updated_at' => now()]) : 0;
        if ($n === 0) {
            return __('This organization has no code here.');
        }
        // A default of the box that only members can see would be no default.
        if (! $everybody && $this->nodeDefault() === self::ORGANIZATION.strtolower($organizationId)) {
            $this->keep(self::NODE, self::BOX, null);
        }

        return null;
    }

    private function owned(?string $organizationId): \Illuminate\Database\Query\Builder
    {
        return DB::table('signup_credit_codes')->where('owner_type', $organizationId === null ? self::NODE : 'organization')->where('owner_id', strtolower($organizationId ?? self::BOX));
    }
}
