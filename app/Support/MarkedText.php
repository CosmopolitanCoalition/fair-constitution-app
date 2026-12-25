<?php

namespace App\Support;

/**
 * The refusals of the hardened files, for a person.
 *
 * ConstitutionalVersionService marks the exact text of the hardened files, and boxes compare the
 * mark. A new translation call in such a file would change the mark with no change of a rule. So
 * a sentence that stands bare there stays as it is, and the place that shows it passes it through here: the
 * sentence is found in this list, its values are read out of it, and the translation call is made.
 * The lines that a map build stores work the same way (LINES). A text that is in no list passes unchanged. ServerFixedTextTest compares the list with the files.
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

    /**
     * The lines a map build stores in English (progress, the titles of the map check, the reasons of a
     * review row). Later steps of the build read some of them, so the stored line stays as it is and the
     * page that shows it asks here. A line with a longer form stands before the shorter one.
     */
    public const LINES = [
        // DistrictingService and LeafGiantResolver: the progress line of a districts page
        'Loading children + centroids',
        'Classified :children children: :giants giant + :others compositable, budget :seats seats',
        'Component :number/:count — :children children, :seats seats, k∈[:from..:to]',
        'line-first: border sweep',
        'k=:k: seed scan :number/:count',
        'k=:k: refining candidate :number/:count',
        'k=:k: sequential builders',
        'k=:k: bisection sweep',
        'weighing break / equalization variants',
        'Bin partitioning complete: :count bins formed',
        'Clearing existing districts at this scope',
        'Inserting :count districts (computing geometry per district)',
        'Zero is zero: uninhabited scope, no district written',
        'Zero is zero: uninhabited residue, no district written',
        'District :number of :count — :members members, :seats seats — running ST_Union…',
        'Inserted :count districts',
        'Spread repair: dissolved a remainder-pool district (Δ :gain°, now :count districts)',
        'Spread repair: compensated exchange toward nearest hosts (Δ :gain°)',
        'Spread repair: moved a detached piece to its nearest host (Δ :gain°)',
        'Spread repair: split a remainder pool into two tight pools (:before° → :after°, now :count districts)',
        'Break repair: re-split districts :first+:second (pair flags :before→:after)',
        'Hull repair: pair :number (districts :first+:second)',
        'Ceiling exception: residue district seated by bonus (:bonus)',
        'Line-split filed (:template, :count districts)',
        // SweepScopeProcessor and SinglesBatchProcessor: the reason of a review row
        'zero population: no seats to fill',
        'adopted: an active map with districts already exists',
        'transient retry :count/3: :error',
        'Type B panel map missing (no active grouping)',
        'Type B panel map missing (no panel scope could be materialized for this chamber)',
        'Type B panel map missing (panel scope :status: :reason; no current active grouping)',
        'Type B panel map missing (panel scope :status: :reason)',
        'Type B panel map missing (panel scope :status; no current active grouping)',
        'Type B panel map missing (panel scope :status)',
        'Type B seat identity: panels seat :seats, grouping records :recorded',
        'Type B seat identity: grouping :recorded vs chamber type_b_seats :seats',
        'Type B seat breach: :seats seats over the ceiling :ceiling',
        'Type B population-capped undercount: ceiling :ceiling below one panel of :seats, zero panels lawful',
        'Type B unassigned constituents: :count of :total in no panel',
        'Type B empty panels: :count',
        'Type B uneven clumps: members :fewest..:most across :count panels (spread :spread)',
        'root leaf has no line-split districts',
        'root leaf drawn :drawn of :needed districts',
        ':count unassigned constituents at the root scope',
        ':count unassigned constituents at :place',
        ':count geometry-less giant constituents at the root scope',
        ':count geometry-less giant constituents at :place',
        'leaf giant :name has no line-split districts',
        'leaf giant :name drawn :drawn of >=:needed districts',
        ':count districts out of the [:floor,:ceiling] band',
        ':count zero-population seated districts',
        'sweep produced no districts',
        'set-based single-district seeding produced no seated district',
        // GeodataFlagService: the title of a finding of the map check
        ':name is also covered by the :code tree',
        '":name" anchors :count children that lie outside it',
        '":name" heads a chain of :count same-space rows',
        ':name (:code) has no WorldPop raster tiles',
        ':name (:code) population is far below its raster total',
        '":name" lies outside its parent :parent',
        ':count orphaned row(s) at ADM:level (:code)',
        'Synthetic country row for :code shadows a shipped ADM0 file',
    ];

    /** The lines whose words follow their :count. */
    private const COUNTED = [':count orphaned row(s) at ADM:level (:code)'];

    public static function of(string $message): string
    {
        [$template, $values] = self::known($message);
        if ($template === null) {
            return $message;
        }
        foreach ($values as $name => $value) {
            // A value can be a line or a refusal of its own.
            $values[$name] = $name === 'status' ? StatusWords::word($value) : (in_array($name, ['reason', 'error'], true) ? self::of($value) : $value);
        }

        // A counted line has its two forms in the catalogue.
        return in_array($template, self::COUNTED, true) ? trans_choice($template, (int) $values['count'], $values) : __($template, $values);
    }

    /** A stored reason: more than one line, with " | " between them. */
    public static function lines(string $reasons): string
    {
        return implode(' | ', array_map(self::of(...), explode(' | ', $reasons)));
    }

    /** The message as a value of a stored sentence (App\Support\StoredText), so the reader gets it in the language of the reader. */
    public static function stored(string $message): string
    {
        [$template, $values] = self::known($message);

        return $template === null ? $message : StoredText::of($template, $values);
    }

    /** @return array{?string, array<string, string>} the sentence of the lists and the values in the message */
    private static function known(string $message): array
    {
        foreach ([...self::TEMPLATES, ...self::LINES] as $template) {
            // preg_quote puts a backslash before the colon of a placeholder.
            $pattern = preg_replace('/\\\\:([a-z_]+)/', '(?<$1>.+?)', preg_quote($template, '/'));
            if (preg_match('/^'.$pattern.'$/su', $message, $m) === 1) {
                return [$template, array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY)];
            }
        }

        return [null, []];
    }
}
