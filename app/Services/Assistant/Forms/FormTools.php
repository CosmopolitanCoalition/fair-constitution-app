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

        return $raw !== '' && FormRegistry::exists($raw) ? (self::GUIDES[FormRegistry::canonical($raw)] ?? null) : null;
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
            $forms[] = ['id' => $id, 'name' => (string) FormRegistry::FORMS[$id]['name'], 'place' => $entry['place'] ?? null,
                'can_file_here' => $entry !== null && $refusal === null];
        }
        if ($forms === []) {
            return ['text' => $place === null ? 'Your roles allow no form right now.' : 'Your roles allow no form of that kind right now.', 'data' => ['forms' => [], 'roles' => $roles]];
        }
        $mine = array_values(array_filter($forms, fn ($f) => $f['can_file_here']));
        $other = count($forms) - count($mine);
        $lines = array_map(fn ($f) => '- '.$f['name'].' ('.$f['id'].')', $mine);
        $text = $mine === []
            ? 'Your roles allow '.count($forms).' forms. I cannot file any of them for you yet. You file them on their pages.'
            : "Forms I can file for you after you approve:\n".implode("\n", $lines)
                .($other > 0 ? "\nYour roles allow {$other} more. You file those on their pages." : '');

        return ['text' => $text."\nEach form still makes its own checks when it is filed.", 'data' => ['forms' => $forms, 'roles' => $roles]];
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
            return 'Tell me which form to file. Ask "what can I file" for the list.';
        }
        if (! FormRegistry::exists($raw)) {
            return 'I do not know a form with the id '.mb_substr($raw, 0, 20).'. Ask "what can I file" for the list.';
        }
        $id = FormRegistry::canonical($raw);
        $name = (string) FormRegistry::FORMS[$id]['name'];
        if (($refusal = FormFields::refusal($id)) !== null) {
            return 'I cannot file '.$name.' for you. '.$refusal;
        }
        $entry = FormFields::for($id);
        if ($entry === null) {
            return 'I do not have the field list of '.$name.' yet. File it on its page.';
        }
        $given = $this->given($args);
        $known = array_column($entry['fields'], 'name');
        $skip = self::leftOut($args);
        foreach (array_keys($given) as $key) {
            if (FormFields::secret((string) $key)) {
                return 'I never take a secret value or a ballot choice. Leave out "'.$key.'".';
            }
            if (! in_array($key, $known, true)) {
                return $name.' has no field named "'.mb_substr((string) $key, 0, 40).'". Its fields are: '.implode(', ', $known).'.';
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
                    $ask[] = '- '.$f['label'].self::hint($f).($f['sure'] === false ? ' Say "leave it out" when this filing does not need it.' : '');
                }

                continue;
            }
            [$ok, $value] = self::clean($f, $given[$f['name']]);
            if (! $ok) {
                $wrong[] = '- '.$f['label'].self::hint($f);
            } elseif ($f['must_be'] !== null && $value !== $f['must_be']) {
                $wrong[] = '- '.$f['label'].'. This form is filed only when you say yes to this.';
            }
        }
        if ($wrong !== []) {
            return "I did not understand these values for {$name}:\n".implode("\n", $wrong);
        }
        if ($ask !== []) {
            $more = count($ask) - 1;

            return "To file {$name} I still need:\n".$ask[0].($more > 0 ? "\nAfter that I ask for {$more} more." : '');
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
            return ['Form: '.mb_substr($raw, 0, 40)];
        }
        $lines = ['Form: '.$entry['name'].' ('.$entry['id'].')', 'Filed by: you, in your own name.'];
        foreach ($this->payload($entry, $this->given($args)) as $key => $value) {
            $label = (string) (collect($entry['fields'])->firstWhere('name', $key)['label'] ?? $key);
            $shown = match (true) {
                is_bool($value) => $value ? 'yes' : 'no',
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
            return ['text' => $stop.' Nothing was filed.', 'data' => ['filed' => false]];
        }
        $id = FormRegistry::canonical((string) $args['form_id']);
        $entry = FormFields::for($id);
        $user = User::query()->find($userId);
        if ($entry === null || $user === null) {
            return ['text' => 'Nothing was filed. Your account was not found.', 'data' => ['filed' => false]];
        }
        try {
            $result = app(ConstitutionalEngine::class)->file($id, $user, $this->payload($entry, $this->given($args)));
        } catch (TrainingRequired $e) {
            return ['text' => $entry['name'].' was not filed. This role asks for its training first. The lesson is at '.$e->lessonHref.'. File the form again after you pass it.',
                'data' => ['filed' => false, 'refused' => 'training', 'lesson' => $e->lessonHref]];
        } catch (ConstitutionalViolation $e) {
            return ['text' => $entry['name'].' was refused. '.$e->getMessage().' ('.$e->citationForAPerson().') Nothing was filed. The refusal is in the record, the same as for a filing from the page.',
                'data' => ['filed' => false, 'refused' => 'rule', 'citation' => $e->citation]];
        } catch (ModelNotFoundException) {
            return ['text' => $entry['name'].' was not filed. An item it names was not found.', 'data' => ['filed' => false, 'refused' => 'not-found']];
        } catch (\Throwable $e) {
            report($e);

            return ['text' => $entry['name'].' was not filed. The box could not finish the filing.', 'data' => ['filed' => false, 'refused' => 'error']];
        }
        $seq = $result->entry->seq ?? null;

        return ['text' => 'Filed: '.$entry['name'].'. It is in the record in your name'.($seq !== null ? ', entry '.$seq : '').'.',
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
                $word = is_scalar($value) ? str_replace(' ', '_', strtolower(trim((string) $value))) : '';

                return in_array($word, (array) $f['choices'], true) ? [true, $word] : [false, null];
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
            $f['type'] === 'choice' => '. Choose one: '.implode(', ', array_map(fn ($c) => str_replace('_', ' ', (string) $c), (array) $f['choices'])).'.',
            $f['type'] === 'boolean' => '. Say yes or no.',
            $f['type'] === 'number' => '. Say a number.',
            $f['source'] === 'in_front' => '. Open its page and ask again, so I can see which one you mean.',
            default => '.',
        };
    }
}
