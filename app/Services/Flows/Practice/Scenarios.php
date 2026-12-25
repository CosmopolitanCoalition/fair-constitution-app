<?php

namespace App\Services\Flows\Practice;

use App\Models\User;
use App\Services\Assistant\SpokenTasks;
use App\Services\Flows\FlowActs;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\FlowRegistry;
use App\Support\Words;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane GF2: practice scenarios. A scenario is the made-up world a practice run needs, one JSON
 * file in resources/flows/scenarios/<id>.json, named by a flow's `practice` key. It is built
 * INSIDE the rehearsal's rolled-back transaction on every practice request (with the run's earlier
 * practice acts replayed after it), so it never exists outside one request.
 *
 * The file:
 *   id, version
 *   cast    the simulated other participants: [{ as, name }]. Each is a sample person made for the
 *           request. A name is plainly a sample name: "Sample <office or thing>", never a
 *           realistic personal name, room name or place.
 *   world   the things the practice needs, in order: [{ make, as?, for?, with }]. `make` is a
 *           builder on the BUILDERS allow-list; `for` is "holder" (the person practising) or a cast
 *           name; `with` the builder's values. A title or name is a sample name too.
 *   moves   the scripted moves of the others: [{ after, by, act: { form | service, payload, fixed } }].
 *           After the person's act of step `after` is accepted, cast member `by` files the act,
 *           through the same engine and gates. Payload refs read answers.<step>..., world.<as>...
 *           and cast.<as>.id.
 *   prove   the proof walks (lane GF2b, Practice/PracticeProver): [{ name, answers, sealed, expect }].
 *           `php artisan flows:prove-practice` and the bench walk each one end to end.
 *   subject the subject of a practice run (lane GF3-A): { key: "world.<as>.<key>" }. An act payload
 *           reads it as facts.subject.<key>; a read service takes it whole. A real run's subject is
 *           its subject_ref (FlowActs::subject).
 *
 * THE WORDS. A scenario file is written in English. The names, titles and statements a person reads
 * or hears (the cast, the names of the world, the fixed values of a move, the sample answers of a
 * proof walk) go through the translation call when the scenario is played: play() and walkWords().
 * Each one stands in lang/en.json; `node scripts/i18n/extract_flows.mjs --guides --write` adds a new
 * one. get() gives the file as it is written, for the checker.
 *
 * The pilot flows (next lane) add builders for an election, a bill on a floor and a case.
 */
final class Scenarios
{
    public const ID = '/^[a-z][a-z0-9-]{0,39}$/';

    /** A name in a scenario: plainly a sample. */
    public const SAMPLE = '/^Sample [A-Za-z0-9][A-Za-z0-9 ,.\'-]{0,78}$/';

    /** The builders: id => the `with` keys it takes and the keys that are names. */
    public const BUILDERS = [
        'task' => ['with' => ['title', 'day'], 'names' => ['title']],
        // Lane GF3-A: a sample chamber with two floor votes (Worlds/ChamberWorld), a sample court with one case (Worlds/CourtWorld).
        // Work row W-0862: split_bill, split_a, split_b: a second sample legislature of two chambers.
        'chamber' => ['with' => ['bill', 'short_bill', 'members', 'speaker', 'absent', 'split_bill', 'split_a', 'split_b'], 'names' => ['bill', 'short_bill', 'split_bill']],
        'court' => ['with' => ['title', 'court', 'judges', 'advocate', 'stage'], 'names' => ['title', 'court']],
        // Lane GF3-B (Civic\CivicWorlds): `casts` keys list cast names ("holder" is the person
        // practising); `orders` maps an order name to a ranking of cast names.
        'election' => ['with' => ['place', 'seats', 'candidates', 'voters', 'orders'], 'names' => ['place'],
            'casts' => ['candidates', 'voters']],
        'board' => ['with' => ['name', 'place', 'workers', 'owners', 'worker_side', 'orders'], 'names' => ['name', 'place'],
            'casts' => ['owners', 'worker_side']],
        // Lane GF5-B (Worlds\CitizenWorlds): a sample town, an election in its approval phase, an advocate's case.
        'town' => ['with' => ['town', 'region'], 'names' => ['town', 'region']],
        'open-election' => ['with' => ['place', 'board'], 'names' => ['place']],
        'advocate-case' => ['with' => ['title', 'court', 'judges', 'client'], 'names' => ['title', 'court']],
        // Lane GF5-A (Worlds/LegislatureWorlds): a chamber with its Speaker, a committee with its chair, a petition.
        'leg-session' => ['with' => ['members'], 'names' => []],
        // Work rows W-0889, W-0890: an open sitting; the person is a member or the clerk, the first cast member is the Speaker.
        'leg-sitting' => ['with' => ['members', 'seat'], 'names' => []],
        'leg-committee' => ['with' => ['name', 'bill', 'members'], 'names' => ['name', 'bill']],
        'leg-petition' => ['with' => ['title', 'members', 'population', 'board'], 'names' => ['title']],
        // Lane GF5-C (Flows\Home\HomeWorlds): a sample screen waiting to be paired, a sample event today.
        'screen' => ['with' => ['name'], 'names' => ['name']],
        'event' => ['with' => ['title', 'at'], 'names' => ['title']],
        // Work row W-1116 (Flows\Home\HomeWorlds): a sample town the person lives in, large enough to show as an area.
        'map-home' => ['with' => ['town'], 'names' => ['town']],
        // Lane GF11 (Flows\Box\BoxWorlds): a request to link from a sample box.
        'box-link' => ['with' => ['name'], 'names' => ['name']],
        'box-peer-link' => ['with' => ['name'], 'names' => ['name']],
        // Lane GF6-B (Worlds/ExoWorlds): an executive with a law in force, a counted election with its board, a town, a chamber.
        'exo-executive' => ['with' => ['law', 'members'], 'names' => ['law']],
        'exo-count' => ['with' => ['place', 'seats', 'candidates', 'applicant', 'orders', 'ballots'], 'names' => ['place']],
        'exo-town' => ['with' => [], 'names' => []],
        'exo-chamber' => ['with' => ['members'], 'names' => []],
        // Lane GF6-A (Worlds/CourtRoomWorlds): the sample court of `court` moved on to a stage.
        'heard-case' => ['with' => ['title', 'court', 'judges'], 'names' => ['title', 'court']],
        'jury-case' => ['with' => ['title', 'court', 'judges', 'members'], 'names' => ['title', 'court']],
        'witness-case' => ['with' => ['title', 'court', 'judges'], 'names' => ['title', 'court']],
        'appeal-case' => ['with' => ['title', 'court', 'judges'], 'names' => ['title', 'court']],
        // Lane GF9 (Worlds\MoreWorlds): referendum, petition start, committees, emergency powers, a department's board.
        'more-referendum' => ['with' => ['members', 'super'], 'names' => []],
        'more-town' => ['with' => ['members'], 'names' => []],
        'more-committees' => ['with' => ['members', 'speaker', 'panel', 'elected'], 'names' => []],
        'more-emergency' => ['with' => ['members'], 'names' => []],
        'more-department' => ['with' => ['members', 'residents'], 'names' => []],
        // Lane GF12 (Worlds\OrgWorlds): a sample organization to join, its board elections, an agreement, an endorsement.
        'org2-join' => ['with' => ['agent'], 'names' => []],
        'org2-board' => ['with' => ['members', 'voters', 'agent'], 'names' => []],
        // Work row W-0895: `small` names a second sample employer one worker below the first worker seat.
        'org2-workers' => ['with' => ['members', 'voters', 'agent', 'workers', 'small'], 'names' => ['small']],
        'org2-agreement' => ['with' => ['party'], 'names' => []],
        // Work row W-0897: a sample company owned by shares, and a sample buyer with sample money.
        'org2-exchange' => ['with' => ['buyer'], 'names' => []],
        'org2-endorse' => ['with' => ['members'], 'names' => []],
        // Work rows W-0892, W-0898: a sample board that meets, a sample organization whose members meet.
        'org2-board-meeting' => ['with' => ['members', 'seat'], 'names' => []],
        'org2-meeting' => ['with' => ['members', 'agent'], 'names' => []],
        // Lane GF14 (Worlds\RoleWorlds): a court to file before, a chamber's budget, a court seat to nominate to, a department report, an election to schedule.
        'role-court' => ['with' => ['judges', 'members'], 'names' => []],
        'role-budget' => ['with' => ['members'], 'names' => []],
        'role-bench' => ['with' => ['members', 'judges', 'council', 'residents'], 'names' => []],
        'role-department' => ['with' => [], 'names' => []],
        'role-schedule' => ['with' => [], 'names' => []],
        // Work row W-0886 (Worlds\RoleWorlds): a court with the person on its bench and a filed challenge of a law.
        // Work row W-0888 (Worlds\RoleWorlds): a union of two towns and the person's town outside it.
        'role-union' => ['with' => ['members', 'first', 'second'], 'names' => []],
        'role-challenge' => ['with' => ['judges', 'members', 'challenger'], 'names' => []],
    ];

    /** The `with` keys that name cast members: one name, or a list of names. */
    public const CAST_KEYS = ['members', 'speaker', 'absent', 'judges', 'advocate', 'client', 'board'];

    /**
     * The keys of a sample answer or a fixed value that are no words of a language: an id, a code, an
     * address, a name in a domain, a time as the clock reads it, a citation.
     * Twin: NO_WORDS in scripts/i18n/extract_flows.mjs.
     */
    public const NO_WORDS = ['id', 'code', 'email', 'alias', 'host', 'address', 'zone', 'time', 'citation'];

    /** The password text of a sample person: no hash of any password, so no sign-in can match it. */
    public const NO_SIGN_IN = '!practice: a sample person does not sign in';

    /** How many sample worlds this process built (the cost a kept read saves; read by tests and the timing check). */
    public static int $builds = 0;

    /** @var array<string, array>|null */
    private ?array $all = null;

    public function __construct(private readonly ?string $dir = null) {}

    public function dir(): string
    {
        return $this->dir ?? app(FlowRegistry::class)->dir().'/scenarios';
    }

    public function get(string $id): ?array
    {
        if (! preg_match(self::ID, $id)) {
            return null;
        }
        if ($this->all === null) {
            $this->all = [];
            foreach (glob($this->dir().'/*.json') ?: [] as $file) {
                $s = json_decode((string) file_get_contents($file), true);
                if (is_array($s) && is_string($s['id'] ?? null)) {
                    $this->all[$s['id']] = $s + ['_file' => basename($file)];
                }
            }
        }

        return $this->all[$id] ?? null;
    }

    /** A scenario as a person plays it: its words in the language of the reader. Null: no such scenario. */
    public function play(string $id): ?array
    {
        $s = $this->get($id);

        return $s === null ? null : self::inWords($s, fn (string $text): string => Words::of($text));
    }

    /** One proof walk with its sample answers in the language of the reader (the script of the tour). */
    public static function walkWords(array $walk): array
    {
        return self::inWords(['prove' => [$walk]], fn (string $text): string => Words::of($text))['prove'][0];
    }

    /**
     * The words of a scenario that a person reads or hears, as the file writes them: each one needs an
     * entry in lang/en.json.
     *
     * @return list<string>
     */
    public static function texts(array $s): array
    {
        $out = [];
        self::inWords($s, function (string $text) use (&$out): string {
            // The same rule as App\Support\Words: a code is no text.
            if (preg_match('/^[^a-z]*[A-Z]|\s/', $text)) {
                $out[$text] = true;
            }

            return $text;
        });

        return array_map('strval', array_keys($out));
    }

    /**
     * The one list of the places in a scenario that hold words for a person, each passed to $word.
     *
     * @param  \Closure(string): string  $word
     */
    private static function inWords(array $s, \Closure $word): array
    {
        $values = function (array $map) use (&$values, $word): array {
            foreach ($map as $k => $v) {
                if (is_array($v)) {
                    $map[$k] = $values($v);
                } elseif (is_string($v) && ! in_array($k, self::NO_WORDS, true)) {
                    $map[$k] = $word($v);
                }
            }

            return $map;
        };
        foreach ((array) ($s['cast'] ?? []) as $i => $c) {
            if (is_string($c['name'] ?? null)) {
                $s['cast'][$i]['name'] = $word($c['name']);
            }
        }
        foreach ((array) ($s['world'] ?? []) as $i => $thing) {
            foreach (self::BUILDERS[$thing['make'] ?? '']['names'] ?? [] as $k) {
                if (is_string($thing['with'][$k] ?? null)) {
                    $s['world'][$i]['with'][$k] = $word($thing['with'][$k]);
                }
            }
        }
        foreach ((array) ($s['moves'] ?? []) as $i => $mv) {
            if (is_array($mv['act']['fixed'] ?? null)) {
                $s['moves'][$i]['act']['fixed'] = $values($mv['act']['fixed']);
            }
        }
        foreach ((array) ($s['prove'] ?? []) as $i => $walk) {
            foreach (is_array($walk['answers'] ?? null) ? $walk['answers'] : [] as $step => $answer) {
                if (is_array($answer)) {
                    $s['prove'][$i]['answers'][$step] = $values($answer);
                }
            }
        }

        return $s;
    }

    /**
     * The faults of a scenario as a flow uses it. Empty: sound.
     *
     * @return list<string>
     */
    public function validate(array $s, array $def, RehearsalScan $scan): array
    {
        $out = [];
        $w = 'scenario '.($s['id'] ?? '?');
        $fault = function (string $m) use (&$out, $w) {
            $out[] = $w.': '.$m;
        };
        if (! is_string($s['id'] ?? null) || ! preg_match(self::ID, $s['id'])) {
            $fault('id must be kebab-case.');
        } elseif (($s['_file'] ?? $s['id'].'.json') !== $s['id'].'.json') {
            $fault('the file name must be '.$s['id'].'.json.');
        }
        if (! is_int($s['version'] ?? null) || $s['version'] < 1) {
            $fault('version must be a whole number from 1.');
        }
        $cast = [];
        foreach ((array) ($s['cast'] ?? []) as $c) {
            $as = is_array($c) ? ($c['as'] ?? null) : null;
            if (! is_string($as) || ! preg_match(self::ID, $as) || $as === 'holder') {
                $fault('a cast member has a kebab-case name in `as` (not holder).');

                continue;
            }
            if (isset($cast[$as])) {
                $fault('cast member '.$as.' is named twice.');
            }
            $cast[$as] = true;
            if (! is_string($c['name'] ?? null) || ! preg_match(self::SAMPLE, $c['name'])) {
                $fault('cast member '.$as.' needs a plainly sample name ("Sample ..."), never a realistic personal name.');
            }
        }
        $world = [];
        foreach ((array) ($s['world'] ?? []) as $i => $thing) {
            $where = 'world '.($i + 1);
            $make = is_array($thing) ? ($thing['make'] ?? null) : null;
            if (! is_string($make) || ! isset(self::BUILDERS[$make])) {
                $fault($where.': make must be one of '.implode(', ', array_keys(self::BUILDERS)).'.');

                continue;
            }
            $for = $thing['for'] ?? 'holder';
            if ($for !== 'holder' && ! isset($cast[$for])) {
                $fault($where.': for names no cast member.');
            }
            $with = $thing['with'] ?? [];
            if (! is_array($with) || ($with !== [] && array_is_list($with))) {
                $fault($where.': with is a map of values.');

                continue;
            }
            foreach ($with as $k => $v) {
                if (! in_array($k, self::BUILDERS[$make]['with'], true)) {
                    $fault($where.': '.$make.' takes no value '.$k.'.');
                } elseif (in_array($k, self::BUILDERS[$make]['names'], true) && (! is_string($v) || ! preg_match(self::SAMPLE, $v))) {
                    $fault($where.': '.$k.' must be a plainly sample name ("Sample ...").');
                } elseif (in_array($k, self::CAST_KEYS, true)) {
                    foreach ((array) $v as $name) {
                        if (! is_string($name) || ! isset($cast[$name])) {
                            $fault($where.': '.$k.' names no cast member.');
                        }
                    }
                }
            }
            foreach (\App\Services\Flows\Civic\CivicWorlds::faults($make, $with, array_keys($cast)) as $m) {
                $fault($where.': '.$m);
            }
            if (isset($thing['as'])) {
                if (! is_string($thing['as']) || ! preg_match(self::ID, $thing['as']) || isset($world[$thing['as']])) {
                    $fault($where.': as is a kebab-case name used once.');
                } else {
                    $world[$thing['as']] = true;
                }
            }
        }
        // The subject of a practice run: keys of facts.subject, each a ref into the world.
        foreach ((array) ($s['subject'] ?? []) as $k => $ref) {
            if (! is_string($k) || ! preg_match('/^[a-z][a-z0-9_]{0,39}$/', $k) || ! is_string($ref)
                || ! preg_match('/^world\.[a-z0-9-]+(\.[a-z0-9_]+)+$/', $ref) || ! isset($world[explode('.', $ref)[1]])) {
                $fault('subject '.(is_string($k) ? $k : '?').' is a ref into a world thing (world.<as>.<key>).');
            }
        }
        $acts = [];
        foreach ((array) ($def['steps'] ?? []) as $step) {
            if (($step['kind'] ?? null) === 'act' && is_string($step['id'] ?? null)) {
                $acts[] = $step['id'];
            }
        }
        foreach ((array) ($s['moves'] ?? []) as $i => $mv) {
            $where = 'move '.($i + 1);
            if (! is_array($mv) || ! in_array($mv['after'] ?? null, $acts, true)) {
                $fault($where.': after names no act step of flow '.($def['id'] ?? '?').'.');
            }
            if (! isset($cast[$mv['by'] ?? ''])) {
                $fault($where.': by names no cast member.');
            }
            $act = $mv['act'] ?? null;
            $form = is_array($act) ? ($act['form'] ?? null) : null;
            $service = is_array($act) ? ($act['service'] ?? null) : null;
            if (is_string($form) === is_string($service)) {
                $fault($where.': a move names one form or one service.');
            } elseif (is_string($service) && ! (FlowActs::SERVICES[$service]['writes'] ?? false)) {
                $fault($where.': service '.$service.' is not a writing service on the allow-list.');
            } elseif (is_string($form)) {
                try {
                    foreach ($scan->form($form) as $why) {
                        $fault($where.': form '.$form.' cannot be rehearsed: '.$why.'.');
                    }
                } catch (\InvalidArgumentException) {
                    $fault($where.': form '.$form.' is not a form.');
                }
            }
            foreach ((array) ($act['payload'] ?? []) as $k => $ref) {
                if (! is_string($ref) || ! preg_match('/^(answers|world|cast)\.[a-z0-9-]+(\.[a-z0-9_]+)*$/', $ref)) {
                    $fault($where.': payload '.$k.' is a ref into answers, world or cast.');
                } elseif (str_starts_with($ref, 'cast.') && ! isset($cast[explode('.', $ref)[1]])) {
                    $fault($where.': payload '.$k.' names no cast member.');
                } elseif (str_starts_with($ref, 'world.') && ! isset($world[explode('.', $ref)[1]])) {
                    $fault($where.': payload '.$k.' names no world thing.');
                }
            }
        }

        // The proof walks (Practice/PracticeProver): each names steps of the flow.
        $steps = [];
        foreach ((array) ($def['steps'] ?? []) as $step) {
            if (is_string($step['id'] ?? null)) {
                $steps[$step['id']] = (string) ($step['kind'] ?? 'own');
            }
        }
        foreach ((array) ($s['prove'] ?? []) as $i => $walk) {
            $where = 'proof walk '.($i + 1);
            if (! is_array($walk) || ! is_string($walk['name'] ?? null) || ! preg_match(self::ID, $walk['name'])) {
                $fault($where.': a walk has a kebab-case name.');

                continue;
            }
            foreach (['answers' => null, 'sealed' => 'act', 'expect' => 'act'] as $part => $kind) {
                $map = $walk[$part] ?? [];
                if (! is_array($map) || ($map !== [] && array_is_list($map))) {
                    $fault($where.': '.$part.' is a map by step.');

                    continue;
                }
                foreach (array_keys($map) as $id) {
                    if (! isset($steps[$id]) || ($kind !== null && $steps[$id] !== $kind) || ($kind === null && in_array($steps[$id], ['act', 'check'], true))) {
                        $fault($where.': '.$part.' names '.$id.', which is no '.($kind ?? 'answered').' step of flow '.($def['id'] ?? '?').'.');
                    }
                }
            }
        }

        return $out;
    }

    /**
     * Builds the scenario for one practice request. Call it only inside a rehearsal.
     *
     * @return array{cast: array<string, array{user: User, name: string, acts: bool}>, world: array<string, array>}
     */
    public function build(array $s, FlowHolder $holder): array
    {
        if (! Rehearsal::open()) {
            throw new \LogicException('A scenario is built only inside a rehearsal.');
        }
        self::$builds++;
        // The cast members who file a scripted move. Only they and the person practising meet an act
        // gate, so only they need the sample training of a sample office (Worlds\SampleOffices).
        $acting = [];
        foreach ((array) ($s['moves'] ?? []) as $mv) {
            $acting[(string) ($mv['by'] ?? '')] = true;
        }
        $cast = [];
        $people = $this->samplePeople(array_map(fn ($c) => (string) $c['name'], array_values((array) ($s['cast'] ?? []))));
        foreach (array_values((array) ($s['cast'] ?? [])) as $i => $c) {
            $cast[$c['as']] = ['user' => $people[$i], 'name' => (string) $c['name'], 'acts' => isset($acting[$c['as']])];
        }
        $world = [];
        \App\Services\Flows\Civic\CivicWorlds::reset();
        Worlds\CitizenWorlds::reset();
        foreach ((array) ($s['world'] ?? []) as $i => $thing) {
            $for = ($thing['for'] ?? 'holder') === 'holder' ? $holder->user : ($cast[$thing['for']]['user'] ?? null);
            $made = match ($thing['make']) {
                'task' => $this->task($for, (array) ($thing['with'] ?? [])),
                'chamber' => app(Worlds\ChamberWorld::class)->build($for, $cast, (array) ($thing['with'] ?? [])),
                'court' => app(Worlds\CourtWorld::class)->build($for, $cast, (array) ($thing['with'] ?? [])),
                'election', 'board' => app(\App\Services\Flows\Civic\CivicWorlds::class)->build(
                    (string) $thing['make'], (array) ($thing['with'] ?? []), $holder, $cast, (string) $s['id'], (string) ($thing['as'] ?? $i)),
                'town', 'open-election', 'advocate-case' => app(Worlds\CitizenWorlds::class)->build(
                    (string) $thing['make'], (array) ($thing['with'] ?? []), $holder, $cast, (string) $s['id'], (string) ($thing['as'] ?? $i)),
                'leg-session', 'leg-sitting', 'leg-committee', 'leg-petition' => app(Worlds\LegislatureWorlds::class)->build((string) $thing['make'], $for, $cast, (array) ($thing['with'] ?? [])),
                'screen', 'event', 'map-home' => app(\App\Services\Flows\Home\HomeWorlds::class)->build((string) $thing['make'], $for, (array) ($thing['with'] ?? [])),
                'box-link', 'box-peer-link' => app(\App\Services\Flows\Box\BoxWorlds::class)->build((string) $thing['make'], $for, (array) ($thing['with'] ?? [])),
                'exo-executive', 'exo-count', 'exo-town', 'exo-chamber' => app(Worlds\ExoWorlds::class)->build((string) $thing['make'], $for, $cast, (array) ($thing['with'] ?? [])),
                'heard-case', 'jury-case', 'witness-case', 'appeal-case' => app(Worlds\CourtRoomWorlds::class)->build((string) $thing['make'], $holder->user, $cast, (array) ($thing['with'] ?? [])),
                'more-referendum', 'more-town', 'more-committees', 'more-emergency', 'more-department' => app(Worlds\MoreWorlds::class)->build((string) $thing['make'], $holder->user, $cast, (array) ($thing['with'] ?? [])),
                'org2-join', 'org2-board', 'org2-workers', 'org2-agreement', 'org2-endorse', 'org2-board-meeting', 'org2-meeting', 'org2-exchange' => app(Worlds\OrgWorlds::class)->build((string) $thing['make'], $holder->user, $cast, (array) ($thing['with'] ?? [])),
                'role-court', 'role-budget', 'role-bench', 'role-department', 'role-schedule', 'role-challenge', 'role-union' => app(Worlds\RoleWorlds::class)->build((string) $thing['make'], $holder->user, $cast, (array) ($thing['with'] ?? [])),
            };
            if (isset($thing['as'])) {
                $world[$thing['as']] = $made;
            }
        }

        return ['cast' => $cast, 'world' => $world];
    }

    /**
     * The sample people of a cast, in the order of the names: one insert and one read for all of
     * them. A sample person cannot sign in: the password column holds a fixed text that is no hash
     * of any password (hashing a random one for each person was most of the cost of a build, and
     * the row is gone with the rehearsal).
     *
     * @param  list<string>  $names
     * @return list<User>
     */
    private function samplePeople(array $names): array
    {
        if ($names === []) {
            return [];
        }
        $now = now();
        $terms = Schema::hasColumn('users', 'terms_accepted_at');
        $rows = [];
        foreach ($names as $name) {
            $id = (string) Str::uuid();
            $rows[] = ['id' => $id, 'name' => $name, 'email' => 'practice-'.$id.'@practice.invalid',
                'password' => self::NO_SIGN_IN, 'created_at' => $now, 'updated_at' => $now] + ($terms ? ['terms_accepted_at' => $now] : []);
        }
        DB::table('users')->insert($rows);
        $made = User::query()->whereIn('id', array_column($rows, 'id'))->get()->keyBy(fn (User $u) => (string) $u->getKey());

        return array_map(fn (array $r) => $made[$r['id']] ?? throw new \LogicException('A sample person was not made.'), $rows);
    }

    private function task(?User $for, array $with): array
    {
        if ($for === null) {
            return [];
        }
        $title = (string) ($with['title'] ?? __('Sample task'));
        $day = in_array($with['day'] ?? null, ['today', 'tomorrow'], true) ? ' '.$with['day'] : '';
        $tz = (string) ($for->timezone ?? 'UTC') ?: 'UTC';
        app(SpokenTasks::class)->add((string) $for->getKey(), $title.$day, $tz);

        return ['title' => $title, 'for' => (string) $for->getKey()];
    }
}
