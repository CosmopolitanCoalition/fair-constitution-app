<?php

namespace App\Services\Publishing;

use Carbon\CarbonImmutable;

/**
 * Lane post-queue (W-0642, W-0644). One outside post as the check and the sender read it.
 *
 * $attachments is a list of files. Each file is an array:
 *   source      "project" (an item of a content project), "folder" (a file in the owner's media folder),
 *               "archive" (a file of an archived post) or "feed" (a file of a feed post)
 *   path        the path inside the owner's media folder, or null for a file of a post
 *   project_id  the content project, for a project item
 *   item_id     the project item, or the file of the post
 *   name        the file name
 *   ext         the file ending, small letters, without the dot
 *   kind        image, video, audio, document or other
 *   bytes       the size, or null when it is not known
 *   seconds     the length of a video or a sound, or null when it is not known
 *
 * PostFiles::fullPath() gives the real path of one file at the moment of sending.
 */
final class PostDraft
{
    /**
     * @param  array<string, string>  $fields
     * @param  list<array<string, mixed>>  $attachments
     */
    public function __construct(
        public readonly ?string $id,
        public readonly string $ownerType,
        public readonly string $ownerId,
        public readonly string $platform,
        public readonly string $text,
        public readonly array $fields,
        public readonly array $attachments,
        public readonly ?string $publishAt,
        public readonly ?string $accountKind = null,
        public readonly ?string $accountRef = null,
    ) {}

    /** The draft of one row of outside_posts. */
    public static function fromRow(object $row): self
    {
        $fields = json_decode((string) ($row->fields ?? ''), true);
        $files = json_decode((string) ($row->attachments ?? ''), true);

        return new self(
            (string) $row->id, (string) $row->owner_type, (string) $row->owner_id, (string) $row->platform, (string) ($row->body ?? ''),
            is_array($fields) ? array_map(fn ($v) => (string) $v, $fields) : [],
            is_array($files) ? array_values(array_filter($files, 'is_array')) : [],
            self::time($row->publish_at ?? null),
            $row->account_kind !== null ? (string) $row->account_kind : null,
            $row->account_ref !== null ? (string) $row->account_ref : null,
        );
    }

    /** A time as the queue keeps it: UTC, to the second, ISO 8601 with a Z. Null stays null. */
    public static function time(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse((string) $value)->utc()->format('Y-m-d\TH:i:s\Z');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * A hash of everything an approval covers: the target, the text, the values, the files and the
     * time. A change of any of them gives another hash, so the approval no longer matches.
     */
    public function hash(): string
    {
        $fields = $this->fields;
        ksort($fields);
        $files = array_map(fn (array $f) => [
            (string) ($f['source'] ?? ''), (string) ($f['path'] ?? ''), (string) ($f['project_id'] ?? ''), (string) ($f['item_id'] ?? ''),
            isset($f['bytes']) ? (int) $f['bytes'] : null,
        ], $this->attachments);

        return hash('sha256', (string) json_encode([
            $this->ownerType, $this->ownerId, $this->platform, (string) $this->accountKind, (string) $this->accountRef,
            $this->text, $fields, $files, (string) $this->publishAt,
        ], JSON_UNESCAPED_UNICODE));
    }
}
