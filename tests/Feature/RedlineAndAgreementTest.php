<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Models\User;
use App\Services\Redlines\RedlineService;
use App\Services\Redlines\ResidentAgreementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\LivePgConnection;
use Tests\TestCase;

/**
 * Design Round 2 build pieces 5 + 6 — clause redlines + resident agreements.
 *
 * The consent plane's constitutional core: a contract takes effect only when
 * EVERY party signs (Art. I); no clause may waive a right (Art. I floor,
 * enforced on the structured tag); an accepted redline voids the signatures
 * because a signature is on a specific text; a bill is amended by a vote, not
 * a party's acceptance; and only a party may negotiate.
 */
class RedlineAndAgreementTest extends TestCase
{
    use LivePgConnection;

    private const LIVE_CONNECTION = 'redline_pg';

    public function test_a_p2p_agreement_is_active_only_when_all_sign(): void
    {
        $this->onLivePg(function () {
            $a = $this->user();
            $b = $this->user();
            $c = $this->user();
            $svc = app(ResidentAgreementService::class);

            $r = $svc->create('Trade pact', 'We trade fairly.', (string) $a->id, [(string) $b->id, (string) $c->id]);
            $this->assertSame('offered', $r['status'], 'initiator alone does not activate it');

            $svc->sign($r['agreement_id'], (string) $b->id);
            $this->assertSame('offered', DB::table('resident_agreements')->where('id', $r['agreement_id'])->value('status'));

            $signed = $svc->sign($r['agreement_id'], (string) $c->id);
            $this->assertTrue($signed['all_signed'], 'the last signature activates it in the same act');
            $this->assertSame('active', DB::table('resident_agreements')->where('id', $r['agreement_id'])->value('status'));
        });
    }

    public function test_the_art_i_floor_refuses_a_clause_that_waives_a_right(): void
    {
        $this->onLivePg(function () {
            $a = $this->user();
            $svc = app(RedlineService::class);

            $this->expectException(ConstitutionalViolation::class);
            $this->expectExceptionMessageMatches('/waive the right to voting/');

            $svc->propose(RedlineService::SUBJECT_RESIDENT, (string) Str::uuid(), null, 'add', 'You give up your vote.', null, 'voting', (string) $a->id);
        });
    }

    public function test_an_accepted_redline_clears_the_signatures(): void
    {
        $this->onLivePg(function () {
            $a = $this->user();
            $b = $this->user();
            $agree = app(ResidentAgreementService::class);
            $red = app(RedlineService::class);

            $r = $agree->create('Deal', 'Original terms.', (string) $a->id, [(string) $b->id]);
            $agree->sign($r['agreement_id'], (string) $b->id);
            $this->assertSame('active', DB::table('resident_agreements')->where('id', $r['agreement_id'])->value('status'));

            $clauseId = DB::table('clauses')
                ->where('subject_type', 'resident')->where('subject_id', $r['agreement_id'])
                ->value('id');

            $proposal = $red->propose('resident', $r['agreement_id'], $clauseId, 'edit', 'Revised terms.', 'clearer', null, (string) $b->id);
            $red->acceptForAgreement($proposal['redline_id']);

            // The text changed → the instrument leaves 'active' and both
            // signatures are void; the parties must re-sign.
            $this->assertSame('offered', DB::table('resident_agreements')->where('id', $r['agreement_id'])->value('status'));
            $this->assertSame(0, (int) DB::table('resident_agreement_signers')
                ->where('agreement_id', $r['agreement_id'])->whereNotNull('signed_at')->count());
            // The edit applied to the overlay.
            $this->assertSame('Revised terms.', DB::table('clauses')->where('id', $clauseId)->value('body'));
        });
    }

    /**
     * Operator ruling 2026-12-19 (rubric agreement-change-accept): "Nothing binds until all parties
     * decide again. Anytime there's a change, we must make sure that everyone has consented to the
     * change." A changed agreement loses every signature, the one of the party who proposed the
     * change and the one of the first party included. It binds again only when ALL have signed again.
     */
    public function test_a_changed_agreement_binds_nothing_until_every_party_signs_again(): void
    {
        $this->onLivePg(function () {
            $a = $this->user();
            $b = $this->user();
            $c = $this->user();
            $agree = app(ResidentAgreementService::class);
            $red = app(RedlineService::class);

            $r = $agree->create('Deal', 'Original terms.', (string) $a->id, [(string) $b->id, (string) $c->id]);
            $agree->sign($r['agreement_id'], (string) $b->id);
            $agree->sign($r['agreement_id'], (string) $c->id);
            $row = fn () => DB::table('resident_agreements')->where('id', $r['agreement_id'])->first();
            $this->assertSame('active', $row()->status);

            $clauseId = DB::table('clauses')->where('subject_type', 'resident')->where('subject_id', $r['agreement_id'])->value('id');
            $proposal = $red->propose('resident', $r['agreement_id'], $clauseId, 'edit', 'Changed terms.', 'clearer', null, (string) $b->id);

            // A proposed change that is not accepted changes nothing: the agreement still binds.
            $this->assertSame('active', $row()->status);

            $accepted = $red->acceptForAgreement($proposal['redline_id']);
            $this->assertTrue($accepted['signatures_cleared']);
            $this->assertSame('offered', $row()->status);
            $this->assertNull($row()->effective_at, 'a changed agreement is in force for no one');
            $signed = fn () => (int) DB::table('resident_agreement_signers')->where('agreement_id', $r['agreement_id'])->whereNotNull('signed_at')->count();
            $this->assertSame(0, $signed(), 'every signature is lost, the proposer and the first party included');

            // Two of three sign again: nothing binds.
            $agree->sign($r['agreement_id'], (string) $a->id);
            $agree->sign($r['agreement_id'], (string) $b->id);
            $this->assertSame(2, $signed());
            $this->assertSame('offered', $row()->status);

            // The last party signs the changed text: it binds again.
            $last = $agree->sign($r['agreement_id'], (string) $c->id);
            $this->assertTrue($last['all_signed']);
            $this->assertSame('active', $row()->status);
        });
    }

    public function test_a_bill_redline_is_not_accepted_by_a_party(): void
    {
        $this->onLivePg(function () {
            $a = $this->user();
            $red = app(RedlineService::class);

            $billId = (string) Str::uuid();
            $proposal = $red->propose('bill', $billId, null, 'add', 'A new section.', null, null, (string) $a->id);

            $this->expectException(ConstitutionalViolation::class);
            $this->expectExceptionMessageMatches('/vote of the chamber/');

            $red->acceptForAgreement($proposal['redline_id']);
        });
    }

    public function test_a_non_party_cannot_sign(): void
    {
        $this->onLivePg(function () {
            $a = $this->user();
            $b = $this->user();
            $stranger = $this->user();
            $svc = app(ResidentAgreementService::class);

            $r = $svc->create('Private deal', 'Terms.', (string) $a->id, [(string) $b->id]);

            $this->expectException(ConstitutionalViolation::class);
            $this->expectExceptionMessageMatches('/named party/');

            $svc->sign($r['agreement_id'], (string) $stranger->id);
        });
    }

    public function test_the_engine_door_gates_a_non_party_redline(): void
    {
        $this->onLivePg(function () {
            $a = $this->residentUser();
            $b = $this->residentUser();
            $stranger = $this->residentUser();

            $engine = app(ConstitutionalEngine::class);
            $created = $engine->file('F-IND-020', $a, [
                'action'  => 'create_agreement',
                'title'   => 'Engine deal',
                'terms'   => 'Terms.',
                'signers' => [(string) $b->id],
            ]);

            $agreementId = $created->recorded['agreement_id'];

            $this->expectException(ConstitutionalViolation::class);
            $this->expectExceptionMessageMatches('/party to this agreement/');

            $engine->file('F-IND-020', $stranger, [
                'action'       => 'propose_redline',
                'subject_type' => 'resident',
                'subject_id'   => $agreementId,
                'kind'         => 'add',
                'body'         => 'A clause I have no standing to add.',
            ]);
        });
    }

    /**
     * The ORG-CONTRACT redline path — the one wired into agreement-detail in
     * Wave 4. A party proposes an amendment through the engine; the other party
     * accepts; both signatures clear and the instrument drops to 'offered' for
     * re-signing. This proves the consent-plane adapter, not only the resident one.
     */
    public function test_an_org_contract_redline_clears_both_signatures(): void
    {
        $this->onLivePg(function () {
            $root = DB::table('jurisdictions')->whereNull('parent_id')->whereNull('deleted_at')->value('id');
            if ($root === null) {
                $this->markTestSkipped('no root jurisdiction on this box');
            }

            $agentUser    = $this->user();
            $counterparty = $this->user();

            $orgId = (string) Str::uuid();
            DB::table('organizations')->insert([
                'id'              => $orgId,
                'jurisdiction_id' => $root,
                'type'            => 'business',
                'name'            => 'Redline Org ' . substr($orgId, 0, 8),
                'slug'            => 'redline-' . substr($orgId, 0, 8),
                'structure'       => 'stock',
                'agent_user_id'   => (string) $agentUser->id,
                'created_at'      => now(),
                'updated_at'      => now(),
            ]);

            $contractId = (string) Str::uuid();
            DB::table('org_contracts')->insert([
                'id'                        => $contractId,
                'organization_id'           => $orgId,
                'kind'                       => 'other',
                'counterparty_type'          => 'users',
                'counterparty_id'            => (string) $counterparty->id,
                'signed_by_org_user_id'      => (string) $agentUser->id,
                'terms'                      => 'Original terms.',
                'status'                     => 'active',
                'signed_by_org_at'           => now(),
                'signed_by_counterparty_at'  => now(),
                'created_at'                 => now(),
                'updated_at'                 => now(),
            ]);

            $engine = app(ConstitutionalEngine::class);

            // The counterparty proposes an amendment (add — needs no clause).
            $proposed = $engine->file('F-IND-020', $counterparty, [
                'action'       => 'propose_redline',
                'subject_type' => 'org_contract',
                'subject_id'   => $contractId,
                'kind'         => 'add',
                'body'         => 'A new clause both must re-sign.',
            ]);
            $redlineId = $proposed->recorded['redline_id'];

            // The org's agent (the other party) accepts it.
            $engine->file('F-IND-020', $agentUser, [
                'action'     => 'accept_redline',
                'redline_id' => $redlineId,
            ]);

            $c = DB::table('org_contracts')->where('id', $contractId)->first();
            $this->assertNull($c->signed_by_org_at, 'accepting an amendment voids the org signature');
            $this->assertNull($c->signed_by_counterparty_at, 'and the counterparty signature');
            $this->assertSame('offered', $c->status, 'the instrument drops out of active to be re-signed');
        });
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function user(): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert([
            'id'                => $id,
            'name'              => 'Red ' . substr($id, 0, 8),
            'email'             => "red-{$id}@test.invalid",
            'password'          => 'x',
            'terms_accepted_at' => now(),
            'created_at'        => now(),
            'updated_at'        => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    /** R-01 ("authenticated account exists") needs only a registered account. */
    private function residentUser(): User
    {
        return $this->user();
    }

    private function onLivePg(callable $body): void
    {
        $conn = $this->livePg(self::LIVE_CONNECTION);

        $original = DB::getDefaultConnection();
        DB::setDefaultConnection(self::LIVE_CONNECTION);
        $conn->beginTransaction();

        try {
            $body();
        } finally {
            $conn->rollBack();
            DB::setDefaultConnection($original);
        }
    }
}
