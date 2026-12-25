<?php

namespace App\Services\Payments\Outside;

use App\Models\User;
use App\Services\Assistant\Community\PersonPlaces;
use App\Services\Credentials\AssetOwners;
use App\Services\Flows\Spoken\SpokenScript;
use App\Support\SpokenTime;
use Illuminate\Support\Carbon;

/**
 * Work row W-1117: "What is my bank balance?" and "What are my last bank transactions?".
 *
 * It says what the box read before. It calls no bank, changes nothing, and there is no tool that acts on
 * an outside account. The person hears the accounts of the owners they may see on the page, and of no
 * other: their own accounts, or the ones of the household or the organization the words name.
 */
class SpokenOutsideMoney
{
    public const TOOL = 'omy_read';

    /** The most accounts and the most transactions one answer names. */
    private const ACCOUNTS = 8;

    private const LINES = 5;

    public function __construct(private readonly OutsideMoney $money, private readonly AssetOwners $owners, private readonly PersonPlaces $places) {}

    /**
     * @param  array<string, mixed>  $args  text: the words of the person
     * @return array{text: string, data: array<string, mixed>}
     */
    public function tool(string $userId, array $args): array
    {
        $by = User::query()->find($userId);
        $words = self::plain((string) ($args['text'] ?? ''));
        $holders = $by === null ? [] : $this->owners->managed($by, AssetOwners::TYPES, 'spending');
        $named = array_values(array_filter($holders, fn ($h) => $h['type'] !== 'user' && mb_strlen($n = trim(self::plain((string) $h['label']))) >= 3 && SpokenScript::holds($words, $n)));
        $h = $named[0] ?? ['type' => 'user', 'id' => $userId, 'label' => ''];
        $view = $by === null ? null : $this->money->view($by, $h['type'], (string) $h['id'], null, self::LINES);
        $page = OutsideMoney::PAGE.($h['type'] === 'user' ? '' : '?'.http_build_query(['owner_type' => $h['type'], 'owner_id' => $h['id']]));
        $end = "\n".__('Page: :page', ['page' => $page]);
        if ($view === null || $view['accounts'] === []) {
            return ['text' => (($view['connections'] ?? []) === []
                ? __('No bank and no exchange is connected, so there is no balance to read.')
                : __('The box has read no account yet. The page says what to do next.')).$end, 'data' => ['accounts' => [], 'href' => $page]];
        }
        $lines = [];
        foreach (array_slice($view['accounts'], 0, self::ACCOUNTS) as $a) {
            $lines[] = '- '.__(':account: :amount :code', ['account' => $a['place'] !== null && $a['place'] !== $a['name'] ? $a['place'].', '.$a['name'] : $a['name'], 'amount' => $a['amount'], 'code' => $a['currency']]).'.';
        }
        if (count($view['accounts']) > self::ACCOUNTS) {
            $lines[] = __('And more on the page.');
        }
        $zone = $this->places->zone($userId);
        $oldest = min(array_column($view['accounts'], 'read_at'));
        $text = ($h['type'] === 'user' ? __('Your outside accounts:') : __('The outside accounts of :name:', ['name' => $h['label']]))."\n".implode("\n", $lines)
            ."\n".__('Read on :when.', ['when' => PersonPlaces::when(Carbon::parse($oldest), $zone) ?? $oldest]);
        if ($view['transactions'] !== []) {
            $text .= "\n".__('Last transactions:')."\n".implode("\n", array_map(fn ($t) => '- '.__(':when: :amount :code, :text', [
                'when' => SpokenTime::date(Carbon::parse($t['at'])->setTimezone($zone), 'D j M'), 'amount' => $t['amount'], 'code' => $t['currency'],
                'text' => ($t['text'] ?? '') !== '' ? Amount::line($t['text'], 60) : $t['account'],
            ]).'.', $view['transactions']));
        }
        if (array_filter($view['connections'], fn ($c) => $c['problem'] !== null) !== []) {
            $text .= "\n".__('One connection has a problem. The page says what to do next.');
        }

        return ['text' => $text.$end, 'data' => [
            'accounts' => array_map(fn ($a) => array_intersect_key($a, array_flip(['name', 'place', 'amount', 'currency', 'read_at'])), array_slice($view['accounts'], 0, self::ACCOUNTS)),
            'transactions' => array_map(fn ($t) => array_intersect_key($t, array_flip(['account', 'amount', 'currency', 'at', 'text', 'pending'])), $view['transactions']), 'href' => $page,
        ]];
    }

    private static function plain(string $text): string
    {
        return ' '.mb_strtolower(trim((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $text))).' ';
    }
}
