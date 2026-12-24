<?php

namespace App\Services\Flows\Spoken;

use App\Models\User;
use App\Services\Assistant\Approvals;
use App\Services\Integrations\ConnectGuideDesk;
use App\Services\Flows\FlowRegistry;
use Illuminate\Support\Facades\Schema;

/**
 * Work row W-0867: the guided flows from the typed assistant chat (the drawer and the Talk page).
 *
 * The typed turn uses the one spoken runner (SpokenFlows) and its words. Nothing decides here:
 *   - typed words that name a guide start it ("show me how to sign a petition" opens the practice,
 *     "start the hearing guide" the real run). The answer carries `open`, the flow page, so the
 *     person's screen shows the guide at once;
 *   - while a guide runs, each typed answer goes to the runner with the closed token of the turn
 *     before (`guide`). The answer says the next step;
 *   - a real act is read back and its confirmation card goes with the answer (`approval`), so the
 *     drawer shows the card. The act is filed only when the person approves the card on the screen
 *     (decided_via screen); the next turn files it through FlowActs. A typed "yes" is not a spoken
 *     yes: it files nothing, and the answer points to the card;
 *   - a guide that holds a secret ballot (an act step with `sealed`) never runs in the chat, because
 *     the chat keeps its lines. Its page opens instead. Work row W-0962: with the person's own ballot
 *     page in front, the words of a ballot act on that page (Assistant\Voice\BallotPageVoice): the
 *     answer names no choice and the conversation keeps none.
 *
 * Words that are not for a guide return null: the turn goes on to the assistant.
 */
final class TypedGuides
{
    /** The tool name a typed guide answer carries. */
    public const TOOL = 'flw_guide';

    public function __construct(private readonly SpokenFlows $spoken, private readonly FlowRegistry $flows, private readonly SpokenWords $words) {}

    /** A shared line of the guides (catalogue c_flow), in the person's language. */
    private function say(string $key): string
    {
        return $this->words->t(['catalogue' => SpokenWords::SHARED], $key);
    }

    /**
     * One typed turn. Null when the words are not for a guide and no guide runs.
     *
     * @return array<string, mixed>|null
     */
    public function turn(User $user, string $message, ?string $guide = null, ?array $screen = null, bool $spoken = false): ?array
    {
        $uid = (string) $user->getKey();
        // Work row W-0962: with the person's own ballot page in front, the words of a ballot act on that page.
        if ($screen !== null && ($onPage = app(\App\Services\Assistant\Voice\BallotPageVoice::class)->turn($user, $message, $guide, $screen, $spoken)) !== null) {
            return $onPage;
        }
        $before = SpokenCarry::open($uid, $guide);
        // A typed yes to the read-back of a real act files nothing: the card on the screen is the yes.
        if (is_array($before) && ($before['mode'] ?? null) === 'real' && is_array($before['card'] ?? null)
            && SpokenAnswers::actYes($message)) {
            $card = $this->approval($uid, (string) ($before['card']['id'] ?? ''));

            return array_merge($this->reply($this->say($card !== null ? 'typed_use_card' : 'typed_use_page'), $guide, $before, null),
                $card !== null ? ['denied' => 'approval-pending', 'approval' => $card] : ['page' => $this->page($before)]);
        }

        // Lane guide-core: "connect my Facebook page" opens the guide of that service. An open guide keeps the words.
        if ($before === null && ($connect = app(ConnectGuideDesk::class)->spoken($uid, $message)) !== null) {
            return ['text' => $connect['text'], 'mode' => 'command', 'tool' => self::TOOL, 'denied' => null, 'guide' => null]
                + ($connect['href'] === null ? [] : ['open' => $connect['href'], 'page' => ['title' => $this->say('typed_open_guide'), 'link' => $connect['href']]]);
        }

        $out = $this->spoken->turn($user, $message, $guide);
        if (($out['mode'] ?? 'pass') === 'pass') {
            return null;
        }
        $after = SpokenCarry::open($uid, is_string($out['carry'] ?? null) ? $out['carry'] : null);
        $flowId = is_string($out['flow'] ?? null) ? $out['flow'] : (is_string($after['flow'] ?? null) ? $after['flow'] : null);
        $def = $flowId !== null ? $this->flows->get($flowId) : null;
        $mode = (string) ($after['mode'] ?? ($before['mode'] ?? 'practice'));

        // A secret ballot never runs in the chat: its page opens.
        if ($def !== null && (self::sealed($def) || ! empty($out['sealed']) || ! empty($out['private']))) {
            $href = self::href($flowId, $mode);

            return ['text' => $this->say('typed_ballot_page'),
                'mode' => 'command', 'tool' => self::TOOL, 'denied' => null, 'guide' => null, 'open' => $href,
                'page' => ['title' => $this->say('typed_open_guide'), 'link' => $href]];
        }

        $reply = $this->reply((string) ($out['speech'] ?? ''), is_string($out['carry'] ?? null) ? $out['carry'] : null, $after, $out);
        // The guide starts now: the person's screen opens it.
        if ($before === null && $after !== null && $flowId !== null && isset($after['run'])) {
            $reply['open'] = self::href($flowId, $mode);
        }
        // A real act read back with its card: the drawer shows the card.
        if (is_array($after) && ($after['mode'] ?? null) === 'real' && is_array($after['card'] ?? null)
            && ($card = $this->approval($uid, (string) ($after['card']['id'] ?? ''))) !== null) {
            $reply['denied'] = 'approval-pending';
            $reply['approval'] = $card;
        }

        return $reply;
    }

    /** The flow page of a guide in the mode of its run. */
    public static function href(string $flowId, string $mode): string
    {
        return '/flows/'.$flowId.($mode === 'practice' ? '?mode=practice' : '');
    }

    /** True for a flow with an act step that holds a secret value (a ballot's order or choice). */
    public static function sealed(array $def): bool
    {
        foreach ((array) ($def['steps'] ?? []) as $step) {
            if (! empty($step['act']['sealed'])) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private function reply(string $text, ?string $guide, ?array $state, ?array $out): array
    {
        return [
            'text' => $text,
            // The mode is "command": the rules answered, so no other connection is offered (BrainSwitch::cannot).
            'mode' => 'command', 'tool' => self::TOOL, 'denied' => null,
            // The closed token of the next turn. The conversation record never keeps it.
            'guide' => $guide,
            'flow' => is_array($state) ? ($state['flow'] ?? null) : ($out['flow'] ?? null),
            'step' => $out['step'] ?? (is_array($state) ? ($state['step'] ?? null) : null),
            'finished' => (bool) ($out['finished'] ?? false),
        ];
    }

    /** The page of the guide a state names. */
    private function page(array $state): array
    {
        return ['title' => $this->say('typed_open_guide'), 'link' => self::href((string) ($state['flow'] ?? ''), (string) ($state['mode'] ?? 'real'))];
    }

    /** The pending card of the person, in the shape the drawer shows. */
    private function approval(string $uid, string $id): ?array
    {
        if ($id === '' || ! rescue(fn () => Schema::hasTable('assistant_approvals'), false, false)) {
            return null;
        }
        $a = app(Approvals::class)->find($uid, $id);
        if ($a === null || $a->status !== 'pending') {
            return null;
        }

        return ['id' => (string) $a->id, 'title' => (string) $a->title, 'detail' => $a->detail !== null ? (string) $a->detail : null,
            'risk' => (string) ($a->risk ?? 'high'), 'expires_at' => \Carbon\CarbonImmutable::parse($a->expires_at)->toIso8601String()];
    }
}
