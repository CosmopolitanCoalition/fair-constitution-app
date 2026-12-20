<?php

namespace App\Services\Flows;

/**
 * Work row W-0889: live flow sync. One real event (a sitting of a chamber, a hearing of a court)
 * has many people in it, and each person has their own run of their own guide. The screens stay in
 * step with the event through the poll the flow page already makes (resources/js/flows/follow.js
 * asks for the run every 2.5 seconds).
 *
 * A read service of the allow-list (FlowActs::SERVICES) may be marked `live`. Its answer is made
 * from the state of the event (the live floor, the session, the case), not from the run. When the
 * page asks for a run that stands on a step with a live read, the server makes that read again and
 * adds to the run:
 *
 *   live   a short stamp of the read's answer. The page keeps it with the run. A changed stamp is a
 *          changed run: the page takes it and reads the step on screen again (navigator.adopt,
 *          the stamp of flows/navigator.js). So an act of another person in the same event changes
 *          this person's screen within one poll.
 *
 * The read may also answer `go`: the id of the step this person is on now in the event (a member
 * who was recognised is on the step with the floor; a person put on the witness stand is on the
 * stand step). When that step is on the run's path, the run moves there, and the page follows.
 *
 * Only a real run is live. A practice run is the person's own sample world; nobody else is in it.
 * This class files nothing and writes only the position of the person's own run.
 */
final class FlowLive
{
    public function __construct(private readonly FlowRuns $runs, private readonly FlowActs $acts) {}

    /** The live read service of the step, or null. */
    public static function service(?array $step): ?string
    {
        $svc = $step['read']['service'] ?? null;

        return is_string($svc) && ! empty(FlowActs::SERVICES[$svc]['live']) && empty(FlowActs::SERVICES[$svc]['writes']) ? $svc : null;
    }

    /**
     * The run as the page reads it (FlowRuns::state), in step with its event. A run that stands on
     * no live step is answered as it is, with no `live` key.
     */
    public function state(array $def, object $row, FlowHolder $holder): array
    {
        $state = $this->runs->state($def, $row, $holder);
        if ($row->mode !== 'real' || ! $holder->isPerson() || $row->finished_at !== null) {
            return $state;
        }
        // At most one move: the step the event names is read once more for its own stamp.
        for ($pass = 0; $pass < 2; $pass++) {
            $at = $state['at'];
            if (! is_string($at)) {
                return $state;
            }
            if (self::service(FlowPath::step($def, $at)) === null) {
                return $pass === 0 ? $this->afterAct($def, $row, $holder, $state) : $state;
            }
            try {
                $read = $this->acts->read($def, $row, $holder, $at);
            } catch (FlowRefusal) {
                return $state;
            }
            $go = $read['go'] ?? null;
            if ($pass === 0 && is_string($go) && $go !== $at && in_array($go, $state['path'], true)) {
                $row = $this->runs->moveTo($def, $row, $holder, $go);
                $state = $this->runs->state($def, $row, $holder);

                continue;
            }
            $state['live'] = self::stamp($read);

            return $state;
        }

        return $state;
    }

    /**
     * The person did the act of the step on screen and has not gone on (a hand is raised and the
     * screen still shows the act). When the next step of the path is live and the event names a
     * step for this person, the run moves there. With no step named, the run stays where it is.
     */
    private function afterAct(array $def, object $row, FlowHolder $holder, array $state): array
    {
        $at = (string) $state['at'];
        $step = FlowPath::step($def, $at);
        $done = ((array) $state['acts'])[$at]['status'] ?? null;
        $i = array_search($at, $state['path'], true);
        $next = $i === false ? null : ($state['path'][$i + 1] ?? null);
        if (($step['kind'] ?? null) !== 'act' || $done !== 'accepted' || $next === null || self::service(FlowPath::step($def, $next)) === null) {
            return $state;
        }
        try {
            $go = $this->acts->read($def, $row, $holder, $next)['go'] ?? null;
        } catch (FlowRefusal) {
            return $state;
        }
        if (! is_string($go) || $go === $at || ! in_array($go, $state['path'], true)) {
            return $state;
        }

        return $this->state($def, $this->runs->moveTo($def, $row, $holder, $go), $holder);
    }

    /** The stamp of a read's answer: the same answer gives the same stamp. */
    public static function stamp(array $read): string
    {
        return substr(hash('sha256', (string) json_encode($read)), 0, 16);
    }
}
