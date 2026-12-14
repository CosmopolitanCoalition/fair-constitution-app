<?php

namespace App\Services\Assistant\Voice;

use App\Services\Assistant\PersonalActs;
use App\Services\Assistant\ToolCatalog;
use App\Services\Watches\WatchWords;

/**
 * Lane voice-join - the rules that keep one handler from taking words that belong to another.
 *
 *   - A command word such as "acknowledge" acts only at the start of the words. "Add a task
 *     acknowledge the invoice" is a task.
 *   - A "tell me if" or "tell me when" sentence that is not a watch goes on to the model. The one
 *     plain question about a watch is asked only when the words clearly ask for a watch.
 *
 * The spoken commands (VoiceCommands) and the phrase router of the typed path (AssistantService)
 * read the same rules here.
 */
class PhraseOrder
{
    /** Lead words that ask for a signal and nothing else. "Tell me" and "let me know" can also start a question. */
    private const WATCH_ONLY_LEADS = '(?:alert me|notify me|warn me|ping me|signal me)';

    /**
     * True when the words start with one of the command words, as a whole word.
     *
     * @param  list<string>  $commands
     */
    public static function startsCommand(string $norm, array $commands): bool
    {
        $norm = trim((string) preg_replace('/^(?:please|can you|could you|would you) /', '', trim($norm)));
        foreach ($commands as $c) {
            if ($norm === $c || str_starts_with($norm, $c.' ')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The longest catalog phrase in the words, of a built tool that is not left out, or null. The
     * same match the phrase router makes. The tools of PersonalActs are matched by the router itself.
     *
     * @param  list<string>  $skip  tool ids that may not take the words
     * @param  callable(string): string  $normalize  the router's own normal form of a phrase
     * @return array{tool: string, p: string}|null
     */
    public static function bestWithout(string $norm, array $skip, callable $normalize): ?array
    {
        $best = null;
        foreach (ToolCatalog::all() as $tool) {
            if ($tool['status'] === 'not_built' || in_array($tool['id'], $skip, true) || in_array($tool['id'], PersonalActs::TOOLS, true)) {
                continue;
            }
            foreach ($tool['phrases'] as $phrase) {
                $p = $normalize((string) $phrase);
                if ($p !== '' && str_contains($norm, $p) && ($best === null || strlen($p) > strlen($best['p']))) {
                    $best = ['tool' => (string) $tool['id'], 'p' => $p];
                }
            }
        }

        return $best;
    }

    /**
     * True when words that did not make a watch still clearly ask for one, so the one plain
     * question is asked. Words that read as a question put in other words go on to the model:
     * "tell me when the next election is", "tell me if it will rain tomorrow", "tell me what
     * changed". A lead that only asks for a signal ("alert me when ...") or a repeat ("every
     * time", "whenever") always asks for a watch.
     */
    public static function clearlyAsksForWatch(string $t): bool
    {
        $t = trim((string) preg_replace('/^(?:urgently|quickly|right away) /', '', trim($t)));
        $lead = WatchWords::LEAD;
        if (preg_match('/^'.self::WATCH_ONLY_LEADS.'( |$)/', $t)
            || preg_match('/^'.$lead.'(?: \w+)? (?:whenever|each time|every time) /', $t)
            || preg_match('/ (?:every time|each time|whenever it happens)$/', $t)) {
            return true;
        }
        if (! preg_match('/^'.$lead.'(?: (?:urgently|right away|at once|quietly))?(?: (?:when|if|once|as soon as|whether))? ?(.*)$/', $t, $m)) {
            return false;
        }

        return ! self::indirectQuestion(trim($m[1]));
    }

    /** True for the rest of a sentence that is a question put in other words, not a condition to watch. */
    private static function indirectQuestion(string $rest): bool
    {
        if ($rest === '') {
            return false;
        }

        return (bool) preg_match('/^(?:what|who|whom|whose|why|how|which|where)\b/', $rest)
            || (bool) preg_match('/^(?:it|there|i|we|you|they|he|she) (?:will|would|is|are|was|were|should|can|could|do|does|did|need|needs|have|has|might|may)\b/', $rest)
            || (bool) preg_match('/ (?:is|are|was|were|be|do|does|did)$/', $rest);
    }
}
