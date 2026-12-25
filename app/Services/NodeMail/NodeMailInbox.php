<?php

namespace App\Services\NodeMail;

use App\Services\Outside\OutsideThreads;
use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Lane node-mail (W-0501): mail that arrives at the node's own mail server.
 *
 * The mail container asks check() for each recipient while the sending server is still connected,
 * so an unknown recipient, a relay attempt and a sender over its limit are refused at receive time.
 * Then it hands each message to receive(), once for each recipient.
 *
 * A message is stored in the existing stores only:
 *   the inbox    mail_messages, with the account ACCOUNT;
 *   the thread   the outside thread of the sender (OutsideThreads), on the person's email channel of
 *                the account ACCOUNT, which this class sets up at the first message;
 *   the files    the file store of the messages (config messages.attachments.disk), each file under
 *                the size bound, listed in node_mail_attachments.
 * A reply on that thread goes through the existing approval rules and then out through this node
 * (NodeMailOut).
 */
class NodeMailInbox
{
    /** The mailbox label of mail that came through this node's own server. */
    public const ACCOUNT = 'node';

    public function __construct(
        private readonly NodeMailDomains $domains,
        private readonly NodeMailSettings $settings,
        private readonly MimeReader $reader,
        private readonly OutsideThreads $threads,
    ) {}

    public function ready(): bool
    {
        return $this->settings->ready() && Schema::hasTable('mail_messages') && Schema::hasTable('node_mail_log');
    }

    /** The largest message, in bytes. */
    public function maxBytes(): int
    {
        return $this->settings->limit('max_message_kb') * 1024;
    }

    /**
     * The answer for one recipient, before the message is sent: ok, unknown, relay, slow_down or off.
     */
    public function check(string $from, string $to): string
    {
        if (! $this->ready() || ! $this->settings->enabled()) {
            return 'off';
        }
        $found = $this->domains->recipient($to);
        if ($found['state'] !== 'ok') {
            return $found['state'];
        }

        return $this->overLimit($from) ? 'slow_down' : 'ok';
    }

    /**
     * Takes one message for one recipient. The answer state is kept, unknown, relay, too_big,
     * slow_down or off. `ids` are the inbox rows made, one for each person who receives it.
     *
     * @return array{state: string, ids: list<string>}
     */
    public function receive(string $raw, string $from, string $to): array
    {
        $from = mb_strtolower(trim($from, " \t\r\n<>"));
        $to = mb_strtolower(trim($to, " \t\r\n<>"));
        if (! $this->ready() || ! $this->settings->enabled()) {
            return ['state' => 'off', 'ids' => []];
        }
        $bytes = strlen($raw);
        if ($bytes > $this->maxBytes()) {
            $this->log('refused', $from, $to, null, 'too_big', $bytes);

            return ['state' => 'too_big', 'ids' => []];
        }
        $found = $this->domains->recipient($to);
        if ($found['state'] !== 'ok') {
            $this->log('refused', $from, $to, null, $found['state'], $bytes);

            return ['state' => $found['state'], 'ids' => []];
        }
        if ($this->overLimit($from)) {
            $this->log('refused', $from, $to, null, 'slow_down', $bytes);

            return ['state' => 'slow_down', 'ids' => []];
        }

        if (! empty($found['hosted'])) {
            return ['state' => $this->takeHosted($raw, $from, $to, $found), 'ids' => []];
        }

        return ['state' => 'kept', 'ids' => $this->store($raw, $from, $to, $found['users'] ?? [], $bytes)];
    }

    /**
     * W-0508: takes one message for a hosted inbox. A person of this box gets it in the inbox here.
     * For a person of a box below it is sealed and waits. The answer is kept, too_big or slow_down.
     *
     * @param  array{users?: list<string>, hosted?: string}  $found  the answer of NodeMailDomains::recipient()
     */
    public function takeHosted(string $raw, string $from, string $to, array $found): string
    {
        $bytes = strlen($raw);
        $state = 'kept';
        if ($bytes > $this->maxBytes()) {
            $state = 'too_big';
        } elseif ($this->overLimit($from)) {
            $state = 'slow_down';
        } elseif (($found['users'] ?? []) !== []) {
            $this->store($raw, $from, $to, $found['users'], $bytes);

            return 'kept';
        } elseif (! app(Hosted\HostedInboxHost::class)->keep((string) $found['hosted'], $raw, $from, $to)) {
            $state = 'slow_down'; // The inbox is full. The sending server tries again later.
        }
        $this->log($state === 'kept' ? 'in' : 'refused', $from, $to, null, $state, $bytes);

        return $state;
    }

    /**
     * Stores a message for each person. Mail sent by a person of this node to a person of this
     * node comes here too, without the mail server.
     *
     * @param  list<string>  $users
     * @return list<string>
     */
    public function store(string $raw, string $from, string $to, array $users, ?int $bytes = null): array
    {
        $mail = $this->reader->read($raw);
        $sender = $mail['from_email'] ?? (filter_var($from, FILTER_VALIDATE_EMAIL) ? $from : null);
        $key = $mail['message_id'] ?? hash('sha256', $raw);
        $text = $mail['text'];
        [$files, $left] = $this->fitFiles($mail['files']);
        if ($left !== []) {
            $text .= "\n\n".__('Files left out because they are too large: :left.', ['left' => ReaderLanguage::list($left)]);
        }
        $ids = [];
        foreach ($users as $uid) {
            if ($sender !== null && $this->blocked($uid, $sender)) {
                continue;
            }
            $id = (string) Str::uuid();
            // Each kept file gets its id now, so the message text can name the link that opens it.
            $kept = Schema::hasTable('node_mail_attachments') ? array_map(fn ($f) => $f + ['id' => (string) Str::uuid()], $files) : [];
            $body = $text;
            if ($kept !== []) {
                $body .= "\n\n".\App\Support\ReaderLanguage::as((string) $uid, fn () => __('Files:'))."\n".implode("\n", array_map(fn ($f) => '- '.$f['name'].': '.url('/settings/mail/files/'.$f['id']), $kept));
            }
            $n = DB::table('mail_messages')->insertOrIgnore([
                'id' => $id, 'user_id' => $uid, 'account' => self::ACCOUNT, 'external_id' => mb_substr($key, 0, 200),
                'from_name' => $mail['from_name'], 'from_email' => $sender, 'subject' => $mail['subject'] === '' ? null : $mail['subject'],
                'preview' => mb_substr((string) preg_replace('/\s+/u', ' ', $text), 0, 280), 'body' => mb_substr($body, 0, 200000),
                'received_at' => now(), 'is_read' => false, 'is_flagged' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($n === 0) {
                continue; // The same message reached this person before.
            }
            $ids[] = $id;
            $this->keepFiles($id, $uid, $kept);
            if ($sender !== null) {
                $this->thread($uid, $id, $sender, $mail['from_name'], $mail['subject'], $body);
            }
            $this->log('in', $from, $to, $uid, 'kept', $bytes ?? strlen($raw), $id);
            rescue(fn () => app(\App\Services\Notifier\Notifier::class)->toPerson($uid, 'mail', 3, fn () => __('New mail from :name', ['name' => $mail['from_name'] ?: $sender ?: __('someone')]), (string) $mail['subject'], 'mail:'.$id), null, false);
        }

        return $ids;
    }

    /**
     * The files of one inbox row, for its owner.
     *
     * @return list<array{id: string, name: string, mime: ?string, bytes: int}>
     */
    public function files(string $uid, string $mailId): array
    {
        if (! Schema::hasTable('node_mail_attachments')) {
            return [];
        }

        return DB::table('node_mail_attachments')->where('mail_message_id', $mailId)->where('user_id', $uid)->orderBy('created_at')->limit(64)
            ->get(['id', 'name', 'mime', 'bytes'])->map(fn ($f) => ['id' => (string) $f->id, 'name' => (string) $f->name, 'mime' => $f->mime, 'bytes' => (int) $f->bytes])->all();
    }

    /** Has this sender used up its limit for the hour? */
    private function overLimit(string $from): bool
    {
        $from = mb_strtolower(trim($from));
        if ($from === '') {
            return false; // A bounce has no sender. The size limit still holds.
        }

        return DB::table('node_mail_log')->where('direction', 'in')->where('peer', mb_substr($from, 0, 255))
            ->where('created_at', '>', now()->subHour())->count() >= $this->settings->limit('inbound_per_sender_hour');
    }

    /** Is the sender a blocked contact of this person? */
    private function blocked(string $uid, string $sender): bool
    {
        $card = $this->threads->contact($uid, 'email', mb_strtolower($sender));

        return $card !== null && $card->contact_class === 'blocked';
    }

    /**
     * Splits the files into those under the size bound and the names of those over it.
     *
     * @param  list<array{name: string, mime: string, content: string}>  $files
     * @return array{0: list<array{name: string, mime: string, content: string}>, 1: list<string>}
     */
    private function fitFiles(array $files): array
    {
        $max = $this->settings->limit('max_attachment_kb') * 1024;
        $keep = [];
        $left = [];
        foreach ($files as $file) {
            $name = \App\Services\Household\HouseholdFiles::safeName($file['name']);
            if (strlen($file['content']) > $max) {
                $left[] = $name;
            } else {
                $keep[] = ['name' => $name] + $file;
            }
        }

        return [$keep, $left];
    }

    /** The disk of the message files. */
    public static function disk(): string
    {
        return (string) config('messages.attachments.disk', config('household.files.disk', 'local'));
    }

    /** One kept file of its owner, or null. */
    public function file(string $uid, string $fileId): ?object
    {
        if (! Schema::hasTable('node_mail_attachments')) {
            return null;
        }

        return DB::table('node_mail_attachments')->where('id', $fileId)->where('user_id', $uid)->first(['id', 'name', 'mime', 'path']);
    }

    /** @param list<array{id: string, name: string, mime: string, content: string}> $files */
    private function keepFiles(string $mailId, string $uid, array $files): void
    {
        if ($files === [] || ! Schema::hasTable('node_mail_attachments')) {
            return;
        }
        $disk = self::disk();
        foreach ($files as $file) {
            $id = $file['id'];
            // The stored name is the id. The name from the message is kept in the row only.
            $path = 'mail/'.$uid.'/'.$mailId.'/'.$id;
            Storage::disk($disk)->put($path, $file['content']);
            DB::table('node_mail_attachments')->insert([
                'id' => $id, 'mail_message_id' => $mailId, 'user_id' => $uid, 'name' => mb_substr($file['name'], 0, 180),
                'mime' => mb_substr($file['mime'], 0, 120), 'bytes' => strlen($file['content']), 'path' => $path, 'created_at' => now(),
            ]);
        }
    }

    /** Puts the message in the thread with its sender, on the person's email channel of this node. */
    private function thread(string $uid, string $mailId, string $sender, ?string $name, string $subject, string $text): void
    {
        if (! Schema::hasTable('outside_channels') || ! Schema::hasTable('outside_threads')) {
            return;
        }
        $channel = DB::table('outside_channels')->where('user_id', $uid)->where('kind', 'email')->where('account', self::ACCOUNT)->first();
        if (! $channel) {
            $made = $this->threads->saveChannel($uid, ['kind' => 'email', 'account' => self::ACCOUNT, 'label' => __('Mail on this box'), 'enabled' => true]);
            if (! is_object($made)) {
                return; // The person has the most channels already. The message stays in the inbox.
            }
            $channel = $made;
        }
        // The inbox row id is the thread message's outside id, so the channel's own reading stores it once.
        $this->threads->take($channel, [[
            'address' => $sender, 'name' => $name, 'subject' => $subject, 'body' => $text, 'external_id' => $mailId, 'at' => now(),
        ]]);
    }

    private function log(string $direction, string $peer, string $local, ?string $uid, string $outcome, int $bytes, ?string $mailId = null): void
    {
        DB::table('node_mail_log')->insert([
            'id' => (string) Str::uuid(), 'direction' => $direction, 'peer' => mb_substr($peer, 0, 255), 'local' => mb_substr($local, 0, 255),
            'user_id' => $uid, 'outcome' => $outcome, 'bytes' => $bytes, 'mail_message_id' => $mailId, 'created_at' => now(),
        ]);
    }
}
