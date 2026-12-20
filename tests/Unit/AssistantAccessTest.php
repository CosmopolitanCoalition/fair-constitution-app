<?php

namespace Tests\Unit;

use App\Services\Assistant\AssistantAccess;
use App\Services\Node\NodeChoices;
use PHPUnit\Framework\TestCase;

/** W-0522 - the assistant never holds more than its owner allows. No database. */
class AssistantAccessTest extends TestCase
{
    private function access(): AssistantAccess
    {
        return new AssistantAccess(new NodeChoices());
    }

    public function test_defaults_allow_a_read_tool_on_an_owned_store(): void
    {
        $d = $this->access()->decideFrom([], 'agenda');

        $this->assertTrue($d['allowed']);
        $this->assertFalse($d['needs_approval']);
    }

    public function test_removing_the_read_right_on_the_store_denies_the_tool(): void
    {
        $choices = ['stores' => ['stores' => ['calendar' => ['assistant' => []]]]];
        $d = $this->access()->decideFrom($choices, 'agenda');

        $this->assertFalse($d['allowed']);
        $this->assertSame('missing-right-read', $d['reason']);
    }

    public function test_a_write_tool_needs_the_write_right(): void
    {
        $readOnly = ['stores' => ['stores' => ['tasks' => ['assistant' => ['read']]]]];

        $this->assertSame('missing-right-write', $this->access()->decideFrom($readOnly, 'tasks')['reason']);
        $this->assertTrue($this->access()->decideFrom([], 'tasks')['allowed']);
    }

    public function test_a_tool_the_person_switched_off_is_denied(): void
    {
        $d = $this->access()->decideFrom(['tools' => ['off' => ['contacts' => true]]], 'contacts');

        $this->assertSame('switched-off', $d['reason']);
    }

    public function test_tools_without_a_handler_and_unknown_tools_are_refused(): void
    {
        // Work row W-0915: the texts tool is built and always asks the owner.
        $texts = $this->access()->decideFrom([], 'texts');
        $this->assertTrue($texts['allowed'] && $texts['needs_approval']);
        $booking = $this->access()->decideFrom(['stores' => ['stores' => ['calendar' => ['assistant' => ['read', 'write']]]]], 'schedule');
        $this->assertTrue($booking['allowed'] && $booking['needs_approval'], 'Booking is built and always asks the owner.');
        $this->assertSame('not-built', $this->access()->decideFrom([], 'admin')['reason']);
        $this->assertSame('unknown-tool', $this->access()->decideFrom([], 'nope')['reason']);
    }

    public function test_each_store_class_has_its_rule(): void
    {
        // Owner-only: the person's own assistant. Never a guest on a shared display.
        $this->assertNull(AssistantAccess::classRule('owner-only', 'write'));
        $this->assertSame('guest-not-shared', AssistantAccess::classRule('owner-only', 'read', ['display_guest' => true]));

        // Household-shared: a member reads and writes, a guest reads, everyone else gets nothing.
        $this->assertSame('not-a-member', AssistantAccess::classRule('household-shared', 'read'));
        $this->assertNull(AssistantAccess::classRule('household-shared', 'write', ['member' => true]));
        $this->assertNull(AssistantAccess::classRule('household-shared', 'read', ['member' => true, 'guest' => true]));
        $this->assertSame('guest-read-only', AssistantAccess::classRule('household-shared', 'write', ['member' => true, 'guest' => true]));
        $this->assertNull(AssistantAccess::classRule('household-shared', 'read', ['display_guest' => true]));
        $this->assertSame('guest-read-only', AssistantAccess::classRule('household-shared', 'write', ['display_guest' => true]));

        // Organization, community and public: read. The assistant does not write them.
        $this->assertNull(AssistantAccess::classRule('organization', 'read'));
        $this->assertSame('owner-policy-not-set', AssistantAccess::classRule('organization', 'write'));
        $this->assertSame('guest-not-shared', AssistantAccess::classRule('organization', 'read', ['display_guest' => true]));
        $this->assertNull(AssistantAccess::classRule('community', 'quote'));
        $this->assertSame('community-read-only', AssistantAccess::classRule('community', 'write'));
        $this->assertNull(AssistantAccess::classRule('public', 'read', ['display_guest' => true]));
        $this->assertSame('community-read-only', AssistantAccess::classRule('public', 'write'));
        $this->assertSame('unknown-store', AssistantAccess::classRule('something-else', 'read'));
    }

    public function test_every_catalog_store_has_a_class_and_every_tool_a_toolkit(): void
    {
        foreach (\App\Support\NodeCatalog::datastores() as $store) {
            $this->assertContains(AssistantAccess::storeClass($store), AssistantAccess::CLASSES, $store['id']);
        }
        foreach (\App\Support\NodeCatalog::assistantTools() as $tool) {
            $this->assertArrayHasKey(AssistantAccess::toolkitOf($tool), AssistantAccess::TOOLKIT_ROLES, $tool['id']);
        }
        $this->assertSame('organization', $this->access()->decideFrom([], 'my_organizations')['toolkit']);
        $this->assertSame('personal', $this->access()->decideFrom([], 'agenda')['toolkit']);
    }

    public function test_a_guest_on_a_shared_display_reads_shared_stores_only(): void
    {
        $a = $this->access();

        $this->assertTrue($a->decideGuest('agenda')['allowed']);
        $this->assertTrue($a->decideGuest('tasks', ['action' => 'list'])['allowed']);
        $this->assertSame('guest-read-only', $a->decideGuest('tasks', ['action' => 'add'])['reason']);
        $this->assertSame('guest-read-only', $a->decideGuest('journal')['reason']);
        $this->assertSame('guest-not-shared', $a->decideGuest('inbox_summary')['reason']);
        $this->assertSame('guest-read-only', $a->decideGuest('schedule')['reason']);
        $this->assertSame('guest-read-only', $a->decideGuest('nope')['reason']);
    }

    public function test_every_refusal_has_a_plain_sentence(): void
    {
        foreach (['switched-off', 'kit-off', 'missing-right-read', 'role-not-held', 'not-a-member', 'guest-read-only', 'guest-not-shared', 'owner-policy-not-set', 'community-read-only', 'vault-is-never-read', 'not-built'] as $reason) {
            $text = AssistantAccess::sentence($reason);
            $this->assertNotSame('', $text);
            $this->assertStringNotContainsString($reason, $text, 'The person reads words, not a code.');
        }
    }
}
