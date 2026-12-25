<?php

namespace App\Services\Assistant\Voice;

use App\Services\Assistant\PersonalActs;
use App\Services\Assistant\ToolCatalog;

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
    /**
     * True when the words start with one of the command words, as a whole word.
     *
     * @param  list<string>  $commands
     */
    public static function startsCommand(string $norm, array $commands): bool
    {
        $norm = CommandWords::current()->withoutLead('command_lead', trim($norm));
        foreach ($commands as $c) {
            if (\App\Services\Flows\Spoken\SpokenScript::starts($norm, $c)) {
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
        $lex = CommandWords::current();
        $t = $lex->withoutLead('watch_hurry', trim($t));
        // "Tell me" and "let me know" can also start a question. The words of watch_lead_only ask for a signal and nothing else.
        if ($lex->starts('watch_lead_only', $t) || \App\Services\Watches\WatchWords::everyTime($t) || $lex->withoutTail('watch_every_end', $t) !== $t) {
            return true;
        }
        $rest = $lex->after('watch_lead', $t)['rest'] ?? null;
        if ($rest === null) {
            return false;
        }
        $rest = $lex->after('watch_loud_words', $rest)['rest'] ?? $rest;

        return ! self::indirectQuestion($lex->after('watch_when_words', $rest)['rest'] ?? $rest);
    }

    /** True for the rest of a sentence that is a question put in other words, not a condition to watch. */
    private static function indirectQuestion(string $rest): bool
    {
        if ($rest === '') {
            return false;
        }

        $lex = CommandWords::current();

        return $lex->starts('question_words', $rest) || $lex->starts('question_subject', $rest) || $lex->withoutTail('question_ends', $rest) !== $rest;
    }
}
