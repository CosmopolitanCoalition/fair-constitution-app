<?php

namespace App\Services\Flows\Civic;

use App\Models\Petition;
use App\Services\Flows\FlowHolder;
use App\Services\PetitionService;
use App\Services\SettingsResolver;
use App\Support\CivicPopulation;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF9: the services of the flow `start-petition` (resources/flows/start-petition.json). A
 * resident writes a proposed law and files it as an initiative petition (F-IND-009).
 *
 *   ps.place  (read) the place the petition is for: the run's subject, else the person's home
 *             place (the active residency of depth 0). The number of residents, the share of them
 *             that must sign (the setting initiative_petition_threshold_pct of the place, read
 *             here as PetitionService reads it, 5 when no setting is stored), and the count that
 *             share gives. Answers may_act and why not.
 *   ps.file   files F-IND-009 for the place with the title, the law text and the kind of law.
 *   ps.mine   (read) the newest petition of the person in the place: its count, the signatures it
 *             needs, where its page is (in words; the screen links it), and that its creator signs
 *             it like anyone else.
 */
final class PetitionStartGuide
{
    public const KEYS = [
        'ps_none', 'gate_practice', 'ps_place', 'ps_people', 'ps_rule', 'ps_you_resident', 'ps_you_not_resident',
        'ps_mine_none', 'ps_mine_made', 'ps_mine_count', 'ps_mine_snapshot', 'ps_mine_where', 'ps_mine_show', 'ps_mine_open', 'ps_mine_sign', 'ps_kind_ordinary', 'ps_kind_super',
    ];

    public const KINDS = ['ordinary' => 'ordinary', 'supermajority' => 'supermajority'];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $place = $this->place($payload, $holder);

        return match ($id) {
            'ps.place' => $this->overview($place, $holder),
            'ps.file' => CivicFiling::file('F-IND-009', $holder->user, [
                'jurisdiction_id' => $place,
                'title' => trim((string) ($payload['title'] ?? '')),
                'law_text' => trim((string) ($payload['law_text'] ?? '')),
                'act_type' => self::KINDS[(string) ($payload['act_type'] ?? '')] ?? (string) ($payload['act_type'] ?? ''),
            ]),
            'ps.mine' => $this->mine($place, $holder),
        };
    }

    /** The place of the run: the act's place, the subject, else the person's home place. */
    private function place(array $payload, FlowHolder $holder): ?string
    {
        $subject = (array) ($payload['subject'] ?? []);
        $id = $payload['jurisdiction_id'] ?? (! isset($subject['kind']) || $subject['kind'] === 'jurisdiction' ? ($subject['id'] ?? null) : null);
        if (is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id)) {
            return strtolower($id);
        }
        if (isset($subject['kind']) || ! $holder->isPerson()) {
            return null;
        }
        $home = DB::table('residency_confirmations')->where('user_id', (string) $holder->userId())->where('is_active', true)
            ->orderBy('depth')->orderBy('jurisdiction_id')->value('jurisdiction_id');

        return $home !== null ? (string) $home : null;
    }

    /** The share of residents that must sign, as PetitionService::create reads it. */
    public static function pct(string $place): float
    {
        return (float) (app(SettingsResolver::class)->resolve($place, 'initiative_petition_threshold_pct') ?? 5.00);
    }

    private function overview(?string $place, FlowHolder $holder): array
    {
        // The flow's audience: R-05 (the role of F-IND-009) is granted with R-03 and on nothing more
        // (RoleService::derive), so the people who may file are the associated residents, R-03.
        $base = ['status' => 'read', 'words' => '', 'who' => ['R-03']];
        $name = $place !== null ? DB::table('jurisdictions')->where('id', $place)->value('name') : null;
        if ($name === null) {
            return $base + ['found' => false, 'may_act' => false, 'offer_practice' => true, 'why' => 'not_resident',
                'lines' => [self::line('ps_none'), self::line('gate_practice')]];
        }
        $people = CivicPopulation::forDisplay($place);
        $pct = self::pct($place);
        $resident = $holder->isPerson() && DB::table('residency_confirmations')->where('user_id', (string) $holder->userId())
            ->where('jurisdiction_id', $place)->where('is_active', true)->exists();
        $lines = [
            self::line('ps_place', ['place' => (string) $name]),
            self::line('ps_people', ['n' => $people]),
            self::line('ps_rule', ['pct' => \App\Support\ReaderLanguage::number($pct, 2, false, true), 'need' => PetitionService::thresholdCount($people, $pct), 'count' => PetitionService::thresholdCount($people, $pct)]),
            self::line($resident ? 'ps_you_resident' : 'ps_you_not_resident'),
        ];
        if (! $resident) {
            $lines[] = self::line('gate_practice');
        }

        return $base + ['found' => true, 'may_act' => $resident, 'offer_practice' => ! $resident, 'why' => $resident ? null : 'not_resident',
            'jurisdiction_id' => $place, 'lines' => $lines];
    }

    private function mine(?string $place, FlowHolder $holder): array
    {
        $p = $place === null || ! $holder->isPerson() ? null : Petition::query()->where('creator_user_id', (string) $holder->userId())
            ->where('jurisdiction_id', $place)->orderByDesc('created_at')->orderByDesc('id')->first();
        if ($p === null) {
            return ['status' => 'read', 'lines' => [self::line('ps_mine_none')]];
        }
        $signed = DB::table('petition_signatures')->where('petition_id', $p->id)->whereNull('revoked_at')->count();
        $place = (string) (DB::table('jurisdictions')->where('id', $p->jurisdiction_id)->value('name') ?? '');

        // Lane Q2: no page address in words. The screen shows a link (`link`); a voice says where the
        // page is and offers the screen ("show me" opens this step on the person's screen).
        return ['status' => 'read', 'petition_id' => (string) $p->id,
            'link' => ['href' => '/civic/petitions/'.$p->id, 'key' => 'ps_mine_open'], 'lines' => [
            self::line('ps_mine_made', ['title' => (string) $p->title], ['kind' => $p->act_type === 'supermajority' ? 'ps_kind_super' : 'ps_kind_ordinary']),
            self::line('ps_mine_count', ['n' => $signed, 'need' => (int) $p->threshold_count]),
            self::line('ps_mine_snapshot', ['pct' => \App\Support\ReaderLanguage::number((float) $p->threshold_pct, 2, false, true), 'people' => (int) $p->population_basis, 'count' => (int) $p->population_basis]),
            self::line('ps_mine_where', ['place' => $place]),
            self::line('ps_mine_show') + ['only' => 'voice'],
            self::line('ps_mine_sign'),
        ]];
    }

    private static function line(string $key, array $args = [], array $keys = []): array
    {
        return ChamberVoteGuide::line($key, $args, $keys);
    }
}
