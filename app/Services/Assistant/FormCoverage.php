<?php

namespace App\Services\Assistant;

use App\Domain\Forms\FormRegistry;

/**
 * W-0602 - the coverage pin: every constitutional form, and the assistant tool that can file it.
 *
 * A form is filed by one of three:
 *   own      a tool made for that one form (the ballot cards file F-IND-007, F-IND-008 and F-ORG-010)
 *   general  the general form tool, for the forms it has a field list for (W-0596)
 *   none     no tool. The person files it on its page.
 *
 * The answer is read from the code: the form registry, the handler list of the assistant, and
 * the field list of the general form tool when that tool is built on this node. No database is read.
 *
 * The list of forms with no tool is pinned in a file the desk reads (PIN). The pin test fails
 * when the list in the code and the list in the file differ. The file is written again by
 * `php artisan assistant:tool-coverage --write --note="..."`, and a note is required.
 */
class FormCoverage
{
    /** The pinned file, from the base of the application. */
    public const PIN = 'tests/fixtures/assistant_form_coverage.json';

    /** Forms that a tool of their own files: form id => tool id. */
    public const OWN = ['F-IND-007' => BallotTools::CAST, 'F-IND-008' => BallotTools::REFERENDUM, 'F-ORG-010' => BallotTools::BOARD_CHAIR];

    /** The id of the general form tool. */
    public const GENERAL = 'frm_file_form';

    /** The class that holds the field lists of the general form tool, on a node where it is built. */
    private const FIELD_LISTS = 'App\\Services\\Assistant\\Forms\\FormFields';

    /** True when the general form tool is built on this node. */
    public static function generalBuilt(): bool
    {
        return AssistantTools::has(self::GENERAL) && class_exists(self::FIELD_LISTS) && method_exists(self::FIELD_LISTS, 'coverage');
    }

    /**
     * Every form of the registry, in registry order, with its tool.
     *
     * @return list<array{id: string, name: string, via: string, tool: ?string}>
     */
    public static function rows(): array
    {
        $general = self::generalForms();
        $out = [];
        foreach (FormRegistry::FORMS as $id => $meta) {
            $own = self::OWN[$id] ?? null;
            $tool = match (true) {
                $own !== null && AssistantTools::has($own) => $own,
                in_array($id, $general, true) => self::GENERAL,
                default => null,
            };
            $out[] = ['id' => (string) $id, 'name' => (string) $meta['name'],
                'via' => $tool === null ? 'none' : ($tool === self::GENERAL ? 'general' : 'own'), 'tool' => $tool];
        }

        return $out;
    }

    /** @return list<string> the ids of the forms no assistant tool can file, in registry order */
    public static function withNoTool(): array
    {
        $out = [];
        foreach (self::rows() as $row) {
            if ($row['tool'] === null) {
                $out[] = $row['id'];
            }
        }

        return $out;
    }

    /** The key of the pinned list that matches this node: with the general form tool, or without it. */
    public static function state(): string
    {
        return self::generalBuilt() ? 'with_general_form_tool' : 'without_general_form_tool';
    }

    /**
     * The pinned file as it is on disk, or null when it is absent or not readable.
     *
     * @return array<string, mixed>|null
     */
    public static function pinned(): ?array
    {
        $path = base_path(self::PIN);
        $read = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($read) ? $read : null;
    }

    /**
     * Writes the pinned file for the state of this node. The list of the other state is kept.
     * Returns the path written.
     */
    public static function write(string $note): string
    {
        $state = self::state();
        $pin = self::pinned() ?? [];
        $lists = is_array($pin['with_no_tool'] ?? null) ? $pin['with_no_tool'] : [];
        $lists[$state] = self::withNoTool();
        $notes = is_array($pin['notes'] ?? null) ? $pin['notes'] : [];
        $notes[$state] = $note;
        $rows = self::rows();
        // Lane N1: each form with no tool carries its written reason of law or safety, where the general tool is built.
        $reasons = is_array($pin['reasons'] ?? null) ? $pin['reasons'] : [];
        if (self::generalBuilt()) {
            $reasons = [];
            $fields = self::FIELD_LISTS;
            foreach (self::withNoTool() as $id) {
                $reasons[$id] = $fields::refusal($id);
            }
        }
        $body = [
            'about' => __('Every constitutional form and the assistant tool that can file it. Written by: php artisan assistant:tool-coverage --write --note="why the list changed". The pin test compares with_no_tool with the code.'),
            'total_forms' => count($rows),
            'notes' => $notes,
            'with_no_tool' => $lists,
            'reasons' => $reasons,
            'written_for' => $state,
            'forms' => $rows,
        ];
        $path = base_path(self::PIN);
        file_put_contents($path, json_encode($body, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n", LOCK_EX);

        return $path;
    }

    /**
     * The ids the general form tool files: the forms its field list reports as covered.
     * Empty on a node where that tool is not built.
     *
     * @return list<string>
     */
    private static function generalForms(): array
    {
        if (! self::generalBuilt()) {
            return [];
        }
        $out = [];
        $lists = self::FIELD_LISTS;
        foreach ($lists::coverage() as $row) {
            if (($row['status'] ?? null) === 'covered') {
                $out[] = (string) $row['id'];
            }
        }

        return $out;
    }
}
