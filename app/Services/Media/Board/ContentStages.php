<?php

namespace App\Services\Media\Board;

/**
 * Lane content-board (W-0639). The stage of a content project. The one rule.
 *
 * A project moves through five stages:
 *
 *   recording    it holds recordings or masters, or nothing yet
 *   cut          it holds a cut
 *   captions     it holds a caption file
 *   translated   it holds a translated caption file
 *   published    its published mark (media_projects.published_at) is set
 *
 * The stage is never stored. It is read from the kinds of the items a project holds: the item
 * kind that reaches the furthest stage decides. The published mark comes before every item.
 *
 * A lane that adds a new item kind adds ONE line at the end of ITEM_STAGES, after a comment that
 * names the lane, or calls extend() from the boot of a service provider.
 */
class ContentStages
{
    /** The stages in their order. The board draws one column for each. */
    public const STAGES = ['recording', 'cut', 'captions', 'translated', 'published'];

    /** The stage a project without items has. */
    public const FIRST = 'recording';

    public const PUBLISHED = 'published';

    /** @var array<string, string> the stage each item kind shows */
    public const ITEM_STAGES = [
        // Lane content-board (W-0639): the item kinds of ContentProjects::ITEM_KINDS.
        'recording' => 'recording',
        'master' => 'recording',
        'cut' => 'cut',
        'captions' => 'captions',
        'translated_captions' => 'translated',
        // Lane deck-factory (W-0646): a pitch deck does not move a project past its first stage.
        'deck' => 'recording',
    ];

    /** @var array<string, string> item kinds added by extend() */
    private static array $extra = [];

    /** @return array<string, string> every item kind with its stage */
    public static function all(): array
    {
        return self::$extra + self::ITEM_STAGES;
    }

    /**
     * Gives an item kind a stage, for the life of the process. The stage must be one of STAGES and
     * may not be "published": only the published mark makes a project published.
     */
    public static function extend(string $itemKind, string $stage): void
    {
        if ($itemKind === '' || $stage === self::PUBLISHED || ! in_array($stage, self::STAGES, true)) {
            throw new \InvalidArgumentException(__('An item kind takes one of the stages recording, cut, captions or translated.'));
        }
        self::$extra[$itemKind] = $stage;
    }

    /** Removes the item kinds extend() added. For tests. */
    public static function forget(): void
    {
        self::$extra = [];
    }

    /** The stage one item kind shows, or null for a kind no lane named. */
    public static function stageOfKind(string $itemKind): ?string
    {
        return self::all()[$itemKind] ?? null;
    }

    /** The place of a stage in STAGES, or -1. */
    public static function rank(string $stage): int
    {
        $at = array_search($stage, self::STAGES, true);

        return $at === false ? -1 : (int) $at;
    }

    /**
     * The stage of one project.
     *
     * @param  iterable<string>  $itemKinds  the kinds of the items the project holds (repeats are fine)
     * @param  mixed  $publishedAt  the published mark of the project, or null
     */
    public static function derive(iterable $itemKinds, mixed $publishedAt = null): string
    {
        if ($publishedAt !== null && $publishedAt !== '') {
            return self::PUBLISHED;
        }
        $best = self::FIRST;
        foreach ($itemKinds as $kind) {
            $stage = self::stageOfKind((string) $kind);
            if ($stage !== null && self::rank($stage) > self::rank($best)) {
                $best = $stage;
            }
        }

        return $best;
    }
}
