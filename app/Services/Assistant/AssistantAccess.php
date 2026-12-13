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
 *     owner-only, household-shared, organization, community, public.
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
    ];

    /** The kit of the node each toolkit belongs to. */
    private const TOOLKIT_KITS = ['personal' => 'individual', 'household' => 'household', 'organization' => 'organization', 'community' => 'community'];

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
    ) {}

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
     *
     * @return array<string, mixed>  the decision, plus text (string) and permit (?Permit)
     */
    public function call(string $userId, string $toolId, string $surface = 'assistant', ?string $householdId = null): array
    {
        $d = $this->decide($userId, $toolId, $householdId);
        if (! $d['allowed']) {
            $this->record($userId, null, $d, $surface);

            return $d + ['text' => self::sentence($d['reason']), 'permit' => null];
        }

        return $d + ['text' => '', 'permit' => new Permit($userId, $toolId, (string) $d['need'], $d['households'], $d['writable'])];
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

            return $d + ['text' => 'That is switched off on this display.', 'permit' => null];
        }
        $d = $this->decideGuest($toolId, $args);
        if (! $d['allowed']) {
            $this->record(null, $householdId, $d, $surface);

            return $d + ['text' => self::sentence($d['reason']), 'permit' => null];
        }

        return $d + ['text' => '', 'permit' => new Permit(null, $toolId, 'read', [$householdId], [], true)];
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
     *
     * @return array<string, mixed>  allowed, needs_approval, reason, tool, store, class, toolkit, need, households, writable
     */
    public function decide(string $userId, string $toolId, ?string $householdId = null): array
    {
        $tool = self::tool($toolId);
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
        // The shared rows a tool reads beside the person's own: only from households the person is in now.
        if (($sharedId = self::SHARED_STORES[$toolId] ?? null) !== null) {
            $d['households'] = $this->households($userId, $sharedId, false, $choices);
            $d['writable'] = $d['households'] === [] ? [] : $this->households($userId, $sharedId, true, $choices);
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
     *
     * @param  'read'|'write'  $need
     * @return array<string, mixed>
     */
    public function decideStore(string $userId, string $storeId, string $need = 'read'): array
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
        $no = $this->storeRefusal($this->choicesFor($userId), $store, $need, $this->who($userId, $class));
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
    public function refusal(string $userId, string $storeId, string $need = 'read', string $surface = 'voice'): ?string
    {
        $d = $this->decideStore($userId, $storeId, $need);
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

        return $this->households->ids($userId, $writable);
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
     * @return list<array{tool: ?string, store: ?string, reason: string, text: string, surface: string, at: string}>
     */
    public function refusals(string $userId, int $limit = 20): array
    {
        try {
            return DB::table('assistant_refusals')->where('user_id', $userId)->orderByDesc('created_at')->limit(max(1, min(100, $limit)))
                ->get(['tool', 'store', 'reason', 'surface', 'created_at'])
                ->map(fn ($r) => ['tool' => $r->tool, 'store' => $r->store, 'reason' => (string) $r->reason, 'text' => self::sentence((string) $r->reason),
                    'surface' => (string) $r->surface, 'at' => Carbon::parse((string) $r->created_at)->toIso8601String()])->all();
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

    /** The toolkit a tool belongs to: the toolkit of the store it uses. A tool with no store is personal. */
    public static function toolkitOf(array $tool): string
    {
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
            $reason === 'switched-off' => 'You switched that tool off.',
            $reason === 'kit-off' => 'That is switched off on this node.',
            $reason === 'node-forbids' => 'This node does not allow that tool.',
            $reason === 'household-off' => 'Your household switched that tool off on this display.',
            str_starts_with($reason, 'missing-right') => 'You have not given the assistant that right on this store. Change it under Datastores and permissions.',
            $reason === 'role-not-held' => 'You do not hold the role that this needs right now.',
            $reason === 'not-a-member' => 'You are not a member of a household that shares this.',
            $reason === 'guest-read-only' => 'Guest mode reads only. Nothing is changed or saved.',
            $reason === 'guest-not-shared' => 'Guest mode shows only what the household shares. That is not shared with guests.',
            $reason === 'owner-policy-not-set' => 'That store belongs to a shared owner, and its policy is not set yet.',
            $reason === 'community-read-only' => 'The assistant reads the community record. It does not change it.',
            $reason === 'vault-is-never-read' => 'The assistant never reads the secret vault.',
            default => 'That is not available yet.',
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

    /** Records one refused call. A record that cannot be written never turns a refusal into an error. */
    private function record(?string $userId, ?string $householdId, array $d, string $surface): void
    {
        try {
            DB::table('assistant_refusals')->insert([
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
