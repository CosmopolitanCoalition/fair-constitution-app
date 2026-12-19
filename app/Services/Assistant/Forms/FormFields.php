<?php

namespace App\Services\Assistant\Forms;

use App\Domain\Forms\FormRegistry;

/**
 * W-0595 - the field list of each constitutional form the assistant can help file.
 *
 * Each entry was written from the form handler's own checks (app/Domain/Forms/Handlers) and
 * the service the handler calls. An entry lists only fields the handler reads. Where the page
 * of a form offers more than this list, the entry says so in "note" and the list stays narrow.
 * A form with no entry here is "not covered": the general filing tool refuses it and names
 * the page.
 *
 * One field is: name, type, required, label, source, and when needed: choices, must_be,
 * needed_when, needed_unless.
 *
 *   type     text      one line the person says or types
 *            longtext  a longer text
 *            id        the id of one item (a petition, an election, an organization)
 *            uuid      an id the handler checks to be a UUID
 *            boolean   yes or no
 *            choice    one value of "choices"
 *            list      several ids or short words
 *   source   typed     the person says or types it
 *            in_front  the item on the page in front of the person
 *            choice    one of a fixed list
 *   must_be        the one value the handler accepts (a consent that must be yes)
 *   needed_when    the field is required when another field holds one of the given values
 *   needed_unless  the field is required unless the named field is given
 *
 * The assistant:form-coverage command prints this list beside the form registry.
 */
class FormFields
{
    /**
     * Field names that carry a secret, a key or a ballot choice. A form with such a field is
     * never filed by the general tool, and a value under such a name is never accepted.
     */
    public const SECRET_NAMES = [
        'password', 'password_confirmation', 'current_password', 'password_hash', 'remember_token',
        'token', 'secret', 'key', 'api_key', 'private_key', 'passkey', 'recovery_code',
        'rankings', 'choice', 'ballot', 'answers',
    ];

    /**
     * A name is also secret when one of its words is a secret word, or when its last word is
     * "key" or "keys". This covers every spelling of an answer key without naming it here.
     */
    private const SECRET_WORDS = '/(^|_)(password|secret|token|passkey|ballot|rankings?|answers?)(_|$)|(^|_)keys?$/';

    /**
     * Forms the general tool never files, with the reason in plain words.
     * A system-only form is found from its handler and needs no row here.
     */
    public const REFUSED = [
        'F-IND-001' => 'An account is made on the sign-up page. It needs a password, and the assistant never takes a password.',
        'F-IND-002' => 'Account and profile details are changed on your profile page.',
        'F-IND-005' => 'A location check is sent by your device. It cannot be typed or spoken.',
        'F-IND-007' => 'A ballot is secret. You mark it yourself on the ballot page.',
        'F-IND-008' => 'A referendum vote is secret. It goes through its own ballot card, or you cast it on the ballot page.',
        'F-ORG-010' => 'A board chair ballot is a ranked ballot. You mark it yourself on the board page.',
        'F-EDU-001' => 'A training check is answered by you on the lesson page.',
    ];

    /** The kinds of place a form belongs to. */
    public const PLACES = ['community', 'organization', 'court', 'personal'];

    private const BLANK = ['name' => '', 'type' => 'text', 'required' => false, 'label' => '', 'source' => 'typed'];

    /**
     * The covered forms. "place" says where the form belongs. "note" says what the page of the
     * form offers beyond this list.
     */
    private const FORMS = [
        'F-IND-003' => ['place' => 'community', 'fields' => [
            ['name' => 'jurisdiction_id', 'type' => 'uuid', 'required' => true, 'label' => 'Community you live in', 'source' => 'in_front'],
            ['name' => 'ping_consent', 'type' => 'boolean', 'required' => true, 'must_be' => true, 'label' => 'You agree that your device sends its location to check your residency', 'source' => 'typed'],
        ]],
        'F-IND-004' => ['place' => 'community', 'fields' => [
            ['name' => 'jurisdiction_id', 'type' => 'id', 'required' => false, 'label' => 'Community', 'source' => 'in_front'],
        ]],
        'F-IND-009' => ['place' => 'community', 'note' => 'A petition that changes a setting, or that covers more than one community, is made on the petition page.', 'fields' => [
            ['name' => 'jurisdiction_id', 'type' => 'id', 'required' => true, 'label' => 'Community', 'source' => 'in_front'],
            ['name' => 'title', 'type' => 'text', 'required' => true, 'label' => 'Title of the petition', 'source' => 'typed'],
            ['name' => 'law_text', 'type' => 'longtext', 'required' => true, 'label' => 'Text of the law that voters would approve', 'source' => 'typed'],
            ['name' => 'act_type', 'type' => 'choice', 'required' => true, 'choices' => ['ordinary', 'supermajority'], 'label' => 'Kind of act', 'source' => 'choice'],
        ]],
        'F-IND-010' => ['place' => 'community', 'fields' => [
            ['name' => 'petition_id', 'type' => 'id', 'required' => true, 'label' => 'Petition', 'source' => 'in_front'],
            ['name' => 'revoke', 'type' => 'boolean', 'required' => false, 'label' => 'Take your signature back', 'source' => 'typed'],
        ]],
        'F-IND-011' => ['place' => 'community', 'note' => 'For the board election of an organization the residency line is not used.', 'fields' => [
            ['name' => 'election_id', 'type' => 'id', 'required' => true, 'label' => 'Election', 'source' => 'in_front'],
            ['name' => 'residency_attested', 'type' => 'boolean', 'required' => true, 'must_be' => true, 'label' => 'You confirm that you live in the community of this election', 'source' => 'typed'],
            ['name' => 'platform_statement', 'type' => 'longtext', 'required' => false, 'label' => 'Your statement to voters', 'source' => 'typed'],
            ['name' => 'position_tags', 'type' => 'list', 'required' => false, 'label' => 'Short words for your positions', 'source' => 'typed'],
        ]],
        'F-IND-012' => ['place' => 'community', 'note' => 'A household is registered from the household page.', 'fields' => [
            ['name' => 'name', 'type' => 'text', 'required' => true, 'label' => 'Name of the organization', 'source' => 'typed'],
            ['name' => 'type', 'type' => 'choice', 'required' => true, 'choices' => ['political_party', 'business', 'nonprofit', 'informal'], 'label' => 'Kind of organization', 'source' => 'choice'],
            ['name' => 'jurisdiction_id', 'type' => 'id', 'required' => true, 'label' => 'Community it is registered in', 'source' => 'in_front'],
            ['name' => 'structure', 'type' => 'choice', 'required' => false, 'choices' => ['stock', 'partnership', 'equal_partnership', 'member_owned', 'worker_owned', 'nonprofit'], 'label' => 'How it is owned', 'source' => 'choice'],
            ['name' => 'purpose', 'type' => 'text', 'required' => false, 'label' => 'Purpose', 'source' => 'typed'],
            ['name' => 'description', 'type' => 'longtext', 'required' => false, 'label' => 'Description', 'source' => 'typed'],
        ]],
        'F-IND-013' => ['place' => 'organization', 'fields' => [
            ['name' => 'organization_id', 'type' => 'id', 'required' => true, 'label' => 'Organization you ask to join', 'source' => 'in_front'],
        ]],
        'F-IND-014' => ['place' => 'organization', 'note' => 'Work for a public department is registered on the department page.', 'fields' => [
            ['name' => 'employer_id', 'type' => 'id', 'required' => true, 'label' => 'Organization you work for', 'source' => 'in_front'],
            ['name' => 'contract_terms', 'type' => 'longtext', 'required' => false, 'label' => 'Terms of your work agreement', 'source' => 'typed'],
        ]],
        'F-IND-015' => ['place' => 'court', 'fields' => [
            ['name' => 'judiciary_id', 'type' => 'id', 'required' => true, 'label' => 'Court you register with', 'source' => 'in_front'],
            ['name' => 'qualifications_note', 'type' => 'longtext', 'required' => false, 'label' => 'A note about your experience', 'source' => 'typed'],
        ]],
        'F-IND-019' => ['place' => 'organization', 'fields' => [
            ['name' => 'posting_id', 'type' => 'id', 'required' => true, 'label' => 'Work posting', 'source' => 'in_front'],
            ['name' => 'note', 'type' => 'longtext', 'required' => false, 'label' => 'A note to the one who posted the work', 'source' => 'typed'],
        ]],
        'F-IND-020' => ['place' => 'personal', 'note' => 'A change to one clause is proposed on the agreement page.', 'fields' => [
            ['name' => 'action', 'type' => 'choice', 'required' => true, 'choices' => ['create_agreement', 'sign_agreement', 'accept_redline', 'reject_redline', 'withdraw_redline'], 'label' => 'What you do', 'source' => 'choice'],
            ['name' => 'title', 'type' => 'text', 'required' => false, 'needed_when' => ['action' => ['create_agreement']], 'label' => 'Title of the agreement', 'source' => 'typed'],
            ['name' => 'terms', 'type' => 'longtext', 'required' => false, 'needed_when' => ['action' => ['create_agreement']], 'label' => 'Terms of the agreement', 'source' => 'typed'],
            ['name' => 'signers', 'type' => 'list', 'required' => false, 'needed_when' => ['action' => ['create_agreement']], 'label' => 'The other people who sign', 'source' => 'in_front'],
            ['name' => 'agreement_id', 'type' => 'id', 'required' => false, 'needed_when' => ['action' => ['sign_agreement']], 'label' => 'Agreement', 'source' => 'in_front'],
            ['name' => 'redline_id', 'type' => 'id', 'required' => false, 'needed_when' => ['action' => ['accept_redline', 'reject_redline', 'withdraw_redline']], 'label' => 'Proposed change', 'source' => 'in_front'],
        ]],
        'F-IND-025' => ['place' => 'community', 'fields' => [
            ['name' => 'candidacy_id', 'type' => 'id', 'required' => true, 'label' => 'Candidate you endorse', 'source' => 'in_front'],
            ['name' => 'statement', 'type' => 'longtext', 'required' => false, 'label' => 'Your words of support', 'source' => 'typed'],
            ['name' => 'is_public', 'type' => 'boolean', 'required' => false, 'label' => 'Show your endorsement in public', 'source' => 'typed'],
        ]],
        'F-IND-026' => ['place' => 'community', 'fields' => [
            ['name' => 'candidacy_id', 'type' => 'id', 'required' => true, 'label' => 'Candidate whose endorsement you take back', 'source' => 'in_front'],
        ]],
        'F-IND-027' => ['place' => 'court', 'fields' => [
            ['name' => 'case_id', 'type' => 'id', 'required' => true, 'label' => 'Case you appeal', 'source' => 'in_front'],
            ['name' => 'grounds', 'type' => 'longtext', 'required' => true, 'label' => 'Grounds: the error in law or in the case', 'source' => 'typed'],
            ['name' => 'statement', 'type' => 'longtext', 'required' => false, 'label' => 'More that the court should read', 'source' => 'typed'],
        ]],
        'F-CAN-001' => ['place' => 'community', 'fields' => [
            ['name' => 'candidacy_id', 'type' => 'id', 'required' => true, 'label' => 'Your candidacy', 'source' => 'in_front'],
            ['name' => 'platform_statement', 'type' => 'longtext', 'required' => false, 'label' => 'Your statement to voters', 'source' => 'typed'],
            ['name' => 'position_tags', 'type' => 'list', 'required' => false, 'label' => 'Short words for your positions', 'source' => 'typed'],
        ]],
        'F-CAN-002' => ['place' => 'community', 'fields' => [
            ['name' => 'candidacy_id', 'type' => 'id', 'required' => true, 'label' => 'Your candidacy', 'source' => 'in_front'],
            ['name' => 'organization_id', 'type' => 'id', 'required' => true, 'label' => 'Organization you ask', 'source' => 'in_front'],
            ['name' => 'message', 'type' => 'longtext', 'required' => false, 'label' => 'Your message to the organization', 'source' => 'typed'],
        ]],
        'F-CAN-003' => ['place' => 'community', 'fields' => [
            ['name' => 'candidacy_id', 'type' => 'id', 'required' => true, 'label' => 'Candidacy you withdraw', 'source' => 'in_front'],
        ]],
        'F-ORG-009' => ['place' => 'organization', 'fields' => [
            ['name' => 'action', 'type' => 'choice', 'required' => true, 'choices' => ['propose', 'consent'], 'label' => 'What you do', 'source' => 'choice'],
            ['name' => 'organization_id', 'type' => 'id', 'required' => false, 'needed_when' => ['action' => ['propose']], 'label' => 'Organization', 'source' => 'in_front'],
            ['name' => 'to_structure', 'type' => 'choice', 'required' => false, 'needed_when' => ['action' => ['propose']], 'choices' => ['stock', 'partnership', 'equal_partnership', 'member_owned', 'worker_owned', 'nonprofit'], 'label' => 'New way it is owned', 'source' => 'choice'],
            ['name' => 'restructure_id', 'type' => 'id', 'required' => false, 'needed_when' => ['action' => ['consent']], 'label' => 'Proposal you agree to', 'source' => 'in_front'],
        ]],
        // Rulings of 2026-12-19 (voice-ballot-kinds: the assistant acts for its person in any act the person may do).
        // The four forms added that day, each from its handler's own checks.
        'F-LEG-051' => ['place' => 'community', 'fields' => [
            ['name' => 'legislature_id', 'type' => 'id', 'required' => true, 'label' => 'Your legislature', 'source' => 'in_front'],
            ['name' => 'order_id', 'type' => 'id', 'required' => true, 'label' => 'Executive order the vote would strike', 'source' => 'in_front'],
            ['name' => 'reason', 'type' => 'longtext', 'required' => true, 'label' => 'Reason to strike the order', 'source' => 'typed'],
        ]],
        'F-LEG-052' => ['place' => 'community', 'fields' => [
            ['name' => 'bill_id', 'type' => 'id', 'required' => true, 'label' => 'Bill', 'source' => 'in_front'],
            ['name' => 'action', 'type' => 'choice', 'required' => true, 'choices' => ['read', 'pass', 'object'], 'label' => 'What you do with the next reading: read it, move past it, or object to moving past it', 'source' => 'choice'],
        ]],
        'F-SPK-011' => ['place' => 'community', 'fields' => [
            ['name' => 'motion_id', 'type' => 'id', 'required' => true, 'label' => 'Motion that waits for its vote', 'source' => 'in_front'],
            ['name' => 'closes_at', 'type' => 'text', 'required' => false, 'label' => 'Day and time the vote closes', 'source' => 'typed'],
        ]],
        'F-SPK-012' => ['place' => 'community', 'fields' => [
            ['name' => 'vote_id', 'type' => 'id', 'required' => true, 'label' => 'Floor vote you close', 'source' => 'in_front'],
        ]],
        'F-SOC-001' => ['place' => 'community', 'fields' => [
            ['name' => 'jurisdiction_id', 'type' => 'id', 'required' => true, 'label' => 'Community', 'source' => 'in_front'],
            ['name' => 'body', 'type' => 'longtext', 'required' => true, 'label' => 'What you write', 'source' => 'typed'],
            ['name' => 'space_type', 'type' => 'choice', 'required' => false, 'choices' => ['public_square', 'halls'], 'label' => 'Where it is posted', 'source' => 'choice'],
            ['name' => 'subforum_id', 'type' => 'id', 'required' => false, 'label' => 'Section', 'source' => 'in_front'],
            ['name' => 'thread_id', 'type' => 'id', 'required' => false, 'label' => 'Thread you answer in', 'source' => 'in_front'],
            ['name' => 'title', 'type' => 'text', 'required' => false, 'needed_unless' => 'thread_id', 'label' => 'Title of the new thread', 'source' => 'typed'],
        ]],
    ];

    /**
     * The entry of one covered form, with every field in full shape, or null when not covered.
     *
     * @return array{id: string, name: string, place: string, note: ?string, fields: list<array<string, mixed>>}|null
     */
    public static function for(string $formId): ?array
    {
        $form = self::FORMS[$formId] ?? null;
        if ($form === null || ! isset(FormRegistry::FORMS[$formId])) {
            return null;
        }
        $fields = [];
        foreach ($form['fields'] as $f) {
            $fields[] = $f + self::BLANK + ['choices' => null, 'must_be' => null, 'needed_when' => null, 'needed_unless' => null];
        }

        return ['id' => $formId, 'name' => (string) FormRegistry::FORMS[$formId]['name'], 'place' => (string) $form['place'],
            'note' => $form['note'] ?? null, 'fields' => $fields];
    }

    /** @return list<string> the ids of the covered forms */
    public static function covered(): array
    {
        return array_keys(self::FORMS);
    }

    /**
     * Why the general tool never files this form, or null when it may.
     * The reasons: a row in REFUSED, a system-only handler, or a field that carries a secret.
     */
    public static function refusal(string $formId): ?string
    {
        if (isset(self::REFUSED[$formId])) {
            return self::REFUSED[$formId];
        }
        if (self::gate($formId)['system']) {
            return 'That form is filed by the system. A person does not file it.';
        }
        foreach ((self::FORMS[$formId]['fields'] ?? []) as $f) {
            if (self::secret((string) $f['name'])) {
                return 'That form carries a secret value. You file it yourself on its page.';
            }
        }

        return null;
    }

    /** True when a field name carries a secret, a key or a ballot choice. */
    public static function secret(string $name): bool
    {
        $name = strtolower(trim($name));

        return in_array($name, self::SECRET_NAMES, true) || preg_match(self::SECRET_WORDS, $name) === 1;
    }

    /**
     * What the form engine checks before a handler runs: the roles of the handler (one is
     * enough, none means no role is needed), whether only the system files it, and whether
     * the form has a handler at all. The handler is read without being built, so no service
     * and no database is touched.
     *
     * @return array{handler: bool, system: bool, roles: list<string>}
     */
    public static function gate(string $formId): array
    {
        $class = FormRegistry::handlerFor($formId);
        if ($class === null) {
            return ['handler' => false, 'system' => false, 'roles' => array_values(FormRegistry::FORMS[$formId]['roles'] ?? [])];
        }
        try {
            $handler = (new \ReflectionClass($class))->newInstanceWithoutConstructor();

            return ['handler' => true, 'system' => (bool) $handler->systemOnly(), 'roles' => array_values($handler->requiredRoles())];
        } catch (\Throwable) {
            // A handler that cannot be read this way is listed by the roles of the registry.
            return ['handler' => true, 'system' => false, 'roles' => array_values(FormRegistry::FORMS[$formId]['roles'] ?? [])];
        }
    }

    /**
     * Every form of the registry with its coverage, for the coverage command.
     * status is one of: covered, refused, no_handler, not_covered.
     *
     * @return list<array{id: string, name: string, status: string, reason: ?string, roles: list<string>, fields: list<array<string, mixed>>}>
     */
    public static function coverage(): array
    {
        $out = [];
        foreach (FormRegistry::FORMS as $id => $meta) {
            $gate = self::gate($id);
            $refusal = self::refusal($id);
            $entry = self::for($id);
            $status = match (true) {
                $refusal !== null => 'refused',
                ! $gate['handler'] => 'no_handler',
                $entry !== null => 'covered',
                default => 'not_covered',
            };
            $out[] = ['id' => $id, 'name' => (string) $meta['name'], 'status' => $status, 'reason' => $refusal,
                'roles' => $gate['roles'], 'fields' => $status === 'covered' ? $entry['fields'] : []];
        }

        return $out;
    }
}
