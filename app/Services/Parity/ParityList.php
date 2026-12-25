<?php

namespace App\Services\Parity;

use App\Models\User;
use App\Services\Assistant\ToolCatalog;
use App\Services\Devices\ScreenPages;
use App\Services\Routines\RoutineTools;
use App\Services\Routines\Routines;
use App\Support\ReaderLanguage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane parity-page (W-0632, W-0536). The parity list of the home assistant's features.
 *
 * The list is the checked-in file resources/registry/assistant_parity.json. The script
 * scripts/registry/build_parity_list.py writes it from files of this repository only. Each row is a
 * feature name with its row ids, its group, the Statecraft page or tool that does the job, and the
 * work row that tracks it.
 *
 * Three things are shown for each row, and each has its own owner:
 *   built   read at run time: the page is in the page registry, or the tool is built in the tool catalogue.
 *   mark    seen or not seen, set by hand by the node operator after a real look. Nothing else sets it.
 *   group   for the feature package (W-0536): whether the group's service, tab, voice words and
 *           routine steps exist here, read from the tool catalogue, the page registry, the page
 *           finder of the voice commands and the routine step kinds.
 */
class ParityList
{
    public const STATES = ['seen', 'not_seen'];

    public const NOTE_MAX = 300;

    /**
     * Text a row or a note may not hold: an email address, a phone number, an IP address, or a web
     * address with a host. The script that writes the list uses the same patterns.
     */
    private const PATTERNS = [
        'email' => '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i',
        'phone' => '/\+?\d(?:[\s().\-]?\d){8,}/',
        'ipv4' => '/\b\d{1,3}(?:\.\d{1,3}){3}\b/',
        'ipv6' => '/\b(?:[0-9a-f]{1,4}:){3,7}[0-9a-f]{1,4}\b/i',
        'url' => '/\b[a-z][a-z0-9+.\-]*:\/\/[^\s\/"\']+|\bwww\.[a-z0-9\-]+/i',
    ];

    /** @var array{groups: list<string>, group_parts: array<string, array<string, list<string>>>, features: list<array<string, mixed>>}|null */
    private ?array $data = null;

    /** The path of the checked-in list. */
    public static function path(): string
    {
        return resource_path('registry/assistant_parity.json');
    }

    /**
     * The kinds of personal or host data found in a text: email, phone, ipv4, ipv6, url. Empty when clean.
     *
     * @return list<string>
     */
    public static function problems(string $text): array
    {
        $found = [];
        // A day written as year-month-day is not a phone number. It is taken out before the phone test,
        // so a note such as "looked on 2026-12-13 10:30" is not refused.
        $noDays = (string) preg_replace('/\b\d{4}-\d{2}-\d{2}\b/', ' ', $text);
        foreach (self::PATTERNS as $kind => $pattern) {
            if (preg_match($pattern, $kind === 'phone' ? $noDays : $text) === 1) {
                $found[] = $kind;
            }
        }

        return $found;
    }

    /**
     * The list as the file holds it. A box with no file has an empty list.
     *
     * @return array{groups: list<string>, group_parts: array<string, array<string, list<string>>>, features: list<array<string, mixed>>}
     */
    public function data(): array
    {
        if ($this->data !== null) {
            return $this->data;
        }
        $raw = is_file(self::path()) ? json_decode((string) file_get_contents(self::path()), true) : null;
        $raw = is_array($raw) ? $raw : [];

        return $this->data = [
            'groups' => array_values(array_filter(is_array($raw['groups'] ?? null) ? $raw['groups'] : [], 'is_string')),
            'group_parts' => is_array($raw['group_parts'] ?? null) ? $raw['group_parts'] : [],
            'features' => array_values(array_filter(is_array($raw['features'] ?? null) ? $raw['features'] : [], fn ($f) => is_array($f) && is_string($f['id'] ?? null))),
        ];
    }

    /** @return array<string, mixed>|null one feature of the list by its id */
    public function feature(string $id): ?array
    {
        foreach ($this->data()['features'] as $f) {
            if ($f['id'] === $id) {
                return $f;
            }
        }

        return null;
    }

    /** Whether the table of marks exists. A box before its database update shows the list with no marks. */
    public function ready(): bool
    {
        return Schema::hasTable('parity_marks');
    }

    /**
     * What the Statecraft link of a row points at now: its name, and whether it is built.
     * A page is built when the page registry has it. A tool is built when the tool catalogue says so.
     *
     * @param  array<string, mixed>  $link  kind (page, tool or none) and id
     * @return array{kind: string, id: ?string, name: ?string, built: bool}
     */
    public function link(array $link): array
    {
        $kind = (string) ($link['kind'] ?? 'none');
        $id = is_string($link['id'] ?? null) ? $link['id'] : null;
        if ($kind === 'page' && $id !== null) {
            $page = ScreenPages::find($id);
            $ok = $page !== null && $page['id'] === $id;

            return ['kind' => 'page', 'id' => $id, 'name' => $ok ? (string) $page['name'] : null, 'built' => $ok];
        }
        if ($kind === 'tool' && $id !== null) {
            $tool = ToolCatalog::find($id);

            return ['kind' => 'tool', 'id' => $id, 'name' => $tool['name'] ?? null, 'built' => $tool !== null && $tool['status'] !== 'not_built'];
        }

        return ['kind' => 'none', 'id' => null, 'name' => null, 'built' => false];
    }

    /**
     * Every row with its link, its built state and its mark.
     *
     * @return list<array<string, mixed>>
     */
    public function rows(): array
    {
        $marks = $this->marks();
        $out = [];
        foreach ($this->data()['features'] as $f) {
            $link = $this->link(is_array($f['statecraft'] ?? null) ? $f['statecraft'] : []);
            $out[] = [
                'id' => $f['id'], 'name' => (string) ($f['name'] ?? ''), 'rows' => array_values(array_filter((array) ($f['rows'] ?? []), 'is_string')),
                'group' => (string) ($f['group'] ?? ''), 'work_row' => (string) ($f['work_row'] ?? ''),
                'link' => $link, 'built' => $link['built'],
                'mark' => $marks[$f['id']] ?? null,
            ];
        }

        return $out;
    }

    /**
     * The newest mark of each feature, with the name of the operator who set it.
     *
     * @return array<string, array{state: string, looked_on: ?string, note: ?string, by: ?string, by_name: string, at: ?string}>
     */
    public function marks(): array
    {
        if (! $this->ready()) {
            return [];
        }
        $ids = array_map(fn ($f) => (string) $f['id'], $this->data()['features']);
        if ($ids === []) {
            return [];
        }
        // One row for each feature, so this read is bounded by the length of the list.
        $rows = DB::table('parity_marks')->whereIn('feature_id', $ids)->get();
        $by = $rows->pluck('marked_by')->filter()->unique()->values()->all();
        $names = $by === [] ? collect() : DB::table('users')->whereIn('id', $by)->get(['id', 'name', 'display_name'])->keyBy('id');
        $out = [];
        foreach ($rows as $r) {
            $u = $names->get($r->marked_by);
            $out[(string) $r->feature_id] = [
                'state' => (string) $r->state,
                'looked_on' => $r->looked_on ? substr((string) $r->looked_on, 0, 10) : null,
                'note' => $r->note,
                'by' => $r->marked_by ? (string) $r->marked_by : null,
                'by_name' => $u ? (string) ($u->display_name ?: $u->name) : '',
                'at' => $r->marked_at ? Carbon::parse($r->marked_at)->toIso8601String() : null,
            ];
        }

        return $out;
    }

    /**
     * The node operator sets the mark of one row. Returns a sentence when it cannot be saved, else null.
     * The day of the look is given by the operator. It may not be in the future.
     */
    public function mark(User $by, string $featureId, string $state, ?string $lookedOn, ?string $note): ?string
    {
        if (! (bool) $by->is_operator) {
            return __('Only the operator of this box sets a mark.');
        }
        if (! $this->ready()) {
            return __('This box needs a database update before a mark can be saved.');
        }
        if ($this->feature($featureId) === null) {
            return __('That feature is not on the list.');
        }
        if (! in_array($state, self::STATES, true)) {
            return __('A mark is seen or not seen.');
        }
        $day = null;
        if ($lookedOn !== null && $lookedOn !== '') {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $lookedOn) !== 1 || ! checkdate((int) substr($lookedOn, 5, 2), (int) substr($lookedOn, 8, 2), (int) substr($lookedOn, 0, 4))) {
                return __('Give the day of the look as year-month-day.');
            }
            if ($lookedOn > now()->toDateString()) {
                return __('The day of the look cannot be in the future.');
            }
            $day = $lookedOn;
        }
        if ($state === 'seen' && $day === null) {
            return __('Give the day you looked at it.');
        }
        $note = trim((string) $note);
        if (mb_strlen($note) > self::NOTE_MAX) {
            return trans_choice('{1} The note is too long. Keep it under :note_max character.|[2,*] The note is too long. Keep it under :note_max characters.', self::NOTE_MAX, ['note_max' => self::NOTE_MAX]);
        }
        if (self::problems($note) !== []) {
            return __('The note may not hold an email address, a phone number, an IP address or a web address.');
        }

        $now = now();
        $values = ['state' => $state, 'looked_on' => $day, 'note' => $note === '' ? null : $note,
            'marked_by' => (string) $by->id, 'marked_at' => $now, 'updated_at' => $now];
        $exists = DB::table('parity_marks')->where('feature_id', $featureId)->exists();
        if ($exists) {
            DB::table('parity_marks')->where('feature_id', $featureId)->update($values);
        } else {
            DB::table('parity_marks')->insert($values + ['id' => (string) Str::uuid(), 'feature_id' => $featureId, 'created_at' => $now]);
        }

        return null;
    }

    /**
     * The feature package view (W-0536): for each group, whether its service, tab, voice words and
     * routine steps exist in Statecraft now. Each part names what was found.
     *
     * @return list<array{group: string, service: array{exists: bool, names: list<string>}, tab: array{exists: bool, names: list<string>}, voice: array{exists: bool, names: list<string>}, routine: array{exists: bool, names: list<string>}}>
     */
    public function groups(): array
    {
        $data = $this->data();
        $tools = ToolCatalog::all();
        $kinds = array_keys(Routines::KINDS);
        $out = [];
        foreach ($data['groups'] as $group) {
            $parts = is_array($data['group_parts'][$group] ?? null) ? $data['group_parts'][$group] : [];
            $toolkits = $this->strings($parts['toolkits'] ?? []);
            $built = array_values(array_filter($tools, fn ($t) => in_array($t['toolkit'], $toolkits, true) && $t['status'] !== 'not_built'));

            $tabs = [];
            foreach ($this->strings($parts['pages'] ?? []) as $pageId) {
                $page = ScreenPages::find($pageId);
                if ($page !== null && $page['id'] === $pageId) {
                    $tabs[] = (string) $page['name'];
                }
            }

            // Voice: the spoken words that open a page of the group, and the phrases of its built tools.
            $voice = [];
            foreach ($this->strings($parts['spoken'] ?? []) as $word) {
                if (ScreenPages::find($word) !== null) {
                    $voice[] = $word;
                }
            }
            foreach ($built as $t) {
                foreach (array_slice((array) $t['phrases'], 0, 1) as $phrase) {
                    $voice[] = (string) $phrase;
                }
            }

            // Routine: the routine step kinds of the group, and its built tools a routine step can run.
            $routine = array_values(array_intersect($this->strings($parts['routine_kinds'] ?? []), $kinds));
            foreach ($built as $t) {
                if (array_key_exists($t['id'], RoutineTools::ARGS)) {
                    $routine[] = (string) $t['name'];
                }
            }

            $service = array_map(fn ($t) => (string) $t['name'], $built);
            $out[] = [
                'group' => $group,
                'service' => ['exists' => $service !== [], 'names' => $service],
                'tab' => ['exists' => $tabs !== [], 'names' => $tabs],
                'voice' => ['exists' => $voice !== [], 'names' => array_values(array_unique($voice))],
                'routine' => ['exists' => $routine !== [], 'names' => array_values(array_unique($routine))],
            ];
        }

        return $out;
    }

    /**
     * The rows as plain text, grouped, for the export button.
     *
     * @param  list<array<string, mixed>>|null  $rows
     */
    public function text(?array $rows = null): string
    {
        $rows ??= $this->rows();
        $lines = [__('Home assistant parity list, :date', ['date' => now()->toDateString()]), ''];
        foreach ($this->data()['groups'] as $group) {
            $mine = array_values(array_filter($rows, fn ($r) => $r['group'] === $group));
            if ($mine === []) {
                continue;
            }
            $lines[] = ucfirst($group);
            foreach ($mine as $r) {
                $link = $r['link']['kind'] === 'none' ? __('no Statecraft page or tool') : $r['link']['kind'].' '.$r['link']['id'];
                $mark = $r['mark'] === null ? __('not marked')
                    : ($r['mark']['looked_on']
                        ? __($r['mark']['state'] === 'seen' ? 'seen on :date' : 'not seen on :date', ['date' => $r['mark']['looked_on']])
                        : __($r['mark']['state'] === 'seen' ? 'seen' : 'not seen'));
                $line = '- '.$r['name'].' | '.__('rows :rows', ['rows' => ReaderLanguage::list($r['rows'])]).' | '.$link.' | '.($r['built'] ? __('built') : __('not built')).' | '.$mark.' | '.__('work row :row', ['row' => $r['work_row']]);
                if ($r['mark'] !== null && ($r['mark']['note'] ?? null)) {
                    $line .= ' | '.__('note: :note', ['note' => $r['mark']['note']]);
                }
                $lines[] = $line;
            }
            $lines[] = '';
        }

        return rtrim(implode("\n", $lines))."\n";
    }

    /**
     * @param  mixed  $list
     * @return list<string>
     */
    private function strings($list): array
    {
        return array_values(array_filter(is_array($list) ? $list : [], 'is_string'));
    }
}
