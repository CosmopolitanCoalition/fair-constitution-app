<?php

namespace App\Services\Media\Translation;

use App\Models\User;
use App\Services\Media\Worker\MediaOwnerFolder;
use App\Services\Organizations\OrgAssets;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane text-translation (W-0637). The glossary of one owner: a person or an organization.
 *
 * A term is one required translation: the term as the source text writes it, a language, the words
 * a translation into that language must use, and a note. A translation job reads the glossary of
 * the owner of its project and of no one else (termsFor). After the translation, a line that holds
 * a term and lacks its required translation is flagged for the owner (flags). The line is never
 * changed by the check.
 *
 * Who reads a glossary: the person who owns it, or a member of the organization that owns it.
 * Who changes it: the person, or an officer of the organization (OrgAssets::mayManage).
 *
 * Methods that change something return null when they succeed, or one plain sentence.
 */
class MediaGlossary
{
    public const TABLE = 'media_glossary_terms';

    /** The most terms one owner keeps for one language, and the most one list read takes. */
    public const LIMIT = 500;

    private ?bool $ready = null;

    public function __construct(private readonly OrgAssets $orgs) {}

    public function ready(): bool
    {
        return $this->ready ??= Schema::hasTable(self::TABLE);
    }

    /** A language code such as es, pt-br or zh-hant, in lower case. Null when it is not one. */
    public static function lang(?string $code): ?string
    {
        $code = strtolower(trim((string) $code));

        return preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/', $code) ? $code : null;
    }

    // ── Who ──────────────────────────────────────────────────────────────────────────────────

    public function reads(User $user, string $ownerKind, string $ownerId): bool
    {
        if (! Str::isUuid($ownerId)) {
            return false;
        }

        return match ($ownerKind) {
            MediaOwnerFolder::PERSON => $ownerId === (string) $user->getKey(),
            MediaOwnerFolder::ORGANIZATION => $this->orgs->sees((string) $user->getKey(), $ownerId),
            default => false,
        };
    }

    public function manages(User $user, string $ownerKind, string $ownerId): bool
    {
        if (! Str::isUuid($ownerId)) {
            return false;
        }

        return match ($ownerKind) {
            MediaOwnerFolder::PERSON => $ownerId === (string) $user->getKey(),
            MediaOwnerFolder::ORGANIZATION => $this->orgs->mayManage($user, $ownerId),
            default => false,
        };
    }

    /**
     * The glossaries this person may open: their own and those of their organizations.
     *
     * @return list<array{owner_kind: string, owner_id: string, name: ?string, can_manage: bool}>
     */
    public function owners(User $user): array
    {
        $me = (string) $user->getKey();
        $out = [['owner_kind' => MediaOwnerFolder::PERSON, 'owner_id' => $me, 'name' => null, 'can_manage' => true]];
        $orgIds = $this->orgs->orgsOf($me);
        if ($orgIds !== [] && Schema::hasTable('organizations')) {
            foreach (DB::table('organizations')->whereIn('id', $orgIds)->orderBy('name')->limit(self::LIMIT)->get(['id', 'name']) as $o) {
                $out[] = ['owner_kind' => MediaOwnerFolder::ORGANIZATION, 'owner_id' => (string) $o->id, 'name' => (string) $o->name,
                    'can_manage' => $this->orgs->mayManage($user, (string) $o->id)];
            }
        }

        return $out;
    }

    // ── Reading ──────────────────────────────────────────────────────────────────────────────

    /**
     * The terms of one glossary as the page shows them. Null when the person may not read it.
     *
     * @return list<array<string, mixed>>|null
     */
    public function listing(User $user, string $ownerKind, string $ownerId): ?array
    {
        if (! $this->reads($user, $ownerKind, $ownerId)) {
            return null;
        }
        if (! $this->ready()) {
            return [];
        }

        return DB::table(self::TABLE)->where('owner_kind', $ownerKind)->where('owner_id', $ownerId)->whereNull('deleted_at')
            ->orderBy('lang')->orderBy('term')->limit(self::LIMIT)->get()
            ->map(fn ($r) => ['id' => (string) $r->id, 'term' => (string) $r->term, 'lang' => (string) $r->lang, 'required' => (string) $r->required, 'note' => $r->note])
            ->all();
    }

    /**
     * The terms of ONE owner for one target language. A translation job and the check read this, and
     * nothing else: the owner of the project names the glossary, so no other glossary is ever read.
     * A term for a whole language (es) also serves a regional form of it (es-mx).
     *
     * @return list<array{term: string, required: string, note: ?string}>
     */
    public function termsFor(string $ownerKind, string $ownerId, string $lang): array
    {
        $lang = self::lang($lang);
        if ($lang === null || ! $this->ready() || ! in_array($ownerKind, MediaOwnerFolder::OWNER_KINDS, true) || ! Str::isUuid($ownerId)) {
            return [];
        }
        $langs = array_values(array_unique([$lang, explode('-', $lang)[0]]));

        return DB::table(self::TABLE)->where('owner_kind', $ownerKind)->where('owner_id', $ownerId)->whereIn('lang', $langs)->whereNull('deleted_at')
            ->orderBy('term')->limit(self::LIMIT)->get(['term', 'required', 'note'])
            ->map(fn ($r) => ['term' => (string) $r->term, 'required' => (string) $r->required, 'note' => $r->note !== null ? (string) $r->note : null])
            ->all();
    }

    // ── Changing ─────────────────────────────────────────────────────────────────────────────

    public function add(User $user, string $ownerKind, string $ownerId, string $term, string $lang, string $required, ?string $note): ?string
    {
        if (! $this->ready()) {
            return __('This box needs a database update before that can be saved.');
        }
        if (! $this->manages($user, $ownerKind, $ownerId)) {
            return __('Only the owner changes this glossary. For an organization that is an officer.');
        }
        $term = trim($term);
        $required = trim($required);
        $code = self::lang($lang);
        if ($term === '' || $required === '') {
            return __('Write the term and its required translation.');
        }
        if ($code === null) {
            return __('Choose a language, for example es or pt-br.');
        }
        $count = DB::table(self::TABLE)->where('owner_kind', $ownerKind)->where('owner_id', $ownerId)->where('lang', $code)->whereNull('deleted_at')->count();
        if ($count >= self::LIMIT) {
            return __('This glossary is full for that language. Remove a term first.');
        }
        $same = DB::table(self::TABLE)->where('owner_kind', $ownerKind)->where('owner_id', $ownerId)->where('lang', $code)->whereNull('deleted_at')
            ->whereRaw('LOWER(term) = ?', [mb_strtolower($term)])->first(['id']);
        $now = now();
        $values = ['term' => mb_substr($term, 0, 200), 'required' => mb_substr($required, 0, 200),
            'note' => $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 500) : null, 'updated_at' => $now];
        if ($same !== null) {
            // The same term for the same language is changed in place.
            DB::table(self::TABLE)->where('id', $same->id)->update($values);

            return null;
        }
        DB::table(self::TABLE)->insert($values + [
            'id' => (string) Str::uuid(), 'owner_kind' => $ownerKind, 'owner_id' => $ownerId, 'lang' => $code,
            'created_by' => (string) $user->getKey(), 'created_at' => $now,
        ]);

        return null;
    }

    public function remove(User $user, string $termId): ?string
    {
        $row = $this->ready() && Str::isUuid($termId) ? DB::table(self::TABLE)->where('id', $termId)->whereNull('deleted_at')->first(['id', 'owner_kind', 'owner_id']) : null;
        if ($row === null || ! $this->reads($user, (string) $row->owner_kind, (string) $row->owner_id)) {
            return __('That term was not found.');
        }
        if (! $this->manages($user, (string) $row->owner_kind, (string) $row->owner_id)) {
            return __('Only the owner changes this glossary. For an organization that is an officer.');
        }
        DB::table(self::TABLE)->where('id', $row->id)->update(['deleted_at' => now(), 'updated_at' => now()]);

        return null;
    }

    // ── The check ────────────────────────────────────────────────────────────────────────────

    /**
     * The lines that hold a term in the source and lack its required translation. The lines are not
     * changed: the owner decides. Each flag is ['line' => index of the line, 'term' => ..., 'required' => ...].
     *
     * @param  list<string>  $source
     * @param  list<string>  $translated
     * @param  list<array{term: string, required: string, note?: ?string}>  $terms
     * @return list<array{line: int, term: string, required: string}>
     */
    public static function flags(array $source, array $translated, array $terms): array
    {
        $flags = [];
        if ($terms === []) {
            return $flags;
        }
        foreach ($source as $i => $line) {
            $out = (string) ($translated[$i] ?? '');
            foreach ($terms as $t) {
                if (self::holds((string) $line, (string) $t['term']) && ! self::holds($out, (string) $t['required'])) {
                    $flags[] = ['line' => (int) $i, 'term' => (string) $t['term'], 'required' => (string) $t['required']];
                }
            }
        }

        return $flags;
    }

    /** True when the text holds the words as whole words, in any case. */
    public static function holds(string $text, string $words): bool
    {
        $words = trim($words);
        if ($words === '' || $text === '') {
            return false;
        }

        return (bool) preg_match('/(?<![\p{L}\p{N}])'.preg_quote($words, '/').'(?![\p{L}\p{N}])/iu', $text);
    }
}
