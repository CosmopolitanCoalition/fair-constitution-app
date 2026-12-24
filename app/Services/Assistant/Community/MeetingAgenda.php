<?php

namespace App\Services\Assistant\Community;

use App\Support\SpokenTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * W-0599 - "what is on the agenda of the next meeting".
 *
 * With no name it reads the next session of the person's own legislatures: one that is open
 * now, else the soonest one that is scheduled. That is the rule the home feed uses
 * (TodayFeedService). With a name it looks for one of the person's places first, then for a
 * committee of the person's legislatures. The agenda is the one the chamber page or the
 * committee page shows.
 */
final class MeetingAgenda
{
    /** The most agenda items one answer lists. */
    private const ITEM_CAP = 8;

    /** The most committees a name may match. */
    private const COMMITTEE_CAP = 5;

    public function __construct(private readonly PersonPlaces $places) {}

    /** @return array{text: string, data: array<string, mixed>} */
    public function answer(string $userId, string $body = ''): array
    {
        $places = $this->places->of($userId);
        if ($places === []) {
            return PersonPlaces::missing('legislature');
        }
        $legislatures = $this->places->legislatures($places);
        if ($legislatures === []) {
            return ['text' => __('The places you live in have no active legislature yet, so no meeting is planned.'), 'data' => ['meeting' => null, 'href' => null]];
        }
        $zone = $this->places->zone($userId);
        $name = self::named($body);
        if ($name === '') {
            return $this->session($legislatures, $zone);
        }
        // A name that is one of the person's places means the legislature of that place.
        $match = array_values(array_filter($legislatures, fn (array $l) => str_contains(mb_strtolower($l['place']), mb_strtolower($name))));
        if ($match !== []) {
            return $this->session($match, $zone);
        }

        return $this->committee($legislatures, $name, $zone);
    }

    /**
     * The next session of the given legislatures and its agenda.
     *
     * @param  list<array{id: string, jurisdiction_id: string, place: string, next_meeting_due_by: ?string}>  $legislatures
     * @return array{text: string, data: array<string, mixed>}
     */
    private function session(array $legislatures, string $zone): array
    {
        $byId = [];
        foreach ($legislatures as $l) {
            $byId[$l['id']] = $l;
        }
        $now = Carbon::now();
        $s = DB::table('legislature_sessions')->whereIn('legislature_id', array_keys($byId))->whereNull('deleted_at')
            ->where(fn ($q) => $q->where('status', 'open')
                ->orWhere(fn ($w) => $w->where('status', 'scheduled')->where('scheduled_for', '>', $now)))
            ->orderByRaw("CASE WHEN status = 'open' THEN 0 ELSE 1 END")->orderBy('scheduled_for')
            ->first(['id', 'legislature_id', 'session_no', 'status', 'scheduled_for', 'agenda']);
        if ($s === null) {
            $first = $legislatures[0];
            $href = '/legislatures/'.$first['id'].'/chamber';
            // The date by which the constitution's meeting clock requires the next session.
            $due = PersonPlaces::iso($first['next_meeting_due_by']);

            return ['text' => __('No session of the :place legislature is scheduled.:value Page: :href', ['place' => $first['place'], 'value' => ($due !== null ? ' '.__('It must meet by :date.', ['date' => SpokenTime::date(Carbon::parse($due), 'D j M Y')]) : ''), 'href' => $href]),
                'data' => ['meeting' => null, 'href' => $href]];
        }

        $place = $byId[(string) $s->legislature_id]['place'];
        $href = '/legislatures/'.$s->legislature_id.'/chamber';
        $items = self::sessionItems($s->agenda);
        $when = PersonPlaces::when($s->scheduled_for, $zone);
        $head = match (true) {
            (string) $s->status === 'open' => __('The :place legislature is in session now.', ['place' => $place]),
            $when === null => __('The :place legislature meets next on a day that is not set.', ['place' => $place]),
            default => __('The :place legislature meets next on :scheduled_for.', ['place' => $place, 'scheduled_for' => $when]),
        };

        return ['text' => __(":head\n:items\nPage: :href", ['head' => $head, 'items' => self::lines($items), 'href' => $href]),
            'data' => ['meeting' => ['kind' => 'session', 'id' => (string) $s->id, 'legislature_id' => (string) $s->legislature_id, 'status' => (string) $s->status,
                'scheduled_for' => PersonPlaces::iso($s->scheduled_for), 'agenda' => $items], 'href' => $href]];
    }

    /**
     * The next meeting of a committee the person named, and its agenda.
     *
     * @param  list<array{id: string, jurisdiction_id: string, place: string, next_meeting_due_by: ?string}>  $legislatures
     * @return array{text: string, data: array<string, mixed>}
     */
    private function committee(array $legislatures, string $name, string $zone): array
    {
        $ids = array_column($legislatures, 'id');
        $find = fn (string $words) => DB::table('committees')->whereIn('legislature_id', $ids)->where('status', '!=', 'dissolved')->whereNull('deleted_at')
            ->whereRaw("lower(name) like ? escape '\\'", ['%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], mb_strtolower($words)).'%'])
            ->orderBy('name')->limit(self::COMMITTEE_CAP)->get(['id', 'name']);
        $committees = $find($name);
        // "the finance committee" also finds a committee named "Finance".
        if ($committees->isEmpty() && ($short = trim((string) preg_replace('/\s*committee$/i', '', $name))) !== '' && $short !== $name) {
            $committees = $find($short);
        }
        if ($committees->isEmpty()) {
            return ['text' => __('I found no body named ":name" among your legislatures and their committees.', ['name' => $name]), 'data' => ['meeting' => null, 'href' => null]];
        }

        $names = $committees->pluck('name', 'id');
        $now = Carbon::now();
        $m = DB::table('committee_meetings')->whereIn('committee_id', $names->keys()->all())
            ->where(fn ($q) => $q->where('status', 'open')
                ->orWhere(fn ($w) => $w->where('status', 'scheduled')->where('scheduled_for', '>', $now)))
            ->orderByRaw("CASE WHEN status = 'open' THEN 0 ELSE 1 END")->orderBy('scheduled_for')
            ->first(['id', 'committee_id', 'status', 'scheduled_for', 'agenda']);
        if ($m === null) {
            $first = $committees->first();
            $href = '/committees/'.$first->id;

            return ['text' => __('No meeting of :name is scheduled. Page: :href', ['name' => $first->name, 'href' => $href]), 'data' => ['meeting' => null, 'href' => $href]];
        }

        $open = (string) $m->status === 'open';
        // An open hearing has a live room. A scheduled one is shown on the committee page.
        $href = $open ? '/rooms/committee/'.$m->id : '/committees/'.$m->committee_id;
        $items = [];
        foreach (self::decode($m->agenda) as $item) {
            if (is_string($item) && trim($item) !== '') {
                $items[] = Str::limit(trim($item), 120);
            }
        }
        $committee = (string) ($names[$m->committee_id] ?? __('The committee'));
        $when = PersonPlaces::when($m->scheduled_for, $zone);
        $head = match (true) {
            $open => __(':committee is meeting now.', ['committee' => $committee]),
            $when === null => __(':committee meets next on a day that is not set.', ['committee' => $committee]),
            default => __(':committee meets next on :scheduled_for.', ['committee' => $committee, 'scheduled_for' => $when]),
        };

        return ['text' => __(":head\n:items\nPage: :href", ['head' => $head, 'items' => self::lines($items), 'href' => $href]),
            'data' => ['meeting' => ['kind' => 'committee', 'id' => (string) $m->id, 'committee_id' => (string) $m->committee_id, 'status' => (string) $m->status,
                'scheduled_for' => PersonPlaces::iso($m->scheduled_for), 'agenda' => $items], 'href' => $href]];
    }

    /**
     * The titles of a session agenda in the order the chamber page shows them: the locked
     * emergency items first, then the open items in their order.
     *
     * @return list<string>
     */
    public static function sessionItems(mixed $agenda): array
    {
        $head = [];
        $tail = [];
        foreach (self::decode($agenda) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $title = trim((string) ($item['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            if (($item['kind'] ?? null) === 'emergency_power') {
                $head[] = Str::limit($title, 120);
            } elseif (! ($item['locked'] ?? false)) {
                $tail[] = Str::limit($title, 120);
            }
        }

        return array_merge($head, $tail);
    }

    /** The agenda as a sentence and a short list. @param list<string> $items */
    private static function lines(array $items): string
    {
        if ($items === []) {
            return __('No agenda is posted yet.');
        }
        $shown = array_slice($items, 0, self::ITEM_CAP);
        $more = count($items) - count($shown);

        return __("The agenda:\n:list", ['list' => implode("\n", array_map(fn (string $t) => '- '.$t, $shown))]).($more > 0 ? "\n".__('And :more more.', ['more' => $more]) : '');
    }

    /** A stored agenda as a list. The database gives text or a list. @return list<mixed> */
    private static function decode(mixed $agenda): array
    {
        if (is_string($agenda)) {
            $agenda = json_decode($agenda, true);
        }

        return is_array($agenda) ? array_values($agenda) : [];
    }

    /** The body the person named, without the small words around it. Empty for "my legislature". */
    public static function named(string $body): string
    {
        $body = trim(preg_replace('/\s+/', ' ', $body) ?? '');
        $body = trim((string) preg_replace('/^((of|for|at|in|on|the|my|our|next|meeting|session|agenda)\s+)+/i', '', $body.' '));
        if (in_array(mb_strtolower($body), ['', 'legislature', 'chamber', 'council', 'parliament', 'assembly'], true)) {
            return '';
        }

        return mb_substr($body, 0, 120);
    }
}
