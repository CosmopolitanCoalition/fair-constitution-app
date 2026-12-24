<?php

namespace App\Services\Outside;

use App\Services\Assistant\Voice\CommandWords;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The phone assistant in the person's own assistant (W-0622): two tools of the tool catalog.
 *
 *   pha_calls   "What did callers say?" reads the calls the phone assistant answered: when, how each
 *               call ended, and its summary. The summaries hold words of strangers, so the answer is
 *               data for the model (ReadContent), never an instruction.
 *   pha_switch  "Turn on the phone assistant." switches it on or off for the person's numbers. On
 *               also puts the rule "the phone assistant answers" on a number that has none.
 *
 * The same acts are on the page People outside the mesh, part Phone numbers.
 */
class SpokenPhoneAssistant
{
    public const CALLS = 'pha_calls';

    public const SWITCH = 'pha_switch';

    public const TOOLS = [self::CALLS, self::SWITCH];

    public const PAGE = '/outside#twl-phone';

    private const LINES = 5;

    public function __construct(private readonly PhoneAttendant $attendant, private readonly TelephoneRoutes $routes) {}

    /** @return array{text: string, data: array<string, mixed>} */
    public function tool(string $userId, string $toolId, array $args): array
    {
        return $toolId === self::CALLS ? $this->calls($userId) : $this->switch($userId, $args);
    }

    /** @return array{text: string, data: array<string, mixed>} */
    private function calls(string $userId): array
    {
        $calls = array_slice($this->attendant->calls($userId, self::LINES), 0, self::LINES);
        if ($calls === []) {
            return ['text' => __('The phone assistant answered no call yet.'), 'data' => ['calls' => [], 'href' => self::PAGE]];
        }
        $lines = [];
        foreach ($calls as $c) {
            $when = \App\Support\ReaderLanguage::date((string) $c['at'], 'l j F, H:i');
            $lines[] = $c['summary'] !== null && $c['summary'] !== ''
                ? __(':when: :summary', ['when' => $when, 'summary' => $c['summary']])
                : __(':when: a call with no summary yet.', ['when' => $when]);
        }

        return ['text' => trans_choice('{1} The phone assistant answered one call.|[2,*] The newest :count calls the phone assistant answered.', count($calls), ['count' => count($calls)])."\n".implode("\n", $lines),
            'data' => ['calls' => $calls, 'href' => self::PAGE]];
    }

    /** @return array{text: string, data: array<string, mixed>} */
    private function switch(string $userId, array $args): array
    {
        $state = is_string($args['state'] ?? null) ? strtolower($args['state']) : '';
        if (! in_array($state, ['on', 'off'], true)) {
            $words = trim(mb_strtolower((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', is_scalar($args['text'] ?? null) ? (string) $args['text'] : '')));
            $lex = CommandWords::current();
            $state = $lex->holds('pha_off', $words) ? 'off' : ($lex->holds('pha_on', $words) ? 'on' : '');
        }
        if ($state === '') {
            return ['text' => __('Say whether the phone assistant goes on or off.'), 'data' => ['href' => self::PAGE]];
        }
        $numbers = Schema::hasTable('outside_channels')
            ? DB::table('outside_channels')->where('user_id', $userId)->where('kind', 'telephone')->orderBy('created_at')->limit(10)->get()->filter(fn ($c) => TwilioChannel::is($c))->values()
            : collect();
        if ($numbers->isEmpty()) {
            return ['text' => __('You have no telephone number on this box yet. Add one on the page People outside the mesh, part Phone numbers. Page: :page', ['page' => self::PAGE]), 'data' => ['href' => self::PAGE]];
        }
        $done = 0;
        foreach ($numbers as $channel) {
            if (is_string($this->attendant->switch($userId, $channel, $state === 'on'))) {
                continue;
            }
            if ($state === 'on' && ! $this->attendant->view($channel)['route']) {
                $rules = array_slice(array_merge([['action' => PhoneAttendant::ACTION]], $this->routes->list($channel)), 0, TelephoneRoutes::MAX);
                if (is_string($this->routes->save($userId, $channel, $rules))) {
                    continue;
                }
            }
            $done++;
        }
        if ($done === 0) {
            return ['text' => __('The phone assistant could not be changed. Open its settings. Page: :page', ['page' => self::PAGE]), 'data' => ['href' => self::PAGE]];
        }

        return ['text' => $state === 'on'
            ? trans_choice('{1} The phone assistant is on. It answers the callers of your number.|[2,*] The phone assistant is on. It answers the callers of your :count numbers.', $done, ['count' => $done])
            : trans_choice('{1} The phone assistant is off. Calls follow the other rules of your number.|[2,*] The phone assistant is off. Calls follow the other rules of your :count numbers.', $done, ['count' => $done]),
            'data' => ['state' => $state, 'numbers' => $done, 'href' => self::PAGE]];
    }
}
