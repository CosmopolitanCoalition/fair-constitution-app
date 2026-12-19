<?php

namespace App\Services\Flows\Civic;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\Executive;
use App\Models\ExecutiveMember;
use App\Models\ExecutiveOrder;
use App\Services\Executive\ExecutiveOrderService;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\FlowRefusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane GF6-B: the services of the flow `executive-order` (resources/flows/executive-order.json).
 * A seated principal of an executive drafts an order, checks its reach and issues it (F-EXE-005).
 *
 *   exo.office    (read) the executive, its state, the person's seat, the laws in force that
 *                 cover its place. Answers may_act and why not.
 *   exo.bases     (read) the instruments an order may rest on now: the laws in force that cover
 *                 the executive's place and the emergency powers in force over it. The screen
 *                 (ExoPick) lists them; the person picks one.
 *   exo.check     (read) the three rules an order meets before it issues, run on the draft by the
 *                 code the engine runs (ExecutiveOrderService::resolveAndAssert). It writes
 *                 nothing: the engine runs the same rules again when the order is filed.
 *   exo.issue     files F-EXE-005 with the draft. The member seat is found here at the moment of
 *                 filing, so the screen never holds a stale id.
 *   exo.published (read) the newest order of the executive by the person's seat: its number and
 *                 where it is published, or the rejection on record.
 */
final class ExecutiveOrderGuide
{
    /** Every catalogue key a line may carry. The lane's tests hold each to the English catalogue. */
    public const KEYS = [
        'eo_none', 'gate_practice', 'eo_place', 'eo_state_delegated', 'eo_state_elected', 'eo_state_other', 'eo_principals',
        'eo_you_principal', 'eo_you_advisor', 'eo_you_no_seat', 'eo_laws', 'eo_bases_none', 'eo_bases_some', 'eo_base_law',
        'eo_base_emergency', 'eo_base_charter', 'eo_check_pass', 'eo_check_fail', 'eo_check_why', 'eo_pub_none', 'eo_pub_issued', 'eo_pub_record',
        'eo_pub_rejected', 'eo_pub_review', 'eo_pub_strike',
    ];

    /** The order domains of the flow's choice (kebab-case) and the domain the engine reads. */
    public const DOMAINS = [
        'department-operations' => 'department_operations', 'public-works' => 'public_works', 'emergency-response' => 'emergency_response',
        'administration' => 'administration', 'other' => 'other', 'electoral-process' => 'electoral_process',
    ];

    public const WHO = ['R-14', 'R-15', 'R-16'];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $exe = $this->executive($payload, $holder);

        return match ($id) {
            'exo.office' => $this->office($exe, $holder),
            'exo.bases' => $this->bases($exe),
            'exo.check' => $this->check($exe, $holder, (array) ($payload['answers'] ?? [])),
            'exo.issue' => CivicFiling::file('F-EXE-005', $holder->user, $this->order($exe, $holder, $payload)),
            'exo.published' => $this->published($exe, $holder),
        };
    }

    /** The executive the run is about: the act's executive_id, else the run's subject, else the person's first seat. */
    private function executive(array $payload, FlowHolder $holder): ?Executive
    {
        $subject = (array) ($payload['subject'] ?? []);
        $id = $payload['executive_id'] ?? (! isset($subject['kind']) || $subject['kind'] === 'executive' ? ($subject['id'] ?? null) : null);
        if (is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id)) {
            return Executive::query()->find($id);
        }
        if (isset($subject['kind']) || ! $holder->isPerson()) {
            return null;
        }
        $mine = DB::table('executive_members as m')->join('executives as e', 'e.id', '=', 'm.executive_id')
            ->where('m.user_id', (string) $holder->userId())->where('m.status', ExecutiveMember::STATUS_SEATED)->whereNull('e.deleted_at')
            ->whereIn('e.status', [Executive::STATUS_DELEGATED, Executive::STATUS_ELECTED])->orderBy('e.id')->value('e.id');

        return $mine !== null ? Executive::query()->find((string) $mine) : null;
    }

    private function seat(Executive $exe, FlowHolder $holder): ?ExecutiveMember
    {
        return $holder->isPerson() ? \App\Domain\Forms\Support\ExecutiveActor::seatOf((string) $holder->userId(), (string) $exe->id) : null;
    }

    private function office(?Executive $exe, FlowHolder $holder): array
    {
        $base = ['status' => 'read', 'words' => '', 'who' => self::WHO];
        if ($exe === null) {
            return $base + ['found' => false, 'may_act' => false, 'offer_practice' => true, 'why' => 'none',
                'lines' => [self::line('eo_none'), self::line('gate_practice')]];
        }
        $lines = [];
        $place = DB::table('jurisdictions')->where('id', $exe->jurisdiction_id)->value('name');
        if ($place !== null) {
            $lines[] = self::line('eo_place', ['place' => (string) $place]);
        }
        $live = in_array($exe->status, [Executive::STATUS_DELEGATED, Executive::STATUS_ELECTED], true);
        $lines[] = self::line(match ($exe->status) {
            Executive::STATUS_DELEGATED => 'eo_state_delegated', Executive::STATUS_ELECTED => 'eo_state_elected', default => 'eo_state_other',
        });
        $lines[] = self::line('eo_principals', ['n' => ExecutiveMember::query()->where('executive_id', $exe->id)
            ->where('status', ExecutiveMember::STATUS_SEATED)->where('role', ExecutiveMember::ROLE_PRINCIPAL)->count()]);
        $seat = $this->seat($exe, $holder);
        $principal = $seat !== null && $seat->role === ExecutiveMember::ROLE_PRINCIPAL;
        $lines[] = self::line($principal ? 'eo_you_principal' : ($seat !== null ? 'eo_you_advisor' : 'eo_you_no_seat'));
        $lines[] = self::line('eo_laws', ['n' => count($this->laws($exe))]);
        $may = $live && $principal;
        if (! $may) {
            $lines[] = self::line('gate_practice');
        }

        return $base + ['found' => true, 'may_act' => $may, 'offer_practice' => ! $may, 'why' => $may ? null : ($seat === null ? 'no_seat' : 'not_now'),
            'executive_id' => (string) $exe->id, 'lines' => $lines];
    }

    /** @return list<array{id: string, title: string}> the laws in force whose place is the executive's place or above it */
    private function laws(Executive $exe): array
    {
        return DB::table('laws')->whereIn('jurisdiction_id', $this->covering((string) $exe->jurisdiction_id))
            ->whereIn('status', ['in_force', 'amended'])->where('kind', '!=', 'charter')->whereNull('deleted_at')
            ->orderBy('enacted_at')->orderBy('id')->limit(50)->get(['id', 'title'])
            ->map(fn ($r) => ['id' => (string) $r->id, 'title' => (string) $r->title])->all();
    }

    /** The place and the places above it (an instrument of a parent place covers its children). */
    private function covering(string $place): array
    {
        $out = [];
        for ($id = $place, $i = 0; $id !== null && $i < 16; $i++) {
            $out[] = $id;
            $parent = DB::table('jurisdictions')->where('id', $id)->value('parent_id');
            $id = $parent !== null ? (string) $parent : null;
        }

        return $out;
    }

    private function bases(?Executive $exe): array
    {
        if ($exe === null) {
            return ['status' => 'read', 'items' => [], 'lines' => [self::line('eo_none')]];
        }
        $items = array_map(fn ($l) => ['id' => $l['id'], 'type' => 'law', 'name' => $l['title'],
            'line' => self::line('eo_base_law', ['title' => $l['title']])], $this->laws($exe));
        if (Schema::hasTable('departments')) {
            // A department charter carries an order about that department's own work.
            foreach (DB::table('departments as d')->join('laws as l', 'l.id', '=', 'd.charter_law_id')->where('d.executive_id', $exe->id)
                ->whereNull('d.deleted_at')->where('l.kind', 'charter')->whereIn('l.status', ['in_force', 'amended'])->whereNull('l.deleted_at')
                ->orderBy('l.title')->limit(20)->get(['l.id', 'l.title']) as $c) {
                $items[] = ['id' => (string) $c->id, 'type' => 'charter', 'name' => (string) $c->title,
                    'line' => self::line('eo_base_charter', ['title' => (string) $c->title])];
            }
        }
        if (Schema::hasTable('emergency_powers')) {
            foreach (DB::table('emergency_powers')->whereIn('area_jurisdiction_id', $this->covering((string) $exe->jurisdiction_id))
                ->whereIn('status', ['active', 'renewed'])->where('expires_at', '>', now())->whereNull('deleted_at')
                ->orderBy('starts_at')->limit(20)->get(['id', 'label']) as $p) {
                $items[] = ['id' => (string) $p->id, 'type' => 'emergency_power', 'name' => (string) $p->label,
                    'line' => self::line('eo_base_emergency', ['title' => (string) $p->label])];
            }
        }

        return ['status' => 'read', 'items' => $items,
            'lines' => [self::line($items === [] ? 'eo_bases_none' : 'eo_bases_some', ['n' => count($items)])]];
    }

    /** The F-EXE-005 payload of the draft. The member is the person's own seat, found now. */
    private function order(?Executive $exe, FlowHolder $holder, array $payload): array
    {
        $seat = $exe !== null ? $this->seat($exe, $holder) : null;
        $domain = (string) ($payload['target_domain'] ?? '');

        return [
            'action' => 'issue',
            'executive_id' => $exe !== null ? (string) $exe->id : null,
            'issued_by_member_id' => $seat !== null ? (string) $seat->id : null,
            'jurisdiction_id' => $exe !== null ? (string) $exe->jurisdiction_id : null,
            'title' => trim((string) ($payload['title'] ?? '')),
            'body' => trim((string) ($payload['body'] ?? '')),
            'enabling_type' => (string) ($payload['enabling_type'] ?? ''),
            'enabling_id' => (string) ($payload['enabling_id'] ?? ''),
            'target_domain' => self::DOMAINS[$domain] ?? $domain,
        ];
    }

    private function check(?Executive $exe, FlowHolder $holder, array $answers): array
    {
        $draft = $this->order($exe, $holder, [
            'target_domain' => $answers['domain']['value'] ?? '', 'title' => $answers['draft']['title'] ?? '', 'body' => $answers['draft']['body'] ?? '',
            'enabling_type' => $answers['basis']['type'] ?? '', 'enabling_id' => $answers['basis']['id'] ?? '',
        ]);
        try {
            app(ExecutiveOrderService::class)->resolveAndAssert($draft);
        } catch (ConstitutionalViolation $e) {
            return ['status' => 'read', 'passes' => false, 'lines' => [self::line('eo_check_fail'),
                self::line('eo_check_why', ['reason' => FlowRefusal::forAPerson($e->getMessage()), 'citation' => FlowRefusal::forAPerson($e->citationForAPerson())])]];
        }

        return ['status' => 'read', 'passes' => true, 'lines' => [self::line('eo_check_pass')]];
    }

    private function published(?Executive $exe, FlowHolder $holder): array
    {
        $seat = $exe !== null ? $this->seat($exe, $holder) : null;
        $order = $seat === null ? null : ExecutiveOrder::query()->where('executive_id', $exe->id)->where('issued_by_member_id', $seat->id)
            ->orderByDesc('created_at')->orderByDesc('id')->first();
        if ($order === null) {
            return ['status' => 'read', 'lines' => [self::line('eo_pub_none')]];
        }
        if ($order->status === ExecutiveOrder::STATUS_REJECTED_PRE_ISSUANCE) {
            return ['status' => 'read', 'lines' => [self::line('eo_pub_rejected', ['reason' => FlowRefusal::forAPerson((string) $order->rejection_reason)])]];
        }
        $lines = [self::line('eo_pub_issued', ['no' => (string) $order->order_no, 'title' => (string) $order->title])];
        $record = $order->record_id !== null ? DB::table('public_records')->where('id', $order->record_id)->value('title') : null;
        if ($record !== null) {
            $lines[] = self::line('eo_pub_record', ['record' => (string) $record]);
        }
        $lines[] = self::line('eo_pub_review');
        // Ruling 2026-12-19 (`legislature-answers-order`): the legislature of the place may strike an order (F-LEG-051).
        $lines[] = self::line('eo_pub_strike');

        return ['status' => 'read', 'order_no' => (string) $order->order_no, 'lines' => $lines];
    }

    private static function line(string $key, array $args = []): array
    {
        return ChamberVoteGuide::line($key, $args);
    }
}
