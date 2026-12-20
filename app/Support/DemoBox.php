<?php

namespace App\Support;

/**
 * The demo data boundary (operator ruling 2026-12-19, night; work row W-1023): "Demo data is
 * active only in the tour mode; outside it everything is live."
 *
 * One owner of the question "may this box show or make demo data outside practice and the tour".
 * A box may when the world declared itself not real: instance_class = scale_demo (a full-scale
 * illustration) or game_mode = sandbox (a declared playground). Both are properties of the world,
 * set at founding. Every other box is live and answers no: an un-founded world, a database that
 * does not answer, and every ordinary production box.
 *
 * The readers: the command guard (App\Console\Concerns\GuardsSyntheticData), the simulated world
 * console, the simulation mode of the community (CommunityMode), the display demo with made-up
 * government names (DemoDisplayMode). Practice runs and the tour do not read this class: their
 * sample data lives inside a transaction that rolls back (App\Services\Flows\Practice\Rehearsal).
 */
final class DemoBox
{
    public static function is(): bool
    {
        return InstanceClass::isScaleDemo() || GameMode::isSandbox();
    }
}
