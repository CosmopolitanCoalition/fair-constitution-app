<?php

namespace App\Services\Federation\Copy;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Work row W-1066: the place of a copied row.
 *
 * A row with a place column names its place itself. A row with no place column (a ballot, a
 * ballot envelope, a cast in a chamber vote, a member, a seat and the other child rows) is placed
 * by its parent row: the election of a race, the race of a ballot, the legislature of a member,
 * the vote of a cast. The parent row is read from this node's own tables. The copy opens tables
 * parents first (config cga.mesh_copy.tables), so the parent of a row of the place being opened is
 * already there. A parent row that is not on this node is reported as missing, and the caller
 * decides (MeshCopyRestore): the row stays in the store.
 *
 * One read per parent row, kept for the run. The cache is bounded.
 */
class MeshCopyPlace
{
    /** The answer for a row whose parent row is not on this node. */
    public const MISSING = "\0missing";

    /**
     * Child table => its parent columns in the order they are tried: column => parent table.
     * The first column that holds a value decides. A table with a place column is listed too
     * when that column may be empty.
     */
    public const PARENTS = [
        'org_memberships' => ['organization_id' => 'organizations'],
        'legislature_members' => ['legislature_id' => 'legislatures'],
        'legislature_sessions' => ['legislature_id' => 'legislatures'],
        'session_attendance' => ['session_id' => 'legislature_sessions'],
        'committees' => ['legislature_id' => 'legislatures'],
        'committee_seats' => ['committee_id' => 'committees'],
        'committee_meetings' => ['committee_id' => 'committees'],
        'committee_reports' => ['committee_id' => 'committees'],
        'bill_versions' => ['bill_id' => 'bills'],
        'law_versions' => ['law_id' => 'laws'],
        'motions' => ['session_id' => 'legislature_sessions', 'bill_id' => 'bills'],
        'chamber_votes' => ['legislature_id' => 'legislatures'],
        'chamber_vote_proposals' => ['legislature_id' => 'legislatures'],
        'vote_casts' => ['vote_id' => 'chamber_votes'],
        'chamber_vote_tallies' => ['vote_id' => 'chamber_votes'],
        'petition_signatures' => ['petition_id' => 'petitions'],
        'executive_members' => ['executive_id' => 'executives'],
        'executive_orders' => ['executive_id' => 'executives'],
        'appointments' => ['consent_vote_id' => 'chamber_votes', 'term_id' => 'terms'],
        'judicial_seats' => ['judiciary_id' => 'judiciaries'],
        'judicial_nominations' => ['judiciary_id' => 'judiciaries'],
        'case_parties' => ['case_id' => 'cases'],
        'case_filings' => ['case_id' => 'cases'],
        'opinions' => ['case_id' => 'cases'],
        'verdicts' => ['case_id' => 'cases'],
        'election_board_members' => ['election_board_id' => 'election_boards'],
        'election_races' => ['election_id' => 'elections'],
        'referendum_questions' => ['election_id' => 'elections'],
        'candidacies' => ['election_id' => 'elections', 'race_id' => 'election_races'],
        'endorsements' => ['election_id' => 'elections'],
        'approvals' => ['election_id' => 'elections'],
        'approval_standings' => ['race_id' => 'election_races'],
        'ballot_envelopes' => ['race_id' => 'election_races', 'referendum_question_id' => 'referendum_questions'],
        'ballot_pool' => ['race_id' => 'election_races', 'referendum_question_id' => 'referendum_questions'],
        'ballots' => ['race_id' => 'election_races', 'referendum_question_id' => 'referendum_questions'],
        'tabulations' => ['race_id' => 'election_races'],
        'tabulation_rounds' => ['tabulation_id' => 'tabulations'],
        'race_results' => ['tabulation_id' => 'tabulations'],
        'published_rankings' => ['tabulation_id' => 'tabulations'],
        'election_certifications' => ['election_id' => 'elections'],
        'election_audits' => ['election_id' => 'elections', 'race_id' => 'election_races'],
    ];

    /** A row that names its parent by a kind and an id: table => [kind column, id column]. */
    public const PARENT_BY_KIND = [
        'appointments' => ['appointable_type', 'appointable_id'],
    ];

    private const CACHE = 5000;

    private const DEPTH = 8;

    /** "table:id" => the place id, null or MISSING. */
    private array $known = [];

    /** Per table: true when this node has the table. */
    private array $tables = [];

    /**
     * The place of one row: a lowercase place id; null when the row names no place and no parent
     * (a person, a record of the whole node); MISSING when its parent row is not on this node.
     * $parent, when given, receives the [table, id] of the parent row that is missing.
     */
    public function of(string $table, array $data, ?array &$parent = null, int $depth = 0): ?string
    {
        $own = $data['jurisdiction_id'] ?? null;
        if (is_string($own) && $own !== '') {
            return strtolower($own);
        }
        if ($depth >= self::DEPTH) {
            return null;
        }
        foreach ($this->parentsOf($table, $data) as [$parentTable, $id]) {
            if (! $this->has($parentTable)) {
                continue;
            }
            $key = $parentTable.':'.$id;
            if (! array_key_exists($key, $this->known)) {
                $row = DB::table($parentTable)->where('id', $id)->first();
                $missing = null;
                $place = $row === null ? self::MISSING : $this->of($parentTable, (array) $row, $missing, $depth + 1);
                if (count($this->known) >= self::CACHE) {
                    $this->known = [];
                }
                // A missing row may arrive later in the same run, so only a found row is kept.
                if ($row !== null && $place !== self::MISSING) {
                    $this->known[$key] = $place;
                }
                if ($place === self::MISSING) {
                    $parent = $missing ?? [$parentTable, $id];
                }

                return $place;
            }

            return $this->known[$key];
        }

        return null;
    }

    /** The parent rows a row names, in the order they are tried: [table, lowercase id]. */
    private function parentsOf(string $table, array $data): array
    {
        $out = [];
        foreach (self::PARENTS[$table] ?? [] as $column => $parentTable) {
            if (is_string($data[$column] ?? null) && $data[$column] !== '') {
                $out[] = [$parentTable, strtolower($data[$column])];
            }
        }
        if ($out === [] && isset(self::PARENT_BY_KIND[$table])) {
            [$kind, $id] = self::PARENT_BY_KIND[$table];
            $parentTable = is_string($data[$kind] ?? null) ? $this->tableOfKind($data[$kind]) : null;
            if ($parentTable !== null && is_string($data[$id] ?? null) && $data[$id] !== '') {
                $out[] = [$parentTable, strtolower($data[$id])];
            }
        }

        // The first column that holds a value decides.
        return array_slice($out, 0, 1);
    }

    /** The table of a kind name: a model class or its short name in the morph map. */
    private function tableOfKind(string $kind): ?string
    {
        $class = Relation::getMorphedModel($kind) ?? $kind;
        if (! is_string($class) || ! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            return null;
        }
        $table = (new $class)->getTable();

        return preg_match('/^[a-z][a-z0-9_]*$/', $table) ? $table : null;
    }

    private function has(string $table): bool
    {
        return $this->tables[DB::getDefaultConnection().':'.$table] ??= Schema::hasTable($table);
    }
}
