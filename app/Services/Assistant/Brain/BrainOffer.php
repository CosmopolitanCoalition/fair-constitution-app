<?php

namespace App\Services\Assistant\Brain;

use App\Services\Assistant\Approvals;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\TurnRedactor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane brain-voices (W-0732) - the offer to ask another of the person's connections.
 *
 * When the brain of a switched conversation cannot do a request, the assistant never switches on
 * its own. It says "I can ask <name>. Shall I?", and says so when the person marked that connection
 * as paid. The offer is an approval request of the existing approval path: the card on the screen,
 * a spoken yes inside the approval window, or "approve". Only after the yes is the request sent to
 * the other connection. The conversation keeps its brain: the yes answers this one request.
 */
class BrainOffer
{
    /** The tool name the approval request carries. It is not a catalog tool: AssistantService::runApproved hands it here. */
    public const TOOL = 'bvc_ask_brain';

    public function __construct(private readonly BrainRoster $roster) {}

    /**
     * Files the offer and returns the answer that asks. Null when the person has no other connection to offer.
     *
     * @param  array<string, mixed>  $reply  what the brain in use answered
     * @return array<string, mixed>|null
     */
    public function offer(string $userId, string $fromKey, string $message, array $reply): ?array
    {
        $brains = $this->roster->keyed($userId);
        $target = null;
        foreach ($brains as $key => $b) {
            if ($key !== $fromKey && $b['switchable'] && $key !== BrainRoster::RULES) {
                $target = $b;
                break;
            }
        }
        if ($target === null || trim($message) === '') {
            return null;
        }
        $args = ['brain' => $target['key'], 'message' => mb_substr(TurnRedactor::text(trim($message)), 0, 2000)];
        $paid = $target['paid'] ? ' '.__('It is a paid connection.') : '';
        // The same offer asked twice is filed once.
        $a = DB::table('assistant_approvals')->where('user_id', $userId)->where('status', 'pending')->where('expires_at', '>', now())
            ->where('tool', self::TOOL)->where('tool_args', json_encode($args))->orderBy('created_at')->first();
        if (! $a) {
            $a = app(Approvals::class)->create($userId, ['kind' => 'tool', 'title' => mb_substr(__('Ask :name', ['name' => $target['name']]), 0, 200),
                'detail' => trim(__('Your request: :message', ['message' => mb_substr($args['message'], 0, 300)]).$paid), 'risk' => 'normal']);
            DB::table('assistant_approvals')->where('id', $a->id)->update(['tool' => self::TOOL, 'tool_args' => json_encode($args)]);
        }
        $fromName = (string) ($brains[$fromKey]['name'] ?? __('This brain'));
        $why = match ((string) ($reply['mode'] ?? '')) {
            'error' => __(':from_name did not answer.', ['from_name' => Str::ucfirst($fromName)]).' ',
            'limit' => trim((string) ($reply['text'] ?? '')).' ',
            default => __(':from_name cannot do that.', ['from_name' => Str::ucfirst($fromName)]).' ',
        };

        return [
            'text' => $why.__('I can ask :name.', ['name' => $target['name']]).$paid.' '.__('Shall I?'),
            'mode' => 'offer', 'tool' => null, 'denied' => 'approval-pending',
            'approval' => ['id' => (string) $a->id, 'title' => (string) $a->title, 'detail' => $a->detail, 'risk' => (string) $a->risk, 'expires_at' => (string) $a->expires_at],
        ];
    }

    /**
     * Runs an approved offer, once. AssistantService::runApproved has claimed the request. The other
     * connection answers the one request now, and its answer is recorded on the request.
     */
    public function approved(string $approvalId): string
    {
        $a = DB::table('assistant_approvals')->where('id', $approvalId)->first();
        if (! $a) {
            return __('That request is no longer there.');
        }
        $userId = (string) $a->user_id;
        $args = json_decode((string) $a->tool_args, true) ?: [];
        $key = (string) ($args['brain'] ?? '');
        $message = trim((string) ($args['message'] ?? ''));
        $brain = $this->roster->keyed($userId)[$key] ?? null;
        if ($brain === null || ! $brain['switchable'] || $message === '') {
            $text = __('That connection is not there any more. Nothing was sent.');
        } else {
            // No offer is made from inside this answer, so a yes never leads to a third connection.
            $r = app(AssistantService::class)->reply($userId, $message, [], ['brain' => BrainRoster::choiceFor($key), 'bvc_no_offer' => true]);
            $text = trim((string) ($r['text'] ?? '')) ?: __('Done.');
        }
        DB::table('assistant_approvals')->where('id', $approvalId)->update(['result' => mb_substr($text, 0, 4000), 'updated_at' => now()]);

        return $text;
    }
}
