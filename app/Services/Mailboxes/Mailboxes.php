<?php

namespace App\Services\Mailboxes;

use App\Jobs\CopyMailbox;
use App\Services\Credentials\CredentialAccess;
use App\Services\Integrations\AccountSync;
use App\Services\Integrations\Integrations;
use App\Services\Integrations\MailServerCheck;
use App\Services\NodeMail\NodeMailDomains;
use App\Services\NodeMail\NodeMailInbox;
use App\Services\NodeMail\NodeMailOut;
use App\Services\NodeMail\NodeMailSettings;
use App\Services\Outside\OutsideThreads;
use App\Support\CredentialVault;
use App\Support\SecretVault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0568, W-0547: the plain mailboxes of a person: any mail provider that offers IMAP for reading and
 * SMTP for sending. This class owns the table connected_mailboxes.
 *
 * A mailbox is signed in to one time before it is saved, so a saved mailbox worked once. Its password
 * stays in the vault as two stored credentials (reading, sending). The person types it once here, or
 * picks credentials they stored before. MailboxCopy copies the inbox. MailboxOut sends approved mail.
 */
class Mailboxes
{
    /** The start of the account key. The key is in mail_messages.account and mail_drafts.account. */
    public const PREFIX = 'mailbox.';

    public const PER_PERSON = 10;

    private const SECRETS_PER_PERSON = 100;

    public function __construct(
        private readonly CredentialAccess $access,
        private readonly MailServerCheck $servers,
        private readonly OutsideThreads $threads,
    ) {}

    public static function ready(): bool
    {
        return Schema::hasTable('connected_mailboxes');
    }

    public function find(string $userId, string $id): ?object
    {
        return self::ready() && Str::isUuid($id) ? DB::table('connected_mailboxes')->where('id', $id)->where('user_id', $userId)->first() : null;
    }

    public function byAccount(string $userId, string $account): ?object
    {
        return self::ready() ? DB::table('connected_mailboxes')->where('user_id', $userId)->where('account', $account)->first() : null;
    }

    /**
     * The mailboxes of a person for a page. No credential is in it.
     *
     * @return list<array<string, mixed>>
     */
    public function list(string $userId): array
    {
        if (! self::ready()) {
            return [];
        }

        return DB::table('connected_mailboxes')->where('user_id', $userId)->orderBy('created_at')->limit(self::PER_PERSON)->get()
            ->map(fn ($b) => [
                'id' => (string) $b->id, 'account' => (string) $b->account, 'name' => (string) $b->name, 'address' => (string) $b->address,
                'sends' => $b->smtp_secret_id !== null, 'enabled' => (bool) $b->enabled, 'status' => $b->last_status, 'message' => $b->last_message,
                'checked_at' => $b->last_checked_at,
            ])->all();
    }

    /**
     * The accounts a new mail of this person can go out from: the address on this box, then each
     * running mailbox that sends.
     *
     * @return list<array{account: string, address: string}>
     */
    public function senders(string $userId): array
    {
        $out = [];
        $own = rescue(fn () => app(NodeMailSettings::class)->enabled() && app(NodeMailOut::class)->ownServer() ? app(NodeMailDomains::class)->addressOf($userId) : null, null, false);
        if ($own !== null) {
            $out[] = ['account' => NodeMailInbox::ACCOUNT, 'address' => $own];
        }
        foreach ($this->list($userId) as $box) {
            if ($box['sends'] && $box['enabled']) {
                $out[] = ['account' => $box['account'], 'address' => $box['address']];
            }
        }

        return $out;
    }

    /**
     * W-0568, W-0547: the account an answer to a mail of $account goes out from. That account when it can
     * send, else the first account of the person that can. Null when nothing of theirs sends.
     */
    public function senderFor(string $userId, ?string $account): ?string
    {
        $account = trim((string) $account);

        return $account !== '' && ! $this->readsOnly($userId, $account) ? $account : ($this->senders($userId)[0]['account'] ?? null);
    }

    /**
     * True when mail of this account is read and never sent by this box: a Microsoft or Google account,
     * and a mailbox with no sending server or a stopped one. A person's own mail program with a key
     * for sending (mail:send) delivers approved mail of every account but a mailbox of this box.
     */
    public function readsOnly(string $userId, string $account): bool
    {
        $box = $this->byAccount($userId, $account);
        if ($box !== null) {
            return $box->smtp_secret_id === null || ! (bool) $box->enabled;
        }
        if (! in_array(Integrations::base($account), AccountSync::PROVIDERS, true)) {
            return false;
        }

        return ! DB::table('api_keys')->where('user_id', $userId)->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->limit(100)->pluck('scopes')
            ->contains(fn ($s) => in_array('mail:send', (array) json_decode((string) $s, true), true));
    }

    /**
     * Signs in and saves a mailbox. With a password, the servers are named here and the credentials are
     * made here. Without one, the person names credentials they may use.
     *
     * @param  array<string, mixed>  $d  address, name, username, password, imap_host, imap_port, smtp_host, smtp_port, imap_secret_id, smtp_secret_id
     * @return array{ok: bool, id?: string, part?: string, reason?: string, message?: string}
     */
    public function add(string $userId, array $d): array
    {
        $no = fn (string $message, string $reason = 'other', string $part = 'imap') => ['ok' => false, 'part' => $part, 'reason' => $reason, 'message' => $message];
        if (! self::ready()) {
            return $no(__('This box needs a database update first.'));
        }
        $address = mb_strtolower(trim((string) ($d['address'] ?? '')));
        if (strlen($address) > 254 || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            return $no(__('Enter a mail address like name@example.org.'));
        }
        if (DB::table('connected_mailboxes')->where('user_id', $userId)->count() >= self::PER_PERSON) {
            return $no(__('You have the largest number of mailboxes. Remove one first.'));
        }
        if (DB::table('connected_mailboxes')->where('user_id', $userId)->where('address', $address)->exists()) {
            return $no(__('That mailbox is connected already.'));
        }

        $typed = (string) ($d['password'] ?? '') !== '';
        $use = [];
        foreach (['imap', 'smtp'] as $type) {
            if ($typed) {
                $host = strtolower(trim((string) ($d[$type.'_host'] ?? '')));
                if ($host === '') {
                    continue;
                }
                $use[$type] = ['host' => $host, 'port' => (int) ($d[$type.'_port'] ?? 0) ?: MailServerCheck::TLS_PORTS[$type],
                    'user' => trim((string) ($d['username'] ?? '')) ?: $address, 'password' => (string) $d['password'], 'secret_id' => null];
            } elseif (! empty($d[$type.'_secret_id'])) {
                $open = $this->open($userId, (string) $d[$type.'_secret_id'], $type);
                if ($open === null) {
                    return $no(__('Pick a stored mailbox credential that you own or that is shared with you.'), 'no_credential', $type);
                }
                $use[$type] = $open + ['secret_id' => (string) $d[$type.'_secret_id']];
            }
        }
        if (! isset($use['imap'])) {
            return $no(__('Name the server for reading mail.'), 'no_credential');
        }
        foreach ($use as $type => $u) {
            $r = $type === 'imap' ? $this->servers->imap($u['host'], $u['port'], $u['user'], $u['password']) : $this->servers->smtp($u['host'], $u['port'], $u['user'], $u['password']);
            if (! $r['ok']) {
                return $no($r['message'], $r['reason'], $type);
            }
        }
        if ($typed && DB::table('user_secrets')->where('user_id', $userId)->count() + count($use) > self::SECRETS_PER_PERSON) {
            return $no(__('Too many stored secrets.'));
        }

        $id = (string) Str::uuid();
        $name = mb_substr(trim((string) ($d['name'] ?? '')) ?: $address, 0, 80);
        DB::transaction(function () use ($id, $userId, $address, $name, $typed, $use) {
            $ids = [];
            foreach ($use as $type => $u) {
                $ids[$type] = $u['secret_id'] ?? $this->store($userId, $type, $address, $u);
            }
            DB::table('connected_mailboxes')->insert([
                'id' => $id, 'user_id' => $userId, 'account' => self::PREFIX.substr(str_replace('-', '', $id), 0, 12), 'name' => $name, 'address' => $address,
                'imap_secret_id' => $ids['imap'], 'smtp_secret_id' => $ids['smtp'] ?? null, 'own_secrets' => $typed, 'enabled' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        // The mail of people the person knows shows in the one list of conversations. The mailbox works without it.
        $box = $this->find($userId, $id);
        if (Schema::hasTable('outside_channels')) {
            rescue(fn () => $this->threads->saveChannel($userId, ['kind' => 'email', 'account' => $box->account, 'label' => $name, 'enabled' => true]));
        }

        return ['ok' => true, 'id' => $id];
    }

    /**
     * The values of a stored mailbox credential this person may use, or null.
     *
     * @return array{host: string, port: int, user: string, password: string}|null
     */
    public function open(string $userId, string $secretId, string $type): ?array
    {
        $row = Str::isUuid($secretId) ? DB::table('user_secrets')->where('id', $secretId)->where('credential_type', $type)->first() : null;
        if ($row === null || ! $this->access->mayUse($userId, $row, 'connect')) {
            return null;
        }
        $password = $this->access->open($userId, $row, 'connect');
        $details = json_decode((string) ($row->details ?? ''), true) ?: [];

        return $password === null ? null : ['host' => trim((string) ($details['host'] ?? '')), 'port' => (int) ($details['port'] ?? 0),
            'user' => trim((string) ($details['username'] ?? '')), 'password' => $password];
    }

    /** Starts a copy of each running mailbox of a person. Returns how many. */
    public function copyAll(string $userId): int
    {
        $on = array_filter($this->list($userId), fn ($b) => $b['enabled']);
        foreach ($on as $box) {
            CopyMailbox::dispatch($box['id']);
        }

        return count($on);
    }

    /** Stops or starts the copy of a mailbox. A stopped mailbox also sends nothing. */
    public function switch(string $userId, string $id, bool $on): bool
    {
        return self::ready() && DB::table('connected_mailboxes')->where('id', $id)->where('user_id', $userId)->update(['enabled' => $on, 'updated_at' => now()]) === 1;
    }

    /** Ends the connection. The credentials made with it go too. The copied mail stays, or goes when asked. */
    public function remove(string $userId, string $id, bool $withMail = false): bool
    {
        $box = $this->find($userId, $id);
        if ($box === null) {
            return false;
        }
        DB::transaction(function () use ($box, $userId) {
            DB::table('connected_mailboxes')->where('id', $box->id)->delete();
            if (Schema::hasTable('outside_channels')) {
                DB::table('outside_channels')->where('user_id', $userId)->where('kind', 'email')->where('account', $box->account)->delete();
            }
            // An approved mail of this mailbox has no way out any more. It goes back to the approval list.
            DB::table('mail_drafts')->where('user_id', $userId)->where('account', $box->account)->where('status', 'approved')->update(['status' => 'pending', 'updated_at' => now()]);
            if ((bool) $box->own_secrets) {
                DB::table('user_secrets')->where('user_id', $userId)->whereIn('id', array_filter([$box->imap_secret_id, $box->smtp_secret_id]))->delete();
            }
        });
        while ($withMail) {
            $ids = DB::table('mail_messages')->where('user_id', $userId)->where('account', $box->account)->limit(500)->pluck('id')->all();
            if ($ids === []) {
                break;
            }
            DB::table('mail_messages')->where('user_id', $userId)->whereIn('id', $ids)->delete();
        }

        return true;
    }

    /** @param array{host: string, port: int, user: string, password: string} $u */
    private function store(string $userId, string $type, string $address, array $u): string
    {
        $id = (string) Str::uuid();
        DB::table('user_secrets')->insert(CredentialVault::seal('user', $userId, $id, $u['password']) + [
            // The end of the id keeps the name free, so an older credential of the same name is never replaced.
            'id' => $id, 'user_id' => $userId, 'name' => mb_substr($address, 0, 60).' '.$type.' '.substr($id, 0, 8), 'provider' => $type,
            'hint' => SecretVault::hint($u['password']), 'owner_type' => 'user', 'owner_id' => $userId, 'credential_type' => $type,
            'details' => json_encode(['host' => $u['host'], 'port' => (string) $u['port'], 'username' => $u['user']]), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->access->log((object) ['id' => $id], $userId, 'add', 'ok', null, 'mailbox');

        return $id;
    }
}
