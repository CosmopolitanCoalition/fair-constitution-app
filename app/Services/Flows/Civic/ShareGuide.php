<?php

namespace App\Services\Flows\Civic;

use App\Domain\Organizations\StaffTask;
use App\Models\BoardSeat;
use App\Models\Candidacy;
use App\Models\Election;
use App\Models\ElectionRace;
use App\Models\Organization;
use App\Models\OrgMembership;
use App\Models\OrgOwnershipStake;
use App\Models\Tabulation;
use App\Models\User;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\TabulationRecorder;
use App\Services\VoteCountingService;
use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Work row W-0897: the services of the flow `issue-trade-shares` (resources/flows/issue-trade-shares.json).
 * A stock organization issues shares (F-ORG-008, its agent or a helper for shares), a holder offers
 * shares for sale and another person buys the offer (F-IND-021). Every act goes through the engine and
 * the one writer of each plane (OrgOwnershipService for who owns, ShareTradeService for a trade). This
 * class reads and files; it writes no share and no money itself.
 *
 * Who owns decides who votes for the owner seats of the board: each owner has one vote, whatever the
 * number of shares (OrgElectorateService). A person who buys shares joins the owners. A person who
 * sells every share leaves them. The number of owner seats does not follow the shares.
 *
 *   shares.companies  (read) the stock organizations where the person is the agent or a helper for
 *                     shares: the run's subject, else all of them (at most 20).
 *   shares.table      (read) who owns the chosen organization now, and who votes for its owner seats.
 *   shares.issue      files F-ORG-008 {action: issue_shares}: new shares to the person.
 *   shares.offer      files F-IND-021 {action: offer_shares}: some of the person's shares at a price.
 *   shares.take       a sample buyer's move in practice: F-IND-021 {action: buy_shares} on the newest
 *                     open offer of the sample organization. Outside a rehearsal it changes nothing.
 *   shares.elect      the next move in practice: the owner-side election of the sample board after the
 *                     sale. The agent opens it (F-ORG-003), each owner stands, the sample buyer votes
 *                     (F-IND-007), the protected count runs, and the agent certifies (F-ORG-003), so the
 *                     owner seats fill. Only the days between the phases are skipped. Outside a
 *                     rehearsal it changes nothing.
 *   shares.after      (read) the person's newest offer for the organization (open, or sold and to
 *                     whom), who owns it now, who votes for the owner seats now, and who holds them.
 */
final class ShareGuide
{
    public const KEYS = [
        'sh_none', 'gate_practice', 'sh_company', 'sh_you_hold', 'sh_you_hold_none', 'sh_total', 'sh_total_none', 'sh_holder', 'sh_more_holders',
        'sh_owner_side', 'sh_no_board', 'sh_owner_rule', 'sh_offer_none', 'sh_offer_open', 'sh_offer_wait', 'sh_sold', 'sh_new_owner', 'sh_you_left',
        'sh_you_stay', 'sh_seats_empty', 'sh_seats_held',
    ];

    /** The most holders one read lists. */
    private const HOLDERS = 10;

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $org = (string) ($payload['answers']['company']['id'] ?? '');

        return match ($id) {
            'shares.companies' => $this->companies($holder, $payload),
            'shares.table' => $this->table($org),
            'shares.issue' => $this->issue($holder, $payload),
            'shares.offer' => $this->offer($holder, $payload),
            'shares.take' => $this->take($holder, $payload),
            'shares.elect' => $this->elect($holder, $payload),
            'shares.after' => $this->after($holder, $org),
        };
    }

    private function companies(FlowHolder $holder, array $payload): array
    {
        $uid = $holder->isPerson() ? (string) $holder->userId() : null;
        $subject = (array) ($payload['subject'] ?? []);
        $only = $subject['id'] ?? null;
        $only = is_string($only) && Str::isUuid($only) && (! isset($subject['kind']) || $subject['kind'] === 'organization') ? $only : null;
        if ($uid === null || ($only === null && isset($subject['kind']))) {
            return $this->none();
        }
        $q = DB::table('organizations as o')->where('o.status', Organization::STATUS_ACTIVE)->whereNull('o.deleted_at')
            ->whereIn('o.structure', Organization::SHARE_STRUCTURES)
            ->where(fn ($w) => $w->where('o.agent_user_id', $uid)->orWhereExists(fn ($g) => $g->from('org_staff_grants as g')
                ->whereColumn('g.organization_id', 'o.id')->where('g.grantee_user_id', $uid)->where('g.task', StaffTask::SHARES)
                ->where('g.status', 'active')->whereNull('g.deleted_at')));
        if ($only !== null) {
            $q->where('o.id', $only);
        }
        if (Rehearsal::open()) {
            // Practice shows the sample organization only.
            $q->where('o.slug', 'like', 'practice-%');
        }
        $rows = $q->orderBy('o.name')->orderBy('o.id')->limit(20)->get(['o.id', 'o.name']);
        if ($rows->isEmpty()) {
            return $this->none();
        }
        $items = [];
        foreach ($rows as $o) {
            $held = $this->held((string) $o->id, $uid);
            $items[] = ['id' => (string) $o->id, 'name' => (string) $o->name, 'line' => self::line('sh_company', ['org' => (string) $o->name]),
                'lines' => [bccomp($held, '0', 6) > 0 ? self::line('sh_you_hold', ['units' => self::number($held)]) : self::line('sh_you_hold_none')],
                'keep' => []];
        }

        return ['status' => 'read', 'words' => '', 'who' => ['R-23'], 'found' => true, 'may_act' => true, 'open' => true, 'items' => $items, 'lines' => []];
    }

    private function none(): array
    {
        return ['status' => 'read', 'words' => '', 'who' => ['R-23'], 'found' => false, 'may_act' => false, 'open' => false, 'offer_practice' => true,
            'why' => 'none', 'items' => [], 'lines' => [self::line('sh_none'), self::line('gate_practice')]];
    }

    /** The organization when it is active and has shares, or null. */
    private function company(string $org): ?object
    {
        return Str::isUuid($org) ? DB::table('organizations')->where('id', $org)->whereNull('deleted_at')
            ->whereIn('structure', Organization::SHARE_STRUCTURES)->first(['id', 'name', 'structure', 'board_id']) : null;
    }

    /** The open shares of one person in the organization, as an exact number. */
    private function held(string $org, string $uid): string
    {
        return bcadd((string) (DB::table('org_ownership_stakes')->where('organization_id', $org)->where('holder_type', OrgOwnershipStake::HOLDER_USERS)
            ->where('holder_id', $uid)->whereNull('ended_at')->sum('units') ?: '0'), '0', 6);
    }

    /**
     * Who owns the organization now: the holders by name with their shares and their part, the
     * owner seats of the board, and the people who vote for them.
     *
     * @return array{total: string, holders: list<array{name: string, units: string, pct: string}>, more: int, owner_seats: ?int, voters: list<string>, seated: list<string>, lines: list<array>}
     */
    private function owners(object $o): array
    {
        $open = fn () => DB::table('org_ownership_stakes')->where('organization_id', (string) $o->id)->whereNull('ended_at');
        $total = bcadd((string) ($open()->sum('units') ?: '0'), '0', 6);
        // One row for each holder: a holder may hold several open stakes.
        $rows = $open()->groupBy('holder_type', 'holder_id')->orderByRaw('SUM(units) DESC')->orderBy('holder_id')->limit(self::HOLDERS + 1)
            ->get(['holder_type', 'holder_id', DB::raw('SUM(units) AS units')]);
        $count = $rows->count();
        $rows = $rows->take(self::HOLDERS);
        $names = [];
        foreach ([OrgOwnershipStake::HOLDER_USERS => 'users', OrgOwnershipStake::HOLDER_ORGANIZATIONS => 'organizations', 'jurisdictions' => 'jurisdictions'] as $type => $table) {
            $ids = $rows->where('holder_type', $type)->pluck('holder_id')->map(fn ($v) => (string) $v)->all();
            if ($ids !== [] && Schema::hasTable($table)) {
                foreach (DB::table($table)->whereIn('id', $ids)->get(['id', 'name']) as $n) {
                    $names[$type.':'.$n->id] = (string) $n->name;
                }
            }
        }
        $holders = [];
        $lines = [bccomp($total, '0', 6) > 0 ? self::line('sh_total', ['org' => (string) $o->name, 'total' => self::number($total), 'count' => self::number($total)])
            : self::line('sh_total_none', ['org' => (string) $o->name])];
        foreach ($rows as $r) {
            $units = bcadd((string) $r->units, '0', 6);
            $pct = bccomp($total, '0', 6) > 0 ? self::number(bcdiv(bcmul($units, '100', 6), $total, 2)) : '0';
            $h = ['name' => $names[$r->holder_type.':'.$r->holder_id] ?? '?', 'units' => self::number($units), 'pct' => $pct];
            $holders[] = $h;
            $lines[] = self::line('sh_holder', $h + ['count' => $h['units']]);
        }
        if ($count > self::HOLDERS) {
            $lines[] = self::line('sh_more_holders');
        }
        // The owner side of the board: its seats, and the people who vote for them (one owner, one vote).
        $seats = $o->board_id !== null ? DB::table('boards')->where('id', $o->board_id)->value('owner_seats') : null;
        $class = Organization::STRUCTURE_MEMBERSHIP_KIND[(string) $o->structure] ?? OrgMembership::KIND_SHAREHOLDER;
        $voters = DB::table('org_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.organization_id', (string) $o->id)
            ->where('m.kind', $class)->where('m.status', OrgMembership::STATUS_ACTIVE)->whereNull('m.deleted_at')
            ->orderBy('u.name')->orderBy('u.id')->limit(self::HOLDERS)->pluck('u.name')->map(fn ($v) => (string) $v)->all();
        $lines[] = $seats !== null ? self::line('sh_owner_side', ['owners' => (int) $seats, 'count' => (int) $seats, 'names' => ReaderLanguage::list($voters), 'n' => count($voters)])
            : self::line('sh_no_board', ['names' => ReaderLanguage::list($voters), 'n' => count($voters)]);

        // Who holds the owner seats: the rows of the board.
        $seated = $seats === null ? [] : DB::table('board_seats as s')->join('users as u', 'u.id', '=', 's.holder_user_id')->where('s.board_id', $o->board_id)
            ->where('s.seat_class', BoardSeat::CLASS_OWNER_ELECTED)->where('s.status', BoardSeat::STATUS_SEATED)->whereNull('s.deleted_at')
            ->orderBy('u.name')->orderBy('u.id')->limit(self::HOLDERS)->pluck('u.name')->map(fn ($v) => (string) $v)->all();
        if ($seats !== null) {
            $lines[] = $seated === [] ? self::line('sh_seats_empty') : self::line('sh_seats_held', ['names' => ReaderLanguage::list($seated)]);
        }

        return ['total' => self::number($total), 'holders' => $holders, 'more' => max(0, $count - self::HOLDERS),
            'owner_seats' => $seats !== null ? (int) $seats : null, 'voters' => $voters, 'seated' => $seated, 'lines' => $lines];
    }

    private function table(string $org): array
    {
        $o = $this->company($org);
        if ($o === null) {
            return ['status' => 'read', 'lines' => [self::line('sh_none')]];
        }
        $own = $this->owners($o);
        $own['lines'][] = self::line('sh_owner_rule');

        return ['status' => 'read'] + $own;
    }

    /** A whole or decimal number a form takes, from an answer: digits with at most six after the point. */
    private static function amount(mixed $v): ?string
    {
        $s = is_int($v) ? (string) $v : (is_float($v) ? rtrim(rtrim(number_format($v, 6, '.', ''), '0'), '.') : trim((string) (is_scalar($v) ? $v : '')));

        return preg_match('/\A\d{1,14}(?:\.\d{1,6})?\z/', $s) ? $s : null;
    }

    private function issue(FlowHolder $holder, array $payload): array
    {
        return CivicFiling::file('F-ORG-008', $holder->user, ['organization_id' => is_string($payload['organization'] ?? null) ? $payload['organization'] : null,
            'action' => 'issue_shares', 'holder_type' => OrgOwnershipStake::HOLDER_USERS, 'holder_id' => (string) $holder->userId(),
            'units' => self::amount($payload['units'] ?? null)]);
    }

    private function offer(FlowHolder $holder, array $payload): array
    {
        $units = self::amount($payload['units'] ?? null);
        $price = self::amount($payload['price'] ?? null);
        if ($units === null || $price === null) {
            return ['status' => 'refused', 'reason' => __('Write the number of shares and the price as numbers.')];
        }

        return CivicFiling::file('F-IND-021', $holder->user, ['action' => 'offer_shares',
            'organization_id' => is_string($payload['organization'] ?? null) ? $payload['organization'] : '', 'units' => $units, 'price_per_unit' => $price]);
    }

    /** Practice only: the sample buyer takes the newest open offer of the sample organization. */
    private function take(FlowHolder $holder, array $payload): array
    {
        $org = is_string($payload['organization'] ?? null) && Str::isUuid($payload['organization']) ? $payload['organization'] : null;
        $sample = Rehearsal::open() && $org !== null && DB::table('organizations')->where('id', $org)->where('slug', 'like', 'practice-%')->exists();
        if (! $sample) {
            return ['status' => 'refused', 'reason' => __('This step is part of a practice only.')];
        }
        $offer = DB::table('share_offers')->where('organization_id', $org)->where('status', 'open')->whereNull('deleted_at')
            ->where('seller_holder_id', '<>', (string) $holder->userId())->orderByDesc('created_at')->orderByDesc('id')->value('id');

        return CivicFiling::file('F-IND-021', $holder->user, ['action' => 'buy_shares', 'offer_id' => $offer !== null ? (string) $offer : '']);
    }

    /**
     * Practice only: the owner-side election of the sample board after the sale. The forms, the ballot
     * box, the count and the seating are the real ones. The candidacies of the owners and the end of
     * the voting days are written here, for a real election takes days.
     */
    private function elect(FlowHolder $holder, array $payload): array
    {
        $org = is_string($payload['organization'] ?? null) && Str::isUuid($payload['organization']) ? $payload['organization'] : null;
        $o = Rehearsal::open() && $org !== null ? DB::table('organizations')->where('id', $org)->where('slug', 'like', 'practice-%')
            ->whereNotNull('board_id')->first(['id', 'board_id', 'agent_user_id']) : null;
        $agent = $o !== null ? User::query()->find($o->agent_user_id) : null;
        if ($agent === null) {
            return ['status' => 'refused', 'reason' => __('This step is part of a practice only.')];
        }
        $opened = CivicFiling::file('F-ORG-003', $agent, ['organization_id' => $org, 'action' => 'open_owner_election']);
        if ($opened['status'] !== 'accepted') {
            return $opened;
        }
        $election = Election::query()->where('board_id', $o->board_id)->where('kind', Election::KIND_ORG_BOARD_OWNER)
            ->whereNotIn('status', [Election::STATUS_FINAL, Election::STATUS_CANCELLED])->firstOrFail();
        $race = ElectionRace::query()->where('election_id', $election->id)->firstOrFail();
        $now = now();
        $owners = DB::table('org_ownership_stakes')->where('organization_id', $org)->where('holder_type', OrgOwnershipStake::HOLDER_USERS)
            ->whereNull('ended_at')->distinct()->orderBy('holder_id')->limit(self::HOLDERS)->pluck('holder_id');
        $mine = [];
        $others = [];
        foreach ($owners as $uid) {
            $id = (string) Str::uuid();
            DB::table('candidacies')->insert(['id' => $id, 'election_id' => (string) $election->id, 'race_id' => (string) $race->id, 'user_id' => (string) $uid,
                'status' => Candidacy::STATUS_FINALIST, 'residency_attested_at' => $now, 'validated_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
            if ((string) $uid === (string) $holder->userId()) {
                $mine[] = $id;
            } else {
                $others[] = $id;
            }
        }
        $race->forceFill(['status' => Election::STATUS_RANKED_OPEN])->save();
        $election->forceFill(['status' => Election::STATUS_RANKED_OPEN, 'ranked_opens_at' => $now->copy()->subDay(), 'ranked_closes_at' => $now->copy()->addDay()])->save();
        // The step that opens a vote makes its ballot key (W-0762).
        app(\App\Domain\Ballots\BallotBox::class)->ensureElectionKey($election);
        $cast = CivicFiling::file('F-IND-007', $holder->user, ['race_id' => (string) $race->id, 'jurisdiction_id' => (string) $race->jurisdiction_id,
            'rankings' => [...$mine, ...$others]]);
        if ($cast['status'] !== 'accepted') {
            return $cast;
        }
        $election->forceFill(['status' => Election::STATUS_VOTING_CLOSED])->save();
        // The recorder is the one lawful reader of the ballots for a count.
        $recorder = app(TabulationRecorder::class);
        $run = $recorder->begin($race, Tabulation::KIND_INITIAL);
        $recorder->complete($run, $race, app(VoteCountingService::class)->countStv($recorder->countInput($race)));

        return CivicFiling::file('F-ORG-003', $agent, ['organization_id' => $org, 'action' => 'certify', 'election_id' => (string) $election->id]);
    }

    private function after(FlowHolder $holder, string $org): array
    {
        $o = $this->company($org);
        $uid = $holder->isPerson() ? (string) $holder->userId() : null;
        if ($o === null || $uid === null) {
            return ['status' => 'read', 'lines' => [self::line('sh_none')]];
        }
        $offer = DB::table('share_offers')->where('organization_id', (string) $o->id)->where('seller_holder_type', OrgOwnershipStake::HOLDER_USERS)
            ->where('seller_holder_id', $uid)->whereIn('status', ['open', 'filled'])->whereNull('deleted_at')
            ->orderByDesc('created_at')->orderByDesc('id')->first();
        $lines = [];
        $trade = null;
        if ($offer === null) {
            $lines[] = self::line('sh_offer_none');
        } else {
            $code = (string) (DB::table('currencies')->where('id', $offer->currency_id)->value('code') ?? '');
            $units = self::number(bcadd((string) $offer->units, '0', 6));
            $price = self::number(bcadd((string) $offer->price_per_unit, '0', 6));
            if ($offer->status === 'filled') {
                $buyer = (string) (DB::table('users')->where('id', $offer->buyer_holder_id)->value('name') ?? '?');
                $total = self::number(bcmul((string) $offer->units, (string) $offer->price_per_unit, 6));
                $trade = ['status' => 'filled', 'buyer' => $buyer, 'units' => $units, 'total' => $total, 'code' => $code];
                $lines[] = self::line('sh_sold', ['buyer' => $buyer, 'units' => $units, 'count' => $units, 'total' => $total, 'code' => $code]);
            } else {
                $trade = ['status' => 'open', 'units' => $units, 'price' => $price, 'code' => $code];
                $lines[] = self::line('sh_offer_open', ['units' => $units, 'count' => $units, 'price' => $price, 'code' => $code]);
                $lines[] = self::line('sh_offer_wait');
            }
        }
        $own = $this->owners($o);
        array_push($lines, ...$own['lines']);
        if (($trade['status'] ?? null) === 'filled') {
            $lines[] = self::line('sh_new_owner', ['buyer' => $trade['buyer']]);
            $lines[] = bccomp($this->held((string) $o->id, $uid), '0', 6) > 0 ? self::line('sh_you_stay') : self::line('sh_you_left');
        }
        unset($own['lines']);

        return ['status' => 'read', 'trade' => $trade, 'lines' => $lines] + $own;
    }

    /** An exact number for a person: no zeros after the last digit ("150", "12.5"). */
    public static function number(string $n): string
    {
        return str_contains($n, '.') ? (rtrim(rtrim($n, '0'), '.') ?: '0') : $n;
    }

    private static function line(string $key, array $args = [], array $keys = []): array
    {
        return ChamberVoteGuide::line($key, $args, $keys);
    }
}
