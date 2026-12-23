<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Display\DisplayAlerts;
use App\Services\Display\Launcher;
use App\Services\Display\TabGroups;
use App\Services\Household\Households;
use App\Services\Household\SharedDisplay;
use App\Services\Integrations\DeviceActions;
use App\Support\DisplaySession;
use Illuminate\Http\Request;

/**
 * W-0555 - the display shell: tab groups, the app launcher, alerts and the device panel.
 *
 * Every answer is for the person who is signed in on this display. A display a guest uses, or a
 * locked display, reads the guest launcher and the alerts raised for guests. It changes nothing
 * and controls no device.
 */
class DisplayShellController extends Controller
{
    public function __construct(
        private readonly TabGroups $groups,
        private readonly DisplayAlerts $alerts,
        private readonly SharedDisplay $display,
        private readonly Households $households,
    ) {}

    /** Work row W-0579: the display home is the screen part of the one start page. This address leads there. */
    public function home(Request $r)
    {
        return \App\Support\HomePage::toPart($r, 'display');
    }

    /** The screen part of the start page: the launcher, the person's tab groups, the device panel and the alert history. */
    public function homeProps(Request $r): array
    {
        return $this->shellState($r) + [
            'households' => $this->alertHouseholds($r),
            'can_alert_node' => DisplaySession::operator($r),
            'levels' => DisplayAlerts::LEVELS,
        ];
    }

    /** The same state as data, for the bar on every page. */
    public function state(Request $r)
    {
        return $this->shellState($r);
    }

    public function createGroup(Request $r)
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['name' => 'required|string|max:60', 'tabs' => 'nullable|array|max:'.TabGroups::MAX_TABS]);
        $problem = $this->groups->create($this->me($r), DisplaySession::key($r), $d['name'], $d['tabs'] ?? []);
        abort_if($problem !== null, 422, (string) $problem);

        return $this->groupList($r);
    }

    /** A new name, a new list of tabs, or both, for one group. */
    public function updateGroup(Request $r, string $id)
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['name' => 'nullable|string|max:60', 'tabs' => 'nullable|array|max:'.TabGroups::MAX_TABS]);
        abort_unless($this->groups->update($this->me($r), DisplaySession::key($r), $id, $d['name'] ?? null, array_key_exists('tabs', $d) ? ($d['tabs'] ?? []) : null), 404);

        return $this->groupList($r);
    }

    public function orderGroups(Request $r)
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['ids' => 'required|array|max:'.TabGroups::MAX_GROUPS, 'ids.*' => 'uuid']);
        $this->groups->reorder($this->me($r), DisplaySession::key($r), $d['ids']);

        return $this->groupList($r);
    }

    public function closeGroup(Request $r, string $id)
    {
        DisplaySession::refuseGuestWrite($r);
        abort_unless($this->groups->close($this->me($r), DisplaySession::key($r), $id), 404);

        return $this->groupList($r);
    }

    /** The alerts waiting on this display. A guest display reads only the alerts raised for guests. */
    public function alerts(Request $r)
    {
        if (DisplaySession::mode($r) !== null) {
            return ['guest' => true, 'alerts' => DisplaySession::isKiosk($r) ? $this->alerts->queueForGuest($this->display->household($r)) : []];
        }

        return ['guest' => false, 'alerts' => $this->alerts->queueFor($this->me($r))];
    }

    public function alertHistory(Request $r)
    {
        abort_if(DisplaySession::mode($r) !== null, 403, __('Guest mode shows no alert history.'));

        return ['alerts' => $this->alerts->history($this->me($r))];
    }

    public function dismissAlert(Request $r, string $id)
    {
        DisplaySession::refuseGuestWrite($r);
        abort_unless($this->alerts->dismiss($this->me($r), $id), 404);

        return ['alerts' => $this->alerts->queueFor($this->me($r))];
    }

    /**
     * A person raises an alert: for themself, for a household they are an adult of, or, as the
     * operator of this node from a full sign-in, for everyone on the node.
     */
    public function raiseAlert(Request $r)
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate([
            'audience' => 'required|in:'.implode(',', DisplayAlerts::AUDIENCES),
            'household_id' => 'nullable|uuid',
            'title' => 'required|string|max:120',
            'body' => 'nullable|string|max:2000',
            'level' => 'required|in:'.implode(',', DisplayAlerts::LEVELS),
            'presentation' => 'nullable|in:'.implode(',', DisplayAlerts::PRESENTATIONS),
            'minutes' => 'nullable|integer|min:1|max:10080',
        ]);
        $me = $this->me($r);
        $to = null;
        if ($d['audience'] === 'person') {
            $to = $me;
        } elseif ($d['audience'] === 'node') {
            abort_unless(DisplaySession::operator($r), 403, __('Only the operator of this box sends an alert to everyone, from a full sign-in.'));
        } else {
            $to = (string) ($d['household_id'] ?? '');
            $member = $to === '' ? null : $this->households->membership($me, $to);
            abort_unless($member !== null && in_array((string) $member->role, ['head', 'adult'], true) && empty($member->is_minor), 403, __('Only an adult of the household sends an alert to the household.'));
        }
        $id = $this->alerts->raise($d['audience'], $to, $d['title'], (string) ($d['body'] ?? ''), $d['level'], $d['presentation'] ?? null, 'person', $me, isset($d['minutes']) ? (int) $d['minutes'] : null);

        return response()->json(['id' => $id], 201);
    }

    /** The devices the person connected directly, with what the panel can do to each. */
    public function devices(Request $r, DeviceActions $devices)
    {
        $this->refuseGuestDevices($r);
        $out = [];
        foreach ($devices->devices($this->me($r)) as $d) {
            $c = DeviceActions::controls($d['template']);
            $range = self::levelRange($c['level_label']);
            $out[] = [
                'key' => $d['key'], 'name' => $d['name'], 'kind' => (string) ($d['template']['name'] ?? ''),
                'on' => $c['on'] !== null, 'off' => $c['off'] !== null, 'level' => $c['level'] !== null,
                'level_label' => $c['level_label'], 'level_min' => $range[0], 'level_max' => $range[1],
            ];
        }

        return ['devices' => $out];
    }

    /** On, off or a level for one of the person's devices, through the device's own template action. */
    public function deviceAct(Request $r, DeviceActions $devices)
    {
        $this->refuseGuestDevices($r);
        $d = $r->validate(['key' => 'required|string|max:24', 'action' => 'required|in:on,off,level', 'value' => 'nullable|integer|min:0|max:100000']);
        abort_if($d['action'] === 'level' && ! isset($d['value']), 422, __('Give a level.'));
        $value = isset($d['value']) ? (int) $d['value'] : null;
        if ($value !== null) {
            // The level stays inside the range the device's template gives. A device gets no other number.
            $device = collect($devices->devices($this->me($r)))->firstWhere('key', $d['key']);
            if ($device) {
                $range = self::levelRange(DeviceActions::controls($device['template'])['level_label']);
                $value = max($range[0], min($range[1], $value));
            }
        }
        $result = $devices->control($this->me($r), $d['key'], $d['action'], $value);
        abort_if($result === null, 404, __('You have no such device.'));
        abort_if($result !== '', 502, (string) $result);
        // Lane layouts-undo (W-0735): the action is kept for "undo that". A device template cannot tell its state
        // before the change, so the action is kept as one that cannot be undone, and undo never reaches past it.
        rescue(fn () => app(\App\Services\Display\UndoActions::class)->record($this->me($r), \App\Services\Display\DisplayKey::of($r), 'device', $d['action'].' '.$d['key'], null, null), null, false);

        return ['done' => true];
    }

    /** @return array<string, mixed> */
    private function shellState(Request $r): array
    {
        $kiosk = DisplaySession::isKiosk($r);
        $mode = DisplaySession::mode($r);
        // The launcher is made for each request. It remembers which kits are on for a few seconds,
        // and a controller can live longer than one request (a long-running worker, a test).
        $launcher = app(Launcher::class);
        if ($mode !== null) {
            // A guest reads the guest launcher. A locked display offers nothing until a member unlocks it.
            return [
                'kiosk' => $kiosk, 'guest' => true, 'display_key' => '',
                'groups' => [],
                'launcher' => $mode === 'guest' && $kiosk ? $launcher->forGuest($this->display->household($r)) : ['pages' => [], 'tools' => []],
            ];
        }

        return [
            'kiosk' => $kiosk, 'guest' => false, 'display_key' => DisplaySession::key($r),
            'groups' => $this->groups->list($this->me($r), DisplaySession::key($r)),
            // The household's tool switches apply on its shared display only.
            'launcher' => $launcher->forPerson($this->me($r), $kiosk ? $this->display->household($r) : null),
        ];
    }

    /** @return array{groups: list<array<string, mixed>>} */
    private function groupList(Request $r): array
    {
        return ['groups' => $this->groups->list($this->me($r), DisplaySession::key($r))];
    }

    /**
     * The households the person may send an alert to: the ones they are an adult of.
     *
     * @return list<array{id: string, name: string}>
     */
    private function alertHouseholds(Request $r): array
    {
        if (DisplaySession::mode($r) !== null) {
            return [];
        }
        $out = [];
        foreach ($this->households->ids($this->me($r)) as $id) {
            $member = $this->households->membership($this->me($r), $id);
            if ($member !== null && in_array((string) $member->role, ['head', 'adult'], true) && empty($member->is_minor)) {
                $out[] = ['id' => $id, 'name' => (string) \Illuminate\Support\Facades\DB::table('households')->where('id', $id)->value('name')];
            }
        }

        return $out;
    }

    /**
     * The range of a level, read from the template's own words, for example "Volume, 0 to 100".
     * With no range in the words it is 0 to 100.
     *
     * @return array{0: int, 1: int}
     */
    private static function levelRange(string $label): array
    {
        $range = preg_match('/(\d+)\s+to\s+(\d+)/', $label, $m) ? [(int) $m[1], (int) $m[2]] : [0, 100];

        return [$range[0], max($range[0] + 1, $range[1])];
    }

    /** A guest, and a locked display, control no device. */
    private function refuseGuestDevices(Request $r): void
    {
        abort_if(DisplaySession::mode($r) !== null, 403, __('A guest cannot control devices.'));
    }

    private function me(Request $r): string
    {
        return (string) $r->user()->id;
    }
}
