<?php

namespace App\Services\Flows;

use App\Models\User;
use App\Services\Flows\Practice\PracticeCompletions;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF4: the launch cards of the guided flows. Everything comes from the flow files
 * (resources/flows/<id>.json): a new flow file shows on the Learn by doing page with no code change.
 *
 *   all(user)                      every flow a person may see, one card each (the Learn by doing page)
 *   forSurface(user, surface, subject)  the cards a page places: the flows whose `launch` names the surface
 *
 * A card: the flow's id, its title, what the person learns (`learn`), the minutes it takes
 * (`minutes`), its group (`group`), the launch label, whether the person finished its practice
 * (flow_completions), the subject to pass, and whether the person may do the act now.
 *
 * MAY ACT NOW. The card asks the flow's own first read: the first step with a read service that
 * comes before the flow's first act step (FlowActs::probe). The read answers `may_act` (a chamber
 * vote, a court case) or `open` (a ballot, a board), and why not. No gate is decided here: the
 * read is the same one the flow shows on its first screen, and the act itself is the engine's.
 * A flow with no read before its first act (add a task) may be done by any signed-in person.
 * A launch entry with `show: first` gives its card until the person finished the flow once.
 * Cheap: real reads only. No run row and no practice world are made for a card.
 *
 * Lane F29-W5: `open` is the person's run of the flow that is not finished (the card's subject, real
 * first, then practice): its mode, its step, the chapter key of that step and the address that opens
 * it again. The card shows "Continue: <chapter>". One read of flow_runs per list.
 */
final class FlowLaunch
{
    /** The line keys of a read that say why the act is not open now, in the order they win. */
    private const LINE_WHY = [
        'leg_floor_closed' => 'closed',
        'leg_floor_cast_already' => 'voted',
        'leg_floor_seat_speaker' => 'speaker',
        'leg_floor_seat_no' => 'no_seat',
        'court_seat_no' => 'no_seat',
    ];

    public const SUBJECT_KIND = '/^[a-z][a-z0-9_-]{0,39}$/';

    public function __construct(
        private readonly FlowRegistry $flows,
        private readonly FlowActs $acts,
    ) {}

    /**
     * Every flow a person may see. Reading is open to everyone; a role gates the act, never the card.
     *
     * @return list<array<string, mixed>>
     */
    public function all(?User $user): array
    {
        $done = $this->completions($user);
        $open = $this->openRuns($user);
        $out = [];
        foreach ($this->visible() as $def) {
            $out[] = $this->card($def, $user, null, '', $done, $open);
        }

        return $out;
    }

    /**
     * The cards of one place on a page. A launch entry with `subject` takes the page's subject of
     * that kind ("vote:<uuid>"); a launch entry with `show: may-act` shows only when the person may
     * do the act now (the Community home shows a ballot card only while a race is open to them).
     *
     * @return list<array<string, mixed>>
     */
    public function forSurface(?User $user, string $surface, string $subject = ''): array
    {
        $done = null;
        $open = null;
        $out = [];
        foreach ($this->visible() as $def) {
            foreach ((array) ($def['launch'] ?? []) as $launch) {
                if (! is_array($launch) || ($launch['surface'] ?? null) !== $surface) {
                    continue;
                }
                $done ??= $this->completions($user);
                $open ??= $this->openRuns($user);
                $sub = $this->subjectFor($launch, $subject);
                $card = $this->card($def, $user, $launch, $sub, $done, $open);
                if (($launch['show'] ?? 'always') === 'may-act' && ! $card['may_act']) {
                    break;
                }
                // Lane D1 (ruling first-live-room, 2026-12-19): a card with `show: first` is offered until
                // the person finished the guide once, in practice or for real. Then the page stands alone.
                if (($launch['show'] ?? 'always') === 'first' && (isset($done[$def['id']]) || $this->finishedReal($user, (string) $def['id']))) {
                    break;
                }
                $out[] = $card;
                break;
            }
        }

        return $out;
    }

    /** The Inertia prop of a page that places cards: the same list as GET /api/flows?surface=. */
    public static function forPage(?User $user, string $surface, string $subject = ''): array
    {
        return app(self::class)->forSurface($user, $surface, $subject);
    }

    /** The person finished a real run of the flow (flow_runs). */
    private function finishedReal(?User $user, string $flowId): bool
    {
        return $user !== null && FlowRuns::available() && DB::table(FlowRuns::TABLE)->where('user_id', (string) $user->getKey())
            ->where('flow_id', $flowId)->where('mode', 'real')->whereNotNull('finished_at')->exists();
    }

    /** @return list<array> the listed flows a person holds runs of (a flow with "listed": false has no card) */
    private function visible(): array
    {
        return array_values(array_filter($this->flows->all(), fn ($def) => ($def['listed'] ?? true) !== false
            && in_array('person', (array) ($def['holders'] ?? []), true)));
    }

    /** The page's subject when it is of the kind the launch entry takes, else none. */
    private function subjectFor(array $launch, string $subject): string
    {
        $kind = $launch['subject'] ?? null;
        if (! is_string($kind) || ! preg_match(FlowActs::SUBJECT, $subject, $m) || $m[1] !== $kind) {
            return '';
        }

        return $m[1].':'.strtolower($m[2]);
    }

    private function card(array $def, ?User $user, ?array $launch, string $subject, array $done, array $open = []): array
    {
        $id = (string) $def['id'];
        $modes = (array) ($def['modes'] ?? ['real']);
        $practiceOnly = ($launch['mode'] ?? null) === 'practice';
        [$may, $why] = $practiceOnly ? [false, null] : $this->mayAct($def, $user, $subject);
        $query = $subject !== '' ? '?subject='.rawurlencode($subject) : '';

        return [
            'id' => $id,
            'catalogue' => (string) $def['catalogue'],
            'title' => (string) $def['title'],
            'learn' => is_string($def['learn'] ?? null) ? $def['learn'] : null,
            'minutes' => is_int($def['minutes'] ?? null) ? $def['minutes'] : null,
            'group' => is_string($def['group'] ?? null) ? $def['group'] : 'everyone',
            'audience' => array_values((array) ($def['audience'] ?? [])),
            // Lane GF13: one of the guides most people start with (the file's `starter`).
            'starter' => ($def['starter'] ?? false) === true,
            'label' => is_string($launch['label'] ?? null) ? $launch['label'] : null,
            'real' => ! $practiceOnly && in_array('real', $modes, true),
            'may_act' => $may,
            'why' => $may ? null : $why,
            'subject' => $subject,
            'href' => '/flows/'.$id.$query,
            'practice' => in_array('practice', $modes, true),
            'practice_href' => '/flows/'.$id.'?mode=practice',
            'practice_done' => $done[$id] ?? null,
            'open' => $this->openOf($def, $open, $subject, ! $practiceOnly && in_array('real', $modes, true), in_array('practice', $modes, true), $query),
        ];
    }

    /**
     * The person's runs that are not finished, by "flow|mode|subject", the latest first.
     *
     * @return array<string, object>
     */
    private function openRuns(?User $user): array
    {
        if ($user === null || ! FlowRuns::available()) {
            return [];
        }
        $out = [];
        $rows = DB::table(FlowRuns::TABLE)->where('user_id', (string) $user->getKey())->whereNull('finished_at')->whereNotNull('at')
            ->orderByDesc('updated_at')->get(['flow_id', 'mode', 'subject_ref', 'at']);
        foreach ($rows as $r) {
            $out[$r->flow_id.'|'.$r->mode.'|'.(string) $r->subject_ref] ??= $r;
        }

        return $out;
    }

    /** The open run a card continues: the real run of the card's subject, else the practice run. */
    private function openOf(array $def, array $open, string $subject, bool $real, bool $practice, string $query): ?array
    {
        $id = (string) $def['id'];
        $row = null;
        $mode = null;
        if ($real && isset($open[$id.'|real|'.$subject])) {
            [$row, $mode] = [$open[$id.'|real|'.$subject], 'real'];
        } elseif ($practice && isset($open[$id.'|practice|'])) {
            [$row, $mode] = [$open[$id.'|practice|'], 'practice'];
        }
        if ($row === null) {
            return null;
        }
        $chapter = null;
        foreach ((array) ($def['steps'] ?? []) as $step) {
            if (is_array($step) && ($step['id'] ?? null) === $row->at) {
                $chapter = is_string($step['chapter'] ?? null) ? 'ch_'.$step['chapter'] : null;
                break;
            }
        }

        return [
            'mode' => $mode,
            'at' => (string) $row->at,
            'chapter' => $chapter,
            'href' => '/flows/'.$id.($mode === 'practice' ? '?mode=practice' : $query),
        ];
    }

    /**
     * Whether the person may do the flow's act now, and why not, from the flow's own first read.
     *
     * @return array{0: bool, 1: ?string}
     */
    public function mayAct(array $def, ?User $user, string $subject = ''): array
    {
        if ($user === null) {
            return [false, 'sign_in'];
        }
        if (! in_array('real', (array) ($def['modes'] ?? ['real']), true)) {
            return [false, 'practice_only'];
        }
        $svc = self::firstRead($def);
        if ($svc === null) {
            return [true, null];
        }
        $sub = preg_match(FlowActs::SUBJECT, $subject, $m) ? ['kind' => $m[1], 'id' => strtolower($m[2])] : [];
        try {
            $r = $this->acts->probe($svc, FlowHolder::person($user), ['subject' => $sub, 'answers' => []]);
        } catch (\Throwable $e) {
            report($e);

            return [false, 'error'];
        }
        $may = (bool) ($r['may_act'] ?? $r['open'] ?? (($r['status'] ?? null) === 'read'));
        if ($may) {
            return [true, null];
        }

        return [false, self::why($r)];
    }

    /** The read service of the first step that reads before the first act step, or null. */
    public static function firstRead(array $def): ?string
    {
        foreach ((array) ($def['steps'] ?? []) as $s) {
            if (($s['kind'] ?? null) === 'act') {
                return null;
            }
            $svc = $s['read']['service'] ?? null;
            if (is_string($svc) && isset(FlowActs::SERVICES[$svc]) && ! FlowActs::SERVICES[$svc]['writes']) {
                return $svc;
            }
        }

        return null;
    }

    /** Why a read says the act is not open: its own `why`, else the first line that says so. */
    private static function why(array $r): string
    {
        if (is_string($r['why'] ?? null) && $r['why'] !== '') {
            return $r['why'];
        }
        if (($r['found'] ?? true) === false) {
            return 'none';
        }
        $keys = array_map(fn ($l) => is_array($l) ? ($l['key'] ?? null) : null, (array) ($r['lines'] ?? []));
        foreach (self::LINE_WHY as $key => $why) {
            if (in_array($key, $keys, true)) {
                return $why;
            }
        }

        return 'not_now';
    }

    /**
     * The person's practice completions, by flow id. One query.
     *
     * @return array<string, array{passed: bool, right: int, of: int, finished_at: string}>
     */
    private function completions(?User $user): array
    {
        if ($user === null || ! PracticeCompletions::available()) {
            return [];
        }
        $out = [];
        foreach (DB::table(PracticeCompletions::TABLE)->where('user_id', (string) $user->getKey())->get() as $r) {
            $out[(string) $r->flow_id] = ['passed' => (bool) $r->passed, 'right' => (int) $r->right_count,
                'of' => (int) $r->question_count, 'finished_at' => (string) $r->finished_at];
        }

        return $out;
    }
}
