<?php

namespace App\Services\Publishing;

use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane post-queue (W-0644). The rule set of each platform, as plain data, and the check of a post against it.
 *
 * The rule sets ship in config/outside_posts.php. The node operator changes a value on the publishing
 * page. The change is kept in outside_platform_rules and wins over the file. Each value must be
 * confirmed against the platform's own documentation by the node owner.
 *
 * The check names every problem at once, each as one plain sentence. It runs when a post is saved,
 * when it is approved, and again in the sender just before it goes.
 */
class PlatformRules
{
    public const TABLE = 'outside_platform_rules';

    /** The kinds of file a rule set can name. */
    public const KINDS = ['image', 'video', 'audio', 'document'];

    /** The values the node operator may change on the page. Every other key stays as the file has it. */
    public const NUMBERS = ['text_max', 'text_max_with_files', 'files_min', 'files_max', 'total_mb', 'video_max_seconds'];

    /** File endings of each kind. An ending not listed is "other". */
    private const ENDINGS = [
        'image' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'heif', 'avif', 'bmp', 'tif', 'tiff'],
        'video' => ['mp4', 'mov', 'm4v', 'webm', 'mkv', 'avi', 'wmv', 'flv', 'mpeg', 'mpg', '3gp'],
        'audio' => ['mp3', 'm4a', 'wav', 'ogg', 'oga', 'opus', 'flac', 'aac'],
        'document' => ['pdf', 'txt', 'doc', 'docx', 'ppt', 'pptx', 'odt', 'odp', 'zip', 'csv'],
    ];

    /** @var array<string, array<string, mixed>>|null the operator's changes, read once per request */
    private ?array $overrides = null;

    /** @return list<string> the platforms that have a rule set */
    public function platforms(): array
    {
        return array_values(array_filter(array_keys((array) config('outside_posts.platforms', [])), 'is_string'));
    }

    /**
     * The rule set in force for one platform, or null when the node has none.
     *
     * @return array<string, mixed>|null
     */
    public function for(string $platform): ?array
    {
        $base = \App\Support\Words::of(config('outside_posts.platforms.'.$platform), ['label', 'help', 'hint', 'note']);
        if (! is_array($base) || ! in_array($platform, $this->platforms(), true)) {
            return null;
        }
        $over = $this->overrides()[$platform] ?? [];
        foreach ($over as $key => $value) {
            if ($key === 'max_mb' && is_array($value)) {
                $base['max_mb'] = array_merge((array) ($base['max_mb'] ?? []), $value);
            } else {
                $base[$key] = $value;
            }
        }
        $base['key'] = $platform;
        $base['changed'] = $over !== [];

        return $base;
    }

    /** The platform's name as people know it. */
    public function name(string $platform): string
    {
        return (string) (config('outside_posts.platforms.'.$platform.'.name') ?? ucfirst($platform));
    }

    /** The kind of a file by its ending: image, video, audio, document or other. */
    public static function kindOf(string $ext): string
    {
        $ext = strtolower($ext);
        foreach (self::ENDINGS as $kind => $list) {
            if (in_array($ext, $list, true)) {
                return $kind;
            }
        }

        return 'other';
    }

    /**
     * Every problem of the post under the platform's rules, each as one plain sentence.
     *
     * @param  array<string, mixed>|null  $rules  the rule set, or null to read the platform's own
     * @return list<string>
     */
    public function check(PostDraft $draft, ?array $rules = null): array
    {
        $rules ??= $this->for($draft->platform);
        if ($rules === null) {
            return [__('This box has no rules for that platform, so the post cannot be checked.')];
        }
        $name = (string) ($rules['name'] ?? $draft->platform);
        $out = [];
        $files = $draft->attachments;
        $count = count($files);

        // The text.
        $length = mb_strlen($draft->text);
        if (! empty($rules['text_required']) && trim($draft->text) === '') {
            $out[] = __(':name needs a text.', ['name' => $name]);
        }
        $withFiles = $count > 0 && isset($rules['text_max_with_files']);
        $max = $withFiles ? (int) $rules['text_max_with_files'] : (isset($rules['text_max']) ? (int) $rules['text_max'] : null);
        if ($max !== null && $length > $max) {
            $out[] = $withFiles
                ? trans_choice('{1} The text has :length character. :name takes at most :max when the post carries files.|[2,*] The text has :length characters. :name takes at most :max when the post carries files.', (int) $length, ['length' => $length, 'name' => $name, 'max' => $max])
                : trans_choice('{1} The text has :length character. :name takes at most :max.|[2,*] The text has :length characters. :name takes at most :max.', (int) $length, ['length' => $length, 'name' => $name, 'max' => $max]);
        }

        // The number of files.
        $min = (int) ($rules['files_min'] ?? 0);
        $most = isset($rules['files_max']) ? (int) $rules['files_max'] : null;
        if ($count < $min) {
            $out[] = trans_choice('{1} :name needs at least :min file. This post has :count.|[2,*] :name needs at least :min files. This post has :count.', $min, ['name' => $name, 'min' => $min, 'count' => $count]);
        }
        if ($most !== null && $count > $most) {
            $out[] = $most === 0
                ? __(':name takes no files. This post has :count.', ['name' => $name, 'count' => $count])
                : trans_choice('{1} :name takes at most :most file. This post has :count.|[2,*] :name takes at most :most files. This post has :count.', $most, ['name' => $name, 'most' => $most, 'count' => $count]);
        }

        // Each file: its kind, its format, its size and its length.
        $kinds = array_values((array) ($rules['kinds'] ?? []));
        $formats = array_map('strtolower', array_values((array) ($rules['formats'] ?? [])));
        $sizes = (array) ($rules['max_mb'] ?? []);
        $longest = isset($rules['video_max_seconds']) ? (int) $rules['video_max_seconds'] : null;
        $perKind = [];
        $total = 0;
        foreach ($files as $f) {
            $fileName = (string) ($f['name'] ?? __('file'));
            $ext = strtolower((string) ($f['ext'] ?? pathinfo($fileName, PATHINFO_EXTENSION)));
            $kind = (string) ($f['kind'] ?? self::kindOf($ext));
            $perKind[$kind] = ($perKind[$kind] ?? 0) + 1;
            if ($most !== 0 && $kinds !== [] && ! in_array($kind, $kinds, true)) {
                $out[] = __(':name does not take this kind of file: :kind_word (:file_name).', ['name' => $name, 'kind_word' => $this->kindWord($kind), 'file_name' => $fileName]);
            } elseif ($most !== 0 && $formats !== [] && ! in_array($ext, $formats, true)) {
                $out[] = __(':name does not take the file format :value (:file_name). It takes: :formats.', ['name' => $name, 'value' => ($ext === '' ? __('(none)') : '.'.$ext), 'file_name' => $fileName, 'formats' => ReaderLanguage::list($formats)]);
            }
            $bytes = isset($f['bytes']) && is_numeric($f['bytes']) ? (int) $f['bytes'] : null;
            if ($bytes !== null) {
                $total += $bytes;
                $limit = isset($sizes[$kind]) && is_numeric($sizes[$kind]) ? (float) $sizes[$kind] : null;
                if ($limit !== null && $bytes > $limit * 1048576) {
                    $out[] = __('The file :file_name is :bytes. :name takes at most :limit for :kind_word.', ['file_name' => $fileName, 'bytes' => self::megabytes($bytes), 'name' => $name, 'limit' => self::megabytes((int) ($limit * 1048576)), 'kind_word' => $this->kindWord($kind, true)]);
                }
            }
            $seconds = isset($f['seconds']) && is_numeric($f['seconds']) ? (float) $f['seconds'] : null;
            if ($kind === 'video' && $longest !== null && $seconds !== null && $seconds > $longest) {
                $out[] = __('The video :file_name is :seconds long. :name takes at most :longest.', ['file_name' => $fileName, 'seconds' => self::duration($seconds), 'name' => $name, 'longest' => self::duration($longest)]);
            }
        }
        if (isset($rules['total_mb']) && is_numeric($rules['total_mb']) && $total > (float) $rules['total_mb'] * 1048576) {
            $out[] = __('The files together are :total. :name takes at most :total_mb in one post.', ['total' => self::megabytes($total), 'name' => $name, 'total_mb' => self::megabytes((int) ((float) $rules['total_mb'] * 1048576))]);
        }
        foreach ((array) ($rules['kind_max'] ?? []) as $kind => $n) {
            if (($perKind[$kind] ?? 0) > (int) $n) {
                $out[] = $this->mostOfKind((string) $kind, (int) $n, $name);
            }
        }
        if (! empty($rules['one_kind']) && count(array_intersect(array_keys($perKind), self::KINDS)) > 1) {
            $out[] = __(':name takes one kind of file in a post. This post mixes :value.', ['name' => $name, 'value' => ReaderLanguage::listAnd(array_map(fn ($k) => $this->kindWord((string) $k, false, true), array_keys($perKind)))]);
        }

        // More values the platform needs.
        foreach ((array) ($rules['fields'] ?? []) as $field) {
            if (! is_array($field) || ! isset($field['key'])) {
                continue;
            }
            $label = (string) ($field['label'] ?? $field['key']);
            $value = trim((string) ($draft->fields[$field['key']] ?? ''));
            if (! empty($field['required']) && $value === '') {
                $out[] = __(':name needs a value for ":label".', ['name' => $name, 'label' => $label]);
            }
            if (isset($field['max']) && mb_strlen($value) > (int) $field['max']) {
                $out[] = trans_choice('{1} The ":label" has :value character. :name takes at most :max.|[2,*] The ":label" has :value characters. :name takes at most :max.', (int) mb_strlen($value), ['label' => $label, 'value' => mb_strlen($value), 'name' => $name, 'max' => (int) $field['max']]);
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * The node operator changes the values of one platform. Only the keys in NUMBERS, "text_required",
     * "kinds", "formats" and "max_mb" are taken. Returns null when saved, or one plain sentence.
     *
     * @param  array<string, mixed>  $values
     */
    public function change(string $platform, array $values, string $actorId): ?string
    {
        if ($this->for($platform) === null) {
            return __('That platform is not known.');
        }
        if (! Schema::hasTable(self::TABLE)) {
            return __('This box needs a database update before that can be saved.');
        }
        $clean = [];
        foreach (self::NUMBERS as $key) {
            if (! array_key_exists($key, $values)) {
                continue;
            }
            $v = $values[$key];
            if ($v === null || $v === '') {
                continue;
            }
            if (! is_numeric($v) || (float) $v < 0 || (float) $v > 1e9) {
                return __('Each limit is a whole number, 0 or more.');
            }
            $clean[$key] = (int) $v;
        }
        if (array_key_exists('text_required', $values)) {
            $clean['text_required'] = (bool) $values['text_required'];
        }
        if (array_key_exists('kinds', $values)) {
            $kinds = array_values(array_unique(array_filter((array) $values['kinds'], fn ($k) => in_array($k, self::KINDS, true))));
            $clean['kinds'] = $kinds;
        }
        if (array_key_exists('formats', $values)) {
            $list = is_array($values['formats']) ? $values['formats'] : preg_split('/[\s,]+/', (string) $values['formats']);
            $formats = [];
            foreach ((array) $list as $f) {
                $f = strtolower(ltrim(trim((string) $f), '.'));
                if ($f === '') {
                    continue;
                }
                if (! preg_match('/^[a-z0-9]{1,8}$/', $f)) {
                    return __('A file ending is letters and digits only, for example mp4.');
                }
                $formats[] = $f;
            }
            $clean['formats'] = array_values(array_unique($formats));
        }
        if (array_key_exists('max_mb', $values) && is_array($values['max_mb'])) {
            $sizes = [];
            foreach ($values['max_mb'] as $kind => $mb) {
                if (! in_array($kind, self::KINDS, true) || $mb === null || $mb === '') {
                    continue;
                }
                if (! is_numeric($mb) || (float) $mb < 0 || (float) $mb > 1e9) {
                    return __('Each size is a number of megabytes, 0 or more.');
                }
                $sizes[$kind] = (float) $mb;
            }
            $clean['max_mb'] = $sizes;
        }
        $now = now();
        $exists = DB::table(self::TABLE)->where('platform', $platform)->exists();
        $exists
            ? DB::table(self::TABLE)->where('platform', $platform)->update(['rules' => json_encode($clean), 'changed_by' => $actorId, 'updated_at' => $now])
            : DB::table(self::TABLE)->insert(['id' => (string) Str::uuid(), 'platform' => $platform, 'rules' => json_encode($clean), 'changed_by' => $actorId, 'created_at' => $now, 'updated_at' => $now]);
        $this->overrides = null;

        return null;
    }

    /** Removes the operator's changes of one platform, so the values of the file apply again. */
    public function reset(string $platform): void
    {
        if (Schema::hasTable(self::TABLE)) {
            DB::table(self::TABLE)->where('platform', $platform)->delete();
        }
        $this->overrides = null;
    }

    /** A size in plain words, in megabytes or gigabytes. */
    public static function megabytes(int $bytes): string
    {
        $mb = $bytes / 1048576;
        if ($mb >= 1024) {
            return \App\Support\ReaderLanguage::number($mb / 1024, 1, false, true).' GB';
        }

        return \App\Support\ReaderLanguage::number($mb, 1, false, true).' MB';
    }

    /** A length in plain words: hours, minutes and seconds. */
    public static function duration(float $seconds): string
    {
        $s = (int) round($seconds);
        $h = intdiv($s, 3600);
        $m = intdiv($s % 3600, 60);
        $r = $s % 60;
        $parts = [];
        if ($h > 0) {
            $parts[] = trans_choice('{1} :count hour|[2,*] :count hours', $h, ['count' => $h]);
        }
        if ($m > 0) {
            $parts[] = trans_choice('{1} :count minute|[2,*] :count minutes', $m, ['count' => $m]);
        }
        if ($r > 0 || $parts === []) {
            $parts[] = trans_choice('{1} :count second|[0,*] :count seconds', $r, ['count' => $r]);
        }

        return implode(' ', $parts);
    }

    /** The word for a kind of file: "a photo", "photos", "photo". */
    private function kindWord(string $kind, bool $article = false, bool $plural = false): string
    {
        [$one, $many, $with] = match ($kind) {
            'image' => [__('photo'), __('photos'), __('a photo')],
            'video' => [__('video'), __('videos'), __('a video')],
            'audio' => [__('sound file'), __('sound files'), __('a sound file')],
            'document' => [__('document'), __('documents'), __('a document')],
            'other' => [__('other file'), __('other files'), __('a file of another kind')],
            default => [$kind, $kind, $kind],
        };

        return $plural ? $many : ($article ? $with : $one);
    }

    /** The sentence for too many files of one kind. One text for each kind, so the word fits the number in every language. */
    private function mostOfKind(string $kind, int $n, string $name): string
    {
        $text = match ($kind) {
            'image' => '{1} :name takes at most :count photo in one post.|[0,*] :name takes at most :count photos in one post.',
            'video' => '{1} :name takes at most :count video in one post.|[0,*] :name takes at most :count videos in one post.',
            'audio' => '{1} :name takes at most :count sound file in one post.|[0,*] :name takes at most :count sound files in one post.',
            'document' => '{1} :name takes at most :count document in one post.|[0,*] :name takes at most :count documents in one post.',
            default => '{1} :name takes at most :count other file in one post.|[0,*] :name takes at most :count other files in one post.',
        };

        return trans_choice($text, $n, ['name' => $name, 'count' => $n]);
    }

    /** @return array<string, array<string, mixed>> */
    private function overrides(): array
    {
        if ($this->overrides !== null) {
            return $this->overrides;
        }
        $this->overrides = [];
        if (! Schema::hasTable(self::TABLE)) {
            return $this->overrides;
        }
        foreach (DB::table(self::TABLE)->limit(200)->get(['platform', 'rules']) as $row) {
            $rules = json_decode((string) $row->rules, true);
            if (is_array($rules)) {
                $this->overrides[(string) $row->platform] = $rules;
            }
        }

        return $this->overrides;
    }
}
