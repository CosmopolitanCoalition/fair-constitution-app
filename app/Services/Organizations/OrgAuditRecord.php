<?php

namespace App\Services\Organizations;

use App\Domain\Engine\EngineResult;
use App\Models\AuditEntry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Wave V, W-0720: the audit record of one organization.
 *
 * Each row names one entry of the audit chain that belongs to the organization: a staff task
 * granted or revoked (F-ORG-011), and the use of an organization credential granted or withdrawn.
 * The row is written in the same transaction as the chain entry, so the record and the chain agree.
 * The organization's record is read by its own index. The chain is never scanned for it.
 *
 * A detail holds plain facts only (the task, the credential's name, the named uses). Never a secret.
 */
class OrgAuditRecord
{
    public const TASK_GRANTED = 'task_granted';

    public const TASK_REVOKED = 'task_revoked';

    public const CREDENTIAL_GRANTED = 'credential_use_granted';

    public const CREDENTIAL_WITHDRAWN = 'credential_use_withdrawn';

    /** The forms whose filings are listed in the organization's record. */
    public const FORMS = ['F-ORG-011'];

    private const PAGE = 50;

    /** True when this node holds the table. Asked each time, so a node updated while it runs is seen. */
    public function ready(): bool
    {
        return Schema::hasTable('org_audit_entries');
    }

    /** Lists one chain entry in the organization's record. Call it inside the transaction that wrote the entry. */
    public function note(string $organizationId, string $event, ?string $actorId, ?string $subjectId, array $detail, ?AuditEntry $entry, ?string $form = null): void
    {
        if (! Str::isUuid($organizationId) || ! $this->ready()) {
            return;
        }
        $auditId = $entry?->getAttribute('id');
        $seq = $entry?->getAttribute('seq');
        DB::table('org_audit_entries')->insert([
            'id' => (string) Str::uuid(), 'organization_id' => $organizationId,
            'audit_id' => is_string($auditId) && Str::isUuid($auditId) ? $auditId : null,
            'audit_seq' => is_numeric($seq) ? (int) $seq : null,
            'event' => $event, 'form' => $form, 'actor_user_id' => $actorId, 'subject_user_id' => $subjectId,
            'detail' => json_encode($detail), 'occurred_at' => now(),
        ]);
    }

    /** A filing the engine recorded. A staff delegation that changed something is listed; any other filing is left. */
    public function fromFiling(EngineResult $result): void
    {
        if (! in_array($result->formId, self::FORMS, true)) {
            return;
        }
        $p = $result->recorded;
        $organizationId = (string) ($p['organization_id'] ?? '');
        $action = (string) ($p['action'] ?? '');
        if ($action === 'grant_task') {
            $event = self::TASK_GRANTED;
        } elseif ($action === 'revoke_task' && ($p['revoked'] ?? false) === true) {
            $event = self::TASK_REVOKED;
        } else {
            return;
        }
        $actor = $result->entry->getAttribute('actor_user_id');
        $this->note($organizationId, $event, is_string($actor) ? $actor : null, (string) ($p['grantee_user_id'] ?? '') ?: null,
            ['task' => (string) ($p['bucket'] ?? '')], $result->entry, $result->formId);
    }

    /**
     * The newest entries of the organization's record, with the names of the people.
     *
     * @return list<array<string, mixed>>
     */
    public function page(string $organizationId): array
    {
        if (! Str::isUuid($organizationId) || ! $this->ready()) {
            return [];
        }
        $rows = DB::table('org_audit_entries')->where('organization_id', $organizationId)->orderByDesc('occurred_at')->orderByDesc('audit_seq')
            ->limit(self::PAGE)->get();
        $ids = array_values(array_unique(array_filter(array_merge($rows->pluck('actor_user_id')->all(), $rows->pluck('subject_user_id')->all()))));
        $names = $ids === [] ? [] : DB::table('users')->whereIn('id', $ids)->get()
            ->mapWithKeys(fn ($u) => [(string) $u->id => (string) (($u->display_name ?? null) ?: ($u->name ?? ''))])->all();

        return $rows->map(function ($r) use ($names) {
            $detail = (array) (json_decode((string) $r->detail, true) ?: []);

            return [
                'id' => (string) $r->id, 'event' => (string) $r->event, 'form' => $r->form !== null ? (string) $r->form : null,
                'actor' => $names[(string) $r->actor_user_id] ?? '', 'subject' => $names[(string) $r->subject_user_id] ?? '',
                'task' => isset($detail['task']) ? (string) $detail['task'] : null,
                'credential' => isset($detail['credential']) ? (string) $detail['credential'] : null,
                'by' => isset($detail['by']) ? (string) $detail['by'] : null,
                'audit_seq' => $r->audit_seq !== null ? (int) $r->audit_seq : null,
                'at' => Carbon::parse($r->occurred_at)->toIso8601String(),
            ];
        })->values()->all();
    }
}
