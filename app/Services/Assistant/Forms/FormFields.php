<?php

namespace App\Services\Assistant\Forms;

use App\Domain\Forms\FormRegistry;

/**
 * W-0595 - the field list of each constitutional form the assistant can help file.
 *
 * Two sources, one shape (lane N1, rulings of 2026-12-19: the assistant acts for its person in
 * any act the person may do):
 *
 *   FORMS    entries written by hand from the handler's own checks. A hand entry wins.
 *   derived  the list of every other form, read from the code that files it: the keys the
 *            handler of the form reads, whether the handler refuses the filing without a key,
 *            the fixed values it accepts, the action a key belongs to, and the type the page
 *            of the form sends. scripts/assistant/derive_form_fields.mjs writes it to
 *            derived_fields.php; tests/js/derivedFormFields.test.mjs fails when a handler
 *            changed and the file was not written again. HINTS corrects one field of a
 *            derived list (a plain label, a choice list) without a second hand list.
 *
 * An entry lists only fields the handler reads. A form with no entry is "not covered": the
 * general filing tool refuses it and names the page. A form that stays without a tool has its
 * reason of law or safety in REFUSED.
 *
 * One field is: name, type, required, label, source, and when needed: choices, must_be,
 * needed_when, needed_unless, only_when, sure.
 *
 *   type     text      one line the person says or types
 *            longtext  a longer text
 *            id        the id of one item (a petition, an election, an organization)
 *            uuid      an id the handler checks to be a UUID
 *            boolean   yes or no
 *            choice    one value of "choices"
 *            list      several ids or short words
 *            number    a number
 *            object    a structured value: rows of an agenda, lines of a budget
 *   source   typed     the person says or types it
 *            in_front  the item on the page in front of the person
 *            choice    one of a fixed list
 *   must_be        the one value the handler accepts (a consent that must be yes)
 *   needed_when    the field is required when another field holds one of the given values
 *   needed_unless  the field is required unless the named field is given
 *   only_when      the field belongs to the given values of another field (the action of the form)
 *   sure           false for a derived field: the code read says the handler asks for it, and the
 *                  person may still say "leave it out". The form engine then decides.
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
        'F-IND-005' => 'A location check is sent by your device. It cannot be typed or spoken.',
        'F-IND-007' => 'The general form tool does not file a ballot, because a ballot is secret. Your ballot has its own card: say "cast my ballot". You can also mark it yourself on the ballot page.',
        'F-IND-008' => 'The general form tool does not file a referendum ballot, because the ballot is secret. It has its own card: say "cast my referendum ballot". You can also mark it yourself on the ballot page.',
        'F-ORG-010' => 'The general form tool does not file a ranked ballot. The board chair ballot has its own card: say "cast my board chair ballot". You can also mark it yourself on the board page.',
        'F-EDU-001' => 'A training check is answered by you on the lesson page.',
        // Lane N1: the forms that stay without a tool, each with its reason of law or safety.
        'F-LEG-010' => 'Your order of committees is a ranking. The assistant never carries a ranking outside the ballot path, so no ballot order can pass through this tool. You set it in the committee preference guide or on its page.',
        'F-ELB-008' => 'A district is drawn on the map. A boundary cannot be typed or spoken, and a wrong shape changes who votes where.',
        'F-LEG-020' => 'This consent is given by your floor vote. No separate filing exists, so that one vote is counted once.',
        'F-LEG-021' => 'This consent is given by your floor vote. No separate filing exists, so that one vote is counted once.',
        'F-SOC-002' => 'Testimony is carried into the record from the hall where you gave it, with the proof of the room. It is not typed a second time.',
    ];

    /** The file the derived lists are read from. */
    public const DERIVED = __DIR__.'/derived_fields.php';

    /**
     * Corrections to a derived list: a plain label, a choice list, a field to leave out.
     * 'fields' => name => the values that replace the derived values. 'drop' => names the person never gives.
     * 'note' => what the page of the form offers beyond the list.
     */
    private const HINTS = [
        // Work row W-0711: the areas are rows (a name and its places), chosen on the maps page of the holder.
        'F-LEG-054' => ['note' => 'You choose the areas and their places on the maps page of the court, the legislature or the place.', 'fields' => [
            'holder_type' => ['type' => 'choice', 'source' => 'choice', 'required' => true, 'sure' => true, 'choices' => ['legislature', 'judiciary', 'place'], 'label' => 'Whose map it is'],
            'holder_id' => ['required' => true, 'label' => 'Court, legislature or place that holds the map'], 'name' => ['required' => true, 'label' => 'Name of the map'],
            'purpose' => ['type' => 'text', 'required' => true, 'label' => 'Purpose of the map'], 'description' => ['label' => 'More about the map'],
            'areas' => ['type' => 'object', 'required' => true, 'sure' => true, 'label' => 'Areas, each with a name and its places']]],
        'F-ORG-015' => ['note' => 'You choose the areas and their places on the maps page of the organization.', 'fields' => [
            'organization_id' => ['required' => true, 'label' => 'Organization that holds the map'], 'name' => ['required' => true, 'label' => 'Name of the map'],
            'purpose' => ['type' => 'text', 'required' => true, 'label' => 'Purpose of the map'], 'description' => ['label' => 'More about the map'],
            'areas' => ['type' => 'object', 'required' => true, 'sure' => true, 'label' => 'Areas, each with a name and its places']]],
        'F-LEG-017' => ['fields' => ['subject' => ['label' => 'Subject, when the act creates a court for one subject beside the general court']]],
        'F-LEG-044' => ['fields' => ['judiciary_id' => ['label' => 'Court to dissolve, when the place has more than one']]],
        'F-LEG-004' => ['fields' => ['vote_id' => ['label' => 'Floor vote'], 'value' => ['type' => 'choice', 'source' => 'choice', 'required' => true, 'sure' => true, 'choices' => ['yes', 'no', 'abstain'], 'label' => 'Your vote'], 'explanation' => ['label' => 'Your reason, for the record']]],
        'F-LEG-005' => ['fields' => ['vote_id' => ['label' => 'Committee vote'], 'value' => ['type' => 'choice', 'source' => 'choice', 'required' => true, 'sure' => true, 'choices' => ['yes', 'no', 'abstain'], 'label' => 'Your vote'], 'explanation' => ['label' => 'Your reason, for the record']]],
        'F-SPK-004' => ['fields' => ['vote_id' => ['label' => 'Tied vote'], 'value' => ['type' => 'choice', 'source' => 'choice', 'required' => true, 'sure' => true, 'choices' => ['yes', 'no'], 'label' => 'Your tie-breaking vote'], 'explanation' => ['label' => 'Your reason, for the record']]],
        'F-LEG-001' => ['fields' => ['legislature_id' => ['label' => 'Legislature whose oath you take']]],
        'F-LEG-002' => ['fields' => ['session_id' => ['label' => 'Session you attend'], 'committee_id' => ['label' => 'Committee you are present at today, in place of a session']]],
        'F-LEG-007' => ['fields' => ['target_vote_id' => ['label' => 'Open floor vote the motion ends or moves', 'source' => 'in_front'], 'target_closes_at' => ['type' => 'text', 'label' => 'New day and time that vote closes, when the motion moves it']]],
        'F-LEG-003' => ['fields' => ['law_text' => ['label' => 'Text of the bill'], 'act_type' => ['label' => 'Kind of act'], 'scope_judiciary_id' => ['label' => 'Court that hears a challenge to it'], 'scale' => ['label' => 'Communities it applies to'], 'effective_at' => ['label' => 'Day it takes effect']]],
        'F-LEG-006' => ['fields' => ['body' => ['label' => 'Your statement for the public record']]],
        'F-JDG-011' => ['fields' => ['case_id' => ['label' => 'Case whose hearing you open']]],
        'F-JDG-012' => ['fields' => ['case_id' => ['label' => 'Case you send to deliberation']]],
        'F-JDG-013' => ['fields' => ['case_id' => ['label' => 'Case you dismiss'], 'reason' => ['label' => 'Reason, named in the public record']]],
        'F-JDG-014' => ['fields' => ['ruling' => ['label' => 'Your ruling'], 'ruling_reason' => ['label' => 'Reason for the ruling'], 'filing_kind' => ['label' => 'What you rule on'], 'references_filing_id' => ['label' => 'Filing you rule on']]],
        'F-JDG-015' => ['fields' => ['case_id' => ['label' => 'Case you judge'], 'outcome' => ['required' => true, 'label' => 'Outcome you vote for'], 'reason' => ['label' => 'Your written reason']]],
        'F-JDG-017' => ['fields' => ['case_id' => ['label' => 'Case'], 'witness_name' => ['label' => 'Name of the witness'], 'body' => ['label' => 'What the witness said'], 'witness_user_id' => ['label' => 'Account of the witness, when the witness has one']]],
        'F-ORG-012' => ['fields' => [
            'action' => ['label' => 'What you do: propose a motion, vote on one, close one, or set the rules of a household'],
            'body_type' => ['label' => 'Kind of body: the board, the members or the household'],
            'body_id' => ['label' => 'Body that decides'],
            'text' => ['label' => 'Text of the motion', 'needed_when' => ['action' => ['propose']]],
            'motion_id' => ['label' => 'Motion', 'needed_when' => ['action' => ['vote', 'close']]],
            'value' => ['label' => 'Your vote', 'needed_when' => ['action' => ['vote']]],
        ]],
        // Work row W-0910: the market by typed and spoken words. The handler finds the currency of this world when none is named.
        'F-IND-022' => ['note' => 'The market page shows what is offered and what each thing costs.', 'fields' => [
            'action' => ['label' => 'What you do: list a thing for sale, order a thing, or settle an order as its seller'],
            'currency_id' => ['required' => false, 'label' => 'Currency, when it is not the currency of this world'],
            'title' => ['label' => 'Name of what you offer'],
            'kind' => ['label' => 'Kind: good or service'],
            'price' => ['label' => 'Price of one'],
            'asset_id' => ['label' => 'Registered thing you sell'],
            'quantity' => ['label' => 'How many'],
            'listing_id' => ['label' => 'Listing you order from'],
            'order_id' => ['label' => 'Order you settle'],
        ]],
        // Work row W-0910: the share exchange, transfers, things and share issuance in plain words. The engine still checks every value.
        'F-IND-021' => ['note' => 'The exchange page lists the open offers of shares.', 'fields' => [
            'action' => ['label' => 'What you do: offer shares for sale, buy shares from an offer, or cancel your offer'],
            'organization_id' => ['label' => 'Organization whose shares you offer', 'needed_when' => ['action' => ['offer_shares']]],
            'units' => ['label' => 'How many shares', 'needed_when' => ['action' => ['offer_shares']]],
            'price_per_unit' => ['label' => 'Price of one share', 'needed_when' => ['action' => ['offer_shares']]],
            'offer_id' => ['label' => 'Offer you buy from or cancel', 'needed_when' => ['action' => ['buy_shares', 'cancel_offer']]],
        ]],
        'F-IND-023' => ['note' => 'The wallet page shows your balance and your shared ledgers.', 'fields' => [
            'action' => ['type' => 'choice', 'source' => 'choice', 'required' => false, 'choices' => ['transfer', 'dues', 'joint_open', 'joint_propose', 'joint_approve'],
                'label' => 'What you do: send money, pay the dues of your organization, open a shared ledger, propose a payment from one, or approve one. Left out, you send money'],
            'to_account_id' => ['required' => false, 'label' => 'Account you send to', 'needed_when' => ['action' => ['transfer', 'joint_propose']], 'needed_unless' => 'action'],
            'amount' => ['required' => false, 'label' => 'How much', 'needed_when' => ['action' => ['transfer', 'joint_propose']], 'needed_unless' => 'action'],
            'organization_id' => ['required' => false, 'label' => 'Organization whose dues you pay', 'needed_when' => ['action' => ['dues']], 'only_when' => ['action' => ['dues']]],
            'currency_id' => ['required' => false, 'label' => 'Currency, when it is not the currency of this world'],
            'name' => ['required' => false, 'label' => 'Name of the shared ledger', 'needed_when' => ['action' => ['joint_open']], 'only_when' => ['action' => ['joint_open']]],
            'memo' => ['label' => 'Note that goes with the payment'],
            'ledger_id' => ['label' => 'Shared ledger', 'needed_when' => ['action' => ['joint_propose']], 'only_when' => ['action' => ['joint_propose']]],
            'movement_id' => ['label' => 'Proposed payment you approve', 'needed_when' => ['action' => ['joint_approve']], 'only_when' => ['action' => ['joint_approve']]],
            'party_account_ids' => ['label' => 'Accounts that share the ledger', 'only_when' => ['action' => ['joint_open']]],
            'purpose' => ['label' => 'What the shared ledger is for', 'only_when' => ['action' => ['joint_open']]],
            'approval_rule' => ['label' => 'Who must approve a payment: all, or a majority', 'only_when' => ['action' => ['joint_open']]],
            'public' => ['label' => 'Shown to the public', 'only_when' => ['action' => ['joint_open']]],
        ]],
        'F-IND-024' => ['note' => 'The things page lists what you registered and what you hold.', 'fields' => [
            'name' => ['required' => false, 'label' => 'Name of the thing you register', 'needed_unless' => 'asset_id'],
            'currency_id' => ['required' => false, 'label' => 'Currency, when it is not the currency of this world'],
            'asset_id' => ['label' => 'Registered thing you give to another account'],
            'to_account_id' => ['label' => 'Account you give it to', 'needed_unless' => 'name'],
            'quantity' => ['label' => 'How many'],
            'kind' => ['label' => 'Kind: physical or virtual'],
            'description' => ['label' => 'Description'],
            'attributes' => ['label' => 'Other facts about the thing'],
            'origin' => ['label' => 'Where it came from, for example crafted'],
            'jurisdiction_id' => ['label' => 'Community it is registered in'],
        ]],
        'F-ORG-008' => ['note' => 'The organization page shows who holds its shares.', 'fields' => [
            'action' => ['type' => 'choice', 'source' => 'choice', 'choices' => ['issue_shares'], 'label' => 'What you do: issue new shares'],
            'organization_id' => ['label' => 'Organization that issues the shares'],
            'holder_type' => ['label' => 'Who receives them: a person or an organization'],
            'holder_id' => ['label' => 'Person or organization that receives them'],
            'units' => ['label' => 'How many shares'],
        ]],
        'F-ADV-001' => ['drop' => ['filed_by_user_id']],
        'F-IND-017' => ['drop' => ['filed_by_user_id']],
    ];

    /** @var array<string, array<string, mixed>>|null the derived lists, read once */
    private static ?array $derived = null;

    /**
     * Names that end in "key" and name a public item: the setting a bill changes, the step of a closing,
     * the lesson of a training. They carry no secret. Every other name that ends in "key" stays secret.
     */
    public const PUBLIC_KEYS = ['setting_key', 'targets_setting_key', 'step_key', 'track_key', 'module_key'];

    /** The kinds of place a form belongs to. */
    public const PLACES = ['community', 'organization', 'court', 'personal'];

    private const BLANK = ['name' => '', 'type' => 'text', 'required' => false, 'label' => '', 'source' => 'typed'];

    /**
     * The covered forms. "place" says where the form belongs. "note" says what the page of the
     * form offers beyond this list.
     */
    private const FORMS = [
        // Lane N1: the profile form. The handler takes these fields and no sign-in detail (ProfileManagement).
        'F-IND-002' => ['place' => 'personal', 'note' => 'Who sees your profile, your languages and your message choices are set on your profile page.', 'fields' => [
            ['name' => 'display_name', 'type' => 'text', 'required' => false, 'label' => 'Name shown to others', 'source' => 'typed'],
            ['name' => 'handle', 'type' => 'text', 'required' => false, 'label' => 'Your short public name', 'source' => 'typed'],
            ['name' => 'bio', 'type' => 'longtext', 'required' => false, 'label' => 'A few words about you', 'source' => 'typed'],
            ['name' => 'timezone', 'type' => 'text', 'required' => false, 'label' => 'Your time zone', 'source' => 'typed'],
        ]],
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
            ['name' => 'structure', 'type' => 'choice', 'required' => false, 'choices' => ['stock', 'partnership', 'equal_partnership', 'member_owned', 'worker_owned', 'nonprofit', 'employee_owned'], 'label' => 'How it is owned', 'source' => 'choice'],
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
        // Work row W-0700: a candidate, or a bill, a law, a referendum, a petition or a chamber vote (subject_type and
        // subject_id). CivicEndorsements holds the rules of the second kind, which is always public.
        'F-IND-025' => ['place' => 'community', 'fields' => [
            ['name' => 'candidacy_id', 'type' => 'id', 'required' => false, 'needed_unless' => 'subject_type', 'label' => 'Candidate you endorse', 'source' => 'in_front'],
            ['name' => 'subject_type', 'type' => 'choice', 'required' => false, 'choices' => ['bill', 'law', 'referendum', 'petition', 'chamber_vote'], 'label' => 'What you endorse, when it is not a candidate', 'source' => 'choice'],
            ['name' => 'subject_id', 'type' => 'id', 'required' => false, 'needed_when' => ['subject_type' => ['bill', 'law', 'referendum', 'petition', 'chamber_vote']], 'only_when' => ['subject_type' => ['bill', 'law', 'referendum', 'petition', 'chamber_vote']], 'label' => 'Item you endorse', 'source' => 'in_front'],
            ['name' => 'organization_id', 'type' => 'id', 'required' => false, 'only_when' => ['subject_type' => ['bill', 'law', 'referendum', 'petition', 'chamber_vote']], 'label' => 'Organization you endorse for, when you act for one', 'source' => 'in_front'],
            ['name' => 'statement', 'type' => 'longtext', 'required' => false, 'label' => 'Your words of support', 'source' => 'typed'],
            ['name' => 'is_public', 'type' => 'boolean', 'required' => false, 'label' => 'Show your endorsement in public', 'source' => 'typed'],
        ]],
        'F-IND-026' => ['place' => 'community', 'fields' => [
            ['name' => 'candidacy_id', 'type' => 'id', 'required' => false, 'needed_unless' => 'subject_type', 'label' => 'Candidate whose endorsement you take back', 'source' => 'in_front'],
            ['name' => 'subject_type', 'type' => 'choice', 'required' => false, 'choices' => ['bill', 'law', 'referendum', 'petition', 'chamber_vote'], 'label' => 'What you endorsed, when it is not a candidate', 'source' => 'choice'],
            ['name' => 'subject_id', 'type' => 'id', 'required' => false, 'needed_when' => ['subject_type' => ['bill', 'law', 'referendum', 'petition', 'chamber_vote']], 'only_when' => ['subject_type' => ['bill', 'law', 'referendum', 'petition', 'chamber_vote']], 'label' => 'Item whose endorsement you take back', 'source' => 'in_front'],
            ['name' => 'organization_id', 'type' => 'id', 'required' => false, 'only_when' => ['subject_type' => ['bill', 'law', 'referendum', 'petition', 'chamber_vote']], 'label' => 'Organization you act for, when you act for one', 'source' => 'in_front'],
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
            ['name' => 'to_structure', 'type' => 'choice', 'required' => false, 'needed_when' => ['action' => ['propose']], 'choices' => ['stock', 'partnership', 'equal_partnership', 'member_owned', 'worker_owned', 'nonprofit', 'employee_owned'], 'label' => 'New way it is owned', 'source' => 'choice'],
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
            ['name' => 'action', 'type' => 'choice', 'required' => false, 'choices' => ['close', 'end', 'move'], 'label' => 'What you do: close a vote that is due, end an open vote now, or move its closing time', 'source' => 'choice'],
            ['name' => 'closes_at', 'type' => 'text', 'required' => false, 'label' => 'New day and time the vote closes, when you move it', 'source' => 'typed'],
        ]],
        'F-SPK-013' => ['place' => 'community', 'fields' => [
            ['name' => 'join', 'type' => 'list', 'required' => false, 'label' => 'Waiting questions you join into one', 'source' => 'in_front'],
            ['name' => 'order', 'type' => 'list', 'required' => false, 'label' => 'Waiting questions in the order you set, first to last', 'source' => 'in_front'],
        ]],
        'F-LEG-053' => ['place' => 'community', 'fields' => [
            ['name' => 'motion_id', 'type' => 'id', 'required' => true, 'label' => 'Waiting question you ask to be put to the vote', 'source' => 'in_front'],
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
        $form = self::raw($formId);
        if ($form === null || ! isset(FormRegistry::FORMS[$formId])) {
            return null;
        }
        $fields = [];
        foreach ($form['fields'] as $f) {
            $fields[] = \App\Support\Words::of($f, ['label', 'hint']) + self::BLANK + ['choices' => null, 'must_be' => null, 'needed_when' => null, 'needed_unless' => null, 'only_when' => null, 'sure' => true];
        }

        return ['id' => $formId, 'name' => \App\Support\Words::of((string) FormRegistry::FORMS[$formId]['name']), 'place' => (string) $form['place'],
            'note' => \App\Support\Words::of($form['note'] ?? null), 'derived' => ! isset(self::FORMS[$formId]), 'fields' => $fields];
    }

    /** @return list<string> the ids of the covered forms: a field list, and no reason that refuses the form */
    public static function covered(): array
    {
        $out = [];
        foreach (array_keys(FormRegistry::FORMS) as $id) {
            if (self::raw((string) $id) !== null && self::refusal((string) $id) === null) {
                $out[] = (string) $id;
            }
        }

        return $out;
    }

    /** @return list<string> the ids of the forms with a list written by hand */
    public static function byHand(): array
    {
        return array_keys(self::FORMS);
    }

    /** @return list<string> the codes a person chooses from in any form. The assistant says each one in words. */
    public static function choiceCodes(): array
    {
        $out = [];
        foreach (array_keys(FormRegistry::FORMS) as $id) {
            foreach (self::raw((string) $id)['fields'] ?? [] as $f) {
                array_push($out, ...array_filter((array) ($f['choices'] ?? []), 'strlen'));
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * The derived lists as the file holds them: form id => [place, handler, pages, fields].
     *
     * @return array<string, array<string, mixed>>
     */
    public static function derivedLists(): array
    {
        if (self::$derived === null) {
            $read = is_file(self::DERIVED) ? require self::DERIVED : [];
            self::$derived = is_array($read) ? $read : [];
        }

        return self::$derived;
    }

    /**
     * The list of one form before its fields get their full shape: the hand entry, or the derived
     * list with its hints. Null when the form has neither, or when the derived list is empty.
     *
     * A field with a secret name never reaches a derived list. When the handler needs that field,
     * the form is refused (refusal()). When the handler can do without it, the field is left out
     * and the note says that the page takes it.
     *
     * @return array{place: string, note?: ?string, fields: list<array<string, mixed>>}|null
     */
    private static function raw(string $formId): ?array
    {
        if (isset(self::FORMS[$formId])) {
            return self::FORMS[$formId];
        }
        $form = self::derivedLists()[$formId] ?? null;
        if (! is_array($form)) {
            return null;
        }
        $hint = self::HINTS[$formId] ?? [];
        $fields = [];
        $left = false;
        foreach ((array) ($form['fields'] ?? []) as $f) {
            $name = (string) ($f['name'] ?? '');
            if ($name === '' || in_array($name, (array) ($hint['drop'] ?? []), true)) {
                continue;
            }
            if (self::secret($name)) {
                $left = true;

                continue;
            }
            // A derived "required" is a reading of the code. The person may leave the field out; the engine decides.
            $fields[] = ((array) ($hint['fields'][$name] ?? [])) + $f + ['sure' => false];
        }
        if ($fields === []) {
            return null;
        }
        $note = $hint['note'] ?? ($left ? __('A ranking, a ballot choice or a key of this form is given on its page.') : null);

        return ['place' => in_array($form['place'] ?? null, self::PLACES, true) ? (string) $form['place'] : 'community', 'note' => $note, 'fields' => $fields];
    }

    /** True when the handler of a derived form needs a field with a secret name: the tool cannot file that form. */
    private static function needsSecret(string $formId): bool
    {
        if (isset(self::FORMS[$formId])) {
            return false;
        }
        foreach ((array) (self::derivedLists()[$formId]['fields'] ?? []) as $f) {
            if (self::secret((string) ($f['name'] ?? '')) && (! empty($f['required']) || ! empty($f['needed_when']))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Why the general tool never files this form, or null when it may.
     * The reasons: a row in REFUSED, a system-only handler, or a field that carries a secret.
     */
    public static function refusal(string $formId): ?string
    {
        if (isset(self::REFUSED[$formId])) {
            return __(self::REFUSED[$formId]);
        }
        if (self::gate($formId)['system']) {
            return __('That form is filed by the system. A person does not file it.');
        }
        foreach ((self::FORMS[$formId]['fields'] ?? []) as $f) {
            if (self::secret((string) $f['name'])) {
                return __('That form carries a secret value. You file it yourself on its page.');
            }
        }
        if (self::needsSecret($formId)) {
            return __('That form carries a secret value. You file it yourself on its page.');
        }

        return null;
    }

    /** True when a field name carries a secret, a key or a ballot choice. */
    public static function secret(string $name): bool
    {
        $name = strtolower(trim($name));
        if (in_array($name, self::PUBLIC_KEYS, true)) {
            return false;
        }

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
