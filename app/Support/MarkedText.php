<?php

namespace App\Support;

/**
 * The refusals of the hardened files, for a person.
 *
 * ConstitutionalVersionService marks the exact text of the hardened files, and boxes compare the
 * mark. A new translation call in such a file would change the mark with no change of a rule. So
 * a sentence that stands bare there stays as it is, and the place that shows it passes it through here: the
 * sentence is found in this list, its values are read out of it, and the translation call is made.
 * A text that is not in the list passes unchanged. ServerFixedTextTest compares the list with the files.
 */
final class MarkedText
{
    /** The sentence as the file writes it, with :name for each value. */
    public const TEMPLATES = [
        // VoteCountingService
        'Race seat count :seats is not a lawful race — a race elects at least one seat.',
        // ApprovalService
        'Approvals can only be cast for standing candidacies.',
        'Approvals can only be cast or revoked while the approval phase is open (CLK-18).',
        // DistrictingService, shown on the districts pages
        'No children with geometry found at this scope',
        'No compositable (non-giant) children found at this scope',
        'No unassigned compositable children found at this scope',
        'Budget-frame disagreement at scope :scope: the cascade says :cascade, this draw was handed :budget — refusing to seat a disputed budget (operator ruling 2026-08-30).',
        'Seat budget resolver returned null for scope :scope — refusing to approximate (operator ruling 2026-08-30).',
    ];

    public static function of(string $message): string
    {
        foreach (self::TEMPLATES as $template) {
            // preg_quote puts a backslash before the colon of a placeholder.
            $pattern = preg_replace('/\\\\:([a-z_]+)/', '(?<$1>.+?)', preg_quote($template, '/'));
            if (preg_match('/^'.$pattern.'$/su', $message, $m) === 1) {
                return __($template, array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY));
            }
        }

        return $message;
    }
}
