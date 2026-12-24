<?php

namespace App\Services\Assistant\Voice;

use App\Services\Assistant\Approvals;
use App\Services\Assistant\AssistantService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Work row W-0917: approvals in the car layout.
 *
 * The car has no approval card on its screen: the driver answers by voice. When a turn from a car
 * (the device kind "car" of the turn) ends with an approval card:
 *   - a card of normal risk opens a window. The answer says "Say yes to approve it, or no." The next
 *     spoken yes or no from the same car device, inside the window, decides the card. One answer
 *     closes the window. After the window a yes is plain words again, for the assistant.
 *   - a high-risk card is never approved in the car. The answer says "Approve it on your phone." The
 *     phone already got the card: a new card raises its signal with the phone notice that opens the
 *     drawer on it (Approvals::create, W-0916).
 * The window is held in the cache only, like the room loop window (ApprovalWindow). Nothing about it
 * is stored.
 */
class CarApprovals
{
    private const KEY = 'car:approval:';

    public function __construct(private readonly ApprovalWindow $window) {}

    /** True for a turn that comes from a car. */
    public static function fromCar(?array $device): bool
    {
        return is_array($device) && ($device['kind'] ?? null) === 'car';
    }

    /**
     * The answer of a car turn that ended with a card, changed for the car. Any other answer is returned as it is.
     *
     * @param  array<string, mixed>  $out
     * @return array<string, mixed>
     */
    public function after(string $uid, ?array $device, array $out): array
    {
        $card = $out['approval'] ?? null;
        if (! self::fromCar($device) || ($out['denied'] ?? null) !== 'approval-pending' || ! is_array($card) || ! is_string($card['id'] ?? null)) {
            return $out;
        }
        if (($card['risk'] ?? 'normal') === 'high') {
            Cache::forget(self::KEY.$uid);
            $out['text'] = trim((string) ($out['text'] ?? '').' '.__('Approve it on your phone.'));
            $out['car'] = ['approve' => 'phone'];

            return $out;
        }
        $seconds = $this->window->seconds();
        $said = trim((string) ($out['text'] ?? '').' '.__('Say yes to approve it, or no.'));
        // Two words a second to say the answer, then the seconds of the window to answer, as in the room.
        $until = now()->getTimestamp() + (int) ceil(OwnSpeech::count($said) / 2) + 4 + $seconds;
        Cache::put(self::KEY.$uid, ['approval' => (string) $card['id'], 'device' => (string) ($device['id'] ?? ''), 'until' => $until], $until - now()->getTimestamp() + 5);
        $out['text'] = $said;
        $out['car'] = ['approve' => 'voice', 'seconds' => $seconds];

        return $out;
    }

    /**
     * A spoken yes or no from the car inside the window decides the card. Null when the words are no
     * answer, the turn is not spoken, it comes from another device, or the window has ended.
     *
     * @return array<string, mixed>|null
     */
    public function answer(string $uid, ?array $device, string $channel, string $words): ?array
    {
        if (! self::fromCar($device) || $channel !== 'spoken') {
            return null;
        }
        $w = Cache::get(self::KEY.$uid);
        if (! is_array($w) || now()->getTimestamp() > (int) $w['until'] || (string) $w['device'] !== (string) ($device['id'] ?? '')) {
            return null;
        }
        $yes = ApprovalWindow::yesNo($words);
        if ($yes === null) {
            return null;
        }
        Cache::forget(self::KEY.$uid);
        $a = DB::table('assistant_approvals')->where('id', $w['approval'])->where('user_id', $uid)->first();
        // A high-risk card is never approved in the car, whatever reached the window.
        if (! $a || $a->risk === 'high' || ! app(Approvals::class)->decide($uid, (string) $a->id, $yes, 'voice')) {
            return ['text' => __('That request is no longer waiting.'), 'mode' => 'command', 'tool' => null, 'denied' => null];
        }
        if (! $yes) {
            return ['text' => __('Rejected. Nothing was done.'), 'mode' => 'command', 'tool' => null, 'denied' => null];
        }
        $ran = ! empty($a->tool) ? app(AssistantService::class)->runApproved($uid, (string) $a->id) : null;
        $out = ['text' => $ran !== null ? __('Approved.').' '.$ran : __('Approved.'), 'mode' => 'command', 'tool' => $ran !== null ? (string) $a->tool : null, 'denied' => null];
        // A card of a control of the page in front (W-1027): the page presses it now, once.
        if (($press = app(PageVoice::class)->drawerDue($uid, (string) $a->id)) !== null) {
            $out['page_act'] = $press;
        }

        return $out;
    }
}
