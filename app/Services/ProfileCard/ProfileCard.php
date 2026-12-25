<?php

namespace App\Services\ProfileCard;

use App\Models\User;
use App\Services\Feed\LocalScopes;
use App\Services\Feed\ScopeReader;
use App\Services\Node\ReachDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane profile-card (W-0679): the profile card of a person.
 *
 * The card holds the person's public name and the outside links the person added. Each link has a
 * label, an address, a kind from a short list, and an audience: only me, a household, an
 * organization, a circle, or public. A reader who is not signed in sees the public links only.
 * Every other reader sees the links whose audience holds them at the moment of the read. The
 * owner sees every link. The audience names are the ones a post uses (App\Services\Feed\Posts),
 * and the groups of a person are read through the same ScopeReader.
 *
 * Other nodes find a person by name (WebFinger) only when the person chose to be findable. That
 * choice is off by default.
 *
 * The card settings also hold the mail, phone and chat handles a person may disclose in a contact
 * exchange (ContactExchange). They are never shown on the card.
 *
 * Methods that change something return null when they succeed, or one plain sentence.
 */
class ProfileCard
{
    public const LINK_KINDS = ['website', 'social', 'code', 'video', 'writing', 'other'];

    public const AUDIENCES = ['me', 'household', 'organization', 'circle', 'public'];

    /** Audiences that name one group. */
    private const NEEDS_REF = ['household', 'organization', 'circle'];

    /** The most links one person keeps. Every read of a person's links is bounded by this. */
    public const MAX_LINKS = 30;

    public function __construct(private readonly ReachDocument $reach) {}

    public function ready(): bool
    {
        try {
            return Schema::hasTable('profile_links') && Schema::hasTable('profile_card_settings');
        } catch (\Throwable) {
            return false;
        }
    }

    // ── Settings ─────────────────────────────────────────────────────────────────────────────

    /** @return array{findable: bool, contact_mail: ?string, contact_phone: ?string, contact_chat: ?string, account_mail: string} */
    public function settings(User $by): array
    {
        $row = $this->ready() ? DB::table('profile_card_settings')->where('user_id', (string) $by->id)->first() : null;

        return [
            'findable' => (bool) ($row->findable ?? false),
            'contact_mail' => $row->contact_mail ?? null,
            'contact_phone' => $row->contact_phone ?? null,
            'contact_chat' => $row->contact_chat ?? null,
            'account_mail' => (string) ($by->email ?? ''),
        ];
    }

    /** Saves the card settings. Only the keys given are changed. */
    public function saveSettings(User $by, array $in): ?string
    {
        if (! $this->ready()) {
            return __('Profile cards are not set up on this box yet.');
        }
        $values = [];
        if (array_key_exists('findable', $in)) {
            $values['findable'] = (bool) $in['findable'];
        }
        $mail = $in['contact_mail'] ?? null;
        if (array_key_exists('contact_mail', $in)) {
            $mail = is_string($mail) ? trim($mail) : '';
            if ($mail !== '' && (mb_strlen($mail) > 255 || filter_var($mail, FILTER_VALIDATE_EMAIL) === false)) {
                return __('Enter a mail address like name@example.org.');
            }
            $values['contact_mail'] = $mail !== '' ? $mail : null;
        }
        if (array_key_exists('contact_phone', $in)) {
            $phone = is_string($in['contact_phone']) ? trim($in['contact_phone']) : '';
            if ($phone !== '' && preg_match('/^\+?[0-9 ().-]{5,30}$/', $phone) !== 1) {
                return __('Enter a phone number with digits only, and a plus sign in front if you like.');
            }
            $values['contact_phone'] = $phone !== '' ? $phone : null;
        }
        if (array_key_exists('contact_chat', $in)) {
            $chat = is_string($in['contact_chat']) ? self::plain($in['contact_chat']) : '';
            if (mb_strlen($chat) > 255) {
                return __('Write the chat address in 255 characters or fewer.');
            }
            $values['contact_chat'] = $chat !== '' ? $chat : null;
        }
        if ($values === []) {
            return null;
        }
        $uid = (string) $by->id;
        if (DB::table('profile_card_settings')->where('user_id', $uid)->exists()) {
            DB::table('profile_card_settings')->where('user_id', $uid)->update($values + ['updated_at' => now()]);
        } else {
            DB::table('profile_card_settings')->insert($values + ['user_id' => $uid, 'created_at' => now(), 'updated_at' => now()]);
        }
        app(ContactExchange::class)->afterHandlesChanged($uid);

        return null;
    }

    // ── Links ────────────────────────────────────────────────────────────────────────────────

    /** The owner's own links, each with its proof state and the code to place. */
    public function ownLinks(User $by): array
    {
        if (! $this->ready()) {
            return [];
        }

        return DB::table('profile_links')->where('user_id', (string) $by->id)->whereNull('deleted_at')
            ->orderBy('position')->orderBy('created_at')->limit(self::MAX_LINKS)->get()
            ->map(fn ($l) => $this->shape($l, true))->values()->all();
    }

    /**
     * Adds one outside link. Answers [null, id] or [sentence, null].
     *
     * @return array{0: ?string, 1: ?string}
     */
    public function addLink(User $by, array $in): array
    {
        if (! $this->ready()) {
            return [__('Profile cards are not set up on this box yet.'), null];
        }
        $uid = (string) $by->id;
        $clean = $this->cleanLink($uid, $in, null);
        if (is_string($clean)) {
            return [$clean, null];
        }
        if (DB::table('profile_links')->where('user_id', $uid)->whereNull('deleted_at')->count() >= self::MAX_LINKS) {
            return [trans_choice('{1} A card holds at most :max_links link. Remove one first.|[2,*] A card holds at most :max_links links. Remove one first.', self::MAX_LINKS, ['max_links' => self::MAX_LINKS]), null];
        }
        $id = (string) Str::uuid();
        $last = (int) DB::table('profile_links')->where('user_id', $uid)->whereNull('deleted_at')->max('position');
        DB::table('profile_links')->insert($clean + [
            'id' => $id, 'user_id' => $uid, 'position' => $last + 1, 'proof_code' => self::newCode(),
            'proof_state' => 'none', 'check_failures' => 0, 'recheck' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        app(ContactExchange::class)->afterHandlesChanged($uid);

        return [null, $id];
    }

    /** Changes one link of the owner. A new address clears the proof, because the proof was about the old one. */
    public function updateLink(User $by, string $id, array $in): ?string
    {
        $row = $this->own($by, $id);
        if ($row === null) {
            return __('That link was not found.');
        }
        $merged = [
            'kind' => $in['kind'] ?? $row->kind, 'label' => $in['label'] ?? $row->label, 'address' => $in['address'] ?? $row->address,
            'audience' => $in['audience'] ?? $row->audience, 'audience_ref' => array_key_exists('audience_ref', $in) ? $in['audience_ref'] : $row->audience_ref,
        ];
        $clean = $this->cleanLink((string) $by->id, $merged, $row);
        if (is_string($clean)) {
            return $clean;
        }
        if (array_key_exists('recheck', $in)) {
            $clean['recheck'] = (bool) $in['recheck'];
        }
        if ($clean['address'] !== $row->address) {
            $clean += ['proof_state' => 'none', 'proof_method' => null, 'proven_at' => null, 'check_failures' => 0, 'last_check_note' => null];
        }
        DB::table('profile_links')->where('id', $row->id)->update($clean + ['updated_at' => now()]);
        app(ContactExchange::class)->afterHandlesChanged((string) $by->id);

        return null;
    }

    public function deleteLink(User $by, string $id): ?string
    {
        $row = $this->own($by, $id);
        if ($row === null) {
            return __('That link was not found.');
        }
        DB::table('profile_links')->where('id', $row->id)->update(['deleted_at' => now(), 'updated_at' => now()]);
        app(ContactExchange::class)->afterHandlesChanged((string) $by->id);

        return null;
    }

    /** One link of the owner, or null. */
    public function own(User $by, string $id): ?object
    {
        if (! $this->ready() || ! Str::isUuid($id)) {
            return null;
        }

        return DB::table('profile_links')->where('id', $id)->where('user_id', (string) $by->id)->whereNull('deleted_at')->first();
    }

    // ── What a reader sees ───────────────────────────────────────────────────────────────────

    /**
     * The links of the owner that this reader sees now. A null reader is not signed in and sees
     * the public links only. The owner sees every link.
     */
    public function visibleLinks(?string $viewerId, string $ownerId): array
    {
        if (! $this->ready() || ! Str::isUuid($ownerId)) {
            return [];
        }
        $rows = DB::table('profile_links')->where('user_id', $ownerId)->whereNull('deleted_at')
            ->when($viewerId === null, fn ($q) => $q->where('audience', 'public'))
            ->orderBy('position')->orderBy('created_at')->limit(self::MAX_LINKS)->get();
        if ($viewerId === $ownerId) {
            return $rows->map(fn ($l) => $this->shape($l, false))->values()->all();
        }
        $reach = null;
        $out = [];
        foreach ($rows as $l) {
            if ($l->audience !== 'public') {
                $reach ??= $this->reachOf((string) $viewerId, $ownerId);
                if (! $this->opens($l, $reach)) {
                    continue;
                }
            }
            $out[] = $this->shape($l, false);
        }

        return $out;
    }

    /**
     * The profile card of a person as this reader sees it, or null when there is no such person.
     *
     * @return array<string, mixed>|null
     */
    public function card(?string $viewerId, string $ownerId): ?array
    {
        if (! Str::isUuid($ownerId)) {
            return null;
        }
        // One row, read by its key. The users table is never scanned.
        $user = User::query()->whereKey($ownerId)->first();
        if ($user === null) {
            return null;
        }

        return [
            'id' => $ownerId,
            'name' => self::publicName($user),
            'profile' => url('/people?who='.$ownerId),
            'card' => self::cardUrl($ownerId),
            'links' => $this->visibleLinks($viewerId, $ownerId),
            // W-1103: the account picture of the person, for a reader who is signed in.
            'picture' => $viewerId !== null ? app(\App\Services\Account\AccountPictures::class)->url($ownerId) : null,
            // W-1097: the badges of the membership levels of the person, as this reader may see them.
            'badges' => app(\App\Services\Organizations\OrgMemberCard::class)->badgesFor($viewerId, $ownerId),
        ];
    }

    // ── Finding a person by name (WebFinger) ─────────────────────────────────────────────────

    /**
     * The person an account name names, when that person chose to be findable. $hosts are the
     * names this node answers to. Null for an unknown person and for a person who did not choose
     * it, so the two cannot be told apart.
     */
    public function findable(string $resource, array $hosts): ?string
    {
        if (! $this->ready() || strlen($resource) > 320) {
            return null;
        }
        $resource = trim($resource);
        if (strncasecmp($resource, 'acct:', 5) !== 0) {
            return null;
        }
        $account = strtolower(substr($resource, 5));
        $at = strrpos($account, '@');
        if ($at === false || $at === 0) {
            return null;
        }
        $local = substr($account, 0, $at);
        $host = rtrim(substr($account, $at + 1), '.');
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $local) !== 1 || $host === '' || strlen($host) > 255) {
            return null;
        }

        $userId = $this->byAddress($local, $host) ?? (in_array($host, $this->ownHosts($hosts), true) ? $this->byHandle($local) : null);
        if ($userId === null) {
            return null;
        }
        $chose = (bool) DB::table('profile_card_settings')->where('user_id', $userId)->value('findable');
        if (! $chose || ! User::query()->whereKey($userId)->exists()) {
            return null;
        }

        return $userId;
    }

    /** The names this node answers to: the given ones, its tree name, and its tree name under each mesh root. */
    private function ownHosts(array $hosts): array
    {
        $out = array_map(fn ($h) => strtolower(rtrim((string) $h, '.')), $hosts);
        $tree = $this->reach->treeName();
        if ($tree !== null) {
            $out[] = strtolower($tree);
            foreach ($this->roots() as $root) {
                $out[] = strtolower($tree).'.'.$root;
            }
        }

        return array_values(array_unique(array_filter($out)));
    }

    /** @return list<string> */
    private function roots(): array
    {
        return array_values(array_filter(array_map(fn ($v) => strtolower(trim((string) $v, '.')), (array) config('cga.reach.mesh_roots', []))));
    }

    /** A person who holds this name in this zone on this node (AddressBook's table). */
    private function byAddress(string $local, string $host): ?string
    {
        if (! Schema::hasTable('addresses')) {
            return null;
        }
        $zones = [$host];
        foreach ($this->roots() as $root) {
            if (str_ends_with($host, '.'.$root)) {
                $zones[] = substr($host, 0, -strlen('.'.$root));
            }
        }
        $id = DB::table('addresses')->whereIn('zone', $zones)->where('local', $local)->where('sub', '')->where('owner_type', 'user')->value('owner_id');

        return $id !== null ? (string) $id : null;
    }

    /** A person with this handle on this node. */
    private function byHandle(string $local): ?string
    {
        if (! Schema::hasTable('social_profiles')) {
            return null;
        }
        $id = DB::table('social_profiles')->where('handle', $local)
            ->when(Schema::hasColumn('social_profiles', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))->value('user_id');

        return $id !== null ? (string) $id : null;
    }

    // ── Handles for a contact exchange ───────────────────────────────────────────────────────

    /** The kinds of handle a person can disclose in a contact exchange. */
    public static function handleKinds(): array
    {
        return array_merge(['mail', 'phone', 'chat'], array_map(fn ($k) => 'link_'.$k, self::LINK_KINDS));
    }

    /**
     * The handles of a person for these kinds. A link only the owner sees is never disclosed.
     *
     * @param  list<string>  $kinds
     * @return list<array{kind: string, label: string, value: string}>
     */
    public function handlesOf(string $userId, array $kinds): array
    {
        if (! $this->ready() || ! Str::isUuid($userId)) {
            return [];
        }
        $out = [];
        $row = DB::table('profile_card_settings')->where('user_id', $userId)->first();
        if (in_array('mail', $kinds, true)) {
            $mail = $row->contact_mail ?? null;
            if ($mail === null || $mail === '') {
                $mail = (string) (User::query()->whereKey($userId)->value('email') ?? '');
            }
            if ($mail !== '') {
                $out[] = ['kind' => 'mail', 'label' => __('Mail'), 'value' => $mail];
            }
        }
        if (in_array('phone', $kinds, true) && ($row->contact_phone ?? null)) {
            $out[] = ['kind' => 'phone', 'label' => __('Phone'), 'value' => (string) $row->contact_phone];
        }
        if (in_array('chat', $kinds, true) && ($row->contact_chat ?? null)) {
            $out[] = ['kind' => 'chat', 'label' => __('Chat'), 'value' => (string) $row->contact_chat];
        }
        $linkKinds = [];
        foreach ($kinds as $k) {
            if (is_string($k) && str_starts_with($k, 'link_') && in_array(substr($k, 5), self::LINK_KINDS, true)) {
                $linkKinds[] = substr($k, 5);
            }
        }
        if ($linkKinds !== []) {
            $links = DB::table('profile_links')->where('user_id', $userId)->whereNull('deleted_at')->whereIn('kind', $linkKinds)
                ->where('audience', '!=', 'me')->orderBy('position')->limit(self::MAX_LINKS)->get(['kind', 'label', 'address']);
            foreach ($links as $l) {
                $out[] = ['kind' => 'link_'.$l->kind, 'label' => (string) $l->label, 'value' => (string) $l->address];
            }
        }

        return $out;
    }

    // ── Small helpers ────────────────────────────────────────────────────────────────────────

    /** The address of a person's card, as other nodes and WebFinger name it. */
    public static function cardUrl(string $userId): string
    {
        return url('/people/card?who='.$userId);
    }

    /** A person's public name. The legal name is never used. */
    public static function publicName(User $user): string
    {
        if (! empty($user->display_name)) {
            return mb_substr((string) $user->display_name, 0, 160);
        }
        try {
            if (Schema::hasTable('social_profiles')) {
                $handle = DB::table('social_profiles')->where('user_id', (string) $user->id)->where('visibility', 'public')->value('handle');
                if (! empty($handle)) {
                    return '@'.$handle;
                }
            }
        } catch (\Throwable) {
            // No profile table: the generated name below is used.
        }

        return 'Resident-'.substr(hash('sha256', (string) $user->id), 0, 8);
    }

    /** A new code to place on an outside page. */
    public static function newCode(): string
    {
        $alphabet = '0123456789abcdefghjkmnpqrstvwxyz';
        $code = '';
        for ($i = 0; $i < 12; $i++) {
            $code .= $alphabet[random_int(0, 31)];
        }

        return 'cga-proof-'.$code;
    }

    /** A link as the page shows it. The owner's view also has the code, the audience and the check settings. */
    private function shape(object $l, bool $owner): array
    {
        $out = [
            'id' => (string) $l->id, 'kind' => (string) $l->kind, 'label' => (string) $l->label, 'address' => (string) $l->address,
            'proven' => $l->proof_state === 'proven', 'proven_at' => $l->proof_state === 'proven' ? $l->proven_at : null,
        ];
        if ($owner) {
            $out += [
                'audience' => (string) $l->audience, 'audience_ref' => $l->audience_ref !== null ? (string) $l->audience_ref : null,
                'code' => (string) $l->proof_code, 'proof_state' => (string) $l->proof_state, 'proof_method' => $l->proof_method,
                'last_checked_at' => $l->last_checked_at, 'note' => $l->last_check_note, 'recheck' => (bool) $l->recheck,
                'https' => str_starts_with(strtolower((string) $l->address), 'https://'),
            ];
        }

        return $out;
    }

    /**
     * Checks one link as the owner gave it. Answers the clean columns or one sentence.
     *
     * @return array<string, mixed>|string
     */
    private function cleanLink(string $uid, array $in, ?object $old): array|string
    {
        $kind = is_string($in['kind'] ?? null) ? $in['kind'] : '';
        if (! in_array($kind, self::LINK_KINDS, true)) {
            return __('Choose what kind of link this is.');
        }
        $label = is_string($in['label'] ?? null) ? self::plain($in['label']) : '';
        if ($label === '' || mb_strlen($label) > 80) {
            return __('Give the link a name of 80 characters or fewer.');
        }
        $address = is_string($in['address'] ?? null) ? trim($in['address']) : '';
        if (mb_strlen($address) > 500 || preg_match('#^https?://[^\s<>"\x00-\x1F]+$#i', $address) !== 1 || empty(parse_url($address, PHP_URL_HOST))) {
            return __('Enter a full web address that starts with https://.');
        }
        $audience = is_string($in['audience'] ?? null) ? $in['audience'] : 'me';
        if (! in_array($audience, self::AUDIENCES, true)) {
            return __('Choose who sees this link.');
        }
        $ref = in_array($audience, self::NEEDS_REF, true) && is_string($in['audience_ref'] ?? null) ? $in['audience_ref'] : null;
        if (in_array($audience, self::NEEDS_REF, true)) {
            if ($ref === null || ! Str::isUuid($ref) || ! $this->mayOpenTo($uid, $audience, $ref)) {
                return match ($audience) {
                    'household' => __('Choose a household you belong to.'),
                    'organization' => __('Choose an organization you are a member of.'),
                    default => __('Choose one of your circles.'),
                };
            }
        }

        return ['kind' => $kind, 'label' => $label, 'address' => $address, 'audience' => $audience, 'audience_ref' => $ref];
    }

    /** May the owner open a link to this group? */
    private function mayOpenTo(string $uid, string $audience, string $ref): bool
    {
        return match ($audience) {
            'household' => array_key_exists($ref, $this->scopes()->households($uid, true)),
            'organization' => array_key_exists($ref, $this->scopes()->organizations($uid)),
            'circle' => Schema::hasTable('feed_circles') && DB::table('feed_circles')->where('id', $ref)->where('owner_id', $uid)->whereNull('deleted_at')->exists(),
            default => false,
        };
    }

    /**
     * The groups of the reader and of the owner, read once for one card.
     *
     * @return array{households: list<string>, orgs: list<string>, owner_households: list<string>, owner_orgs: list<string>, circles: list<string>}
     */
    private function reachOf(string $viewerId, string $ownerId): array
    {
        $circles = [];
        if (Schema::hasTable('feed_circles') && Schema::hasTable('feed_circle_members')) {
            $circles = DB::table('feed_circle_members as m')->join('feed_circles as c', 'c.id', '=', 'm.circle_id')
                ->where('c.owner_id', $ownerId)->whereNull('c.deleted_at')->where('m.user_id', $viewerId)
                ->limit(200)->pluck('m.circle_id')->map(fn ($v) => (string) $v)->all();
        }

        return [
            // A reader is any active member, a guest included, as for a household post (Posts).
            'households' => array_map('strval', array_keys($this->scopes()->households($viewerId))),
            'orgs' => array_map('strval', array_keys($this->scopes()->organizations($viewerId))),
            'owner_households' => array_map('strval', array_keys($this->scopes()->households($ownerId, true))),
            'owner_orgs' => array_map('strval', array_keys($this->scopes()->organizations($ownerId))),
            'circles' => $circles,
        ];
    }

    /** Does the audience of this link hold the reader now? The owner has to be in the group still. */
    private function opens(object $l, array $reach): bool
    {
        $ref = $l->audience_ref !== null ? (string) $l->audience_ref : '';

        return match ((string) $l->audience) {
            'public' => true,
            'household' => in_array($ref, $reach['households'], true) && in_array($ref, $reach['owner_households'], true),
            'organization' => in_array($ref, $reach['orgs'], true) && in_array($ref, $reach['owner_orgs'], true),
            'circle' => in_array($ref, $reach['circles'], true),
            default => false,
        };
    }

    /** The answer about a person's groups: the one bound in the container, or this box's own. */
    private function scopes(): ScopeReader
    {
        return app()->bound(ScopeReader::class) ? app(ScopeReader::class) : app(LocalScopes::class);
    }

    /** One line of plain text: control characters become spaces. */
    private static function plain(string $text): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text));
    }
}
