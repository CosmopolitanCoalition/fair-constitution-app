<?php

namespace App\Services\Notifier;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane notifier-join: the older notices, raised through the one notifier.
 *
 * Before this lane a timer ring, a new message, an incoming call, a task reminder, a civic clock
 * reminder, an accepted invitation and a Matrix room notice each went straight to the phone outbox.
 * Each now raises one signal with a priority and a correlation key. The notifier records it, applies
 * quiet hours, presence, a live call or dictation and the flood rule, and sends the phone notice.
 * The phone notice keeps its own words and checks: the signal carries the caller's category and
 * context as its route, and NotifierPush asks the outbox to word it for that category.
 *
 * The channels default to what each caller did before, so a person notices no change:
 *
 *   timer or alarm ring   P1, the phone. The display rings it itself. A person who turned "ring during
 *                         quiet hours" off gets it as a P2, held by quiet hours.
 *   new message           P2, the phone
 *   text, mail or missed
 *   call from outside     P2, the phone
 *   incoming call         P1, the phone
 *   task reminder         P2, the phone
 *   civic clock reminder  P2, the phone
 *   accepted invitation   P3, the digest
 *   Matrix room notice    P2, the phone
 *   routine result        P3, the digest, when no room said it in time
 *
 * Each method returns false when the notifier tables are not on this box. The caller then uses its
 * old path, so a box that has not run its database update keeps every notice. The tables are read
 * fresh for each bridge object: a long-running worker that started before the update sees them.
 */
class NoticeBridge
{
    private ?bool $on = null;

    public function __construct(private readonly Notifier $notifier) {}

    /** True when the notifier tables are on this box now. */
    public function on(): bool
    {
        return $this->on ??= Schema::hasTable('notifier_signals') && Schema::hasTable('notifier_deliveries');
    }

    /**
     * One ring of a timer or an alarm.
     *
     * @param  array{repeat_seconds: int, ring_limit: int, push: bool}  $s  the person's ring choices
     */
    public function timerRing(object $t, int $count, array $s): bool
    {
        if (! $this->on()) {
            return false;
        }
        $uid = (string) $t->user_id;
        $priority = app(NotifierJoinSettings::class)->alarmsInQuiet($uid) ? 1 : 2;
        $name = trim((string) ($t->name ?? ''));
        $title = fn () => ($t->kind ?? 'timer') === 'alarm' ? __('Alarm') : __('Timer done');
        $options = ['channels' => $s['push'] ? ['screen', 'push'] : ['screen'], 'own' => ['screen']];
        // The moment is part of the event and of the key. A timer that got more time starts its ring numbers again at 1.
        $moment = now()->getTimestamp();
        if ($s['push']) {
            $options['push'] = ['category' => 'reminders', 'event' => 'timer:'.$t->id.':'.$count.':'.$moment,
                'context' => ['timer_id' => (string) $t->id, 'ring' => $count], 'expires_seconds' => max(60, (int) $s['repeat_seconds'])];
        }

        // Each ring has its own key, so the flood rule never folds the rings of one timer, also after more time.
        return $this->notifier->toPerson($uid, 'timer', $priority, $title, $name !== '' ? Str::limit($name, 80) : '', 'timer:'.$t->id.':'.$count.':'.$moment, $options) !== null;
    }

    /** The notice of a new message to one member. The words are made at sending, with the person's preview choice. */
    public function message(string $uid, string $conversationId, string $messageId): bool
    {
        if (! $this->on()) {
            return false;
        }

        return $this->notifier->toPerson($uid, 'messages', 2, fn () => __('New message'), '', 'dm:'.$conversationId.':'.$messageId, [
            'channels' => ['push'],
            'push' => ['category' => 'messages', 'event' => 'dm:'.$messageId,
                'context' => ['path' => '/messages?open='.$conversationId, 'dm_conversation_id' => $conversationId, 'dm_message_id' => $messageId]],
        ]) !== null;
    }

    /** W-0547: a text, a mail, a missed call or a voicemail of a person who has no node. Each one is raised once. */
    public function outside(string $uid, string $threadId, string $messageId, string $again = ''): bool
    {
        if (! $this->on()) {
            return false;
        }
        $key = \App\Services\Outside\OutsideNotice::event($messageId, $again);
        if ($this->seen($uid, $key)) {
            return true;
        }

        return $this->notifier->toPerson($uid, 'messages', 2, fn () => __('New message'), '', $key, [
            'channels' => ['push'],
            'push' => ['category' => 'messages', 'event' => $key, 'context' => \App\Services\Outside\OutsideNotice::context($threadId, $messageId)],
        ]) !== null;
    }

    /** W-1118: a message of a chat that a bridge brings in (WhatsApp, Signal, Telegram, Discord). Each one is raised once. */
    public function bridged(string $uid, string $chatId, string $messageId): bool
    {
        if (! $this->on()) {
            return false;
        }
        $key = \App\Services\Matrix\Bridges\BridgeNotice::event($messageId);
        if ($this->seen($uid, $key)) {
            return true;
        }

        return $this->notifier->toPerson($uid, 'messages', 2, fn () => __('New message'), '', $key, [
            'channels' => ['push'],
            'push' => ['category' => 'messages', 'event' => $key, 'context' => \App\Services\Matrix\Bridges\BridgeNotice::context($chatId, $messageId)],
        ]) !== null;
    }

    /** A call in a private room rings one member. One ring a minute for each room and member. */
    public function call(string $uid, string $spaceId): bool
    {
        if (! $this->on()) {
            return false;
        }
        $minute = intdiv(now()->getTimestamp(), 60);
        $key = 'call:'.$spaceId.':'.$minute;
        if ($this->seen($uid, $key)) {
            return true;
        }

        return $this->notifier->toPerson($uid, 'calls', 1, fn () => __('Incoming call'), '', $key, [
            'channels' => ['push'],
            'push' => ['category' => 'calls', 'event' => 'call:'.$spaceId.':'.$minute, 'context' => ['space_id' => $spaceId], 'expires_seconds' => 120],
        ]) !== null;
    }

    /** W-0548: a call in a conversation rings one member. One ring a minute for each conversation and member. */
    public function conversationCall(string $uid, string $conversationId, string $messageId): bool
    {
        if (! $this->on()) {
            return false;
        }
        $key = 'dmcall:'.$conversationId.':'.intdiv(now()->getTimestamp(), 60);
        if ($this->seen($uid, $key)) {
            return true;
        }

        return $this->notifier->toPerson($uid, 'calls', 1, fn () => __('Incoming call'), '', $key, [
            'channels' => ['push'],
            'push' => ['category' => 'calls', 'event' => $key, 'expires_seconds' => 120,
                'context' => ['path' => '/messages?open='.$conversationId, 'dm_conversation_id' => $conversationId, 'dm_message_id' => $messageId]],
        ]) !== null;
    }

    /** A task reminder that came due. Each reminder is raised once. */
    public function taskDue(object $task): bool
    {
        if (! $this->on()) {
            return false;
        }
        $uid = (string) $task->user_id;
        $key = mb_substr('task:'.$task->id.':'.$task->remind_at, 0, 120);
        if ($this->seen($uid, $key)) {
            return true;
        }

        // Work row W-1108: the reminder of a connection that was put off. It is told on the screens, in the room and on
        // the phone, and it opens the guide of the connection. A connection that is made by now is not told.
        $connection = rescue(fn () => app(\App\Services\Integrations\ConnectionChoices::class)->reminder((string) $task->id), null, false);
        if ($connection !== null) {
            if ($connection['skip']) {
                return true;
            }

            return $this->notifier->toPerson($uid, 'tasks', 2, fn () => \App\Services\Integrations\ConnectionChoices::words($connection['service'])[0], fn () => \App\Services\Integrations\ConnectionChoices::words($connection['service'])[1], $key, [
                'channels' => ['screen', 'speech', 'push'], 'open' => $connection['open'],
                'push' => ['category' => 'reminders', 'event' => 'task:'.$task->id.':'.$task->remind_at, 'context' => ['task_id' => (string) $task->id], 'expires_seconds' => 3600],
            ]) !== null;
        }

        return $this->notifier->toPerson($uid, 'tasks', 2, fn () => __('Reminder'), Str::limit((string) ($task->title ?? ''), 120), $key, [
            'channels' => ['push'], 'open' => \App\Services\Notifications\AppNotificationService::taskPath((string) $task->id), // W-0919
            'push' => ['category' => 'reminders', 'event' => 'task:'.$task->id.':'.$task->remind_at, 'context' => ['task_id' => (string) $task->id], 'expires_seconds' => 3600],
        ]) !== null;
    }

    /**
     * A civic clock that fires soon, for the person of one device. Each clock moment is raised once
     * for each person. The phone notice is checked again for each device at sending: only a device
     * with clock reminders on, for the place of that clock, shows it.
     */
    public function clock(object $device, object $timer): bool
    {
        if (! $this->on()) {
            return false;
        }
        $uid = (string) $device->user_id;
        $at = $timer->fires_at->toIso8601String();
        $key = mb_substr('clock:'.$timer->id.':'.$at, 0, 120);
        if ($this->seen($uid, $key)) {
            return true;
        }

        return $this->notifier->toPerson($uid, 'clocks', 2, fn () => __('Civic deadline'), '', $key, [
            'channels' => ['push'], 'open' => \App\Services\Notifications\AppNotificationService::clockPath($timer), // W-0919
            'push' => ['category' => 'clocks', 'event' => 'clock:'.$timer->id.':'.$at, 'context' => ['timer_id' => (string) $timer->id, 'fires_at' => $at],
                'expires_seconds' => max(60, now()->diffInSeconds($timer->fires_at, false))],
        ]) !== null;
    }

    /** Someone accepted an invitation of the inviter. It waits for the inviter's digest. */
    public function invitationAccepted(string $inviterId, string $inviteId, string $userId): bool
    {
        if (! $this->on()) {
            return false;
        }
        $key = mb_substr('accepted:'.$inviteId.':'.$userId, 0, 120);
        if ($this->seen($inviterId, $key)) {
            return true;
        }

        return $this->notifier->toPerson($inviterId, 'invitations', 3, fn () => __('Someone accepted your invitation.'), '', $key) !== null;
    }

    /**
     * Lane people (W-0778): an account was invited to a household. A P2 signal: an alert in the app
     * and a phone notice that opens /household. Raised once for each invitation.
     */
    public function householdInvite(string $userId, string $householdId, string $event): bool
    {
        if (! $this->on()) {
            return false;
        }
        $key = mb_substr($event, 0, 120);
        if ($this->seen($userId, $key)) {
            return true;
        }

        return $this->notifier->toPerson($userId, 'invitations', 2, fn () => __('Household invitation'),
            fn () => __('You are invited to join a household. Open the Household page to accept or refuse.'), $key, [
                'channels' => ['screen', 'push'],
                'push' => ['category' => 'invitations', 'event' => $event, 'context' => ['household_id' => $householdId], 'expires_seconds' => 7 * 86400],
            ]) !== null;
    }

    /**
     * A Matrix room event for one person: a private message (category "messages") or a room
     * invitation (category "invitations"). Each event is raised once for each person.
     */
    public function matrix(string $uid, string $category, string $eventId, string $spaceId, string $matrixRoomId): bool
    {
        if (! $this->on()) {
            return false;
        }
        $key = mb_substr('matrix:'.$eventId, 0, 120);
        if ($this->seen($uid, $key)) {
            return true;
        }
        $title = fn () => $category === 'invitations' ? __('You have a room invitation.') : __('You have a new private message.');

        return $this->notifier->toPerson($uid, 'matrix', 2, $title, '', $key, [
            'channels' => ['push'],
            'push' => ['category' => $category, 'event' => 'matrix:'.$eventId, 'context' => ['space_id' => $spaceId, 'matrix_room_id' => $matrixRoomId]],
        ]) !== null;
    }

    /**
     * The results of scheduled routines that no room said in time go to the person's digest. Each
     * run is claimed with a guarded update of its spoken mark before the signal, so it goes once.
     * Returns the number of results sent.
     */
    public function routineLeftovers(): int
    {
        if (! $this->on() || ! Schema::hasTable('routine_runs') || ! Schema::hasTable('routines')) {
            return 0;
        }
        $after = max(1, (int) config('notifier.routine_unspoken_after_minutes', 10));
        // A result older than the record keeps is not worth a digest line. The read is bounded by time and by the batch.
        $rows = DB::table('routine_runs as x')->join('routines as r', 'r.id', '=', 'x.routine_id')->where('x.via', 'schedule')->whereNull('x.spoken_at')
            ->where('x.created_at', '<', now()->subMinutes($after))->where('x.created_at', '>=', now()->subMinutes($after + 60))
            ->orderBy('x.created_at')->limit(max(1, (int) config('notifier.routine_batch', 200)))->get(['x.id', 'x.user_id', 'x.said', 'r.name']);
        $sent = 0;
        foreach ($rows as $row) {
            if (DB::table('routine_runs')->where('id', $row->id)->whereNull('spoken_at')->update(['spoken_at' => now()]) !== 1) {
                continue;
            }
            $said = trim((string) $row->said);
            if ($this->notifier->toPerson((string) $row->user_id, 'routines', 3, fn () => mb_substr(__('Your routine :name ran', ['name' => (string) $row->name]), 0, 160),
                $said, 'routine:'.$row->id) !== null) {
                $sent++;
            }
        }

        return $sent;
    }

    /** True when the person already has a decision for this key. The index on (user_id, correlation_key, created_at) bounds the read. */
    private function seen(string $uid, string $key): bool
    {
        return DB::table('notifier_deliveries')->where('user_id', $uid)->where('correlation_key', $key)->exists();
    }
}
