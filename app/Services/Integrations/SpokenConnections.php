<?php

namespace App\Services\Integrations;

use App\Models\User;
use App\Services\Assistant\Voice\CommandWords;
use App\Support\ReaderLanguage;
use Illuminate\Support\Carbon;

/**
 * Work row W-1108. The same acts as the list of connections on a page, by words: spoken in a room or
 * typed to the assistant, and as the tool cnl_connections of the assistant.
 *
 *   "what is connected"                       the list in one answer
 *   "remind me tomorrow to connect Telegram"  later, with the reminder (tonight, tomorrow, the weekend, next week)
 *   "do not offer Telegram again"             no
 *   "offer Telegram again"                    the answer is taken back
 *
 * "Connect Telegram" opens the guide and is the older command (ConnectGuideDesk::spoken). The words
 * stand in the lists connections_* of c_spoken (CommandWords). They act for the person's own
 * connections; a household or an organization is chosen on the page.
 */
final class SpokenConnections
{
    public const ACTIONS = ['list', 'later', 'no', 'again'];

    public function __construct(private readonly ConnectionList $list, private readonly ConnectionChoices $choices) {}

    /** The answer to spoken or typed words, or null when the words are for something else. */
    public function handle(string $userId, string $words): ?string
    {
        $lex = CommandWords::current();
        $t = $lex->withoutTail('connect_tail', $lex->withoutLead('connect_lead', ConnectGuides::plain($words), true));
        if ($lex->is('connections_list', $t)) {
            return $this->run($userId, 'list');
        }
        $m = $lex->match('connections_later', $t, ['day' => 'connections_days']);
        if ($m !== null && ($service = self::named((string) ($m['name'] ?? ''))) !== null
            && ($when = $lex->value('connections_days', trim((string) ($m['day'] ?? '')))) !== null) {
            return $this->run($userId, 'later', $service, $when);
        }
        foreach (['again' => 'connections_again', 'no' => 'connections_no'] as $action => $list) {
            if (($name = $lex->name($list, $t)) !== null && ($service = self::named($name)) !== null) {
                // "Show my phone again" takes an answer back only when there is one. Else the words are for something else.
                if ($action === 'again' && ! $this->choices->answered($userId, 'user', $userId, $service)) {
                    continue;
                }
                return $this->run($userId, $action, $service);
            }
        }

        return null;
    }

    /**
     * The tool of the assistant. It takes the person's own words ("text"), or the parts: "action" (ACTIONS),
     * "service" (the id or the name of a connection) and "when" (ConnectionChoices::WHENS, with "date" as
     * YYYY-MM-DD for the word "date").
     *
     * @param  array<string, mixed>  $args
     * @return array{text: string, data: array<string, mixed>}
     */
    public function tool(string $userId, array $args): array
    {
        // The person's own words, as the tool receives them from the assistant. Words that ask nothing of the list give the list.
        if (is_string($args['text'] ?? null) && ! isset($args['action'])) {
            return ['text' => $this->handle($userId, $args['text']) ?? $this->run($userId, 'list'), 'data' => []];
        }
        $action = in_array($args['action'] ?? 'list', self::ACTIONS, true) ? (string) ($args['action'] ?? 'list') : 'list';
        $service = $action === 'list' ? null : self::named((string) ($args['service'] ?? ''));
        if ($action !== 'list' && $service === null) {
            return ['text' => __('Tell me which connection you mean. Say what is connected to hear the list.'), 'data' => []];
        }

        return ['text' => $this->run($userId, $action, $service, (string) ($args['when'] ?? 'tomorrow'), isset($args['date']) ? (string) $args['date'] : null),
            'data' => ['action' => $action, 'service' => $service]];
    }

    /** The connection a person names: its id, its name on the page, or a spoken name of the list connect_services. */
    public static function named(string $words): ?string
    {
        $norm = ConnectGuides::plain($words);
        if ($norm === '') {
            return null;
        }
        foreach (ConnectionList::all() as $c) {
            if ($c['id'] === trim($words) || ConnectGuides::plain($c['name']) === $norm) {
                return $c['id'];
            }
        }
        $id = CommandWords::current()->value('connect_services', $norm) ?? CommandWords::for('en')->value('connect_services', $norm);

        return $id !== null && ConnectionList::find($id) !== null ? $id : null;
    }

    private function run(string $userId, string $action, ?string $service = null, string $when = 'tomorrow', ?string $date = null): string
    {
        $by = User::query()->find($userId);
        if ($by === null) {
            return __('I cannot find your account.');
        }
        if ($action === 'list') {
            return $this->said($by);
        }
        if (! $this->list->may($by, (string) $service, 'user', $userId)) {
            return __(':name is connected for an organization, or by the owner of this box. Open Connections to offer in Settings.', ['name' => ConnectionList::nameOf((string) $service)]);
        }

        return match ($action) {
            'later' => $this->choices->later($by, 'user', $userId, (string) $service, $when, $date)['message'],
            'no' => $this->choices->no($by, 'user', $userId, (string) $service)['message'],
            default => $this->choices->clear($by, 'user', $userId, (string) $service)['message'],
        };
    }

    /** The list of the person in one answer: what is connected, put off and refused, and how many wait. */
    private function said(User $by): string
    {
        $list = $this->list->offered($by, 'user', (string) $by->id);
        $items = array_merge(...array_column($list['groups'] ?? [], 'items'), ...[[]]);
        $names = fn (string $state) => array_column(array_filter($items, fn ($i) => $i['state'] === $state), 'name');
        $lines = [];
        $lines[] = ($on = $names('connected')) === [] ? __('Nothing is connected yet.') : __('Connected: :names.', ['names' => ReaderLanguage::list(array_slice($on, 0, 12))]);
        $later = array_filter($items, fn ($i) => $i['state'] === 'later');
        if ($later !== []) {
            $lines[] = __('Put off: :names.', ['names' => ReaderLanguage::list(array_map(fn ($i) => $i['remind_at'] === null ? $i['name']
                : __(':name until :day', ['name' => $i['name'], 'day' => Carbon::parse($i['remind_at'])->setTimezone((string) ($by->timezone ?: 'UTC'))->locale(app()->getLocale())->isoFormat('dddd D MMMM')]), array_slice($later, 0, 12)))]);
        }
        if (($no = $names('no')) !== []) {
            $lines[] = __('Not wanted: :names.', ['names' => ReaderLanguage::list(array_slice($no, 0, 12))]);
        }
        $open = (int) ($list['counts']['open'] ?? 0);
        if ($open > 0) {
            $lines[] = trans_choice('{1} One more connection waits for your answer.|[2,*] :count more connections wait for your answer.', $open, ['count' => $open]);
        }
        $lines[] = __('The whole list is in Settings, under Connections to offer.');

        return implode(' ', $lines);
    }
}
