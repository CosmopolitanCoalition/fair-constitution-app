<?php

namespace App\Services\Assistant\Sessions;

use App\Services\Assistant\Voice\CommandWords;
use App\Services\Flows\Spoken\SpokenWords;

/**
 * W-1113, lane 3 - the starting templates of a new assistant.
 *
 * A template is data: resources/registry/assistant_templates.json holds its id, icon, tools and the
 * owners it is offered for. Its texts are in the word list c_assistants, which the page reads too.
 * A template fills the form of a new assistant. After that the assistant is its owner's to change.
 */
final class AssistantTemplates
{
    public const CATALOGUE = 'c_assistants';

    /** @var ?list<array<string, mixed>> */
    private ?array $rows = null;

    public function __construct(private readonly SpokenWords $words) {}

    /** @return list<array{id: string, icon: string, tools: list<string>, owners: list<string>}> */
    public function all(): array
    {
        return $this->rows ??= json_decode((string) file_get_contents(resource_path('registry/assistant_templates.json')), true)['templates'];
    }

    /** The values a new assistant starts with, in the language of the person. Null for an id that is no template. */
    public function values(string $id, ?string $locale = null): ?array
    {
        foreach ($this->all() as $t) {
            if ($t['id'] === $id) {
                return ['name' => $this->text($id, 'name', $locale), 'subject' => $this->text($id, 'subject', $locale), 'directive' => $this->text($id, 'directive', $locale),
                    'tool_groups' => $t['tools'], 'template' => $id];
            }
        }

        return null;
    }

    /** The template these spoken words name ("writer", "network administrator"), or null. */
    public function named(string $words, ?string $locale = null): ?string
    {
        $said = CommandWords::norm($words);
        foreach ($this->all() as $t) {
            foreach ([$this->text($t['id'], 'name', $locale), ...explode(';', $this->text($t['id'], 'spoken', $locale))] as $name) {
                if ($said !== '' && CommandWords::norm($name) === $said) {
                    return $t['id'];
                }
            }
        }

        return null;
    }

    private function text(string $id, string $part, ?string $locale): string
    {
        return $this->words->t(['catalogue' => self::CATALOGUE], "tpl_{$id}_{$part}", [], $locale);
    }
}
