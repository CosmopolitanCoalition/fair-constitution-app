<?php

namespace App\Services\Transcripts;

use App\Services\Matrix\Translation\TranslationProvider;
use App\Services\Media\Translation\CaptionTranslator;
use App\Services\Messages\Translation\MessageTranslateEngines;
use Illuminate\Support\Facades\DB;

/**
 * Work row W-0967. Translates the lines of a meeting transcript into a caption language.
 *
 * The means, in the order they are tried:
 *   built-in   the translation engine of this box when it is not a cloud engine, then the local
 *              model connection of the person who turned the transcript on
 *   provider   (public meetings only) the translation account of that person, then their own
 *              "Assistant model" connection, then a cloud engine of this box
 *   none       the captions stay in the spoken language, and the page says so
 *
 * The level of the room chose the means (ServiceChoices, work row W-1020): the provider means
 * count only when the level chose an outside account, and the account is the one the level named.
 * The text of a private room goes to an outside service only when its level chose that; with no
 * such choice only the built-in means count there.
 *
 * Lines are translated in bounded batches. Each batch is saved when it ends, so a stop loses one batch.
 */
class TranscriptTranslation
{
    /** The lines of one batch. */
    public const BATCH = 20;

    public function __construct(private readonly TranscriptAccounts $accounts) {}

    /**
     * The means for one transcript, or null when there is none. With $open false no credential is opened.
     *
     * @return array{means: string, via: string, provider: string, llm?: array<string, string>, account?: array<string, string>}|null
     */
    public function pick(object $t, bool $open = true): ?array
    {
        // Work row W-1020: the level of the room chose the means (ServiceChoices). A private room uses an
        // outside service only when its level chose that. A transcript from before the levels reads as before.
        $levels = ($t->service_level ?? null) !== null;
        $private = (bool) $t->is_private && ! (bool) ($t->outside_allowed ?? false);
        $owner = $levels ? ($t->translation_account_user_id ?? $t->started_by_user_id) : $t->started_by_user_id;
        $owner = $owner === null ? null : (string) $owner;
        $node = rescue(fn () => app(TranslationProvider::class), null, false);
        $nodeReady = $node !== null && $node->name() !== MessageTranslateEngines::STUB;
        if ($nodeReady && ! $node->isCloud()) {
            return ['means' => MeetingTranscripts::BUILT_IN, 'via' => 'node', 'provider' => mb_substr($node->name(), 0, 40)];
        }
        if ($open) {
            $local = $this->accounts->model($owner, $private, true);
            if ($local !== null) {
                return ['means' => MeetingTranscripts::BUILT_IN, 'via' => 'model', 'provider' => 'local-model', 'llm' => $local];
            }
        } elseif ($this->accounts->saved($owner, 'local_model')) {
            return ['means' => MeetingTranscripts::BUILT_IN, 'via' => 'model', 'provider' => 'local-model'];
        }
        if ($private || ($levels && ($t->translation_means ?? null) !== MeetingTranscripts::PROVIDER)) {
            return null;
        }
        if ($open) {
            $account = $this->accounts->translation($owner);
            if ($account !== null) {
                return ['means' => MeetingTranscripts::PROVIDER, 'via' => 'driver', 'provider' => $this->accounts->translationDriver()->id(), 'account' => $account];
            }
            $own = $this->accounts->model($owner, false);
            if ($own !== null) {
                return ['means' => MeetingTranscripts::PROVIDER, 'via' => 'model', 'provider' => 'own-model', 'llm' => $own];
            }
        } elseif ($this->accounts->saved($owner, TranscriptAccounts::TRANSLATION)) {
            return ['means' => MeetingTranscripts::PROVIDER, 'via' => 'driver', 'provider' => $this->accounts->translationDriver()->id()];
        } elseif ($this->accounts->saved($owner, 'model')) {
            return ['means' => MeetingTranscripts::PROVIDER, 'via' => 'model', 'provider' => 'own-model'];
        }
        if ($nodeReady) {
            return ['means' => MeetingTranscripts::PROVIDER, 'via' => 'node', 'provider' => mb_substr($node->name(), 0, 40)];
        }

        return null;
    }

    /** The plain sentence for a transcript with no translation means. */
    public static function none(bool $private): string
    {
        return $private
            ? __('No translation is set up on this box. The captions stay in the spoken language. The text of a private room is never sent to an outside service.')
            : __('No translation is set up. The captions stay in the spoken language.');
    }

    /**
     * Translates lines by the picked means.
     *
     * @param  list<string>  $lines
     * @return list<string>|null
     */
    public function lines(array $pick, array $lines, ?string $from, string $to): ?array
    {
        if ($lines === []) {
            return [];
        }
        if ($pick['via'] === 'node') {
            $node = app(TranslationProvider::class);
            $out = [];
            foreach ($lines as $line) {
                $text = $node->translate($line, $to);
                if (! is_string($text) || $text === '') {
                    return null;
                }
                $out[] = $text;
            }

            return $out;
        }
        $seconds = app(TranscriptSizing::class)->jobSeconds();
        $out = $pick['via'] === 'driver'
            ? $this->accounts->translationDriver()->translate($lines, $from, $to, $pick['account'], $seconds)
            : app(CaptionTranslator::class)->translate($lines, $from, $to, [], $pick['llm']);

        return is_array($out) && count($out) === count($lines) ? array_values($out) : null;
    }

    /**
     * Translates one bounded batch of the lines of a transcript that have no text in this language.
     * Returns the lines still left, or null when no means translated the batch.
     */
    public function fill(object $t, string $language, ?int $afterSeq = null): ?int
    {
        $missing = fn () => DB::table('meeting_transcript_segments as s')->where('s.transcript_id', $t->id)
            ->when($afterSeq !== null, fn ($q) => $q->where('s.seq', '>', $afterSeq))
            ->where(fn ($q) => $q->whereNull('s.language')->orWhere('s.language', '!=', $language))
            ->whereNotExists(fn ($q) => $q->from('meeting_transcript_translations as x')->whereColumn('x.segment_id', 's.id')->where('x.language', $language));
        $rows = $missing()->orderBy('s.seq')->limit(self::BATCH)->get(['s.id', 's.text', 's.language']);
        if ($rows->isEmpty()) {
            return 0;
        }
        $pick = $this->pick($t);
        if ($pick === null) {
            return null;
        }
        $from = $rows->pluck('language')->filter()->unique()->count() === 1 ? (string) $rows->pluck('language')->filter()->first() : null;
        $texts = $this->lines($pick, $rows->pluck('text')->map(fn ($x) => (string) $x)->all(), $from, $language);
        if ($texts === null) {
            return null;
        }
        foreach ($rows->values() as $i => $row) {
            DB::table('meeting_transcript_translations')->insertOrIgnore([
                'transcript_id' => $t->id, 'segment_id' => $row->id, 'language' => $language, 'text' => $texts[$i],
                'means' => $pick['means'], 'provider' => $pick['provider'], 'created_at' => now(),
            ]);
        }

        return $missing()->count();
    }
}
