<?php

namespace App\Services\Flows\Civic;

use App\Domain\Forms\FormRegistry;
use App\Models\SocialPost;
use App\Models\SocialSpace;
use App\Models\SocialSubforum;
use App\Models\SocialThread;
use App\Services\Flows\FlowHolder;
use Illuminate\Support\Facades\DB;

/**
 * Work row W-0875: the services of the flow `speak-in-hall` (resources/flows/speak-in-hall.json).
 * A resident speaks in the public hall of their place and files the statement as testimony. The
 * testimony is sealed into the append-only public record (F-SOC-002, Art. II §2) and shows in the
 * hall as sealed. Speaking is open to anyone (F-SOC-001, Art. I); the seal is for the residents of
 * the place (R-03).
 *
 *   hall.open   (read) the hall of the place: the run's subject, else the person's home place (the
 *               active residency of depth 0). Its newest threads (at most five), which of them are
 *               sealed testimony, and whether the person may seal a statement there.
 *   hall.speak  (act) opens the person's thread in the hall (F-SOC-001), then seals that post as
 *               testimony (F-SOC-002). The seal's residency gate is asked first, so a person who
 *               may not seal is told so and has written nothing.
 *   hall.shown  (read) the person's newest statement in the hall, as the hall page lists it: its
 *               title, that it is sealed, and the link to the hall of the place.
 */
final class HallGuide
{
    /** Every catalogue key a line may carry. The tests hold each to the English catalogue (c_flow_more). */
    public const KEYS = [
        'hl_none', 'gate_practice', 'hl_place', 'hl_threads', 'hl_thread', 'hl_thread_sealed', 'hl_empty', 'hl_you_resident',
        'hl_you_not_resident', 'hl_mine_none', 'hl_mine', 'hl_mine_sealed', 'hl_mine_open', 'hl_mine_show',
    ];

    /** The newest threads the hall read lists. */
    private const LIST = 5;

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $place = $this->place($payload, $holder);

        return match ($id) {
            'hall.open' => $this->open($place, $holder),
            'hall.speak' => $this->speak($place, $holder, $payload),
            'hall.shown' => $this->shown($place, $holder),
        };
    }

    /** The place of the run: the act's place, the subject, else the person's home place. */
    private function place(array $payload, FlowHolder $holder): ?string
    {
        $subject = (array) ($payload['subject'] ?? []);
        $id = $payload['jurisdiction_id'] ?? (! isset($subject['kind']) || $subject['kind'] === 'jurisdiction' ? ($subject['id'] ?? null) : null);
        if (is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id)) {
            return strtolower($id);
        }
        if (isset($subject['kind']) || ! $holder->isPerson()) {
            return null;
        }
        $home = DB::table('residency_confirmations')->where('user_id', (string) $holder->userId())->where('is_active', true)
            ->orderBy('depth')->orderBy('jurisdiction_id')->value('jurisdiction_id');

        return $home !== null ? (string) $home : null;
    }

    /** The open hall of a place, if anyone has spoken there. */
    private function hall(string $place): ?string
    {
        $id = SocialSpace::query()->where('jurisdiction_id', $place)->where('space_type', SocialSpace::TYPE_HALLS)
            ->where('is_private', false)->value('id');

        return $id !== null ? (string) $id : null;
    }

    private function open(?string $place, FlowHolder $holder): array
    {
        $base = ['status' => 'read', 'words' => '', 'who' => ['R-03']];
        $name = $place !== null ? DB::table('jurisdictions')->where('id', $place)->value('name') : null;
        if ($name === null) {
            return $base + ['found' => false, 'may_act' => false, 'offer_practice' => true, 'why' => 'not_resident',
                'lines' => [self::line('hl_none'), self::line('gate_practice')]];
        }
        $lines = [self::line('hl_place', ['place' => (string) $name])];
        $hall = $this->hall($place);
        $threads = $hall === null ? collect() : SocialThread::query()
            ->whereIn('subforum_id', SocialSubforum::query()->where('space_id', $hall)->select('id'))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::LIST)->get(['id', 'title', 'published_record_id']);
        if ($threads->isEmpty()) {
            $lines[] = self::line('hl_empty');
        } else {
            $lines[] = self::line('hl_threads', ['n' => $threads->count()]);
            foreach ($threads as $t) {
                $lines[] = self::line($t->published_record_id !== null ? 'hl_thread_sealed' : 'hl_thread', ['title' => (string) $t->title]);
            }
        }
        $resident = $holder->isPerson() && DB::table('residency_confirmations')->where('user_id', (string) $holder->userId())
            ->where('jurisdiction_id', $place)->where('is_active', true)->exists();
        $lines[] = self::line($resident ? 'hl_you_resident' : 'hl_you_not_resident');
        if (! $resident) {
            $lines[] = self::line('gate_practice');
        }

        return $base + ['found' => true, 'may_act' => $resident, 'offer_practice' => ! $resident, 'why' => $resident ? null : 'not_resident',
            'jurisdiction_id' => $place, 'lines' => $lines];
    }

    private function speak(?string $place, FlowHolder $holder, array $payload): array
    {
        // The seal is for the residents of the place (the gate of SocialTestimonyFiling). It is asked
        // first, so a person who may not seal is told so and has written nothing.
        if ($place === null || ! $holder->isPerson() || ! DB::table('residency_confirmations')->where('user_id', (string) $holder->userId())
            ->where('jurisdiction_id', $place)->where('is_active', true)->exists()) {
            $meta = FormRegistry::meta('F-SOC-002');

            return ['form' => 'F-SOC-002', 'name' => $meta['name'], 'who' => array_values($meta['roles']), 'status' => 'refused',
                'reason' => __('Filing testimony seals your statement into the record of this place. It is for the residents of the place. You may still speak in its hall.'),
                'citation' => 'Art. II §2'];
        }
        $opened = CivicFiling::file('F-SOC-001', $holder->user, [
            'jurisdiction_id' => $place,
            'space_type' => SocialSpace::TYPE_HALLS,
            'title' => trim((string) ($payload['title'] ?? '')),
            'body' => trim((string) ($payload['body'] ?? '')),
        ]);
        if ($opened['status'] !== 'accepted') {
            return $opened;
        }
        $post = SocialPost::query()->where('author_user_id', (string) $holder->userId())->orderByDesc('created_at')->orderByDesc('id')->first();

        return CivicFiling::file('F-SOC-002', $holder->user, [
            'jurisdiction_id' => $place,
            'thread_id' => $post !== null ? (string) $post->thread_id : null,
            'post_id' => $post !== null ? (string) $post->id : null,
        ]);
    }

    private function shown(?string $place, FlowHolder $holder): array
    {
        $hall = $place !== null ? $this->hall($place) : null;
        $thread = $hall === null || ! $holder->isPerson() ? null : SocialThread::query()
            ->whereIn('subforum_id', SocialSubforum::query()->where('space_id', $hall)->select('id'))
            ->whereIn('id', SocialPost::query()->where('author_user_id', (string) $holder->userId())->select('thread_id'))
            ->orderByDesc('created_at')->orderByDesc('id')->first();
        if ($thread === null) {
            return ['status' => 'read', 'lines' => [self::line('hl_mine_none')]];
        }
        $sealed = $thread->published_record_id !== null;
        $lines = [self::line('hl_mine', ['title' => (string) $thread->title])];
        if ($sealed) {
            $lines[] = self::line('hl_mine_sealed');
        }
        $lines[] = self::line('hl_mine_show') + ['only' => 'voice'];

        return ['status' => 'read', 'thread_id' => (string) $thread->id, 'sealed' => $sealed,
            'record_id' => $sealed ? (string) $thread->published_record_id : null,
            'link' => ['href' => '/civic/halls?jurisdiction='.$place, 'key' => 'hl_mine_open'], 'lines' => $lines];
    }

    private static function line(string $key, array $args = [], array $keys = []): array
    {
        return ChamberVoteGuide::line($key, $args, $keys);
    }
}
