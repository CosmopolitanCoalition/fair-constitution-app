<?php

namespace App\Services\Transcripts;

use App\Domain\Engine\ConstitutionalEngine;
use App\Http\Presenters\CandidacyPanel;
use App\Jobs\Transcripts\TranscribeMeetingChunk;
use App\Jobs\Transcripts\TranslateMeetingTranscript;
use App\Models\User;
use App\Services\Assistant\Voice\Transcriber;
use App\Services\Assistant\Voice\WavFile;
use App\Services\Assistant\Voice\WyomingSpeech;
use App\Services\PublicRecordService;
use App\Services\Rooms\GuestCalls;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Work row W-0967 (operator ruling 2026-12-19): the one owner of the transcript of a meeting, a
 * sitting or a hearing. Every read and write of the meeting_transcript tables is here.
 *
 * A transcript belongs to one live room (GuestCalls::room: a chamber, a court hearing, a board, a
 * committee meeting, a private room).
 *
 *   Who turns it on    the presiding role of the body or the owner of the room (GuestCalls::isHost).
 *   Default            off for a private room. A public body keeps its proceedings in the public
 *                      record, so its transcript is kept while the room is open. An encrypted room
 *                      never has a transcript.
 *   Who turns it off   the owner of a private room, and the presiding person of an organization
 *                      room that is not public: each sets its own rule. The presiding person of a
 *                      public body stops its transcript only when the body gave that power
 *                      (TranscriptPower), and with a written reason. The reason goes on the public
 *                      record of the meeting (work row W-1019, ruling public-transcript-off).
 *   Whose service      each level chooses its own means (ServiceChoices, work row W-1020, ruling
 *                      transcript-outside-service): the community for the rooms of its public
 *                      bodies, a household for the private rooms of its members, a person for the
 *                      own private rooms. The transcript keeps the level and the accounts it used.
 *   Everyone sees it   state() says "on" to every person in the room.
 *   Built-in           the speech-to-text service of this box (the Wyoming whisper service the voice
 *                      loop uses) turns each bounded piece of audio into text, one queue job a piece.
 *   Provider           the outside account the level of the room chose. A private room uses one
 *                      only when its level chose that. With no saved account the built-in service
 *                      is used.
 *   Correction         a new line that names the line it corrects. A line is never edited.
 *   Names              the account whose device sent the sound. With the switch "speaker names" the box tells
 *                      the voices of a shared device apart (MeetingSpeakers, work row W-1119).
 *   Privacy            the transcript of a private room is read only by its members. The owner of
 *                      the room may delete it; the lines are removed.
 *   Civic record       a public body's transcript has an entry in the public record that gives its
 *                      address. A judge of the panel puts the lines of a hearing on the docket of
 *                      the case through the testimony record (F-JDG-017).
 *
 * A refused act throws RuntimeException with one plain sentence.
 */
class MeetingTranscripts
{
    public const ON = 'on';

    public const CLOSED = 'closed';

    public const BUILT_IN = 'built_in';

    public const PROVIDER = 'provider';

    public const CORRECTION = 'correction';

    public const WAITING = 'waiting';

    public const WORKING = 'working';

    public const DONE = 'done';

    public const FAILED = 'failed';

    /** The tries of one piece before it is given up. */
    public const MAX_TRIES = 3;

    /** The caption languages one meeting translates while it runs. */
    public const LIVE_LANGUAGES = 8;

    /** The lines of one page of the transcript page. */
    public const PAGE_LINES = 200;

    /** The lines of one docket filing pass. */
    public const DOCKET_LINES = 300;

    /** The characters of a transcript given to a model for a summary. */
    public const SUMMARY_CHARS = 48000;

    public const TEXT_MAX = 4000;

    /** The public record subject of each kind of public room. */
    private const SUBJECTS = ['legislature' => 'legislatures', 'court' => 'cases', 'board' => 'boards', 'committee' => 'committee_meetings'];

    public function __construct(
        private readonly GuestCalls $calls,
        private readonly TranscriptSizing $sizing,
        private readonly TranscriptAccounts $accounts,
        private readonly TranscriptTranslation $translation,
        private readonly TranscriptPower $power,
        private readonly ServiceChoices $choices,
    ) {}

    // =========================================================================
    // Rooms and people
    // =========================================================================

    /** @return array<string, mixed>|null the facts of the room (GuestCalls::room) */
    public function room(string $kind, string $id): ?array
    {
        return $this->calls->room($kind, $id);
    }

    public function mayTurn(?User $user, array $ref): bool
    {
        return $user !== null && $this->calls->isHost($user, $ref);
    }

    /** A private room: its members. A public body: everyone. */
    public function mayRead(?User $user, array $ref): bool
    {
        if (! $ref['private']) {
            return true;
        }

        return $user !== null && ($this->calls->isHost($user, $ref) || $this->calls->mayInvite($user, $ref));
    }

    /** Whose audio the box takes: a signed-in person who may be in the room. */
    public function maySpeak(?User $user, array $ref): bool
    {
        return $user !== null && $ref['open'] && (! $ref['private'] || $this->calls->mayInvite($user, $ref));
    }

    /** May this person read this transcript? When its room is gone, a private one is read only by the person who turned it on. */
    public function mayReadTranscript(?User $user, object $t): bool
    {
        $ref = $this->room((string) $t->room_kind, (string) $t->room_id);
        if ($ref === null) {
            return ! $t->is_private || ($user !== null && (string) $t->started_by_user_id === (string) $user->getKey());
        }
        $ref['private'] = (bool) $t->is_private || (bool) $ref['private'];
        // W-0504: in a private room with the rule "from joining", a member does not read the transcript of a call that ended before that member joined.
        if ($user !== null && $t->room_kind === 'private' && ($t->closed_at ?? null) !== null) {
            // A node with no table of private rooms has no such room and no rule to ask.
            $space = rescue(fn () => \App\Models\SocialSpace::query()->find((string) $t->room_id), null, false);
            $since = $space !== null ? app(\App\Services\Social\PrivateRoomService::class)->sinceMs($space, $user) : null;
            if ($since !== null && \Illuminate\Support\Carbon::parse($t->closed_at)->getTimestampMs() < $since) {
                return false;
            }
        }

        return $this->mayRead($user, $ref);
    }

    // =========================================================================
    // On and off
    // =========================================================================

    public function find(string $id): ?object
    {
        return DB::table('meeting_transcripts')->where('id', $id)->first();
    }

    private function latest(array $ref): ?object
    {
        // A room has one transcript that is on at most, and it is the current one. A closed row with a
        // written reason stays in the table, so the row that is on is named first.
        return DB::table('meeting_transcripts')->where('room_kind', $ref['kind'])->where('room_id', $ref['id'])
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [self::ON])
            ->orderByDesc('started_at')->orderByDesc('created_at')->orderByDesc('closed_at')->first();
    }

    /** The last transcript of the room, on or closed, or null. For LiveCaptions (work row W-0935), which asks if the room records. */
    public function current(array $ref): ?object
    {
        return $this->latest($ref);
    }

    /** True when the record rule of the body keeps a transcript with no act of a person. */
    public function byRule(array $ref, ?object $latest): bool
    {
        if ($ref['private'] || $ref['encrypted'] || ! $ref['open']) {
            return false;
        }

        // A person who turned it off decided for this meeting. A transcript that ended with its meeting did not.
        return $latest === null || ($latest->status === self::CLOSED && $latest->closed_by_user_id === null);
    }

    /** The transcript that is on in this room, or null. With $make the record rule of a public body makes one. */
    public function active(array $ref, bool $make = false): ?object
    {
        $latest = $this->latest($ref);
        if ($latest !== null && $latest->status === self::ON) {
            return $latest;
        }
        if (! $make || ! $this->byRule($ref, $latest)) {
            return null;
        }

        return Cache::lock('meeting-transcripts:open:'.$ref['kind'].':'.$ref['id'], 10)->block(5, function () use ($ref) {
            $again = $this->latest($ref);

            return $again !== null && $again->status === self::ON ? $again : $this->open($ref, null, null, false, 'auto');
        });
    }

    /**
     * The presiding role or the owner of the room turns the transcript on, or changes its means.
     *
     * @param  array{means?: string, translate?: bool, language?: string}  $with
     */
    public function turnOn(User $by, array $ref, array $with = []): object
    {
        if (! $this->mayTurn($by, $ref)) {
            throw new RuntimeException(__('Only the presiding role of this body or the owner of this room turns the transcript on.'));
        }
        if ($ref['encrypted']) {
            throw new RuntimeException(__('An encrypted room never has a transcript.'));
        }
        if (! $ref['open']) {
            throw new RuntimeException(__('This meeting is closed.'));
        }
        // The level of the room chose the means (ServiceChoices). The person who turns the transcript
        // on may ask for the built-in means in a private room, and never for more than the level chose.
        $choice = $this->choices->forRoom($ref, (string) $by->getKey());
        $asked = $with['means'] ?? null;
        if ($asked === self::PROVIDER && $choice['speech_means'] !== self::PROVIDER) {
            throw new RuntimeException($ref['private']
                ? __('A private room uses an outside service only when its owner chose that. Choose it under Connections first. Until then the box uses its built-in speech to text.')
                : __('The community chooses the speech to text service of its public bodies. This community chose the built-in speech to text of this box.'));
        }
        $means = $ref['private'] && $asked === self::BUILT_IN ? self::BUILT_IN : null;
        $language = self::language((string) ($with['language'] ?? 'auto')) ?? 'auto';
        $translate = (bool) ($with['translate'] ?? false);
        $on = $this->active($ref);
        if ($on !== null) {
            DB::table('meeting_transcripts')->where('id', $on->id)->update([
                'means' => $means ?? $choice['speech_means'], 'translate' => $translate, 'spoken_language' => $language,
                'started_by_user_id' => (string) $by->getKey(), 'updated_at' => now(),
            ] + self::used($choice));

            return $this->find((string) $on->id);
        }

        return $this->open($ref, $by, $means, $translate, $language);
    }

    /**
     * The level and the accounts a transcript uses, as its row keeps them.
     *
     * @param  array<string, mixed>  $choice  ServiceChoices::forRoom
     * @return array<string, mixed>
     */
    private static function used(array $choice): array
    {
        return [
            'service_level' => $choice['level'], 'service_owner_id' => $choice['owner_id'],
            'speech_account_user_id' => $choice['speech_account_user_id'], 'translation_means' => $choice['translation_means'],
            'translation_account_user_id' => $choice['translation_account_user_id'], 'outside_allowed' => $choice['outside_allowed'],
        ];
    }

    /** With $means null the level of the room decides the means. */
    private function open(array $ref, ?User $by, ?string $means, bool $translate, string $language): object
    {
        $choice = $this->choices->forRoom($ref, $by === null ? null : (string) $by->getKey());
        $means ??= $choice['speech_means'];
        // An earlier row of this room that holds no line and has no public record entry (a decision to keep none) is replaced.
        // A stop with a written reason stays: the reason is part of the record.
        DB::table('meeting_transcripts')->where('room_kind', $ref['kind'])->where('room_id', $ref['id'])->where('status', self::CLOSED)->whereNull('public_record_id')->whereNull('off_reason')
            ->whereNotExists(fn ($q) => $q->from('meeting_transcript_segments as s')->whereColumn('s.transcript_id', 'meeting_transcripts.id'))
            ->whereNotExists(fn ($q) => $q->from('meeting_transcript_chunks as c')->whereColumn('c.transcript_id', 'meeting_transcripts.id'))->delete();
        $id = (string) Str::uuid();
        $recordId = null;
        if (! $ref['private'] && isset(self::SUBJECTS[$ref['kind']])) {
            // The public record entry of the body gives the address of the transcript.
            $record = app(PublicRecordService::class)->publish(
                kind: 'minutes',
                title: 'Transcript: '.$ref['title'],
                body: 'A transcript of this meeting is kept. It is made by speech to text and may hold errors. Corrections are marked. Read it at /transcripts/'.$id,
                attrs: [
                    'actor_user_id' => $by === null ? null : (string) $by->getKey(),
                    'jurisdiction_id' => $ref['jurisdiction_id'],
                    'subject_type' => self::SUBJECTS[$ref['kind']],
                    'subject_id' => $ref['id'],
                ],
            );
            $recordId = $record->id === null ? null : (string) $record->id;
        }
        DB::table('meeting_transcripts')->insert([
            'id' => $id, 'room_kind' => $ref['kind'], 'room_id' => $ref['id'], 'title' => mb_substr((string) $ref['title'], 0, 255),
            'is_private' => (bool) $ref['private'], 'jurisdiction_id' => $ref['jurisdiction_id'], 'status' => self::ON, 'means' => $means,
            'translate' => $translate, 'spoken_language' => $language, 'started_by_user_id' => $by === null ? null : (string) $by->getKey(),
            'started_at' => now(), 'public_record_id' => $recordId, 'created_at' => now(), 'updated_at' => now(),
        ] + self::used($choice));

        return $this->find($id);
    }

    /** The longest written reason of a stop. */
    public const REASON_MAX = 2000;

    /** True when this person may stop the transcript of this room now. A public body: only with the power the body gave. */
    public function mayTurnOff(?User $user, array $ref): bool
    {
        return $this->mayTurn($user, $ref) && ($ref['private'] || $this->power->given($ref));
    }

    /**
     * The owner of a private room, or the presiding person of an organization room that is not
     * public, turns the transcript off. The presiding person of a public body stops its transcript
     * only when the body gave that power, and with a written reason. The reason is kept on the
     * transcript and goes on the public record of the meeting. The lines stay.
     */
    public function turnOff(User $by, array $ref, ?string $reason = null): void
    {
        if (! $this->mayTurn($by, $ref)) {
            throw new RuntimeException(__('Only the presiding role of this body or the owner of this room turns the transcript off.'));
        }
        $reason = trim(mb_substr((string) $reason, 0, self::REASON_MAX));
        if (! $ref['private']) {
            if (! $this->power->given($ref)) {
                throw new RuntimeException(__('The transcript of a public body is part of its record. The presiding person stops it only when the body gave that power by its own decision. This body gave no such power.'));
            }
            if ($reason === '') {
                throw new RuntimeException(__('Write the reason. The reason goes on the public record of the meeting.'));
            }
        }
        $stop = ['status' => self::CLOSED, 'closed_by_user_id' => (string) $by->getKey(), 'closed_at' => now(), 'off_reason' => $reason === '' ? null : $reason, 'updated_at' => now()];
        DB::transaction(function () use ($by, $ref, $reason, $stop) {
            $on = $this->active($ref);
            if ($on !== null) {
                DB::table('meeting_transcripts')->where('id', $on->id)->update($stop);
                MeetingSpeakers::forget((string) $on->id);
            } elseif ($this->byRule($ref, $this->latest($ref))) {
                // No transcript began yet. The decision is kept, so the record rule does not begin one.
                DB::table('meeting_transcripts')->insert([
                    'id' => (string) Str::uuid(), 'room_kind' => $ref['kind'], 'room_id' => $ref['id'], 'title' => mb_substr((string) $ref['title'], 0, 255),
                    'is_private' => false, 'jurisdiction_id' => $ref['jurisdiction_id'], 'means' => self::BUILT_IN,
                    'translate' => false, 'spoken_language' => 'auto', 'started_by_user_id' => (string) $by->getKey(), 'started_at' => now(), 'created_at' => now(),
                ] + $stop);
            } else {
                return;
            }
            if (! $ref['private'] && isset(self::SUBJECTS[$ref['kind']])) {
                // The reason is on the public record of the meeting.
                app(PublicRecordService::class)->publish(
                    kind: 'minutes',
                    title: 'Transcript stopped: '.$ref['title'],
                    body: 'The presiding person stopped the transcript of this meeting. The body gave that power by its own decision. The reason: '.$reason,
                    attrs: [
                        'actor_user_id' => (string) $by->getKey(),
                        'jurisdiction_id' => $ref['jurisdiction_id'],
                        'subject_type' => self::SUBJECTS[$ref['kind']],
                        'subject_id' => $ref['id'],
                    ],
                );
            }
        });
    }

    /** Closes the transcripts whose room is closed or gone. A bounded batch; the scheduler calls it each minute. */
    public function closeEnded(int $limit = 50): int
    {
        $closed = 0;
        foreach (DB::table('meeting_transcripts')->where('status', self::ON)->orderBy('updated_at')->limit($limit)->get() as $t) {
            $ref = $this->room((string) $t->room_kind, (string) $t->room_id);
            if ($ref === null || ! $ref['open']) {
                DB::table('meeting_transcripts')->where('id', $t->id)->where('status', self::ON)->update(['status' => self::CLOSED, 'closed_at' => now(), 'updated_at' => now()]);
                MeetingSpeakers::forget((string) $t->id);
                $closed++;
            } else {
                // Checked: it goes to the end of the line, so every open transcript gets its turn.
                DB::table('meeting_transcripts')->where('id', $t->id)->update(['updated_at' => now()]);
            }
        }

        return $closed;
    }

    // =========================================================================
    // What a person in the room sees
    // =========================================================================

    /** @return array<string, mixed> */
    public function state(?User $user, array $ref): array
    {
        $latest = $this->latest($ref);
        $on = $latest !== null && $latest->status === self::ON ? $latest : null;
        $byRule = $on === null && $this->byRule($ref, $latest);
        $read = $this->mayRead($user, $ref);
        $turn = $this->mayTurn($user, $ref);
        $uid = $user === null ? null : (string) $user->getKey();
        $waiting = DB::table('meeting_transcript_chunks')->whereIn('status', [self::WAITING, self::WORKING])->count();
        $behind = $waiting >= $this->sizing->backlogLimit();
        $notes = [];
        $off = $this->mayTurnOff($user, $ref);
        // The level whose service this room uses. For a private room it is read for the person who may turn the transcript on.
        $choice = $this->choices->forRoom($ref, $turn ? $uid : null);
        $outside = (bool) ($on?->outside_allowed ?? false);
        if ($ref['encrypted']) {
            $notes[] = __('An encrypted room never has a transcript.');
        } elseif ($ref['private']) {
            $notes[] = $outside
                ? __('The transcript of a private room is read only by its members. The owner of the room may delete it. The owner chose an outside service for this room: its audio and its text go to that service.')
                : __('The transcript of a private room is read only by its members. The owner of the room may delete it. The audio is never sent to an outside service.');
        } else {
            $notes[] = __('This is a public body. Its transcript is part of its public record. Anyone may read it.');
            if ($turn && ! $off) {
                $notes[] = __('The presiding person stops the transcript of a public body only when the body gave that power by its own decision. This body gave no such power.');
            }
        }
        if ($on === null && $latest !== null && $latest->closed_by_user_id !== null && ($latest->off_reason ?? null) !== null && ! $ref['private']) {
            $notes[] = __('The presiding person stopped the transcript. The reason: :reason', ['reason' => (string) $latest->off_reason]);
        }
        if (($on !== null || $byRule) && $this->sizing->small()) {
            $notes[] = __('This box is small. Speech to text runs slowly here, and the lines appear late.');
        }
        if ($behind) {
            $notes[] = __('This box is behind. It takes no new audio until the waiting audio is turned into text. Nothing that waits is lost.');
        } elseif ($waiting > 2 * $this->sizing->lanes()) {
            $notes[] = __('The box is working through the audio that waits. The lines appear late.');
        }
        $pick = $on !== null && $on->translate ? $this->translation->pick($on, false) : null;
        if ($on !== null && $on->translate && $pick === null) {
            $notes[] = TranscriptTranslation::none((bool) $on->is_private);
        }

        return [
            'kind' => $ref['kind'], 'id' => $ref['id'], 'private' => (bool) $ref['private'], 'encrypted' => (bool) $ref['encrypted'], 'open' => (bool) $ref['open'],
            // Everyone in the room sees that a transcript is kept.
            'on' => $on !== null || $byRule,
            'by_rule' => $byRule,
            'can_read' => $read,
            'can_turn' => $turn && ! $ref['encrypted'],
            // A public body: only with the power the body gave, and with a written reason.
            'can_turn_off' => $off && ! $ref['encrypted'],
            'off_needs_reason' => ! $ref['private'],
            // The level whose service this room uses: community, household or person.
            'service_level' => $on?->service_level ?? $choice['level'],
            'can_use_provider' => $turn && $choice['speech_means'] === self::PROVIDER,
            // The device of a person who may speak sends its own microphone audio while the transcript is on.
            'send_audio' => ($on !== null || $byRule) && ! $behind && $this->maySpeak($user, $ref),
            'means' => $on?->means ?? $choice['speech_means'],
            'translate' => (bool) ($on?->translate ?? false),
            'translation_means' => $pick['means'] ?? null,
            'spoken_language' => $on?->spoken_language ?? 'auto',
            'chunk_seconds' => $this->sizing->chunkSeconds(),
            'waiting' => $waiting,
            'transcript' => $read && $on !== null ? ['id' => (string) $on->id, 'page' => '/transcripts/'.$on->id] : null,
            'past' => $read ? $this->past($ref) : [],
            'accounts' => $turn ? [
                'speech' => $this->accounts->saved($uid, TranscriptAccounts::SPEECH),
                'translation' => $this->accounts->saved($uid, TranscriptAccounts::TRANSLATION) || $this->accounts->saved($uid, 'local_model') || $this->accounts->saved($uid, 'model'),
                'page' => '/connections#cns-services',
            ] : null,
            'caption_language' => $this->captionLanguage($uid),
            'notes' => $notes,
        ];
    }

    /** @return list<array{id: string, page: string, started_at: string}> the last closed transcripts of the room that hold lines */
    private function past(array $ref): array
    {
        return DB::table('meeting_transcripts as t')->where('room_kind', $ref['kind'])->where('room_id', $ref['id'])->where('status', self::CLOSED)
            ->whereExists(fn ($q) => $q->from('meeting_transcript_segments as s')->whereColumn('s.transcript_id', 't.id'))
            ->orderByDesc('started_at')->limit(5)->get(['id', 'started_at'])
            ->map(fn ($t) => ['id' => (string) $t->id, 'page' => '/transcripts/'.$t->id, 'started_at' => self::iso($t->started_at)])->all();
    }

    // =========================================================================
    // The caption language of a person
    // =========================================================================

    /** A code of the language registry (config/locales.php), or null. "auto" is the spoken language. */
    public static function language(string $code): ?string
    {
        return $code === 'auto' || array_key_exists($code, (array) config('locales.locales', [])) ? $code : null;
    }

    public function captionLanguage(?string $userId): string
    {
        if ($userId === null) {
            return 'auto';
        }

        return (string) (DB::table('meeting_caption_choices')->where('user_id', $userId)->value('language') ?? 'auto');
    }

    public function setCaptionLanguage(string $userId, string $code): string
    {
        $code = self::language($code);
        if ($code === null) {
            throw new RuntimeException(__('This language is not in the list of this box.'));
        }
        DB::table('meeting_caption_choices')->updateOrInsert(['user_id' => $userId], ['language' => $code, 'updated_at' => now()]);

        return $code;
    }

    // =========================================================================
    // Audio in: one bounded piece, one queue job
    // =========================================================================

    /**
     * Takes one piece of a person's microphone audio (a WAV file) and queues it for speech to text.
     *
     * @return array{accepted: bool, reason?: string}
     */
    public function accept(User $by, array $ref, string $wav): array
    {
        if (! $this->maySpeak($by, $ref)) {
            throw new RuntimeException(__('You cannot send audio to this room.'));
        }
        $t = $this->active($ref, true);
        if ($t === null) {
            throw new RuntimeException(__('No transcript is kept in this room.'));
        }
        if (strlen($wav) > $this->sizing->chunkBytes()) {
            throw new RuntimeException(__('This piece of audio is too long.'));
        }
        if (DB::table('meeting_transcript_chunks')->whereIn('status', [self::WAITING, self::WORKING])->count() >= $this->sizing->backlogLimit()) {
            return ['accepted' => false, 'reason' => __('This box is behind. It takes no new audio until the waiting audio is turned into text. Nothing that waits is lost.')];
        }
        $id = (string) Str::uuid();
        $path = 'meeting-transcripts/'.$t->id.'/'.$id.'.wav';
        $disk = Storage::disk('local');
        $disk->put($path, $wav);
        try {
            $audio = WavFile::read($disk->path($path));
        } catch (\Throwable) {
            $disk->delete($path);
            throw new RuntimeException(__('The audio is not a plain WAV file.'));
        }
        $seconds = strlen($audio['pcm']) / max(1, $audio['rate'] * $audio['width'] * $audio['channels']);
        if ($seconds < 0.3) {
            $disk->delete($path);

            return ['accepted' => false, 'reason' => __('The piece holds no speech.')];
        }
        $uid = (string) $by->getKey();
        $name = CandidacyPanel::displayNames([$uid])[$uid] ?? null;
        DB::table('meeting_transcript_chunks')->insert([
            'id' => $id, 'transcript_id' => $t->id, 'speaker_user_id' => $uid, 'speaker_name' => $name === null ? null : mb_substr((string) $name, 0, 120),
            'starts_at' => now()->subMilliseconds((int) round($seconds * 1000)), 'ends_at' => now(), 'path' => $path, 'bytes' => strlen($wav),
            'status' => self::WAITING, 'attempts' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        TranscribeMeetingChunk::dispatch($id);

        return ['accepted' => true];
    }

    /**
     * Turns one waiting piece into a line. The queue job calls it. Returns the status of the piece.
     * A failure of the speech service throws; the job tries again later, and the audio is kept until then.
     */
    public function transcribe(string $chunkId): string
    {
        $chunk = DB::table('meeting_transcript_chunks')->where('id', $chunkId)->first();
        if ($chunk === null || in_array($chunk->status, [self::DONE, self::FAILED], true)) {
            return $chunk?->status ?? self::DONE;
        }
        $t = $this->find((string) $chunk->transcript_id);
        $disk = Storage::disk('local');
        if ($t === null || ! $disk->exists($chunk->path)) {
            // The transcript was deleted, or the audio is gone: nothing is left to do.
            $disk->delete($chunk->path);
            DB::table('meeting_transcript_chunks')->where('id', $chunkId)->delete();

            return self::DONE;
        }
        DB::table('meeting_transcript_chunks')->where('id', $chunkId)->update(['status' => self::WORKING, 'attempts' => $chunk->attempts + 1, 'updated_at' => now()]);
        try {
            $lines = $this->linesOf($t, $chunk);
        } catch (\Throwable $e) {
            $last = $chunk->attempts + 1 >= self::MAX_TRIES;
            DB::table('meeting_transcript_chunks')->where('id', $chunkId)->update([
                'status' => $last ? self::FAILED : self::WAITING, 'note' => mb_substr($e->getMessage(), 0, 255), 'updated_at' => now(),
            ]);
            if ($last) {
                $disk->delete($chunk->path);

                return self::FAILED;
            }
            throw $e;
        }
        $made = false;
        $write = function () use ($chunkId, $t, $lines, &$made) {
            DB::transaction(function () use ($chunkId, $t, $lines, &$made) {
                foreach ($lines as $line) {
                    // Two devices that hear one sentence make one line.
                    $line['text'] = isset($line['heard_from_user_id']) ? app(MeetingSpeakers::class)->once($t, $line) : $line['text'];
                    if ($line['text'] !== '') {
                        DB::table('meeting_transcript_segments')->insert(['id' => (string) Str::uuid(), 'transcript_id' => $t->id, 'created_at' => now()] + $line);
                        $made = true;
                    }
                }
                DB::table('meeting_transcript_chunks')->where('id', $chunkId)->update(['status' => self::DONE, 'note' => null, 'updated_at' => now()]);
            });
        };
        isset($lines[0]['heard_from_user_id']) ? MeetingSpeakers::echoLock($t)->block(20, $write) : $write();
        $disk->delete($chunk->path);
        if ($made && $t->translate) {
            foreach (self::languages($t) as $code) {
                TranslateMeetingTranscript::dispatch((string) $t->id, $code);
            }
        }

        return self::DONE;
    }

    /**
     * The lines of one piece. One line for the whole piece; with the speaker names on, one line for each part that
     * one voice says (MeetingSpeakers). A piece with no words gives none.
     *
     * @return list<array<string, mixed>> the columns of each line
     */
    private function linesOf(object $t, object $chunk): array
    {
        $disk = Storage::disk('local');
        $file = $disk->path($chunk->path);
        $whole = ['speaker_user_id' => $chunk->speaker_user_id, 'speaker_name' => $chunk->speaker_name, 'starts_at' => $chunk->starts_at, 'ends_at' => $chunk->ends_at];
        $parts = (bool) ($t->speaker_names ?? false) ? app(MeetingSpeakers::class)->parts($t, $chunk, $file, $this->sizing->jobSeconds()) : null;
        $pieces = [];
        if ($parts === null) {
            $pieces[] = [$file, $whole];
        } elseif (count($parts) === 1) {
            $pieces[] = [$file, $parts[0]['line'] + $whole];
        } else {
            $audio = WavFile::read($file);
            $second = $audio['rate'] * $audio['width'] * $audio['channels'];
            $sample = $audio['width'] * $audio['channels'];
            $start = Carbon::parse($chunk->starts_at);
            foreach ($parts as $i => $p) {
                // A little sound on both sides, so the first and the last letter are heard.
                $from = intdiv((int) (max(0.0, $p['start'] - 0.1) * $second), $sample) * $sample;
                $to = intdiv((int) (($p['end'] + 0.1) * $second), $sample) * $sample;
                $path = $chunk->path.'.'.$i;
                $disk->put($path, WavFile::bytes(substr($audio['pcm'], $from, $to - $from), $audio['rate'], $audio['width'], $audio['channels']));
                $pieces[] = [$disk->path($path), $p['line'] + [
                    'starts_at' => $start->copy()->addMilliseconds((int) ($p['start'] * 1000)), 'ends_at' => $start->copy()->addMilliseconds((int) ($p['end'] * 1000)),
                ], $path];
            }
        }
        $lines = [];
        try {
            foreach ($pieces as [$path, $line]) {
                [$text, $language, $source, $provider] = $this->hear($t, $path);
                $text = trim(mb_substr($text, 0, self::TEXT_MAX));
                if ($text !== '') {
                    $lines[] = $line + ['language' => $language, 'text' => $text, 'source' => $source, 'provider' => $provider];
                }
            }
        } finally {
            $disk->delete(array_values(array_filter(array_map(fn (array $p) => $p[2] ?? null, $pieces))));
        }

        return $lines;
    }

    /**
     * The text of one WAV file by the means of the transcript.
     *
     * @return array{0: string, 1: ?string, 2: string, 3: ?string} text, language, source, provider
     */
    private function hear(object $t, string $file): array
    {
        $spoken = $t->spoken_language === 'auto' ? null : explode('-', (string) $t->spoken_language)[0];
        if ($t->means === self::PROVIDER && (! $t->is_private || (bool) ($t->outside_allowed ?? false))) {
            // The account the level of the room chose. A transcript from before the levels uses the account of
            // the person who turned it on. Never without a credential its owner entered: with none the built-in service is used.
            $owner = ($t->service_level ?? null) === null ? $t->started_by_user_id : ($t->speech_account_user_id ?? null);
            $account = $this->accounts->speech($owner === null ? null : (string) $owner);
            if ($account !== null) {
                $driver = $this->accounts->speechDriver();
                $out = $driver->transcribe((string) file_get_contents($file), $spoken, $account, $this->sizing->jobSeconds());
                if ($out === null) {
                    throw new RuntimeException(__('The speech to text account did not answer.'));
                }

                return [$out['text'], $spoken ?? $out['language'], self::PROVIDER, $driver->id()];
            }
        }
        $audio = WavFile::read($file);
        $stt = app()->bound(Transcriber::class) ? app(Transcriber::class) : new WyomingSpeech;
        // The built-in service reads its language from the voice settings. A meeting may name its own.
        $before = config('assistant.voice.language');
        if ($spoken !== null) {
            config(['assistant.voice.language' => $spoken]);
        }
        // Lane reader-language: the language of the meeting wins over the language of the process that reads the audio.
        $named = config('assistant.voice.named_language');
        config(['assistant.voice.named_language' => $spoken ?? (string) ($before ?: 'en')]);
        try {
            $text = $stt->transcribe($audio['pcm'], $audio['rate'], $audio['width'], $audio['channels']);
        } finally {
            config(['assistant.voice.language' => $before, 'assistant.voice.named_language' => $named]);
        }

        return [$text, $spoken ?? (string) ($before ?: 'en'), self::BUILT_IN, mb_substr($stt->name(), 0, 40)];
    }

    /**
     * Queues again the pieces that wait with no job (a queue that lost them). A bounded batch,
     * longest wait first. Returns the pieces queued.
     */
    public function requeue(): int
    {
        $rows = DB::table('meeting_transcript_chunks')->whereIn('status', [self::WAITING, self::WORKING])
            ->where('updated_at', '<', now()->subSeconds($this->sizing->jobSeconds() + 120))
            ->orderBy('created_at')->limit(4 * $this->sizing->lanes())->get(['id']);
        foreach ($rows as $row) {
            DB::table('meeting_transcript_chunks')->where('id', $row->id)->update(['status' => self::WAITING, 'updated_at' => now()]);
            TranscribeMeetingChunk::dispatch((string) $row->id);
        }

        return $rows->count();
    }

    // =========================================================================
    // Lines out: captions, the page, the download
    // =========================================================================

    /** @return list<string> the caption languages people picked in this meeting */
    public static function languages(object $t): array
    {
        $list = json_decode((string) ($t->caption_languages ?? '[]'), true);

        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    /** Notes that a person reads captions in this language, so the lines are translated into it. */
    private function wants(object $t, string $language): void
    {
        $list = self::languages($t);
        if (in_array($language, $list, true) || count($list) >= self::LIVE_LANGUAGES) {
            return;
        }
        $list[] = $language;
        DB::table('meeting_transcripts')->where('id', $t->id)->update(['caption_languages' => json_encode($list)]);
        TranslateMeetingTranscript::dispatch((string) $t->id, $language);
    }

    /** The plain note for a reader who picked a caption language that this transcript does not give, or null. */
    private function captionNote(object $t, string $language): ?string
    {
        if ($language === 'auto') {
            return null;
        }
        if (! $t->translate) {
            return __('Translation is off for this meeting. The captions are in the spoken language.');
        }
        if ($this->translation->pick($t, false) === null) {
            return TranscriptTranslation::none((bool) $t->is_private);
        }
        $this->wants($t, $language);

        return null;
    }

    /**
     * The lines after a place, for live captions. A correction comes as its own row and names the line it corrects.
     *
     * @return array{lines: list<array<string, mixed>>, last: int, note: ?string}
     */
    public function captions(object $t, int $after, string $language, int $limit = 60): array
    {
        $language = self::language($language) ?? 'auto';
        $note = $this->captionNote($t, $language);
        $query = DB::table('meeting_transcript_segments')->where('transcript_id', $t->id);
        if ($after <= 0) {
            // A person who just came in gets the last lines only.
            $after = max(0, (int) (clone $query)->max('seq') - 12);
        }
        $rows = $query->where('seq', '>', $after)->orderBy('seq')->limit(max(1, min(200, $limit)))->get();

        return ['lines' => $this->present($rows->all(), $language), 'last' => (int) ($rows->last()->seq ?? $after), 'note' => $note];
    }

    /**
     * @param  list<object>  $rows
     * @return list<array<string, mixed>>
     */
    private function present(array $rows, string $language): array
    {
        $texts = [];
        if ($language !== 'auto' && $rows !== []) {
            $texts = DB::table('meeting_transcript_translations')->where('language', $language)
                ->whereIn('segment_id', array_map(fn ($r) => $r->id, $rows))->pluck('text', 'segment_id')->all();
        }

        return array_map(fn ($r) => [
            'seq' => (int) $r->seq, 'id' => (string) $r->id,
            'speaker' => MeetingSpeakers::who($r), 'speaker_id' => $r->speaker_user_id,
            // The box matched the voice with a print the person agreed to. Such a name may be wrong, so the page says it.
            'by_voice' => ($r->speaker_by ?? null) === MeetingSpeakers::PRINT,
            'starts_at' => self::iso($r->starts_at), 'ends_at' => self::iso($r->ends_at),
            'language' => $r->language, 'text' => (string) ($texts[$r->id] ?? $r->text), 'original' => (string) $r->text,
            'translated' => isset($texts[$r->id]), 'source' => (string) $r->source,
            'corrects' => $r->corrects_segment_id, 'corrected_by_id' => $r->corrected_by_user_id, 'made_at' => self::iso($r->created_at),
        ], $rows);
    }

    /**
     * One page of the transcript: the lines in the order they were spoken, each with its corrections (the last one is
     * in force). The speech service finishes a short piece before a long one, so the order of arrival (seq) is not the
     * order of the words. The place of a page is the seq of its last line.
     *
     * @return array{lines: list<array<string, mixed>>, next: ?int, total: int, note: ?string}
     */
    public function page(object $t, ?string $search, int $after, string $language): array
    {
        $language = self::language($language) ?? 'auto';
        $note = $this->captionNote($t, $language);
        $base = DB::table('meeting_transcript_segments')->where('transcript_id', $t->id)->whereNull('corrects_segment_id');
        $search = trim((string) $search);
        if ($search !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower(mb_substr($search, 0, 100))).'%';
            $base->where(fn ($q) => $q->whereRaw('lower(text) like ?', [$like])->orWhereRaw('lower(speaker_name) like ?', [$like])
                ->orWhereIn('id', fn ($c) => $c->from('meeting_transcript_segments')->where('transcript_id', $t->id)->whereNotNull('corrects_segment_id')
                    ->whereRaw('lower(text) like ?', [$like])->select('corrects_segment_id')));
        }
        $total = (clone $base)->count();
        $last = $after > 0 ? DB::table('meeting_transcript_segments')->where('transcript_id', $t->id)->where('seq', $after)->value('starts_at') : null;
        if ($last !== null) {
            $base->where(fn ($q) => $q->where('starts_at', '>', $last)->orWhere(fn ($e) => $e->where('starts_at', $last)->where('seq', '>', $after)));
        }
        $rows = $base->orderBy('starts_at')->orderBy('seq')->limit(self::PAGE_LINES + 1)->get()->all();
        $more = count($rows) > self::PAGE_LINES;
        $rows = array_slice($rows, 0, self::PAGE_LINES);
        $lines = $this->present($rows, $language);
        $fixes = [];
        if ($rows !== []) {
            $fixRows = DB::table('meeting_transcript_segments')->where('transcript_id', $t->id)
                ->whereIn('corrects_segment_id', array_map(fn ($r) => $r->id, $rows))->orderBy('seq')->get()->all();
            $names = CandidacyPanel::displayNames(array_values(array_filter(array_map(fn ($r) => $r->corrected_by_user_id, $fixRows))));
            foreach ($this->present($fixRows, $language) as $fix) {
                $fixes[$fix['corrects']][] = $fix + ['by' => $names[(string) $fix['corrected_by_id']] ?? null];
            }
        }
        foreach ($lines as &$line) {
            $line['corrections'] = $fixes[$line['id']] ?? [];
        }
        unset($line);

        return ['lines' => $lines, 'next' => $more ? (int) end($rows)->seq : null, 'total' => $total, 'note' => $note];
    }

    /**
     * The whole transcript as text or as WebVTT captions, written in bounded pieces.
     *
     * @param  callable(string): void  $write
     */
    public function download(object $t, string $format, callable $write): void
    {
        $vtt = $format === 'vtt';
        $write($vtt ? "WEBVTT\n\n" : $t->title."\n".self::iso($t->started_at)."\n".__('Made by speech to text. It may hold errors. Corrections are marked.')."\n\n");
        $start = Carbon::parse($t->started_at)->getTimestamp();
        $after = 0;
        do {
            $page = $this->page($t, null, $after, 'auto');
            foreach ($page['lines'] as $line) {
                $fix = $line['corrections'] === [] ? null : end($line['corrections']);
                $text = $fix === null ? $line['original'] : $fix['original'].' ['.__('corrected').']';
                $who = $line['speaker'] ?? __('Person speaking not known');
                $a = max(0, Carbon::parse($line['starts_at'])->getTimestamp() - $start);
                $b = max($a + 1, Carbon::parse($line['ends_at'])->getTimestamp() - $start);
                $write($vtt
                    ? self::clock($a).'.000 --> '.self::clock($b).".000\n<v ".str_replace(['<', '>'], '', $who).'>'.str_replace('-->', '->', $text)."\n\n"
                    : '['.self::clock($a).'] '.$who.': '.$text."\n");
            }
            $after = $page['next'];
        } while ($after !== null);
    }

    /** The text of the transcript for a model, cut to a bound. */
    public function text(object $t, int $chars = self::SUMMARY_CHARS): string
    {
        $out = '';
        $this->download($t, 'txt', function (string $piece) use (&$out, $chars) {
            if (mb_strlen($out) < $chars) {
                $out .= $piece;
            }
        });

        return mb_substr($out, 0, $chars);
    }

    // =========================================================================
    // Corrections, deletion, the docket, the summary
    // =========================================================================

    /** The speaker of a line, the presiding role or the owner of the room corrects it. The first line stays. */
    public function correct(User $by, object $t, string $segmentId, string $text): string
    {
        $line = DB::table('meeting_transcript_segments')->where('transcript_id', $t->id)->where('id', $segmentId)->first();
        if ($line === null) {
            throw new RuntimeException(__('This line is not in the transcript.'));
        }
        if ($line->corrects_segment_id !== null) {
            $line = DB::table('meeting_transcript_segments')->where('transcript_id', $t->id)->where('id', $line->corrects_segment_id)->first() ?? $line;
        }
        $ref = $this->room((string) $t->room_kind, (string) $t->room_id);
        $own = $line->speaker_user_id !== null && (string) $line->speaker_user_id === (string) $by->getKey();
        if (! $own && ! ($ref !== null && $this->mayTurn($by, $ref))) {
            throw new RuntimeException(__('Only the speaker of a line, the presiding role or the owner of the room corrects it.'));
        }
        $text = trim(mb_substr($text, 0, self::TEXT_MAX));
        if ($text === '') {
            throw new RuntimeException(__('Type the corrected line.'));
        }
        $id = (string) Str::uuid();
        DB::table('meeting_transcript_segments')->insert([
            'id' => $id, 'transcript_id' => $t->id, 'speaker_user_id' => $line->speaker_user_id, 'speaker_name' => $line->speaker_name,
            'starts_at' => $line->starts_at, 'ends_at' => $line->ends_at, 'language' => $line->language, 'text' => $text,
            'source' => self::CORRECTION, 'corrects_segment_id' => $line->id, 'corrected_by_user_id' => (string) $by->getKey(), 'created_at' => now(),
        ] + (($line->speaker_no ?? null) === null ? [] : ['speaker_no' => $line->speaker_no, 'speaker_by' => $line->speaker_by]));
        if ($t->translate) {
            foreach (self::languages($t) as $code) {
                TranslateMeetingTranscript::dispatch((string) $t->id, $code);
            }
        }

        return $id;
    }

    /** The lines this person may correct: every line for the presiding role or the owner, else the person's own lines. */
    public function mayCorrectAll(?User $by, object $t): bool
    {
        $ref = $this->room((string) $t->room_kind, (string) $t->room_id);

        return $ref !== null && $this->mayTurn($by, $ref);
    }

    /** The owner of its private room; when the room is gone, the person who turned the transcript on. */
    public function mayDelete(?User $by, object $t): bool
    {
        if ($by === null || ! $t->is_private) {
            return false;
        }
        $ref = $this->room((string) $t->room_kind, (string) $t->room_id);

        return $ref !== null ? $this->calls->isHost($by, $ref) : (string) $t->started_by_user_id === (string) $by->getKey();
    }

    /** The owner of a private room deletes its transcript. The lines, their translations and the waiting audio are removed. */
    public function delete(User $by, object $t): void
    {
        if (! $t->is_private) {
            throw new RuntimeException(__('The transcript of a public body is part of its public record. It is not deleted.'));
        }
        if (! $this->mayDelete($by, $t)) {
            throw new RuntimeException(__('Only the owner of the room deletes its transcript.'));
        }
        DB::transaction(function () use ($t) {
            DB::table('meeting_transcript_translations')->where('transcript_id', $t->id)->delete();
            DB::table('meeting_transcript_segments')->where('transcript_id', $t->id)->delete();
            DB::table('meeting_transcript_chunks')->where('transcript_id', $t->id)->delete();
            DB::table('meeting_transcripts')->where('id', $t->id)->delete();
        });
        Storage::disk('local')->deleteDirectory('meeting-transcripts/'.$t->id);
        MeetingSpeakers::forget((string) $t->id);
    }

    /**
     * A judge of the panel puts the lines of a hearing on the docket of the case. Each speaker's
     * lines are one testimony record (F-JDG-017, CaseFiling::KIND_TESTIMONY). The engine decides who
     * may file; nothing here changes that. Lines already on the docket are not filed again. One call
     * files a bounded count of lines; the page offers the act again while lines are left.
     *
     * @return int the docket entries made
     */
    public function toDocket(User $judge, object $t): int
    {
        if ($t->room_kind !== 'court') {
            throw new RuntimeException(__('Only the transcript of a court hearing goes on a docket.'));
        }
        $page = DB::table('meeting_transcript_segments')->where('transcript_id', $t->id)->whereNull('corrects_segment_id')
            ->where('seq', '>', (int) ($t->docket_through_seq ?? 0))->orderBy('seq')->limit(self::DOCKET_LINES)->get();
        if ($page->isEmpty()) {
            throw new RuntimeException(__('Every line of this transcript is on the docket already.'));
        }
        $fixes = DB::table('meeting_transcript_segments')->where('transcript_id', $t->id)->whereIn('corrects_segment_id', $page->pluck('id')->all())
            ->orderBy('seq')->get()->keyBy('corrects_segment_id');
        $bySpeaker = [];
        foreach ($page as $line) {
            $fix = $fixes->get($line->id);
            $bySpeaker[(string) ($line->speaker_name ?? (($line->speaker_no ?? null) === null ? 'Person speaking not known' : 'Speaker '.$line->speaker_no))][] = '['.substr(self::iso($line->starts_at), 11, 8).'] '.($fix === null ? $line->text : $fix->text.' [corrected]');
        }
        $engine = app(ConstitutionalEngine::class);
        $made = 0;
        DB::transaction(function () use ($engine, $judge, $t, $bySpeaker, $page, &$made) {
            foreach ($bySpeaker as $who => $lines) {
                $engine->file('F-JDG-017', $judge, [
                    'case_id' => (string) $t->room_id,
                    'witness_name' => (string) $who,
                    'body' => __('From the transcript of the hearing, made by speech to text. It may hold errors. Corrections are marked.')."\n".implode("\n", $lines),
                ]);
                $made++;
            }
            DB::table('meeting_transcripts')->where('id', $t->id)->update(['docket_through_seq' => (int) $page->last()->seq, 'updated_at' => now()]);
        });

        return $made;
    }

    /** The lines of a hearing transcript that are not on the docket yet. */
    public function docketLeft(object $t): int
    {
        return $t->room_kind !== 'court' ? 0 : DB::table('meeting_transcript_segments')->where('transcript_id', $t->id)
            ->whereNull('corrects_segment_id')->where('seq', '>', (int) ($t->docket_through_seq ?? 0))->count();
    }

    /**
     * Gives the transcript to the reader's own assistant model for a summary. The text of a private
     * room goes only to a local model on the box or the home network.
     */
    public function summary(User $for, object $t): string
    {
        $llm = $this->accounts->model((string) $for->getKey(), (bool) $t->is_private);
        if ($llm === null) {
            throw new RuntimeException($t->is_private
                ? __('A summary of a private room needs your own "Local model" on this box or your home network. Add it under Connections. The text is never sent to an outside service.')
                : __('A summary needs your own model. Add "Assistant model" or "Local model" under Connections, then try again.'));
        }
        $text = $this->text($t);
        if (DB::table('meeting_transcript_segments')->where('transcript_id', $t->id)->doesntExist()) {
            throw new RuntimeException(__('This transcript has no lines yet.'));
        }
        $out = app(TranscriptSummarizer::class)->summarize($text, $llm, $this->sizing->jobSeconds());
        if ($out === null) {
            throw new RuntimeException(__('The model did not answer. Try again later.'));
        }

        return $out;
    }

    // =========================================================================
    // Small tools
    // =========================================================================

    public static function iso(mixed $at): string
    {
        return $at === null ? '' : Carbon::parse($at)->toIso8601String();
    }

    private static function clock(int $seconds): string
    {
        return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }
}
