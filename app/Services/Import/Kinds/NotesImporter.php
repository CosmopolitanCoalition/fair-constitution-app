<?php

namespace App\Services\Import\Kinds;

use App\Http\Controllers\Personal\Api\NotesApiController;
use App\Models\User;
use App\Services\Import\FileCopy;
use App\Services\Import\FileImporter;
use App\Services\Import\ImportContext;
use App\Services\Import\LocalSource;
use App\Services\Import\StoreCall;
use App\Services\Labels\Labels;
use App\Services\Media\Worker\MediaOwnerFolder;
use Illuminate\Support\Facades\DB;

/**
 * Lane import-tools (W-0665). Notes from a folder of text and Markdown files.
 *
 *   - Each file is one note. A note longer than the store holds is kept as several parts.
 *   - The title is the "title" of the front matter, else the first "# " heading, else the file name.
 *   - Front matter is a block between two lines of "---" at the top. It is read as plain
 *     "key: value" lines: title, tags (a list "[a, b]", "a, b" or lines "- a"), pinned, section.
 *     Nothing in it runs.
 *   - The folder of a file becomes a label of the note ("Work/Ideas"). Tags become tags.
 *   - A link in the note to a file by a relative path is an attachment. When the file is inside
 *     the folder and the person has a media folder, the file is copied to
 *     "Imported/notes/<its path>" there and the note lists it. A link to a web address or to a
 *     file outside the folder is left as text and never followed.
 *
 * The note is saved through the notes store (NotesApiController::store), so its checks and its
 * change-feed row apply. Labels go on through the labels store.
 */
class NotesImporter implements FileImporter
{
    /** The longest body the notes store keeps. */
    private const BODY_MAX = 20000;

    private const SECTIONS = ['note', 'backlog', 'idea', 'scratch', 'decision', 'guide'];

    /** The largest attachment copied with a note. */
    private const ATTACHMENT_MAX = 104857600;

    public function __construct(private readonly Labels $labels, private readonly MediaOwnerFolder $folder) {}

    public function kind(): string
    {
        return 'notes';
    }

    public function endings(): array
    {
        return ['md', 'markdown', 'txt', 'text'];
    }

    public function maxBytes(): int
    {
        return 2097152;
    }

    public function read(User $user, string $root, string $rel, string $text, ImportContext $ctx): ?string
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            return __('the file is not UTF-8 text.');
        }
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        [$front, $body] = self::frontMatter($text);
        $title = trim(self::text($front['title'] ?? null));
        if ($title === '' && preg_match('/^#\s+(.+)$/m', $body, $m)) {
            $title = trim($m[1]);
        }
        if ($title === '') {
            $title = pathinfo($rel, PATHINFO_FILENAME);
        }
        $title = mb_substr($title, 0, 190);
        $body = trim($body);
        if ($body === '') {
            $body = $title;
        }
        $baseKey = LocalSource::key($rel, $text);
        // A note brought in before is skipped whole, with its attachments.
        if ($ctx->known($baseKey) || $ctx->known(hash('sha256', $baseKey.':part1'))) {
            $ctx->skipped++;

            return null;
        }

        $attachments = $this->attachments($user, $root, $rel, $body, $ctx);
        if ($attachments !== []) {
            $body .= "\n\n".__('Attachments:')."\n".implode("\n", array_map(fn ($a) => '- '.$a, $attachments));
        }

        $parts = self::split($body);
        $folderLabel = self::folderLabel($rel);
        $tags = self::list($front['tags'] ?? null);
        $pinned = in_array(strtolower(trim(self::text($front['pinned'] ?? null))), ['true', 'yes', '1'], true);
        $section = strtolower(trim(self::text($front['section'] ?? null)));

        foreach ($parts as $n => $part) {
            $key = count($parts) === 1 ? $baseKey : hash('sha256', $baseKey.':part'.($n + 1));
            $partTitle = count($parts) === 1 ? $title : __(':title (part :number)', ['title' => $title, 'number' => $n + 1]);
            $ctx->item($key, $rel, function () use ($user, $partTitle, $part, $pinned, $section, $folderLabel, $tags, $ctx) {
                $data = ['title' => $partTitle, 'body' => $part, 'pinned' => $pinned];
                if (in_array($section, self::SECTIONS, true)) {
                    $data['section'] = $section;
                }
                $answer = StoreCall::as($user, $data, fn ($r) => app(NotesApiController::class)->store($r));
                if (is_string($answer)) {
                    return $answer;
                }
                $id = StoreCall::idOf($answer);
                if ($id === null) {
                    return __('The note was not saved.');
                }
                if ($folderLabel !== null) {
                    $this->label($ctx, 'label', $folderLabel, $id);
                }
                foreach ($tags as $tag) {
                    $this->label($ctx, 'tag', $tag, $id);
                }

                return ['id' => $id];
            });
        }

        return null;
    }

    /**
     * The front matter as key and value, and the text after it.
     *
     * @return array{0: array<string, mixed>, 1: string}
     */
    public static function frontMatter(string $text): array
    {
        if (! preg_match('/^---[ \t]*\n(.*?)\n---[ \t]*(\n|$)/s', $text, $m)) {
            return [[], $text];
        }
        $out = [];
        $listKey = null;
        foreach (explode("\n", $m[1]) as $line) {
            if (preg_match('/^\s*-\s+(.*)$/', $line, $item) && $listKey !== null) {
                $out[$listKey] = array_merge(is_array($out[$listKey]) ? $out[$listKey] : [], [self::unquote($item[1])]);

                continue;
            }
            if (preg_match('/^([A-Za-z][A-Za-z0-9_\-]{0,40})\s*:\s*(.*)$/', $line, $kv)) {
                $k = strtolower($kv[1]);
                $v = trim($kv[2]);
                $out[$k] = $v === '' ? [] : self::unquote($v);
                $listKey = $v === '' ? $k : null;
            }
        }

        return [$out, substr($text, strlen($m[0]))];
    }

    /**
     * A list value of the front matter as a list of short names.
     *
     * @return list<string>
     */
    public static function list(mixed $v): array
    {
        if (is_string($v)) {
            $v = trim($v, " []");
            $v = $v === '' ? [] : explode(',', $v);
        }
        if (! is_array($v)) {
            return [];
        }
        $out = [];
        foreach ($v as $item) {
            $item = mb_substr(trim(self::unquote((string) $item), " #"), 0, 80);
            if ($item !== '' && ! in_array($item, $out, true)) {
                $out[] = $item;
            }
        }

        return array_slice($out, 0, 20);
    }

    /** The label of the folder a note sits in, or null for a note at the top of the source. */
    public static function folderLabel(string $rel): ?string
    {
        $dir = dirname(str_replace('\\', '/', $rel));

        return $dir === '.' || $dir === '' ? null : mb_substr($dir, 0, 80);
    }

    /**
     * The body cut into parts the store keeps, at line ends where it can.
     *
     * @return list<string>
     */
    public static function split(string $body): array
    {
        if (mb_strlen($body) <= self::BODY_MAX) {
            return [$body];
        }
        $parts = [];
        while (mb_strlen($body) > self::BODY_MAX) {
            $cut = mb_strrpos(mb_substr($body, 0, self::BODY_MAX), "\n");
            $cut = $cut === false || $cut < self::BODY_MAX / 2 ? self::BODY_MAX : $cut;
            $parts[] = mb_substr($body, 0, $cut);
            $body = ltrim(mb_substr($body, $cut), "\n");
        }
        if ($body !== '') {
            $parts[] = $body;
        }

        return $parts;
    }

    /** A relative path with each part made a plain name the media folder accepts. */
    public static function safePath(string $rel): string
    {
        return implode('/', array_map(fn ($p) => MediaOwnerFolder::safeName($p), array_values(array_filter(explode('/', str_replace('\\', '/', $rel)), fn ($p) => $p !== ''))));
    }

    /** A front matter value as text. A list or anything else that is not text gives an empty text. */
    private static function text(mixed $v): string
    {
        return is_string($v) ? $v : '';
    }

    private static function unquote(string $v): string
    {
        $v = trim($v);
        if (strlen($v) >= 2 && (($v[0] === '"' && str_ends_with($v, '"')) || ($v[0] === "'" && str_ends_with($v, "'")))) {
            return substr($v, 1, -1);
        }

        return $v;
    }

    /**
     * The files the note links to by a relative path inside the source, copied into the person's
     * media folder. Returns the paths in the media folder that the note lists.
     *
     * @return list<string>
     */
    private function attachments(User $user, string $root, string $rel, string $body, ImportContext $ctx): array
    {
        preg_match_all('/!?\[[^\]]*\]\(\s*<?([^)\s>]+)>?(?:\s+"[^"]*")?\s*\)|!\[\[([^\]|]+)(?:\|[^\]]*)?\]\]/', $body, $all, PREG_SET_ORDER);
        $out = [];
        $media = null;
        foreach ($all as $m) {
            $target = trim((string) (($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? '')));
            if ($target === '' || preg_match('#^(https?|mailto|tel|ftp):#i', $target) || str_starts_with($target, '#')) {
                continue;
            }
            $real = LocalSource::attachment($root, $rel, $target);
            if ($real === null) {
                $ctx->problem(__(':rel: the link ":target" does not lead to a file inside the folder. It was not followed.', ['rel' => $rel, 'target' => mb_substr($target, 0, 80)]));

                continue;
            }
            $inside = str_replace('\\', '/', substr($real, strlen(rtrim($root, DIRECTORY_SEPARATOR)) + 1));
            $dest = 'Imported/notes/'.self::safePath($inside);
            if (in_array($dest, $out, true)) {
                continue;
            }
            if ($ctx->dry) {
                $out[] = $dest;

                continue;
            }
            $media ??= $this->folder->root(MediaOwnerFolder::PERSON, (string) $user->getKey()) ?? '';
            if ($media === '') {
                $ctx->problem(__(':rel: the attachment ":inside" was not copied. Connect a media folder first, then import again.', ['rel' => $rel, 'inside' => $inside]));

                continue;
            }
            $size = @filesize($real);
            if ($size === false || $size > self::ATTACHMENT_MAX) {
                $ctx->problem(__(':rel: the attachment ":inside" is too large to copy with a note.', ['rel' => $rel, 'inside' => $inside]));

                continue;
            }
            $target = $this->folder->target($media, $dest);
            // A file of another content with this name is kept: the copy takes a numbered name.
            $target = $target !== null ? FileCopy::freeTarget($real, $target) : null;
            $dest = $target !== null ? dirname($dest).'/'.basename($target) : $dest;
            $failed = $target === null ? __('The path is not allowed in the media folder.') : FileCopy::copy($real, $target);
            if ($failed !== null) {
                $ctx->problem(__(':rel: the attachment ":inside" was not copied.', ['rel' => $rel, 'inside' => $inside]).' '.$failed);

                continue;
            }
            $out[] = $dest;
        }

        return $out;
    }

    /** Puts a label of the person on a note. The label is made the first time its name is used. */
    private function label(ImportContext $ctx, string $kind, string $name, string $noteId): void
    {
        if (! $this->labels->ready()) {
            return;
        }
        $memo = 'label:'.$kind.':'.$name;
        $id = $ctx->memo[$memo] ?? DB::table('labels')->where('owner_type', 'user')->where('owner_id', $ctx->userId())
            ->where('kind', $kind)->where('name', $name)->value('id');
        if ($id === null) {
            $made = $this->labels->create($ctx->userId(), ['kind' => $kind, 'name' => $name]);
            if (is_string($made)) {
                $ctx->problem(__('The :kind ":name" could not be made: :made', ['kind' => $kind, 'name' => $name, 'made' => $made]));

                return;
            }
            $id = $made->id;
        }
        $ctx->memo[$memo] = (string) $id;
        $this->labels->attach($ctx->userId(), (string) $id, 'note', $noteId);
    }
}
