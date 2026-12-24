<?php

namespace App\Services\Flows\Box;

use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Outside\PhoneAttendant;
use App\Services\Outside\TelephoneRoutes;
use App\Services\Outside\TwilioChannel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The services of the phone-assistant guide (resources/flows/phone-assistant.json, W-0622).
 *
 *   phone.number  (read) whether the person has a telephone number on this box, in words. A number is
 *                 added on the page People outside the mesh; its key is never asked for in a guide.
 *   phone.on      saves what a caller may ask for and whether the words of a call are kept, switches
 *                 the phone assistant on for the person's numbers, and adds the rule that sends
 *                 callers to it. The same calls as the page (PhoneAttendant::save, TelephoneRoutes::save).
 *
 * Practice: the read answers with a made-up number, and the act changes nothing.
 */
final class PhoneGuide
{
    public const PAGE = '/outside#twl-phone';

    public function __construct(private readonly PhoneAttendant $attendant, private readonly TelephoneRoutes $routes) {}

    public function run(string $id, FlowHolder $holder, array $p): array
    {
        return match ($id) {
            'phone.number' => $this->number($holder),
            'phone.on' => $this->on($holder, $p),
        };
    }

    /** @return list<object> the telephone numbers of the person that take calls through the provider */
    private function numbers(FlowHolder $holder): array
    {
        if (! Schema::hasTable('outside_channels')) {
            return [];
        }

        return DB::table('outside_channels')->where('user_id', (string) $holder->userId())->where('kind', 'telephone')->orderBy('created_at')->limit(10)->get()
            ->filter(fn ($c) => TwilioChannel::is($c))->values()->all();
    }

    private function number(FlowHolder $holder): array
    {
        if (Rehearsal::open()) {
            return ['status' => 'read', 'done' => true, 'words' => __('Practice: the sample number of this guide is on the box. No real number is used.'), 'page' => null];
        }
        $n = count($this->numbers($holder));

        return ['status' => 'read', 'done' => $n > 0, 'page' => self::PAGE, 'words' => $n > 0
            ? trans_choice('{1} You have one telephone number on this box.|[2,*] You have :count telephone numbers on this box. The phone assistant is set for each of them.', $n, ['count' => $n])
            : __('You have no telephone number on this box yet. Add one on the page People outside the mesh, part Phone numbers. Then start this guide again.')];
    }

    private function on(FlowHolder $holder, array $p): array
    {
        if (Rehearsal::open()) {
            return ['status' => 'accepted', 'words' => __('Practice: the phone assistant of the sample number is on. No real number changed.')];
        }
        $uid = (string) $holder->userId();
        $numbers = $this->numbers($holder);
        if ($numbers === []) {
            return ['status' => 'refused', 'reason' => __('You have no telephone number on this box yet. Add one on the page People outside the mesh, part Phone numbers. Then start this guide again.')];
        }
        $acts = ($p['allow'] ?? 'message') === 'book' ? ['message', 'book'] : ['message'];
        $done = 0;
        foreach ($numbers as $channel) {
            $now = $this->attendant->view($channel);
            // The transfer the owner set on the page stays where a number to put a caller through to is set.
            $keepTransfer = fn (array $have) => $now['transfer_target'] !== '' && in_array('transfer', $have, true) ? ['transfer'] : [];
            $saved = $this->attendant->save($uid, $channel, ['enabled' => true, 'keep_words' => ($p['keep'] ?? 'yes') !== 'no',
                'acts' => ['unknown' => array_merge($acts, $keepTransfer($now['acts']['unknown'])), 'known' => array_merge($acts, $keepTransfer($now['acts']['known'])), 'vip' => array_merge($acts, $keepTransfer($now['acts']['vip']))]]);
            if (is_string($saved)) {
                continue;
            }
            // A number with no rule for the phone assistant gets it as its first rule. A rule that cannot be saved leaves the number out of the count.
            if (! $this->attendant->view($channel)['route']
                && is_string($this->routes->save($uid, $channel, array_slice(array_merge([['action' => PhoneAttendant::ACTION]], $this->routes->list($channel)), 0, TelephoneRoutes::MAX)))) {
                continue;
            }
            $done++;
        }
        if ($done === 0) {
            return ['status' => 'refused', 'reason' => __('The phone assistant could not be saved. Open its settings on the page People outside the mesh, part Phone numbers.')];
        }

        return ['status' => 'accepted', 'words' => trans_choice('{1} The phone assistant is on. It answers the callers of your number.|[2,*] The phone assistant is on. It answers the callers of your :count numbers.', $done, ['count' => $done])];
    }
}
