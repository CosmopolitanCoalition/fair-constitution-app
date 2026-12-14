<?php

namespace App\Services\Messages;

use App\Models\User;
use App\Services\Address\AddressBook;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane messages-across (W-0546): everything of a conversation that goes to another node, and
 * the read marks and reports that come back from one.
 *
 * Three things leave this node, each over the one signed peer channel (MessageTransport):
 *   message  a text of a person of this node for a person of another node
 *   read     the read mark of a person of this node, so the writer on the other node sees "read"
 *   report   a report of a message that came from the other node, for the people who run it
 *
 * Every send asks the transport for a route again. A route needs the approved link and a live
 * grant of the writer's messages (PeerMessageGate). The audience check comes on top: data goes
 * only to the other member of that conversation. When the other node does not answer, the item
 * waits and the minute sweep (messages:deliver) sends it again, with a growing wait between
 * tries. When the other node refuses it, it is never sent again.
 *
 * What arrives from the other node is data. It never changes a row of this node that the other
 * node does not own: a read mark only marks messages this node sent to that same address, and a
 * report only files a report for the people who run this node.
 */
class MessageCourier
{
    /** The most automatic tries of one item. After that the person can still press "send again". */
    public const MAX_ATTEMPTS = 8;

    /** The most items one sweep takes. */
    public const SWEEP_LIMIT = 100;

    /** @var array<string, bool> */
    private array $columns = [];

    public function __construct(
        private readonly MessageTransport $transport,
        private readonly MessagePrivacy $privacy,
        private readonly AddressBook $book,
        private readonly PeerMessageGate $gate,
    ) {}

    // ── Messages ─────────────────────────────────────────────────────────────────────────────

    /**
     * Gives one stored message to the other node and records the answer. The audience of the
     * conversation is checked first. Returns the new delivery state.
     */
    public function handOver(array $route, string $messageId, array $envelope): string
    {
        // The whole row: a box before its database update has no attempts column.
        $row = DB::table('dm_messages')->where('id', $messageId)->first();
        if ($row === null) {
            return 'failed';
        }
        if (! $this->gate->audienceAllows((string) $row->conversation_id, (string) $route['server_id'], (string) ($envelope['to'] ?? ''))) {
            // The receiver is not the other member of this conversation. Nothing leaves.
            $this->mark($messageId, 'refused', null, null);

            return 'refused';
        }
        $answer = $this->answerOf($this->transport->deliver($route, $envelope));
        $attempts = (int) ($row->attempts ?? 0) + 1;
        if ($answer === DeliveryAnswer::KEPT) {
            $this->mark($messageId, 'sent', $attempts, null);

            return 'sent';
        }
        if ($answer === DeliveryAnswer::REFUSED) {
            $this->mark($messageId, 'refused', $attempts, null);

            return 'refused';
        }
        $this->mark($messageId, 'failed', $attempts, $attempts < self::MAX_ATTEMPTS ? now()->addSeconds(self::wait($attempts)) : null);

        return 'failed';
    }

    /** The envelope of one stored message of a person of this node, built at the time of the send. */
    public function envelopeFor(object $conversation, object $row, object $other, User $sender, string $from): array
    {
        $reply = $row->reply_to_id !== null ? DB::table('dm_messages')->where('id', $row->reply_to_id)->value('wire_id') : null;

        return [
            'type' => 'message', 'wire_id' => (string) $row->wire_id, 'from' => $from, 'from_label' => self::nameOf($sender),
            'to' => (string) $other->remote_address, 'body' => $this->privacy->open((string) $conversation->id, $row->body_sealed),
            'reply_wire_id' => $reply, 'sent_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Sends again the messages, read marks and reports that wait for another node. One bounded
     * batch for a bounded time. Returns how many items the other nodes took.
     */
    public function sweep(int $seconds = 20): int
    {
        $started = microtime(true);
        $kept = 0;
        if ($this->has('dm_messages', 'next_try_at')) {
            // A message that was taken back is never sent again.
            $due = DB::table('dm_messages')->whereNull('deleted_at')
                ->where(fn ($q) => $q->where(fn ($w) => $w->whereIn('delivery', ['queued', 'failed'])->whereNotNull('next_try_at')->where('next_try_at', '<=', now()))
                    // A message whose first try never finished (the process stopped) is picked up after two minutes.
                    ->orWhere(fn ($w) => $w->where('delivery', 'queued')->whereNull('next_try_at')->where('created_at', '<=', now()->subMinutes(2))))
                ->orderBy('created_at')->limit(self::SWEEP_LIMIT)->get(['id', 'next_try_at']);
            foreach ($due as $item) {
                if (microtime(true) - $started >= $seconds) {
                    return $kept;
                }
                // The claim moves the row two minutes ahead. Only one sweep wins it.
                $claimed = DB::table('dm_messages')->where('id', $item->id)->where('next_try_at', $item->next_try_at)
                    ->update(['next_try_at' => now()->addMinutes(2)]);
                if ($claimed === 1 && $this->resend((string) $item->id) === 'sent') {
                    $kept++;
                }
            }
        }
        if ($this->has('dm_members', 'read_owed_at')) {
            $owed = DB::table('dm_members')->whereNotNull('read_owed_at')->where('read_owed_at', '<=', now())
                ->orderBy('read_owed_at')->limit(self::SWEEP_LIMIT)->get(['conversation_id', 'user_id']);
            foreach ($owed as $m) {
                if (microtime(true) - $started >= $seconds) {
                    return $kept;
                }
                $person = $m->user_id !== null ? User::query()->find($m->user_id) : null;
                if ($person === null) {
                    // The person is gone. Nothing is owed for them.
                    DB::table('dm_members')->where('conversation_id', $m->conversation_id)->where('user_id', $m->user_id)->update(['read_owed_at' => null]);

                    continue;
                }
                if ($this->tellRead($person, (string) $m->conversation_id)) {
                    $kept++;
                }
            }
        }
        if ($this->has('dm_reports', 'owed_server_id')) {
            $reports = DB::table('dm_reports')->whereNotNull('owed_server_id')->orderBy('created_at')->limit(self::SWEEP_LIMIT)->pluck('id');
            foreach ($reports as $reportId) {
                if (microtime(true) - $started >= $seconds) {
                    return $kept;
                }
                if ($this->tellReport((string) $reportId)) {
                    $kept++;
                }
            }
        }

        return $kept;
    }

    /**
     * Sends one waiting message again. The writer, the block, the link, the grant and the
     * audience are all checked again now. Returns the new delivery state.
     */
    public function resend(string $messageId): string
    {
        $row = DB::table('dm_messages')->where('id', $messageId)->whereNull('deleted_at')->first();
        if ($row === null || $row->wire_id === null || $row->sender_user_id === null || ! in_array($row->delivery, ['queued', 'failed'], true)) {
            return 'skipped';
        }
        $conversation = DB::table('dm_conversations')->where('id', $row->conversation_id)->first();
        $other = $this->remoteMember((string) $row->conversation_id);
        $sender = User::query()->find($row->sender_user_id);
        $stillIn = DB::table('dm_members')->where('conversation_id', $row->conversation_id)->where('user_id', $row->sender_user_id)->whereNull('left_at')->exists();
        if ($conversation === null || $other === null || $sender === null || ! $stillIn
            || DB::table('dm_blocks')->where('user_id', $row->sender_user_id)->where('blocked_address', strtolower((string) $other->remote_address))->exists()) {
            $this->mark($messageId, 'failed', null, null);

            return 'failed';
        }
        $from = $this->addressOf($sender);
        $route = $this->transport->route($sender, [(string) $other->remote_server_id]);
        if ($route === null || $from === null) {
            // The link or the grant ended. Nothing leaves. The message waits; a new grant lets it go.
            $attempts = (int) ($row->attempts ?? 0) + 1;
            $this->mark($messageId, 'failed', $attempts, $attempts < self::MAX_ATTEMPTS ? now()->addSeconds(self::wait($attempts)) : null);

            return 'failed';
        }

        return $this->handOver($route, $messageId, $this->envelopeFor($conversation, $row, $other, $sender, $from));
    }

    // ── Read marks ───────────────────────────────────────────────────────────────────────────

    /**
     * Tells the other node how far this person has read in a conversation with a person there.
     * The mark names the last message from that node that this person has read. Returns true
     * when the other node took it, or when there is nothing to tell.
     */
    public function tellRead(User $me, string $conversationId): bool
    {
        $uid = (string) $me->id;
        $member = DB::table('dm_members')->where('conversation_id', $conversationId)->where('user_id', $uid)->whereNull('left_at')->first();
        $other = $member !== null ? $this->remoteMember($conversationId) : null;
        if ($member === null || $other === null) {
            return true;
        }
        $last = DB::table('dm_messages')->where('conversation_id', $conversationId)->whereNull('sender_user_id')->whereNotNull('wire_id')
            ->where('seq', '<=', (int) $member->last_read_seq)->orderByDesc('seq')->value('wire_id');
        $from = $this->addressOf($me);
        $route = $last !== null && $from !== null ? $this->transport->route($me, [(string) $other->remote_server_id]) : null;
        if ($route === null || ! $this->gate->audienceAllows($conversationId, (string) $route['server_id'], (string) $other->remote_address)) {
            // No mark to tell, or no link and grant: nothing leaves and nothing is owed.
            $this->owe((string) $member->id, null);

            return true;
        }
        $answer = $this->answerOf($this->transport->deliver($route, [
            'type' => 'read', 'up_to_wire_id' => (string) $last, 'from' => $from, 'to' => (string) $other->remote_address,
        ]));
        $this->owe((string) $member->id, $answer === DeliveryAnswer::DOWN ? now()->addMinutes(5) : null);

        return $answer === DeliveryAnswer::KEPT;
    }

    /**
     * A read mark from another node: the person there read up to one message that a person of
     * this node sent them. Only messages of that conversation, sent to that same address, are
     * marked read.
     *
     * @return array{0: int, 1: array{state: string}}
     */
    public function receiveRead(string $serverId, array $body): array
    {
        $serverId = strtolower($serverId);
        $wire = (string) ($body['up_to_wire_id'] ?? '');
        $from = strtolower(trim((string) ($body['from'] ?? '')));
        if (! Str::isUuid($wire) || ! Str::isUuid($serverId) || $from === '' || strlen($from) > 320 || ! $this->has('dm_messages', 'wire_id')) {
            return [422, ['state' => 'invalid']];
        }
        $mine = DB::table('dm_messages')->where('wire_id', $wire)->whereNotNull('sender_user_id')->first(['conversation_id', 'seq']);
        $reader = $mine !== null ? DB::table('dm_members')->where('conversation_id', $mine->conversation_id)->whereNull('user_id')
            ->where('remote_server_id', $serverId)->where('remote_address', $from)->first() : null;
        if ($reader === null) {
            return [404, ['state' => 'unknown']];
        }
        DB::table('dm_messages')->where('conversation_id', $mine->conversation_id)->whereNotNull('sender_user_id')
            ->where('seq', '<=', (int) $mine->seq)->where('delivery', 'sent')->update(['delivery' => 'read']);
        if ((int) $reader->last_read_seq < (int) $mine->seq) {
            DB::table('dm_members')->where('id', $reader->id)->update(['last_read_seq' => (int) $mine->seq, 'updated_at' => now()]);
        }

        return [200, ['state' => 'ok']];
    }

    // ── Reports ──────────────────────────────────────────────────────────────────────────────

    /**
     * Sends a report of a message that came from another node to that node, so the people who
     * run it see it too. The report names the message by its wire id and carries the reason. It
     * carries no text of the message: the other node has its own copy. Returns true when the
     * other node took it, or when it is not for another node.
     */
    public function tellReport(string $reportId): bool
    {
        $report = Str::isUuid($reportId) ? DB::table('dm_reports')->where('id', $reportId)->first() : null;
        $message = $report !== null && $report->message_id !== null ? DB::table('dm_messages')->where('id', $report->message_id)->first(['wire_id', 'sender_user_id']) : null;
        $other = $report !== null ? $this->remoteMember((string) $report->conversation_id) : null;
        $reporter = $report !== null && $report->reporter_user_id !== null ? User::query()->find($report->reporter_user_id) : null;
        if ($message === null || $message->sender_user_id !== null || $message->wire_id === null || $other === null || $reporter === null) {
            $this->oweReport($reportId, null);

            return true;
        }
        $from = $this->addressOf($reporter);
        $route = $from !== null ? $this->transport->route($reporter, [(string) $other->remote_server_id]) : null;
        if ($route === null || ! $this->gate->audienceAllows((string) $report->conversation_id, (string) $route['server_id'], (string) $other->remote_address)) {
            $this->oweReport($reportId, null);

            return false;
        }
        $answer = $this->answerOf($this->transport->deliver($route, [
            'type' => 'report', 'report_id' => (string) $report->id, 'wire_id' => (string) $message->wire_id, 'reason' => (string) $report->reason,
            'from' => $from, 'from_label' => self::nameOf($reporter), 'to' => (string) $other->remote_address,
        ]));
        $this->oweReport($reportId, $answer === DeliveryAnswer::DOWN ? (string) $other->remote_server_id : null);

        return $answer === DeliveryAnswer::KEPT;
    }

    /**
     * A report from another node about a message a person of this node sent there. It is filed
     * for the people who run this node, with a sealed copy of the message this node already holds.
     *
     * @return array{0: int, 1: array{state: string}}
     */
    public function receiveReport(string $serverId, array $body): array
    {
        $serverId = strtolower($serverId);
        $reportId = strtolower((string) ($body['report_id'] ?? ''));
        $wire = (string) ($body['wire_id'] ?? '');
        $from = strtolower(trim((string) ($body['from'] ?? '')));
        $reason = mb_substr(trim((string) ($body['reason'] ?? '')), 0, 500);
        if (! Str::isUuid($reportId) || ! Str::isUuid($wire) || ! Str::isUuid($serverId) || $from === '' || strlen($from) > 320 || $reason === ''
            || ! $this->has('dm_reports', 'from_server_id')) {
            return [422, ['state' => 'invalid']];
        }
        if (DB::table('dm_reports')->where('id', $reportId)->exists()) {
            return [200, ['state' => 'duplicate']];
        }
        $message = DB::table('dm_messages')->where('wire_id', $wire)->whereNotNull('sender_user_id')->first();
        $reporter = $message !== null ? DB::table('dm_members')->where('conversation_id', $message->conversation_id)->whereNull('user_id')
            ->where('remote_server_id', $serverId)->where('remote_address', $from)->first() : null;
        if ($reporter === null) {
            return [404, ['state' => 'unknown']];
        }
        // One open report of one message from one node. A node that sends more fills no list.
        if (DB::table('dm_reports')->where('message_id', $message->id)->where('from_server_id', $serverId)->where('status', 'open')->exists()) {
            return [200, ['state' => 'duplicate']];
        }
        $label = mb_substr(trim((string) ($body['from_label'] ?? '')), 0, 120);
        $copy = $message->deleted_at === null ? $this->privacy->open((string) $message->conversation_id, $message->body_sealed) : '';
        DB::table('dm_reports')->insert([
            'id' => $reportId, 'reporter_user_id' => null,
            'reporter_label' => mb_substr(($label !== '' ? $label : $from).' ('.$from.')', 0, 160),
            'conversation_id' => (string) $message->conversation_id, 'message_id' => (string) $message->id,
            'reported_user_id' => (string) $message->sender_user_id, 'reported_label' => (string) $message->sender_label,
            'reason' => $reason, 'copy_sealed' => $copy === '' ? null : $this->privacy->seal('report:'.$reportId, $copy),
            'status' => 'open', 'from_server_id' => $serverId, 'created_at' => now(),
        ]);

        return [200, ['state' => 'stored']];
    }

    // ── Shared parts ─────────────────────────────────────────────────────────────────────────

    /** The address this person writes from, for the other node to answer. Null when they have none. */
    public function addressOf(User $me): ?string
    {
        foreach ($this->book->mine($me) as $row) {
            if (($row['owner']['type'] ?? '') === 'user' && ($row['sub'] ?? '') === '') {
                $text = $row['full'] ?? $row['short'] ?? null;
                if (is_string($text) && $text !== '') {
                    return strtolower($text);
                }
            }
        }

        return null;
    }

    /** The member of a conversation of two people who is on another node, or null. */
    private function remoteMember(string $conversationId): ?object
    {
        $kind = DB::table('dm_conversations')->where('id', $conversationId)->value('kind');

        return $kind === 'direct'
            ? DB::table('dm_members')->where('conversation_id', $conversationId)->whereNull('user_id')->whereNull('left_at')->first()
            : null;
    }

    private function answerOf(bool $kept): string
    {
        if ($this->transport instanceof DeliveryAnswer) {
            return $this->transport->lastAnswer();
        }

        return $kept ? DeliveryAnswer::KEPT : DeliveryAnswer::DOWN;
    }

    /** Writes the delivery state of one message, and its retry state when the box has the columns. */
    private function mark(string $messageId, string $delivery, ?int $attempts, ?\DateTimeInterface $next): void
    {
        $set = ['delivery' => $delivery];
        if ($this->has('dm_messages', 'next_try_at')) {
            $set['next_try_at'] = $next;
            if ($attempts !== null) {
                $set['attempts'] = min(65000, $attempts);
            }
        }
        DB::table('dm_messages')->where('id', $messageId)->update($set);
    }

    private function owe(string $memberId, ?\DateTimeInterface $at): void
    {
        if ($this->has('dm_members', 'read_owed_at')) {
            DB::table('dm_members')->where('id', $memberId)->update(['read_owed_at' => $at]);
        }
    }

    private function oweReport(string $reportId, ?string $serverId): void
    {
        if (Str::isUuid($reportId) && $this->has('dm_reports', 'owed_server_id')) {
            DB::table('dm_reports')->where('id', $reportId)->update(['owed_server_id' => $serverId]);
        }
    }

    private function has(string $table, string $column): bool
    {
        return $this->columns[$table.'.'.$column] ??= Schema::hasTable($table) && Schema::hasColumn($table, $column);
    }

    /** Seconds before the next try: one minute, then twice as long each time, at most one hour. */
    private static function wait(int $attempts): int
    {
        return (int) min(3600, 60 * (2 ** max(0, $attempts - 1)));
    }

    private static function nameOf(object $person): string
    {
        return mb_substr((string) (($person->display_name ?? '') ?: ($person->name ?? '')), 0, 160);
    }
}
