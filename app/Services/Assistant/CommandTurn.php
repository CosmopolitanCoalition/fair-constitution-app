<?php

namespace App\Services\Assistant;

use App\Services\Assistant\Locked\LockedAnswers;
use Illuminate\Support\Facades\DB;

/**
 * Lane wj-typed-acts: the one owner of the fixed commands of a turn, typed or spoken.
 *
 * The commands are the steps of VoiceCommands, in the order VoiceCommands::first() gives them
 * (tasks, timers, watches, routines, texts, the screen, the player, the devices and the others).
 * The spoken turn (VoiceAssistantApiController) and the typed turn (AssistantService, for the
 * drawer, the Talk page and a typed turn another box of the person relays) both call run(). No
 * other class keeps a list of the commands.
 *
 * The spoken-only steps stay with the voice loop and are not run here: the yes or no inside the
 * approval window, words without the wake word, the dictation modes and a spoken approve or reject.
 *
 * A command acts as the person on their own rows and passes the same permission check as the tool
 * of its kind. Its answer passes the locked-item seal. A command that made a record leaves it in
 * TurnResult, so the answer carries the confirmation card.
 */
class CommandTurn
{
    /** The catalog tool of each command step that has one. A typed answer names it as its tool. */
    public const TOOLS = ['tasks' => 'tasks', 'timers' => \App\Services\Timers\SpokenTimers::TOOL, 'watches' => \App\Services\Watches\SpokenWatches::TOOL,
        // Work row W-1111: a change of the code of this box, asked in words.
        'code' => \App\Services\Admin\Code\SpokenCodeWork::TOOL,
        // W-1113: open, list, make and mark the named assistants.
        'assistants' => Sessions\SpokenAssistants::TOOL];

    /**
     * Lane wl-assistant-faults: the steps a typed turn runs. They make or change the person's own records (tasks, timers,
     * watches), step through the person's own live workout, and work the player and the volume. Page words, home device words and screen words of a typed turn stay with their tools (show_page,
     * pac_device and the others), which give the typed answer, the drawer link and the approval card.
     */
    // Work row W-0629: "done", "next" and "pause" typed in the drawer act on the person's own live workout. With no live
    // workout the step passes and the words go on as before.
    // Work row W-0568: "change my mail draft to ..." and "delete my mail draft" change the person's own draft, after a yes.
    // Work row W-1111: "change the code so that ..." typed in the drawer files the change request, as the spoken words do.
    // W-1113: "open the writer assistant" typed in the drawer answers with the link to it.
    // 2026-12-30: "play Kind of Blue" typed in the drawer plays the title on the screen, also on a box with no model.
    // The same day: "pause", "next song", "volume up" and "what time is it", typed, do what the same words do when they are said.
    public const TYPED_STEPS = ['workout', 'drafts', 'watches', 'timers', 'tasks', 'code', 'assistants', 'clock', 'player', 'devices', 'sound'];

    /**
     * Runs the commands on the words. Null when no command knows them: the turn then goes on to a brain.
     * said is the sealed answer ('' means done, nothing to say). open is a web address the room display
     * opens. by is the name of the step that answered, tool its catalog tool, result the record it made.
     *
     * @return array{said: string, open: ?string, by: ?string, tool: ?string, result: ?array<string, mixed>, page: ?array{title: string, link: string}}|null
     */
    public function run(string $userId, string $words, ?string $tz, ?array $only = null): ?array
    {
        $commands = app(VoiceCommands::class);
        $made = app(TurnResult::class);
        $before = $made->last();
        $said = $commands->handle($userId, $words, $tz, $only);
        if ($said === null) {
            return null;
        }
        $result = $made->last() !== $before ? $made->last() : null;

        return ['said' => self::seal($userId, $said), 'open' => $commands->open, 'by' => $commands->by,
            'tool' => self::TOOLS[(string) $commands->by] ?? null, 'result' => $result, 'page' => $commands->page];
    }

    /**
     * A typed turn: the commands, answered in the shape of a typed reply. Null when no command knows the words.
     * The time zone is the person's own. A refused command says so and names the page where the person can do it.
     *
     * @return array<string, mixed>|null
     */
    public function typed(string $userId, string $words): ?array
    {
        $tz = rescue(fn () => DB::table('users')->where('id', $userId)->value('timezone'), null, false);
        $done = $this->run($userId, $words, is_string($tz) && $tz !== '' ? $tz : null, self::TYPED_STEPS);
        if ($done === null) {
            return null;
        }
        // The mode is "command", as for a spoken command: the rules did act, so no other connection is offered (BrainSwitch::cannot).
        $out = ['text' => $done['said'] !== '' ? $done['said'] : __('Done.'), 'mode' => 'command', 'tool' => $done['tool'], 'denied' => null];
        if ($done['open'] !== null) {
            $out['open'] = $done['open'];
        }
        if ($done['result'] !== null) {
            $out['result'] = $done['result'];
        }
        if ($done['page'] !== null) {
            $out['page'] = $done['page'];
        }
        // The permission check of the command's tool refused it: the answer is the refusal, with the page where the person can do it.
        if ($done['tool'] !== null && $done['result'] === null) {
            $d = app(AssistantAccess::class)->decide($userId, $done['tool']);
            if (! $d['allowed']) {
                $out['denied'] = (string) $d['reason'];
                if (($page = ActionPages::forTool($done['tool'])) !== null) {
                    $out['text'] = trim($out['text'].' '.ActionPages::sentence($done['tool']));
                    $out['page'] = $page;
                }
            }
        }

        return $out;
    }

    /** The last check of an answer that no model made: it never names a locked item. */
    public static function seal(string $userId, string $text): string
    {
        return (string) rescue(fn () => app(LockedAnswers::class)->seal($userId, ['text' => $text])['text'], __(LockedAnswers::CLOSED), false);
    }
}
