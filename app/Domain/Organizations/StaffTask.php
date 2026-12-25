<?php

namespace App\Domain\Organizations;

/**
 * IO-5 — the delegable task allowlist (operator ruling 2026-09-13 ·
 * org-staff-delegation-model = A). Delegation is scoped to COARSE task buckets,
 * never to a single action and never to a constitutional office. A grant names
 * one bucket; the person may then perform the actions that bucket covers for
 * that one organization, and nothing else.
 *
 * NEVER DELEGABLE (absent from BUCKETS by design, so a grant naming any of them
 * is refused): reassign_agent (F-ORG-001), grant_task / revoke_task themselves
 * (F-ORG-011 — a delegate can never widen or pass on delegation), dedicate_ip
 * (F-ORG-001, the CGC public-domain dedication), F-ORG-003/004 board-election
 * administration, F-ORG-005 ownership transfer, F-ORG-006 conversion,
 * F-ORG-007 dissolution. Those stay the agent's alone.
 */
final class StaffTask
{
    public const PROFILE    = 'profile';
    public const MEMBERSHIP = 'membership';
    public const CONTRACTS  = 'contracts';
    public const DOCUMENTS  = 'documents';
    public const HIRING     = 'hiring';
    public const SHARES     = 'shares';

    /** Lane org-accounts (W-0641): connect, set the uses of, remove and read the use log of the organization's outside accounts. */
    public const CREDENTIALS = 'credentials';

    /** Lane post-org-join (W-0641, W-0642, W-0645): approve the organization's outside posts, schedule its broadcasts and manage its decks. */
    public const PUBLISHING = 'publishing';

    /** Lane civic-endorse (W-0700, operator correction 2026-12-14): endorse a bill, a law, a referendum, a petition or a chamber vote for the organization, and withdraw it. */
    public const ENDORSEMENTS = 'endorsements';

    /** W-1113: make and manage the assistants of the organization. */
    public const ASSISTANTS = 'assistants';

    /** @var list<string> the fixed, allowlisted buckets a grant may name. */
    public const BUCKETS = [
        self::PROFILE,
        self::MEMBERSHIP,
        self::CONTRACTS,
        self::DOCUMENTS,
        self::HIRING,
        self::SHARES,
        self::CREDENTIALS, // lane org-accounts (W-0641)
        self::PUBLISHING, // lane post-org-join
        self::ENDORSEMENTS, // lane civic-endorse
        self::ASSISTANTS, // W-1113
    ];

    /**
     * The bucket an F-ORG-001 / F-ORG-008 action falls under, or null when the
     * action is NOT delegable (reassign_agent, dedicate_ip) or is unknown. A
     * null result routes the caller to the agent-only path.
     */
    public static function bucketForAction(string $action): ?string
    {
        return match ($action) {
            'update_profile', 'update_settings'    => self::PROFILE,
            'accept_member', 'decline_member'      => self::MEMBERSHIP,
            'countersign_contract', 'void_contract' => self::CONTRACTS,
            'manage_document_package'              => self::DOCUMENTS,
            'issue_shares'                         => self::SHARES,
            default                                => null,
        };
    }

    public static function isBucket(string $task): bool
    {
        return in_array($task, self::BUCKETS, true);
    }
}
