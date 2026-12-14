<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Support\ChamberActor;
use App\Models\MultiJurisdictionVote;
use App\Models\User;
use App\Services\Jurisdictions\AdditionalArticleService;

/**
 * F-LEG-040 — Additional Article Act (lane exec-articles, W-0714, Art. VII).
 *
 * Actions, each filed by a serving member (R-09) of the named chamber:
 *  - `propose` (default): add an article (title and text), amend one (new
 *    text) or repeal one. With constituent jurisdictions the constituent vote
 *    of kind additional_articles opens; without them the legislature's own
 *    supermajority vote opens. AdditionalArticleService holds the rules.
 *  - `open_constituent_consent`: a member of a CONSTITUENT chamber moves that
 *    chamber's decision to its own vote (the generic constituent consent vote).
 */
class AdditionalArticleAct implements FormHandler
{
    public function __construct(private readonly AdditionalArticleService $articles)
    {
    }

    public function module(): string
    {
        return 'legislature';
    }

    public function event(): string
    {
        return 'article.filed';
    }

    public function requiredRoles(): array
    {
        return ['R-09'];
    }

    public function systemOnly(): bool
    {
        return false;
    }

    public function handle(?User $actor, array $payload): array
    {
        $legislature = ChamberActor::legislature($payload, 'F-LEG-040');
        $member = ChamberActor::member($actor, (string) $legislature->id, 'F-LEG-040');

        $action = (string) ($payload['action'] ?? 'propose');

        if ($action === 'propose') {
            return [
                'legislature_id' => (string) $legislature->id,
                'proposed_by' => (string) $member->id,
            ] + $this->articles->propose($legislature, $member, [
                'action' => (string) ($payload['article_action'] ?? 'add'),
                'law_id' => (string) ($payload['law_id'] ?? ''),
                'title' => (string) ($payload['title'] ?? ''),
                'body' => (string) ($payload['body'] ?? ''),
                'provisions' => (array) ($payload['provisions'] ?? []),
            ]);
        }

        if ($action === 'open_constituent_consent') {
            $process = MultiJurisdictionVote::query()->find((string) ($payload['process_id'] ?? ''));

            if ($process === null) {
                throw new ConstitutionalViolation(__('Name the open constituent vote (process_id).'), 'Art. VII');
            }

            $vote = $this->articles->openConstituentConsent($process, $legislature, $member);

            return [
                'action' => 'open_constituent_consent',
                'process_id' => (string) $process->id,
                'legislature_id' => (string) $legislature->id,
                'consent_vote_id' => (string) $vote->id,
            ];
        }

        throw new ConstitutionalViolation(
            __('Unknown F-LEG-040 action [:action].', ['action' => $action]),
            'CGA Forms Catalog (F-LEG-040)'
        );
    }
}
