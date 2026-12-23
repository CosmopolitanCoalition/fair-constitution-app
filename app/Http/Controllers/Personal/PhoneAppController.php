<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Notifications\AppNotificationService;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Inertia;

/**
 * The phone app (W-0548): the Notifications page of Settings, the badge, the call notification
 * and the page that takes text shared from another app. Everything is the signed-in person's own.
 * The private push key of this box is never part of an answer. Only the public key is.
 */
class PhoneAppController extends Controller
{
    public function __construct(private readonly NotificationSettings $settings) {}

    public function page(Request $r, WebPushService $push)
    {
        return Inertia::render('Personal/Notifications', $this->state($r, $push));
    }

    public function data(Request $r, WebPushService $push)
    {
        return response()->json($this->state($r, $push));
    }

    /** Saves the person's choices: messages, calls, reminders and quiet hours. */
    public function save(Request $r, WebPushService $push)
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate([
            'messages' => 'required|boolean', 'calls' => 'required|boolean', 'reminders' => 'required|boolean',
            'quiet_on' => 'required|boolean',
            'quiet_from' => ['required', 'string', 'regex:/^([01]?\d|2[0-3]):[0-5]\d$/D'],
            'quiet_until' => ['required', 'string', 'regex:/^([01]?\d|2[0-3]):[0-5]\d$/D'],
            // Lane messages-across: show the text of a message in its notice.
            'previews' => 'sometimes|boolean',
        ]);
        abort_if($d['quiet_on'] && NotificationSettings::clock($d['quiet_from']) === NotificationSettings::clock($d['quiet_until']), 422, __('Quiet hours need a start time and a different end time.'));
        $this->settings->save((string) $r->user()->id, $d);

        return response()->json($this->state($r, $push));
    }

    /** Removes one of the person's devices from notifications. Used by this page and by the Interfaces page. */
    public function removeDevice(Request $r, string $id, WebPushService $push)
    {
        abort_unless(DB::table('web_push_subscriptions')->where('id', $id)->where('user_id', $r->user()->id)->delete(), 404);

        return response()->json($this->state($r, $push));
    }

    /** The person opened the app. The number on the app icon starts again from zero. */
    public function seen(Request $r)
    {
        $this->settings->seen((string) $r->user()->id);

        return response()->json(['badge' => 0]);
    }

    /**
     * A person who starts a call in a private room rings the other members. Only a member of the
     * room can ring it, and one room rings once a minute at most.
     */
    public function ring(Request $r, AppNotificationService $notifications)
    {
        DisplaySession::refuseGuestWrite($r);
        $space = (string) $r->validate(['space' => 'required|uuid'])['space'];
        $uid = (string) $r->user()->id;
        abort_unless(DB::table('social_memberships')->where('space_id', $space)->where('user_id', $uid)
            ->whereNull('deleted_at')->whereNull('block_user_id')->exists(), 403, __('You are not in this room.'));
        if (! Cache::add('phn-ring:'.$space, 1, 60)) {
            return response()->json(['rang' => false]);
        }
        $notifications->incomingCall($uid, $space);

        // The answer does not say how many devices rang. That would tell the caller who has the app.
        return response()->json(['rang' => true]);
    }

    /**
     * The page another app shares text into. The phone opens it with the shared title, text and
     * link. The person then keeps it as a note or sends it as a message. Nothing is saved here.
     */
    public function share(Request $r)
    {
        // A value that is not plain text (a list in the address) is read as empty.
        $clean = fn (string $key, int $max) => Str::limit(trim(is_string($r->query($key)) ? $r->query($key) : ''), $max, '');

        return Inertia::render('Personal/ShareIn', [
            'shared' => ['title' => $clean('title', 200), 'text' => $clean('text', 8000), 'url' => $clean('url', 2000)],
        ]);
    }

    /** @return array<string, mixed> */
    private function state(Request $r, WebPushService $push): array
    {
        $uid = (string) $r->user()->id;

        return [
            'settings' => $this->settings->of($uid),
            'timezone' => (string) ($r->user()->timezone ?: 'UTC'),
            'devices' => self::devices($uid),
            'push_key' => $push->publicKey(),
            'badge' => $this->settings->badge($uid),
        ];
    }

    /**
     * The person's devices that get notifications, newest first. The list holds a name, a date and
     * a hash of the device's address. It never holds the address or the device's keys.
     *
     * @return list<array<string, mixed>>
     */
    public static function devices(string $userId): array
    {
        if (! Schema::hasTable('web_push_subscriptions')) {
            return [];
        }
        $named = Schema::hasColumn('web_push_subscriptions', 'device_name');

        return DB::table('web_push_subscriptions')->where('user_id', $userId)->orderByDesc('created_at')->limit(AppNotificationService::MAX_DEVICES)
            ->get($named ? ['id', 'endpoint_hash', 'created_at', 'device_name', 'device_pairing_id'] : ['id', 'endpoint_hash', 'created_at'])
            ->map(fn ($d) => [
                'id' => $d->id, 'endpoint_hash' => $d->endpoint_hash, 'added_at' => $d->created_at,
                'name' => $d->device_name ?? null, 'paired' => ! empty($d->device_pairing_id),
            ])->values()->all();
    }
}
