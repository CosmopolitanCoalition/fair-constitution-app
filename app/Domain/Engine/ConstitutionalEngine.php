<?php

namespace App\Domain\Engine;

use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\FormRegistry;
use App\Models\InstanceSettings;
use App\Models\User;
use App\Services\AuditService;
use App\Services\ConstitutionalValidator;
use App\Services\Education\TrainingGateService;
use App\Services\Demo\DemoSessionService;
use App\Support\DemoMode;
use App\Domain\Engine\TrainingRequired;
use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * THE single entry point for state-changing civic actions (WF-SYS-04).
 *
 * file(formId, actor, payload) pipeline:
 *   1. canonicalize  — FormRegistry resolves aliases; unknown IDs throw
 *   2. authorize     — handler-declared role requirement vs ResolvesRoles
 *                      (Phase A: StubRoleResolver; real derivation in WI-5)
 *   3. validate      — ConstitutionalValidator::check() (hardened rules)
 *   4. execute       — handler->handle() inside DB::transaction
 *   5. audit         — AuditService::append() in the SAME transaction:
 *                      no mutation without its chain entry, no entry
 *                      without its mutation.
 *
 * Denials: any ConstitutionalViolation (from authorization, validation,
 * or the handler) rolls back the mutation, appends a rejected=true chain
 * entry carrying the citation (rejections are first-class records), and
 * rethrows for the HTTP layer (422). Credential material is stripped from
 * rejection payloads before recording.
 *
 * Controllers, queued jobs, and clock handlers all call file() — one
 * validation path for HTTP, queue, and scheduler.
 */
class ConstitutionalEngine
{
    /** Keys never recorded to the chain, even on rejections. */
    private const SENSITIVE_KEYS = [
        'password',
        'password_confirmation',
        'password_hash',
        'current_password',
        'remember_token',
        'token',
        'secret',
        // Ballot content (Art. II §2 secrecy): a REJECTED F-IND-007 filing
        // (double-vote, window-closed) must never seal the voter's rankings
        // into the chain — accepted ballots are recorded by BallotBox as
        // participation only, and rejections get the same treatment here.
        'rankings',
        // Referendum ballot content (Art. II §6, Phase C F-IND-008): the
        // voter's yes/no must never reach the chain — same treatment.
        'choice',
        // CSAM hash/locator (Phase K-3, F-SOC-004 M-5): a REJECTED legal-compliance
        // filing must NEVER seal a known-illegal hash or locator into the immutable
        // chain (republishable harm) — the validator refuses such a filing, and this
        // guarantees the refusal itself cannot leak it. sanitize() lowercases keys and
        // recurses, so nested / variant-case keys are stripped too. Mirrors the
        // checkLegalComplianceRemoval forbidden-key set.
        'hash',
        'media_hash',
        'locator',
        'url',
        'sha1',
        'sha256',
        'md5',
        'pdq',
        'photodna',
        // The operator-plane identifier never crosses into the citizen chain on a
        // rejection (the plane wall) — it is not needed for a rejection audit row.
        'operator_account_id',
        // Graded-training answer keys (Phase K-2, K2_ENGINE_PLAN §2): a REJECTED
        // F-EDU filing must never seal an answer key into the append-only chain —
        // there is no delete and the chain federates. The PRIMARY defense is
        // architectural (grading is server-side; keys never enter a form payload);
        // this is the required belt-and-suspenders, landed BEFORE any F-EDU form
        // registers. sanitize() lowercases and recurses, so nested / variant-case
        // keys are stripped too.
        'correct_keys',
        'answer_key',
        'answers',
    ];

    public function __construct(
        private readonly AuditService $audit,
        private readonly ConstitutionalValidator $validator,
        private readonly ResolvesRoles $roles,
        private readonly TrainingGateService $trainingGate,
        private readonly ?DemoSessionService $demoSessions = null,
    ) {}

    /**
     * File a constitutional form.
     *
     * @param  string  $formId  canonical or aliased form ID
     * @param  User|null  $actor  null = system filing (jobs, clocks)
     * @param  array  $payload  form input; `jurisdiction_id` (when
     *                          present and a UUID) scopes the audit row
     *
     * @throws \InvalidArgumentException for unknown form IDs (not a constitutional matter)
     * @throws ConstitutionalViolation on any constitutional denial (after recording it)
     * @throws RuntimeException when the form has no Phase A handler yet
     */
    public function file(string $formId, ?User $actor, array $payload): EngineResult
    {
        $canonical = FormRegistry::canonical($formId);
        $handler = $this->resolveHandler($canonical);

        // audit_log.actor_user_id is uuid. Until the WI-3 users rebuild
        // lands, user PKs are still bigint and cannot be recorded there —
        // defensively record only UUID keys (from WI-3 on, always true).
        $actorKey = $actor?->getKey();
        $actorId = $actorKey !== null && Str::isUuid((string) $actorKey) ? (string) $actorKey : null;
        $jurisdictionId = $this->jurisdictionIdFrom($payload);

        try {
            // Mirror write-guard (Phase G, G2). A read-only mirror is
            // authoritative for NOTHING: it refuses EVERY constitutional filing —
            // HTTP, queue, or clock — and records the refusal as a rejected edge
            // on its OWN local chain. (Mirrored host records live in
            // public_records with audit_seq=null, NEVER in audit_log, so this
            // edge cannot fork the replicated chain.) The write surface is
            // indistinguishable from absent.
            if (InstanceSettings::current()->isMirror()) {
                throw new ConstitutionalViolation(
                    __('This instance is a read-only mirror; it is authoritative for nothing and accepts no constitutional filings.'),
                    'A Fair Constitution: a mirror replicates public records, it does not legislate'
                );
            }

            // DEMO MODE (operator rulings 2026-09-10, DemoMode C + A): on a
            // scale_demo box a signed-in user's filing belongs to their demo
            // session. The role gate and the training gate do not block it
            // ("go through the motions"); what was waived is written into the
            // act's own audit payload, the mutation lands for real, and
            // DemoSessionService voids it when the session ends. A null actor
            // (system filing) is never a demo act; a systemOnly form is never
            // waived.
            $demoId   = $actor !== null && DemoMode::active()
                ? ($this->demoSessions ?? app(DemoSessionService::class))->currentId($actorId)
                : null;
            $bypassed = [];

            try {
                $this->authorize($handler, $canonical, $actor);
            } catch (ConstitutionalViolation $gate) {
                if ($demoId === null || $handler->systemOnly()) {
                    throw $gate;
                }
                $bypassed[] = 'role';
            }

            // The act-gate (ruling A5 — K2_ENGINE_PLAN §5.2): a role-holder's
            // first ROLE-AUTHORITY act asks for the role's training. One rule,
            // one home — the gate service holds the whole answer (which forms
            // gate, which never can, what a completion is). Null actors
            // (system filings) and ungated forms pass straight through, so
            // this line is inert for everything the gate never touches.
            try {
                $this->trainingGate->assertMayAct($actor, $canonical);
            } catch (TrainingRequired $gate) {
                if ($demoId === null) {
                    throw $gate;
                }
                $bypassed[] = 'training';
            }

            // Lane middle-layer (W-0710): a legislature, executive or court that closed with a
            // dissolved middle layer takes no new business. Voting and candidacy are never gated.
            \App\Services\Jurisdictions\LayerClosure\ClosedLayerGate::assertOpen($canonical, $payload);

            // Lane authority-handover (W-0690): a place being handed to another node, or held by it now, takes no changes here.
            \App\Services\Federation\Handover\HandoverWriteGate::assertOpen($canonical, $payload, $actor !== null);

            $this->validator->check($canonical, $payload);

            return DB::transaction(function () use ($canonical, $handler, $actor, $payload, $actorId, $jurisdictionId, $demoId, $bypassed): EngineResult {
                if ($demoId !== null) {
                    // Transaction-local: every row the handler writes is captured
                    // against this demo session (the cga_demo_capture trigger).
                    DB::statement('SELECT set_config(?, ?, true)', [DemoMode::GUC, $demoId]);
                }

                $recorded = $handler->handle($actor, $payload);

                if ($demoId !== null) {
                    $recorded['_demo'] = ['session' => $demoId, 'bypassed' => $bypassed];
                }

                // Rulings flow-voice-only-acts and voice-mark-public (2026-12-19): the record of an act
                // keeps how the person confirmed it. A ballot takes no mark (ConfirmedBy).
                if (($how = ConfirmedBy::forFiling($canonical, $actor !== null, $this->onScreen())) !== null) {
                    $recorded[ConfirmedBy::KEY] = $how;
                }

                // Ruling console-casts-ballot (2026-12-23): a ballot that the command line cast says so.
                $recorded += MadeBy::mark($canonical);

                // Self-creating filings (F-IND-001): the actor does not exist
                // until the handler creates them. Adopt the created individual
                // as the actor so their own record slice (WI-8 My Record)
                // includes its genesis "account created" entry. Rejected
                // filings never reach here, so they keep a null actor.
                if ($actorId === null
                    && isset($recorded['user_id'])
                    && Str::isUuid((string) $recorded['user_id'])) {
                    $actorId = (string) $recorded['user_id'];
                }

                $entry = $this->audit->append(
                    module: $handler->module(),
                    event: $handler->event(),
                    payload: $recorded,
                    ref: $canonical,
                    actorId: $actorId,
                    jurisdictionId: $jurisdictionId,
                );

                // Work row W-0703: a public finance filing names the money movements it made. Each
                // movement takes the audit sequence number of this filing, on every channel (page,
                // assistant, guided flow), in the same transaction as the filing.
                if (! empty($recorded['finance_event_ids'])) {
                    app(\App\Services\PublicFinance\PublicFinanceEvents::class)->stamp(new EngineResult($canonical, $entry, $recorded));
                }

                // Work row W-0720: a staff task granted or revoked is listed in the organization's own
                // audit record, in the same transaction as this entry, on every channel.
                if (in_array($canonical, \App\Services\Organizations\OrgAuditRecord::FORMS, true)) {
                    app(\App\Services\Organizations\OrgAuditRecord::class)->fromFiling(new EngineResult($canonical, $entry, $recorded));
                }

                // Work row W-0996 (operator ruling 2026-12-19, night): an act on a community is copied
                // to the mesh at once. The copy job starts when this filing has committed.
                DB::afterCommit(fn () => \App\Services\Federation\Copy\MeshCopy::kick());

                return new EngineResult($canonical, $entry, $recorded);
            });
        } catch (ConstitutionalViolation $violation) {
            // The mutation (if any) rolled back with the transaction; the
            // rejection itself is recorded in a fresh transaction.
            $this->audit->append(
                module: $handler->module(),
                event: $handler->event().'.rejected',
                payload: [
                    'form_id' => $canonical,
                    'citation' => $violation->citation,
                    'payload' => $this->sanitize($payload),
                ] + (($how = ConfirmedBy::forFiling($canonical, $actor !== null, $this->onScreen())) !== null ? [ConfirmedBy::KEY => $how] : []) + MadeBy::mark($canonical),
                ref: $canonical,
                actorId: $actorId,
                jurisdictionId: $jurisdictionId,
                rejected: true,
                blockedReason: $violation->getMessage().' ('.$violation->citation.')',
            );

            throw $violation;
        }
    }

    // -------------------------------------------------------------------------

    /** True when this filing runs inside a routed web request: the person approved it on a screen. */
    private function onScreen(): bool
    {
        return app()->bound('request') && app('request')->route() !== null;
    }

    private function resolveHandler(string $canonical): FormHandler
    {
        $class = FormRegistry::handlerFor($canonical);

        if ($class === null) {
            throw new RuntimeException(
                trans_choice('{1} Form [:canonical] has no handler yet: Phase A implements :count form.|[2,*] Form [:canonical] has no handler yet: Phase A implements :count forms.', count(FormRegistry::HANDLERS), ['canonical' => $canonical, 'count' => count(FormRegistry::HANDLERS)])
            );
        }

        return app($class);
    }

    /**
     * Handler-declared role requirement vs derived roles.
     *
     * - systemOnly handlers accept only a null actor.
     * - An empty requiredRoles() list means no role gate (guest-filable).
     * - A null actor (system filing) bypasses role gates — jobs and clock
     *   handlers file on behalf of the system.
     */
    private function authorize(FormHandler $handler, string $canonical, ?User $actor): void
    {
        if ($handler->systemOnly()) {
            if ($actor !== null) {
                throw new ConstitutionalViolation(
                    __('Form :canonical is system-filed only.', ['canonical' => $canonical]),
                    'CGA Forms Catalog'
                );
            }

            return;
        }

        $required = $handler->requiredRoles();

        if ($required === [] || $actor === null) {
            return;
        }

        $held = $this->roles->rolesFor($actor);

        if (array_intersect($required, $held) === []) {
            throw new ConstitutionalViolation(
                __('Filing :canonical requires role :required; actor holds [:held].', ['canonical' => $canonical, 'required' => ReaderLanguage::listOr($required), 'held' => ReaderLanguage::list($held)]),
                'CGA Roles & Forms Chart'
            );
        }
    }

    private function jurisdictionIdFrom(array $payload): ?string
    {
        $id = $payload['jurisdiction_id'] ?? null;

        return is_string($id) && Str::isUuid($id) ? $id : null;
    }

    /**
     * The payload a refusal row keeps. Lane sec-rest (W-0660): the sensitive names above are
     * dropped, other secret-named keys are dropped too, and private text is held as a digest and a
     * length (RefusedPayload), so a refused motion or dispute statement is not sealed into the chain.
     */
    private function sanitize(array $payload): array
    {
        return RefusedPayload::clean($payload, self::SENSITIVE_KEYS);
    }
}
