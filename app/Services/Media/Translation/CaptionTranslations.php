<?php

namespace App\Services\Media\Translation;

use App\Models\User;
use App\Services\Media\Projects\ContentProjects;
use App\Services\Media\Worker\Kinds\TranslateTextJob;
use App\Services\Media\Worker\MediaOwnerFolder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane text-translation (W-0637). The caption files, transcripts and translations of a content project.
 *
 *   addCaptions   a caption file (.srt, .vtt) or a transcript (.txt) is uploaded into the project
 *                 folder of the owner and becomes an item of the project
 *   queue         a translation job of the media worker, after the check that a model connection exists
 *   overview      the files that can be translated and the translations, with their review state
 *   page          one translation, line by line beside the source, with the glossary flags
 *   saveLines     the owner corrects translated lines. The times and the other lines stay as they were.
 *   review        the owner marks a translation reviewed, or machine translated again
 *
 * Every read goes through the project: ContentProjects::sees (Audience) for reading, and
 * ContentProjects::manages (the owner person or an officer) for changes. The files stay in the
 * owner's media folder.
 *
 * Methods that change something return null when they succeed, or one plain sentence.
 */
class CaptionTranslations
{
    private const NOT_FOUND = 'That project was not found.';

    private const MANAGERS_ONLY = 'Only the owner of the project changes it. For an organization that is an officer.';

    /** The most items one overview reads. */
    private const LIMIT = 200;

    public function __construct(
        private readonly ContentProjects $projects,
        private readonly MediaOwnerFolder $folder,
        private readonly MediaGlossary $glossary,
        private readonly TranslationModel $models,
    ) {}

    // ── Reading ──────────────────────────────────────────────────────────────────────────────

    /**
     * The sources that can be translated and the translations of a project. Null when the person does not see it.
     *
     * @return array{sources: list<array<string, mixed>>, translations: list<array<string, mixed>>, can_manage: bool, has_model: bool}|null
     */
    public function overview(User $user, string $projectId): ?array
    {
        $p = $this->seen($user, $projectId);
        if ($p === null) {
            return null;
        }
        $rows = DB::table(ContentProjects::ITEMS)->where('project_id', $p->id)->whereNull('deleted_at')
            ->whereIn('kind', array_merge(TranslateTextJob::SOURCE_KINDS, ['translated_captions']))
            ->orderBy('created_at')->limit(self::LIMIT)->get(['id', 'kind', 'name', 'path', 'lang', 'source_item_id', 'facts', 'created_at']);
        $sources = [];
        $translations = [];
        foreach ($rows as $r) {
            if ($r->kind === 'translated_captions') {
                $facts = json_decode((string) ($r->facts ?? ''), true) ?: [];
                $translations[] = ['id' => (string) $r->id, 'name' => (string) $r->name, 'lang' => $r->lang,
                    'source_item_id' => $r->source_item_id !== null ? (string) $r->source_item_id : null,
                    'review' => (string) ($facts['review'] ?? TranslateTextJob::REVIEW_MACHINE), 'flags' => (int) ($facts['flags'] ?? 0),
                    'added_at' => (string) $r->created_at];
            } elseif (CaptionText::formatOf((string) $r->path) !== null) {
                $sources[] = ['id' => (string) $r->id, 'kind' => (string) $r->kind, 'name' => (string) $r->name, 'lang' => $r->lang];
            }
        }
        $manages = $this->projects->manages($user, $p);
        [$ownerKind, $ownerId] = ContentProjects::owner($p);

        return [
            'sources' => $sources, 'translations' => $translations, 'can_manage' => $manages,
            // Only a person who may start the work is told whether a model connection exists.
            'has_model' => $manages && $this->models->forOwner($ownerKind, $ownerId, (string) $user->getKey()) !== null,
            'owner_kind' => $ownerKind,
        ];
    }

    /**
     * One translation beside its source, line by line, with the glossary flags of the owner.
     * Null when the person does not see the project or the item is not a translation of it.
     *
     * @return array<string, mixed>|null
     */
    public function page(User $user, string $projectId, string $itemId): ?array
    {
        $p = $this->seen($user, $projectId);
        $item = $p !== null ? $this->translation($p, $itemId) : null;
        if ($item === null) {
            return null;
        }
        [$ownerKind, $ownerId] = ContentProjects::owner($p);
        $facts = json_decode((string) ($item->facts ?? ''), true) ?: [];
        $root = $this->folder->root($ownerKind, $ownerId);
        $out = [
            'project' => ['id' => (string) $p->id, 'name' => (string) $p->name, 'owner_kind' => $ownerKind],
            'item' => ['id' => (string) $item->id, 'name' => (string) $item->name, 'lang' => $item->lang, 'path' => (string) $item->path],
            'source' => null, 'review' => (string) ($facts['review'] ?? TranslateTextJob::REVIEW_MACHINE),
            'reviewed_at' => $facts['reviewed_at'] ?? null, 'from' => $facts['from'] ?? null, 'to' => $facts['to'] ?? $item->lang,
            'can_manage' => $this->projects->manages($user, $p), 'rows' => [], 'flags' => 0, 'problem' => null,
        ];
        if ($root === null) {
            return ['problem' => $ownerKind === MediaOwnerFolder::PERSON ? __('The media folder of the owner is not connected on this box.') : __('The files folder of the organization cannot be used on this box.')] + $out;
        }
        $translated = $this->read($root, $item);
        $sourceItem = $item->source_item_id !== null ? DB::table(ContentProjects::ITEMS)->where('id', $item->source_item_id)->where('project_id', $p->id)->whereNull('deleted_at')->first() : null;
        $source = $sourceItem !== null ? $this->read($root, $sourceItem) : null;
        if ($translated === null) {
            return ['problem' => __('The translated file is no longer in the media folder.')] + $out;
        }
        $out['source'] = $sourceItem !== null ? ['id' => (string) $sourceItem->id, 'name' => (string) $sourceItem->name, 'lang' => $sourceItem->lang] : null;
        $texts = $translated->texts();
        $sourceTexts = $source !== null && $source->count() === $translated->count() ? $source->texts() : null;
        $flags = $sourceTexts !== null
            ? MediaGlossary::flags($sourceTexts, $texts, $this->glossary->termsFor($ownerKind, $ownerId, (string) ($out['to'] ?? '')))
            : [];
        $byLine = [];
        foreach ($flags as $f) {
            $byLine[$f['line']][] = ['term' => $f['term'], 'required' => $f['required']];
        }
        foreach ($texts as $n => $line) {
            $out['rows'][] = ['n' => $n, 'source' => $sourceTexts[$n] ?? null, 'text' => $line, 'flags' => $byLine[$n] ?? []];
        }
        $out['flags'] = count($flags);
        if ($sourceTexts === null) {
            $out['problem'] = __('The source file is missing or no longer has the same lines, so the lines are shown alone.');
        }

        return $out;
    }

    // ── Changing ─────────────────────────────────────────────────────────────────────────────

    /** Adds a caption file or a transcript by upload. It is kept in the project folder inside the owner's media folder. */
    public function addCaptions(User $user, string $projectId, UploadedFile $file, ?string $lang): ?string
    {
        [$p, $problem] = $this->managed($user, $projectId);
        if ($problem !== null) {
            return $problem;
        }
        $name = MediaOwnerFolder::safeName((string) $file->getClientOriginalName(), 'captions.srt');
        $format = CaptionText::formatOf($name);
        if ($format === null) {
            return __('Choose a caption file (.srt or .vtt) or a transcript (.txt).');
        }
        $content = (string) @file_get_contents((string) $file->getRealPath());
        if (! mb_check_encoding($content, 'UTF-8')) {
            return __('The file is not in UTF-8 text. Save it as UTF-8, then try again.');
        }
        if (CaptionText::parse($content, $format)->count() === 0) {
            return __('The file has no lines of text.');
        }
        [$ownerKind, $ownerId] = ContentProjects::owner($p);
        $root = $this->folder->root($ownerKind, $ownerId);
        if ($root === null) {
            return $ownerKind === MediaOwnerFolder::PERSON
                ? __('Connect your media folder first. The files of a project are kept there.')
                : __('The files folder of the organization cannot be used on this box.');
        }
        $target = $this->folder->target($root, $p->folder.'/Captions/'.$name);
        if ($target === null) {
            return __('The file cannot be saved in the project folder.');
        }
        if (file_exists($target)) {
            $target = dirname($target).DIRECTORY_SEPARATOR.pathinfo($name, PATHINFO_FILENAME).' '.Str::lower(Str::random(4)).'.'.$format;
        }
        if (@file_put_contents($target, $content) === false) {
            return __('The file could not be saved. Try again.');
        }
        $rel = $this->folder->relative($root, $target);
        if ($rel === null) {
            @unlink($target);

            return __('The file cannot be saved in the project folder.');
        }
        $now = now();
        DB::table(ContentProjects::ITEMS)->insert([
            'id' => (string) Str::uuid(), 'project_id' => $p->id, 'kind' => 'captions',
            'name' => mb_substr(basename($target), 0, 200), 'path' => mb_substr($rel, 0, 1000), 'lang' => MediaGlossary::lang($lang),
            'bytes' => strlen($content), 'added_by' => (string) $user->getKey(), 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table(ContentProjects::TABLE)->where('id', $p->id)->update(['updated_at' => $now]);

        return null;
    }

    /**
     * Queues a translation of one caption file or transcript. A model connection must exist first.
     * Returns ['id' => ...] or ['error' => one sentence].
     *
     * @return array{id?: string, error?: string}
     */
    public function queue(User $user, string $projectId, string $itemId, string $to, ?string $from): array
    {
        [$p, $problem] = $this->managed($user, $projectId);
        if ($problem !== null) {
            return ['error' => $problem];
        }
        [$ownerKind, $ownerId] = ContentProjects::owner($p);
        if ($this->models->forOwner($ownerKind, $ownerId, (string) $user->getKey()) === null) {
            return ['error' => TranslationModel::missing($ownerKind)];
        }

        return $this->projects->queue($user, (string) $p->id, 'translate_text', ['item_id' => $itemId, 'to' => $to, 'from' => $from]);
    }

    /**
     * Saves corrected lines. $lines maps a line number of the translation to its new text. The number
     * of lines does not change, and an empty line is refused.
     *
     * @param  array<int|string, mixed>  $lines
     */
    public function saveLines(User $user, string $projectId, string $itemId, array $lines): ?string
    {
        [$p, $problem] = $this->managed($user, $projectId);
        if ($problem !== null) {
            return $problem;
        }
        $item = $this->translation($p, $itemId);
        if ($item === null) {
            return __('That translation was not found.');
        }
        [$ownerKind, $ownerId] = ContentProjects::owner($p);
        $root = $this->folder->root($ownerKind, $ownerId);
        $full = $root !== null ? $this->folder->resolve($root, (string) $item->path) : null;
        $text = $full !== null && is_file($full) ? $this->read($root, $item) : null;
        if ($text === null) {
            return __('The translated file is no longer in the media folder.');
        }
        $texts = $text->texts();
        foreach ($lines as $n => $value) {
            if (! is_numeric($n) || (int) $n < 0 || (int) $n >= count($texts)) {
                return __('A line number is not in the file.');
            }
            $one = CaptionText::oneLine((string) $value);
            if ($one === '') {
                return __('A line cannot be empty. Write its translation.');
            }
            if ($text->format !== 'txt' && CaptionText::isTiming($one)) {
                return __('A line of a caption file cannot hold the time mark -->.');
            }
            $texts[(int) $n] = $one;
        }
        $content = $text->render($texts);
        // The check: the times and the number of lines stay as they were.
        $check = CaptionText::parse($content, $text->format);
        if (count($check->lines) !== count($text->lines) || $check->units !== $text->units) {
            return __('The lines could not be saved without changing the times. Check the lines, then try again.');
        }
        $temp = $full.'.part';
        if (@file_put_contents($temp, $content) === false || ! @rename($temp, $full)) {
            @unlink($temp);

            return __('The file could not be saved. Try again.');
        }
        $facts = json_decode((string) ($item->facts ?? ''), true) ?: [];
        $facts['edited_at'] = now()->toIso8601String();
        $facts['edited_by'] = (string) $user->getKey();
        DB::table(ContentProjects::ITEMS)->where('id', $item->id)->update(['facts' => json_encode($facts), 'bytes' => strlen($content), 'updated_at' => now()]);

        return null;
    }

    /** Marks a translation reviewed by the owner, or machine translated again. */
    public function review(User $user, string $projectId, string $itemId, bool $reviewed): ?string
    {
        [$p, $problem] = $this->managed($user, $projectId);
        if ($problem !== null) {
            return $problem;
        }
        $item = $this->translation($p, $itemId);
        if ($item === null) {
            return __('That translation was not found.');
        }
        $facts = json_decode((string) ($item->facts ?? ''), true) ?: [];
        $facts['review'] = $reviewed ? TranslateTextJob::REVIEW_DONE : TranslateTextJob::REVIEW_MACHINE;
        $facts['reviewed_at'] = $reviewed ? now()->toIso8601String() : null;
        $facts['reviewed_by'] = $reviewed ? (string) $user->getKey() : null;
        DB::table(ContentProjects::ITEMS)->where('id', $item->id)->update(['facts' => json_encode($facts), 'updated_at' => now()]);

        return null;
    }

    // ── Inside ───────────────────────────────────────────────────────────────────────────────

    /** The project when the person sees it, or null. */
    private function seen(User $user, string $projectId): ?object
    {
        $p = $this->projects->find($projectId);

        return $p !== null && $this->projects->sees((string) $user->getKey(), $p) ? $p : null;
    }

    /** @return array{0: ?object, 1: ?string} the project and null, or null and why the person may not change it */
    private function managed(User $user, string $projectId): array
    {
        $p = $this->seen($user, $projectId);
        if ($p === null) {
            return [null, __(self::NOT_FOUND)];
        }
        if (! $this->projects->manages($user, $p)) {
            return [null, __(self::MANAGERS_ONLY)];
        }

        return [$p, null];
    }

    /** A translated item of the project, or null. */
    private function translation(object $p, string $itemId): ?object
    {
        return Str::isUuid($itemId)
            ? DB::table(ContentProjects::ITEMS)->where('id', $itemId)->where('project_id', $p->id)->where('kind', 'translated_captions')->whereNull('deleted_at')->first()
            : null;
    }

    /** The lines of an item's file, or null when the file is gone or is not a caption file or a transcript. */
    private function read(string $root, object $item): ?CaptionText
    {
        $format = CaptionText::formatOf((string) $item->path);
        $full = $format !== null ? $this->folder->resolve($root, (string) $item->path) : null;
        if ($full === null || ! is_file($full)) {
            return null;
        }

        return CaptionText::parse((string) @file_get_contents($full), $format);
    }
}
