<?php

namespace App\Services\Node\BundleCheck;

use App\Services\Assistant\ToolCatalog;
use App\Services\Integrations\Integrations;
use App\Services\Node\BundlePrograms;
use App\Services\Node\Bundles;
use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane bundle-check (W-0747). The check before a bundle or a bundle program is removed.
 *
 * It says what breaks and what stays:
 *
 *   breaks  the pages and assistant tools of the bundle, the routines whose steps name one of its
 *           tools or the program itself, the connections that are then no longer used, and the
 *           other bundles and programs that use it
 *   stays   the data on the disk, with where it is and how to remove it too
 *
 * It reads the catalogues, the person's own routines (at most Routines::MAX_PER_PERSON rows) and
 * the person's connected services. For the node operator it also counts the routines of other
 * people, in one bounded read. It never shows another person's routine by name.
 * Removing the data is a separate act (BundleChecks::removeData). This class changes nothing.
 */
class RemovalCheck
{
    /** The keys in a routine step that may name a tool, a service or a program. */
    private const STEP_KEYS = ['tool', 'provider', 'service', 'program', 'bundle', 'integration'];

    /**
     * @return array<string, mixed>|null  null when the subject does not exist
     */
    public function run(string $subjectKind, string $subjectId, string $userId, bool $operator): ?array
    {
        if ($subjectKind === 'program') {
            $program = BundlePrograms::find($subjectId);
            if ($program === null) {
                return null;
            }
            $name = (string) $program['name'];
            $bundleIds = array_map('strval', (array) $program['bundles']);
            $parts = BundleDeclarations::dependentsOf($subjectId);
            $places = array_map('strval', (array) $program['folders']);
            $keeps = __('Stopping it stops its containers only. Its containers, settings and data folders stay on the box.');
            $names = array_merge([$subjectId], array_map('strval', (array) $program['services']));
        } elseif ($subjectKind === 'bundle') {
            $bundle = Bundles::find($subjectId);
            if ($bundle === null) {
                return null;
            }
            $name = (string) $bundle['name'];
            $bundleIds = [$subjectId];
            $parts = [];
            $places = [];
            foreach (BundlePrograms::forBundle($subjectId) as $programId) {
                $parts[] = __('the program :name stops when the bundle is blocked for the whole box', ['name' => BundlePrograms::PROGRAMS[$programId]['name']]);
                $places = array_merge($places, array_map('strval', BundlePrograms::PROGRAMS[$programId]['folders']));
            }
            $keeps = (string) $bundle['keeps'];
            $names = [$subjectId];
        } else {
            return null;
        }

        // The pages, toolkits and connection groups of every bundle concerned.
        $pages = [];
        $toolkits = [];
        $providers = [];
        foreach ($bundleIds as $bundleId) {
            $bundle = Bundles::find($bundleId);
            if ($bundle === null) {
                continue;
            }
            foreach ($bundle['pages'] as $page) {
                $pages[$page['href']] = ['name' => (string) $page['name'], 'href' => (string) $page['href']];
            }
            $toolkits = array_merge($toolkits, $bundle['toolkits']);
            foreach ($bundle['connections'] as $group) {
                $providers = array_merge($providers, $group['providers']);
            }
        }
        $tools = array_values(array_filter(ToolCatalog::all(), fn ($t) => in_array($t['toolkit'], $toolkits, true)));
        $toolIds = array_column($tools, 'id');
        $names = array_merge($names, $toolIds);

        $routines = $this->ownRoutines($userId, $names);
        $others = $operator && $subjectKind === 'program' ? $this->otherRoutines($userId, $names) : ['count' => 0, 'at_least' => false];
        $connections = $this->connections($userId, $providers);
        $places = array_values(array_unique($places));

        $lines = [];
        if ($pages !== []) {
            $lines[] = __('These pages stop working: :pages.', ['pages' => ReaderLanguage::list(array_column($pages, 'name'))]);
        }
        if ($tools !== []) {
            $lines[] = __('The assistant loses these tools: :tools.', ['tools' => ReaderLanguage::list(array_column($tools, 'name'))]);
        }
        foreach ($routines as $routine) {
            $lines[] = trans_choice('{1} Your routine ":name" uses it in :count step. That step will fail.|[2,*] Your routine ":name" uses it in :count steps. Those steps will fail.', $routine['steps'], ['name' => $routine['name']]);
        }
        if ($others['count'] > 0) {
            $lines[] = $others['at_least']
                ? trans_choice('{1} At least :count routine of other people on this box uses it.|[2,*] At least :count routines of other people on this box use it.', $others['count'])
                : trans_choice('{1} :count routine of other people on this box uses it.|[2,*] :count routines of other people on this box use it.', $others['count']);
        }
        if ($connections !== []) {
            $lines[] = __('These connections stay but nothing here uses them then: :connections.', ['connections' => ReaderLanguage::list($connections)]);
        }
        foreach ($parts as $part) {
            $lines[] = ucfirst($part).'.';
        }
        if ($lines === []) {
            $lines[] = __('Nothing else on this box uses it.');
        }

        $how = $places === []
            ? __('It keeps no data folder on the box.')
            : __('To remove the data too, choose "Remove the data" and type the name to confirm. That is a separate step. It cannot be undone.');

        return [
            'subject' => $subjectId, 'subject_kind' => $subjectKind, 'name' => $name,
            'breaks' => [
                'pages' => array_values($pages),
                'tools' => array_column($tools, 'name'),
                'routines' => $routines,
                'other_routines' => $others,
                'connections' => $connections,
                'parts' => $parts,
            ],
            'lines' => $lines,
            'keeps' => ['text' => $keeps, 'places' => $places, 'how' => $how],
        ];
    }

    /**
     * The person's own routines whose steps name one of the names, with how many steps do.
     *
     * @param  list<string>  $names
     * @return list<array{id: string, name: string, steps: int}>
     */
    private function ownRoutines(string $userId, array $names): array
    {
        if (! Schema::hasTable('routines')) {
            return [];
        }
        $out = [];
        $rows = DB::table('routines')->where('user_id', $userId)->whereNull('deleted_at')->orderBy('name')
            ->limit(\App\Services\Routines\Routines::MAX_PER_PERSON)->get(['id', 'name', 'steps']);
        foreach ($rows as $row) {
            $count = $this->stepsNaming((string) $row->steps, $names);
            if ($count > 0) {
                $out[] = ['id' => (string) $row->id, 'name' => (string) $row->name, 'steps' => $count];
            }
        }

        return $out;
    }

    /**
     * How many routines of other people name one of the names, in one bounded read.
     *
     * @param  list<string>  $names
     * @return array{count: int, at_least: bool}
     */
    private function otherRoutines(string $userId, array $names): array
    {
        if (! Schema::hasTable('routines')) {
            return ['count' => 0, 'at_least' => false];
        }
        $limit = max(1, (int) config('bundle_check.routine_read_limit', 500));
        $rows = DB::table('routines')->where('user_id', '!=', $userId)->whereNull('deleted_at')->orderBy('id')->limit($limit)->get(['steps']);
        $count = 0;
        foreach ($rows as $row) {
            if ($this->stepsNaming((string) $row->steps, $names) > 0) {
                $count++;
            }
        }

        return ['count' => $count, 'at_least' => $rows->count() >= $limit];
    }

    /** @param  list<string>  $names */
    private function stepsNaming(string $json, array $names): int
    {
        $steps = json_decode($json, true);
        if (! is_array($steps)) {
            return 0;
        }
        $count = 0;
        foreach ($steps as $step) {
            if (! is_array($step)) {
                continue;
            }
            foreach (self::STEP_KEYS as $key) {
                if (isset($step[$key]) && is_string($step[$key]) && in_array($step[$key], $names, true)) {
                    $count++;
                    break;
                }
            }
        }

        return $count;
    }

    /**
     * The person's connected services that belong to the bundle.
     *
     * @param  list<string>  $providers
     * @return list<string> names
     */
    private function connections(string $userId, array $providers): array
    {
        if ($providers === [] || ! Schema::hasTable('user_integrations')) {
            return [];
        }
        $out = [];
        foreach (DB::table('user_integrations')->where('user_id', $userId)->get(['provider']) as $row) {
            $key = (string) $row->provider;
            if (in_array(Integrations::base($key), $providers, true)) {
                $provider = Integrations::provider($key);
                $out[] = $provider !== null ? (string) $provider['name'] : $key;
            }
        }

        return array_values(array_unique($out));
    }
}
