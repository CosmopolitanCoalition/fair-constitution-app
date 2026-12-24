<?php

namespace App\Services\Admin\Code;

use App\Services\Assistant\SpokenTasks;
use App\Services\Assistant\Voice\CommandWords;
use App\Services\Assistant\VoiceCommands;
use App\Services\Flows\Spoken\SpokenWords;
use Illuminate\Support\Facades\DB;

/**
 * W-1111 - code changes by voice and by the assistant.
 *
 *   "change the code so that the task page shows the due day"   files a change request; the agent starts
 *   "ask the coding agent to make the timer page larger"        the same
 *   "how is my code change going"                               the state, and the last line the agent printed
 *   "show my code changes"                                      opens the code changes page
 *   "approve the code change"                                   opens the page and says that only the owner approves, there
 *
 * Only an owner or operator of the box files a request. Nothing here approves, joins, rolls back or
 * offers a change: those are acts of the owner on the page. The words of each command are the lists
 * code_ask, code_status, code_show and code_decide of the catalogue c_spoken.
 */
class SpokenCodeWork
{
    public const TOOL = 'cdw_change';

    public const PAGE = '/node/code';

    public function __construct(private readonly CodeWork $work, private readonly SpokenWords $words) {}

    /** The act the words ask for and the free words of it, or null when the words are not about a code change. */
    public static function parse(string $t): ?array
    {
        $lex = CommandWords::current();
        if ($lex->is('code_status', $t)) {
            return ['status', ''];
        }
        if ($lex->is('code_show', $t)) {
            return ['show', ''];
        }
        if ($lex->is('code_decide', $t)) {
            return ['decide', ''];
        }
        $ask = trim((string) $lex->name('code_ask', $t));

        return $ask === '' ? null : ['ask', $ask];
    }

    /** What to say back, or null when the words are not about a code change. $t is lower case with no punctuation. */
    public function handle(string $uid, string $t, ?string $raw = null): ?string
    {
        $act = self::parse($t);
        if ($act === null || ! $this->work->ready()) {
            return null;
        }
        switch ($act[0]) {
            case 'show':
                VoiceCommands::sendToScreen($uid, 'nav', self::PAGE);

                return $this->say($uid, $this->work->isOperator($uid) ? 'spoken_cdw_shown' : 'spoken_cdw_not_owner');
            case 'decide':
                // An approval is never spoken to the assistant. The owner reads the change and presses the button.
                VoiceCommands::sendToScreen($uid, 'nav', self::PAGE);

                return $this->say($uid, $this->work->isOperator($uid) ? 'spoken_cdw_decide' : 'spoken_cdw_not_owner');
            case 'status':
                return $this->status($uid);
            default:
                // The words as the person said them are the request: capital letters and marks are kept.
                return $this->file($uid, $raw !== null && trim($raw) !== '' ? trim($raw) : $act[1]);
        }
    }

    /** Files one change request for the coding agent and says its short name, or says why not. */
    public function file(string $uid, string $request): string
    {
        $res = $this->work->ask($uid, $request);
        if ($res['id'] === null) {
            return match ($res['refused']) {
                'not-owner' => $this->say($uid, 'spoken_cdw_not_owner'),
                'off' => $this->say($uid, 'spoken_cdw_off'),
                'no-agent' => $this->say($uid, 'spoken_cdw_no_agent'),
                'not-contained' => $this->say($uid, 'spoken_cdw_not_closed'),
                'too-many' => $this->say($uid, 'spoken_cdw_too_many'),
                default => $this->say($uid, 'spoken_cdw_not_ready'),
            };
        }

        return $this->say($uid, 'spoken_cdw_asked', ['ref' => self::spell((string) $res['ref'])]);
    }

    /**
     * The tool for the assistant. It reads the person's words. With "request" the words are the
     * change to make, whatever their form.
     *
     * @return array{text: string, data: array<string, mixed>}
     */
    public function tool(string $uid, array $args): array
    {
        $raw = trim((string) ($args['text'] ?? ''));
        $words = SpokenTasks::words($raw);
        $said = $words === '' ? null : $this->handle($uid, $words, $raw);
        if ($said === null && $this->work->ready()) {
            $request = trim((string) ($args['request'] ?? ''));
            $said = $request !== '' ? $this->file($uid, $request) : null;
        }
        $said ??= $this->work->ready() ? $this->status($uid) : $this->say($uid, 'spoken_cdw_not_ready');
        $c = $this->work->newestOf($uid);

        return ['text' => $said, 'data' => ['page' => self::PAGE, 'change' => $c ? ['ref' => (string) $c->ref, 'status' => (string) $c->status, 'task_id' => $c->task_id] : null]];
    }

    /** Where the newest change request of this person stands, and the last line its agent printed. */
    public function status(string $uid): string
    {
        if (! $this->work->isOperator($uid)) {
            return $this->say($uid, 'spoken_cdw_not_owner');
        }
        $c = $this->work->newestOf($uid);
        if (! $c) {
            return $this->say($uid, 'spoken_cdw_none');
        }
        $args = ['ref' => self::spell((string) $c->ref), 'summary' => (string) ($c->summary ?: $c->request)];
        $key = match ((string) $c->status) {
            'waiting' => 'spoken_cdw_st_waiting',
            'working', 'checking' => 'spoken_cdw_st_working',
            'ready' => 'spoken_cdw_st_ready',
            'conflict' => 'spoken_cdw_st_conflict',
            'queued', 'joining' => 'spoken_cdw_st_queued',
            'joined' => 'spoken_cdw_st_joined',
            'rolled_back', 'rolling_back' => 'spoken_cdw_st_rolled_back',
            'offered' => 'spoken_cdw_st_offered',
            'rejected', 'cancelled', 'declined' => 'spoken_cdw_st_rejected',
            default => 'spoken_cdw_st_failed',
        };
        $said = $this->say($uid, $key, $args);
        if (in_array($c->status, ['working', 'checking'], true)) {
            $lines = array_values(array_filter(array_map('trim', explode("\n", $this->work->progress((string) $c->id)['text'])), fn ($l) => $l !== '' && ! str_starts_with($l, '@@')));
            if ($lines !== []) {
                // What the agent printed is data. It is read out as the agent's words, cut short.
                $said .= ' '.$this->say($uid, 'spoken_cdw_last_line', ['line' => mb_substr((string) end($lines), 0, 200)]);
            }
        }

        return $said;
    }

    /** A short name said letter by letter: "c-1a2b3c" is "c 1 a 2 b 3 c". */
    private static function spell(string $ref): string
    {
        return implode(' ', str_split(str_replace('-', '', $ref)));
    }

    private function say(string $uid, string $key, array $args = []): string
    {
        $locale = rescue(fn () => DB::table('users')->where('id', $uid)->value('locale'), null, false);

        return $this->words->t(['catalogue' => SpokenWords::SHARED], $key, $args, is_string($locale) ? $locale : 'en');
    }
}
