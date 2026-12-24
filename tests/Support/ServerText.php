<?php

namespace Tests\Support;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Scalar;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

/**
 * W-0983: finds the English text that server code writes for a person and that does not go
 * through the translation call __(). It reads the syntax tree of a PHP file, so a comment, a
 * regular expression or a column name is never taken for text.
 *
 * Two users: tests/Unit/ServerFixedTextTest.php (no new fixed text) and the command
 * `php scripts/i18n/server_text.php --write` (puts the found text through __() and adds the
 * English entries). Nothing is translated here.
 *
 * A finding is one of
 *   fixed   a text in running code, outside __(). The command can move it.
 *   static  a text in a constant, a property default or a config file. PHP allows no call there.
 *           The code that reads it passes it to __() or to App\Support\Words, and the text stands
 *           in the English catalogue.
 */
final class ServerText
{
    /** Array keys whose value a person reads. A short label (no full stop) counts only under these. */
    private const LABEL_KEYS = ['label', 'title', 'heading', 'hint', 'help', 'message', 'error', 'problem', 'note', 'detail', 'reason', 'text', 'why', 'say', 'words', 'summary', 'description'];

    /** Calls whose first text argument a person reads, also when it is a short label. */
    private const LABEL_CALLS = ['say', 'refuse', 'no'];

    /** Calls that take text no person reads: logs, database statements, comparisons and patterns. */
    private const SILENT_FUNCTIONS = ['str_contains', 'str_starts_with', 'str_ends_with', 'strpos', 'stripos', 'strcmp', 'in_array', 'array_search', 'error_log', 'logger', 'assert', 'config', 'env', 'define', 'constant', 'trigger_error', 'hash', 'hash_equals', 'fwrite', 'str_replace', 'strtr', 'file_put_contents'];

    private const SILENT_CLASSES = ['DB', 'Log', 'Schema', 'Cache', 'Process', 'Http'];

    private const SILENT_METHODS = ['selectRaw', 'whereRaw', 'orWhereRaw', 'orderByRaw', 'groupByRaw', 'havingRaw', 'fromRaw', 'raw', 'statement', 'unprepared', 'select', 'selectOne', 'scalar', 'where', 'orWhere', 'whereIn', 'info', 'warning', 'debug', 'log', 'whereExists',
        // The permanent records: the public record and the audit chain hold one language. The record
        // translation (app/Services/RecordTranslation) serves them in the language of the reader.
        'publish', 'publishSystem', 'publishMany', 'append', 'enact', 'enactDirect', 'enactFounding', 'enactFoundingMany',
        // The public-domain register (Art. III §5) is a sealed permanent record too.
        'dedicate'];

    /** The kinds of a public record. A row with one of them is on its way to that record. */
    private const RECORD_KINDS = ['act', 'bill', 'certification', 'minutes', 'opinion', 'participation', 'registration', 'testimony', 'vote'];

    /** Exceptions that report a fault in the code itself. */
    private const FAULTS = ['LogicException', 'BadMethodCallException', 'JsonException', 'ErrorException'];

    /**
     * The allowed cases: "path#method" (a pattern) => why its text stays outside the call. A new
     * line here needs a reason of the same kind. Text for a person is not a reason.
     */
    public const ALLOWED = [
        '#^app/Console/#' => 'The command line of the box. It speaks English to the person who runs the box.',
        '#^app/(Services/Autoscale/(?!AutoscaleRunControl)|Services/Geodata/(?!GeodataRemediationService)|Services/Districting/LeafGiantResolver\.php|Services/InitialDistrictMapService\.php|Support/(Autoscale\w*|WorldBuildVerifier)\.php|Jobs/(Autoscale|Geodata))#' => 'The lanes of the map build. They write these lines into the rows of the build with no reader, and later lanes read the rows, so a row holds one language. App\\Support\\MarkedText says the progress line, the title of a map check and the reason of a review row in the language of the reader where a page shows them. The answers to a button and the refusals of a map page are in the call.',
        '#^app/Services/DistrictingService\.php#' => 'A hardened file with a marked text, as below. The refusals that a map page shows enter the call there, through App\\Support\\MarkedText (LegislatureController). The progress line of the build enters it there too.',
        '#^app/Domain/Counting/#' => 'The counting core, a hardened surface with a marked text. The rounds a person reads are worded by App\\Http\\Presenters\\StvRoundPresenter, not here.',
        '#^app/Domain/Ballots/(BallotCrypto\.php|BallotBox\.php\#(participantKeyset|decryptReferendumForCount|opened|openingKey)$)#' => 'Faults of a key, a stored row or a caller. The forms check a ballot before it comes here, and the fault stops a count, not a voter.',
        '#^app/(Services/Demo/|Services/Dev/RoleUsers\.php|Jobs/Sim|Support/SimWorldCounters)#' => 'The simulation. Its console pages are left out of the page scan too (tests/js/i18nRawScan.test.mjs), and its lines are stored on the rows of the run. RoleUsers writes made-up records.',
        '#^app/Services/Flows/(FlowValidator\.php|Practice/)#' => 'The checker of the guide files and the practice worlds: made-up example records and messages for the writer of a guide.',
        '#^app/Services/(VoteCountingService|ElectionLifecycleService|ApprovalService|ConstitutionalValidator|Organizations/CoDeterminationService)\.php#' => 'The hardened files. ConstitutionalVersionService marks their exact text, and boxes compare the mark, so this work does not change them. The refusals of the validator are in the call already; the others stand in App\\Support\\MarkedText and enter the call where they are shown (bootstrap/app.php, BallotTools).',
        '#/SubforumReconciler\.php\#gatherLiveObjects$#' => 'The names of stored rooms. The reconciler compares them with the names it makes, so they keep one language.',
        '#^app/Services/Federation/Copy/MeshCopyRestore\.php\#(NO_KEY|WAITS)$#' => 'Marks stored on a copied row. The restore finds its rows by the mark in a query, so the mark is the same for every reader and every run.',
        '#^app/Services/Media/Details/MediaDetails\.php\#NO_PICTURE$#' => 'A mark stored on a row. The picture step finds its rows by the mark in a query, so the mark is the same for every reader and every run.',
        '#^app/Services/Credentials/Domains/LocalTestIssuer\.php\#NAME$#' => 'The name written into a test certificate and stored as its issuer. A certificate holds one name.',
        '#^app/Services/Mesh/TwoNodeCheck\.php\#exportFor$#' => 'The block for the work list. The program docs/plans/ui/tools/apply_work_changes.py reads it, and the work list is in English. The page shows the same results in the language of the reader beside it.',
        '#^app/Services/Assistant/ModuleDocs\.php#' => 'Writes the documents under docs/, which are in English.',
        '#^(config/(cga/education|constitution/vote_types)\.php|app/Services/Flows/Offers/OfferFacts\.php\#NO_PLACE|app/Services/Flows/Offers/OfferRules\.php\#NO_GUIDE|app/Services/DataReviewService\.php\#DECISION_VALUES)#' => 'Notes beside a rule, for the reader of the code or of the command line. No page shows them.',
        '#^app/Services/Node/TemplateOrganizations\.php\#ORGS$#' => 'The stored record of an organization: its own words.',
        '#^app/Services/I18n/LanguagePackageCatalog\.php\#(readme|instructions|export|NAMESPACE_CONTEXT)$#' => 'The text for the translator in a language package. It is the English source by design.',
        '#^app/Services/Assistant/AssistantService\.php\#(viaModel|instructions|summarize|remembered|rightNow|guide|toolSchemas)$#' => 'Text for the language model.',
        '#^app/Services/Assistant/(SetupGuide\.php\#promptLines|ThisItem\.php\#line|Memories\.php\#promptBlock|Publish/PostDraftWriter\.php\#instructions|Brain/(AgentQuestionBrain|CodingAgentBrain)\.php\#(prompt|SPOKEN)|Brain/BrainSwitch\.php\#since|ReadContent\.php\#RULE)$#' => 'Text for the language model.',
        '#^app/Services/(Admin/Lab/LabAgentBrain\.php\#prompt|Media/(Decks/DeckDrafter|Translation/CaptionTranslator)\.php\#instructions|Messages/Translation/MessageTranslations\.php\#viaModel)$#' => 'Text for the language model.',
    ];

    private Standard $printer;

    private string $code = '';

    /** @var list<array{line: int, fn: string, kind: string, text: string, from: int, to: int, new: string}> */
    private array $found = [];

    public function __construct()
    {
        $this->printer = new Standard;
    }

    /** Data files outside config/: a script writes them, so their text is read like the text of a config file. */
    private const DATA_FILES = ['app/Services/Assistant/Forms/derived_fields.php'];

    /**
     * Tables of short words that a person reads, as "path#CONSTANT". A short word looks like a code
     * to the scan, so the table is named here, and each of its texts needs an English entry.
     */
    public const WORD_TABLES = [
        'app/Support/SettingLabels.php#NAMES', 'app/Support/StatusWords.php#WORDS', 'app/Support/MarkedText.php#TEMPLATES', 'app/Support/MarkedText.php#LINES',
        'app/Services/Assistant/Community/MyCases.php#STEPS', 'app/Services/Assistant/Community/MyCases.php#PARTIES',
        'app/Services/Flows/FlowRefusal.php#PLAIN',
        'app/Services/Mesh/TwoNodeCheck.php#LABELS', 'app/Services/Mesh/TwoNodeRows.php#ROWS',
    ];

    /** Config files whose "name" is a name a person reads. In other config files it names a queue, a store or a key. */
    private const NAMED_CONFIG = ['config/constitution/powers.php'];

    /** The path of the file in hand, for the two lists above. */
    private string $path = '';

    /** Is this place on the list of allowed cases? */
    public static function allowed(string $path, string $fn): bool
    {
        foreach (array_keys(self::ALLOWED) as $pattern) {
            if (preg_match($pattern, $path.'#'.$fn)) {
                return true;
            }
        }

        return false;
    }

    /** The PHP files of the server: path from the root of the repository => full path. @return array<string, string> */
    public static function files(string $root): array
    {
        $out = [];
        foreach (['app', 'routes', 'config'] as $dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.$dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() === 'php') {
                    $out[ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($root))), '/')] = $file->getPathname();
                }
            }
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    /**
     * The findings of one file, without the allowed places. The text of a config file is always
     * static: it is read before a language is known.
     *
     * @return list<array{line: int, fn: string, kind: string, text: string, from: int, to: int, new: string}>
     */
    public function findings(string $path, string $code): array
    {
        $out = [];
        $this->path = $path;
        try {
            $found = $this->scan($code);
        } finally {
            $this->path = '';
        }
        foreach ($found as $f) {
            if (str_starts_with($path, 'config/') || in_array($path, self::DATA_FILES, true)) {
                $f['kind'] = 'static';
            }
            if (! self::allowed($path, $f['fn'])) {
                $out[] = $f;
            }
        }

        return $out;
    }

    /** @return list<array{line: int, fn: string, kind: string, text: string, from: int, to: int, new: string}> */
    public function scan(string $code): array
    {
        $this->code = $code;
        $this->found = [];
        $tree = (new ParserFactory)->createForNewestSupportedVersion()->parse($code) ?? [];
        $tree = (new NodeTraverser(new ParentConnectingVisitor))->traverse($tree);
        foreach ($tree as $node) {
            $this->visit($node);
        }

        return $this->found;
    }

    /** The code with every fixed text put through __(). Static text and allowed places stay. */
    public function rewrite(string $path, string $code): string
    {
        $finds = array_filter($this->findings($path, $code), fn ($f) => $f['kind'] === 'fixed');
        usort($finds, fn ($a, $b) => $b['from'] <=> $a['from']);
        foreach ($finds as $f) {
            $code = substr($code, 0, $f['from']).$f['new'].substr($code, $f['to'] + 1);
        }

        return $code;
    }

    /** Every text of the file that needs an English entry: named in __(), or static. @return list<string> */
    public function needed(string $path, string $code): array
    {
        $texts = str_starts_with($path, 'app/Console/') ? [] : $this->named($code);
        foreach ($this->findings($path, $code) as $f) {
            if ($f['kind'] === 'static') {
                $texts[] = $f['text'];
            }
        }

        // A group key (validation.required) is a line of a language file, not a sentence.
        return array_values(array_unique(array_filter($texts, fn ($t) => trim($t) !== '' && ! preg_match('/^[a-z0-9_-]+(\.[A-Za-z0-9_-]+)+$/', $t))));
    }

    /** The English value of a new entry: the text with plain punctuation (tests/js/noLongDashes.test.mjs). */
    public static function english(string $text): string
    {
        return strtr((string) preg_replace('/(?<=\d)\s*[–—]\s*(?=\d)/u', ' to ', $text), [' — ' => ': ', ' – ' => ': ', '—' => ', ', '–' => ' to ']);
    }

    /** The texts that the views name in __() or @lang(). @return list<string> */
    public static function viewTexts(string $root): array
    {
        $out = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/resources/views', \FilesystemIterator::SKIP_DOTS)) as $file) {
            preg_match_all('/(?:__|@lang)\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'/', (string) file_get_contents($file->getPathname()), $m);
            foreach ($m[1] as $text) {
                $out[] = strtr($text, ["\\'" => "'", '\\\\' => '\\']);
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * The texts of the connector templates (resources/connectors) that a person reads:
     * App\Services\Integrations\ConnectorTemplates::worded puts the same ones through the call. @return list<string>
     */
    public static function connectorTexts(string $root): array
    {
        $out = [];
        foreach (glob($root.'/resources/connectors/*.json') ?: [] as $file) {
            $t = (array) json_decode((string) file_get_contents($file), true);
            array_push($out, $t['name'] ?? '', $t['does'] ?? '', $t['secret'] ?? '', ...array_column($t['fields'] ?? [], 'label'));
            foreach ($t['actions'] ?? [] as $action) {
                array_push($out, $action['name'] ?? '', ...array_column($action['params'] ?? [], 'label'));
            }
        }

        // The names of the secrets an organization pastes stand in a constant too.
        array_push($out, ...array_column((new \ReflectionClassConstant(\App\Services\Organizations\OrgKeyServices::class, 'ALL'))->getValue(), 'secret'));

        // The same rule as App\Support\Words: a code is no text.
        return array_values(array_unique(array_filter($out, fn ($t) => is_string($t) && preg_match('/^[^a-z]*[A-Z]|\s/', $t))));
    }

    /** Lane guide-core: every text of the guides that connect a service (resources/guides/connect). @return list<string> */
    public static function guideTexts(string $root): array
    {
        return \App\Services\Integrations\ConnectGuides::texts($root);
    }

    /** Every text that __(), trans_choice() or StoredText::of() names in the code. @return list<string> */
    public function named(string $code): array
    {
        $tree = (new ParserFactory)->createForNewestSupportedVersion()->parse($code) ?? [];
        $out = [];
        foreach ((new NodeFinder)->find($tree, fn (Node $n) => $this->isCall($n)) as $call) {
            if (! isset($call->args[0]) || ! $call->args[0] instanceof Node\Arg) {
                continue;
            }
            foreach ($this->branches($call->args[0]->value) as $text) {
                $out[] = $text;
            }
        }

        return array_values(array_unique($out));
    }

    /** Is this the translation call: __(), trans_choice(), or App\Support\StoredText::of(), which makes the call for each reader? */
    private function isCall(Node $n): bool
    {
        return ($n instanceof Expr\FuncCall && $n->name instanceof Node\Name && in_array($n->name->getLast(), ['__', 'trans_choice'], true))
            || ($n instanceof Expr\StaticCall && $n->class instanceof Node\Name && $n->class->getLast() === 'StoredText' && $n->name instanceof Node\Identifier && $n->name->name === 'of');
    }

    /**
     * The refusals of a file whose text has no way into the catalogue: a ConstitutionalViolation (or
     * a class of its kind) made with a literal outside the call. A text that comes from a variable or
     * from another exception is worded, and checked, where it is made.
     *
     * @return list<array{line: int, text: string}>
     */
    public function bareRefusals(string $code): array
    {
        $this->code = $code;
        $tree = (new ParserFactory)->createForNewestSupportedVersion()->parse($code) ?? [];
        $tree = (new NodeTraverser(new ParentConnectingVisitor))->traverse($tree);
        $finder = new NodeFinder;
        $kinds = ['ConstitutionalViolation', 'TrainingRequired', 'DoubleVoteException'];
        $extends = $finder->findFirst($tree, fn (Node $n) => $n instanceof Node\Stmt\Class_ && $n->extends !== null && in_array($n->extends->getLast(), $kinds, true)) !== null;
        $out = [];
        foreach ($finder->find($tree, fn (Node $n) => ($n instanceof Expr\New_ && $n->class instanceof Node\Name && in_array($n->class->getLast(), $kinds, true))
            || ($extends && $n instanceof Expr\StaticCall && $n->class instanceof Node\Name && $n->class->toString() === 'parent' && $n->name instanceof Node\Identifier && $n->name->name === '__construct')) as $new) {
            $first = $new->args[0] ?? null;
            if (! $first instanceof Node\Arg || ($new instanceof Expr\New_ && $new->class->getLast() === 'DoubleVoteException')) {
                continue;
            }
            foreach ($this->literals($first->value) as $text) {
                $out[] = ['line' => $new->getStartLine(), 'text' => $text];
            }
        }

        return $out;
    }

    /**
     * The lines that a map build stores and a page shows later: the progress line (phase_label, beat()), the
     * title of a map check and the reasons of a review row. App\Support\MarkedText knows each one.
     *
     * @return list<string> each with :name for a value
     */
    public function buildLines(string $code): array
    {
        $this->code = $code;
        $tree = (new ParserFactory)->createForNewestSupportedVersion()->parse($code) ?? [];
        $tree = (new NodeTraverser(new ParentConnectingVisitor))->traverse($tree);
        $out = [];
        foreach ((new NodeFinder)->find($tree, fn (Node $n) => true) as $n) {
            $value = match (true) {
                $n instanceof Node\ArrayItem && $n->key instanceof Scalar\String_ && in_array($n->key->value, ['phase_label', 'title', 'reason', 'reasons'], true) => $n->value,
                $n instanceof Expr\Assign && $n->var instanceof Expr\ArrayDimFetch && $n->var->dim === null && $n->var->var instanceof Expr\Variable
                    && in_array($n->var->var->name, ['reasons', 'typeBReasons', 'notes'], true) => $n->expr,
                $n instanceof Expr\MethodCall && $n->name instanceof Node\Identifier && $n->name->name === 'beat' && isset($n->args[1]) => $n->args[1]->value,
                default => null,
            };
            foreach ($value instanceof Expr\Array_ ? array_map(fn ($i) => $i->value, $value->items) : [$value] as $line) {
                if ($line instanceof Node && ! $this->isCall($line)) {
                    array_push($out, ...array_filter($this->literals($line), fn ($t) => preg_match('/[a-z]{2,} \S/', $t)));
                }
            }
        }

        return array_values(array_unique($out));
    }

    /** The texts with a word of two letters or more that stand outside the call, with :name for a value. @return list<string> */
    private function literals(Node $n): array
    {
        if ($this->isCall($n) || $n instanceof Expr\Closure || $n instanceof Expr\ArrowFunction) {
            return [];
        }
        if ($n instanceof Scalar\String_ || $n instanceof Scalar\InterpolatedString || $n instanceof BinaryOp\Concat || $this->isSprintf($n)) {
            $parts = $this->isSprintf($n) ? ($this->sprintfParts($n) ?? [$n]) : ($this->parts($n) ?? [$n]);
            $words = array_filter($parts, fn ($p) => is_string($p) && preg_match('/[A-Za-z]{2,}/', $p));
            if ($words !== []) {
                return [trim((string) $this->template($n)[0]) ?: implode(' ', $words)];
            }

            return array_merge([], ...array_map(fn ($p) => $p instanceof Node && $p !== $n ? $this->literals($p) : [], $parts));
        }

        return match (true) {
            $n instanceof Expr\Ternary => [...($n->if ? $this->literals($n->if) : []), ...$this->literals($n->else)],
            $n instanceof BinaryOp\Coalesce => [...$this->literals($n->left), ...$this->literals($n->right)],
            $n instanceof Expr\Match_ => array_merge([], ...array_map(fn ($a) => $this->literals($a->body), $n->arms)),
            default => [],
        };
    }

    /** @return list<string> the texts an argument can be: 'a', $x ? 'a' : 'b', $x ?? 'a' */
    private function branches(Expr $e): array
    {
        return match (true) {
            $e instanceof Scalar\String_ => [$e->value],
            $e instanceof Expr\Ternary => [...($e->if ? $this->branches($e->if) : []), ...$this->branches($e->else)],
            $e instanceof BinaryOp\Coalesce => $this->branches($e->right),
            $e instanceof Expr\Match_ => array_merge(...array_map(fn ($a) => $this->branches($a->body), $e->arms)),
            $e instanceof BinaryOp\Concat => $this->literalOf($e) === null ? [] : [$this->literalOf($e)],
            default => [],
        };
    }

    private function literalOf(Expr $e): ?string
    {
        if ($e instanceof Scalar\String_) {
            return $e->value;
        }
        if ($e instanceof BinaryOp\Concat) {
            $l = $this->literalOf($e->left);
            $r = $this->literalOf($e->right);

            return $l === null || $r === null ? null : $l.$r;
        }

        return null;
    }

    private function visit(Node $node): void
    {
        $template = $node instanceof Scalar\String_ || $node instanceof Scalar\InterpolatedString || $node instanceof BinaryOp\Concat || $this->isSprintf($node);
        if ($template) {
            [$text, $values, $before, $after] = $this->template($node);
            if ($text !== null && ! $this->silent($node) && ($this->forAPerson($text, $node) || $this->inWordTable($node, $text))) {
                $static = $this->isStatic($node);
                $this->found[] = [
                    'line' => $node->getStartLine(),
                    'fn' => $this->ownerOf($node),
                    'kind' => $static ? 'static' : 'fixed',
                    'text' => $text,
                    'from' => $node->getStartFilePos(),
                    'to' => $node->getEndFilePos(),
                    'new' => $before.$this->call($text, $values).$after,
                ];

                return;
            }
        }
        if ($this->isCall($node)) {
            // The text itself is in the call. Its values may hold more text.
            foreach (array_slice($node->args, 1) as $arg) {
                $this->visit($arg);
            }

            return;
        }
        foreach ($node->getSubNodeNames() as $name) {
            $sub = $node->$name;
            foreach (is_array($sub) ? $sub : [$sub] as $child) {
                if ($child instanceof Node) {
                    $this->visit($child);
                }
            }
        }
    }

    private function isSprintf(Node $n): bool
    {
        return $n instanceof Expr\FuncCall && $n->name instanceof Node\Name && $n->name->getLast() === 'sprintf'
            && ($n->args[0] ?? null) instanceof Node\Arg && $this->literalOf($n->args[0]->value) !== null;
    }

    // ── The text of a node, with a :name for each value ─────────────────────────────────────────

    /** @return array{?string, array<string, string>, string, string} text, values, code before, code after */
    private function template(Node $node): array
    {
        $parts = $this->isSprintf($node) ? $this->sprintfParts($node) : $this->parts($node);
        if ($parts === null) {
            return [null, [], '', ''];
        }
        // A value before or after a complete sentence is not a part of that sentence.
        $before = $after = '';
        while (count($parts) > 1 && ! is_string($parts[0]) && is_string($parts[1]) && preg_match('/^\s+[A-Z]/', $parts[1])) {
            $before .= $this->source($parts[0]).'.';
            array_shift($parts);
        }
        while (count($parts) > 1 && ! is_string(end($parts)) && is_string($parts[count($parts) - 2]) && preg_match('/[.?!]\s+$/', $parts[count($parts) - 2])) {
            $after = '.'.$this->source(end($parts)).$after;
            array_pop($parts);
        }
        if (is_string($parts[0]) && preg_match('/^\s+/', $parts[0], $m) && trim($parts[0]) !== '') {
            $before .= $this->quote($m[0]).'.';
            $parts[0] = ltrim($parts[0]);
        }
        $last = count($parts) - 1;
        if (is_string($parts[$last]) && preg_match('/\s+$/', $parts[$last], $m) && trim($parts[$last]) !== '') {
            $after = '.'.$this->quote($m[0]).$after;
            $parts[$last] = rtrim($parts[$last]);
        }
        $text = '';
        $values = [];
        foreach ($parts as $i => $part) {
            if (is_string($part)) {
                $text .= $part;

                continue;
            }
            $source = $this->source($part);
            $name = array_search($source, $values, true);
            if ($name === false) {
                $base = $name = $this->nameOf($part);
                for ($k = 2; isset($values[$name]); $k++) {
                    $name = $base.'_'.$k;
                }
                $values[$name] = $source;
            }
            // A placeholder with a letter right after it ("{$n}s") cannot be told from a longer name.
            if (isset($parts[$i + 1]) && is_string($parts[$i + 1]) && preg_match('/^[A-Za-z0-9_]/', $parts[$i + 1])) {
                return [null, [], '', ''];
            }
            $text .= ':'.$name;
        }

        return [$text, $values, $before, $after];
    }

    /** @return ?list<string|Node> */
    private function parts(Node $n): ?array
    {
        if ($n instanceof Scalar\String_) {
            return in_array($n->getAttribute('kind'), [Scalar\String_::KIND_HEREDOC, Scalar\String_::KIND_NOWDOC], true) ? null : [$n->value];
        }
        if ($n instanceof Scalar\InterpolatedString) {
            if ($n->getAttribute('kind') === Scalar\String_::KIND_HEREDOC) {
                return null;
            }

            return array_map(fn ($p) => $p instanceof Node\InterpolatedStringPart ? $p->value : $p, $n->parts);
        }
        if ($n instanceof BinaryOp\Concat) {
            $l = $this->parts($n->left);
            $r = $this->parts($n->right);
            if ($l === null || $r === null) {
                return null;
            }
            if (is_string(end($l)) && is_string($r[0])) {
                $l[count($l) - 1] .= array_shift($r);
            }

            return [...$l, ...$r];
        }

        return [$n];
    }

    /** @return ?list<string|Node> */
    private function sprintfParts(Expr\FuncCall $call): ?array
    {
        $format = $this->literalOf($call->args[0]->value);
        $bits = preg_split('/(%%|%[^%a-zA-Z]*[a-zA-Z])/', $format, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        $out = [];
        $next = 1;
        foreach ($bits as $bit) {
            if ($bit === '%%' || $bit[0] !== '%') {
                $bit = $bit === '%%' ? '%' : $bit;
                is_string(end($out) ?: null) ? $out[count($out) - 1] .= $bit : $out[] = $bit;

                continue;
            }
            if (preg_match('/^%(?:(\d+)\$)?([sd])$/', $bit, $m)) {
                $arg = $call->args[$m[1] !== '' ? (int) $m[1] : $next] ?? null;
                $next += $m[1] === '' ? 1 : 0;
                if (! $arg instanceof Node\Arg || $arg->unpack) {
                    return null;
                }
                $out[] = $arg->value;

                continue;
            }
            // A width or a precision (%.2f): the value keeps its own sprintf.
            $arg = $call->args[$next++] ?? null;
            if (! $arg instanceof Node\Arg || $arg->unpack || str_contains($bit, '$')) {
                return null;
            }
            $out[] = new Expr\FuncCall(new Node\Name('sprintf'), [new Node\Arg(new Scalar\String_($bit)), new Node\Arg($arg->value)]);
        }

        return $out === [] ? null : $out;
    }

    /** The source of a value, with the fixed text inside it put through __() too. */
    private function source(Node $n): string
    {
        $from = $n->getAttribute('startFilePos');
        if ($from === null || $n->getAttribute('parent') instanceof Scalar\InterpolatedString) {
            return $this->printer->prettyPrintExpr($n);
        }
        $outer = $this->found;
        $this->found = [];
        $this->visit($n);
        $inner = array_filter($this->found, fn ($f) => $f['kind'] === 'fixed');
        $this->found = $outer;
        usort($inner, fn ($a, $b) => $b['from'] <=> $a['from']);
        $src = substr($this->code, $from, $n->getEndFilePos() - $from + 1);
        foreach ($inner as $f) {
            $src = substr($src, 0, $f['from'] - $from).$f['new'].substr($src, $f['to'] + 1 - $from);
        }
        $loose = $n instanceof Expr\Ternary || $n instanceof BinaryOp || $n instanceof Expr\Assign;

        // A value of a concatenation stands in brackets in the source; the brackets are not in its position.
        return $loose ? '('.$src.')' : $src;
    }

    private function nameOf(Node $n): string
    {
        $name = match (true) {
            $n instanceof Expr\Variable && is_string($n->name) => $n->name,
            ($n instanceof Expr\PropertyFetch || $n instanceof Expr\NullsafePropertyFetch) && $n->name instanceof Node\Identifier => $n->name->name === 'value' || $n->name->name === 'id' ? $this->nameOf($n->var).'_'.$n->name->name : $n->name->name,
            $n instanceof Expr\ArrayDimFetch && $n->dim instanceof Scalar\String_ => $n->dim->value,
            $n instanceof Expr\ArrayDimFetch => $this->nameOf($n->var),
            $n instanceof Expr\ClassConstFetch && $n->name instanceof Node\Identifier => strtolower($n->name->name),
            $n instanceof Expr\Cast => $this->nameOf($n->expr),
            $n instanceof BinaryOp\Coalesce => $this->nameOf($n->left),
            $n instanceof BinaryOp && ! $n instanceof BinaryOp\Concat => $this->nameOf($n->left),
            $n instanceof Expr\FuncCall && $n->name instanceof Node\Name => match (strtolower($n->name->getLast())) {
                'count' => 'count',
                'implode' => isset($n->args[1]) ? $this->nameOf($n->args[1]->value) : 'list',
                'sprintf' => isset($n->args[1]) ? $this->nameOf($n->args[1]->value) : 'value',
                default => isset($n->args[0]) && $n->args[0] instanceof Node\Arg ? $this->nameOf($n->args[0]->value) : 'value',
            },
            $n instanceof Expr\StaticCall && isset($n->args[0]) && $n->args[0] instanceof Node\Arg => $this->nameOf($n->args[0]->value),
            $n instanceof Expr\MethodCall && $n->name instanceof Node\Identifier => in_array($n->name->name, ['format', 'toDateString', 'diffForHumans', 'isoFormat'], true) ? 'date' : $n->name->name,
            default => 'value',
        };
        $name = trim(strtolower((string) preg_replace(['/([a-z0-9])([A-Z])/', '/[^A-Za-z0-9]+/'], ['$1_$2', '_'], $name)), '_');
        $name = match ($name) {
            'n', 'i' => 'count',
            'e', 'get_message' => 'error',
            'implode', 'join' => 'list',
            default => $name,
        };

        return strlen($name) < 2 || strlen($name) > 30 || ! preg_match('/^[a-z][a-z0-9_]*$/', $name) ? 'value' : $name;
    }

    /** @param array<string, string> $values */
    private function call(string $text, array $values): string
    {
        if ($values === []) {
            return '__('.$this->quote($text).')';
        }
        $pairs = [];
        foreach ($values as $name => $source) {
            $pairs[] = "'".$name."' => ".(str_starts_with($source, '(') && str_ends_with($source, ')') && ! str_contains(substr($source, 1, -1), ')') ? substr($source, 1, -1) : $source);
        }

        return '__('.$this->quote($text).', ['.implode(', ', $pairs).'])';
    }

    private function quote(string $text): string
    {
        if (preg_match('/[\n\t\r]/', $text)) {
            return '"'.strtr($text, ['\\' => '\\\\', '"' => '\\"', '$' => '\\$', "\n" => '\\n', "\t" => '\\t', "\r" => '\\r']).'"';
        }

        return "'".strtr($text, ['\\' => '\\\\', "'" => "\\'"])."'";
    }

    // ── Is it text for a person? ────────────────────────────────────────────────────────────────

    private function forAPerson(string $text, Node $node): bool
    {
        $t = trim($text);
        // SQL, patterns, markup, paths and addresses.
        if (preg_match('/^(AND|OR) .*(= \?|IS NULL|IN \()|\{\"|\"\s*::|\b(SELECT|INSERT INTO|UPDATE|DELETE FROM|CREATE (TEMP|TABLE|INDEX)|ALTER TABLE|COALESCE|EXISTS|WHERE|JOIN)\b|::(jsonb|uuid|int|text)|\(\?[:<!=]|<\?|<\/?[a-z]+[^>]*>|\\\\[bdsw]/', $t)) {
            return false;
        }
        $bare = preg_replace('/(?<![A-Za-z0-9])(:[a-z][a-z0-9_]*)+/', '', $t);
        // A citation names a law or a form. It is the same in every language.
        $cite = preg_replace('/\b(Art\.?|Arts\.?|Article|Articles)\s*[IVX]+|§+\s*[\d.–-]+|\b(F|WF|I|CLK|R|W)-[A-Z0-9-]+|CGA Forms Catalog|as implemented/', '', $bare);
        $words = preg_match_all('/[A-Za-z][a-z]+/', $cite);
        if ($words === 0 || ($cite !== $bare && $words < 3 && ! preg_match('/[.?!]$/', $t))) {
            return false;
        }
        if (! preg_match('/^["\'“(]?([A-Z0-9]|:[a-z])/', $t)) {
            return false;
        }
        $sentence = $words >= 2 && preg_match('/[a-z]{2,}[^A-Za-z]+[a-z]{2,}/', $t)
            && (preg_match('/[.?!]["\')”]?$/', $t) || ($words >= 4 && preg_match('/(:[a-z][a-z0-9_]*|:|\))$/', $t)));
        if ($sentence) {
            return true;
        }

        // A short label: only where the place says that a person reads it.
        return ! preg_match('/^(:[a-z][a-z0-9_]*|[A-Z0-9_.:\/-]+)$/', $t) && ! preg_match('/^\S*[_\/@]\S*$/', $t)
            && preg_match('/[a-z]{2,}/', (string) $bare) && preg_match('/^["\'“(]?([A-Z]|:[a-z])/', $t) && $this->isLabelPlace($node);
    }

    /** A text of a table of short words (WORD_TABLES). An id and a name of a step in it are codes. */
    private function inWordTable(Node $node, string $text): bool
    {
        if ($this->path === '' || ! $this->isStatic($node) || ! in_array($this->path.'#'.$this->ownerOf($node), self::WORD_TABLES, true)) {
            return false;
        }

        return preg_match('/[a-z]{2,}/', $text) === 1 && ! preg_match('/^\S*[_\/@]\S*$/', $text) && ! str_starts_with($text, 'Art.');
    }

    private function isLabelPlace(Node $node): bool
    {
        $child = $node;
        $p = $node->getAttribute('parent');
        while ($p instanceof Expr\Ternary || $p instanceof BinaryOp\Coalesce || $p instanceof Node\MatchArm || $p instanceof Expr\Match_) {
            $child = $p;
            $p = $p->getAttribute('parent');
        }
        if ($p instanceof Node\ArrayItem) {
            // Under "name" running code also stores the names of records. In a constant it is the name of a part of the product.
            return $p->value === $child && $p->key instanceof Scalar\String_
                && (in_array($p->key->value, self::LABEL_KEYS, true) || ($p->key->value === 'name' && ($this->isStatic($node) || in_array($this->path, self::NAMED_CONFIG, true))));
        }
        if ($p instanceof Node\Arg) {
            $call = $p->getAttribute('parent');
            $name = $call->name ?? null;
            if (($call instanceof Expr\MethodCall || $call instanceof Expr\StaticCall) && $name instanceof Node\Identifier) {
                return in_array($name->name, self::LABEL_CALLS, true)
                    || ($name->name === 'with' && isset($call->args[1]) && $call->args[1] === $p && $call->args[0]->value instanceof Scalar\String_ && in_array($call->args[0]->value->value, ['status', 'error', 'success', 'warning'], true));
            }
            if ($call instanceof Expr\FuncCall && $name instanceof Node\Name) {
                return in_array($name->getLast(), ['abort', 'abort_if', 'abort_unless'], true);
            }
        }

        return false;
    }

    /** A place whose text no person reads, or whose text is a key and not a value. */
    private function silent(Node $node): bool
    {
        $child = $node;
        $label = true;
        while (($p = $child->getAttribute('parent')) !== null) {
            if ($p instanceof Node\Attribute) {
                return true;
            }
            if (($p instanceof Node\ArrayItem && $p->key === $child) || ($p instanceof Expr\ArrayDimFetch && $p->dim === $child) || ($p instanceof Node\MatchArm && $p->body !== $child)) {
                return true;
            }
            if ($p instanceof BinaryOp\Identical || $p instanceof BinaryOp\NotIdentical || $p instanceof BinaryOp\Equal || $p instanceof BinaryOp\NotEqual) {
                return true;
            }
            // One row of many for the public record.
            if ($p instanceof Expr\Array_ && $this->isRecordRow($p)) {
                return true;
            }
            // A citation is the same in every language.
            if (($p instanceof Expr\Assign && $p->var instanceof Expr\Variable && $p->var->name === 'citation') || ($p instanceof Node\ArrayItem && $p->key instanceof Scalar\String_ && $p->key->value === 'citation') || ($p instanceof Node\Const_ && $p->name->name === 'CITATION')) {
                return true;
            }
            if ($p instanceof Expr\FuncCall && $p->name instanceof Node\Name) {
                $fn = strtolower($p->name->getLast());
                if ($label && (str_starts_with($fn, 'preg_') || in_array($fn, self::SILENT_FUNCTIONS, true))) {
                    return true;
                }
            }
            if ($p instanceof Expr\StaticCall && $p->class instanceof Node\Name && in_array($p->class->getLast(), self::SILENT_CLASSES, true)) {
                return true;
            }
            if (($p instanceof Expr\MethodCall || $p instanceof Expr\NullsafeMethodCall) && $p->var !== $child && $p->name instanceof Node\Identifier && in_array($p->name->name, self::SILENT_METHODS, true)) {
                return true;
            }
            if ($p instanceof Expr\New_ && $p->class instanceof Node\Name) {
                $class = $p->class->getLast();
                if (in_array($class, self::FAULTS, true) || (in_array($class, ['ConstitutionalViolation', 'TrainingRequired'], true) && ($p->args[0] ?? null) !== $child)) {
                    return true;
                }
            }
            if ($p instanceof Node\Stmt || $p instanceof Expr\Closure || $p instanceof Expr\ArrowFunction || $p instanceof Node\Const_) {
                return false;
            }
            $child = $p;
        }

        return false;
    }

    /** A row with the kind, the title and the body of a public record. */
    private function isRecordRow(Expr\Array_ $row): bool
    {
        $keys = [];
        foreach ($row->items as $item) {
            if ($item !== null && $item->key instanceof Scalar\String_) {
                $keys[$item->key->value] = $item->value;
            }
        }

        // The title and the text of a law, for LawEnactmentService.
        if (array_keys($keys) === ['title', 'text']) {
            return true;
        }

        return isset($keys['kind'], $keys['title'], $keys['body']) && $keys['kind'] instanceof Scalar\String_ && in_array($keys['kind']->value, self::RECORD_KINDS, true);
    }

    /** The method, constant or property that holds the node. */
    private function ownerOf(Node $node): string
    {
        for ($p = $node->getAttribute('parent'); $p !== null; $p = $p->getAttribute('parent')) {
            if ($p instanceof Node\Stmt\ClassMethod || $p instanceof Node\Stmt\Function_ || $p instanceof Node\Const_ || $p instanceof Node\PropertyItem) {
                return $p->name->toString();
            }
        }

        return '';
    }

    private function isStatic(Node $node): bool
    {
        for ($p = $node->getAttribute('parent'); $p !== null; $p = $p->getAttribute('parent')) {
            if ($p instanceof Node\Const_ || $p instanceof Node\PropertyItem || $p instanceof Node\Param || $p instanceof Node\Stmt\EnumCase || $p instanceof Node\Stmt\Static_) {
                return true;
            }
            if ($p instanceof Node\FunctionLike) {
                return false;
            }
        }

        return false;
    }
}
