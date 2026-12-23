<?php

namespace App\Services\Assistant;

/**
 * Work row W-0520: one document for each module of the assistant.
 *
 * A module is a toolkit of the tool list (ToolCatalog::TOOLKITS): the group of tools a person
 * switches as one. Its document says what the module is for, how to set it up, and for each tool
 * what it does, what it reads, what it writes, whether it asks first, the smallest device level
 * that may use it and the words that start it.
 *
 * The documents are written from the tool list, so a document is never older than its module:
 *
 *   php artisan assistant:module-docs           writes docs/guides/assistant/modules/<module>.md and README.md
 *   php artisan assistant:module-docs --check   ends with 1 when a file is missing or differs
 *
 * tests/Feature/AssistantModuleDocsTest.php runs the same check. A new module, a new tool or a
 * changed line of the tool list fails that test until the documents are written again. That is how
 * the documentation ships with each module as it is built.
 *
 * Reads code only. No database is read.
 */
final class ModuleDocs
{
    /** The folder of the documents, from the root of the repository. */
    public const DIR = 'docs/guides/assistant/modules';

    /** The page where a person switches a module or one tool. */
    public const SWITCH_PAGE = '/settings/tools';

    /** The set-up guides of the ways to reach the assistant, by file name in docs/guides/assistant. */
    public const SURFACE_GUIDES = [
        'app.md' => 'the app chat, with speech in the browser',
        'tv.md' => 'a TV or another large screen',
        'speaker.md' => 'a room speaker or a satellite',
        'phone.md' => 'the phone channels',
    ];

    /** What each safety class of a tool means, in words. */
    private const CLASS_WORDS = [
        'R' => 'It reads only. It changes nothing.',
        'W' => 'It makes a change that you can undo.',
        'A' => 'It asks you first. It acts only after you approve the card.',
    ];

    /** The device levels (DeviceIdentity::LEVELS), in words. */
    private const LEVEL_WORDS = [
        'S1' => 'S1 (a device that only speaks)',
        'S2' => 'S2 (a device that speaks and shows what the owner shares)',
        'S3' => 'S3 (a device where a person signed in)',
    ];

    private const KIT_WORDS = [
        'individual' => 'the personal part of the box, which every box runs',
        'household' => 'the household part of the box',
        'organization' => 'the organization part of the box',
        'community' => 'the community part of the box',
    ];

    private const STATUS_WORDS = [
        'built' => 'Built.',
        'partial' => 'Partly built.',
        'not_built' => 'Not built yet. The assistant does not offer it.',
    ];

    /**
     * The modules in the order of the tool list, each with its tools.
     *
     * @return array<string, array{name: string, note: string, tools: list<array<string, mixed>>}>
     */
    public static function modules(): array
    {
        $out = [];
        foreach (ToolCatalog::TOOLKITS as $id => $kit) {
            $out[$id] = ['name' => (string) $kit['name'], 'note' => (string) $kit['note'], 'tools' => []];
        }
        foreach (ToolCatalog::all() as $tool) {
            $id = (string) $tool['toolkit'];
            // A tool whose toolkit has no row in TOOLKITS still gets a document, under the name of the toolkit.
            $out[$id] ??= ['name' => ucfirst(str_replace('_', ' ', $id)), 'note' => '', 'tools' => []];
            $out[$id]['tools'][] = $tool;
        }

        return $out;
    }

    /** The path of the document of one module, from the root of the repository. */
    public static function path(string $module): string
    {
        return self::DIR.'/'.str_replace('_', '-', $module).'.md';
    }

    /** The Markdown document of one module. */
    public static function document(string $module): string
    {
        $m = self::modules()[$module] ?? null;
        if ($m === null) {
            throw new \InvalidArgumentException('Unknown assistant module: '.$module);
        }
        $out = ['# Assistant module: '.$m['name'], ''];
        $out[] = __('Written by `php artisan assistant:module-docs` from the tool list of the assistant (`app/Services/Assistant/ToolCatalog.php`). Do not edit by hand.');
        $out[] = '';
        if ($m['note'] !== '') {
            $out[] = $m['note'];
            $out[] = '';
        }
        $out[] = '## Set up';
        $out[] = '';
        $kits = array_values(array_unique(array_map(fn ($t) => (string) $t['kit'], $m['tools'])));
        $parts = array_map(fn ($k) => self::KIT_WORDS[$k] ?? 'the part named '.$k, $kits);
        $n = 1;
        if ($parts !== []) {
            $out[] = __(':value. The tools of this module belong to :parts. A tool is offered only while the box runs its part.', ['value' => $n++, 'parts' => implode(' and to ', $parts)]);
        }
        $out[] = __(':value. Set up one way to reach the assistant. Each way has its own guide: :value_2.', ['value' => $n++, 'value_2' => implode(', ', array_map(
            fn ($file, $what) => '['.$what.'](../'.$file.')', array_keys(self::SURFACE_GUIDES), self::SURFACE_GUIDES))]);
        $out[] = __(':value. Open Settings, then Assistant tools (`:switch_page`). Each person switches the module, or one tool of it, on or off for their own assistant.', ['value' => $n++, 'switch_page' => self::SWITCH_PAGE]);
        $out[] = __(':value. The owner of the box can switch the module off for everyone on the box. The head of a household can switch it off for the shared display of the household. A switch only takes away: nobody switches on what an owner above them switched off.', ['value' => $n++]);
        $roles = array_values(array_unique(array_filter(array_map(fn ($t) => $t['role_toolkit'], $m['tools']))));
        if ($roles !== []) {
            $out[] = __(':value. Some tools of this module are offered only while you hold an office. The tool list below names them.', ['value' => $n++]);
        }
        $out[] = '';
        $out[] = '## Tools';
        $out[] = '';
        if ($m['tools'] === []) {
            $out[] = __('This module has no tool yet.');
            $out[] = '';
        }
        foreach ($m['tools'] as $t) {
            $out[] = '### '.$t['name'].' (`'.$t['id'].'`)';
            $out[] = '';
            $out[] = '- What it does: '.$t['does'];
            $out[] = '- Reads: '.$t['reads'];
            $out[] = '- Writes: '.$t['writes'];
            $out[] = '- Approval: '.(self::CLASS_WORDS[$t['class']] ?? 'Class '.$t['class'].'.');
            $out[] = '- Smallest device level: '.(self::LEVEL_WORDS[$t['min_surface']] ?? (string) $t['min_surface']).'.';
            if ($t['phrases'] !== []) {
                $out[] = '- Words that start it: '.implode(', ', array_map(fn ($p) => '"'.$p.'"', $t['phrases'])).'.';
            }
            if ($t['role_toolkit'] !== null) {
                $out[] = '- Office: offered only while you hold a role of the role toolkit `'.$t['role_toolkit'].'`.';
            }
            if (in_array($t['id'], ToolCatalog::GUEST_TOOLS, true)) {
                $out[] = '- Guest: a guest at a shared display may use it to read only.';
            }
            if (in_array($t['id'], ToolCatalog::PREAPPROVE_SAFE, true)) {
                $out[] = '- Routines: a routine step may run it with no card when the owner approved that step while building the routine.';
            }
            $out[] = '- State: '.(self::STATUS_WORDS[$t['status']] ?? (string) $t['status']);
            $out[] = '';
        }
        $out[] = '## Limits';
        $out[] = '';
        $out[] = __('1. The assistant acts as the person who speaks or types. It reads and changes only what that person may read and change.');
        $out[] = __('2. A tool that is switched off is not offered and does not run.');
        $out[] = __('3. A tool that asks first shows a card with what it will do. Nothing happens before you approve the card.');
        $out[] = '';

        return implode("\n", $out);
    }

    /** The index of the module documents. */
    public static function index(): string
    {
        $out = ['# Assistant modules', ''];
        $out[] = __('Written by `php artisan assistant:module-docs` from the tool list of the assistant (`app/Services/Assistant/ToolCatalog.php`). Do not edit by hand.');
        $out[] = '';
        $out[] = __('One document for each module of the assistant. A module is a group of tools that a person switches as one on the page Assistant tools (`:switch_page`).', ['switch_page' => self::SWITCH_PAGE]);
        $out[] = __('The set-up guides of the ways to reach the assistant are one folder up: :value.', ['value' => implode(', ', array_map(fn ($f) => '['.$f.'](../'.$f.')', array_keys(self::SURFACE_GUIDES)))]);
        $out[] = '';
        $out[] = '| Module | What it does | Tools |';
        $out[] = '|---|---|---|';
        foreach (self::modules() as $id => $m) {
            $out[] = '| ['.$m['name'].']('.basename(self::path($id)).') | '.$m['note'].' | '.count($m['tools']).' |';
        }
        $out[] = '';

        return implode("\n", $out);
    }

    /**
     * Every file this class writes: path from the root of the repository => content.
     *
     * @return array<string, string>
     */
    public static function files(): array
    {
        $files = [self::DIR.'/README.md' => self::index()];
        foreach (array_keys(self::modules()) as $id) {
            $files[self::path($id)] = self::document($id);
        }

        return $files;
    }

    /**
     * The files that are missing or differ from the tool list, and the files of the folder that
     * no module has any more.
     *
     * @return list<string>
     */
    public static function stale(string $root): array
    {
        $files = self::files();
        $stale = [];
        foreach ($files as $rel => $content) {
            $path = $root.'/'.$rel;
            if (! is_file($path) || str_replace("\r\n", "\n", (string) file_get_contents($path)) !== $content) {
                $stale[] = $rel;
            }
        }
        foreach (glob($root.'/'.self::DIR.'/*.md') ?: [] as $path) {
            $rel = self::DIR.'/'.basename($path);
            if (! isset($files[$rel])) {
                $stale[] = $rel;
            }
        }

        return $stale;
    }
}
