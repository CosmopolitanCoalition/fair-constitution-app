<?php

namespace App\Services\Assistant\Forms;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Domain\Engine\TrainingRequired;
use App\Domain\Forms\FormRegistry;
use App\Models\User;
use App\Services\RoleService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0596 - the two general form tools of the assistant.
 *
 *   frm_forms_here  lists the forms the person's current roles allow.
 *   frm_file_form   files one form for the person, after the person approves the card.
 *
 * Both act as the person and hold nothing the person does not hold. The list is made with
 * the same role rule the form engine applies. A filing goes through ConstitutionalEngine::file
 * with the person as the filer, so every gate of a click applies: the role, the training, the
 * hardened rules and the handler's own checks. This class writes no table of any form.
 *
 * The filing tool is of the approval class. AssistantService runs it only from an approved
 * request, so file() is reached only after the person said yes to a card that shows every value.
 * The tool files only forms that have a field list (FormFields) and never a form with a secret
 * ballot or a key field. Lane N1: the field list of most forms is derived from the handler of the
 * form and the page that files it (FormFields, derived_fields.php), so one mechanism covers every family.
 */
class FormTools
{
    /** The id of the tool that lists the forms a person may file. */
    public const LIST_TOOL = 'frm_forms_here';

    /** The id of the tool that files one form. */
    public const FILE_TOOL = 'frm_file_form';

    /**
     * Lane N1: the forms that have a guided page of their own, with the name of that page. The page takes
     * the act by hand, and the same guide takes it by voice. A refused form (a ranking) names its page too.
     */
    public const GUIDES = [
        'F-IND-007' => ['title' => 'Your ballot', 'link' => '/elections/ranked-ballot'],
        'F-IND-008' => ['title' => 'Your ballot', 'link' => '/elections/ranked-ballot'],
        'F-IND-025' => ['title' => 'Endorse a candidate', 'link' => '/flows/endorse-candidate'],
        'F-ORG-010' => ['title' => 'Board chair vote', 'link' => '/flows/board-chair-vote'],
        'F-LEG-010' => ['title' => 'Committee preferences', 'link' => '/flows/committee-preferences'],
    ];

    /**
     * The guided page of the form the arguments name, or null.
     *
     * @param  array<string, mixed>  $args
     * @return array{title: string, link: string}|null
     */
    public static function page(array $args): ?array
    {
        $raw = trim((string) (is_scalar($args['form_id'] ?? null) ? $args['form_id'] : ''));
        // Work row W-0700: the guide of the endorsement form is the guide of a candidate. A bill has none.
        $values = is_array($args['values'] ?? null) ? $args['values'] : [];
        if (! self::blank($values['subject_type'] ?? null)) {
            return null;
        }

        return $raw !== '' && FormRegistry::exists($raw) ? \App\Support\Words::of(self::GUIDES[FormRegistry::canonical($raw)] ?? null) : null;
    }

    /**
     * The most characters of one typed value. The card shows every value in full, so the person
     * approves exactly what is filed. A longer text is filed on the page of the form.
     */
    private const VALUE_MAX = 10000;

    /**
     * The forms the person may file now, by the roles the person holds at this moment.
     * $args may carry "place": community, organization, court or personal, to keep the list
     * to the forms of what is in front of the person.
     *
     * @param  array<string, mixed>  $args
     * @return array{text: string, data: array<string, mixed>}
     */
    public function mayFile(string $userId, array $args = []): array
    {
        $place = strtolower(trim((string) ($args['place'] ?? '')));
        $place = in_array($place, FormFields::PLACES, true) ? $place : null;
        $roles = $this->rolesNow($userId);
        $forms = [];
        foreach (FormRegistry::ids() as $id) {
            if (! self::rolesAllow($id, $roles)) {
                continue;
            }
            // Lane place-links: a form with no role at the engine whose handler checks a record instead.
            // It is listed only for a person that record names.
            if ($id === self::VENUE_FORM && ! self::heldClosedCourtSeat($userId)) {
                continue;
            }
            $entry = FormFields::for($id);
            $refusal = FormFields::refusal($id);
            if ($place !== null && ($entry === null || $entry['place'] !== $place)) {
                continue;
            }
            $forms[] = ['id' => $id, 'name' => \App\Support\Words::of((string) FormRegistry::FORMS[$id]['name']), 'place' => $entry['place'] ?? null,
                'can_file_here' => $entry !== null && $refusal === null];
        }
        if ($forms === []) {
            return ['text' => $place === null ? __('Your roles allow no form right now.') : __('Your roles allow no form of that kind right now.'), 'data' => ['forms' => [], 'roles' => $roles]];
        }
        $mine = array_values(array_filter($forms, fn ($f) => $f['can_file_here']));
        $other = count($forms) - count($mine);
        $lines = array_map(fn ($f) => '- '.$f['name'].' ('.$f['id'].')', $mine);
        $text = $mine === []
            ? __('Your roles allow :count forms. I cannot file any of them for you yet. You file them on their pages.', ['count' => count($forms)])
            : __("Forms I can file for you after you approve:\n:lines:value", ['lines' => implode("\n", $lines), 'value' => ($other > 0 ? "\n".__('Your roles allow :other more. You file those on their pages.', ['other' => $other]) : '')]);

        return ['text' => $text."\n".__('Each form still makes its own checks when it is filed.'), 'data' => ['forms' => $forms, 'roles' => $roles]];
    }

    /**
     * What stops a filing before the approval card, as a sentence to say, or null when the
     * request is complete. A missing required field is asked for by its plain label, one field
     * in one answer (lane N1), so a person who speaks gives one value at a time.
     * Nothing is read from a database here.
     *
     * $args may carry "leave_out": the names of fields the person said to leave out. It counts
     * only for a field of a derived list (FormFields: sure = false). The form engine then decides.
     *
     * @param  array<string, mixed>  $args
     */
    public function missing(array $args): ?string
    {
        $raw = trim((string) (is_scalar($args['form_id'] ?? null) ? $args['form_id'] : ''));
        if ($raw === '') {
            return __('Tell me which form to file. Ask "what can I file" for the list.');
        }
        if (! FormRegistry::exists($raw)) {
            return __('I do not know a form with the id :raw. Ask "what can I file" for the list.', ['raw' => mb_substr($raw, 0, 20)]);
        }
        $id = FormRegistry::canonical($raw);
        $name = \App\Support\Words::of((string) FormRegistry::FORMS[$id]['name']);
        if (($refusal = FormFields::refusal($id)) !== null) {
            return __('I cannot file :name for you.', ['name' => $name]).' '.$refusal;
        }
        $entry = FormFields::for($id);
        if ($entry === null) {
            return __('I do not have the field list of :name yet. File it on its page.', ['name' => $name]);
        }
        $given = $this->given($args);
        $known = array_column($entry['fields'], 'name');
        $skip = self::leftOut($args);
        foreach (array_keys($given) as $key) {
            if (FormFields::secret((string) $key)) {
                return __('I never take a secret value or a ballot choice. Leave out ":key".', ['key' => $key]);
            }
            if (! in_array($key, $known, true)) {
                return __(':name has no field named ":key". Its fields are: :known.', ['name' => $name, 'key' => mb_substr((string) $key, 0, 40), 'known' => implode(', ', $known)]);
            }
        }
        $ask = [];
        $wrong = [];
        foreach ($entry['fields'] as $f) {
            if (! self::belongs($f, $given)) {
                // A field of another action of the form. It is not asked for and not filed.
                continue;
            }
            $has = array_key_exists($f['name'], $given) && ! self::blank($given[$f['name']]);
            if (! $has) {
                if ($this->needed($f, $given) && ! ($f['sure'] === false && in_array($f['name'], $skip, true))) {
                    $ask[] = '- '.$f['label'].self::hint($f).($f['sure'] === false ? ' '.__('Say "leave it out" when this filing does not need it.') : '');
                }

                continue;
            }
            [$ok, $value] = self::clean($f, $given[$f['name']]);
            if (! $ok) {
                $wrong[] = '- '.$f['label'].self::hint($f);
            } elseif ($f['must_be'] !== null && $value !== $f['must_be']) {
                $wrong[] = '- '.$f['label'].'. '.__('This form is filed only when you say yes to this.');
            }
        }
        if ($wrong !== []) {
            return __("I did not understand these values for :name:\n:wrong", ['name' => $name, 'wrong' => implode("\n", $wrong)]);
        }
        if ($ask !== []) {
            $more = count($ask) - 1;

            return __("To file :name I still need:\n:ask:value", ['name' => $name, 'ask' => $ask[0], 'value' => ($more > 0 ? "\n".__('After that I ask for :more more.', ['more' => $more]) : '')]);
        }

        return null;
    }

    /**
     * The lines of the approval card: the form and every value under its plain label.
     *
     * @param  array<string, mixed>  $args
     * @return list<string>
     */
    public function cardLines(array $args): array
    {
        $raw = (string) (is_scalar($args['form_id'] ?? null) ? $args['form_id'] : '');
        if (! FormRegistry::exists($raw) || ($entry = FormFields::for(FormRegistry::canonical($raw))) === null) {
            return [__('Form: :form', ['form' => mb_substr($raw, 0, 40)])];
        }
        $lines = [__('Form: :form', ['form' => $entry['name'].' ('.$entry['id'].')']), __('Filed by: you, in your own name.')];
        foreach ($this->payload($entry, $this->given($args)) as $key => $value) {
            $label = (string) (collect($entry['fields'])->firstWhere('name', $key)['label'] ?? $key);
            $shown = match (true) {
                is_bool($value) => $value ? __('yes') : __('no'),
                is_array($value) && array_is_list($value) && $value === array_filter($value, 'is_scalar') => implode(', ', $value),
                is_array($value) => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                default => (string) $value,
            };
            $lines[] = $label.': '.$shown;
        }

        return $lines;
    }

    /**
     * Files the form as the person. Called only for an approved request.
     * The values are checked again, so a request changed after the card was made files nothing.
     *
     * @param  array<string, mixed>  $args
     * @return array{text: string, data: array<string, mixed>}
     */
    public function file(string $userId, array $args): array
    {
        if (($stop = $this->missing($args)) !== null) {
            return ['text' => $stop.' '.__('Nothing was filed.'), 'data' => ['filed' => false]];
        }
        $id = FormRegistry::canonical((string) $args['form_id']);
        $entry = FormFields::for($id);
        $user = User::query()->find($userId);
        if ($entry === null || $user === null) {
            return ['text' => __('Nothing was filed. Your account was not found.'), 'data' => ['filed' => false]];
        }
        try {
            $result = app(ConstitutionalEngine::class)->file($id, $user, $this->payload($entry, $this->given($args)));
        } catch (TrainingRequired $e) {
            return ['text' => __(':name was not filed. This role asks for its training first. The lesson is at :lesson_href. File the form again after you pass it.', ['name' => $entry['name'], 'lesson_href' => $e->lessonHref]),
                'data' => ['filed' => false, 'refused' => 'training', 'lesson' => $e->lessonHref]];
        } catch (ConstitutionalViolation $e) {
            return ['text' => __(':name was refused. :error (:citation_for_aperson) Nothing was filed. The refusal is in the record, the same as for a filing from the page.', ['name' => $entry['name'], 'error' => $e->getMessage(), 'citation_for_aperson' => $e->citationForAPerson()]),
                'data' => ['filed' => false, 'refused' => 'rule', 'citation' => $e->citation]];
        } catch (ModelNotFoundException) {
            return ['text' => __(':name was not filed. An item it names was not found.', ['name' => $entry['name']]), 'data' => ['filed' => false, 'refused' => 'not-found']];
        } catch (\Throwable $e) {
            report($e);

            return ['text' => __(':name was not filed. The box could not finish the filing.', ['name' => $entry['name']]), 'data' => ['filed' => false, 'refused' => 'error']];
        }
        $seq = $result->entry->seq ?? null;

        return ['text' => $seq !== null ? __('Filed: :name. It is in the record in your name, entry :entry.', ['name' => $entry['name'], 'entry' => $seq]) : __('Filed: :name. It is in the record in your name.', ['name' => $entry['name']]),
            'data' => ['filed' => true, 'form_id' => $id, 'seq' => $seq]];
    }

    /**
     * The tool arguments read from spoken or typed words, for a turn with no model.
     * The words were made lower case with every sign replaced by a space, so "F-IND-010" reads "f ind 010".
     *
     * @return array<string, mixed>
     */
    public static function words(string $norm): array
    {
        $args = [];
        if (preg_match('/\bf (ind|can|org|elb|leg|spk|chr|exe|bog|jdg|adv|soc|edu|com|gov) (\d{3})\b/', $norm, $m)) {
            $args['form_id'] = 'F-'.strtoupper($m[1]).'-'.$m[2];
        }
        // Lane N1: "endorse a candidate" and "take back my endorsement" name their forms without an id.
        if (! isset($args['form_id']) && preg_match('/\bendors/', $norm)) {
            $args['form_id'] = preg_match('/\b(take back|withdraw|remove|undo)\b/', $norm) ? 'F-IND-026' : 'F-IND-025';
            // Work row W-0700: the words name what is endorsed when it is not a candidate.
            if (preg_match('/\b(bill|law|referendum|petition|chamber vote|floor vote)\b/', $norm, $m) && ! preg_match('/\bcandida/', $norm)) {
                $args['values'] = ['subject_type' => str_ends_with($m[1], ' vote') ? 'chamber_vote' : $m[1]];
            }
        }
        foreach (['organization' => 'organization', 'community' => 'community', 'court' => 'court'] as $word => $place) {
            if (str_contains($norm, $word)) {
                $args['place'] = $place;
                break;
            }
        }

        return $args;
    }

    /**
     * W-0598: the field of a form that takes the item in front of the person, by the kind of that item.
     * The kinds are the seven of ThisItem.
     */
    public const FRONT_FIELDS = [
        'election' => 'election_id', 'race' => 'race_id', 'bill' => 'bill_id', 'petition' => 'petition_id',
        'case' => 'case_id', 'organization' => 'organization_id', 'place' => 'jurisdiction_id',
    ];

    /** W-0700: the kinds of the item in front that take a public endorsement as a subject (CivicEndorsement::SUBJECTS). */
    private const ENDORSED_IN_FRONT = ['bill', 'petition'];

    /**
     * W-0598: an act on "this", read from the words of a turn with no model. The words name an act of the
     * kind of item in front ("sign this" with a petition in front). The answer is the form and the values the
     * words gave. The id of the item is not set here: inFront() fills it. Null when the words are no such act,
     * or when the item in front is of another kind. Every pattern takes the whole words, so other words go on.
     *
     * @param  array{kind: string, id: string}|null  $front  the item in front, as ThisItem::admit gives it
     * @return array{form_id: string, values: array<string, mixed>}|null
     */
    public static function actOn(string $message, ?array $front): ?array
    {
        $kind = is_array($front) && is_string($front['kind'] ?? null) ? $front['kind'] : null;
        if ($kind === null || ! isset(self::FRONT_FIELDS[$kind])) {
            return null;
        }
        $said = trim((string) preg_replace('/\s+/', ' ', rtrim(trim($message), '.!?')));
        $norm = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^\p{L}\p{N}\s]/u', ' ', mb_strtolower($said))));
        $norm = (string) preg_replace('/^please /', '', $norm);
        $one = fn (string $word): string => '(?:this|it|this one|this '.$word.')';
        // Work row W-0700: a public endorsement of the bill or the petition in front. The words of support keep their letters.
        if (in_array($kind, self::ENDORSED_IN_FRONT, true)) {
            if (preg_match('/^(?:please\s+)?endorse\s+(?:this(?:\s+one|\s+'.$kind.')?|it)(?:\s*[,:]?\s*because\s+(.+))?$/iu', $said, $m)) {
                return ['form_id' => 'F-IND-025', 'values' => ['subject_type' => $kind] + (trim((string) ($m[1] ?? '')) !== '' ? ['statement' => trim((string) $m[1])] : [])];
            }
            if (preg_match('/^(?:take back|withdraw|remove) my endorsement(?: (?:of|from|on) '.$one($kind).')?$/', $norm)) {
                return ['form_id' => 'F-IND-026', 'values' => ['subject_type' => $kind]];
            }
        }
        switch ($kind) {
            case 'petition':
                if (preg_match('/^sign '.$one('petition').'$/', $norm)) {
                    return ['form_id' => 'F-IND-010', 'values' => []];
                }
                if (preg_match('/^(?:take back|withdraw|remove) my signature(?: (?:on|from) '.$one('petition').')?$/', $norm)) {
                    return ['form_id' => 'F-IND-010', 'values' => ['revoke' => true]];
                }

                return null;
            case 'organization':
                return preg_match('/^(?:join|apply to join|ask to join) '.$one('organi[sz]ation').'$/', $norm)
                    ? ['form_id' => 'F-IND-013', 'values' => []] : null;
            case 'election':
            case 'race':
                // The person confirms the residency in their own words. Without those words the tool asks for them.
                if (preg_match('/^(?:(i live here) )?(?:register me as a candidate|make me a candidate|i want to be a candidate|i want to run)(?: (?:in|for) '.$one('(?:election|race)').'| here)?( i live here)?$/', $norm, $m)) {
                    return ['form_id' => 'F-IND-011', 'values' => (($m[1] ?? '') !== '' || ($m[2] ?? '') !== '') ? ['residency_attested' => true] : []];
                }

                return null;
            case 'case':
                // The grounds keep the person's own letters and signs.
                if (preg_match('/^(?:please\s+)?appeal\s+(?:this(?:\s+one|\s+court\s+case|\s+case)?|it)(?:\s*[,:]?\s*(?:because|on\s+the\s+grounds\s+that|the\s+grounds\s+are(?:\s+that)?)\s+(.+))?$/iu', $said, $m)) {
                    return ['form_id' => 'F-IND-027', 'values' => trim((string) ($m[1] ?? '')) !== '' ? ['grounds' => trim((string) $m[1])] : []];
                }

                return null;
            case 'place':
                // The consent to the location check is given in the person's own words. Without them the tool asks for it.
                if (preg_match('/^declare my residency (?:here|in '.$one('(?:place|community)').')( (?:and )?i agree to the location check)?$/', $norm, $m)) {
                    return ['form_id' => 'F-IND-003', 'values' => ($m[1] ?? '') !== '' ? ['ping_consent' => true] : []];
                }

                return null;
            case 'bill':
                if (preg_match('/^(read|move past|object to moving past) the next reading of '.$one('bill').'$/', $norm, $m)) {
                    return ['form_id' => 'F-LEG-052', 'values' => ['action' => ['read' => 'read', 'move past' => 'pass', 'object to moving past' => 'object'][$m[1]]]];
                }

                return null;
        }

        return null;
    }

    /**
     * W-0598: fills the id of the item in front into the form's field for it, when the call left that field
     * empty. A field is filled only when the form lists it with the source "in_front", and only when the
     * assistant may read that item for this person (ThisItem::sheet reads the one row). A race in front gives
     * its election to a form that takes an election and no race. A value the call gave is never replaced.
     * The call then carries "about": the kind and the id of the item, so the approval card names it.
     *
     * @param  array<string, mixed>  $args
     * @param  array<string, mixed>|null  $screen  the screen of the turn (ScreenContext::current)
     * @return array<string, mixed>
     */
    public function inFront(string $userId, array $args, ?array $screen): array
    {
        unset($args['about']);
        $front = \App\Services\Assistant\ThisItem::admit(is_array($screen) ? ($screen['this'] ?? null) : null);
        $raw = trim((string) (is_scalar($args['form_id'] ?? null) ? $args['form_id'] : ''));
        if ($front === null || $raw === '' || ! FormRegistry::exists($raw)) {
            return $args;
        }
        $id = FormRegistry::canonical($raw);
        $entry = FormFields::refusal($id) === null ? FormFields::for($id) : null;
        if ($entry === null) {
            return $args;
        }
        $given = $this->given($args);
        $open = function (string $name) use ($entry, $given): bool {
            $f = collect($entry['fields'])->firstWhere('name', $name);

            return $f !== null && $f['source'] === 'in_front' && self::belongs($f, $given)
                && (! array_key_exists($name, $given) || self::blank($given[$name]));
        };
        $field = self::FRONT_FIELDS[$front['kind']];
        $value = $front['id'];
        $names = array_column($entry['fields'], 'name');
        if ($front['kind'] === 'race' && ! in_array('race_id', $names, true)) {
            // The form takes the election of the race.
            $field = 'election_id';
            $value = null;
        }
        // W-0700: an endorsement takes the bill or the petition in front as its subject, when the call names that kind.
        if (in_array($id, ['F-IND-025', 'F-IND-026'], true) && in_array($front['kind'], self::ENDORSED_IN_FRONT, true)
            && ($given['subject_type'] ?? null) === $front['kind']) {
            $field = 'subject_id';
        }
        if (! $open($field)) {
            return $args;
        }
        try {
            if (app(\App\Services\Assistant\ThisItem::class)->sheet($userId, $front) === null) {
                return $args;
            }
            if ($value === null) {
                $value = DB::table('election_races')->where('id', $front['id'])->whereNull('deleted_at')->value('election_id');
                if (! is_string($value) || ! Str::isUuid($value)) {
                    return $args;
                }
                $value = strtolower($value);
            }
        } catch (\Throwable) {
            return $args;
        }
        $args['values'] = [$field => $value] + $given;
        $args['about'] = $front;

        return $args;
    }

    /**
     * Lane place-links: F-JDG-021 (Case Venue Order) has no role at the engine. The seat of its filer
     * ended when the court closed, so no role names that person. The handler (CaseVenue::mayOrder)
     * checks the closing's record of the ended seat, and the list below reads the same record.
     */
    public const VENUE_FORM = 'F-JDG-021';

    /**
     * True when the closing of a middle layer recorded that this person sat on the closed court
     * (seated, or seated with a removal pending). The same record CaseVenue::mayOrder reads.
     * One indexed read of the closing marks; false when the closing tables are absent.
     */
    public static function heldClosedCourtSeat(string $userId): bool
    {
        try {
            if (! Schema::hasTable('layer_closure_marks')) {
                return false;
            }

            return DB::table('layer_closure_marks')->where('subject_type', 'judicial_seat')->where('user_id', $userId)
                ->whereIn('previous_status', ['seated', 'removal_requested'])->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    /** Does the role rule of the form engine let a holder of these roles file this form? */
    public static function rolesAllow(string $formId, array $roles): bool
    {
        $gate = FormFields::gate($formId);
        if (! $gate['handler'] || $gate['system']) {
            return false;
        }

        return $gate['roles'] === [] || array_intersect($gate['roles'], $roles) !== [];
    }

    /**
     * The roles the person holds at this moment, from the same source the form engine asks.
     * The remembered answer is dropped first. When the roles cannot be read the person holds none here.
     *
     * @return list<string>
     */
    private function rolesNow(string $userId): array
    {
        try {
            app(RoleService::class)->flushUser($userId);
            $user = User::query()->find($userId);

            return $user ? array_values(app(ResolvesRoles::class)->rolesFor($user)) : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * The values the person gave. They arrive under "values". A model may also send that as JSON text.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function given(array $args): array
    {
        $values = $args['values'] ?? [];
        if (is_string($values)) {
            $values = json_decode($values, true);
        }

        return is_array($values) ? $values : [];
    }

    /**
     * The payload the engine gets: only the fields of the form's list, each in its type.
     * A field with no value is left out.
     *
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function payload(array $entry, array $given): array
    {
        $out = [];
        foreach ($entry['fields'] as $f) {
            if (! array_key_exists($f['name'], $given) || self::blank($given[$f['name']]) || ! self::belongs($f, $given)) {
                continue;
            }
            [$ok, $value] = self::clean($f, $given[$f['name']]);
            if ($ok) {
                $out[$f['name']] = $value;
            }
        }

        return $out;
    }

    /**
     * Is this field required for these values?
     *
     * @param  array<string, mixed>  $f
     * @param  array<string, mixed>  $given
     */
    private function needed(array $f, array $given): bool
    {
        if ($f['required']) {
            return true;
        }
        foreach (($f['needed_when'] ?? []) as $other => $values) {
            if (is_scalar($given[$other] ?? null) && in_array(str_replace(' ', '_', strtolower(trim((string) $given[$other]))), $values, true)) {
                return true;
            }
        }
        $unless = $f['needed_unless'] ?? null;

        return $unless !== null && (! array_key_exists($unless, $given) || self::blank($given[$unless]));
    }

    /**
     * Does the field belong to the action the person chose? A field with no "only_when" always does.
     * While the deciding field is not given, the field does not belong yet.
     *
     * @param  array<string, mixed>  $f
     * @param  array<string, mixed>  $given
     */
    private static function belongs(array $f, array $given): bool
    {
        foreach ((array) ($f['only_when'] ?? []) as $other => $values) {
            $now = is_scalar($given[$other] ?? null) ? str_replace(' ', '_', strtolower(trim((string) $given[$other]))) : '';
            if (! in_array($now, (array) $values, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The names of the fields the person said to leave out.
     *
     * @param  array<string, mixed>  $args
     * @return list<string>
     */
    private static function leftOut(array $args): array
    {
        $names = $args['leave_out'] ?? [];
        $names = is_string($names) ? explode(',', $names) : (is_array($names) ? $names : []);

        return array_values(array_filter(array_map(fn ($n) => is_scalar($n) ? trim((string) $n) : '', $names), fn ($n) => $n !== ''));
    }

    /** True when a structured value holds a key with a secret name at any depth, or is deeper than six levels. */
    private static function holdsSecret(array $value, int $depth = 0): bool
    {
        if ($depth > 6) {
            return true;
        }
        foreach ($value as $key => $item) {
            if (is_string($key) && FormFields::secret($key)) {
                return true;
            }
            if (is_array($item) && self::holdsSecret($item, $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    private static function blank(mixed $value): bool
    {
        return $value === null || $value === [] || (is_string($value) && trim($value) === '');
    }

    /**
     * One value in the type of its field. Returns whether it is usable, and the value.
     *
     * @param  array<string, mixed>  $f
     * @return array{0: bool, 1: mixed}
     */
    private static function clean(array $f, mixed $value): array
    {
        switch ($f['type']) {
            case 'boolean':
                if (is_bool($value)) {
                    return [true, $value];
                }
                $word = is_scalar($value) ? strtolower(trim((string) $value)) : '';
                if (in_array($word, ['yes', 'true', '1', 'on', 'i agree', 'agree'], true)) {
                    return [true, true];
                }

                return in_array($word, ['no', 'false', '0', 'off'], true) ? [true, false] : [false, null];
            case 'list':
                $items = is_array($value) ? $value : (is_string($value) ? explode(',', $value) : []);
                $out = [];
                foreach ($items as $item) {
                    if (! is_scalar($item)) {
                        return [false, null];
                    }
                    if (mb_strlen((string) $item) > 200) {
                        return [false, null];
                    }
                    if (($item = trim((string) $item)) !== '') {
                        $out[] = $item;
                    }
                }

                return [$out !== [], $out];
            case 'choice':
                // A choice said in words ("public square") is read as its value ("public_square").
                $word = is_scalar($value) ? str_replace(' ', '_', mb_strtolower(trim((string) $value))) : '';

                if (in_array($word, (array) $f['choices'], true)) {
                    return [true, $word];
                }
                // The question named the choices in the language of the person, so an answer in those words counts too.
                foreach ((array) $f['choices'] as $choice) {
                    if ($word !== '' && $word === str_replace(' ', '_', mb_strtolower(\App\Support\CodeWords::of((string) $choice)))) {
                        return [true, $choice];
                    }
                }

                return [false, null];
            case 'number':
                $text = is_scalar($value) && ! is_bool($value) ? trim((string) $value) : '';
                if (! is_numeric($text)) {
                    return [false, null];
                }

                return [true, ctype_digit(ltrim($text, '-')) ? (int) $text : (float) $text];
            case 'object':
                // A structured value: the rows of an agenda, the lines of a budget. It may arrive as JSON text.
                if (is_string($value)) {
                    $value = json_decode($value, true);
                }
                if (! is_array($value) || $value === [] || self::holdsSecret($value) || strlen((string) json_encode($value)) > self::VALUE_MAX) {
                    return [false, null];
                }

                return [true, $value];
            case 'id':
            case 'uuid':
                // Every item of this node has a UUID as its id. Another text names no item.
                $text = is_scalar($value) ? trim((string) $value) : '';

                return Str::isUuid($text) ? [true, $text] : [false, null];
            default:
                $text = is_scalar($value) ? trim((string) $value) : '';

                return [$text !== '' && mb_strlen($text) <= self::VALUE_MAX, $text];
        }
    }

    /**
     * How to give one field, in plain words.
     *
     * @param  array<string, mixed>  $f
     */
    private static function hint(array $f): string
    {
        return match (true) {
            $f['type'] === 'choice' => '. '.__('Choose one: :choices.', ['choices' => implode(', ', array_map(fn ($c) => \App\Support\CodeWords::of((string) $c), array_values(array_filter((array) $f['choices'], fn ($c) => (string) $c !== ''))))]),
            $f['type'] === 'boolean' => '. '.__('Say yes or no.'),
            $f['type'] === 'number' => '. '.__('Say a number.'),
            $f['source'] === 'in_front' => '. '.__('Open its page and ask again, so I can see which one you mean.'),
            default => '.',
        };
    }
}
