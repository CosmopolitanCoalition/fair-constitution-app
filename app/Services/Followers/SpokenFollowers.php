<?php

namespace App\Services\Followers;

use App\Models\User;
use App\Services\Assistant\Voice\CommandWords;
use App\Services\Integrations\Integrations;
use App\Services\Organizations\OrgAccounts;
use App\Services\Organizations\OrgAssets;
use Illuminate\Support\Facades\DB;

/**
 * Lane follower-counts: "How many followers do we have?" and "How many people follow us on Instagram?".
 *
 * "I" and "my" mean the person's own connections. Everything else means the organizations the person
 * belongs to, or the one that is named; with no number there, the person's own connections. It only
 * reads the kept numbers and calls no outside service.
 */
class SpokenFollowers
{
    public const TOOL = 'flc_followers';

    public const PAGE = '/connections/services';

    private const MOST_ORGANIZATIONS = 10;

    private const LINES = 12;

    private ?User $person = null;

    public function __construct(private readonly FollowerCounts $counts, private readonly OrgAssets $orgs, private readonly OrgAccounts $accounts) {}

    /** @return array{text: string, data: array<string, mixed>} */
    public function tool(string $userId, array $args): array
    {
        $words = ' '.mb_strtolower(trim((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', (string) ($args['text'] ?? '')))).' ';
        $service = $this->service($words);
        $lex = CommandWords::current();
        $mine = $lex->holds('followers_me', trim($words)) && ! $lex->holds('followers_us', trim($words));

        $people = $mine ? [] : $this->organizations($userId, $words);
        $owners = $people;
        if ($mine || $people === []) {
            $owners[] = ['type' => 'user', 'id' => $userId, 'name' => null];
        }
        $this->person = User::query()->find($userId);
        $found = $this->collect($owners, $service);
        if ($found === [] && ! $mine) {
            $found = $this->collect([['type' => 'user', 'id' => $userId, 'name' => null]], $service);
        }
        if ($found === []) {
            return ['text' => $service === null
                ? __('No account that counts followers is connected yet. Connect one on the page Connected services. Page: :page', ['page' => self::PAGE])
                : __('No :service account is connected, so there is no number.', ['service' => $this->nameOf($service)]), 'data' => ['accounts' => [], 'href' => self::PAGE]];
        }

        $total = 0;
        $with = 0;
        $lines = [];
        foreach ($found as $f) {
            $lines[] = '- '.$this->line($f);
            if ($f['count'] !== null) {
                $total += $f['count'];
                $with++;
            }
        }
        $lines = count($lines) > self::LINES ? [...array_slice($lines, 0, self::LINES), __('And more on the page.')] : $lines;
        $href = $found[0]['href'];
        $head = $with > 1 ? trans_choice('{1} In total :n over :accounts account. One person can follow more than one account.|[2,*] In total :n over :accounts accounts. One person can follow more than one account.', (int) $with, ['n' => \App\Support\ReaderLanguage::number($total), 'accounts' => $with])."\n" : '';

        return ['text' => $head.implode("\n", $lines)."\n".__('Page: :page', ['page' => $href]), 'data' => [
            'total' => $with === 0 ? null : $total, 'href' => $href,
            'accounts' => array_map(fn ($f) => ['service' => $f['service'], 'name' => $f['name'], 'count' => $f['count'], 'day' => $f['day'], 'change' => $f['change']], $found),
        ]];
    }

    private function line(array $f): string
    {
        $who = $f['service_name'].($f['name'] !== '' ? ', '.$f['name'] : '').($f['owner'] !== null ? ' ('.$f['owner'].')' : '');
        if ($f['count'] === null) {
            return __(':account: no number yet.', ['account' => $who]).($f['message'] ? ' '.$f['message'] : '');
        }
        $n = \App\Support\ReaderLanguage::number($f['count']);
        $text = match ($f['noun']) {
            'members' => trans_choice('{1} :account: :n member, read on :day.|[2,*] :account: :n members, read on :day.', $n, ['account' => $who, 'n' => $n, 'day' => $f['day']]),
            'subscribers' => trans_choice('{1} :account: :n subscriber, read on :day.|[2,*] :account: :n subscribers, read on :day.', $n, ['account' => $who, 'n' => $n, 'day' => $f['day']]),
            default => trans_choice('{1} :account: :n follower, read on :day.|[2,*] :account: :n followers, read on :day.', $n, ['account' => $who, 'n' => $n, 'day' => $f['day']]),
        };

        return $f['change'] === null ? $text : $text.' '.match (true) {
            $f['change'] > 0 => __(':n more than 30 days before.', ['n' => \App\Support\ReaderLanguage::number($f['change'])]),
            $f['change'] < 0 => __(':n fewer than 30 days before.', ['n' => \App\Support\ReaderLanguage::number(-$f['change'])]),
            default => __('The same as 30 days before.'),
        };
    }

    /** @param  list<array{type: string, id: string, name: ?string}>  $owners */
    private function collect(array $owners, ?string $service): array
    {
        $out = [];
        foreach ($owners as $o) {
            $manages = $o['type'] === 'user' || ($this->person !== null && $this->accounts->mayManage($this->person, $o['id']));
            foreach ($this->counts->of($o['type'], $o['id'], $manages)['rows'] as $row) {
                if ($service === null || $row['service'] === $service) {
                    $out[] = $row + ['owner' => $o['name'], 'href' => $o['type'] === 'organization' ? '/organizations/'.$o['id'].'?section=accounts' : self::PAGE];
                }
            }
        }

        return $out;
    }

    /** The organizations of the person, or only the ones the words name. */
    private function organizations(string $userId, string $words): array
    {
        $ids = array_slice($this->orgs->orgsOf($userId), 0, self::MOST_ORGANIZATIONS);
        $all = $ids === [] ? [] : DB::table('organizations')->whereIn('id', $ids)->orderBy('name')->get(['id', 'name'])
            ->map(fn ($o) => ['type' => 'organization', 'id' => (string) $o->id, 'name' => (string) $o->name])->all();
        $named = array_values(array_filter($all, fn ($o) => \App\Services\Flows\Spoken\SpokenScript::holds($words, mb_strtolower(trim((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $o['name']))))));

        return $named === [] ? $all : $named;
    }

    private function service(string $words): ?string
    {
        foreach (FollowerCounts::providers() as $id) {
            if ($id !== 'x' && \App\Services\Flows\Spoken\SpokenScript::holds($words, $id)) {
                return $id;
            }
        }

        return CommandWords::current()->heldValue('followers_services', trim($words));
    }

    private function nameOf(string $service): string
    {
        return (string) (Integrations::provider($service)['name'] ?? $service);
    }
}
