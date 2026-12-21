<?php

namespace Tests\Feature;

use App\Services\Assistant\ModuleDocs;
use App\Services\Assistant\ToolCatalog;
use Tests\TestCase;

/**
 * Work row W-0520: the assistant has a documented setup for each way to reach it, and one document
 * for each module. The module documents are written from the tool list, and this test fails when
 * a module or a tool has no document or when a document is older than the tool list. So the
 * documentation ships with each module as it is built.
 *
 * Reads files and code only. No database.
 */
class AssistantModuleDocsTest extends TestCase
{
    private function source(string $rel): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(base_path($rel)));
    }

    public function test_each_way_to_reach_the_assistant_has_a_documented_setup(): void
    {
        // The app chat with speech in the browser, the TV, the speaker and satellites, and the phone channels.
        $needs = [
            'app.md' => ['microphone', '/workspace/jarvis'],
            'tv.md' => ['/pair', 'S3'],
            'speaker.md' => ['satellite', 'S1'],
            'phone.md' => ['/settings/notifications', '/share-in'],
        ];
        $this->assertSame(array_keys($needs), array_keys(ModuleDocs::SURFACE_GUIDES));
        foreach ($needs as $file => $words) {
            $doc = $this->source('docs/guides/assistant/'.$file);
            // Each guide has its five parts: what you need, the steps, the check, what it may do and what it may not do.
            foreach (['## What you need', '## Steps', '## Check that it works', '## What it may do', '## What it may not do'] as $part) {
                $this->assertStringContainsString($part, $doc, "$file lacks the part $part.");
            }
            foreach ($words as $word) {
                $this->assertStringContainsStringIgnoringCase($word, $doc, "$file does not name $word.");
            }
        }
    }

    public function test_every_module_and_every_tool_has_a_document_that_matches_the_tool_list(): void
    {
        $this->assertSame([], ModuleDocs::stale(base_path()), 'Run php artisan assistant:module-docs.');

        $modules = ModuleDocs::modules();
        // Every toolkit of the tool list is a module, and every tool is in the document of its module.
        $this->assertSame([], array_values(array_diff(array_keys(ToolCatalog::TOOLKITS), array_keys($modules))));
        $this->assertGreaterThanOrEqual(25, count($modules));
        $seen = 0;
        foreach (ToolCatalog::all() as $tool) {
            $doc = $this->source(ModuleDocs::path((string) $tool['toolkit']));
            $this->assertStringContainsString('### '.$tool['name'].' (`'.$tool['id'].'`)', $doc);
            $this->assertStringContainsString('- What it does: '.$tool['does'], $doc);
            $this->assertStringContainsString('- Reads: '.$tool['reads'], $doc);
            $this->assertStringContainsString('- Writes: '.$tool['writes'], $doc);
            $seen++;
        }
        $this->assertGreaterThanOrEqual(60, $seen);

        // Each document has the setup, the tools and the limits, and links the four set-up guides.
        foreach (array_keys($modules) as $id) {
            $doc = $this->source(ModuleDocs::path($id));
            foreach (['## Set up', '## Tools', '## Limits', ModuleDocs::SWITCH_PAGE] as $part) {
                $this->assertStringContainsString($part, $doc, "$id lacks $part.");
            }
            foreach (array_keys(ModuleDocs::SURFACE_GUIDES) as $guide) {
                $this->assertStringContainsString('](../'.$guide.')', $doc);
                $this->assertFileExists(base_path('docs/guides/assistant/'.$guide));
            }
            // Plain text: no long dash.
            $this->assertDoesNotMatchRegularExpression('/[\x{2014}\x{2013}]/u', $doc, "Dash in the document of $id.");
        }
    }

    public function test_a_tool_that_asks_first_and_a_tool_of_an_office_say_so(): void
    {
        $calendar = $this->source(ModuleDocs::path('calendar'));
        // Scheduling asks first. The agenda reads only and a guest may use it.
        $this->assertMatchesRegularExpression('/### Scheduling \(`schedule`\)\n\n(?:- [^\n]*\n)*- Approval: It asks you first\./', $calendar);
        $this->assertMatchesRegularExpression('/### Agenda \(`agenda`\)\n\n(?:- [^\n]*\n)*- Approval: It reads only\./', $calendar);
        $this->assertMatchesRegularExpression('/### Agenda \(`agenda`\)\n\n(?:- [^\n]*\n)*- Guest: /', $calendar);
        $this->assertStringContainsString('S1 (a device that only speaks)', $calendar);
        // A tool that needs an office names its role toolkit.
        $withRole = array_values(array_filter(ToolCatalog::all(), fn ($t) => $t['role_toolkit'] !== null));
        $this->assertNotSame([], $withRole);
        $doc = $this->source(ModuleDocs::path((string) $withRole[0]['toolkit']));
        $this->assertStringContainsString('- Office: offered only while you hold a role of the role toolkit `'.$withRole[0]['role_toolkit'].'`.', $doc);
        $this->assertStringContainsString('Some tools of this module are offered only while you hold an office.', $doc);
    }

    public function test_a_new_module_or_a_changed_document_fails_the_check(): void
    {
        $root = sys_get_temp_dir().'/w0520-'.bin2hex(random_bytes(4));
        mkdir($root.'/'.ModuleDocs::DIR, 0775, true);
        try {
            // An empty folder: every file is missing.
            $this->assertCount(count(ModuleDocs::files()), ModuleDocs::stale($root));
            foreach (ModuleDocs::files() as $rel => $content) {
                file_put_contents($root.'/'.$rel, $content);
            }
            $this->assertSame([], ModuleDocs::stale($root));
            // A document changed by hand, and a document of a module that does not exist.
            file_put_contents($root.'/'.ModuleDocs::path('calendar'), "changed by hand\n", FILE_APPEND);
            file_put_contents($root.'/'.ModuleDocs::DIR.'/made-up.md', "# Made up\n");
            $this->assertSame([ModuleDocs::path('calendar'), ModuleDocs::DIR.'/made-up.md'], ModuleDocs::stale($root));
        } finally {
            array_map('unlink', glob($root.'/'.ModuleDocs::DIR.'/*') ?: []);
            @rmdir($root.'/'.ModuleDocs::DIR);
            @rmdir($root.'/docs/guides/assistant');
            @rmdir($root.'/docs/guides');
            @rmdir($root.'/docs');
            @rmdir($root);
        }
    }

    public function test_the_command_checks_and_the_document_index_lists_the_modules(): void
    {
        $this->artisan('assistant:module-docs', ['--check' => true])->assertExitCode(0);
        $index = $this->source(ModuleDocs::DIR.'/README.md');
        foreach (ModuleDocs::modules() as $id => $m) {
            $this->assertStringContainsString('['.$m['name'].']('.basename(ModuleDocs::path($id)).')', $index);
        }
        $this->assertStringContainsString('(guides/assistant/modules/README.md)', $this->source('docs/README.md'));
    }
}
