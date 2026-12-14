<?php

namespace App\Services\Publishing;

use App\Services\Credentials\CredentialAccess;
use App\Services\Credentials\ServiceUses;
use App\Services\Integrations\Integrations;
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

    public function __construct(private readonly PlatformRules $rules, private readonly CredentialAccess $access) {}

    /**
     * The accounts of the owner that the queue can post to.
     *
     * @return list<array{kind: string, ref: string, platform: string, label: string}>
     */
    public function choices(string $ownerType, string $ownerId): array
    {
        $platforms = $this->rules->platforms();
        $out = [];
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
                    'label' => $label !== null ? $label.' · '.$this->rules->name($platform) : $this->rules->name($platform)];
            }
        }
        if ($ownerType === 'organization' && Str::isUuid($ownerId) && Schema::hasTable('user_secrets')) {
            $rows = DB::table('user_secrets')->where('owner_type', 'organization')->where('owner_id', $ownerId)
                ->where('kind', '!=', CredentialAccess::ASSET_KIND)->orderBy('name')->limit(self::LIMIT)->get(['id', 'name', 'provider']);
            foreach ($rows as $row) {
                // Lane platform-posts (W-0643): a Discord bot or webhook posts to Discord.
                $platform = \App\Services\Publishing\Platforms\PlatformServices::platformOf(Integrations::base((string) ($row->provider ?? '')));
                if (! in_array($platform, $platforms, true)) {
                    continue;
                }
                $out[] = ['kind' => 'credential', 'ref' => (string) $row->id, 'platform' => $platform, 'label' => (string) $row->name.' · '.$this->rules->name($platform)];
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
        foreach ($this->choices($ownerType, $ownerId) as $choice) {
            if ($choice['kind'] === $kind && $choice['ref'] === $ref) {
                return $choice;
            }
        }

        return null;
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
            return 'The account of this post is no longer connected.';
        }
        if ($kind === 'connection') {
            $loaded = app(Integrations::class)->load($ownerId, (string) $ref, ServiceUses::CONNECT);
            if ($loaded === null) {
                return 'The account of this post is switched off or may not be used from your own pages. See '.ServiceUses::PAGE.'.';
            }

            return new PostCredential((string) $post->platform, $ownerType, $ownerId, $actorId, 'connection', (string) $ref, $loaded['secret'], (array) $loaded['config']);
        }
        $row = DB::table('user_secrets')->where('id', $ref)->first();
        if ($row === null || (string) $row->owner_type !== $ownerType || (string) $row->owner_id !== $ownerId) {
            return 'The account of this post is no longer connected.';
        }
        $secret = $this->access->open($actorId, $row, ServiceUses::CONNECT);
        if ($secret === null) {
            return 'The account could not be opened for the person who approved this post. The organization\'s agent can share it with them.';
        }

        return new PostCredential((string) $post->platform, $ownerType, $ownerId, $actorId, 'credential', (string) $ref, $secret, [], isset($row->kind) ? (string) $row->kind : null);
    }
}
