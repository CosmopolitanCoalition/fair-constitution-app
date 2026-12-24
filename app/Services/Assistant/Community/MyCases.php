<?php

namespace App\Services\Assistant\Community;

use App\Models\CaseParty;
use App\Models\CourtCase;
use App\Support\StatusWords;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * W-0599 - "my cases and their next step".
 *
 * It reads only the cases in which the asking person is an active party. The party row is
 * the same fact the case page checks before it lets a party appeal. No other person's id is
 * ever part of the read, so a person never gets the cases of another person.
 */
final class MyCases
{
    /** The address of the docket of the person's own courts. */
    public const PAGE = '/judiciary/docket';

    /** The most party rows read, and the most cases one answer lists. */
    private const PARTY_CAP = 40;

    private const CAP = 8;

    /** Where each case stands and what comes next, in plain words. */
    private const STEPS = [
        CourtCase::STATUS_FILED => ['It is filed.', 'The court decides whether it takes the case.'],
        CourtCase::STATUS_ACCEPTED => ['It is accepted by the court.', 'The court seats the judges who hear it.'],
        CourtCase::STATUS_PANELED => ['It is with its judges.', 'The first hearing and the evidence.'],
        CourtCase::STATUS_JURY_EMPANELED => ['It is with its jury.', 'The arguments are heard.'],
        CourtCase::STATUS_HEARD => ['It is heard.', 'The judges deliberate.'],
        CourtCase::STATUS_DELIBERATION => ['It is in deliberation.', 'The judgement.'],
        CourtCase::STATUS_DECIDED => ['It is decided.', 'The written opinion closes the case. A party may appeal.'],
        CourtCase::STATUS_SENTENCED => ['It is sentenced.', 'The written opinion closes the case. A party may appeal.'],
        CourtCase::STATUS_CLOSED => ['It is closed.', 'Nothing more is due.'],
        CourtCase::STATUS_DISMISSED => ['It is dismissed.', 'Nothing more is due.'],
        CourtCase::STATUS_APPEALED => ['It is under appeal.', 'The appeal court hears the appeal.'],
        CourtCase::STATUS_VERDICT_STANDS => ['It is finished: the appeal ended and the verdict stands.', 'Nothing more is due.'],
    ];

    /** The place of the asking person in the case. */
    private const PARTIES = [
        CaseParty::ROLE_PROSECUTION => 'You are the prosecution.',
        CaseParty::ROLE_PLAINTIFF => 'You are the plaintiff.',
        CaseParty::ROLE_DEFENDANT => 'You are the defendant.',
        CaseParty::ROLE_RESPONDENT => 'You are the respondent.',
        CaseParty::ROLE_INTERVENOR => 'You are the intervenor.',
        CaseParty::ROLE_ACCUSED => 'You are the accused.',
    ];

    /** Where a case stands and its next step, each a whole sentence. @return array{0: string, 1: string} */
    public static function step(string $status): array
    {
        return isset(self::STEPS[$status])
            ? [__(self::STEPS[$status][0]), __(self::STEPS[$status][1])]
            : [__('It is :status.', ['status' => StatusWords::word($status)]), __('The case page shows the next step.')];
    }

    /** @return array{text: string, data: array<string, mixed>} */
    public function answer(string $userId): array
    {
        $roles = [];
        $parties = DB::table('case_parties')->where('party_user_id', $userId)->where('status', CaseParty::STATUS_ACTIVE)->whereNull('deleted_at')
            ->orderByDesc('created_at')->limit(self::PARTY_CAP)->get(['case_id', 'party_role']);
        foreach ($parties as $p) {
            $roles[(string) $p->case_id] ??= (string) $p->party_role;
        }
        if ($roles === []) {
            return ['text' => __('You are not a party to a case. Page: :page', ['page' => self::PAGE]), 'data' => ['cases' => [], 'href' => self::PAGE]];
        }

        $rows = DB::table('cases')->whereIn('id', array_keys($roles))->whereNull('deleted_at')
            ->orderByDesc('created_at')->limit(self::PARTY_CAP)
            ->get(['id', 'docket_no', 'title', 'kind', 'status', 'judiciary_id'])
            // A case that is still running comes before a finished one.
            ->sortBy(fn ($c) => in_array((string) $c->status, CourtCase::TERMINAL_STATUSES, true) ? 1 : 0)->values();
        if ($rows->isEmpty()) {
            return ['text' => __('You are not a party to a case. Page: :page', ['page' => self::PAGE]), 'data' => ['cases' => [], 'href' => self::PAGE]];
        }

        // Work row W-1058: the status as a reader sees it (a case whose appeal ended with the verdict in force).
        $shown = \App\Services\Judiciary\CaseStanding::shown($rows->mapWithKeys(fn ($c) => [(string) $c->id => (string) $c->status])->all());
        $rows = $rows->map(function ($c) use ($shown) {
            $c->status = $shown[(string) $c->id] ?? $c->status;

            return $c;
        })->sortBy(fn ($c) => in_array((string) $c->status, CourtCase::TERMINAL_STATUSES, true) ? 1 : 0)->values();

        $lines = [];
        $data = [];
        foreach ($rows->take(self::CAP) as $c) {
            [$stands, $next] = self::step((string) $c->status);
            // A constitutional challenge is shown on the challenge tracker of its court. Every other case has its own page.
            $href = (string) $c->kind === CourtCase::KIND_CONSTITUTIONAL ? '/judiciaries/'.$c->judiciary_id.'/challenges' : '/cases/'.$c->id;
            $role = $roles[(string) $c->id];
            $lines[] = __('- :docket :title. :party :stands Next: :next Page: :page', [
                'docket' => $c->docket_no, 'title' => Str::limit((string) $c->title, 80),
                'party' => isset(self::PARTIES[$role]) ? __(self::PARTIES[$role]) : __('You are a party to it.'),
                'stands' => $stands, 'next' => $next, 'page' => $href,
            ]);
            $data[] = ['id' => (string) $c->id, 'docket_no' => (string) $c->docket_no, 'status' => (string) $c->status, 'party_role' => $role, 'next' => $next, 'href' => $href];
        }
        $more = $rows->count() - count($lines);

        return ['text' => __("Your cases:\n:lines:value\nAll your courts: :page", ['lines' => implode("\n", $lines), 'value' => ($more > 0 ? "\n".__('And :more more on the docket page.', ['more' => $more]) : ''), 'page' => self::PAGE]),
            'data' => ['cases' => $data, 'href' => self::PAGE]];
    }
}
