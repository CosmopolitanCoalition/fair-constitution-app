<?php

namespace App\Services\Flows;

use App\Services\RoleService;
use App\Domain\Forms\FormRegistry;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;

/**
 * Lane GF1: the linter of a flow definition, the server twin of validate() in
 * resources/js/flows/definition.js. On top of the shape rules it checks the registries only the
 * server knows: a form names an engine form with a handler, a service is on the FlowActs
 * allow-list, a host is in FlowHosts::MAP and serves the server steps of its flow.
 *
 * Lane GF2 rules: a flow that lists practice rehearses only forms whose code a rehearsal can hold
 * (Practice/RehearsalScan); its scenario exists and is sound (Practice/Scenarios); a check step
 * has 1 to 10 questions, each with two or more options and its right answer among them; a citation
 * is law:<id>, law:<kind> or founding:<article> (FlowCitations).
 *
 * Lane F29-W1 rules: an own step of a flow on the flow page names its spoken form (`spoken`): a
 * spoken contract (Spoken/SpokenScreen) or "screen"; a flow may list `spoken_names`.
 *
 * Lane GF13 rules: a flow may list `keywords` (at most 8 short lower-case words the finder reads) and
 * may be a `starter` (true on a listed flow with practice).
 *
 * Lane GF3-B rules: an own step may read (an allow-listed read service, like an info step); an act
 * may list `sealed` payload keys its own screen sends with the act request (FlowActs::sealedValues).
 */
class FlowValidator
{
    public const KINDS = ['choice', 'info', 'input', 'own', 'act', 'check'];

    /** The most check questions on one step. */
    public const MAX_QUESTIONS = 10;

    public const HOLDERS = ['person', 'box'];

    public const MODES = ['real', 'practice'];

    public const SCREEN_DIRS = [
        'flows' => 'resources/js/Pages/Flows/screens',
        'first-start' => 'resources/js/Pages/FirstStart/steps',
    ];

    /** Every flow keeps its runs in flow_runs (lane GF7: the first start too). */
    public const RUN_TABLES = ['flow_runs'];

    /** The looks of the flow page. "welcome": the first-start look (hero, two sound buttons, the opening tap). */
    public const PRESENTATIONS = ['welcome'];

    public const FIELD_TYPES = ['text', 'textarea', 'number', 'date', 'time'];

    private const KEY = '/^[a-z0-9_]+$/';

    private const ROLE = '/^R-\d{2}$/';

    private const FORM = '/^F-[A-Z]{3}-\d{3}$/';

    /**
     * The faults of a definition, as sentences. Empty: sound.
     *
     * @return list<string>
     */
    public function validate(mixed $def, ?string $file = null): array
    {
        if (! is_array($def) || array_is_list($def)) {
            return ['flow: a definition is an object.'];
        }
        $out = [];
        $name = is_string($def['id'] ?? null) ? $def['id'] : ($file ?? 'flow');
        $fault = function (string $m) use (&$out, $name) {
            $out[] = $name.': '.$m;
        };
        $cat = $this->catalogue($def['catalogue'] ?? null);
        $key = function ($k, string $where) use ($fault, $cat, $def) {
            if ($k === null) {
                return;
            }
            if (! is_string($k) || ! preg_match(self::KEY, $k)) {
                $fault($where.': "'.(is_scalar($k) ? $k : json_encode($k)).'" is not a key.');

                return;
            }
            if ($cat !== null && ! array_key_exists($k, $cat)) {
                $fault($where.': key '.$def['catalogue'].'.'.$k.' is not in the English catalogue.');
            }
        };
        $list = fn ($v) => is_array($v) && array_is_list($v) && array_reduce($v, fn ($c, $x) => $c && is_string($x) && $x !== '', true);

        if (! is_string($def['id'] ?? null) || ! preg_match(FlowRegistry::ID, $def['id'])) {
            $fault('id must be kebab-case.');
        }
        if ($file !== null && $file !== ($def['id'] ?? '').'.json') {
            $fault('the file name must be '.($def['id'] ?? '?').'.json.');
        }
        if (! is_int($def['version'] ?? null) || $def['version'] < 1) {
            $fault('version must be a whole number from 1.');
        }
        if (! is_string($def['catalogue'] ?? null) || ! preg_match('/^c_[a-z0-9_]+$/', $def['catalogue'])) {
            $fault('catalogue must name a c_ catalogue.');
        } elseif ($cat === null) {
            $fault('catalogue '.$def['catalogue'].' has no English file.');
        }
        if (empty($def['title'])) {
            $fault('title is required.');
        }
        $key($def['title'] ?? null, 'title');
        if (! array_key_exists((string) ($def['screens'] ?? ''), self::SCREEN_DIRS)) {
            $fault('screens must be one of '.implode(', ', array_keys(self::SCREEN_DIRS)).'.');
        }
        if (isset($def['runs']) && ! in_array($def['runs'], self::RUN_TABLES, true)) {
            $fault('runs must be one of '.implode(', ', self::RUN_TABLES).'.');
        }
        if (! $list($def['holders'] ?? null) || $def['holders'] === [] || array_diff($def['holders'], self::HOLDERS) !== []) {
            $fault('holders must list person and/or box.');
        }
        // Lane GF7: the host of a flow (FlowHost). Only a host may let the box hold a run before any account.
        if (isset($def['host']) && ! FlowHosts::known($def['host'])) {
            $fault('host must be one of '.implode(', ', array_keys(FlowHosts::MAP)).'.');
        }
        if (in_array('box', (array) ($def['holders'] ?? []), true) && ! isset($def['host'])) {
            $fault('a flow the box may hold needs a host (the host says when a guest may run it).');
        }
        if (isset($def['presentation']) && ! in_array($def['presentation'], self::PRESENTATIONS, true)) {
            $fault('presentation must be one of '.implode(', ', self::PRESENTATIONS).'.');
        }
        if (isset($def['listed']) && ! is_bool($def['listed'])) {
            $fault('listed is true or false.');
        }
        $audienceOk = $list($def['audience'] ?? null) && $def['audience'] !== [];
        foreach ($audienceOk ? $def['audience'] : [] as $a) {
            if (! in_array($a, ['anyone', 'person', 'box'], true) && ! preg_match(self::ROLE, $a)) {
                $audienceOk = false;
            }
        }
        if (! $audienceOk) {
            $fault('audience must list anyone, person, box or role ids.');
        }
        // Work row W-0856: a role id names a role RoleService derives.
        foreach ($audienceOk ? $def['audience'] : [] as $a) {
            if (preg_match(self::ROLE, $a) && ! in_array($a, RoleService::derivableRoles(), true)) {
                $fault('audience: '.$a.' is not a role RoleService derives.');
            }
        }
        if (! is_string($def['space'] ?? null) || $def['space'] === '') {
            $fault('space is required.');
        }
        if (isset($def['variants']) && ! $list($def['variants'])) {
            $fault('variants must be a list of names.');
        }
        if (! $list($def['facts'] ?? [])) {
            $fault('facts must be a list of names.');
        }
        if (! $list($def['extra_answers'] ?? [])) {
            $fault('extra_answers must be a list of names.');
        }
        if (! $list($def['modes'] ?? null) || ! in_array('real', $def['modes'], true) || array_diff($def['modes'], self::MODES) !== []) {
            $fault('modes must list real (and practice for a flow that may be practised).');
        }
        $practises = in_array('practice', (array) ($def['modes'] ?? []), true);
        if (isset($def['practice']) && ! is_string($def['practice'])) {
            $fault('practice is a scenario id or null.');
        } elseif (is_string($def['practice'] ?? null)) {
            // Lane GF4: a scripted move may name what the sample person did (a key of the flow's catalogue).
            foreach ((array) (app(Scenarios::class)->get($def['practice'])['moves'] ?? []) as $i => $mv) {
                $key(is_array($mv) ? ($mv['label'] ?? null) : null, 'scenario '.$def['practice'].' move '.($i + 1).' label');
            }
            if (! $practises) {
                $fault('practice names a scenario but modes does not list practice.');
            }
            $scenario = app(Scenarios::class)->get($def['practice']);
            if ($scenario === null) {
                $fault('scenario '.$def['practice'].' is not in resources/flows/scenarios.');
            } else {
                foreach (app(Scenarios::class)->validate($scenario, $def, app(RehearsalScan::class)) as $m) {
                    $fault($m);
                }
            }
        }
        if (isset($def['launch']) && ! (is_array($def['launch']) && array_is_list($def['launch']))) {
            $fault('launch is a list.');
        } else {
            $this->launch((array) ($def['launch'] ?? []), $fault, $key, (array) ($def['modes'] ?? []));
        }
        // Lane GF4: a listed flow has its card: what the person learns, the minutes it takes and its
        // group on the Learn by doing page. Lane GF7: a flow with "listed": false has no card (the
        // box opens it itself: the first start); it has no launch cards either.
        if (($def['listed'] ?? true) === false && ! empty($def['launch'])) {
            $fault('a flow that is not listed has no launch cards.');
        }
        // A flow that is not listed is never offered either (the offer strip and the role notice).
        if (($def['listed'] ?? true) === false && isset($def['offer'])) {
            $fault('a flow that is not listed has no offer.');
        }
        if (($def['listed'] ?? true) !== false) {
            if (empty($def['learn'])) {
                $fault('learn is required: the key of one line on what the person learns.');
            }
            $key($def['learn'] ?? null, 'learn');
            if (! is_int($def['minutes'] ?? null) || $def['minutes'] < 1 || $def['minutes'] > 120) {
                $fault('minutes is a whole number from 1 to 120.');
            }
            if (! is_string($def['group'] ?? null) || ! preg_match(FlowRegistry::ID, $def['group'])) {
                $fault('group is required: a kebab-case group name (voter, legislator, judge, board, everyone).');
            } elseif (($groups = $this->catalogue('c_flow_launch')) !== null && ! array_key_exists('group_'.str_replace('-', '_', $def['group']), $groups)) {
                $fault('group '.$def['group'].' has no key c_flow_launch.group_'.str_replace('-', '_', $def['group']).'.');
            }
        }
        // Lane F29-W1: the names a person may say for the flow ("vote"), beside its title and its id.
        if (isset($def['spoken_names']) && (! $list($def['spoken_names']) || array_filter($def['spoken_names'], fn ($n) => ! preg_match('/^[a-z0-9]+( [a-z0-9]+){0,5}$/', $n)) !== [])) {
            $fault('spoken_names is a list of short names in lower case words.');
        }
        // Lane GF13: the words the finder also reads for the flow (Find\FlowFind), and whether it is one
        // of the guides most people start with (the Learn by doing page leads with them).
        if (isset($def['keywords']) && (! $list($def['keywords']) || count($def['keywords']) > 8
            || array_filter($def['keywords'], fn ($n) => ! preg_match('/^[a-z0-9]+( [a-z0-9]+){0,3}$/', $n)) !== [])) {
            $fault('keywords is a list of at most 8 short words in lower case.');
        }
        if (isset($def['starter']) && ! is_bool($def['starter'])) {
            $fault('starter is true or false.');
        } elseif (($def['starter'] ?? false) === true && (($def['listed'] ?? true) === false || ! $practises)) {
            $fault('a starter guide is listed and may be practised.');
        }
        // Lane GF8: the offer rules (Offers\OfferRules has the format). The reason is a key of the flow's catalogue.
        if (isset($def['offer'])) {
            if (! is_array($def['offer']) || ! array_is_list($def['offer'])) {
                $fault('offer is a list of rules.');
            } else {
                foreach ($def['offer'] as $i => $rule) {
                    foreach (Offers\OfferRules::faults($rule) as $m) {
                        $fault('offer '.($i + 1).': '.$m);
                    }
                    // Work row W-0856: the role of an offer rule is a role RoleService derives.
                    $role = is_array($rule) ? ($rule['role'] ?? null) : null;
                    if (is_string($role) && preg_match(self::ROLE, $role) && ! in_array($role, RoleService::derivableRoles(), true)) {
                        $fault('offer '.($i + 1).': '.$role.' is not a role RoleService derives.');
                    }
                    $key(is_array($rule) ? ($rule['reason'] ?? null) : null, 'offer '.($i + 1).' reason');
                }
            }
            if (($def['runs'] ?? 'flow_runs') !== 'flow_runs') {
                $fault('offer is for a flow of the flow page.');
            }
        }
        if (($def['id'] ?? null) === 'offers') {
            $fault('id offers is the address of the offer list.');
        }
        if (isset($def['done']) && (! is_string($def['done']) || ! str_starts_with($def['done'], '/') || str_starts_with($def['done'], '//'))) {
            $fault('done is a path on this box.');
        }
        if (! is_array($def['steps'] ?? null) || ! array_is_list($def['steps']) || $def['steps'] === []) {
            $fault('steps must be a non-empty list.');

            return $out;
        }

        $screens = $this->screens((string) ($def['screens'] ?? ''));
        $ids = [];
        $before = array_values((array) ($def['extra_answers'] ?? []));
        $facts = array_values((array) ($def['facts'] ?? []));
        $byId = [];
        foreach ($def['steps'] as $s) {
            if (is_array($s) && is_string($s['id'] ?? null)) {
                $byId[$s['id']] = $s;
            }
        }
        $flowVariants = $def['variants'] ?? null;
        $host = FlowHosts::known($def['host'] ?? null) ? FlowHosts::of($def) : null;

        foreach ($def['steps'] as $s) {
            $w = 'step '.(is_array($s) && is_scalar($s['id'] ?? null) ? $s['id'] : '?');
            if (! is_array($s) || array_is_list($s)) {
                $fault($w.': a step is an object.');

                continue;
            }
            $id = $s['id'] ?? null;
            if (! is_string($id) || ! preg_match(FlowRegistry::ID, $id)) {
                $fault($w.': id must be kebab-case.');
            }
            if (in_array($id, $ids, true)) {
                $fault($w.': the id is used twice.');
            }
            $ids[] = $id;
            $kind = $s['kind'] ?? null;
            if (! in_array($kind, self::KINDS, true)) {
                $fault($w.': kind must be one of '.implode(', ', self::KINDS).'.');
            }
            // Lane F29-W1: an own step of a flow on the flow page says how it runs with no screen: a
            // spoken contract (Spoken\SpokenScreens::MAP), or "screen" when it needs a screen.
            if ($kind === 'own' && empty($s['overlay'])) {
                if (! isset($s['spoken'])) {
                    $fault($w.': an own step names its spoken form (spoken): a spoken contract, or "screen" when it needs a screen.');
                } elseif (! Spoken\SpokenScreens::known($s['spoken'])) {
                    $fault($w.': spoken '.(is_scalar($s['spoken']) ? $s['spoken'] : json_encode($s['spoken'])).' is not a spoken contract, and is not "screen".');
                }
            } elseif (isset($s['spoken']) && $kind !== 'own') {
                $fault($w.': spoken is for an own step.');
            }
            if ($kind === 'own' && (! is_string($s['screen'] ?? null) || $s['screen'] === '')) {
                $fault($w.': an own step names its screen.');
            } elseif (isset($s['screen']) && $screens !== null && ! in_array($s['screen'], $screens, true)) {
                $fault($w.': screen '.$s['screen'].' is not in '.(self::SCREEN_DIRS[$def['screens']] ?? '?').'.');
            }
            if (isset($s['chapter'])) {
                $key('ch_'.$s['chapter'], $w.' chapter');
            }
            if (empty($s['overlay']) && empty($s['planned']) && empty($s['say'])) {
                $fault($w.': a shown step needs its caption key (say).');
            }
            foreach (['say', 'title', 'lede', 'next'] as $k) {
                $key($s[$k] ?? null, $w.' '.$k);
            }
            if (in_array($kind, ['choice', 'info', 'input', 'act', 'check'], true) && empty($s['title'])) {
                $fault($w.': a built-in screen needs its title key.');
            }
            if (isset($s['variants'])) {
                if (! is_array($flowVariants)) {
                    $fault($w.': variants need the variants of the flow (unreachable).');
                } elseif (! $list($s['variants'])) {
                    $fault($w.': variants must be a list.');
                } elseif (is_array($flowVariants) && array_intersect($s['variants'], $flowVariants) === []) {
                    $fault($w.': no variant of the flow shows it (unreachable).');
                } elseif (is_array($flowVariants)) {
                    foreach (array_diff($s['variants'], $flowVariants) as $v) {
                        $fault($w.': variant '.$v.' is not a variant of the flow.');
                    }
                }
            }
            $knownWhen = ['answers' => $before, 'facts' => $facts];
            $knownValid = ['answers' => [...$before, $id], 'facts' => $facts];
            if (array_key_exists('when', $s)) {
                foreach (Condition::check($s['when'], $knownWhen, $w.' when') as $m) {
                    $fault(self::later($m, $byId));
                }
                if ($s['when'] === false) {
                    $fault($w.': when is false (unreachable).');
                }
                foreach (Condition::refs($s['when']) as $r) {
                    $parts = explode('.', $r);
                    $target = $byId[$parts[1] ?? ''] ?? null;
                    if (($target['kind'] ?? null) === 'choice' && ($parts[2] ?? null) === 'value' && is_array($target['options'] ?? null)) {
                        $values = array_map(fn ($o) => $o['value'] ?? null, $target['options']);
                        foreach (self::literalsFor($s['when'], $r) as $v) {
                            if (! in_array($v, $values, true)) {
                                $fault($w.': when compares '.$r.' with "'.(is_scalar($v) ? $v : json_encode($v)).'", which is no option of step '.$parts[1].'.');
                            }
                        }
                    }
                }
            }
            if (array_key_exists('valid', $s)) {
                foreach (Condition::check($s['valid'], $knownValid, $w.' valid') as $m) {
                    $fault($m);
                }
            }
            if (isset($s['cite']) && ! (is_array($s['cite']) && array_is_list($s['cite']))) {
                $fault($w.': cite is a list of citation ids.');
            } else {
                foreach ((array) ($s['cite'] ?? []) as $c) {
                    if (($m = app(FlowCitations::class)->fault($c)) !== null) {
                        $fault($w.': '.$m);
                    }
                }
            }
            // Lane D1 (ruling flow-founding-text, 2026-12-19): the source note of a step. One article or
            // section of the founding text and one plain line. Written only where the rule in the code
            // matches the text.
            if (array_key_exists('source', $s)) {
                $src = $s['source'];
                if (! is_array($src) || array_is_list($src) || array_diff(array_keys($src), ['article', 'line', 'clause']) !== []
                    || ! is_string($src['article'] ?? null) || ! is_string($src['line'] ?? null)) {
                    $fault($w.': source is { article, line }.');
                } else {
                    if (($m = app(FlowCitations::class)->fault('founding:'.$src['article'])) !== null) {
                        $fault($w.': source '.$src['article'].' names no article or section of the founding text.');
                    } elseif (app(FlowCitations::class)->words($src['article']) === []) {
                        // Work row W-0965: the note shows the words of its section, so it names one that has words.
                        $fault($w.': source '.$src['article'].' has no words of its own in the founding text. Name a section.');
                    } elseif (array_key_exists('clause', $src) && ($m = app(FlowCitations::class)->clauseFault($src['article'], $src['clause'])) !== null) {
                        $fault($w.': source '.$m);
                    }
                    $key($src['line'], $w.' source line');
                }
            }
            if (isset($s['closes']) && ! $list($s['closes'])) {
                $fault($w.': closes is a list of setup step ids.');
            }
            if (isset($s['handsFree']) && ! is_bool($s['handsFree'])) {
                $fault($w.': handsFree is true or false.');
            }
            // Work row W-0971: a private step (a juror's vote) is answered and read back by voice in private turns only.
            if (isset($s['private']) && ! (is_bool($s['private']) && in_array($kind, ['choice', 'act'], true))) {
                $fault($w.': private is true or false, on a choice or an act step.');
            }
            if (! empty($s['server']) && ($host === null || ! is_string($id) || ! $host->serves($def, $id))) {
                $fault($w.': a server step needs a host that serves it (the first start: a class in FirstStart::HANDLERS).');
            }

            match ($kind) {
                'choice' => $this->choice($s, $w, $fault, $key),
                'input' => $this->input($s, $w, $fault, $key),
                'info', 'own' => $this->info($s, $w, $fault),
                'act' => $this->act($s, $w, fn (string $m) => $fault(self::later($m, $byId)), $knownWhen, $practises, $key),
                'check' => $this->check($s, $w, $fault, $key),
                default => null,
            };
            $before[] = $id;
        }

        return $out;
    }

    private function choice(array $s, string $w, \Closure $fault, \Closure $key): void
    {
        $opts = $s['options'] ?? null;
        if (! is_array($opts) || ! array_is_list($opts) || count($opts) < 2) {
            $fault($w.': a choice has two or more options.');

            return;
        }
        $seen = [];
        foreach ($opts as $o) {
            $v = is_array($o) ? ($o['value'] ?? null) : null;
            if (! is_string($v) || ! preg_match(FlowRegistry::ID, $v)) {
                $fault($w.': an option value is kebab-case text.');
            } elseif (in_array($v, $seen, true)) {
                $fault($w.': option '.$v.' is used twice.');
            }
            $seen[] = $v;
            if (empty($o['label'])) {
                $fault($w.': an option needs its label key.');
            }
            $key($o['label'] ?? null, $w.' option label');
            $key($o['desc'] ?? null, $w.' option desc');
        }
    }

    private function input(array $s, string $w, \Closure $fault, \Closure $key): void
    {
        $fields = $s['fields'] ?? null;
        if (! is_array($fields) || ! array_is_list($fields) || $fields === []) {
            $fault($w.': an input step has fields.');

            return;
        }
        $seen = [];
        foreach ($fields as $f) {
            $n = is_array($f) ? ($f['name'] ?? null) : null;
            if (! is_string($n) || ! preg_match('/^[a-z][a-z0-9_]{0,39}$/', $n)) {
                $fault($w.': a field name is snake_case.');
            } elseif (in_array($n, $seen, true)) {
                $fault($w.': field '.$n.' is used twice.');
            }
            $seen[] = $n;
            if (! in_array($f['type'] ?? null, self::FIELD_TYPES, true)) {
                $fault($w.': field type must be one of '.implode(', ', self::FIELD_TYPES).'.');
            }
            if (empty($f['label'])) {
                $fault($w.': a field needs its label key.');
            }
            $key($f['label'] ?? null, $w.' field label');
            if (isset($f['max']) && (! is_int($f['max']) || $f['max'] < 1)) {
                $fault($w.': max is a whole number.');
            }
        }
    }

    private function info(array $s, string $w, \Closure $fault): void
    {
        if (! isset($s['read'])) {
            return;
        }
        $svc = $s['read']['service'] ?? null;
        if (! is_string($svc)) {
            $fault($w.': read names a service.');
        } elseif (! isset(FlowActs::SERVICES[$svc])) {
            $fault($w.': service '.$svc.' is not on the allow-list.');
        } elseif (FlowActs::SERVICES[$svc]['writes']) {
            $fault($w.': an info step reads; service '.$svc.' writes.');
        }
    }

    private function check(array $s, string $w, \Closure $fault, \Closure $key): void
    {
        $qs = $s['questions'] ?? null;
        if (! is_array($qs) || ! array_is_list($qs) || $qs === [] || count($qs) > self::MAX_QUESTIONS) {
            $fault($w.': a check step has 1 to '.self::MAX_QUESTIONS.' questions.');

            return;
        }
        if (isset($s['pass']) && (! is_numeric($s['pass']) || $s['pass'] <= 0 || $s['pass'] > 1)) {
            $fault($w.': pass is the share of right answers needed, above 0 and at most 1.');
        }
        if (! empty($s['handsFree'])) {
            $fault($w.': a check step ends on a screen; it is never hands-free.');
        }
        $ids = [];
        foreach ($qs as $q) {
            $qid = is_array($q) ? ($q['id'] ?? null) : null;
            $qw = $w.' question '.(is_string($qid) ? $qid : '?');
            if (! is_string($qid) || ! preg_match(FlowRegistry::ID, $qid)) {
                $fault($qw.': id must be kebab-case.');
            } elseif (in_array($qid, $ids, true)) {
                $fault($qw.': the id is used twice.');
            }
            $ids[] = $qid;
            if (empty($q['q'])) {
                $fault($qw.': a question needs its text key (q).');
            }
            $key($q['q'] ?? null, $qw.' q');
            $opts = $q['options'] ?? null;
            if (! is_array($opts) || ! array_is_list($opts) || count($opts) < 2) {
                $fault($qw.': a question has two or more options.');

                continue;
            }
            $values = [];
            foreach ($opts as $o) {
                $v = is_array($o) ? ($o['value'] ?? null) : null;
                if (! is_string($v) || ! preg_match(FlowRegistry::ID, $v) || in_array($v, $values, true)) {
                    $fault($qw.': an option value is kebab-case text, used once.');
                }
                $values[] = $v;
                if (empty($o['label'])) {
                    $fault($qw.': an option needs its label key.');
                }
                $key($o['label'] ?? null, $qw.' option label');
            }
            if (! in_array($q['answer'] ?? null, $values, true)) {
                $fault($qw.': answer must be one of its option values.');
            }
        }
    }

    private function act(array $s, string $w, \Closure $fault, array $known, bool $practises = false, ?\Closure $key = null): void
    {
        $a = $s['act'] ?? null;
        if (! is_array($a)) {
            $fault($w.': an act step names its act.');

            return;
        }
        // Lane GF4: the act button says the act in plain words ("Cast my vote"), never a generic word.
        if (empty($a['label'])) {
            $fault($w.': an act names its button words (act.label, a key).');
        } elseif ($key !== null) {
            $key($a['label'], $w.' act label');
        }
        $form = $a['form'] ?? null;
        $service = $a['service'] ?? null;
        if (is_string($form) === is_string($service)) {
            $fault($w.': an act names one form or one service.');
        }
        if (is_string($form)) {
            if (! preg_match(self::FORM, $form)) {
                $fault($w.': form '.$form.' is not a form id.');
            } elseif (! FormRegistry::exists($form) || FormRegistry::handlerFor(FormRegistry::canonical($form)) === null) {
                $fault($w.': form '.$form.' has no handler in the engine.');
            }
            if (! empty($s['handsFree'])) {
                $fault($w.': a step that files a form is never hands-free; it ends on a screen.');
            }
            if ($practises && FormRegistry::exists($form)) {
                foreach (app(RehearsalScan::class)->form($form) as $why) {
                    $fault($w.': form '.$form.' cannot be rehearsed ('.$why.'); drop practice from modes.');
                }
            }
        }
        if (is_string($service)) {
            if (! isset(FlowActs::SERVICES[$service])) {
                $fault($w.': service '.$service.' is not on the allow-list.');
            } elseif (! FlowActs::SERVICES[$service]['writes']) {
                $fault($w.': an act writes; service '.$service.' only reads (use an info step).');
            } elseif ($practises) {
                foreach (app(FlowActs::class)->practiceBlock(['service' => $service]) as $why) {
                    $fault($w.': service '.$service.' files a form that cannot be rehearsed ('.$why.'); drop practice from modes.');
                }
            }
        }
        if (isset($a['payload'])) {
            if (! is_array($a['payload']) || array_is_list($a['payload'])) {
                $fault($w.': payload is a map of refs.');
            } else {
                foreach ($a['payload'] as $k => $r) {
                    // One ref, or a list of two or more refs where the first that holds a value counts.
                    if (is_array($r) && (! array_is_list($r) || count($r) < 2)) {
                        $fault($w.' payload '.$k.': a list of refs holds two or more refs.');

                        continue;
                    }
                    foreach (is_array($r) ? $r : [$r] as $one) {
                        foreach (Condition::check(['set' => $one], $known, $w.' payload '.$k) as $m) {
                            $fault($m);
                        }
                    }
                }
            }
        }
        if (isset($a['fixed']) && (! is_array($a['fixed']) || array_is_list($a['fixed']))) {
            $fault($w.': fixed is a map of values.');
        }
        // values: { payload key: { option value: the value the form takes } }.
        if (isset($a['values'])) {
            if (! is_array($a['values']) || array_is_list($a['values'])) {
                $fault($w.': values is a map of payload keys.');
            } else {
                foreach ($a['values'] as $k => $map) {
                    if (! array_key_exists($k, (array) ($a['payload'] ?? []))) {
                        $fault($w.' values '.$k.': names a payload key.');
                    }
                    if (! is_array($map) || $map === [] || array_is_list($map)
                        || array_filter($map, fn ($v, $o) => ! is_string($v) || $v === '' || ! preg_match(FlowRegistry::ID, (string) $o), ARRAY_FILTER_USE_BOTH) !== []) {
                        $fault($w.' values '.$k.': maps a kebab-case option value to a text value.');
                    }
                }
            }
        }
        // Lane GF3-B: sealed keys come from the screen with the act request and are never kept.
        if (isset($a['sealed'])) {
            $sealed = $a['sealed'];
            if (! is_array($sealed) || ! array_is_list($sealed) || $sealed === []
                || array_filter($sealed, fn ($k) => ! is_string($k) || ! preg_match('/^[a-z][a-z0-9_]{0,39}$/', $k)) !== []) {
                $fault($w.': sealed is a list of payload key names.');
            } elseif (array_intersect($sealed, array_keys(array_merge((array) ($a['payload'] ?? []), (array) ($a['fixed'] ?? [])))) !== []) {
                $fault($w.': a sealed key is not also a payload or fixed key.');
            }
            if (! isset($s['screen'])) {
                $fault($w.': a sealed act names the screen that sends its values.');
            }
            if (! empty($s['handsFree'])) {
                $fault($w.': a sealed act ends on a screen; it is never hands-free.');
            }
        }
    }

    /**
     * Lane GF4: the launch entries. { surface, label, subject?, mode?, show? }: the place on a page
     * (FlowLaunch::forSurface), the key of its label, the subject kind the page passes, practice
     * only, and show only while the person may act (may-act) or until the person finished the flow once (first).
     */
    private function launch(array $entries, \Closure $fault, \Closure $key, array $modes): void
    {
        $seen = [];
        foreach ($entries as $i => $l) {
            $w = 'launch '.($i + 1);
            if (! is_array($l) || array_is_list($l)) {
                $fault($w.': a launch entry is an object.');

                continue;
            }
            $surface = $l['surface'] ?? null;
            if (! is_string($surface) || ! preg_match('/^[a-z][a-z0-9-]*(\.[a-z0-9-]+)*$/', $surface)) {
                $fault($w.': surface is a dotted name (me.tasks.empty).');
            } elseif (in_array($surface, $seen, true)) {
                $fault($w.': surface '.$surface.' is used twice.');
            }
            $seen[] = $surface;
            if (empty($l['label'])) {
                $fault($w.': a launch entry needs its label key.');
            }
            $key($l['label'] ?? null, $w.' label');
            if (isset($l['subject']) && (! is_string($l['subject']) || ! preg_match(FlowLaunch::SUBJECT_KIND, $l['subject']))) {
                $fault($w.': subject is the kind of the subject (vote, case).');
            }
            if (isset($l['mode']) && ! (in_array($l['mode'], self::MODES, true) && in_array($l['mode'], $modes, true))) {
                $fault($w.': mode is a mode of the flow.');
            }
            if (isset($l['show']) && ! in_array($l['show'], ['always', 'may-act', 'first'], true)) {
                $fault($w.': show is always, may-act or first.');
            }
        }
    }

    /** A ref to a step of the flow that is not before this one names the real fault. */
    private static function later(string $m, array $byId): string
    {
        return preg_match('/answers\.([a-z0-9-]+)/', $m, $mm) && isset($byId[$mm[1]])
            ? str_replace('names no known answer', 'reads the answer of a step that is not before it', $m)
            : $m;
    }

    /** @return list<mixed> */
    private static function literalsFor(mixed $cond, string $ref): array
    {
        if (! is_array($cond) || array_is_list($cond) || count($cond) !== 1) {
            return [];
        }
        $op = array_key_first($cond);
        $arg = $cond[$op];

        return match (true) {
            in_array($op, ['eq', 'ne'], true) => ($arg[0] ?? null) === $ref ? [$arg[1] ?? null] : [],
            $op === 'in' => ($arg[0] ?? null) === $ref && is_array($arg[1] ?? null) ? $arg[1] : [],
            in_array($op, ['all', 'any'], true) => is_array($arg) ? array_merge([], ...array_map(fn ($c) => self::literalsFor($c, $ref), $arg)) : [],
            $op === 'not' => self::literalsFor($arg, $ref),
            default => [],
        };
    }

    /** @return array<string, mixed>|null the English catalogue of the flow */
    private function catalogue(mixed $name): ?array
    {
        if (! is_string($name) || ! preg_match('/^c_[a-z0-9_]+$/', $name)) {
            return null;
        }
        $file = resource_path('js/i18n/locales/en/'.$name.'.json');
        if (! is_file($file)) {
            return null;
        }
        $cat = json_decode((string) file_get_contents($file), true);

        return is_array($cat) ? $cat : null;
    }

    /** @return list<string>|null the component names of the screens folder */
    private function screens(string $dir): ?array
    {
        if (! isset(self::SCREEN_DIRS[$dir])) {
            return null;
        }
        $path = base_path(self::SCREEN_DIRS[$dir]);

        return is_dir($path) ? array_values(array_map(fn ($f) => basename($f, '.vue'), glob($path.'/*.vue') ?: [])) : [];
    }
}
