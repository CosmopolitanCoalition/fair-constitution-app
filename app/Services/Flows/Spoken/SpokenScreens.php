<?php

namespace App\Services\Flows\Spoken;

/**
 * Lane F29-W1: the spoken contracts by id (SpokenScreen has the contract). A flow file names one
 * on an `own` step ("spoken": "<id>"), or says "spoken": "screen".
 */
final class SpokenScreens
{
    /** The mark of an `own` step that needs a screen. */
    public const SCREEN = 'screen';

    /** @var array<string, class-string<SpokenScreen>> */
    public const MAP = [
        'ballot-race' => Screens\BallotSpoken::class,
        'ballot-which' => Screens\BallotSpoken::class,
        'ballot-rank' => Screens\RankingSpoken::class,
        'ballot-count' => Screens\BallotSpoken::class,
        'board-seats' => Screens\BoardSpoken::class,
        'board-rank' => Screens\RankingSpoken::class,
        'board-result' => Screens\BoardSpoken::class,
        'resident-place' => Screens\CitizenSpoken::class,
        'candidacy-office' => Screens\CitizenSpoken::class,
        // Lane GF7: the first-start screens a person can do by voice (FirstStartSpoken has the list).
        'first-start-next' => \App\Services\FirstStart\FirstStartSpoken::class,
        'first-start-look' => \App\Services\FirstStart\FirstStartSpoken::class,
        'first-start-colours' => \App\Services\FirstStart\FirstStartSpoken::class,
        'first-start-size' => \App\Services\FirstStart\FirstStartSpoken::class,
        'first-start-assistant' => \App\Services\FirstStart\FirstStartSpoken::class,
        'exo-basis' => Screens\ExoSpoken::class,
        // Lane GF9: the referendum ballot, the committee ranking and the nominee pick.
        'more-ballot' => Screens\MoreSpoken::class,
        'more-rank' => Screens\MoreSpoken::class,
        'more-pick' => Screens\MoreSpoken::class,
        // Lane GF12: the pick screen of the flows inside an organization.
        'org-pick' => Screens\Org2Spoken::class,
        // Lane GF11: the numbers of a link request, the voice pick and the sound check.
        'box-digits' => Screens\BoxSpoken::class,
        'box-voice' => Screens\BoxSpoken::class,
        'box-sound' => Screens\BoxSpoken::class,
    ];

    /** True when the value is the screen mark or a contract id. */
    public static function known(mixed $spoken): bool
    {
        return $spoken === self::SCREEN || (is_string($spoken) && isset(self::MAP[$spoken]));
    }

    /** The contract of a step, or null when the step needs a screen. */
    public static function of(array $step): ?SpokenScreen
    {
        $id = $step['spoken'] ?? null;

        return is_string($id) && isset(self::MAP[$id]) ? app(self::MAP[$id]) : null;
    }
}
