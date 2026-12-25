<?php

namespace App\Services\Sites\Import;

use App\Models\User;
use App\Services\Education\EducationCatalogService;
use App\Services\Feed\PostMedia;
use App\Services\Sites\SiteOwners;
use App\Services\Sites\SiteRefused;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * W-1047: a course exported from LifterLMS (the JSON file of "Export Course", one course, or a
 * file with a "courses" list) becomes a DRAFT training track:
 *
 *   course            a draft track (education_tracks, status draft, owner = the importer)
 *   lesson            a draft lesson (education_modules) with its body as blocks
 *                     (education_lesson_bodies); sections keep their order, and the section
 *                     title opens its first lesson as a heading
 *   picture           a lesson file (education_lesson_files) from the media folder, shown in the body
 *   quiz              the questions of the lesson (education_questions), for one-answer choice and
 *                     true or false questions
 *
 * A draft never arms the training gate and never shows on the Learn pages. Nothing is published.
 * Everything the node does not keep is listed in the report: video and audio embeds,
 * assignments, other question kinds, questions with more than one correct answer, access plans,
 * prerequisites, drip, certificates, achievements and engagements.
 *
 * Bounded and resumable: one lesson is one committed step with progress; a run that stops goes
 * on from the next lesson, and a lesson done again is rewritten in place.
 */
class LifterLmsImport
{
    /** The largest export file read. */
    public const MAX_BYTES = 64 * 1024 * 1024;

    /** The most lessons one import makes. */
    public const MAX_LESSONS = 500;

    /** The largest picture kept. */
    private const MAX_PICTURE_BYTES = 20 * 1024 * 1024;

    /** Course fields the node does not keep, with the words of the report. */
    private const COURSE_EXTRAS = [
        'access_plans' => 'access plans and prices', 'prerequisite' => 'a prerequisite course', 'prerequisite_track' => 'a prerequisite track',
        'drip_method' => 'drip schedule', 'certificates' => 'certificates', 'achievements' => 'achievements', 'engagements' => 'engagements',
        'enrollment_period' => 'enrollment period', 'course_capacity' => 'course capacity',
    ];

    /** @var array<string, string> picture key => path in the media folder */
    private array $local = [];

    public function __construct(
        private readonly SiteOwners $owners,
        private readonly EducationCatalogService $catalog,
        private readonly HtmlToBlocks $html,
    ) {}

    public function ready(): bool
    {
        return Schema::hasTable('site_imports') && Schema::hasTable('education_tracks') && Schema::hasTable('education_lesson_bodies')
            && Schema::hasColumn('education_tracks', 'owner_id');
    }

    /** Makes or finds the import row of this file for this owner. */
    public function start(User $by, string $ownerType, string $ownerId, string $jsonPath, string $sourceName): string
    {
        if (! $this->ready()) {
            throw new SiteRefused(__('This box is not ready for course imports yet.'));
        }
        if (! $this->owners->mayEdit($by, $ownerType, $ownerId)) {
            throw new SiteRefused(__('You cannot import a course for that owner.'));
        }
        $courses = $this->courses($jsonPath);
        $sha = (string) hash_file('sha256', $jsonPath);
        $open = DB::table('site_imports')->where('kind', 'lifterlms')->where('created_by', (string) $by->getKey())
            ->where('owner_type', $ownerType)->where('owner_id', $ownerId)->where('source_sha256', $sha)
            ->whereIn('state', ['uploading', 'queued', 'running', 'failed'])->orderByDesc('created_at')->value('id');
        if (is_string($open)) {
            return $open;
        }
        $id = (string) Str::uuid();
        DB::table('site_imports')->insert([
            'id' => $id, 'kind' => 'lifterlms', 'site_id' => null, 'owner_type' => $ownerType, 'owner_id' => $ownerId,
            'source_name' => mb_substr($sourceName, 0, 180), 'source_sha256' => $sha, 'state' => 'queued',
            'total_items' => $this->lessonCount($courses),
            'report' => json_encode(self::emptyReport()), 'created_by' => (string) $by->getKey(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /**
     * Runs (or goes on with) one import.
     *
     * @param  callable(int, int, string): void|null  $progress
     * @return array<string, mixed> the report
     */
    public function run(string $importId, User $by, string $jsonPath, ?string $mediaDir, ?callable $progress = null): array
    {
        $row = DB::table('site_imports')->where('id', $importId)->where('kind', 'lifterlms')->first();
        if ($row === null || (string) $row->created_by !== (string) $by->getKey()) {
            throw new SiteRefused(__('That import was not found.'));
        }
        $report = json_decode((string) ($row->report ?? ''), true) ?: self::emptyReport();
        if ((string) $row->state === 'done') {
            return $report;
        }
        try {
            return $this->work($row, $report, $jsonPath, $mediaDir, $progress);
        } catch (\Throwable $e) {
            DB::table('site_imports')->where('id', $importId)->update([
                'state' => 'failed', 'message' => mb_substr($e instanceof SiteRefused ? $e->getMessage() : __('The import stopped: :error', ['error' => $e->getMessage()]), 0, 300), 'updated_at' => now(),
            ]);
            throw $e;
        }
    }

    /** The report as stored, for the page that shows it. */
    public function view(User $by, string $importId): ?array
    {
        if (! Schema::hasTable('site_imports') || ! Str::isUuid($importId)) {
            return null;
        }
        $row = DB::table('site_imports')->where('id', strtolower($importId))->where('created_by', (string) $by->getKey())->where('kind', 'lifterlms')->first();
        if ($row === null) {
            return null;
        }

        return [
            'id' => (string) $row->id, 'kind' => 'lifterlms', 'state' => (string) $row->state, 'site_id' => null,
            'source' => (string) $row->source_name, 'done' => (int) $row->done_items, 'total' => (int) $row->total_items,
            'message' => (string) ($row->message ?? ''),
            'report' => json_decode((string) ($row->report ?? ''), true) ?: self::emptyReport(),
        ];
    }

    /**
     * The pictures the export names, by their path under the uploads folder (the same key a
     * WordPress import uses), so the page sends only those files of the folder. Bounded.
     *
     * @return list<string>
     */
    public function mediaNames(string $jsonPath): array
    {
        $out = [];
        foreach ($this->courses($jsonPath) as $course) {
            foreach ($this->pictureUrls($course) as $url) {
                $out[WordPressImport::pictureKey($url)] = true;
                if (count($out) >= 20000) {
                    break 2;
                }
            }
        }

        return array_keys($out);
    }

    /** @return array<string, mixed> */
    public static function emptyReport(): array
    {
        return ['done' => [], 'tracks' => [], 'items' => [], 'media_not_mapped' => [], 'other' => []];
    }

    private function work(object $row, array $report, string $jsonPath, ?string $mediaDir, ?callable $progress): array
    {
        $courses = $this->courses($jsonPath);
        $total = $this->lessonCount($courses);
        DB::table('site_imports')->where('id', $row->id)->update(['state' => 'running', 'total_items' => $total, 'message' => null, 'updated_at' => now()]);
        $this->indexMedia($mediaDir);
        $start = microtime(true);
        $done = count($report['done']);
        $lessonsSeen = 0;

        foreach ($courses as $ci => $course) {
            $courseRef = 'course-'.(string) ($course['id'] ?? $ci);
            $trackKey = 'import-'.substr(hash('sha256', $row->id.'/'.$courseRef), 0, 24);
            $trackId = $this->catalog->draftTrack($trackKey, $this->text($course['title'] ?? __('Course')), (string) $row->owner_type, (string) $row->owner_id, (string) $row->id);
            if (! in_array($trackId, $report['tracks'], true)) {
                $report['tracks'][] = $trackId;
                $report['items'][] = $this->courseItem($course, $courseRef, $trackId);
            }
            $ordering = 0;
            $sections = is_array($course['sections'] ?? null) ? $course['sections'] : [];
            usort($sections, fn ($a, $b) => ((int) ($a['order'] ?? 0)) <=> ((int) ($b['order'] ?? 0)));
            foreach ($sections as $si => $section) {
                $lessons = is_array($section['lessons'] ?? null) ? $section['lessons'] : [];
                usort($lessons, fn ($a, $b) => ((int) ($a['order'] ?? 0)) <=> ((int) ($b['order'] ?? 0)));
                foreach ($lessons as $li => $lesson) {
                    $ordering++;
                    if (++$lessonsSeen > self::MAX_LESSONS) {
                        $report['other'][] = trans_choice('{1} An import makes up to :max_lessons lesson; the rest was left out.|[2,*] An import makes up to :max_lessons lessons; the rest was left out.', self::MAX_LESSONS, ['max_lessons' => self::MAX_LESSONS]);
                        break 3;
                    }
                    $ref = $courseRef.'/lesson-'.(string) ($lesson['id'] ?? $si.'-'.$li);
                    if (isset($report['done'][$ref])) {
                        continue;
                    }
                    $heading = $li === 0 ? $this->text($section['title'] ?? '') : '';
                    $item = DB::transaction(function () use ($trackId, $ref, $ordering, $lesson, $heading) {
                        return $this->lesson($trackId, $ref, $ordering, $lesson, $heading);
                    });
                    $report['items'][] = $item;
                    $report['done'][$ref] = $item['id'];
                    foreach ($this->unmatchedMedia ?? [] as $name => $why) {
                        $report['media_not_mapped'][] = ['name' => (string) $name, 'why' => $why];
                    }
                    $this->unmatchedMedia = [];
                    $done++;
                    DB::table('site_imports')->where('id', $row->id)->update(['done_items' => $done, 'report' => json_encode($report), 'updated_at' => now()]);
                    if ($progress !== null) {
                        $progress($done, $total, (string) $item['title']);
                    }
                }
            }
        }
        $report['media_not_mapped'] = array_values(array_unique($report['media_not_mapped'], SORT_REGULAR));
        DB::table('site_imports')->where('id', $row->id)->update([
            'state' => 'done', 'done_items' => $done, 'report' => json_encode($report), 'message' => __('Done in :value s. Nothing is published.', ['value' => (int) (microtime(true) - $start)]), 'updated_at' => now(),
        ]);

        return $report;
    }

    /** @var array<string, string>|null pictures the export names that were not kept, with why */
    private ?array $unmatchedMedia = null;

    /** @return array<string, mixed> one report line */
    private function lesson(string $trackId, string $ref, int $ordering, array $lesson, string $heading): array
    {
        $notMapped = [];
        $converted = $this->html->convert((string) ($lesson['content'] ?? ''), fn (string $url) => $this->picture($trackId, $url), fn (string $href) => $href);
        $blocks = $converted['blocks'];
        if ($heading !== '') {
            array_unshift($blocks, ['kind' => 'heading', 'data' => ['text' => mb_substr($heading, 0, 160), 'level' => 2]]);
        }
        $featured = $this->featured($lesson);
        if ($featured !== '') {
            $file = $this->picture($trackId, $featured);
            if ($file !== null) {
                array_unshift($blocks, ['kind' => 'picture', 'data' => ['file' => $file, 'alt' => '']]);
            }
        }
        foreach ($converted['not_mapped'] as $n) {
            $notMapped[] = $n;
        }
        foreach (['video_embed' => __('video embed'), 'audio_embed' => __('audio embed')] as $field => $words) {
            if (trim((string) ($lesson[$field] ?? '')) !== '') {
                $notMapped[] = __(':words :lesson (left out; a lesson body keeps text and pictures)', ['words' => $words, 'lesson' => mb_substr(trim((string) $lesson[$field]), 0, 200)]);
            }
        }
        if (! empty($lesson['assignment']) && ($lesson['assignment_enabled'] ?? 'yes') !== 'no') {
            $notMapped[] = __('assignment (a draft track has no assignments)');
        }
        foreach (['drip_method' => __('drip schedule'), 'prerequisite' => __('a prerequisite lesson')] as $field => $words) {
            if (! empty($lesson[$field]) && (string) $lesson[$field] !== 'no') {
                $notMapped[] = $words;
            }
        }
        $questions = [];
        $quiz = is_array($lesson['quiz'] ?? null) ? $lesson['quiz'] : null;
        if ($quiz !== null) {
            foreach ((array) ($quiz['questions'] ?? []) as $qi => $q) {
                if (! is_array($q)) {
                    continue;
                }
                $mapped = $this->question($q, 'q'.($qi + 1));
                if (is_string($mapped)) {
                    $notMapped[] = __('quiz question ":title": :reason', ['title' => mb_substr($this->text($q['title'] ?? ''), 0, 80), 'reason' => $mapped]);
                } else {
                    $questions[] = $mapped;
                }
            }
            foreach (['passing_percent' => fn (string $v) => __('quiz pass mark :value (the node grades by its own rule)', ['value' => $v]), 'time_limit' => fn (string $v) => __('quiz time limit :value (the node grades by its own rule)', ['value' => $v]), 'attempts' => fn (string $v) => __('quiz attempt limit :value (the node grades by its own rule)', ['value' => $v])] as $field => $words) {
                if (! empty($quiz[$field]) && ! in_array((string) $quiz[$field], ['no', '0'], true)) {
                    $notMapped[] = $words(mb_substr((string) $quiz[$field], 0, 20));
                }
            }
        }
        $minutes = isset($lesson['length']) && is_numeric($lesson['length']) ? max(0, min(600, (int) $lesson['length'])) : null;
        $moduleKey = 'l-'.substr(hash('sha256', $ref), 0, 20);
        $moduleId = $this->catalog->draftLesson($trackId, $moduleKey, $this->text($lesson['title'] ?? __('Lesson')), $ordering, $minutes, $blocks, $questions);
        $kinds = [];
        foreach ($blocks as $b) {
            $kinds[$b['kind']] = ($kinds[$b['kind']] ?? 0) + 1;
        }
        if ($questions !== []) {
            $kinds['quiz questions'] = count($questions);
        }

        return ['type' => 'lesson', 'id' => $moduleId, 'title' => $this->text($lesson['title'] ?? __('Lesson')), 'new' => __('draft lesson'), 'mapped' => $kinds, 'not_mapped' => array_values(array_unique($notMapped))];
    }

    /**
     * One LifterLMS question as a node question, or the reason it is not mapped.
     *
     * @return array{key: string, prompt: string, choices: array<string, string>, correct: list<string>}|string
     */
    private function question(array $q, string $key): array|string
    {
        $type = (string) ($q['question_type'] ?? 'choice');
        if (! in_array($type, ['choice', 'true_false'], true)) {
            return __('a ":type" question (the node keeps one-answer choice and true or false questions)', ['type' => $type]);
        }
        $choices = [];
        $correct = [];
        $letters = range('a', 'z');
        foreach (array_values((array) ($q['choices'] ?? [])) as $i => $c) {
            if (! is_array($c) || $i >= count($letters)) {
                continue;
            }
            if (($c['choice_type'] ?? 'text') !== 'text' || ! is_string($c['choice'] ?? null)) {
                return __('a choice that is a picture');
            }
            $choices[$letters[$i]] = mb_substr($this->text($c['choice']), 0, 500);
            if (filter_var($c['correct'] ?? false, FILTER_VALIDATE_BOOLEAN) || ($c['correct'] ?? '') === 'yes') {
                $correct[] = $letters[$i];
            }
        }
        if (count($choices) < 2) {
            return __('fewer than two choices');
        }
        if (count($correct) !== 1) {
            return count($correct) === 0 ? __('no correct answer marked') : __('more than one correct answer (the node grades one answer)');
        }
        $prompt = trim($this->text($q['title'] ?? '').' '.$this->text($q['content'] ?? ''));

        return ['key' => $key, 'prompt' => mb_substr($prompt, 0, 2000), 'choices' => $choices, 'correct' => $correct];
    }

    /** @return array<string, mixed> the report line of a course */
    private function courseItem(array $course, string $ref, string $trackId): array
    {
        $notMapped = [];
        foreach (self::COURSE_EXTRAS as $field => $words) {
            $v = $course[$field] ?? null;
            if (! empty($v) && ! in_array($v, ['no', '0', 'none'], true)) {
                $notMapped[] = \App\Support\Words::word($words);
            }
        }
        if (trim((string) ($course['content'] ?? '')) !== '') {
            $notMapped[] = __('the course description (a track keeps its title only)');
        }
        if (trim((string) ($course['video_embed'] ?? '')) !== '') {
            $notMapped[] = __('the course video embed');
        }
        $sections = is_array($course['sections'] ?? null) ? $course['sections'] : [];

        return ['type' => 'course', 'id' => $trackId, 'title' => $this->text($course['title'] ?? __('Course')), 'new' => __('draft track'),
            'mapped' => ['sections' => count($sections)], 'not_mapped' => $notMapped, 'ref' => $ref];
    }

    /** The id of the lesson file for this picture address, made once per track. */
    private function picture(string $trackId, string $url): ?string
    {
        $key = WordPressImport::pictureKey($url);
        $name = basename((string) parse_url($url, PHP_URL_PATH));
        $have = DB::table('education_lesson_files')->where('track_id', $trackId)->where('source_key', $key)->value('id');
        if ($have !== null) {
            return (string) $have;
        }
        $path = $this->local[$key] ?? $this->local[basename($key)] ?? null;
        $this->unmatchedMedia ??= [];
        if ($path === null) {
            $this->unmatchedMedia[$name] = __('not in the media folder');

            return null;
        }
        $type = PostMedia::typeOf($name);
        if ($type === null || $type[0] !== 'picture') {
            $this->unmatchedMedia[$name] = __('a lesson keeps pictures only');

            return null;
        }
        $bytes = (int) @filesize($path);
        if ($bytes <= 0 || $bytes > self::MAX_PICTURE_BYTES) {
            $this->unmatchedMedia[$name] = __('larger than :size MB', ['size' => self::MAX_PICTURE_BYTES / 1024 / 1024]);

            return null;
        }
        $id = (string) Str::uuid();
        $ending = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $stored = 'education-files/'.$trackId.'/'.$id.'.'.$ending;
        $in = fopen($path, 'rb');
        Storage::disk('local')->writeStream($stored, $in);
        if (is_resource($in)) {
            fclose($in);
        }
        DB::table('education_lesson_files')->insert(['id' => $id, 'track_id' => $trackId, 'name' => mb_substr($name, 0, 180), 'mime' => $type[1],
            'bytes' => $bytes, 'path' => $stored, 'source_key' => mb_substr($key, 0, 255), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function indexMedia(?string $mediaDir): void
    {
        $this->local = [];
        if ($mediaDir === null || ! is_dir($mediaDir)) {
            return;
        }
        $root = rtrim(str_replace('\\', '/', (string) realpath($mediaDir)), '/');
        $seen = 0;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (++$seen > 200000) {
                break;
            }
            if ($f->isFile() && ! $f->isLink()) {
                $rel = strtolower(substr(str_replace('\\', '/', $f->getPathname()), strlen($root) + 1));
                $this->local[$rel] = $f->getPathname();
                $this->local[basename($rel)] ??= $f->getPathname();
            }
        }
    }

    /** @return list<string> every picture address of a course: featured pictures and pictures in the text */
    private function pictureUrls(array $course): array
    {
        $urls = [];
        $add = function (string $html) use (&$urls): void {
            if (preg_match_all('/<img[^>]+src=["\']([^"\']+)["\']/i', $html, $m)) {
                foreach ($m[1] as $u) {
                    $urls[] = html_entity_decode($u);
                }
            }
        };
        foreach ((array) ($course['sections'] ?? []) as $section) {
            foreach ((array) ($section['lessons'] ?? []) as $lesson) {
                if (! is_array($lesson)) {
                    continue;
                }
                $add((string) ($lesson['content'] ?? ''));
                if (($f = $this->featured($lesson)) !== '') {
                    $urls[] = $f;
                }
            }
        }

        return array_values(array_unique(array_filter($urls, fn ($u) => preg_match('#^https?://#i', $u) === 1)));
    }

    private function featured(array $item): string
    {
        $f = $item['featured_image'] ?? $item['_thumbnail'] ?? '';
        if (is_array($f)) {
            $f = $f['url'] ?? $f['src'] ?? '';
        }

        return is_string($f) ? trim($f) : '';
    }

    /** @return list<array<string, mixed>> the courses of the export file */
    private function courses(string $jsonPath): array
    {
        $size = (int) @filesize($jsonPath);
        if ($size <= 0 || $size > self::MAX_BYTES) {
            throw new SiteRefused(__('The course file is empty or larger than :max_bytes MB.', ['max_bytes' => self::MAX_BYTES / 1024 / 1024]));
        }
        $data = json_decode((string) file_get_contents($jsonPath), true, 64);
        if (! is_array($data)) {
            throw new SiteRefused(__('This file is not a LifterLMS course export.'));
        }
        $courses = isset($data['courses']) && is_array($data['courses']) ? array_values(array_filter($data['courses'], 'is_array')) : [$data];
        foreach ($courses as $c) {
            if (! is_array($c['sections'] ?? null) || ! isset($c['title'])) {
                throw new SiteRefused(__('This file is not a LifterLMS course export.'));
            }
        }

        return $courses;
    }

    private function lessonCount(array $courses): int
    {
        $n = 0;
        foreach ($courses as $c) {
            foreach ((array) ($c['sections'] ?? []) as $s) {
                $n += is_array($s['lessons'] ?? null) ? count($s['lessons']) : 0;
            }
        }

        return min($n, self::MAX_LESSONS);
    }

    private function text(mixed $v): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) (is_scalar($v) ? $v : '')), ENT_QUOTES | ENT_HTML5)));
    }
}
