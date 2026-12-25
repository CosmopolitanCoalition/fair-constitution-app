<?php

namespace App\Services\Publishing;

use App\Models\User;
use App\Services\Credentials\CredentialAccess;
use App\Services\Credentials\ServiceUses;
use App\Services\Integrations\Integrations;
use App\Services\Organizations\OrgAccounts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane post-queue (W-0642). The outside accounts an owner can post to, and the opening of one at
 * the moment of sending.
 *
 *   a person        a connection on the person's connections page (user_integrations) whose
 *                   service is a platform with a rule set. The key is "mastodon" or "mastodon.2".
 *   an organization an owned credential of the organization (user_secrets, owner_type organization)
 *                   whose service is a platform with a rule set. The ref is the credential id.
 *
 * Nothing here reads or keeps a secret except open(), which goes through the credential rail and
 * hands the secret to one send only. The account name a person gave is shown to the owner only.
 */
class PostAccounts
{
    /** The most accounts read for one owner. */
    private const LIMIT = 80;

    /** Lane post-org-join: the kind of an account of OrgAccounts. The ref is the account id. */
    public const ORG_ACCOUNT = 'org_account';

    /** The sentences of a send whose approver may no longer use the organization's account. The post needs a new approval. */
    public const APPROVER_GONE = 'The person who approved this post no longer has an account here, so nothing was sent. It needs a new approval.';

    public const APPROVER_LEFT = 'The person who approved this post is no longer allowed to use the accounts of the organization, so nothing was sent. It needs a new approval.';

    public function __construct(private readonly PlatformRules $rules, private readonly CredentialAccess $access) {}

    /**
     * The accounts of the owner that the queue can post to. "goes_to" says in one sentence where a post of the
     * account goes. A post can name the place itself (a community, a chat): destination() reads that too.
     *
     * @return list<array{kind: string, ref: string, platform: string, label: string, goes_to: string}>
     */
    public function choices(string $ownerType, string $ownerId): array
    {
        return array_map(fn (array $a) => array_intersect_key($a, ['kind' => 1, 'ref' => 1, 'platform' => 1, 'label' => 1]) + ['goes_to' => PostDestinations::say($a)], $this->accounts($ownerType, $ownerId));
    }

    /**
     * Lane linkedin-page: the same accounts with what a destination is made from. The settings are plain, but this
     * list stays on the server.
     *
     * @return list<array<string, mixed>>
     */
    public function accounts(string $ownerType, string $ownerId): array
    {
        $platforms = $this->rules->platforms();
        $out = [];
        $me = $ownerType === 'user' && Str::isUuid($ownerId) ? User::query()->find($ownerId) : null;
        if ($ownerType === 'user' && Str::isUuid($ownerId) && Schema::hasTable('user_integrations')) {
            foreach (DB::table('user_integrations')->where('user_id', $ownerId)->where('enabled', true)->orderBy('provider')->limit(self::LIMIT)->get(['provider', 'config']) as $row) {
                // Lane platform-posts (W-0643): a Discord bot or webhook posts to Discord.
                $platform = \App\Services\Publishing\Platforms\PlatformServices::platformOf(Integrations::base((string) $row->provider));
                if (! in_array($platform, $platforms, true)) {
                    continue;
                }
                $config = json_decode((string) $row->config, true);
                $label = is_array($config) && is_string($config['_label'] ?? null) && trim($config['_label']) !== '' ? trim($config['_label']) : null;
                $out[] = ['kind' => 'connection', 'ref' => (string) $row->provider, 'platform' => $platform,
                    'label' => $label !== null ? $label.' · '.$this->rules->name($platform) : $this->rules->name($platform),
                    'service' => Integrations::base((string) $row->provider), 'name' => $label ?? $this->rules->name($platform),
                    'config' => is_array($config) ? $config : [], 'person' => (string) ($me?->display_name ?: $me?->name)];
            }
        }
        // Lane post-org-join: the organization accounts of OrgAccounts, listed by their own id. Their sealed rows are not listed again below.
        if ($ownerType === 'organization' && Str::isUuid($ownerId)) {
            foreach (app(OrgAccounts::class)->listed($ownerId) as $acc) {
                $platform = \App\Services\Publishing\Platforms\PlatformServices::platformOf(Integrations::base($acc['provider']));
                if (in_array($platform, $platforms, true)) {
                    $out[] = ['kind' => self::ORG_ACCOUNT, 'ref' => $acc['id'], 'platform' => $platform, 'label' => $acc['name'].' · '.$this->rules->name($platform),
                        'service' => Integrations::base($acc['provider']), 'name' => $acc['name'], 'config' => $acc['config'], 'person' => $acc['person']];
                }
            }
        }
        if ($ownerType === 'organization' && Str::isUuid($ownerId) && Schema::hasTable('user_secrets')) {
            $rows = DB::table('user_secrets')->where('owner_type', 'organization')->where('owner_id', $ownerId)
                ->whereNotIn('kind', [CredentialAccess::ASSET_KIND, CredentialAccess::ORG_ACCOUNT_KIND])->orderBy('name')->limit(self::LIMIT)->get(['id', 'name', 'provider']);
            foreach ($rows as $row) {
                // Lane platform-posts (W-0643): a Discord bot or webhook posts to Discord.
                $service = Integrations::base((string) ($row->provider ?? ''));
                $platform = \App\Services\Publishing\Platforms\PlatformServices::platformOf($service);
                if (! in_array($platform, $platforms, true)) {
                    continue;
                }
                $out[] = ['kind' => 'credential', 'ref' => (string) $row->id, 'platform' => $platform, 'label' => (string) $row->name.' · '.$this->rules->name($platform),
                    'service' => $platform === 'discord' ? $service : $platform, 'name' => (string) $row->name, 'config' => [], 'person' => ''];
            }
        }

        return $out;
    }

    /** The account the post names, when the owner still has it. */
    public function find(string $ownerType, string $ownerId, ?string $kind, ?string $ref): ?array
    {
        if ($kind === null || $ref === null) {
            return null;
        }

        return self::pick($this->accounts($ownerType, $ownerId), $kind, $ref);
    }

    /** One account out of a list that was read already. */
    public static function pick(array $accounts, ?string $kind, ?string $ref): ?array
    {
        foreach ($accounts as $a) {
            if ($a['kind'] === $kind && $a['ref'] === $ref) {
                return $a;
            }
        }

        return null;
    }

    /** What an approval holds: the post, and the place its account sends it to. */
    public static function approvalHash(PostDraft $draft, ?array $account): string
    {
        return hash('sha256', $draft->hash().'|'.($account === null ? '' : PostDestinations::mark($account)));
    }

    /**
     * Opens the account of a post for one send. $actorId is the person who approved the post: for a
     * person that is the owner; for an organization the officer whose approval is in force. Returns the
     * credential, or one plain sentence that says why it could not be opened.
     */
    public function open(object $post, string $actorId): PostCredential|string
    {
        $ownerType = (string) $post->owner_type;
        $ownerId = (string) $post->owner_id;
        $kind = $post->account_kind !== null ? (string) $post->account_kind : null;
        $ref = $post->account_ref !== null ? (string) $post->account_ref : null;
        if ($this->find($ownerType, $ownerId, $kind, $ref) === null) {
            return __('The account of this post is no longer connected.');
        }
        if ($kind === self::ORG_ACCOUNT) { // lane post-org-join
            return $this->openOrgAccount($post, $actorId);
        }
        if ($kind === 'connection') {
            $loaded = app(Integrations::class)->load($ownerId, (string) $ref, ServiceUses::CONNECT);
            if ($loaded === null) {
                return __('The account of this post is switched off or may not be used from your own pages. See :page.', ['page' => ServiceUses::PAGE]);
            }

            return new PostCredential((string) $post->platform, $ownerType, $ownerId, $actorId, 'connection', (string) $ref, $loaded['secret'], (array) $loaded['config']);
        }
        $row = DB::table('user_secrets')->where('id', $ref)->first();
        if ($row === null || (string) $row->owner_type !== $ownerType || (string) $row->owner_id !== $ownerId) {
            return __('The account of this post is no longer connected.');
        }
        $secret = $this->access->open($actorId, $row, ServiceUses::CONNECT);
        if ($secret === null) {
            return __('The account could not be opened for the person who approved this post. The organization\'s agent can share it with them.');
        }

        return new PostCredential((string) $post->platform, $ownerType, $ownerId, $actorId, 'credential', (string) $ref, $secret, [], isset($row->kind) ? (string) $row->kind : null);
    }

    // ── Lane post-org-join: organization accounts ────────────────────────────────────────────

    /**
     * The uses a post needs of an organization account: "post", and "upload" as well when it carries files.
     *
     * @return list<string>
     */
    public static function usesFor(PostDraft $draft): array
    {
        return $draft->attachments === [] ? ['post'] : ['post', 'upload'];
    }

    /**
     * Opens an organization account for one send, in the name of the officer whose approval is in force.
     * OrgAccounts decides now whether that person may still use the account and whether the organization
     * still allows each use, and writes each use to the account's use log. No secret is in the credential:
     * the sender reaches the token only through its key.
     */
    private function openOrgAccount(object $post, string $actorId): PostCredential|string
    {
        $actor = Str::isUuid($actorId) ? User::query()->find($actorId) : null;
        if ($actor === null) {
            return __(self::APPROVER_GONE);
        }
        $uses = self::usesFor(PostDraft::fromRow($post));
        $key = app(OrgAccounts::class)->key((string) $post->account_ref, $actor, $uses, $no, __('Outside post :post_id.', ['post_id' => (string) $post->id]));
        if ($key === null) {
            return ($no['reason'] ?? null) === 'Not an officer or staff member.'
                ? __(self::APPROVER_LEFT)
                : (string) ($no['message'] ?? __('The account could not be opened.'));
        }

        return new PostCredential((string) $post->platform, (string) $post->owner_type, (string) $post->owner_id, $actorId, self::ORG_ACCOUNT,
            (string) $post->account_ref, null, [], null, $key);
    }
}
