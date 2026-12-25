<?php

namespace App\Services\Broadcast;

use App\Domain\Organizations\StaffTask;
use App\Models\User;
use App\Services\Credentials\CredentialAccess;
use App\Services\Credentials\ServiceUses;
use App\Services\Integrations\Integrations;
use App\Services\Organizations\OrgDelegationService;
use App\Support\ReaderLanguage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane scheduled-stream (W-0645). Scheduled broadcasts of a room.
 *
 * A person plans a broadcast of a room: a start time, an end time, the picture shape, a scene,
 * and one or several of the person's saved places. A schedule belongs to the person or to an
 * organization the person acts for. Making the schedule is the approval of this one broadcast.
 *
 * The scheduler calls tick() each minute. At the start time tick() starts the broadcast with
 * Broadcasts::start, the same method the room page uses. At the end time it stops it with
 * Broadcasts::end, the same method the stop button uses. A start that fails keeps its reason
 * on the schedule and is tried again, a few times, within the first minutes.
 */
class BroadcastSchedules
{
    /** The most starts one schedule tries. */
    public const ATTEMPTS = 3;

    /** A start is tried again only within this many minutes after the start time. */
    public const RETRY_MINUTES = 10;

    /** The longest scheduled broadcast, in hours. */
    public const MAX_HOURS = 24;

    /** How far ahead a broadcast can be scheduled, in days. */
    public const MAX_DAYS_AHEAD = 366;

    /** The organization task that lets a person broadcast for an organization. Lane post-org-join: the one publishing task. */
    public const ORG_TASK = StaffTask::PUBLISHING;

    private const NOBODY = '00000000-0000-0000-0000-000000000000';

    public function __construct(
        private readonly Broadcasts $broadcasts,
        private readonly StreamTargets $targets,
        private readonly CredentialAccess $access,
        private readonly BroadcastScenes $scenes,
    ) {}

    public static function ready(): bool
    {
        return Schema::hasTable('broadcast_schedules');
    }

    /**
     * Make a schedule. The person needs the same right as for a broadcast started by hand: the
     * person may enter the room, and each place is one of the person's own connected places.
     *
     * @param  array<string, mixed>  $d
     * @return array{schedule: object}|array{error: string, status: int}
     */
    public function create(User $user, array $d): array
    {
        if (! self::ready()) {
            return ['error' => __('Scheduled broadcasts are not set up on this box yet.'), 'status' => 422];
        }
        if (! Broadcasts::ready()) {
            return ['error' => __('Broadcasting is not set up on this box.'), 'status' => 422];
        }
        $uid = (string) $user->getKey();
        $room = (string) ($d['room'] ?? '');
        $jurisdiction = ($d['jurisdiction_id'] ?? '') !== '' ? (string) $d['jurisdiction_id'] : null;
        if (! $this->broadcasts->mayRead($user, $room, $jurisdiction)) {
            return ['error' => __('You are not in this room, so you cannot schedule a broadcast of it.'), 'status' => 403];
        }
        $ownerType = ($d['owner_type'] ?? 'user') === 'organization' ? 'organization' : 'user';
        $ownerId = $ownerType === 'organization' ? (string) ($d['owner_id'] ?? '') : $uid;
        if ($ownerType === 'organization' && ! $this->mayActFor($user, $ownerId)) {
            return ['error' => __('You may not broadcast for this organization.'), 'status' => 403];
        }

        // Times are kept in the node's time zone, as every other time column is.
        $zone = (string) config('app.timezone', 'UTC');
        $starts = Carbon::parse((string) $d['starts_at'])->setTimezone($zone);
        $ends = Carbon::parse((string) $d['ends_at'])->setTimezone($zone);
        if ($starts->lessThan(now()->subMinute())) {
            return ['error' => __('The start time has passed. Choose a later time.'), 'status' => 422];
        }
        if ($starts->greaterThan(now()->addDays(self::MAX_DAYS_AHEAD))) {
            return ['error' => __('A broadcast can be scheduled up to one year ahead.'), 'status' => 422];
        }
        if (! $ends->greaterThan($starts)) {
            return ['error' => __('The end time must come after the start time.'), 'status' => 422];
        }
        if ($starts->diffInMinutes($ends, true) > self::MAX_HOURS * 60) {
            return ['error' => trans_choice('{1} A scheduled broadcast can be at most :max_hours hour long.|[2,*] A scheduled broadcast can be at most :max_hours hours long.', self::MAX_HOURS, ['max_hours' => self::MAX_HOURS]), 'status' => 422];
        }
        // Lane post-org-join: one room holds one scheduled broadcast at a time. A schedule that ends when the next one starts does not overlap.
        if ($this->overlaps($room, $starts, $ends)) {
            return ['error' => __(self::OVERLAP), 'status' => 422];
        }

        $accounts = collect($this->targets->accounts($uid))->keyBy('key');
        $chosen = [];
        foreach (array_values(array_unique(array_map('strval', (array) ($d['accounts'] ?? [])))) as $key) {
            $account = $accounts->get($key);
            if (! $account) {
                return ['error' => __('One of the chosen places is not connected. Connect it first.'), 'status' => 422];
            }
            $target = StreamTargets::kept($account);
            $problem = $this->targetProblem($uid, $target, $ownerType, $ownerId);
            if ($problem !== null) {
                return ['error' => $problem, 'status' => 422];
            }
            $chosen[] = $target;
        }
        $onNode = (bool) ($d['on_node'] ?? true);
        if (! $onNode && $chosen === []) {
            return ['error' => __('Choose at least one place to broadcast to.'), 'status' => 422];
        }
        $scene = ($d['scene_id'] ?? '') !== '' ? (string) $d['scene_id'] : null;
        if ($scene !== null && ! in_array($scene, array_column($this->scenes->read($uid)['scenes'], 'id'), true)) {
            return ['error' => __('This scene is not one of your saved scenes.'), 'status' => 422];
        }

        $id = (string) Str::uuid();
        $row = [
            'id' => $id, 'user_id' => $uid, 'owner_type' => $ownerType, 'owner_id' => $ownerId,
            'room' => $room, 'jurisdiction_id' => $jurisdiction,
            'title' => mb_substr(trim((string) ($d['title'] ?? '')) ?: __('Live room'), 0, 160),
            'framing' => ($d['framing'] ?? '') === 'portrait' ? 'portrait' : 'landscape',
            'scene_id' => $scene, 'on_node' => $onNode, 'targets' => json_encode($chosen),
            'starts_at' => $starts, 'ends_at' => $ends, 'status' => 'scheduled', 'attempts' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ];
        // Lane post-org-join: two requests for the same room at the same moment cannot both pass the overlap check.
        // The check runs again under one lock per room, right before the row is written.
        $written = Cache::lock('bcs-room:'.sha1($room), 10)->block(5, function () use ($room, $starts, $ends, $row) {
            if ($this->overlaps($room, $starts, $ends)) {
                return false;
            }
            DB::table('broadcast_schedules')->insert($row);

            return true;
        });
        if (! $written) {
            return ['error' => __(self::OVERLAP), 'status' => 422];
        }

        return ['schedule' => DB::table('broadcast_schedules')->find($id)];
    }

    /** Lane post-org-join: the plain sentence for a schedule that overlaps another in the same room. */
    private const OVERLAP = 'Another broadcast is already scheduled in this room at that time. Choose a time that does not overlap it.';

    /** Lane post-org-join: does a scheduled or running schedule of this room overlap this time? Touching ends do not overlap. */
    private function overlaps(string $room, Carbon $starts, Carbon $ends): bool
    {
        return DB::table('broadcast_schedules')->where('room', $room)->whereIn('status', ['scheduled', 'running'])
            ->where('starts_at', '<', $ends)->where('ends_at', '>', $starts)->exists();
    }

    /** Cancel a schedule. A broadcast it already started is stopped with the same method the stop button uses. */
    public function cancel(User $user, object $s): ?string
    {
        if (! $this->mayManage($user, $s)) {
            return __('You may not change this schedule.');
        }
        if (! in_array($s->status, ['scheduled', 'running'], true)) {
            return __('This schedule has already ended.');
        }
        if ($s->status === 'running' && $s->broadcast_id) {
            $this->broadcasts->end((string) $s->broadcast_id, 'owner');
        }
        DB::table('broadcast_schedules')->where('id', $s->id)->whereIn('status', ['scheduled', 'running'])->update([
            'status' => 'cancelled', 'cancelled_by' => (string) $user->getKey(), 'next_try_at' => null,
            'stopped_by' => $s->status === 'running' ? 'owner' : null, 'finished_at' => now(), 'updated_at' => now(),
        ]);

        return null;
    }

    /** The person who made the schedule, and for an organization's schedule a person who acts for it. */
    public function mayManage(User $user, object $s): bool
    {
        if ((string) $s->user_id === (string) $user->getKey()) {
            return true;
        }

        return $s->owner_type === 'organization' && $this->mayActFor($user, (string) $s->owner_id);
    }

    /** The agent of the organization, or a person it gave the task. Decided at this moment. */
    public function mayActFor(User $user, string $organizationId): bool
    {
        if ($organizationId === '' || ! Schema::hasTable('organizations')) {
            return false;
        }

        return app(OrgDelegationService::class)->mayPerform($organizationId, $user, self::ORG_TASK);
    }

    /**
     * Who the person may schedule for: the person, then each organization the person acts for.
     *
     * @return list<array{type: string, id: string, name: string}>
     */
    public function owners(User $user): array
    {
        $uid = (string) $user->getKey();
        $out = [['type' => 'user', 'id' => $uid, 'name' => $this->access->ownerLabel('user', $uid)]];
        foreach ($this->actingOrganizations($user) as $orgId) {
            $out[] = ['type' => 'organization', 'id' => $orgId, 'name' => $this->access->ownerLabel('organization', $orgId)];
        }

        return $out;
    }

    /** @return list<string> ids of the organizations the person may broadcast for */
    public function actingOrganizations(User $user): array
    {
        $uid = (string) $user->getKey();
        $ids = $this->access->organizationsManagedBy($uid);
        if (Schema::hasTable('org_staff_grants') && Schema::hasTable('organizations')) {
            $granted = DB::table('org_staff_grants')->where('grantee_user_id', $uid)->where('task', self::ORG_TASK)
                ->where('status', 'active')->whereNull('deleted_at')->limit(50)->pluck('organization_id')->map(fn ($v) => (string) $v)->all();
            $ids = array_merge($ids, $granted);
        }
        $ids = array_values(array_unique($ids));

        return array_values(array_filter($ids, fn ($id) => $this->mayActFor($user, $id)));
    }

    /**
     * The person's schedules and the schedules of the organizations the person acts for. Newest start first.
     *
     * @return list<array<string, mixed>>
     */
    public function listFor(User $user, ?string $room = null): array
    {
        if (! self::ready()) {
            return [];
        }
        $uid = (string) $user->getKey();
        $orgs = $this->actingOrganizations($user);
        $rows = DB::table('broadcast_schedules')
            ->where(fn ($q) => $q->where('user_id', $uid)
                ->orWhere(fn ($w) => $w->where('owner_type', 'organization')->whereIn('owner_id', $orgs ?: [self::NOBODY])))
            ->when($room !== null && $room !== '', fn ($q) => $q->where('room', $room))
            ->orderByDesc('starts_at')->limit(25)->get();

        return $rows->map(fn ($s) => $this->view($s, $user, true))->values()->all();
    }

    /** The next broadcast planned for a room, or the one a schedule runs now. Null when none. */
    public function nextFor(string $room): ?object
    {
        if (! self::ready() || $room === '') {
            return null;
        }

        return DB::table('broadcast_schedules')->where('room', $room)->whereIn('status', ['scheduled', 'running'])
            ->orderBy('starts_at')->first();
    }

    /**
     * What a page may know about a schedule. Never an address or a key. The names the person gave
     * the places, the reason of a failed start and the controls go to those who manage it only.
     *
     * @return array<string, mixed>
     */
    public function view(object $s, User $viewer, bool $full = false): array
    {
        $full = $full && $this->mayManage($viewer, $s);
        $targets = json_decode((string) $s->targets, true) ?: [];
        $places = [];
        foreach ($targets as $t) {
            $places[] = (string) (Integrations::provider(StreamTargets::serviceOf((array) $t))['name'] ?? __('Streaming service'));
        }
        $by = DB::table('users')->where('id', $s->user_id)->first(['name', 'display_name']);
        $out = [
            'id' => $s->id, 'title' => $s->title, 'room' => $s->room, 'status' => $s->status,
            'starts_at' => Carbon::parse($s->starts_at)->toIso8601String(), 'ends_at' => Carbon::parse($s->ends_at)->toIso8601String(),
            'framing' => $s->framing, 'on_node' => (bool) $s->on_node, 'places' => array_values(array_unique($places)),
            'by' => (string) ($by->display_name ?? $by->name ?? ''),
            'owner' => $s->owner_type === 'organization' ? $this->access->ownerLabel('organization', (string) $s->owner_id) : null,
        ];
        if (! $full) {
            return $out;
        }
        $live = $s->status === 'running' && $s->broadcast_id
            && DB::table('room_broadcasts')->where('id', $s->broadcast_id)->where('status', '!=', 'ended')->exists();

        return $out + [
            'mine' => (string) $s->user_id === (string) $viewer->getKey(),
            'targets' => $targets, 'scene_id' => $s->scene_id, 'attempts' => (int) $s->attempts,
            'last_error' => $s->last_error, 'stopped_by' => $s->stopped_by,
            'broadcast_id' => $s->broadcast_id, 'broadcast_live' => $live,
            'can_cancel' => in_array($s->status, ['scheduled', 'running'], true),
        ];
    }

    /**
     * One pass of the scheduler. Stops what has reached its end time, notes broadcasts that ended
     * early, and starts what is due. Nothing due means two short reads.
     *
     * @return array{started: int, stopped: int, failed: int}
     */
    public function tick(): array
    {
        $count = ['started' => 0, 'stopped' => 0, 'failed' => 0];
        if (! self::ready()) {
            return $count;
        }
        $now = now();

        // 1. A running broadcast at its end time stops, through the method the stop button uses.
        foreach (DB::table('broadcast_schedules')->where('status', 'running')->where('ends_at', '<=', $now)->orderBy('ends_at')->limit(100)->get() as $s) {
            $b = $s->broadcast_id ? DB::table('room_broadcasts')->find($s->broadcast_id) : null;
            if ($b && $b->status !== 'ended') {
                $this->broadcasts->end((string) $b->id, 'schedule');
                $this->finish($s, 'done', 'schedule');
                $count['stopped']++;
            }
        }

        // 2. Running broadcasts that ended before their end time.
        $running = DB::table('broadcast_schedules')->where('status', 'running')->orderBy('starts_at')->limit(100)->get();
        if ($running->isNotEmpty()) {
            // A broadcast with no picture for a while is ended here, as it is before each listing.
            $this->broadcasts->sweep();
        }
        foreach ($running as $s) {
            $b = $s->broadcast_id ? DB::table('room_broadcasts')->find($s->broadcast_id) : null;
            if ($b && $b->status !== 'ended') {
                continue;
            }
            // Ended for lack of a picture before any piece arrived: the start failed. Otherwise a person stopped it.
            $noPicture = ! $b || ($b->ended_by === 'call' && $b->last_chunk_at === null);
            if (! $noPicture) {
                $this->finish($s, 'done', (string) ($b->ended_by ?? 'owner'));

                continue;
            }
            // Lane reader-language: the clock works through the schedules. Each reason is in the language of the person who made the schedule.
            $why = ReaderLanguage::as((string) $s->user_id, fn () => __('Nobody sent the picture of the room. Be in the room\'s call, in a browser, at the start time.'));
            if ($now->lessThan(Carbon::parse($s->ends_at)) && $this->mayRetry($s, (int) $s->attempts, $now)) {
                DB::table('broadcast_schedules')->where('id', $s->id)->where('status', 'running')
                    ->update(['status' => 'scheduled', 'last_error' => $why, 'next_try_at' => $now, 'broadcast_id' => null, 'updated_at' => $now]);
            } else {
                $this->finish($s, 'failed', null, $why);
                $count['failed']++;
            }
        }

        // 3. Starts that are due.
        $due = DB::table('broadcast_schedules')->where('status', 'scheduled')->where('starts_at', '<=', $now)
            ->where(fn ($q) => $q->whereNull('next_try_at')->orWhere('next_try_at', '<=', $now))
            ->orderBy('starts_at')->limit(50)->get();
        foreach ($due as $s) {
            $result = ReaderLanguage::as((string) $s->user_id, fn () => $this->attemptStart($s, $now));
            if ($result !== 'retry') {
                $count[$result]++;
            }
        }

        return $count;
    }

    /** @return 'started'|'retry'|'failed' */
    private function attemptStart(object $s, Carbon $now): string
    {
        $attempts = (int) $s->attempts + 1;
        $user = User::query()->find($s->user_id);
        $problem = $this->startProblem($s, $user, $now);
        if ($problem !== null) {
            // A place that was removed, a share that ended or a lost right does not mend itself. No retry.
            $this->finish($s, 'failed', null, $problem, $attempts);

            return 'failed';
        }
        $targets = json_decode((string) $s->targets, true) ?: [];
        // Broadcasts::start ends the person's other broadcast of the same room. A broadcast started by hand is left alone.
        // A broadcast another schedule runs is left alone as well.
        $liveIds = DB::table('room_broadcasts')->where('user_id', $s->user_id)->where('room', $s->room)->where('status', '!=', 'ended')->pluck('id')->all();
        $byOther = $liveIds !== [] && DB::table('broadcast_schedules')->whereIn('broadcast_id', $liveIds)->where('status', 'running')->exists();
        $out = $liveIds !== []
            ? ['error' => $byOther
                ? __('Another scheduled broadcast of this room was still on, so this schedule did not replace it.')
                : __('You were already live in this room, so the schedule did not replace that broadcast.')]
            : $this->broadcasts->start($user, [
                'source' => 'browser', 'room' => $s->room, 'jurisdiction_id' => $s->jurisdiction_id,
                'title' => $s->title, 'framing' => $s->framing, 'on_node' => (bool) $s->on_node,
            ], array_column($targets, 'key'));
        if (isset($out['error'])) {
            $why = mb_substr(__('The broadcast did not start.').' '.$out['error'], 0, 300);
            if ($this->mayRetry($s, $attempts, $now)) {
                DB::table('broadcast_schedules')->where('id', $s->id)->where('status', 'scheduled')
                    ->update(['attempts' => $attempts, 'last_error' => $why, 'next_try_at' => $now->copy()->addMinute(), 'updated_at' => $now]);

                return 'retry';
            }
            $this->finish($s, 'failed', null, $why, $attempts);

            return 'failed';
        }
        $updated = DB::table('broadcast_schedules')->where('id', $s->id)->where('status', 'scheduled')->update([
            'status' => 'running', 'attempts' => $attempts, 'broadcast_id' => $out['broadcast']->id, 'next_try_at' => null,
            'started_at' => $s->started_at ?? $now, 'updated_at' => $now,
        ]);
        if ($updated === 0) {
            // The schedule was cancelled while the broadcast started. It stops at once.
            $this->broadcasts->end((string) $out['broadcast']->id, 'owner');

            return 'failed';
        }
        $this->putSceneOn($s);

        return 'started';
    }

    /** A reason the schedule cannot start that a retry does not mend, or null. */
    private function startProblem(object $s, ?User $user, Carbon $now): ?string
    {
        if (! $user) {
            return __('The person who made this schedule no longer has an account here.');
        }
        if (! $now->lessThan(Carbon::parse($s->ends_at))) {
            return __('The end time passed before the broadcast could start.');
        }
        if ($s->owner_type === 'organization' && ! $this->mayActFor($user, (string) $s->owner_id)) {
            return __('The person who made this schedule is no longer allowed to broadcast for the organization.');
        }
        foreach (json_decode((string) $s->targets, true) ?: [] as $t) {
            $problem = $this->targetProblem((string) $s->user_id, $t, (string) $s->owner_type, (string) $s->owner_id);
            if ($problem !== null) {
                return $problem;
            }
        }

        return null;
    }

    /**
     * Why a saved place cannot be used now, in one plain sentence, or null when it can.
     * The place was removed, its share ended, its key expired, or it is not held by the organization.
     *
     * @param  array{key?: string, name?: string}  $t
     */
    private function targetProblem(string $uid, array $t, string $ownerType, string $ownerId): ?string
    {
        $name = (string) ($t['name'] ?? __('a place'));
        if (str_starts_with((string) ($t['key'] ?? ''), StreamTargets::ORG)) {
            // An account the organization keeps itself. The person must be let use it now, and a schedule of an organization uses only its own.
            $account = collect($this->targets->accounts($uid))->firstWhere('key', $t['key']);
            if ($account === null) {
                return __('The account ":name" is not open to you any more, so the broadcast does not start.', ['name' => $name]);
            }

            return $ownerType === 'organization' && $account['organization'] !== $ownerId ? __('The place ":name" does not use an account of the organization.', ['name' => $name]) : null;
        }
        $row = DB::table('user_integrations')->where('user_id', $uid)->where('provider', (string) ($t['key'] ?? ''))->first();
        if (! $row || ! $row->enabled) {
            return __('The place ":name" was removed, so the broadcast does not start.', ['name' => $name]);
        }
        if (! $row->secret_id) {
            return $ownerType === 'organization' ? __('The place ":name" does not use an account of the organization.', ['name' => $name]) : null;
        }
        $secret = DB::table('user_secrets')->where('id', $row->secret_id)->first();
        if (! $secret) {
            return __('The key of the place ":name" was removed, so the broadcast does not start.', ['name' => $name]);
        }
        if ($ownerType === 'organization' && ! ($secret->owner_type === 'organization' && (string) $secret->owner_id === $ownerId)) {
            return __('The place ":name" does not use an account of the organization.', ['name' => $name]);
        }
        if (! $this->access->mayUse($uid, $secret, ServiceUses::CONNECT)) {
            return __('The share of the account behind ":name" ended, so the broadcast does not start.', ['name' => $name]);
        }
        if ($secret->expires_at !== null && ($secret->kind ?? null) !== 'oauth' && now()->greaterThan($secret->expires_at)) {
            return __('The key of the place ":name" has expired, so the broadcast does not start.', ['name' => $name]);
        }

        return null;
    }

    private function mayRetry(object $s, int $attempts, Carbon $now): bool
    {
        return $attempts < self::ATTEMPTS && $now->lessThan(Carbon::parse($s->starts_at)->addMinutes(self::RETRY_MINUTES));
    }

    private function finish(object $s, string $status, ?string $stoppedBy, ?string $error = null, ?int $attempts = null): void
    {
        $set = ['status' => $status, 'stopped_by' => $stoppedBy, 'next_try_at' => null, 'finished_at' => now(), 'updated_at' => now()];
        if ($error !== null) {
            $set['last_error'] = mb_substr($error, 0, 300);
        }
        if ($attempts !== null) {
            $set['attempts'] = $attempts;
        }
        DB::table('broadcast_schedules')->where('id', $s->id)->whereIn('status', ['scheduled', 'running'])->update($set);
    }

    /** The schedule's scene becomes the person's scene that is on, so the browser that sends the room draws it. */
    private function putSceneOn(object $s): void
    {
        if (! $s->scene_id || ! BroadcastScenes::ready()) {
            return;
        }
        $doc = $this->scenes->read((string) $s->user_id);
        if (in_array($s->scene_id, array_column($doc['scenes'], 'id'), true) && $doc['active'] !== $s->scene_id) {
            $this->scenes->save((string) $s->user_id, $doc['scenes'], (string) $s->scene_id);
        }
    }
}
