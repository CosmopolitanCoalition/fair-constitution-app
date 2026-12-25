<?php

namespace App\Services\Assistant;

use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Models\User;
use App\Services\Household\Households;
use App\Services\Node\NodeChoices;
use App\Services\Node\NodeKits;
use App\Services\RoleService;
use App\Support\NodeCatalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0516, W-0522 - the one permission check of the assistant. Every tool call and every read of
 * a store by the assistant passes here, at the moment of the call. Nothing is remembered between calls.
 *
 * The assistant is always the person's own. It never holds more than the person does. A call is
 * allowed only when all of these say yes:
 *  1. The kit the tool belongs to is on for this node.
 *  2. The node operator has not forbidden the tool, and on a shared display the household has
 *     not switched it off. The tool catalog (ToolCatalog) owns the tool list and these switches (W-0525).
 *  3. The person holds, right now, a role of the toolkit the tool belongs to. Roles are derived
 *     from facts on each call, so a role that ended a minute ago refuses the next call.
 *  4. The person has not switched the tool off, alone or with its toolkit.
 *  5. The policy of the store the tool reads or writes allows it. A store is one of five classes:
 *     owner-only, household-shared, organization, community, public. For a store of a household or
 *     an organization, StorePolicy resolves the rest: what the person is to that owner now, the
 *     audience the owner set, and the rule for after the relationship ends.
 *  6. The person gave the assistant the right (read or write) on that store.
 *
 * A refusal has a plain sentence, and a refused call is recorded in assistant_refusals.
 * A tool that needs approval is allowed only as a request for approval.
 */
class AssistantAccess
{
    /** The classes of store policy, nearest first. */
    public const CLASSES = ['owner-only', 'household-shared', 'organization', 'community', 'public'];

    /**
     * The roles that open each toolkit. One of them is enough. R-01 is every signed-in person.
     * The household toolkit also needs a membership, which the store policy checks.
     * These are the role toolkits. The switch groups of the tool catalog are a different list.
     */
    public const TOOLKIT_ROLES = [
        'personal' => ['R-01'],
        'household' => ['R-01'],
        'organization' => ['R-23', 'R-24', 'R-25', 'R-26', 'R-27', 'R-28', 'R-31'],
        'community' => ['R-03'],
        // Lane role-rail: the tools of a person who holds a legislature seat or a place in its work now.
        'legislature' => ['R-09', 'R-10', 'R-11', 'R-12', 'R-13'],
    ];

    /** The kit of the node each toolkit belongs to. */
    private const TOOLKIT_KITS = ['personal' => 'individual', 'household' => 'household', 'organization' => 'organization', 'community' => 'community', 'legislature' => 'community'];

    /** The household store a tool also reads, beside the person's own store. */
    public const SHARED_STORES = ['agenda' => 'household_calendar', 'tasks' => 'household_calendar', 'journal' => 'household_notes'];

    /** The switches above the person, and the reason each one gives. */
    private const SWITCH_REASONS = ['kit' => 'kit-off', 'node' => 'node-forbids', 'household' => 'household-off'];

    /** How long a recorded refusal is kept. */
    private const KEEP_DAYS = 90;

    public function __construct(
        private readonly NodeChoices $choices,
        private readonly ?NodeKits $kits = null,
        private readonly ?ResolvesRoles $roles = null,
        private readonly ?Households $households = null,
        private readonly ?ToolCatalog $catalog = null,
        private readonly ?StorePolicy $policy = null,
    ) {}

    /** Whether the refusal table has the owner columns. Read once for each instance. */
    private ?bool $ownerColumns = null;

    /** The catalog made here when none was given. Kept, so one request reads the switches once. */
    private ?ToolCatalog $made = null;

    /** The tool catalog, which owns the switches. It is made on first use when none was given. */
    private function catalog(): ToolCatalog
    {
        return $this->catalog ?? ($this->made ??= app(ToolCatalog::class));
    }

    /**
     * One tool call for a signed-in person. The answer carries the permit the handler needs, or the
     * sentence to say. A refusal is recorded.
     * $householdId is set for a turn on that household's shared display. Its switches then apply too.
     * $session is set for a turn of a named or shared assistant (W-1113). Its tool list then applies too.
     *
     * @return array<string, mixed>  the decision, plus text (string) and permit (?Permit)
     */
    public function call(string $userId, string $toolId, string $surface = 'assistant', ?string $householdId = null, ?Sessions\SessionScope $session = null): array
    {
        $d = $this->decide($userId, $toolId, $householdId, $session);
        if (! $d['allowed']) {
            // Lane sec-injection (W-0657): a tool that is not in the catalog is recorded under the name that was asked for,
            // so the record shows what a model tried to call after it read outside text.
            $this->record($userId, null, ['tool' => $d['tool'] ?? ($toolId !== '' ? $toolId : null)] + $d, $surface);

            return $d + ['text' => self::sentence($d['reason']), 'permit' => null];
        }
        if ($session !== null && $session->shared() && $session->readsHousehold($toolId)) {
            // W-1113: other people read the answer. The call reads what this one household shares, as a call of a guest does, and no row of the person.
            return $d + ['text' => '', 'permit' => new Permit(null, $toolId, 'read', [$session->ownerId], [], true, $this->lockedView(null, true))];
        }
        // The call runs. A shared store that an owner's policy leaves out of it is recorded, so the person reads why.
        if (($sharedId = self::SHARED_STORES[$toolId] ?? null) !== null) {
            $this->recordWithheld($userId, $toolId, $sharedId, $surface);
        }
        // W-0517: the shared stores this call reads are marked for the turn, so a note kept in the turn names its source.
        $this->markStores($userId, $toolId, $d);

        return $d + ['text' => '', 'permit' => new Permit($userId, $toolId, (string) $d['need'], $d['households'], $d['writable'], false, $this->lockedView($userId, $householdId !== null))];
    }

    /**
     * Marks, for the turn, the shared stores a call that runs may read: the store of the owner the
     * policy answered for, and the shared rows of each household the tool reads beside the person's own.
     *
     * @param  array<string, mixed>  $d  the decision of the call
     */
    private function markStores(string $userId, string $toolId, array $d): void
    {
        try {
            $turn = app(\App\Services\Assistant\Memory\StoreTurn::class);
            if (($sharedId = self::SHARED_STORES[$toolId] ?? null) !== null) {
                foreach ((array) ($d['households'] ?? []) as $householdId) {
                    $turn->mark($sharedId, 'household', (string) $householdId);
                }
            }
            $tool = self::tool($toolId);
            $store = $tool !== null && ($tool['store'] ?? null) !== null ? self::store((string) $tool['store']) : null;
            $p = $store !== null ? $this->policyFor($userId, $store, (string) ($d['need'] ?? 'read')) : null;
            if ($p !== null && $p['allowed'] && $p['owner_id'] !== null && in_array($p['owner_kind'], StorePolicy::OWNER_KINDS, true)) {
                $turn->mark((string) $store['id'], (string) $p['owner_kind'], (string) $p['owner_id']);
            }
        } catch (\Throwable) {
            // The call still runs. A note kept in this turn then names no source store.
        }
    }

    /**
     * One tool call for a guest on a shared display. A guest has no account and no roles. A guest
     * reads what the household shares and nothing else. A call that would change or save is refused.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>  the decision, plus text (string) and permit (?Permit)
     */
    public function callAsGuest(string $householdId, string $toolId, array $args = [], string $surface = 'display'): array
    {
        // The node and the household head switch tools for the shared display. A guest has no switches of their own.
        $by = $this->catalog()->state($toolId, null, $householdId)['by'];
        if (isset(self::SWITCH_REASONS[$by])) {
            $d = $this->no(self::SWITCH_REASONS[$by], self::tool($toolId));
            $this->record(null, $householdId, $d, $surface);

            return $d + ['text' => __('That is switched off on this display.'), 'permit' => null];
        }
        $d = $this->decideGuest($toolId, $args);
        if (! $d['allowed']) {
            $this->record(null, $householdId, $d, $surface);

            return $d + ['text' => self::sentence($d['reason']), 'permit' => null];
        }
        // The household's policy for the store applies to a guest too (W-0522). A store kept for the head, or for nobody, is closed to a guest.
        $sharedId = self::SHARED_STORES[$toolId] ?? null;
        if ($this->policy !== null && $sharedId !== null && ! rescue(fn () => $this->policy->guestReads($householdId, $sharedId), false, false)) {
            $d = ['owner_kind' => 'household', 'owner_id' => $householdId] + $this->no('owner-not-shared', self::tool($toolId), self::store($sharedId));
            $this->record(null, $householdId, $d, $surface);

            return $d + ['text' => self::sentence($d['reason']), 'permit' => null];
        }

        return $d + ['text' => '', 'permit' => new Permit(null, $toolId, 'read', [$householdId], [], true, $this->lockedView(null, true))];
    }

    /**
     * Lane locked-assistant (W-0608): what a tool call may know about the person's locked area.
     * Every permit carries it, so every handler leaves locked items out while the area is closed.
     * A turn on a shared display and a guest turn are always closed. When the lock cannot be
     * asked, the view reads nothing that could be locked.
     */
    private function lockedView(?string $userId, bool $shared): Locked\LockedView
    {
        try {
            return app(Locked\LockedAnswers::class)->view($userId, $shared);
        } catch (\Throwable) {
            return Locked\LockedView::sealed($userId);
        }
    }

    /**
     * The decision for a guest on a shared display. No database is read.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function decideGuest(string $toolId, array $args = []): array
    {
        $tool = self::tool($toolId);
        $sharedId = self::SHARED_STORES[$toolId] ?? null;
        $shared = $sharedId !== null ? self::store($sharedId) : null;
        if ($tool === null || $shared === null) {
            // The tool has no shared store. A read would show a member's own data. Anything else would change it.
            return $this->no(($tool['class'] ?? 'W') === 'R' ? 'guest-not-shared' : 'guest-read-only', $tool);
        }
        if ($this->kits !== null && ! $this->kits->storeOn($sharedId)) {
            return $this->no('kit-off', $tool, $shared);
        }
        // The agenda only reads. The other shared tools read when the action is "list".
        $need = $toolId === 'agenda' || ($args['action'] ?? null) === 'list' ? 'read' : 'write';
        $no = self::classRule(self::storeClass($shared), $need, ['display_guest' => true]);
        if ($no !== null) {
            return $this->no($no, $tool, $shared);
        }

        return $this->yes('ok', $tool, $shared, 'read', false);
    }

    /**
     * May the assistant run this tool for this person right now? Nothing is recorded here, so the
     * tool list a model is shown can ask as often as it needs.
     * $householdId is set for a turn on that household's shared display. Its switches then apply too.
     * $session is set for a turn of a named or shared assistant (W-1113). It can only refuse: every other step below still decides.
     *
     * @return array<string, mixed>  allowed, needs_approval, reason, tool, store, class, toolkit, need, households, writable
     */
    public function decide(string $userId, string $toolId, ?string $householdId = null, ?Sessions\SessionScope $session = null): array
    {
        $tool = self::tool($toolId);
        if ($session !== null && $tool !== null && ($no = $session->refusal($tool)) !== null) {
            return $this->no($no, $tool);
        }
        // The switches above the person, in order: the kit of the node (W-0533), the node, then the household (W-0525).
        $by = $this->catalog()->state($toolId, null, $householdId)['by'];
        if (isset(self::SWITCH_REASONS[$by])) {
            return $this->no(self::SWITCH_REASONS[$by], $tool);
        }
        // The roles are derived now. A role the person no longer holds opens nothing (W-0516).
        if ($tool !== null && ($no = $this->roleRefusal($userId, self::toolkitOf($tool))) !== null) {
            return $this->no($no, $tool);
        }
        $choices = $this->choicesFor($userId);
        $store = $tool !== null && ($tool['store'] ?? null) !== null ? self::store((string) $tool['store']) : null;
        $d = $this->decideFrom($choices, $toolId, $store !== null ? $this->who($userId, self::storeClass($store)) : []);
        if (! $d['allowed']) {
            return $d;
        }
        // The store of a household or an organization: the owner's policy and the person's relationship decide (W-0522).
        if ($store !== null && ($p = $this->policyFor($userId, $store, (string) $d['need'])) !== null && ! $p['allowed']) {
            return self::owner($p) + $this->no($p['reason'], $tool, $store);
        }
        // The shared rows a tool reads beside the person's own: only from households the person is in now.
        if (($sharedId = self::SHARED_STORES[$toolId] ?? null) !== null) {
            $d['households'] = $this->households($userId, $sharedId, false, $choices);
            $d['writable'] = $d['households'] === [] ? [] : $this->households($userId, $sharedId, true, $choices);
            if ($session !== null && $session->shared() && (! in_array($session->ownerId, $d['households'], true)
                // Every member reads the answer, so a store the head keeps for the officers is not read here either.
                || ($this->policy !== null && ! rescue(fn () => $this->policy->guestReads($session->ownerId, $sharedId), false, false)))) {
                return ['owner_kind' => 'household', 'owner_id' => $session->ownerId] + $this->no('owner-not-shared', $tool, self::store($sharedId));
            }
        }

        return $d;
    }

    /**
     * The part of the decision that needs no database: the tool, the person's switches, the store
     * policy and the rights on the store.
     *
     * @param  array<string, array<string, mixed>>  $choices  the person's saved choices
     * @param  array{member?: bool, guest?: bool, display_guest?: bool}  $who  what the person is to the store's owner
     * @return array<string, mixed>
     */
    public function decideFrom(array $choices, string $toolId, array $who = []): array
    {
        $tool = self::tool($toolId);
        if ($tool === null) {
            return $this->no('unknown-tool');
        }
        // The catalog reports a tool with no handler as not built, whatever its row claims.
        if ($tool['status'] === 'not_built') {
            return $this->no('not-built', $tool);
        }
        // The person switched the tool off, alone or with its toolkit.
        if (ToolCatalog::personOff(is_array($choices['tools'] ?? null) ? $choices['tools'] : [], $toolId)) {
            return $this->no('switched-off', $tool);
        }

        $storeId = $tool['store'] ?? null;
        $need = $tool['class'] === 'R' ? 'read' : 'write';
        $needsApproval = $tool['class'] === 'A';
        if ($storeId === null) {
            return $this->yes('no-store', $tool, null, $need, $needsApproval);
        }

        $store = self::store($storeId);
        if ($store === null) {
            return $this->no('unknown-store', $tool);
        }
        $no = $this->storeRefusal($choices, $store, $need, $who);
        if ($no !== null) {
            return $this->no($no, $tool, $store);
        }

        return $this->yes('ok', $tool, $store, $need, $needsApproval);
    }

    /**
     * May the assistant read (or write) this store for this person right now? For the spoken
     * commands and the screen context, which read a store without a catalog tool.
     * $ownerId names one household or organization. Without it, one owner that allows the call is enough.
     * The answer for a shared owner also carries owner_kind, owner_id, relation, audience, after and until.
     *
     * @param  'read'|'quote'|'write'  $need
     * @return array<string, mixed>
     */
    public function decideStore(string $userId, string $storeId, string $need = 'read', ?string $ownerId = null): array
    {
        $store = self::store($storeId);
        if ($store === null) {
            return $this->no('unknown-store');
        }
        if ($this->kits !== null && ! $this->kits->storeOn($storeId)) {
            return $this->no('kit-off', null, $store);
        }
        $class = self::storeClass($store);
        if (($no = $this->roleRefusal($userId, self::toolkitOfClass($class))) !== null) {
            return $this->no($no, null, $store);
        }
        $choices = $this->choicesFor($userId);
        // The store of a household or an organization: StorePolicy resolves the owner, the relationship, the audience and the after rule.
        if (($p = $this->policyFor($userId, $store, $need, $ownerId)) !== null) {
            if (! $p['allowed']) {
                return self::owner($p) + $this->no($p['reason'], null, $store);
            }
            if (! in_array($need, self::rights($choices, $store), true)) {
                return self::owner($p) + $this->no("missing-right-{$need}", null, $store);
            }

            return self::owner($p) + $this->yes($p['reason'], null, $store, $need, false);
        }
        $no = $this->storeRefusal($choices, $store, $need, $this->who($userId, $class));
        if ($no !== null) {
            return $this->no($no, null, $store);
        }

        return $this->yes('ok', null, $store, $need, false);
    }

    /** True when the assistant may read this store for this person now. Nothing is recorded. */
    public function reads(string $userId, string $storeId): bool
    {
        return $this->decideStore($userId, $storeId, 'read')['allowed'];
    }

    /**
     * The sentence to say when the assistant may not use this store now, or null when it may.
     * A refusal is recorded.
     *
     * @param  'read'|'write'  $need
     */
    public function refusal(string $userId, string $storeId, string $need = 'read', string $surface = 'voice', ?string $ownerId = null): ?string
    {
        $d = $this->decideStore($userId, $storeId, $need, $ownerId);
        if ($d['allowed']) {
            return null;
        }
        $this->record($userId, null, $d, $surface);

        return self::sentence($d['reason']);
    }

    /**
     * The households whose shared rows the assistant may read for this person now, or may change
     * when $writable is set. Empty when the household kit is off, when the person took the right
     * away, or when the person is in no household. A member with the guest role reads only.
     *
     * @param  array<string, array<string, mixed>>|null  $choices  the person's saved choices, when already read
     * @return list<string>
     */
    public function households(string $userId, string $storeId, bool $writable = false, ?array $choices = null): array
    {
        $store = self::store($storeId);
        if ($store === null || $this->households === null || self::storeClass($store) !== 'household-shared') {
            return [];
        }
        if ($this->kits !== null && ! $this->kits->storeOn($storeId)) {
            return [];
        }
        $rights = self::rights($choices ?? $this->choicesFor($userId), $store);
        if (! in_array('read', $rights, true) || ($writable && ! in_array('write', $rights, true))) {
            return [];
        }

        // The policy of each household decides which of the person's households share this store with them.
        return $this->policy !== null ? $this->policy->households($userId, $storeId, $writable) : $this->households->ids($userId, $writable);
    }

    /**
     * The toolkits the person holds right now: the kit is on and a role of the toolkit is held.
     *
     * @return list<string>
     */
    public function toolkits(string $userId): array
    {
        $held = [];
        $roles = null;
        foreach (self::TOOLKIT_ROLES as $toolkit => $needed) {
            if ($this->kits !== null && ! $this->kits->on(self::TOOLKIT_KITS[$toolkit])) {
                continue;
            }
            // The roles are read once for this answer, and only when a toolkit needs more than an account.
            if (in_array('R-01', $needed, true) || array_intersect($needed, $roles ??= $this->rolesNow($userId)) !== []) {
                $held[] = $toolkit;
            }
        }

        return $held;
    }

    /**
     * The newest refused calls of one person, for their own page.
     *
     * @return list<array{tool: ?string, store: ?string, reason: string, text: string, surface: string, at: string, owner_kind: ?string, owner: ?string}>
     */
    public function refusals(string $userId, int $limit = 20): array
    {
        try {
            $rows = DB::table('assistant_refusals')->where('user_id', $userId)->orderByDesc('created_at')->limit(max(1, min(100, $limit)))->get();
            $names = $this->ownerNames($rows->all());

            return $rows->map(fn ($r) => ['tool' => $r->tool, 'store' => $r->store, 'reason' => (string) $r->reason, 'text' => self::sentence((string) $r->reason),
                'surface' => (string) $r->surface, 'at' => Carbon::parse((string) $r->created_at)->toIso8601String(),
                'owner_kind' => $r->owner_kind ?? null, 'owner' => $names[($r->owner_kind ?? '').':'.($r->owner_id ?? '')] ?? null])->all();
        } catch (\Throwable) {
            // A node that has not run the database update yet has no record to show.
            return [];
        }
    }

    /** The policy class of a store, from who owns it and who may see it. */
    public static function storeClass(array $store): string
    {
        return match ($store['owner'] ?? null) {
            'individual' => 'owner-only',
            'household' => 'household-shared',
            'organization' => 'organization',
            'community' => ($store['audience'] ?? null) === 'public' ? 'public' : 'community',
            default => 'unknown',
        };
    }

    /**
     * The rule of one store class. Returns the reason for a refusal, or null when the class allows it.
     *
     * owner-only: the person's own assistant only. A guest on a shared display never.
     * household-shared: a member reads and writes. A member with the guest role reads only.
     *   A guest on a shared display reads only. A person who is not a member gets nothing.
     * organization: a person who holds an organization role reads. Writing waits for the officers' policy.
     * community: a resident reads and quotes. The assistant never writes the community record.
     * public: everyone reads and quotes. The assistant never writes it.
     *
     * @param  'read'|'quote'|'write'  $need
     * @param  array{member?: bool, guest?: bool, display_guest?: bool}  $who
     */
    public static function classRule(string $class, string $need, array $who = []): ?string
    {
        $displayGuest = ! empty($who['display_guest']);

        return match ($class) {
            'owner-only' => $displayGuest ? 'guest-not-shared' : null,
            'household-shared' => match (true) {
                $displayGuest => $need === 'read' ? null : 'guest-read-only',
                empty($who['member']) => 'not-a-member',
                ! empty($who['guest']) && $need !== 'read' => 'guest-read-only',
                default => null,
            },
            'organization' => match (true) {
                $displayGuest => 'guest-not-shared',
                $need === 'write' => 'owner-policy-not-set',
                default => null,
            },
            'community' => match (true) {
                $displayGuest => 'guest-not-shared',
                $need === 'write' => 'community-read-only',
                default => null,
            },
            'public' => $need === 'write' ? 'community-read-only' : null,
            default => 'unknown-store',
        };
    }

    /** The toolkit a tool belongs to: the role toolkit it names, else the toolkit of the store it uses. A tool with no store is personal. */
    public static function toolkitOf(array $tool): string
    {
        // A tool that names a role toolkit belongs to it, whatever store it reads (W-0516).
        if (isset($tool['role_toolkit']) && isset(self::TOOLKIT_ROLES[(string) $tool['role_toolkit']])) {
            return (string) $tool['role_toolkit'];
        }
        $store = ($tool['store'] ?? null) !== null ? self::store((string) $tool['store']) : null;

        return $store === null ? 'personal' : self::toolkitOfClass(self::storeClass($store));
    }

    /** A public store needs no role beyond an account, so it is in the personal toolkit. */
    private static function toolkitOfClass(string $class): string
    {
        return match ($class) {
            'household-shared' => 'household',
            'organization' => 'organization',
            'community' => 'community',
            default => 'personal',
        };
    }

    /** The plain sentence for a refusal. */
    public static function sentence(string $reason): string
    {
        return match (true) {
            $reason === 'switched-off' => __('You switched that tool off.'),
            $reason === 'kit-off' => __('That is switched off on this box.'),
            $reason === 'node-forbids' => __('This box does not allow that tool.'),
            $reason === 'household-off' => __('Your household switched that tool off on this display.'),
            str_starts_with($reason, 'missing-right') => __('You have not given the assistant that right on this store. Change it under Datastores and permissions.'),
            $reason === 'role-not-held' => __('You do not hold the role that this needs right now.'),
            $reason === 'not-a-member' => __('You are not a member of a household that shares this.'),
            $reason === 'guest-read-only' => __('Guest mode reads only. Nothing is changed or saved.'),
            $reason === 'guest-not-shared' => __('Guest mode shows only what the household shares. That is not shared with guests.'),
            $reason === 'owner-policy-not-set' => __('That store belongs to a shared owner, and its policy is not set yet.'),
            $reason === 'community-read-only' => __('The assistant reads the community record. It does not change it.'),
            $reason === 'vault-is-never-read' => __('The assistant never reads the secret vault.'),
            // Lane role-rail: the reasons of the datastore policy (StorePolicy).
            $reason === 'not-an-org-member' => __('You are not a member of that organization.'),
            $reason === 'not-a-resident' => __('You are not a resident of that community.'),
            $reason === 'owner-not-shared' => __('The owner of that store does not share it with you.'),
            $reason === 'relationship-ended' => __('You are no longer a member there. Your access ended when you left.'),
            $reason === 'sealed-until-released' => __('You are no longer a member there. That store is sealed until its owner releases it.'),
            $reason === 'former-read-only' => __('You are no longer a member there. You can read what was there when you left. You cannot change it.'),
            // W-1113: the reasons of a named or shared assistant (Sessions\SessionScope).
            $reason === 'not-this-assistant' => __('That tool is not in the list of this assistant. Whoever manages the assistant sets the list.'),
            $reason === 'shared-private' => __('Other people read this conversation, so I do not use that here. Ask your own assistant.'),
            default => __('That is not available yet.'),
        };
    }

    /**
     * The store part of a decision: the vault, the class rule, then the right the person gave.
     *
     * @param  array<string, array<string, mixed>>  $choices
     * @param  array<string, mixed>  $store
     * @param  array{member?: bool, guest?: bool, display_guest?: bool}  $who
     */
    private function storeRefusal(array $choices, array $store, string $need, array $who): ?string
    {
        if ($store['id'] === 'vault') {
            return 'vault-is-never-read';
        }
        if (($no = self::classRule(self::storeClass($store), $need, $who)) !== null) {
            return $no;
        }

        return in_array($need, self::rights($choices, $store), true) ? null : "missing-right-{$need}";
    }

    /**
     * The rights the assistant holds on a store: the person's own choice, else the catalog default.
     *
     * @param  array<string, array<string, mixed>>  $choices
     * @param  array<string, mixed>  $store
     * @return list<string>
     */
    private static function rights(array $choices, array $store): array
    {
        return array_values((array) ($choices['stores']['stores'][$store['id']]['assistant'] ?? $store['assistant']));
    }

    /**
     * What the person is to the owner of a store of this class, read now.
     *
     * @return array{member?: bool, guest?: bool}
     */
    private function who(string $userId, string $class): array
    {
        if ($class !== 'household-shared' || $this->households === null) {
            return [];
        }
        $in = $this->households->ids($userId);

        return ['member' => $in !== [], 'guest' => $in !== [] && $this->households->ids($userId, true) === []];
    }

    /** The reason a toolkit is closed to the person right now, or null when a role of it is held. */
    private function roleRefusal(string $userId, string $toolkit): ?string
    {
        $needed = self::TOOLKIT_ROLES[$toolkit] ?? [];
        if (in_array('R-01', $needed, true)) {
            // Every signed-in person holds R-01. No facts are read for it.
            return null;
        }

        return array_intersect($needed, $this->rolesNow($userId)) === [] ? 'role-not-held' : null;
    }

    /**
     * The roles the person holds at this moment. The remembered derivation is dropped first, so a
     * long-running worker never answers from a role that has ended. When the roles cannot be read,
     * the person holds none here and the call is refused.
     *
     * @return list<string>
     */
    private function rolesNow(string $userId): array
    {
        if ($this->roles === null) {
            return ['R-01'];
        }
        try {
            app(RoleService::class)->flushUser($userId);
            $user = User::query()->find($userId);

            return $user ? $this->roles->rolesFor($user) : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * The person's saved choices. A node that has no choices table yet has no saved choices.
     *
     * @return array<string, array<string, mixed>>
     */
    private function choicesFor(string $userId): array
    {
        try {
            return $this->choices->all($userId);
        } catch (\Throwable $e) {
            if (Schema::hasTable('node_choices')) {
                throw $e;
            }

            return [];
        }
    }

    /**
     * The policy answer for a store of a household or an organization, or null for every other store
     * and for a check that was built without the policy class.
     *
     * @param  array<string, mixed>  $store
     * @return array<string, mixed>|null
     */
    private function policyFor(string $userId, array $store, string $need, ?string $ownerId = null): ?array
    {
        $class = self::storeClass($store);
        // W-0522: the record of one named community follows the policy its representatives set. The public record without a named community keeps its class rule.
        $community = $ownerId !== null && in_array($class, ['public', 'community'], true);
        if ($this->policy === null || (! $community && ! in_array($class, ['household-shared', 'organization'], true))) {
            return null;
        }

        return $this->policy->resolve($userId, (string) $store['id'], $need, $ownerId);
    }

    /**
     * The owner part of a policy answer, which a decision carries beside its own facts.
     *
     * @param  array<string, mixed>  $p
     * @return array<string, mixed>
     */
    private static function owner(array $p): array
    {
        return ['owner_kind' => $p['owner_kind'], 'owner_id' => $p['owner_id'], 'relation' => $p['relation'],
            'audience' => $p['audience'], 'after' => $p['after'], 'until' => $p['until']];
    }

    /**
     * Records each owner whose shared store was left out of a call that ran. One row for each
     * owner, tool and reason is enough: a row that is already kept is not written again.
     */
    private function recordWithheld(string $userId, string $toolId, string $storeId, string $surface): void
    {
        if ($this->policy === null || ($this->kits !== null && ! $this->kits->storeOn($storeId))) {
            return;
        }
        try {
            if (! $this->hasOwnerColumns()) {
                return;
            }
            foreach ($this->policy->withheld($userId, $storeId) as $w) {
                $known = DB::table('assistant_refusals')->where('user_id', $userId)->where('tool', $toolId)->where('store', $storeId)
                    ->where('reason', $w['reason'])->where('owner_id', $w['owner_id'])->exists();
                if (! $known) {
                    $this->record($userId, null, ['tool' => $toolId, 'store' => $storeId, 'reason' => $w['reason'], 'owner_kind' => $w['owner_kind'], 'owner_id' => $w['owner_id']], $surface);
                }
            }
        } catch (\Throwable) {
            // The call still runs. Only the note about the left-out store is missing.
        }
    }

    /** A node before its database update has no owner columns on the refusal table. */
    private function hasOwnerColumns(): bool
    {
        return $this->ownerColumns ??= Schema::hasColumn('assistant_refusals', 'owner_kind');
    }

    /**
     * The names of the households and organizations that refusal rows are about, by "kind:id".
     *
     * @param  list<object>  $rows
     * @return array<string, string>
     */
    private function ownerNames(array $rows): array
    {
        $ids = ['household' => [], 'organization' => []];
        foreach ($rows as $r) {
            if (isset($ids[$r->owner_kind ?? '']) && ($r->owner_id ?? null) !== null) {
                $ids[$r->owner_kind][(string) $r->owner_id] = true;
            }
        }
        $names = [];
        foreach (['household' => 'households', 'organization' => 'organizations'] as $kind => $table) {
            if ($ids[$kind] === []) {
                continue;
            }
            foreach (rescue(fn () => DB::table($table)->whereIn('id', array_keys($ids[$kind]))->pluck('name', 'id')->all(), [], false) as $id => $name) {
                $names[$kind.':'.$id] = (string) $name;
            }
        }

        return $names;
    }

    /** Records one refused call. A record that cannot be written never turns a refusal into an error. */
    private function record(?string $userId, ?string $householdId, array $d, string $surface): void
    {
        try {
            // The owner the refusal was about is kept when the policy named one.
            $owner = ($d['owner_id'] ?? null) !== null && $this->hasOwnerColumns()
                ? ['owner_kind' => mb_substr((string) ($d['owner_kind'] ?? ''), 0, 16), 'owner_id' => (string) $d['owner_id']] : [];
            DB::table('assistant_refusals')->insert($owner + [
                'id' => (string) Str::uuid(), 'user_id' => $userId, 'household_id' => $householdId,
                'tool' => $d['tool'] !== null ? mb_substr((string) $d['tool'], 0, 64) : null,
                'store' => $d['store'] !== null ? mb_substr((string) $d['store'], 0, 64) : null,
                'reason' => mb_substr((string) $d['reason'], 0, 64), 'surface' => mb_substr($surface, 0, 24), 'created_at' => now(),
            ]);
            // Old rows of the same person or household are removed, so the table stays small.
            DB::table('assistant_refusals')
                ->when($userId !== null, fn ($q) => $q->where('user_id', $userId), fn ($q) => $q->whereNull('user_id')->where('household_id', $householdId))
                ->where('created_at', '<', now()->subDays(self::KEEP_DAYS))->delete();
        } catch (\Throwable) {
            // The call stays refused.
        }
    }

    /** @return array<string, mixed>|null */
    private static function tool(string $id): ?array
    {
        return ToolCatalog::find($id);
    }

    /** @return array<string, mixed>|null */
    private static function store(string $id): ?array
    {
        foreach (NodeCatalog::datastores() as $s) {
            if ($s['id'] === $id) {
                return $s;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $tool
     * @param  array<string, mixed>|null  $store
     * @return array<string, mixed>
     */
    private function yes(string $reason, ?array $tool, ?array $store, string $need, bool $needsApproval): array
    {
        return ['allowed' => true, 'needs_approval' => $needsApproval, 'reason' => $reason] + $this->facts($tool, $store, $need);
    }

    /**
     * @param  array<string, mixed>|null  $tool
     * @param  array<string, mixed>|null  $store
     * @return array<string, mixed>
     */
    private function no(string $reason, ?array $tool = null, ?array $store = null): array
    {
        return ['allowed' => false, 'needs_approval' => false, 'reason' => $reason] + $this->facts($tool, $store, null);
    }

    /**
     * What a decision was about: the tool, its store, the store's class and the toolkit.
     *
     * @param  array<string, mixed>|null  $tool
     * @param  array<string, mixed>|null  $store
     * @return array<string, mixed>
     */
    private function facts(?array $tool, ?array $store, ?string $need): array
    {
        $store ??= $tool !== null && ($tool['store'] ?? null) !== null ? self::store((string) $tool['store']) : null;
        $class = $store !== null ? self::storeClass($store) : null;

        return [
            'tool' => $tool['id'] ?? null, 'store' => $store['id'] ?? null, 'class' => $class,
            'toolkit' => $tool !== null ? self::toolkitOf($tool) : ($class !== null ? self::toolkitOfClass($class) : null),
            'need' => $need, 'households' => [], 'writable' => [],
        ];
    }
}
