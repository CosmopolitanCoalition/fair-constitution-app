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
        '#^(app/Console/|routes/console\.php)#' => 'The command line of the box. It speaks English to the person who runs the box.',
        '#^app/(Services/Autoscale/(?!AutoscaleRunControl)|Services/Geodata/(?!GeodataRemediationService)|Services/Districting/LeafGiantResolver\.php|Services/InitialDistrictMapService\.php|Support/(Autoscale\w*|WorldBuildVerifier)\.php|Jobs/(Autoscale|Geodata))#' => 'The lanes of the map build. They write these lines into the rows of the build with no reader, and later lanes read the rows, so a row holds one language. App\\Support\\MarkedText says the progress line, the title of a map check and the reason of a review row in the language of the reader where a page shows them. The answers to a button and the refusals of a map page are in the call.',
        '#^app/Services/DistrictingService\.php#' => 'A hardened file with a marked text, as below. The refusals that a map page shows enter the call there, through App\\Support\\MarkedText (LegislatureController). The progress line of the build enters it there too.',
        '#^app/Domain/Counting/#' => 'The counting core, a hardened surface with a marked text. The rounds a person reads are worded by App\\Http\\Presenters\\StvRoundPresenter, not here.',
        '#^app/Domain/Ballots/(BallotCrypto\.php|BallotBox\.php\#(participantKeyset|decryptReferendumForCount|opened|openingKey)$)#' => 'Faults of a key, a stored row or a caller. The forms check a ballot before it comes here, and the fault stops a count, not a voter.',
        '#^app/(Services/Demo/|Services/Dev/RoleUsers\.php|Jobs/(Sim|RunSim)|Support/SimWorldCounters)#' => 'The simulation. Its console pages are left out of the page scan too (tests/js/i18nRawScan.test.mjs), and its lines are stored on the rows of the run. RoleUsers writes made-up records.',
        '#^app/Services/Flows/(FlowValidator\.php|Practice/(PracticeProver\.php|RehearsalScan\.php|Proof/))#' => 'The checkers of the guide files and of practice: messages for the writer of a guide and for the command line.',
        '#^app/Services/Flows/Practice/Scenarios\.php\#validate$#' => 'The faults of a scenario file, for the writer of a guide.',
        '#^app/Services/Flows/Practice/Worlds/SampleOffices\.php\#trained$#' => 'A note in an audit entry of a rehearsal. The entry is rolled back with the run; no page shows it.',
        '#^app/Services/(VoteCountingService|ElectionLifecycleService|ApprovalService|ConstitutionalValidator|Organizations/CoDeterminationService)\.php#' => 'The hardened files. ConstitutionalVersionService marks their exact text, and boxes compare the mark, so this work does not change them. The refusals of the validator are in the call already; the others stand in App\\Support\\MarkedText and enter the call where they are shown (bootstrap/app.php, BallotTools).',
        '#/SubforumReconciler\.php\#gatherLiveObjects$#' => 'The names of stored rooms. The reconciler compares them with the names it makes, so they keep one language.',
        '#^app/Services/Federation/Copy/MeshCopyRestore\.php\#(NO_KEY|WAITS)$#' => 'Marks stored on a copied row. The restore finds its rows by the mark in a query, so the mark is the same for every reader and every run.',
        '#^app/Services/Media/Details/MediaDetails\.php\#NO_PICTURE$#' => 'A mark stored on a row. The picture step finds its rows by the mark in a query, so the mark is the same for every reader and every run.',
        '#^app/Services/Credentials/Domains/LocalTestIssuer\.php\#NAME$#' => 'The name written into a test certificate and stored as its issuer. A certificate holds one name.',
        '#^app/Services/Mesh/TwoNodeCheck\.php\#exportFor$#' => 'The block for the work list. The program docs/plans/ui/tools/apply_work_changes.py reads it, and the work list is in English. The page shows the same results in the language of the reader beside it.',
        '#^app/Services/Assistant/ModuleDocs\.php#' => 'Writes the documents under docs/, which are in English.',
        '#^(config/(cga/education|constitution/vote_types)\.php|app/Services/Flows/Offers/OfferFacts\.php\#NO_PLACE|app/Services/Flows/Offers/OfferRules\.php\#NO_GUIDE|app/Services/DataReviewService\.php\#DECISION_VALUES)#' => 'Notes beside a rule, for the reader of the code or of the command line. No page shows them.',
        '#^app/Services/(Assistant/NodeAssistant\.php\#SECRET_NAME|Node/PublicAccess\.php\#SECRET_NAME|Node/RelayPlan\.php\#SECRET_NAMES)$#' => 'The name of a stored key. PersonalSecrets::keep finds the key of the same name and replaces it, so the name is the same for every reader and every run.',
        '#^app/Services/Display/BoxCopies\.php\#FOLDER$#' => 'The name of a folder on the disk. A second copy must find the same folder, so the name is the same for every reader.',
        '#^app/Services/Node/TemplateOrganizations\.php\#ORGS$#' => 'The stored record of an organization: its own words.',
        '#^app/Services/I18n/LanguagePackageCatalog\.php\#(readme|instructions|export|NAMESPACE_CONTEXT|qa)$#' => 'The text for the translator in a language package. It is the English source by design.',
        // Wave R: the cases the wide rules found that are no text for a reader.
        '#/SocialTopologyReconcilerService\.php\#reconcile\w+$#' => 'The names of stored rooms of an institution. Every member sees the same room, so its name keeps one language.',
        '#^app/(Domain/Forms/Handlers/FundsTransfer\.php\#duesPayment|Services/Economy/ShareTradeService\.php\#buy|Services/Economy/Mesh/SharedLedger\.php\#reverse)$#' => 'A memo line stored on a ledger entry. The ledger is a permanent record and holds one language.',
        '#^app/Services/Judiciary/(CaseService\.php\#recordAppealEffectOnOriginal|DoubleJeopardyClaims\.php\#decide)$#' => 'The title of a public record of a court. The record translation serves it in the language of the reader.',
        '#^app/(Domain/Forms/Handlers/MotionEvidenceRuling\.php\#BODY|Services/Monitoring/MonitorTasks\.php\#LIST_NAME|Services/Setup/Steps/S7_5\.php\#NAME|Services/Mesh/Probes/SharedItemsProbe\.php\#TITLE|Services/Organizations/CoalitionSeedService\.php\#COALITION_NAME|Http/Controllers/Personal/Api/ConversationsApiController\.php\#store)$#' => 'A name or a mark stored on a row. The class finds its row by this text in a query, so the text is the same for every reader and every run.',
        '#^app/(Http/Controllers/NodeMail/NodeMailInboundController\.php\#check|Http/Controllers/Oidc/OidcAuthorizationController\.php\#authorize|Services/Organizations/Discord/HttpDiscordRoleApi\.php\#REASON|Domain/Forms/NoopBallotBoxDelegate\.php\#commit)$#' => 'An answer in the protocol of another program (a mail server, a sign-in client, the Discord log) or a note of the code. No reader of a page sees it.',
        '#^app/(Services/Auth/SessionRegistry\.php\#device|Services/Payments/Providers/\w+\.php\#name|Services/Watches/WatchWords\.php\#sayUnit)$#' => 'Names of products and units (Firefox, Windows, Stripe, Mbps). They are the same in every language.',
        '#^app/Services/Legislature/MinutesDraftBuilder\.php\#(render|ADDENDUM_HEADING|build|memberNames|attendance)$#' => 'The draft of the minutes of a session. The minutes are a public record in one language, and the record translation serves them in the language of the reader.',
        '#^app/(Services/Folders/ShareConfig\.php\#(generate|plain)|Services/I18n/LanguagePackageCatalog\.php\#(import|registryRow)|Services/Sites/SiteSearch\.php\#head)$#' => 'The name of a folder on the home network, the code of a script (Latn), or a type of schema.org for a search engine. One name for every reader.',
        '#^config/cga/media\.php#' => 'The titles and file names of the recorded videos. A video has its title in its own language file.',
        '#^app/Services/Assistant/AssistantService\.php\#(viaModel|instructions|sharedInstructions|roomInstructions|summarize|remembered|rightNow|guide|toolSchemas)$#' => 'Text for the language model.',
        '#^app/Support/ReaderLanguage\.php\#answerLine$#' => 'Text for the language model: the one line that names the answer language of the person.',
        '#^app/Services/Assistant/(SetupGuide\.php\#promptLines|ThisItem\.php\#line|Memories\.php\#promptBlock|Sessions/SessionMemories\.php\#promptBlock|Publish/PostDraftWriter\.php\#instructions|Brain/(AgentQuestionBrain|CodingAgentBrain)\.php\#(prompt|SPOKEN)|Brain/BrainSwitch\.php\#since|ReadContent\.php\#(RULE|toolResult))$#' => 'Text for the language model.',
        // W-1111: the words the node gives to a coding agent of the box. No person reads them on a page.
        '#^app/Services/Admin/Code/AgentWords\.php\#(build|review|notes|sender)$#' => 'Text for the coding agent program.',
        '#^app/Services/(Admin/Lab/LabAgentBrain\.php\#prompt|Media/(Decks/DeckDrafter|Translation/CaptionTranslator)\.php\#instructions|Messages/Translation/MessageTranslations\.php\#viaModel)$#' => 'Text for the language model.',
        '#^app/Services/OpenSocial/(OpenSocial|SocialPosts)\.php\#document$#' => 'The words of the ActivityPub protocol (Person, Note, Image). Other servers read them, and the protocol fixes each one.',
        '#^app/Services/Outside/PhoneAttendantBrain\.php\#(instructions|tools|lines|summaryPrompt)$#' => 'Text for the language model: the standing text, the tool list and the summary order of a telephone call (W-0622).',
    ];

    /**
     * Wave R: places where the wide rules (a phrase with a capital, a one-word label) are not in
     * force. Empty since the lanes joined: the wide rules hold in every folder.
     *
     * @var array<string, string>
     */
    public const WAITS = [];

    private Standard $printer;

    private string $code = '';

    /** Do the wide rules hold for the file that is read now? */
    private bool $wide = true;

    /**
     * Wave R: files of lists for a page, where more keys hold a label: path => keys. In other
     * running code "name" is the name of a stored record, so the key counts only here.
     */
    private const LIST_FILES = [
        'app/Support/NodeCatalog.php' => ['name', 'kind', 'unit', 'connects', 'jarvis', 'here'],
    ];

    /** @var list<string> the extra label keys of the file that is read now */
    private array $listKeys = [];

    /** The value of a sentence that is on its way into the call now: words in it are words of that sentence. */
    private ?Node $valueRoot = null;

    /** @var list<array{string, int}> the functions of the file that pass a parameter to the call */
    private array $carried = [];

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
        $this->wide = ! self::waits($path);
        $this->listKeys = self::LIST_FILES[$path] ?? [];
        $this->path = $path;
        foreach ($this->scan($code) as $f) {
            if (str_starts_with($path, 'config/') || in_array($path, self::DATA_FILES, true)) {
                $f['kind'] = 'static';
            }
            if (! self::allowed($path, $f['fn'])) {
                $out[] = $f;
            }
        }

        $this->wide = true;
        $this->listKeys = [];
        $this->path = '';

        return $out;
    }

    /** Is the file in a folder where the wide rules wait? */
    public static function waits(string $path): bool
    {
        foreach (array_keys(self::WAITS) as $pattern) {
            if (preg_match($pattern, $path)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array{line: int, fn: string, kind: string, text: string, from: int, to: int, new: string}> */
    public function scan(string $code): array
    {
        $this->code = $code;
        $this->found = [];
        $tree = (new ParserFactory)->createForNewestSupportedVersion()->parse($code) ?? [];
        $tree = (new NodeTraverser(new ParentConnectingVisitor))->traverse($tree);
        $this->carried = $this->carriers($tree);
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
            $f = $t['followers'] ?? []; // lane follower-counts
            array_push($out, $f['note'] ?? '', $f['permission'] ?? '', $f['target']['label'] ?? '', $f['target']['where'] ?? '', $f['public']['label'] ?? '', $f['public']['where'] ?? '');
            array_push($out, $t['posts']['note'] ?? '', $t['posts']['permission'] ?? ''); // W-1114
            array_push($out, $t['ads']['none'] ?? '', $t['ads']['permission'] ?? '', $t['figures']['note'] ?? ''); // W-1114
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
    public static function connectGuideTexts(string $root): array
    {
        return \App\Services\Integrations\ConnectGuides::texts($root);
    }

    /**
     * The texts of the guide files that a person reads and that stand in no page catalogue: the words of
     * the practice scenarios (Scenarios::play puts them through the call), the fixed values of a flow's
     * acts (FlowActs::payload) and the names of the founding text (FlowCitations). The words of the
     * founding text itself (founding/text.txt) are not here. `node scripts/i18n/extract_flows.mjs
     * --guides` reads the same ones. @return list<string>
     */
    public static function guideTexts(string $root): array
    {
        $read = fn (string $file): array => (array) json_decode((string) file_get_contents($file), true);
        $out = [];
        foreach (glob($root.'/resources/flows/scenarios/*.json') ?: [] as $file) {
            array_push($out, ...\App\Services\Flows\Practice\Scenarios::texts($read($file)));
        }
        foreach (glob($root.'/resources/flows/*.json') ?: [] as $file) {
            foreach ($read($file)['steps'] ?? [] as $step) {
                foreach ((array) ($step['act']['fixed'] ?? []) as $value) {
                    // The same rule as App\Support\Words: a code is no text.
                    if (is_string($value) && preg_match('/^[^a-z]*[A-Z]|\s/', $value)) {
                        $out[] = $value;
                    }
                }
            }
        }
        array_push($out, ...array_values((array) ($read($root.'/resources/flows/founding/articles.json')['articles'] ?? [])));

        return array_values(array_unique($out));
    }

    /**
     * Wave R: lists of words in a constant that reach the call word by word (App\Support\Words::word),
     * where the name of the constant is not on the line of the call: [class, constant].
     */
    public const WORD_LISTS = [
        [\App\Services\Backup\BackupAlerts::class, 'KIND_WORDS'],
        [\App\Services\Backup\BackupAlerts::class, 'KIND_BARE'],
        [\App\Services\Backup\BackupAlerts::class, 'ACTION_WORDS'],
        [\App\Services\Sites\Import\HtmlToBlocks::class, 'UNMAPPED'],
        [\App\Services\Sites\Import\LifterLmsImport::class, 'COURSE_EXTRAS'],
        [\App\Services\Dav\ICalendar::class, 'NO_TITLE'],
        [\App\Services\Dav\VCard::class, 'NO_NAME'],
    ];

    /**
     * Wave R: the texts that reach the call from data and not from a literal on the line of the
     * call: the word lists above, the shared exercises, the kinds of an election, the names of
     * the powers and the words of the stored codes (App\Support\CodeWords).
     * Each one needs an English entry, or the translation run never sees it.
     *
     * @return list<string>
     */
    public static function dataTexts(string $root): array
    {
        $out = [];
        foreach (self::WORD_LISTS as [$class, $constant]) {
            $list = (array) (new \ReflectionClassConstant($class, $constant))->getValue();
            array_walk_recursive($list, function ($text) use (&$out) {
                $out[] = $text;
            });
        }
        foreach (\App\Services\Workouts\ExerciseCatalogue::all() as $row) {
            array_push($out, $row['name'], $row['muscles'], $row['equipment']);
        }
        foreach ((new \ReflectionClass(\App\Models\Election::class))->getConstants() as $name => $kind) {
            if (str_starts_with($name, 'KIND_')) {
                array_push($out, \App\Models\Election::kindLabel($kind), ucfirst(\App\Models\Election::kindLabel($kind)));
            }
        }
        foreach ((array) require $root.'/config/constitution/powers.php' as $power) {
            $out[] = $power['name'] ?? '';
        }
        foreach (\App\Support\CodeWords::lists() as $name => $codes) {
            foreach ($codes as $code) {
                $words = str_replace('_', ' ', (string) $code);
                $out[] = str_ends_with($name, '+') ? ucfirst($words) : $words;
            }
        }
        // The title of a chamber vote is its type in words, with a capital.
        foreach (array_keys((array) require $root.'/config/constitution/vote_types.php') as $type) {
            $out[] = ucfirst(str_replace('_', ' ', (string) $type));
        }

        return array_values(array_unique(array_filter($out, fn ($t) => is_string($t) && preg_match('/[A-Za-z]{2,}/', $t))));
    }

    /**
     * Wave R: the names of the fields that the code validates: the keys of a list of rules given to
     * validate(), validateWithBag(), Validator::make() or validator(), or returned by rules(). A
     * validation sentence names the field (":attribute"), so each name needs words in
     * lang/en/validation.php under "attributes". A key with a dot (items.*.name) is left out: its
     * message names the place in the list.
     *
     * @return list<string>
     */
    public static function ruleFields(string $code): array
    {
        if (! preg_match('/validate|Validator|rules\s*\(/', $code)) {
            return [];
        }
        $tree = (new ParserFactory)->createForNewestSupportedVersion()->parse($code) ?? [];
        $finder = new NodeFinder;
        $lists = [];
        foreach ($finder->find($tree, fn (Node $n) => $n instanceof Expr\MethodCall || $n instanceof Expr\StaticCall || $n instanceof Expr\FuncCall) as $call) {
            $name = $call->name instanceof Node\Identifier ? $call->name->name : ($call->name instanceof Node\Name ? $call->name->getLast() : '');
            $at = match (true) {
                $call instanceof Expr\MethodCall && $name === 'validate' => 0,
                $call instanceof Expr\MethodCall && $name === 'validateWithBag' => 1,
                $call instanceof Expr\StaticCall && $name === 'make' && $call->class instanceof Node\Name && $call->class->getLast() === 'Validator' => 1,
                $call instanceof Expr\FuncCall && $name === 'validator' => 1,
                default => null,
            };
            if ($at !== null && ($call->args[$at] ?? null) instanceof Node\Arg && $call->args[$at]->value instanceof Expr\Array_) {
                $lists[] = $call->args[$at]->value;
            }
        }
        foreach ($finder->findInstanceOf($tree, Node\Stmt\ClassMethod::class) as $method) {
            if ($method->name->name === 'rules') {
                foreach ($finder->findInstanceOf($method->getStmts() ?? [], Node\Stmt\Return_::class) as $return) {
                    if ($return->expr instanceof Expr\Array_) {
                        $lists[] = $return->expr;
                    }
                }
            }
        }
        $out = [];
        foreach ($lists as $list) {
            foreach ($list->items as $item) {
                if ($item?->key instanceof Scalar\String_ && preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $item->key->value)) {
                    $out[] = $item->key->value;
                }
            }
        }

        return array_values(array_unique($out));
    }

    /** The words Laravel shows for a field with no entry: first_name and firstName read "first name". */
    public static function fieldWords(string $field): string
    {
        return str_replace('_', ' ', strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $field)));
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
        $finder = new NodeFinder;
        // A list or a text written inside Words::of(...) or Words::word(...).
        foreach ($finder->findInstanceOf($tree, Expr\StaticCall::class) as $call) {
            if (! $this->isWords($call) || ! ($call->args[0] ?? null) instanceof Node\Arg) {
                continue;
            }
            $keys = null;
            if (($call->args[1] ?? null) instanceof Node\Arg && $call->args[1]->value instanceof Expr\Array_) {
                $keys = [];
                foreach ($call->args[1]->value->items as $item) {
                    if ($item?->value instanceof Scalar\String_) {
                        $keys[] = $item->value->value;
                    }
                }
            }
            $any = $call->name->name === 'word' || $call->class->getLast() === 'CodeWords';
            foreach ($this->listed($call->args[0]->value, $keys) as $text) {
                // The same rule as App\Support\Words::of: a code is no text.
                if ($any || preg_match('/^[^a-z]*[A-Z]|\s/', $text)) {
                    $out[] = $text;
                }
            }
        }
        // A text that reaches the call through a parameter: $link = fn ($label) => __($label); $link('Overview').
        foreach ($this->carriers($tree) as [$name, $index]) {
            foreach ($finder->find($tree, fn (Node $n) => ($n instanceof Expr\FuncCall && $n->name instanceof Expr\Variable && $n->name->name === $name)
                || ($n instanceof Expr\MethodCall && $n->var instanceof Expr\Variable && $n->var->name === 'this' && $n->name instanceof Node\Identifier && $n->name->name === $name)
                || ($n instanceof Expr\StaticCall && $n->class instanceof Node\Name && in_array($n->class->getLast(), ['self', 'static'], true) && $n->name instanceof Node\Identifier && $n->name->name === $name)) as $call) {
                $arg = $call->args[$index] ?? null;
                if ($arg instanceof Node\Arg && ! $arg->unpack && $arg->name === null) {
                    array_push($out, ...array_filter($this->branches($arg->value), fn ($t) => preg_match('/[A-Za-z]{2,}/', $t) && ! preg_match('/^[a-z0-9_-]+(\.[A-Za-z0-9_-]+)+$/', $t)));
                }
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Wave R: English words outside the call that the rules above do not take for a text: a phrase
     * in lower case ('no backup yet'), a piece of a joined sentence (' in '), or one word chosen by
     * a condition inside a joined sentence. A code, a protocol answer or a note of the audit chain
     * looks the same, so these finds are counted per method against
     * tests/Support/server_text_loose.php and never moved by the command.
     *
     * @return list<array{line: int, fn: string, text: string}>
     */
    public function loose(string $path, string $code): array
    {
        // The words of the data files go through Words or CodeWords where they are read (App\Support\CodeWords::lists).
        if (! str_starts_with($path, 'app/') || self::waits($path) || in_array($path, self::DATA_FILES, true)) {
            return [];
        }
        $this->code = $code;
        $tree = (new ParserFactory)->createForNewestSupportedVersion()->parse($code) ?? [];
        $tree = (new NodeTraverser(new ParentConnectingVisitor))->traverse($tree);
        $this->carried = $this->carriers($tree);
        $out = [];
        foreach ((new NodeFinder)->find($tree, fn (Node $n) => $n instanceof Scalar\String_ || $n instanceof Node\InterpolatedStringPart) as $piece) {
            $t = $piece->value;
            $parent = $piece->getAttribute('parent');
            $chosen = false;
            if ($parent instanceof Expr\Ternary && preg_match('/^[A-Za-z][a-z]+$/', $t)) {
                for ($p = $parent; $p instanceof Expr\Ternary; $p = $p->getAttribute('parent'));
                $chosen = $p instanceof BinaryOp\Concat;
            }
            // The last form is a heading before a joined value: 'Fix: '.$name, 'Agenda:'.
            if (! $chosen && ! preg_match('/[A-Za-z]{2,}[,:]? [a-z(:]{2,}|^ [a-z]{2,}|[a-z]{2,} $|^\W*[A-Z][a-z]+: ?$|^[a-z]{2,}: $/', $t)) {
                continue;
            }
            // SQL, markup, a header, a command line.
            if (preg_match('/\b(SELECT|INSERT|UPDATE|DELETE|WHERE|JOIN|FROM|AND|OR|AS|IS NULL|IN|ON|ASC|DESC|NULL|DISTINCT|WHEN)\b|::|<\/?[a-z\/]|\$|=|\b(desc|asc)$|[{};|]|^\S* ?as \w+$|no-store|^(docker compose|php artisan|box_admin\.py)|https?:\/\//', $t)) {
                continue;
            }
            $node = $piece instanceof Node\InterpolatedStringPart ? $parent : $piece;
            $fn = $this->ownerOf($piece);
            if ($this->isStatic($piece) || $this->silent($node) || $this->inCall($piece) || self::allowed($path, $fn)) {
                continue;
            }
            $out[] = ['line' => $piece->getStartLine(), 'fn' => $fn, 'text' => $t];
        }

        return $out;
    }

    /** Calls whose words are no text for a reader: the value they give is data, a date, a number or a path. */
    private const DATA_CALLS = ['implode', 'sprintf', 'mb_substr', 'ucfirst', 'array_map', 'mb_strtolower', 'strtolower', 'array_filter', 'array_unique', 'array_values', 'array_slice', 'max', 'min', 'array_reduce'];

    /**
     * Wave R: English that enters a translated sentence as one of its values, so the sentence is in the
     * language of the reader and the value is not: __('takes :time.', ['time' => $this->length($s)]). The
     * words are followed through a local variable, a method of the same class, a condition and a join.
     * The finds that are codes, paths and names stand in tests/Support/server_text_values.php.
     *
     * @return list<array{line: int, fn: string, text: string}>
     */
    public function insideValues(string $path, string $code): array
    {
        if (! str_starts_with($path, 'app/')) {
            return [];
        }
        $tree = (new ParserFactory)->createForNewestSupportedVersion()->parse($code) ?? [];
        $tree = (new NodeTraverser(new ParentConnectingVisitor))->traverse($tree);
        $finder = new NodeFinder;
        $methods = [];
        foreach ($finder->findInstanceOf($tree, Node\Stmt\ClassMethod::class) as $m) {
            $methods[$m->name->name] = $m;
        }
        $out = [];
        foreach ($finder->find($tree, fn (Node $n) => $this->isCall($n)) as $call) {
            $fn = $this->ownerOf($call);
            if (self::allowed($path, $fn)) {
                continue;
            }
            foreach (array_slice($call->args, 1) as $arg) {
                if ($arg instanceof Node\Arg && $arg->value instanceof Expr\Array_) {
                    $seen = [];
                    foreach ($this->englishIn($arg->value, $methods[$fn] ?? null, $methods, $seen) as [$line, $text]) {
                        $out[$fn."\0".$text] = ['line' => $line, 'fn' => $fn, 'text' => $text];
                    }
                }
            }
        }

        return array_values($out);
    }

    /**
     * @param  array<string, Node\Stmt\ClassMethod>  $methods
     * @param  array<string, true>  $seen
     * @param  ?string  $key  only the item of an array under this key is read: $state['name']
     * @return list<array{int, string}> the words an expression can give, outside the call
     */
    private function englishIn(?Node $e, ?Node $in, array $methods, array &$seen, ?string $key = null): array
    {
        $next = [];
        $name = $e instanceof Expr\FuncCall && $e->name instanceof Node\Name ? $e->name->getLast()
            : (($e instanceof Expr\MethodCall || $e instanceof Expr\StaticCall) && $e->name instanceof Node\Identifier ? $e->name->name : '');
        if ($e instanceof Scalar\String_ || $e instanceof Node\InterpolatedStringPart) {
            return preg_match('/[A-Za-z]{2,}/', $e->value) ? [[$e->getStartLine(), $e->value]] : [];
        }
        if ($e === null || $this->isCall($e) || $this->isWords($e)) {
            return [];
        }
        if ($e instanceof Scalar\InterpolatedString) {
            $next = $e->parts;
        } elseif ($e instanceof Expr\Ternary) {
            $next = [$e->if ?? $e->cond, $e->else];
        } elseif ($e instanceof Expr\Match_) {
            $next = array_map(fn ($a) => $a->body, $e->arms);
        } elseif ($e instanceof BinaryOp\Concat || $e instanceof BinaryOp\Coalesce) {
            $next = [$e->left, $e->right];
        } elseif ($e instanceof Expr\Cast\String_ || $e instanceof Expr\ArrowFunction) {
            $next = [$e->expr];
        } elseif ($e instanceof Expr\Array_) {
            $named = array_filter($e->items, fn ($i) => $i?->key instanceof Scalar\String_ && $i->key->value === $key);
            $next = array_map(fn ($i) => $i?->value, $key !== null && $named !== [] ? $named : $e->items);
            $key = null;
        } elseif ($e instanceof Expr\ArrayDimFetch) {
            $next = [$e->var];
            $key = $e->dim instanceof Scalar\String_ ? $e->dim->value : null;
        } elseif ($e instanceof Expr\FuncCall && in_array($name, self::DATA_CALLS, true)) {
            $next = array_map(fn ($a) => $a instanceof Node\Arg ? $a->value : null, $e->args);
        } elseif (isset($methods[$name]) && ! isset($seen[$name]) && (($e instanceof Expr\MethodCall && $e->var instanceof Expr\Variable && $e->var->name === 'this')
            || ($e instanceof Expr\StaticCall && $e->class instanceof Node\Name && in_array($e->class->getLast(), ['self', 'static'], true)))) {
            $seen[$name] = true;
            $in = $methods[$name];
            $next = array_map(fn ($r) => $r->expr, (new NodeFinder)->findInstanceOf($in->stmts ?? [], Node\Stmt\Return_::class));
        } elseif ($e instanceof Expr\Variable && is_string($e->name) && $in !== null && ! isset($seen[$in->name->name.'$'.$e->name])) {
            $seen[$in->name->name.'$'.$e->name] = true;
            $is = fn (Node $v) => $v instanceof Expr\Variable && $v->name === $e->name;
            $next = array_map(fn ($a) => $a->expr, (new NodeFinder)->find($in, fn (Node $n) => ($n instanceof Expr\Assign || $n instanceof Expr\AssignOp)
                && ($is($n->var) || ($n->var instanceof Expr\ArrayDimFetch && $n->var->dim === null && $is($n->var->var)))));
        }
        $out = [];
        foreach ($next as $n) {
            array_push($out, ...$this->englishIn($n, $in, $methods, $seen, $key));
        }

        return $out;
    }

    /** Is the node the text of a call, or the message of a fault in the code? */
    private function inCall(Node $node): bool
    {
        for ($child = $node; ($p = $child->getAttribute('parent')) !== null && ! $p instanceof Node\Stmt; $child = $p) {
            if ($p instanceof Expr\New_ && $p->class instanceof Node\Name && str_ends_with($p->class->getLast(), 'LogicException')) {
                return true;
            }
            if (! $p instanceof Node\Arg) {
                continue;
            }
            $call = $p->getAttribute('parent');
            if (($call->args[0] ?? null) === $p && ($this->isWords($call) || $this->isCall($call))) {
                return true;
            }
        }

        return false;
    }

    /** @param ?list<string> $keys @return list<string> the texts of a written list, under the keys when keys are given */
    private function listed(Expr $e, ?array $keys): array
    {
        if (! $e instanceof Expr\Array_) {
            return $keys === null ? $this->branches($e) : [];
        }
        $out = [];
        foreach ($e->items as $item) {
            if ($item === null) {
                continue;
            }
            $key = $item->key instanceof Scalar\String_ ? $item->key->value : null;
            $in = $keys === null || ($key !== null && in_array($key, $keys, true));
            if ($item->value instanceof Expr\Array_) {
                array_push($out, ...$this->listed($item->value, $in ? null : $keys));
            } elseif ($in) {
                array_push($out, ...$this->branches($item->value));
            }
        }

        return $out;
    }

    /**
     * The functions of the file that pass a parameter to the call: [name, place of the parameter].
     * The name is the variable of a closure or the name of a method.
     *
     * @param  array<Node>  $tree
     * @return list<array{string, int}>
     */
    private function carriers(array $tree): array
    {
        $finder = new NodeFinder;
        $out = [];
        $add = function (string $name, Node\FunctionLike $fn) use (&$out, $finder) {
            $params = [];
            foreach ($fn->getParams() as $i => $param) {
                if ($param->var instanceof Expr\Variable && is_string($param->var->name)) {
                    $params[$param->var->name] = $i;
                }
            }
            $body = $fn instanceof Expr\ArrowFunction ? [$fn->expr] : ($fn->getStmts() ?? []);
            foreach ($finder->find($body, fn (Node $n) => $this->isCall($n) || $this->isWords($n)) as $call) {
                $first = ($call->args[0] ?? null) instanceof Node\Arg ? $call->args[0]->value : null;
                while ($first instanceof Expr\Cast || $first instanceof BinaryOp\Coalesce) {
                    $first = $first instanceof Expr\Cast ? $first->expr : $first->left;
                }
                if ($first instanceof Expr\Variable && is_string($first->name) && isset($params[$first->name])) {
                    $out[] = [$name, $params[$first->name]];
                }
            }
        };
        foreach ($finder->findInstanceOf($tree, Expr\Assign::class) as $assign) {
            if ($assign->var instanceof Expr\Variable && is_string($assign->var->name) && ($assign->expr instanceof Expr\Closure || $assign->expr instanceof Expr\ArrowFunction)) {
                $add($assign->var->name, $assign->expr);
            }
        }
        foreach ($finder->findInstanceOf($tree, Node\Stmt\ClassMethod::class) as $method) {
            $add($method->name->name, $method);
        }

        return array_values(array_unique($out, SORT_REGULAR));
    }

    /** Is this the translation call: __(), trans_choice(), or App\Support\StoredText::of() and choice(), which makes the call for each reader? */
    private function isCall(Node $n): bool
    {
        return ($n instanceof Expr\FuncCall && $n->name instanceof Node\Name && in_array($n->name->getLast(), ['__', 'trans_choice'], true))
            || ($n instanceof Expr\StaticCall && $n->class instanceof Node\Name && $n->class->getLast() === 'StoredText' && $n->name instanceof Node\Identifier && in_array($n->name->name, ['of', 'choice'], true));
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
        if ($this->isWords($node)) {
            // App\Support\Words puts the text of its argument through the call.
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

    /** Words::of(...), Words::word(...) or CodeWords::of(...): the call for text that stands in a list or under a code. */
    private function isWords(Node $n): bool
    {
        return $n instanceof Expr\StaticCall && $n->class instanceof Node\Name && in_array($n->class->getLast(), ['Words', 'CodeWords'], true)
            && $n->name instanceof Node\Identifier && in_array($n->name->name, ['of', 'word'], true);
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
        $root = $this->valueRoot;
        $this->found = [];
        $this->valueRoot = $n;
        $this->visit($n);
        $inner = array_filter($this->found, fn ($f) => $f['kind'] === 'fixed');
        $this->found = $outer;
        $this->valueRoot = $root;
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
        // The name of a made-up person, place or thing of practice ("Sample town"): a person reads it wherever it stands.
        if (preg_match('/^Sample [a-z]/', $t)) {
            return true;
        }
        // A list of validation rules (required|string|max:240).
        if (preg_match('/[a-z0-9]\|[a-z]/', $t) && ! preg_match('/\s/', $t)) {
            return false;
        }
        $bare = preg_replace('/(?<![A-Za-z0-9])(:[a-z][a-z0-9_]*)+/', '', $t);
        // A citation names a law or a form. It is the same in every language.
        $cite = preg_replace('/\b(Art\.?|Arts\.?|Article|Articles)\s*[IVX]+|§+\s*[\d.–-]+|\b(F|WF|I|CLK|R|W)-[A-Z0-9-]+|CGA Forms Catalog|as implemented/', '', $bare);
        $words = preg_match_all('/[A-Za-z][a-z]+/', $cite);
        if ($words === 0 || ($cite !== $bare && $words < 3 && ! preg_match('/[.?!]$/', $t))) {
            return false;
        }
        if ($this->wide && $this->isCallValue($t, $node)) {
            return true;
        }
        if (! preg_match('/^["\'“(]?([A-Z0-9]|:[a-z])/', $t)) {
            return false;
        }
        $sentence = $words >= 2 && preg_match('/[a-z]{2,}[^A-Za-z]+[a-z]{2,}/', $t)
            && (preg_match('/[.?!]["\')”]?$/', $t) || ($words >= 4 && preg_match('/(:[a-z][a-z0-9_]*|:|\))$/', $t)));
        if ($sentence) {
            return true;
        }
        if ($this->wide && ($this->isPhrase($t, (string) $bare, $words) || $this->isOneWordLabel($t, $node))) {
            return true;
        }

        // A short label: only where the place says that a person reads it.
        return ! preg_match('/^(:[a-z][a-z0-9_]*|[A-Z0-9_.:\/-]+)$/', $t) && ! preg_match('/^\S*[_\/@]\S*$/', $t)
            && preg_match('/[a-z]{2,}/', (string) $bare) && preg_match('/^["\'“(]?([A-Z]|:[a-z])/', $t) && $this->isLabelPlace($node);
    }

    /**
     * Wave R: a phrase of two words or more that starts with a capital ('Exhausted ballots',
     * 'The first chamber'). Code does not write such a string for a machine, so it counts at
     * every place. A string with a mark of code in it (_ = | / $ and the like) is left out.
     */
    private function isPhrase(string $t, string $bare, int $words): bool
    {
        return $words >= 2 && ! preg_match('/[_=|\/$<>%{}\[\]\\\\@#;*]/', $bare)
            && preg_match('/^["\'“(]?[A-Z][A-Za-z\'’-]*,? +\S/', $t) && preg_match('/\b[a-z]{2,}\b/', $bare);
    }

    /**
     * Wave R: words given as a value to a sentence in the call: __(':who may not use it.', ['who' => 'its owner']).
     * The sentence is translated and the value would stay English inside it.
     */
    private function isCallValue(string $t, Node $node): bool
    {
        if (! $node instanceof Scalar\String_ || ! preg_match('/[A-Za-z][a-z]+/', $t) || preg_match('/[_\/@=<>{}\\\\]|^[A-Z0-9.:-]+$|^\S+\.\S+$/', $t)) {
            return false;
        }
        $child = $node;
        $p = $node->getAttribute('parent');
        while ($p instanceof Expr\Ternary || $p instanceof BinaryOp\Coalesce) {
            $child = $p;
            $p = $p->getAttribute('parent');
        }
        if ($child === $this->valueRoot) {
            // The command writes this value into a call in the same run.
            return true;
        }
        if (! $p instanceof Node\ArrayItem || $p->value !== $child) {
            return false;
        }
        $arg = $p->getAttribute('parent')?->getAttribute('parent');
        $call = $arg instanceof Node\Arg ? $arg->getAttribute('parent') : null;

        return $call !== null && $this->isCall($call) && ($call->args[1] ?? null) === $arg;
    }

    /**
     * Wave R: one word with a capital ('Draft', 'Absent') where the place shows that it is a
     * label: a value in a list of labels by code (every value starts with a capital, every key is
     * a code), or the value a method returns.
     */
    private function isOneWordLabel(string $t, Node $node): bool
    {
        if (! preg_match('/^[A-Z][a-z]{2,}$/', $t) || ! $node instanceof Scalar\String_) {
            return false;
        }
        $p = $node->getAttribute('parent');
        if ($p instanceof Node\MatchArm || $p instanceof Node\Stmt\Return_) {
            return true;
        }
        // The name shown when a record has none: $row->name ?? 'Member', $name !== '' ? $name : 'Organization'.
        if (($p instanceof BinaryOp\Coalesce && $p->right === $node) || ($p instanceof Expr\Ternary && $p->cond !== $node)) {
            return true;
        }
        if (! $p instanceof Node\ArrayItem || $p->value !== $node || ! $p->key instanceof Scalar\String_) {
            return false;
        }
        $list = $p->getAttribute('parent');
        if (! $list instanceof Expr\Array_ || count($list->items) < 2) {
            return false;
        }
        foreach ($list->items as $item) {
            if ($item === null || ! $item->key instanceof Scalar\String_ || ! preg_match('/^[a-z0-9_.-]+$/', $item->key->value)
                || ! $item->value instanceof Scalar\String_ || ! preg_match('/^[A-Z][a-z]/', $item->value->value)) {
                return false;
            }
        }

        return true;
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
                && (in_array($p->key->value, self::LABEL_KEYS, true) || in_array($p->key->value, $this->listKeys, true) || ($p->key->value === 'name' && ($this->isStatic($node) || in_array($this->path, self::NAMED_CONFIG, true))));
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

    /** Is the node an argument that its function passes to the call ($link('Overview') with fn ($label) => __($label))? */
    private function isCarried(Node $node): bool
    {
        $child = $node;
        $p = $node->getAttribute('parent');
        while ($p instanceof Expr\Ternary || $p instanceof BinaryOp\Coalesce) {
            $child = $p;
            $p = $p->getAttribute('parent');
        }
        $call = $p instanceof Node\Arg ? $p->getAttribute('parent') : null;
        if ($call === null || $this->carried === []) {
            return false;
        }
        $name = match (true) {
            $call instanceof Expr\FuncCall && $call->name instanceof Expr\Variable && is_string($call->name->name) => $call->name->name,
            $call instanceof Expr\MethodCall && $call->var instanceof Expr\Variable && $call->var->name === 'this' && $call->name instanceof Node\Identifier => $call->name->name,
            $call instanceof Expr\StaticCall && $call->class instanceof Node\Name && in_array($call->class->getLast(), ['self', 'static'], true) && $call->name instanceof Node\Identifier => $call->name->name,
            default => null,
        };

        return $name !== null && in_array([$name, array_search($p, $call->args, true)], $this->carried, true);
    }

    /** A place whose text no person reads, or whose text is a key and not a value. */
    private function silent(Node $node): bool
    {
        if ($this->isCarried($node)) {
            return true;
        }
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
