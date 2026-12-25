<?php

namespace App\Services\Notifications;

use App\Jobs\Notifications\DeliverPushJob;
use App\Models\ClockTimer;
use App\Models\MatrixIdentity;
use App\Models\MatrixRoom;
use App\Support\ReaderLanguage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Opt-in notification outbox. Constitutional actions never depend on push delivery.
 *
 * This is the one class that sends a notification to a browser or a phone (W-0548). Every kind
 * goes through enqueue(), which asks the device's switch, the person's switch and the person's
 * quiet hours. deliverBatch() sends a bounded batch. DeliverPushJob runs it at once for a new
 * notification, and the scheduled command runs it every minute for the rest and the retries.
 */
class AppNotificationService
{
    // Only public, scheduled civic clocks. No case details, residency traces or infrastructure ticks.
    public const PUBLIC_CLOCKS = ['CLK-01', 'CLK-02', 'CLK-03', 'CLK-04', 'CLK-18', 'CLK-21', 'CLK-22'];

    /** Every category the outbox takes. */
    public const CATEGORIES = ['test', 'invitations', 'messages', 'clocks', 'calls', 'reminders',
        // Lane notifier (W-0736): a signal of the one notifier. The notifier applies quiet hours itself.
        'notifier'];

    /** Categories a single device can switch off on its own. The other switches belong to the person. */
    public const DEVICE_SWITCHES = ['invitations', 'messages', 'clocks'];

    /** The most devices of one person that one notification goes to, and the most people one call rings. */
    public const MAX_DEVICES = 10;

    public const MAX_RING = 20;

    public function __construct(private readonly NotificationSettings $settings) {}

    public function enqueue(object $device, string $category, string $event, array $context, ?Carbon $expires = null): void
    {
        if (! in_array($category, self::CATEGORIES, true)) {
            return;
        }
        if (in_array($category, self::DEVICE_SWITCHES, true) && ! ($device->{$category} ?? false)) {
            return;
        }
        // The person's own switch, then the person's quiet hours. A held notification waits in the outbox.
        $at = $this->settings->plan((string) $device->user_id, $category);
        if ($at === null) {
            return;
        }
        DB::table('web_push_deliveries')->insertOrIgnore([
            'subscription_id' => $device->id, 'category' => $category, 'event_key' => hash('sha256', $event),
            'context' => json_encode($context, JSON_THROW_ON_ERROR), 'available_at' => $at,
            'expires_at' => $expires ?? $at->copy()->addHour(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Sends one notification to every device of one person, and to nobody else. Returns the number
     * of devices. Other parts of the application call this: a new message gives the category
     * "messages" and a context with "path", the page that shows the message.
     */
    public function toPerson(string $userId, string $category, string $event, array $context = [], ?Carbon $expires = null): int
    {
        $count = $this->queueFor($userId, $category, $event, $context, $expires);
        if ($count > 0) {
            DeliverPushJob::dispatch()->afterCommit();
        }

        return $count;
    }

    private function queueFor(string $userId, string $category, string $event, array $context, ?Carbon $expires): int
    {
        $devices = DB::table('web_push_subscriptions')->where('user_id', $userId)->orderBy('id')->limit(self::MAX_DEVICES)->get();
        foreach ($devices as $device) {
            $this->enqueue($device, $category, $event, $context, $expires);
        }

        return $devices->count();
    }

    /**
     * A person started a call in a private room. The other members get a call notification that
     * opens the room. One room rings once a minute at most. Returns the number of devices.
     */
    public function incomingCall(string $callerId, string $spaceId): int
    {
        $members = DB::table('social_memberships')->where('space_id', $spaceId)->whereNull('deleted_at')->whereNull('block_user_id')
            ->where('user_id', '<>', $callerId)->orderBy('user_id')->limit(self::MAX_RING)->pluck('user_id');
        $event = 'call:'.$spaceId.':'.intdiv(now()->getTimestamp(), 60);
        $count = 0;
        // Lane notifier-join: a ring is a P1 signal of the one notifier when its tables are on this box.
        $bridge = app(\App\Services\Notifier\NoticeBridge::class);
        foreach ($members as $member) {
            if (rescue(fn () => $bridge->call((string) $member, $spaceId), false)) {
                $count++;

                continue;
            }
            $count += $this->queueFor((string) $member, 'calls', $event, ['space_id' => $spaceId], now()->addMinutes(2));
        }
        if ($count > 0) {
            DeliverPushJob::dispatch()->afterCommit();
        }

        return $count;
    }

    /**
     * Task reminders that became due in the last half hour. The index on remind_at bounds the read.
     * The outbox keeps one row for each device and reminder, so a second pass adds nothing.
     */
    public function prepareTaskReminders(): void
    {
        if (! Schema::hasTable('personal_tasks')) {
            return;
        }
        $due = DB::table('personal_tasks')->whereNull('deleted_at')->where('status', 'open')
            ->where('remind_at', '<=', now())->where('remind_at', '>', now()->subMinutes(30))
            ->orderBy('remind_at')->orderBy('id')->limit(200)->get(['id', 'user_id', 'remind_at', 'title']);
        // Lane notifier-join: a reminder is a P2 signal of the one notifier when its tables are on this box.
        $bridge = app(\App\Services\Notifier\NoticeBridge::class);
        foreach ($due as $task) {
            if (rescue(fn () => $bridge->taskDue($task), false)) {
                continue;
            }
            $this->queueFor((string) $task->user_id, 'reminders', 'task:'.$task->id.':'.$task->remind_at, ['task_id' => $task->id], null);
        }
    }

    /** A path on this box, or the fallback. A notification never opens another site. */
    private static function localPath(mixed $path, string $fallback): string
    {
        return is_string($path) && preg_match('#^/(?!/)[A-Za-z0-9/_\-.?=&%:]*$#D', $path) ? $path : $fallback;
    }

    /** Called only by the authenticated Matrix appservice transaction receiver. */
    public function matrixEvent(array $event): void
    {
        $type = $event['type'] ?? '';
        if (! in_array($type, ['m.room.message', 'm.room.encrypted', 'm.room.member'], true) || empty($event['event_id'])) {
            return;
        }
        $at = (int) ($event['origin_server_ts'] ?? 0);
        if ($at < now()->subDay()->getTimestampMs() || $at > now()->addMinutes(5)->getTimestampMs()) {
            return;
        }
        if (($event['content']['m.relates_to']['rel_type'] ?? '') === 'm.replace') {
            return;
        }
        $room = MatrixRoom::query()->where('matrix_room_id', $event['room_id'] ?? '')->whereNull('tombstoned_at')->first();
        if (! $room || $room->room_type !== MatrixRoom::ROOM_USER_PRIVATE || $room->entity_type !== MatrixRoom::ENTITY_SOCIAL_SPACE) {
            return;
        }
        $sender = $this->identityUser($event['sender'] ?? '');
        $query = DB::table('web_push_subscriptions');
        if ($type === 'm.room.member') {
            if (($event['content']['membership'] ?? '') !== 'invite') {
                return;
            }
            $recipient = $this->identityUser($event['state_key'] ?? '');
            if (! $recipient || $recipient === $sender) {
                return;
            }
            // A Matrix invitation alone grants no game-room membership. The landing remains gated.
            $query->where('user_id', $recipient)->where('invitations', true);
            $category = 'invitations';
        } else {
            $category = 'messages';
            $query->where('messages', true)->whereIn('user_id', DB::table('social_memberships')->select('user_id')
                ->where('space_id', $room->entity_id)->whereNull('deleted_at')->whereNull('block_user_id'));
        }
        if ($sender) {
            $query->where('user_id', '<>', $sender);
        }
        // Lane notifier-join: when the notifier tables are on this box, each person with a device that takes this
        // notice gets one P2 signal of the one notifier. Otherwise each device gets the outbox row as before.
        $bridge = app(\App\Services\Notifier\NoticeBridge::class);
        $people = [];
        $query->where('created_at', '<=', Carbon::createFromTimestampMs($at))->orderBy('id')->chunkById(100,
            function ($devices) use ($category, $event, $room, $bridge, &$people) {
                foreach ($devices as $device) {
                    if ($bridge->on()) {
                        $people[(string) $device->user_id] = true;

                        continue;
                    }
                    $this->enqueue($device, $category, 'matrix:'.$event['event_id'], [
                        'space_id' => $room->entity_id, 'matrix_room_id' => $room->matrix_room_id,
                    ]);
                }
            });
        foreach (array_keys($people) as $uid) {
            if (rescue(fn () => $bridge->matrix($uid, $category, (string) $event['event_id'], (string) $room->entity_id, (string) $room->matrix_room_id), false)) {
                continue;
            }
            // The notifier failed for this person: their devices get the outbox row as before.
            foreach (DB::table('web_push_subscriptions')->where('user_id', $uid)->where($category, true)->orderBy('id')->limit(self::MAX_DEVICES)->get() as $device) {
                $this->enqueue($device, $category, 'matrix:'.$event['event_id'], ['space_id' => $room->entity_id, 'matrix_room_id' => $room->matrix_room_id]);
            }
        }
    }

    public function invitationAccepted(string $inviterId, string $inviteId, string $userId): void
    {
        if ($inviterId === $userId) {
            return;
        }
        // Lane notifier-join: the inviter gets a P3 signal of the one notifier, in the digest, when its tables are on this box.
        if (rescue(fn () => app(\App\Services\Notifier\NoticeBridge::class)->invitationAccepted($inviterId, $inviteId, $userId), false)) {
            return;
        }
        foreach (DB::table('web_push_subscriptions')->where('user_id', $inviterId)->where('invitations', true)->get() as $device) {
            $this->enqueue($device, 'invitations', 'accepted:'.$inviteId.':'.$userId, ['accepted' => true]);
        }
    }

    /**
     * Lane people (W-0778): an account on this box was invited to a household. The person gets an
     * in-app notice through the one notifier and a phone notice that opens /household. Each
     * invitation is raised once. The words are checked again at sending: a person who already
     * answered, or a household that was deleted, gets nothing.
     */
    public function householdInvite(string $userId, string $householdId): void
    {
        $event = 'household:'.$householdId.':'.$userId;
        $row = DB::table('household_members')->where('household_id', $householdId)->where('user_id', $userId)->first(['updated_at']);
        if ($row && $row->updated_at) {
            $event .= ':'.$row->updated_at;
        }
        if (rescue(fn () => app(\App\Services\Notifier\NoticeBridge::class)->householdInvite($userId, $householdId, $event), false)) {
            return;
        }
        $this->toPerson($userId, 'invitations', $event, ['household_id' => $householdId], now()->addDays(7));
    }

    /** The phone words of a household invitation, or null when the invitation is no longer open. */
    private function householdInvitePayload(object $delivery, object $device, array $context): ?array
    {
        $householdId = (string) ($context['household_id'] ?? '');
        if (! Str::isUuid($householdId) || ! DB::table('households')->where('id', $householdId)->whereNull('deleted_at')->exists()
            || ! DB::table('household_members')->where('household_id', $householdId)->where('user_id', $device->user_id)->where('status', 'invited')->exists()) {
            return null;
        }

        return ['title' => __('Household invitation'), 'body' => __('You are invited to join a household. Open the Household page to accept or refuse.'),
            'url' => '/household', 'tag' => 'wos-'.$delivery->event_key];
    }

    private function identityUser(string $mxid): ?string
    {
        if (! preg_match('/^@([^:]+):.+$/D', $mxid, $parts)) {
            return null;
        }

        // Probe the existing partial unique localpart index, then verify the full MXID/domain.
        return MatrixIdentity::query()->whereRaw('lower(matrix_localpart) = ?', [strtolower($parts[1])])
            ->where('matrix_user_id', $mxid)->value('user_id');
    }

    /** Fair, bounded round-robin over opted-in devices, never the simulated population. */
    public function prepareClockReminders(): void
    {
        $devices = DB::table('web_push_subscriptions')->where('clocks', true)
            ->orderByRaw('clocks_checked_at ASC NULLS FIRST')->orderBy('id')->limit(50)->get();
        // Lane notifier-join: a clock reminder is a P2 signal of the one notifier when its tables are on this box.
        $bridge = app(\App\Services\Notifier\NoticeBridge::class);
        foreach ($devices as $device) {
            if ($this->isResident($device)) {
                foreach (self::PUBLIC_CLOCKS as $clock) {
                    // The existing (clock_id, jurisdiction_id) index bounds each lookup to this scope.
                    $timer = ClockTimer::query()->where('clock_id', $clock)->where('jurisdiction_id', $device->clock_jurisdiction_id)
                        ->armed()->where('fires_at', '>', now())->where('fires_at', '<=', now()->addMinutes($device->remind_minutes))
                        ->orderBy('fires_at')->orderBy('id')->first();
                    if ($timer && rescue(fn () => $bridge->clock($device, $timer), false)) {
                        continue;
                    }
                    if ($timer) {
                        $this->enqueue($device, 'clocks', 'clock:'.$timer->id.':'.$timer->fires_at->toIso8601String(), [
                            'timer_id' => $timer->id, 'fires_at' => $timer->fires_at->toIso8601String(),
                        ], $timer->fires_at);
                    }
                }
            }
            DB::table('web_push_subscriptions')->where('id', $device->id)->update(['clocks_checked_at' => now()]);
        }
    }

    private function isResident(object $device): bool
    {
        return $device->clock_jurisdiction_id && DB::table('residency_confirmations')->where('user_id', $device->user_id)
            ->where('jurisdiction_id', $device->clock_jurisdiction_id)->where('is_active', true)->exists();
    }

    /** Recheck membership, preferences and deadlines at delivery, including queued retries. */
    public function payload(object $delivery, object $device): ?array
    {
        // Lane reader-language: the words of a phone notice are in the language of the owner of the phone,
        // not of the queue worker that sends it.
        return ReaderLanguage::as((string) $device->user_id, fn () => $this->payloadIn($delivery, $device));
    }

    private function payloadIn(object $delivery, object $device): ?array
    {
        if (! DB::table('users')->where('id', $device->user_id)->whereNull('deleted_at')->exists()) {
            return null;
        }
        if (in_array($delivery->category, self::DEVICE_SWITCHES, true) && ! ($device->{$delivery->category} ?? false)) {
            return null;
        }
        if (! in_array($delivery->category, self::CATEGORIES, true) || ! $this->settings->allows((string) $device->user_id, $delivery->category)) {
            return null;
        }
        $context = json_decode($delivery->context, true, flags: JSON_THROW_ON_ERROR);
        // W-0548: a call in a conversation is checked again and worded by MessageNotice, as a message is.
        if ($delivery->category === 'calls' && isset($context['dm_message_id'])) {
            return app(\App\Services\Messages\MessageNotice::class)->payload($delivery, $device, $context);
        }
        if ($delivery->category === 'calls') {
            return $this->callPayload($device, $context);
        }
        // Lane notifier (W-0736): a signal of the one notifier is checked again and worded by NotifierPush.
        if ($delivery->category === 'notifier') {
            return app(\App\Services\Notifier\NotifierPush::class)->payload($delivery, $device, $context);
        }
        // Lane timers (W-0623): the ring of a timer is worded and checked again by TimerNotice.
        if ($delivery->category === 'reminders' && isset($context['timer_id'])) {
            return app(\App\Services\Timers\TimerNotice::class)->payload($delivery, $device, $context);
        }
        if ($delivery->category === 'reminders') {
            return $this->reminderPayload($delivery, $device, $context);
        }
        // Lane messages-across: a notice of a direct message is checked again and worded by MessageNotice.
        if ($delivery->category === 'messages' && isset($context['dm_message_id'])) {
            return app(\App\Services\Messages\MessageNotice::class)->payload($delivery, $device, $context);
        }
        // W-0547: a text, a mail or a missed call of a person who has no node is worded by OutsideNotice.
        if ($delivery->category === 'messages' && isset($context['outside_message_id'])) {
            return app(\App\Services\Outside\OutsideNotice::class)->payload($delivery, $device, $context);
        }
        // W-1118: a message of a bridged chat is checked again and worded by BridgeNotice.
        if ($delivery->category === 'messages' && isset($context['bridge_message_id'])) {
            return app(\App\Services\Matrix\Bridges\BridgeNotice::class)->payload($delivery, $device, $context);
        }
        if ($delivery->category === 'messages' && isset($context['path'])) {
            return ['title' => __('World of Statecraft'), 'body' => __('You have a new message.'),
                'url' => self::localPath($context['path'], '/civic/rooms'), 'tag' => 'wos-'.$delivery->event_key];
        }
        $body = __('Your test notification arrived.');
        $url = '/system/app';
        if ($delivery->category === 'messages' || isset($context['space_id'])) {
            $room = MatrixRoom::query()->where('matrix_room_id', $context['matrix_room_id'])->whereNull('tombstoned_at')->first();
            if (! $room || $room->entity_id !== $context['space_id']) {
                return null;
            }
            if ($delivery->category === 'messages' && ! DB::table('social_memberships')->where('space_id', $context['space_id'])
                ->where('user_id', $device->user_id)->whereNull('deleted_at')->whereNull('block_user_id')->exists()) {
                return null;
            }
            $body = $delivery->category === 'messages' ? __('You have a new private message.') : __('You have a room invitation.');
            $url = '/civic/rooms/'.$context['space_id'];
        } elseif ($delivery->category === 'invitations' && isset($context['household_id'])) {
            return $this->householdInvitePayload($delivery, $device, $context);
        } elseif ($delivery->category === 'invitations') {
            $body = __('Someone accepted your invitation.');
            $url = '/civic/rooms';
        } elseif ($delivery->category === 'clocks') {
            if (! $this->isResident($device)) {
                return null;
            }
            $timer = ClockTimer::query()->armed()->find($context['timer_id']);
            if (! $timer || ! $timer->fires_at || $timer->fires_at->isPast() || $timer->jurisdiction_id !== $device->clock_jurisdiction_id
                || $timer->fires_at->toIso8601String() !== $context['fires_at'] || ! in_array($timer->clock_id, self::PUBLIC_CLOCKS, true)) {
                return null;
            }
            $name = DB::table('clocks')->where('id', $timer->clock_id)->value('name');
            $body = ($name ?: __('Civic deadline')).' · '.$timer->fires_at->utc()->format('Y-m-d H:i').' UTC';
            // Work row W-0919: the notice opens the act the deadline belongs to.
            $url = self::clockPath($timer);
        }

        return ['title' => __('World of Statecraft'), 'body' => $body, 'url' => $url, 'tag' => 'wos-'.$delivery->event_key];
    }

    /** Work row W-0919: the address of one task: the task list opened on that task. */
    public static function taskPath(string $taskId): string
    {
        return '/workspace/tasks?task='.$taskId;
    }

    /**
     * Work row W-0919: the address of the act a civic clock belongs to: the election, the legislature,
     * the emergency power of a legislature, the vacant seat's legislature or the stipend of a place.
     * One read by primary key at most. A subject with no page opens the clocks page on that clock.
     */
    public static function clockPath(object $timer): string
    {
        $id = (string) ($timer->subject_id ?? '');
        $fallback = '/system/clocks?clock='.rawurlencode((string) ($timer->clock_id ?? ''));
        if (! Str::isUuid($id)) {
            return $fallback;
        }
        $legislatureOf = fn (string $table) => Schema::hasTable($table) ? DB::table($table)->where('id', $id)->value('legislature_id') : null;
        $path = match ((string) $timer->subject_type) {
            'election', 'elections' => '/elections/'.$id,
            'legislature', 'legislatures' => '/legislatures/'.$id,
            'emergency_power', 'emergency_powers' => ($l = $legislatureOf('emergency_powers')) ? '/legislatures/'.$l.'/emergency-powers' : null,
            'vacancy', 'vacancies' => ($l = $legislatureOf('vacancies')) ? '/legislatures/'.$l : null,
            'jurisdiction' => (string) $timer->clock_id === 'CLK-22' ? '/economy/stipend' : null,
            default => null,
        };

        return $path ?? $fallback;
    }

    /** The call notification. It is sent only to a person who is still a member of the room. */
    private function callPayload(object $device, array $context): ?array
    {
        $space = (string) ($context['space_id'] ?? '');
        if (! Str::isUuid($space) || ! DB::table('social_memberships')->where('space_id', $space)->where('user_id', $device->user_id)
            ->whereNull('deleted_at')->whereNull('block_user_id')->exists()) {
            return null;
        }
        $room = DB::table('social_spaces')->where('id', $space)->value('title');

        return [
            'title' => __('Incoming call'),
            'body' => $room ? __('Someone is calling you in :room.', ['room' => Str::limit((string) $room, 80)]) : __('Someone is calling you.'),
            'url' => '/civic/rooms/'.$space.'?call=1', 'tag' => 'wos-call-'.$space,
            'kind' => 'call', 'urgent' => true, 'answer' => __('Open the call'), 'dismiss' => __('Not now'),
        ];
    }

    /** The reminder of a task. It is sent only while the task is still open and still the person's own. */
    private function reminderPayload(object $delivery, object $device, array $context): ?array
    {
        $id = (string) ($context['task_id'] ?? '');
        $task = Str::isUuid($id) ? DB::table('personal_tasks')->where('id', $id)->where('user_id', $device->user_id)
            ->whereNull('deleted_at')->where('status', 'open')->first(['title']) : null;
        if (! $task) {
            return null;
        }

        // Work row W-0919: the notice opens the task itself (Tasks.vue opens the row the address names).
        // Work row W-1108: the reminder of a connection that was put off opens the guide of that connection.
        return ['title' => __('Reminder'), 'body' => Str::limit((string) $task->title, 120), 'url' => \App\Services\Integrations\ConnectionChoices::linkOfTask($id) ?? self::taskPath($id),
            'tag' => 'wos-'.$delivery->event_key, 'kind' => 'reminder'];
    }

    /**
     * Sends a bounded batch; retries retain the same notification tag. The scheduled command and
     * the queued job can run at the same moment, so each row is claimed before it is sent.
     */
    public function deliverBatch(WebPushService $transport, int $seconds = 45): int
    {
        $started = microtime(true);
        $accepted = 0;
        foreach (DB::table('web_push_deliveries')->whereNull('finished_at')->where('available_at', '<=', now())->orderBy('id')->limit(100)->get() as $delivery) {
            if (microtime(true) - $started >= $seconds) {
                break;
            }
            // The claim moves the row two minutes ahead. Only one sender wins it. A sender that dies leaves it for a later pass.
            $claimed = DB::table('web_push_deliveries')->where('id', $delivery->id)->whereNull('finished_at')
                ->where('available_at', '<=', now())->update(['available_at' => now()->addMinutes(2)]);
            if ($claimed !== 1) {
                continue;
            }
            $device = DB::table('web_push_subscriptions')->find($delivery->subscription_id);
            if (! $device) {
                continue;
            }
            $outcome = 'skipped';
            try {
                $payload = Carbon::parse($delivery->expires_at)->isFuture() ? $this->payload($delivery, $device) : null;
                if ($payload) {
                    // The number shown on the app icon: what arrived since the person last opened the app.
                    $payload['badge'] = $this->settings->badge((string) $device->user_id, (int) $delivery->id);
                    $outcome = $transport->send(json_decode(Crypt::decryptString($device->subscription), true, flags: JSON_THROW_ON_ERROR), $payload);
                }
            } catch (\Throwable $error) {
                // Never log push endpoints, browser keys, message content or transport request URLs.
                Log::warning('Web push delivery will retry', ['delivery_id' => $delivery->id, 'error_type' => $error::class]);
                $outcome = 'retry';
            }
            if ($outcome === 'expired' || $outcome === 'invalid') {
                DB::table('web_push_subscriptions')->where('id', $device->id)->delete();

                continue;
            }
            if ($outcome === 'accepted') {
                $accepted++;
            }
            $attempts = $delivery->attempts + 1;
            DB::table('web_push_deliveries')->where('id', $delivery->id)->update([
                'outcome' => $outcome, 'attempts' => $attempts, 'updated_at' => now(),
                'finished_at' => $outcome !== 'retry' || $attempts >= 5 ? now() : null,
                'available_at' => now()->addSeconds(min(900, 30 * (2 ** $attempts))),
            ]);
        }
        // Indexed, bounded retention; old replayed Matrix events are rejected by their timestamp.
        $ids = DB::table('web_push_deliveries')->where('finished_at', '<', now()->subDays(7))->orderBy('finished_at')->limit(500)->pluck('id');
        if ($ids->isNotEmpty()) {
            DB::table('web_push_deliveries')->whereIn('id', $ids)->delete();
        }

        return $accepted;
    }
}
