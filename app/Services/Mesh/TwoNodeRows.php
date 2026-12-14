<?php

namespace App\Services\Mesh;

/**
 * The open work rows that wait for a second node (blocker second_node), with the steps of the
 * two-node check that answer each one.
 *
 * This list was read from docs/plans/ui/tools/work.json on 2026-12-13 and is kept here, so the
 * check never reads the docs folder at run time. When the work list gains or closes a row with
 * blocker second_node, change this list by hand in the same commit.
 *
 * `steps` names the steps of TwoNodeCheck that give the row its result. `by_hand` is what the
 * script cannot see and the operator checks himself after the run. A row with no steps has no
 * scripted check: its export note says so and repeats what to check by hand.
 */
final class TwoNodeRows
{
    public const READ_FROM = 'docs/plans/ui/tools/work.json';

    public const READ_ON = '2026-12-13';

    /** @var list<array{id: string, title: string, steps: list<string>, by_hand: ?string}> */
    public const ROWS = [
        ['id' => 'W-0499', 'title' => 'Home box reach: relay for boxes behind a router',
            'steps' => ['link_state', 'reach'],
            'by_hand' => 'A household box behind a home router joins the mesh through a community relay. The relay sees only text it cannot read.'],
        ['id' => 'W-0500', 'title' => 'Client finds its nearest box',
            'steps' => ['reach', 'fingerprint'],
            'by_hand' => 'In a browser, the client connects to the nearest box that offers the data, falls back to the next one, shows which box it uses and lets the person pick another.'],
        ['id' => 'W-0503', 'title' => 'Consent ledger and signed grants between boxes',
            'steps' => ['link_state', 'ledger_grant', 'delivery_retry'],
            'by_hand' => null],
        ['id' => 'W-0505', 'title' => 'Self-selecting replication: encrypted copies, proofs, repair, revoke',
            'steps' => ['sealed_copy'],
            'by_hand' => 'A failing holder is flagged and the copy is repaired on another box.'],
        ['id' => 'W-0528', 'title' => 'Peer links from the Sharing page',
            'steps' => ['link_state', 'fingerprint'],
            'by_hand' => 'Either side ends the link from the Sharing page, and the other side shows it as ended.'],
        ['id' => 'W-0546', 'title' => 'Messaging that replaces WhatsApp, Signal and Telegram',
            'steps' => ['message_relay'],
            'by_hand' => 'Send media and make a call to a person on the other node.'],
        ['id' => 'W-0550', 'title' => 'Node capability: what runs here and what comes from another node',
            'steps' => ['reach', 'capability_read'],
            'by_hand' => 'The same screens show data that comes from the other node.'],
        ['id' => 'W-0559', 'title' => 'Onboarding and setup for a fresh node (J-0126 to J-0133, J-0237)',
            'steps' => [],
            'by_hand' => 'Install a new box with one command. It checks its hardware and walks its owner through setup and credentials.'],
        ['id' => 'W-0617', 'title' => 'Shared calendars, notes and files seen from a linked node',
            'steps' => ['ledger_grant', 'granted_read'],
            'by_hand' => 'On node B the person sees the calendar, the note and the file. After the grant ends they are gone on the next read.'],
        ['id' => 'W-0618', 'title' => 'Household rules enforced across two boxes',
            'steps' => ['household_approval'],
            'by_hand' => 'An act approved on box A alone does not pass. After the approval on box B it passes on both boxes.'],
        ['id' => 'W-0620', 'title' => 'Two-node results recorded against each open work row',
            'steps' => ['link_state', 'fingerprint', 'reach', 'capability_read', 'ledger_grant', 'delivery_retry', 'granted_read', 'sealed_copy', 'household_approval', 'message_relay', 'subkey_relay', 'cleanup'],
            'by_hand' => 'Apply the exported block with apply_work_changes.py so every row holds its dated note.'],
        ['id' => 'W-0668', 'title' => 'Sealed copies to a second node the operator owns; one restore drill',
            'steps' => ['sealed_copy'],
            'by_hand' => 'Copies run on a schedule. One restore drill brings a chosen item back and it matches the original.'],
    ];
}
