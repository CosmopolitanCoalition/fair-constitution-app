<?php

namespace App\Services\FirstStart;

use App\Services\Setup\SetupProgress;
use App\Support\SetupSteps;

/**
 * Lane S7: one setup story. The first start is the front door; the Finish setting up checklist
 * (SetupProgress, /api/setup/steps) lists afterwards only what is still open. This class is the one
 * map from a first-start answer to the older setup steps it covers.
 *
 * Two kinds of cover:
 *   CLOSES  the steps whose state is the stored row (no probe decides them, or the probe reads that
 *           row). A real answer writes the row 'done' through SetupProgress::record, the one writer
 *           of the setup progress, for each half the person answers (SetupSteps::scopes).
 *   PROBED  the steps the first start closes by doing the thing their probe reads. Nothing is
 *           written for them here; the list is the record of the map (tests pin it).
 * A skipped first-start step closes nothing: "Skip for now" leaves the step open on the checklist.
 *
 * The older steps with no first-start screen stay on the checklist: see UNCOVERED.
 */
final class SetupClosure
{
    /** First-start step id => the setup steps a real answer closes (stored row). */
    public const CLOSES = [
        'language' => ['S1.1'],   // Language (the probe reads the person row of S1.1)
        'people' => ['S2.2'],     // Bring in the people who live here (one invite or more)
        'community' => ['S3.1'],  // What the community part is (the part switched on or off)
        'reach' => ['S5.1'],      // Reach from outside the home (a way chosen, "inside the home" included)
    ];

    /** First-start step id => the setup steps whose probe the first start satisfies by its act. */
    public const PROBED = [
        'start' => ['S1.2'],                    // What kind of box: StartStep saves S1.2 (kind_at)
        'who' => ['S1.3'],                      // Your account and your box: the owner and the box name
        'ready' => ['S1.4'],                    // Your box is ready: FirstRun::finish
        'home' => ['S2.1'],                     // Your household: the household of one
        'orgstart' => ['S2.7'],                 // Start an organization: the registered organization
        'places' => ['S8.4'],                   // Say where you live: the residency of the home place
        'accounts' => ['S5.2', 'S5.3', 'S5.4'], // the account pages it opens: closed when an account is saved
    ];

    /** The setup steps of the box and the person with no first-start screen. They stay on the checklist. */
    public const UNCOVERED = [
        'S1.5', 'S2.3', 'S2.4', 'S2.6', 'S3.2', 'S3.3', 'S3.4', 'S3.5', 'S4.1', 'S4.2', 'S4.3', 'S4.4',
        'S5.2a', 'S6.1', 'S6.2', 'S7.1', 'S7.2', 'S7.3', 'S7.4', 'S7.4a', 'S7.5',
        'S8.1', 'S8.2', 'S8.3', 'S8.4a', 'S8.5', 'S8.6',
    ];

    /** The summary kept on the closed row: where the answer came from. */
    public const SUMMARY = 'first_start';

    public function __construct(private readonly SetupProgress $progress) {}

    /** True when the answer of this step is a real answer (not a skip, not empty). */
    public static function answered(string $step, array $answer): bool
    {
        return match ($step) {
            'language' => trim((string) ($answer['locale'] ?? '')) !== '',
            'people' => ! empty($answer['invited']),
            'community' => array_key_exists('community_on', $answer) && is_bool($answer['community_on']),
            'reach' => trim((string) ($answer['chosen'] ?? $answer['way'] ?? '')) !== '',
            default => false,
        };
    }

    /**
     * Closes the setup steps this answer covers, for the signed-in person of the run. Before any
     * account (the box run) nothing is written: the owner gets the box answers at sign-up
     * (FirstStart::adopt calls this again). A box half is written only for the box owner.
     * Never throws. Answers the ids it closed.
     *
     * @return list<string>
     */
    public function close(FirstStartContext $ctx, string $step, array $answer): array
    {
        $user = $ctx->user;
        if ($user === null || ! isset(self::CLOSES[$step]) || ! self::answered($step, $answer)) {
            return [];
        }

        return (array) rescue(function () use ($user, $step) {
            $owner = FirstStart::isOwner($user);
            $role = ['role' => $owner ? 'owner' : 'person'];
            $closed = [];
            foreach (self::CLOSES[$step] as $id) {
                if (SetupSteps::find($id) === null) {
                    continue;
                }
                foreach (SetupSteps::scopes($id, $role) as $half) {
                    if ($half === 'box' && ! $owner) {
                        continue;
                    }
                    // A row already done stays as it is: no second run is counted for the same answer.
                    if ($this->progress->storedState($id, $half, (string) $user->id) === 'done') {
                        $closed[] = $id;

                        continue;
                    }
                    $this->progress->record($id, $half, (string) $user->id, 'done', self::SUMMARY);
                    $closed[] = $id;
                }
            }

            return array_values(array_unique($closed));
        }, [], false);
    }
}
