<?php

namespace App\Services\Flows;

use App\Models\Law;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane GF2: the citations a flow step shows beside it (`cite` in the flow file, CitePanel.vue).
 *
 *   law:<uuid>     one law of this box, shown only while it is in force: title, act number, version
 *   law:<kind>     the laws in force of that kind (Law::KIND_*) in the run's place: the run's subject
 *                  is jurisdiction:<uuid>, or vote:<uuid> or case:<uuid> (the place of that chamber
 *                  vote or case); without a place nothing shows
 *   founding:<n>   an article (II) or section (II.2) of the founding text. Shown ONLY when the
 *                  setting flows.founding_citations is on (off by default), and then only the number
 *                  and the name, with the line that the app's rules are the ones in force. The
 *                  founding text is advisory and behind the code; its text is never shown here.
 *
 * A step may also hold one SOURCE NOTE (`source`: { article, line }): the article and one plain line,
 * shown as a small "Why" disclosure and said on the word "why". It follows the same setting.
 *
 * The code and the laws in force are the authority; a founding citation is a pointer for reading.
 */
final class FlowCitations
{
    public const LAW_KINDS = [
        Law::KIND_ORDINARY, Law::KIND_SETTING_CHANGE, Law::KIND_RULES_OF_ORDER, Law::KIND_ETHICS_CODE,
        Law::KIND_CHARTER, Law::KIND_CREATION_ACT, Law::KIND_REFERENDUM_ACT, Law::KIND_CONSTITUTIONAL_ARTICLE,
    ];

    public const ID = '/^(law:([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|[a-z_]+)|founding:([IVX]+(\.\d{1,2})?))$/';

    /** The laws shown for one kind, at most. */
    public const MAX_PER_KIND = 3;

    private ?array $articles = null;

    /** The fault of a citation id, or null when it is sound. */
    public function fault(mixed $id): ?string
    {
        if (! is_string($id) || ! preg_match(self::ID, $id, $m)) {
            return 'cite '.(is_scalar($id) ? $id : json_encode($id)).' is not law:<id>, law:<kind> or founding:<article>.';
        }
        if (str_starts_with($id, 'law:') && ! Str::isUuid($m[2]) && ! in_array($m[2], self::LAW_KINDS, true)) {
            return 'cite '.$id.' names no kind of law ('.implode(', ', self::LAW_KINDS).').';
        }
        if (str_starts_with($id, 'founding:') && ! isset($this->articles()[$m[3]])) {
            return 'cite '.$id.' names no article or section of the founding text.';
        }

        return null;
    }

    public static function foundingShown(): bool
    {
        return (bool) config('flows.founding_citations', false);
    }

    /**
     * The citations of every step of a flow, resolved for this run: id => list of entries. An id
     * with nothing to show is left out, so the page never shows a raw id.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function forFlow(array $def, string $subject = ''): array
    {
        $ids = [];
        foreach ((array) ($def['steps'] ?? []) as $s) {
            foreach ((array) ($s['cite'] ?? []) as $id) {
                $ids[(string) $id] = true;
            }
        }
        $out = [];
        foreach (array_keys($ids) as $id) {
            $entries = $this->resolve($id, $subject);
            if ($entries !== []) {
                $out[$id] = $entries;
            }
        }

        return $out;
    }

    /**
     * Lane D1 (ruling flow-founding-text, 2026-12-19): the source notes of the steps, step id => the
     * article, the section, the name and the key of the one line. Given ONLY when the setting
     * flows.founding_citations is on. The line is in the flow's own catalogue: plain words, written
     * where the rule in the code matches the founding text.
     *
     * @return array<string, array<string, mixed>>
     */
    public function sources(array $def): array
    {
        $out = [];
        foreach ((array) ($def['steps'] ?? []) as $s) {
            if (($one = $this->source($s)) !== null) {
                $out[(string) $s['id']] = $one;
            }
        }

        return $out;
    }

    /** The source note of one step, or null: no note, a note that is not sound, or the setting is off. */
    public function source(?array $step): ?array
    {
        $src = $step['source'] ?? null;
        if (! self::foundingShown() || ! is_array($src) || ! is_string($src['article'] ?? null) || ! is_string($src['line'] ?? null)
            || ! isset($this->articles()[$src['article']])) {
            return null;
        }
        [$article, $section] = array_pad(explode('.', $src['article'], 2), 2, null);

        return ['article' => $article, 'section' => $section !== null ? (int) $section : null,
            'name' => $this->articles()[$src['article']], 'line' => $src['line']];
    }

    /** @return list<array<string, mixed>> */
    public function resolve(string $id, string $subject = ''): array
    {
        if ($this->fault($id) !== null) {
            return [];
        }
        [$kind, $ref] = explode(':', $id, 2);
        if ($kind === 'founding') {
            if (! self::foundingShown()) {
                return [];
            }
            [$article, $section] = array_pad(explode('.', $ref, 2), 2, null);

            return [['kind' => 'founding', 'article' => $article, 'section' => $section !== null ? (int) $section : null,
                'name' => $this->articles()[$ref], 'advisory' => true]];
        }
        if (! $this->lawsReady()) {
            return [];
        }
        $q = Law::query()->where('status', Law::STATUS_IN_FORCE);
        if (Str::isUuid($ref)) {
            $q->whereKey($ref);
        } else {
            $place = $this->placeOf($subject);
            if ($place === null || ! Str::isUuid($place)) {
                return [];
            }
            $q->where('kind', $ref)->where('jurisdiction_id', $place)->orderByDesc('enacted_at')->limit(self::MAX_PER_KIND);
        }

        return $q->get(['id', 'title', 'act_number', 'kind', 'current_version_no'])->map(fn (Law $l) => [
            'kind' => 'law', 'id' => (string) $l->id, 'title' => (string) $l->title, 'act_number' => (string) $l->act_number,
            'law_kind' => (string) $l->kind, 'version' => (int) $l->current_version_no,
        ])->values()->all();
    }

    /**
     * The place of a run's subject: the jurisdiction itself, or (lane GF3-A) the place of the
     * chamber vote or of the case the run is about.
     */
    private function placeOf(string $subject): ?string
    {
        [$kind, $id] = array_pad(explode(':', $subject, 2), 2, '');
        if (! Str::isUuid($id)) {
            return null;
        }
        $table = ['vote' => 'chamber_votes', 'case' => 'cases'][$kind] ?? null;
        if ($kind === 'jurisdiction' || $table === null) {
            return $kind === 'jurisdiction' ? $id : null;
        }
        try {
            $place = \Illuminate\Support\Facades\DB::table($table)->where('id', $id)->value('jurisdiction_id');
        } catch (\Throwable) {
            return null;
        }

        return $place !== null ? (string) $place : null;
    }

    /** @return array<string, string> article or section => its name */
    public function articles(): array
    {
        if ($this->articles === null) {
            $raw = json_decode((string) @file_get_contents(resource_path('flows/founding/articles.json')), true);
            $this->articles = is_array($raw['articles'] ?? null) ? $raw['articles'] : [];
        }

        return $this->articles;
    }

    private function lawsReady(): bool
    {
        try {
            return Schema::hasTable('laws');
        } catch (\Throwable) {
            return false;
        }
    }
}
