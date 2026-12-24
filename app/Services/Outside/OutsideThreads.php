<?php

namespace App\Services\Outside;

use App\Services\Credentials\CredentialAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * People outside the mesh (W-0547): the threads a person has with someone who has no node,
 * by email or by telephone.
 *
 * This class owns the store (outside_channels, outside_threads, outside_messages) and is the only
 * caller of the channel adapters. A conversation list reads threads through OutsideThreads::for().
 *
 * The sending rule: a reply is stored as "pending" and nothing leaves the box. Only the owner's
 * yes in a signed-in session (approve) hands it to the adapter. An email reply also sits in the
 * mail approval list, so a yes given there counts too.
 */
class OutsideThreads
{
    public const KINDS = ['email', 'telephone'];

    /** The most channels one person may set up. */
    private const MAX_CHANNELS = 10;

    public function __construct(
        private readonly EmailChannel $email,
        private readonly TelephoneChannel $telephone,
        private readonly CredentialAccess $access,
        // Lane twilio-calls (W-0622): a telephone channel whose settings say "twilio" is served by this adapter.
        private readonly TwilioChannel $twilio,
    ) {}

    /**
     * The read interface for a conversation list: a person's outside threads, newest first.
     * Each row holds id, kind, address, name, contact_id, last_at, last_preview, unread and waiting
     * (the count of replies that wait for the person's yes). Reads the store only.
     *
     * @param  object|string  $user  a user or a user id
     * @return Collection<int, array<string, mixed>>
     */
    public static function for(object|string $user, int $limit = 200): Collection
    {
        if (! Schema::hasTable('outside_threads')) {
            return collect();
        }

        return app(self::class)->threads(is_object($user) ? (string) $user->id : $user, $limit);
    }

    /** @return Collection<int, array<string, mixed>> */
    public function threads(string $uid, int $limit = 200): Collection
    {
        $rows = DB::table('outside_threads')->where('user_id', $uid)->orderByDesc('last_at')->limit(max(1, min($limit, 500)))->get();
        $waiting = $rows->isEmpty() ? collect() : DB::table('outside_messages')->where('user_id', $uid)->where('status', 'pending')
            ->whereIn('thread_id', $rows->pluck('id')->all())->groupBy('thread_id')->selectRaw('thread_id, count(*) as n')->pluck('n', 'thread_id');

        return $rows->map(fn ($t) => [
            'id' => (string) $t->id, 'kind' => (string) $t->channel_kind, 'address' => (string) $t->address, 'name' => $t->name,
            'contact_id' => $t->contact_id, 'last_at' => $t->last_at, 'last_preview' => $t->last_preview,
            'unread' => (int) $t->unread, 'waiting' => (int) ($waiting[$t->id] ?? 0),
        ])->values();
    }

    /** The adapter of a channel kind. A telephone channel set up for Twilio is served by the Twilio adapter. */
    public function adapter(string $kind, ?object $channel = null): ChannelAdapter
    {
        if ($kind === 'telephone' && TwilioChannel::is($channel)) {
            return $this->twilio;
        }

        return match ($kind) {
            'email' => $this->email,
            'telephone' => $this->telephone,
            default => throw new \InvalidArgumentException(__('Unknown channel kind.')),
        };
    }

    /** An outside address in its stored form, or null when it is not one. Email is lower case. A number is digits after a +. */
    public static function normalize(string $kind, string $address): ?string
    {
        $a = trim($address);
        if ($kind === 'email') {
            $a = mb_strtolower($a);

            return strlen($a) <= 255 && filter_var($a, FILTER_VALIDATE_EMAIL) ? $a : null;
        }
        if ($kind !== 'telephone') {
            return null;
        }
        $digits = (string) preg_replace('/[^0-9]/', '', $a);

        return strlen($digits) >= 3 && strlen($digits) <= 16 ? '+'.$digits : null;
    }

    /**
     * A person's channels for the page. The credential is named, never returned.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function channels(string $uid): Collection
    {
        $rows = DB::table('outside_channels')->where('user_id', $uid)->orderBy('created_at')->limit(self::MAX_CHANNELS)->get();
        $ids = $rows->pluck('secret_id')->merge($rows->pluck('signing_secret_id'))->filter()->unique()->values()->all();
        $names = $ids === [] ? collect() : DB::table('user_secrets')->whereIn('id', $ids)->pluck('name', 'id');

        return $rows->map(fn ($c) => [
            'id' => (string) $c->id, 'kind' => (string) $c->kind, 'label' => (string) $c->label, 'account' => $c->account,
            'enabled' => (bool) $c->enabled,
            'adapter' => TwilioChannel::is($c) ? 'twilio' : (string) $c->kind,
            'settings' => $c->kind === 'telephone' ? (TwilioChannel::is($c) ? TwilioChannel::shown($c) : TelephoneChannel::config($c)) : null,
            'secret_id' => $c->secret_id, 'credential' => $c->secret_id ? ($names[$c->secret_id] ?? null) : null,
            'signing_secret_id' => $c->signing_secret_id, 'signing_credential' => $c->signing_secret_id ? ($names[$c->signing_secret_id] ?? null) : null,
            'hook_url' => $c->hook_token ? (TwilioChannel::is($c) ? TwilioChannel::hook($c, 'sms') : url('/api/v1/outside/hook/'.$c->hook_token)) : null,
        ] + $this->adapter((string) $c->kind, $c)->describe($c))->values();
    }

    /**
     * Adds a channel or changes one. Returns a plain sentence when it cannot be saved.
     *
     * @param  array<string, mixed>  $d  id, kind, label, account, config, secret_id, signing_secret_id, enabled
     */
    public function saveChannel(string $uid, array $d): object|string
    {
        $kind = (string) ($d['kind'] ?? '');
        if (! in_array($kind, self::KINDS, true)) {
            return __('That kind of channel is not known.');
        }
        $existing = empty($d['id']) ? null : DB::table('outside_channels')->where('id', $d['id'])->where('user_id', $uid)->where('kind', $kind)->first();
        if (! empty($d['id']) && ! $existing) {
            return __('That channel was not found.');
        }
        $row = ['enabled' => (bool) ($d['enabled'] ?? true), 'updated_at' => now()];
        if ($kind === 'email') {
            $account = mb_substr(trim((string) ($d['account'] ?? '')), 0, 80);
            if ($account === '') {
                return __('Choose the mail account this channel uses.');
            }
            // One channel per mail account.
            $existing ??= DB::table('outside_channels')->where('user_id', $uid)->where('kind', 'email')->where('account', $account)->first();
            $row += ['account' => $account, 'label' => mb_substr(trim((string) ($d['label'] ?? '')) ?: $account, 0, 80)];
        } else {
            $config = (array) ($d['config'] ?? []);
            $credential = empty($d['secret_id']) ? null : DB::table('user_secrets')->where('id', $d['secret_id'])->first();
            $settings = ($config['adapter'] ?? '') === 'twilio' ? TwilioChannel::settings($config, $credential) : TelephoneChannel::settings($config);
            if (is_string($settings)) {
                return $settings;
            }
            foreach (['secret_id', 'signing_secret_id'] as $column) {
                $id = $d[$column] ?? null;
                if (empty($id)) {
                    $row[$column] = null;

                    continue;
                }
                $secret = DB::table('user_secrets')->where('id', $id)->first();
                if (! $secret || in_array($secret->kind ?? null, [CredentialAccess::ASSET_KIND, CredentialAccess::ORG_ACCOUNT_KIND], true) || ! $this->access->mayUse($uid, $secret, 'connect')) {
                    return __('That credential is not one you can use.');
                }
                $row[$column] = (string) $secret->id;
            }
            if ($row['secret_id'] === null) {
                return __('Choose the stored credential of the telephone service.');
            }
            $row += ['config' => json_encode($settings), 'label' => mb_substr(trim((string) ($d['label'] ?? '')) ?: ($settings['provider'] ?: __('Telephone')), 0, 80)];
        }
        if ($existing) {
            DB::table('outside_channels')->where('id', $existing->id)->update($row);

            return DB::table('outside_channels')->where('id', $existing->id)->first();
        }
        if (DB::table('outside_channels')->where('user_id', $uid)->count() >= self::MAX_CHANNELS) {
            return __('Remove a channel first.');
        }
        $id = (string) Str::uuid();
        DB::table('outside_channels')->insert($row + [
            'id' => $id, 'user_id' => $uid, 'kind' => $kind,
            'hook_token' => $kind === 'telephone' ? Str::random(40) : null,
            // Email starts from the last thirty days, so a new channel does not read the whole mailbox.
            'collected_at' => $kind === 'email' ? now()->subDays(30) : null,
            'created_at' => now(),
        ]);

        return DB::table('outside_channels')->where('id', $id)->first();
    }

    public function removeChannel(string $uid, string $id): bool
    {
        return DB::table('outside_channels')->where('id', $id)->where('user_id', $uid)->delete() === 1;
    }

    /** The channel a webhook address names, when it is switched on. */
    public function channelByToken(string $token): ?object
    {
        return DB::table('outside_channels')->where('hook_token', $token)->where('enabled', true)->first();
    }

    /** Reads new mail of every email channel of this person into threads. One bounded batch a channel. */
    public function collect(string $uid): int
    {
        $stored = 0;
        foreach (DB::table('outside_channels')->where('user_id', $uid)->where('kind', 'email')->where('enabled', true)->limit(self::MAX_CHANNELS)->get() as $channel) {
            $stored += $this->take($channel, $this->email->receive($channel));
        }

        return $stored;
    }

    /**
     * Stores inbound messages of one channel. A message from a blocked contact, from an address that
     * is not one, or already stored is left out. Returns how many were stored.
     *
     * @param  list<array<string, mixed>>  $inbound
     */
    public function take(object $channel, array $inbound): int
    {
        $uid = (string) $channel->user_id;
        $kind = (string) $channel->kind;
        $stored = 0;
        foreach ($inbound as $m) {
            $address = self::normalize($kind, (string) ($m['address'] ?? ''));
            if ($address === null) {
                continue;
            }
            $card = $this->contact($uid, $kind, $address);
            if ($card && $card->contact_class === 'blocked') {
                continue;
            }
            $thread = $this->open($uid, $kind, $address, isset($m['name']) ? (string) $m['name'] : null, $card);
            $at = $m['at'] ?? now();
            $body = (string) ($m['body'] ?? '');
            $external = empty($m['external_id']) ? null : mb_substr((string) $m['external_id'], 0, 200);
            // The unique index names the channel. A channel that was removed and set up again has a new id,
            // so the thread is asked too: a message it already holds is not stored a second time.
            if ($external !== null && DB::table('outside_messages')->where('thread_id', $thread->id)->where('direction', 'in')->where('external_id', $external)->exists()) {
                continue;
            }
            $id = (string) Str::uuid();
            $n = DB::table('outside_messages')->insertOrIgnore([
                'id' => $id, 'thread_id' => $thread->id, 'user_id' => $uid, 'channel_id' => $channel->id,
                'direction' => 'in', 'kind' => 'message', 'subject' => isset($m['subject']) ? mb_substr((string) $m['subject'], 0, 400) : null,
                'body' => $body, 'external_id' => $external,
                'status' => 'received', 'created_at' => $at, 'updated_at' => now(),
            ]);
            if ($n === 0) {
                continue;
            }
            DB::table('outside_threads')->where('id', $thread->id)->update([
                'last_at' => $at, 'last_preview' => self::preview($body), 'unread' => DB::raw('unread + 1'), 'updated_at' => now(),
            ]);
            $stored++;
            // The person is told on their devices, as for a message inside the mesh.
            app(OutsideNotice::class)->raise($uid, (string) $thread->id, $id, $at);
        }

        return $stored;
    }

    /** The thread with one outside address. It is made when it does not exist and matched to a contact card. */
    public function open(string $uid, string $kind, string $address, ?string $name = null, ?object $card = null): object
    {
        $where = ['user_id' => $uid, 'channel_kind' => $kind, 'address' => $address];
        $card ??= $this->contact($uid, $kind, $address);
        $thread = DB::table('outside_threads')->where($where)->first();
        if (! $thread) {
            DB::table('outside_threads')->insertOrIgnore($where + [
                'id' => (string) Str::uuid(), 'contact_id' => $card->id ?? null,
                'name' => mb_substr(trim((string) ($card->name ?? $name ?? '')), 0, 160) ?: null,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return DB::table('outside_threads')->where($where)->first();
        }
        // A contact card added later is matched the next time the thread is used.
        if ($card && (string) $thread->contact_id !== (string) $card->id) {
            DB::table('outside_threads')->where('id', $thread->id)->update(['contact_id' => $card->id, 'name' => mb_substr((string) $card->name, 0, 160), 'updated_at' => now()]);
            $thread = DB::table('outside_threads')->where('id', $thread->id)->first();
        }

        return $thread;
    }

    /** One thread of this person, or null. Another person's thread is never returned. */
    public function thread(string $uid, string $id): ?object
    {
        return DB::table('outside_threads')->where('id', $id)->where('user_id', $uid)->first();
    }

    /**
     * The newest messages of a thread, oldest first. Opening the thread marks it read.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function messages(string $uid, string $threadId, int $limit = 200): Collection
    {
        $thread = $this->thread($uid, $threadId);
        if (! $thread) {
            return collect();
        }
        $adapter = $this->adapter((string) $thread->channel_kind);
        // A message that left through another queue (the mail approval list) takes its state from there.
        foreach (DB::table('outside_messages')->where('thread_id', $threadId)->where('user_id', $uid)->whereIn('status', ['pending', 'approved', 'failed'])->limit(50)->get() as $open) {
            $now = $adapter->status($open);
            // A mail that came back keeps the word "failed" and its reason until the person decides again.
            if ($now !== null && ! ($open->status === 'failed' && $now === 'pending') && $now !== $open->status) {
                DB::table('outside_messages')->where('id', $open->id)->update(['status' => $now, 'sent_at' => $now === 'sent' ? now() : $open->sent_at, 'updated_at' => now()]);
            }
        }
        if ((int) $thread->unread > 0) {
            DB::table('outside_threads')->where('id', $threadId)->update(['unread' => 0, 'updated_at' => now()]);
        }

        return DB::table('outside_messages')->where('thread_id', $threadId)->where('user_id', $uid)->orderByDesc('created_at')->limit(max(1, min($limit, 500)))
            ->get(['id', 'direction', 'kind', 'subject', 'body', 'status', 'error', 'created_at', 'sent_at'])
            ->reverse()->values()->map(fn ($m) => (array) $m);
    }

    /**
     * Holds a reply for the owner's yes. Nothing is sent here. Returns a plain sentence when it cannot be held.
     */
    public function reply(string $uid, string $threadId, string $body, ?object $from = null): object|string
    {
        $thread = $this->thread($uid, $threadId);
        if (! $thread) {
            return __('That thread was not found.');
        }
        $body = trim($body);
        if ($body === '') {
            return __('Write the reply first.');
        }
        $channel = $from ?? $this->channelFor($thread);
        if (! $channel) {
            return __('Set up this channel first.');
        }
        $id = (string) Str::uuid();
        DB::transaction(function () use ($id, $thread, $channel, $uid, $body) {
            DB::table('outside_messages')->insert([
                'id' => $id, 'thread_id' => $thread->id, 'user_id' => $uid, 'channel_id' => $channel->id, 'direction' => 'out', 'kind' => 'message',
                'body' => $body, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $extra = $this->adapter((string) $thread->channel_kind, $channel)->hold($channel, $thread, DB::table('outside_messages')->where('id', $id)->first());
            if ($extra !== []) {
                DB::table('outside_messages')->where('id', $id)->update($extra);
            }
            DB::table('outside_threads')->where('id', $thread->id)->update(['last_at' => now(), 'last_preview' => self::preview($body), 'updated_at' => now()]);
        });

        return DB::table('outside_messages')->where('id', $id)->first();
    }

    /**
     * The owner's yes. Call it only from a signed-in session of the owner. The message is claimed
     * first, so two presses send once. Returns a plain sentence when the message is not waiting.
     */
    public function approve(string $uid, string $messageId): object|string
    {
        $message = DB::table('outside_messages')->where('id', $messageId)->where('user_id', $uid)->where('direction', 'out')->where('kind', 'message')->first();
        if (! $message) {
            return __('That message was not found.');
        }
        $claimed = DB::table('outside_messages')->where('id', $messageId)->where('user_id', $uid)->whereIn('status', ['pending', 'failed'])
            ->update(['status' => 'approved', 'approved_at' => now(), 'error' => null, 'updated_at' => now()]);
        if ($claimed !== 1) {
            return __('That message is not waiting for your yes.');
        }
        $thread = $this->thread($uid, (string) $message->thread_id);
        $channel = $thread ? $this->channelFor($thread, $message->channel_id) : null;
        try {
            $result = $channel
                ? $this->adapter((string) $thread->channel_kind, $channel)->send($channel, $thread, $message)
                : ['state' => 'failed', 'error' => __('Set up this channel first.')];
        } catch (\Throwable $e) {
            // The message was claimed as "approved". Without this it would stay there and could not be sent again.
            report($e);
            $result = ['state' => 'failed', 'error' => __('The message could not be sent.')];
        }
        $state = in_array($result['state'] ?? '', ['sent', 'approved', 'rejected', 'failed'], true) ? $result['state'] : 'failed';
        DB::table('outside_messages')->where('id', $messageId)->update([
            'status' => $state, 'sent_at' => $state === 'sent' ? now() : null,
            'error' => $state === 'failed' ? mb_substr((string) ($result['error'] ?? __('The message could not be sent.')), 0, 200) : null, 'updated_at' => now(),
        ]);

        return DB::table('outside_messages')->where('id', $messageId)->first();
    }

    /** W-0547: an approved mail could not leave. The message in its conversation says so, with the reason. The owner can send it again. */
    public static function mailFailed(string $draftId, string $note): void
    {
        if (Schema::hasTable('outside_messages')) {
            DB::table('outside_messages')->where('mail_draft_id', $draftId)->whereIn('status', ['pending', 'approved'])
                ->update(['status' => 'failed', 'error' => mb_substr($note, 0, 200), 'updated_at' => now()]);
        }
    }

    /**
     * W-0547: begins a conversation with a person outside the mesh. The first message is held for the
     * owner's yes, as every reply is. $from names the mail account it goes out from; that account becomes
     * a channel when it is none yet. Returns the held message, or a plain sentence when it cannot begin.
     */
    public function begin(string $uid, string $kind, string $address, string $body, ?string $from = null): object|string
    {
        $clean = in_array($kind, self::KINDS, true) ? self::normalize($kind, $address) : null;
        if ($clean === null) {
            return $kind === 'telephone' ? __('Enter a telephone number with its country code, for example +15555550100.') : __('Enter a mail address like name@example.org.');
        }
        if (trim($body) === '') {
            return __('Write the message first.');
        }
        $channel = null;
        if ($kind === 'email' && $from !== null && $from !== '') {
            $sender = collect(app(\App\Services\Mailboxes\Mailboxes::class)->senders($uid))->firstWhere('account', $from);
            if ($sender === null) {
                return __('That mail account cannot send. Choose another one.');
            }
            $channel = DB::table('outside_channels')->where('user_id', $uid)->where('kind', 'email')->where('account', $from)->where('enabled', true)->first()
                ?? $this->saveChannel($uid, ['kind' => 'email', 'account' => $from, 'label' => $sender['address'], 'enabled' => true]);
            if (is_string($channel)) {
                return $channel;
            }
            $channel->reply_from = $from;
        } elseif (! $this->has($uid, $kind)) {
            return __('Set up this channel first.');
        }
        $card = $this->contact($uid, $kind, $clean);
        if ($card !== null && $card->contact_class === 'blocked') {
            return __('You blocked this person. Change that on the contact card first.');
        }

        return $this->reply($uid, (string) $this->open($uid, $kind, $clean, null, $card)->id, $body, $channel);
    }

    /** Does this person have a channel of this kind that is on? */
    public function has(string $uid, string $kind): bool
    {
        return DB::table('outside_channels')->where('user_id', $uid)->where('kind', $kind)->where('enabled', true)->exists();
    }

    /** W-0547: calls a number the person typed. Returns the line of the call, or a plain sentence when it cannot be tried. */
    public function callNumber(string $uid, string $number): object|string
    {
        $address = TwilioChannel::e164($number);
        if ($address === null) {
            return __('Enter a telephone number with its country code, for example +15555550100.');
        }
        $card = $this->contact($uid, 'telephone', $address);
        if ($card !== null && $card->contact_class === 'blocked') {
            return __('You blocked this person. Change that on the contact card first.');
        }

        return $this->askCall($uid, (string) $this->open($uid, 'telephone', $address, null, $card)->id);
    }

    /** The owner's no. A message that waits, or that failed, is dropped. */
    public function discard(string $uid, string $messageId): bool
    {
        $message = DB::table('outside_messages')->where('id', $messageId)->where('user_id', $uid)->where('direction', 'out')->first();
        if (! $message) {
            return false;
        }
        $n = DB::table('outside_messages')->where('id', $messageId)->where('user_id', $uid)->whereIn('status', ['pending', 'failed'])
            ->update(['status' => 'rejected', 'updated_at' => now()]);
        if ($n !== 1) {
            return false;
        }
        $thread = $this->thread($uid, (string) $message->thread_id);
        if ($thread) {
            $this->adapter((string) $thread->channel_kind)->withdraw($message);
        }

        return true;
    }

    /**
     * Asks for a voice call on a telephone thread. The adapter's answer is kept on the thread. A Twilio
     * number places the call (state "calling"). When no number of the person can place it, the person's
     * own softphone does (state "placed"). With neither, the answer says what is missing.
     */
    public function askCall(string $uid, string $threadId): object|string
    {
        $thread = $this->thread($uid, $threadId);
        if (! $thread) {
            return __('That thread was not found.');
        }
        if ($thread->channel_kind !== 'telephone') {
            return __('A call needs a telephone number.');
        }
        $channel = $this->channelFor($thread);
        $result = $channel ? $this->adapter('telephone', $channel)->call($channel, $thread) : ['state' => 'needs_service'];
        if (in_array($result['state'] ?? '', ['needs_service', 'needs_device'], true)) {
            $result = $this->bySoftphone($uid, (string) $thread->address) ?? $result;
        }

        return $this->noteCall($uid, $thread, $channel->id ?? null, $result);
    }

    /** Dials through the person's softphone. Null when none is connected. */
    private function bySoftphone(string $uid, string $address): ?array
    {
        $phone = app(Softphone::class);
        if (! $phone->connected($uid)) {
            return null;
        }

        return match ($phone->dial($uid, $address, null, false)) {
            'ok' => ['state' => 'placed'],
            'setup' => ['state' => 'failed', 'note' => __('The phone is not fully set up. Set the SIP domain under Connected services.')],
            'silent' => ['state' => 'failed', 'note' => __('The phone service did not answer.')],
            default => ['state' => 'failed', 'note' => __('The phone service refused the call.')],
        };
    }

    /**
     * Writes a call the person placed in its conversation. Used by askCall and by the softphone.
     *
     * @param  array{state?: string, note?: string, external_id?: ?string}  $result
     */
    public function noteCall(string $uid, object $thread, ?string $channelId, array $result): object
    {
        $state = (string) ($result['state'] ?? 'needs_service');
        $id = (string) Str::uuid();
        DB::table('outside_messages')->insert([
            'id' => $id, 'thread_id' => $thread->id, 'user_id' => $uid, 'channel_id' => $channelId, 'direction' => 'out', 'kind' => 'call',
            // Lane twilio-calls: a placed call keeps the provider's id, so its final state can be written later.
            'body' => mb_substr((string) ($result['note'] ?? ''), 0, 500), 'external_id' => empty($result['external_id']) ? null : (string) $result['external_id'],
            'status' => mb_substr($state, 0, 16), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('outside_threads')->where('id', $thread->id)->whereNull('last_at')->update(['last_at' => now(), 'updated_at' => now()]);

        return DB::table('outside_messages')->where('id', $id)->first();
    }

    /**
     * W-0548: the newest calls of a person, in and out, for the phone page. A call of a hidden number has
     * no conversation. "voicemail" is the id the voicemail is played by.
     *
     * @return list<array<string, mixed>>
     */
    public function recentCalls(string $uid, int $limit = 20): array
    {
        if (! Schema::hasTable('outside_messages')) {
            return [];
        }
        $rows = DB::table('outside_messages as m')->join('outside_threads as t', 't.id', '=', 'm.thread_id')->where('m.user_id', $uid)->where('m.kind', 'call')
            ->orderByDesc('m.created_at')->limit($limit)->get(['m.id', 'm.direction', 'm.status', 'm.created_at', 't.id as thread_id', 't.name', 't.address']);
        $hidden = Schema::hasTable('telephone_calls') ? DB::table('telephone_calls')->where('user_id', $uid)->whereNull('thread_id')
            ->orderByDesc('created_at')->limit($limit)->get(['id', 'direction', 'status', 'created_at']) : collect();

        return $rows->concat($hidden)->sortByDesc(fn ($c) => (string) $c->created_at)->take($limit)->map(fn ($c) => [
            'id' => (string) $c->id, 'direction' => (string) $c->direction, 'status' => (string) $c->status, 'at' => $c->created_at,
            'thread_id' => $c->thread_id ?? null, 'name' => $c->name ?? null, 'number' => $c->address ?? null,
            'voicemail' => $c->status === 'voicemail' ? (string) $c->id : null,
        ])->values()->all();
    }

    /** The person's channel for a thread: the named one when it still exists, else their first one of the thread's kind that is on. */
    private function channelFor(object $thread, mixed $preferred = null): ?object
    {
        $own = fn () => DB::table('outside_channels')->where('user_id', $thread->user_id)->where('kind', $thread->channel_kind)->where('enabled', true);
        $preferred ??= DB::table('outside_messages')->where('thread_id', $thread->id)->where('direction', 'in')->orderByDesc('created_at')->value('channel_id');

        $named = $preferred ? $own()->where('id', $preferred)->first() : null;
        if ($named !== null || $thread->channel_kind !== 'email') {
            return $named ?? $own()->orderBy('created_at')->first();
        }
        // W-0547: a mail account that sends comes before one that only reads.
        $boxes = app(\App\Services\Mailboxes\Mailboxes::class);
        $all = $own()->orderBy('created_at')->limit(self::MAX_CHANNELS)->get();

        return $all->first(fn ($c) => ! $boxes->readsOnly((string) $c->user_id, (string) $c->account)) ?? $all->first();
    }

    /** The contact card of an outside address, or null. Read from this person's own contacts only. */
    public function contact(string $uid, string $kind, string $address): ?object
    {
        if (! Schema::hasTable('crm_contacts')) {
            return null;
        }
        $q = DB::table('crm_contacts')->where('user_id', $uid)->whereNull('deleted_at');
        if ($kind === 'email') {
            $q->whereRaw('lower(email) = ?', [$address]);
        } else {
            $bare = ltrim($address, '+');
            $q->whereIn('phone', [$address, $bare]);
        }

        return $q->orderBy('name')->first(['id', 'name', 'contact_class']);
    }

    private static function preview(string $body): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/', ' ', $body)), 0, 200);
    }
}
