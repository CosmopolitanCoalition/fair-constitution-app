<?php

namespace App\Services\Jurisdictions\LayerClosure;

use App\Domain\Engine\ConstitutionalViolation;
use App\Services\ConstitutionalValidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane middle-layer (W-0710): a legislature, executive or court that closed with a dissolved middle
 * layer takes no new business.
 *
 * The ConstitutionalEngine asks this gate before it validates a filing. The gate reads the
 * institution a filing names (legislature_id, executive_id, judiciary_id, or the committee, bill or
 * case that belongs to one) and refuses the filing with a plain sentence when that institution is
 * marked closed. Reading the closed institution's records is never refused.
 *
 * It never gates voting or candidacy: those forms, and the other rights that need nothing beyond
 * residency, pass straight through. The two forms of the closing itself pass too.
 *
 * Cost: one small query per filing (does any closing mark exist). The rest runs only when one does.
 */
class ClosedLayerGate
{
    /** The forms of the closing itself. */
    public const OWN_FORMS = ['F-LEG-048', 'F-JDG-021'];

    /** Ballots and candidacy forms. Nothing may gate them. */
    public const NEVER_GATED = ['F-IND-007', 'F-IND-008', 'F-IND-011', 'F-CAN-001', 'F-CAN-002', 'F-CAN-003', 'F-ELB-002'];

    /** Filings that act through an institution. Other form families never name one. */
    private const GATED_PREFIXES = ['F-LEG-', 'F-SPK-', 'F-CHR-', 'F-EXE-', 'F-BOG-', 'F-JDG-', 'F-ADV-', 'F-ELB-', 'F-IND-017', 'F-IND-027'];

    private ?bool $tableReady = null;

    /** The gate bound to the running app, made once per app. */
    public static function instance(): self
    {
        if (! app()->bound(self::class)) {
            app()->instance(self::class, new self);
        }

        return app(self::class);
    }

    /** Throws when the filing names a closed institution. */
    public static function assertOpen(string $canonicalFormId, array $payload): void
    {
        $refusal = self::instance()->refusal($canonicalFormId, $payload);
        if ($refusal !== null) {
            throw new ConstitutionalViolation($refusal, 'Art. V §8');
        }
    }

    /** The plain sentence of refusal, or null when the filing may go on. */
    public function refusal(string $canonicalFormId, array $payload): ?string
    {
        if (in_array($canonicalFormId, self::OWN_FORMS, true)
            || in_array($canonicalFormId, self::NEVER_GATED, true)
            || in_array($canonicalFormId, ConstitutionalValidator::RIGHTS_AUTOMATIC_FORMS, true)) {
            return null;
        }
        $gated = false;
        foreach (self::GATED_PREFIXES as $prefix) {
            if (str_starts_with($canonicalFormId, $prefix)) {
                $gated = true;
                break;
            }
        }
        if (! $gated || ! $this->armed()) {
            return null;
        }

        $ids = $this->institutionIds($payload);
        if ($ids === []) {
            return null;
        }

        $mark = DB::table('layer_closure_marks')->whereIn('subject_type', ['legislature', 'executive', 'judiciary'])
            ->whereIn('subject_id', $ids)->first(['subject_type', 'closed_on']);
        if ($mark === null) {
            return null;
        }

        $what = match ((string) $mark->subject_type) {
            'legislature' => __('This legislature'),
            'executive' => __('This executive'),
            default => __('This court'),
        };

        return __(':what closed on :date, when its place was dissolved. It takes no new business. Its records stay open to read.',
            ['what' => $what, 'date' => (string) $mark->closed_on]);
    }

    /** True when the marks table exists and holds at least one mark. */
    private function armed(): bool
    {
        if ($this->tableReady !== true) {
            $this->tableReady = Schema::hasTable('layer_closure_marks');
            if (! $this->tableReady) {
                $this->tableReady = null; // ask again next time: a migration may land while a worker runs

                return false;
            }
        }

        return DB::table('layer_closure_marks')->limit(1)->exists();
    }

    /** @return list<string> the institutions the payload acts through */
    private function institutionIds(array $payload): array
    {
        $ids = [];
        foreach (['legislature_id', 'executive_id', 'judiciary_id'] as $key) {
            if (is_string($payload[$key] ?? null) && Str::isUuid($payload[$key])) {
                $ids[] = $payload[$key];
            }
        }
        $via = [
            'committee_id' => ['committees', 'legislature_id'],
            'bill_id' => ['bills', 'legislature_id'],
            'case_id' => ['cases', 'judiciary_id'],
        ];
        foreach ($via as $key => [$table, $column]) {
            $id = $payload[$key] ?? null;
            if (is_string($id) && Str::isUuid($id) && Schema::hasTable($table)) {
                $parent = DB::table($table)->where('id', $id)->value($column);
                if ($parent !== null) {
                    $ids[] = (string) $parent;
                }
            }
        }

        return array_values(array_unique($ids));
    }
}
