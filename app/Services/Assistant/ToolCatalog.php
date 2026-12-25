<?php

namespace App\Services\Assistant;

use App\Services\Node\NodeChoices;
use App\Services\Node\NodeKits;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0525 - the one owner of the assistant's tools.
 *
 * It answers: which tools exist, which toolkit and node kit each belongs to, whether it is
 * built, what it reads and writes in plain words, and whether it asks for approval first.
 * It also owns the switches. Three owners can switch a tool or a whole toolkit off:
 *
 *   the node       the operator forbids it for everyone on this node
 *   a household    the head switches it off for the household's shared display
 *   a person       the person switches it off for their own assistant
 *
 * The node comes first, then the household, then the person. A switch only takes away.
 * Nobody can switch on what an owner above them switched off.
 *
 * The household switch applies to a turn on that household's shared display: a guest turn,
 * and the turn of a member who took the display over. A person's own devices follow the
 * node and the person only.
 *
 * A person's switches are kept with their other node choices (NodeChoices, key "tools").
 * Node and household switches are rows in assistant_tool_switches. A row means "off".
 *
 * A switch is one part of the answer. The permission check (AssistantAccess) reads the switches
 * here and then checks the person's current roles, the policy of the store and the person's rights.
 */
class ToolCatalog
{
    /** The owner name of the node's own rows in assistant_tool_switches. */
    public const NODE = 'node';

    /** Toolkits: groups of tools a person can switch as one. */
    public const TOOLKITS = [
        'calendar' => ['name' => 'Calendar', 'note' => 'Reads your events and adds new ones.'],
        'mail' => ['name' => 'Mail', 'note' => 'Reads your inbox and drafts replies.'],
        'tasks' => ['name' => 'Tasks', 'note' => 'Reads, adds and changes tasks.'],
        'people' => ['name' => 'Contacts', 'note' => 'Finds people in your contacts.'],
        'notes' => ['name' => 'Notes', 'note' => 'Reads and saves notes.'],
        'phone' => ['name' => 'Phone and texts', 'note' => 'Calls and text messages.'],
        'media' => ['name' => 'Media', 'note' => 'Plays music and video.'],
        'daily' => ['name' => 'Daily summary', 'note' => 'One summary of your day.'],
        'organizations' => ['name' => 'Organizations', 'note' => 'Lists the organizations you belong to.'],
        'node' => ['name' => 'This box', 'note' => 'Health of this box and outside accounts.'],
        'screens' => ['name' => 'Screens', 'note' => 'Opens a page on this screen or on one of your paired screens.'],
        // Lane role-rail.
        'offices' => ['name' => 'Offices you hold', 'note' => 'Reads the seats you hold now. These tools are there only while you hold the seat.'],
        // form-tools lane (W-0596)
        'forms' => ['name' => 'Forms', 'note' => 'Lists the forms your roles allow and files one after you approve it.'],
        // Lane this-context (W-0598).
        'this' => ['name' => 'The item in front of you', 'note' => 'Tells you about the election, bill, petition, court case, organization or place you have open.'],
        // community-read lane (W-0599)
        'community' => ['name' => 'Community', 'note' => 'Reads open elections, your representatives, bills, meetings, your cases and your balance.'],
        // Work row W-1117.
        'outside_money' => ['name' => 'Outside money', 'note' => 'Reads the balances and transactions of the banks and exchanges you connected. It never moves money.'],
        // Lane personal-acts (W-0600).
        'household_acts' => ['name' => 'Household', 'note' => 'Invites a person to a household you head, after you approve it.'],
        'messages_posts' => ['name' => 'Messages and posts', 'note' => 'Sends a message or writes a post, after you approve it.'],
        'my_settings' => ['name' => 'My settings', 'note' => 'Changes one of a short list of your own settings, after you approve it.'],
        'home_devices' => ['name' => 'Home devices', 'note' => 'Switches one of your connected devices, after you approve it.'],
        // Lane routines-tools (W-0601).
        'community' => ['name' => 'Community', 'note' => 'Reads the public record of the communities you live in.'],
        // Lane ballot-path (W-0602).
        'voting' => ['name' => 'Voting', 'note' => 'Carries your choices to a ballot. Nothing is cast before you approve the ballot card.'],
        // Lane timers (W-0623).
        'timers' => ['name' => 'Timers and alarms', 'note' => 'Sets, reads, pauses and cancels your own timers and alarms.'],
        // Lane content-tools (W-0640).
        'content' => ['name' => 'Video projects', 'note' => 'Says where your video projects stand, and starts a cut, a translation or the preparation of a recording after you approve it.'],
        // Lane publish-tools (W-0647).
        'publishing' => ['name' => 'Decks and outside posts', 'note' => 'Builds a deck, drafts outside posts, sets the time of a draft and reads your post queue. It makes only drafts. You approve each post yourself. It also reads your archive, your paid ads and the numbers of your posts.'],
        // Lane watches (W-0737).
        'watches' => ['name' => 'Watches', 'note' => 'Tells you when something happens: a measure crosses a value, a device changes, a timer ends or an event starts.'],
        // Lane network-voice (W-0738).
        'network' => ['name' => 'Machines and network', 'note' => 'Reads the open Zabbix problems, acknowledges one after you approve it, graphs a measure and finds the access point of a device.'],
        // Lane routine-pack (W-0677).
        'routines' => ['name' => 'Routines', 'note' => 'Lists your routines with how each one starts, and starts one by its name.'],
        // W-1037.
        'sites' => ['name' => 'Websites', 'note' => 'Says how your sites, their imports and their moves are, and makes the file that moves a site to another box after you approve it.'],
        // Row W-1115.
        'signatures' => ['name' => 'Documents to sign', 'note' => 'Says which documents wait for your signature, and sends, confirms or cancels one after you approve it. You sign by your own hand in the signing program.'],
        // Work row W-0867.
        'guides' => ['name' => 'Guides', 'note' => 'Starts a guide, for practice or for real, and reads its steps. A real act shows a card, and nothing is filed before you approve that card.'],
    ];

    /**
     * Every tool. "class" is the safety class: R reads, W makes a change the owner can undo,
     * A asks the owner before it acts. "store" is the datastore the tool uses, if any.
     * "state" is what is claimed here: built, partial or planned. A tool with no handler in
     * AssistantTools is reported as not built, whatever this says.
     * "role_toolkit" is optional. It names a role toolkit of the permission check (AssistantAccess::TOOLKIT_ROLES).
     * A tool that names one is offered and run only while the person holds a role of that toolkit.
     * The words that start a tool are not here: see phrases().
     */
    private const TOOLS = [
        ['id' => 'agenda', 'name' => 'Agenda', 'toolkit' => 'calendar', 'does' => 'Read today\'s and this week\'s events.', 'reads' => 'Your calendar and the calendars your household shares.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => 'calendar', 'state' => 'built'],
        ['id' => 'inbox_summary', 'name' => 'Inbox summary', 'toolkit' => 'mail', 'does' => 'Count unread and flagged mail and name the newest unread.', 'reads' => 'The sender and subject of your mail.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S1', 'store' => 'inbox', 'state' => 'built'],
        ['id' => 'tasks', 'name' => 'Tasks and reminders', 'toolkit' => 'tasks', 'does' => 'List open tasks and add a task.', 'reads' => 'Your open tasks and the lists your household shares.', 'writes' => 'New tasks on your own list.', 'class' => 'W', 'min_surface' => 'S2', 'store' => 'tasks', 'state' => 'partial'],
        // W-1109. The logic is in App\Services\Tasks\SpokenWorkList. A task is named by its number.
        ['id' => 'tsk_list', 'name' => 'Read a task list', 'toolkit' => 'tasks', 'does' => 'Read one task of a list by its number: its status, what blocks it, the tasks it waits on, who does it and its last change. Or read the open tasks, the blocked tasks, or the tasks given to the person.', 'reads' => 'Your task lists, and the lists of your households and organizations that you may see.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => 'tasks', 'state' => 'built'],
        ['id' => 'tsk_change', 'name' => 'Change a task of a list', 'toolkit' => 'tasks', 'does' => 'Change one task of a list by its number: its status, its note, what blocks it, who does it, its section, or a task it waits on. Or add a task to a list. The history of the task names the assistant and you.', 'reads' => 'The task and its list.', 'writes' => 'The task and one line of its history, on a list that you may change.', 'class' => 'W', 'min_surface' => 'S2', 'store' => 'tasks', 'state' => 'built'],
        ['id' => 'contacts', 'name' => 'Contact search', 'toolkit' => 'people', 'does' => 'Find a person and their lines.', 'reads' => 'Names, organizations, email addresses and phone numbers in your contacts.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => 'contacts', 'state' => 'built'],
        ['id' => 'schedule', 'name' => 'Scheduling', 'toolkit' => 'calendar', 'does' => 'Book an event on the calendar. Asks the owner first.', 'reads' => 'Nothing.', 'writes' => 'One new event on your own calendar, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => 'calendar', 'state' => 'built'],
        ['id' => 'draft_mail', 'name' => 'Draft and send mail', 'toolkit' => 'mail', 'does' => 'Write a mail to a contact or an address. It goes out only after you approve it.', 'reads' => 'The email address of the contact you name.', 'writes' => 'One mail in your outgoing mail, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => 'inbox', 'state' => 'built'],
        ['id' => 'texts', 'name' => 'Texts', 'toolkit' => 'phone', 'does' => 'Send a text to a contact or a number. It is sent only after you approve it.', 'reads' => 'The number of the contact you name.', 'writes' => 'A text, sent only after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'phone', 'name' => 'Softphone', 'toolkit' => 'phone', 'does' => 'Call a contact or a number. Asks you before every dial.', 'reads' => 'The number of the contact you name.', 'writes' => 'A phone call, placed only after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        // The phone assistant (W-0622). The logic is in App\Services\Outside\SpokenPhoneAssistant. The summaries hold words of callers, so they are data.
        ['id' => 'pha_calls', 'name' => 'Calls the phone assistant answered', 'toolkit' => 'phone', 'does' => 'Say what the callers wanted that your phone assistant answered: when each call came, how it ended and its summary.', 'reads' => 'The summaries and the messages of the calls your phone assistant answered.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'pha_switch', 'name' => 'Switch the phone assistant', 'toolkit' => 'phone', 'does' => 'Switch the phone assistant of your telephone numbers on or off. Give state on or off, or the person\'s words in text. On also adds the rule that sends callers to it.', 'reads' => 'Your telephone numbers and their rules for calls.', 'writes' => 'The switch of your phone assistant, and one rule for calls when you switch it on.', 'class' => 'W', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        // Work row W-1119: the running parts of the call this person is in.
        ['id' => 'mtg_state', 'name' => 'What runs in my call', 'toolkit' => 'phone', 'does' => 'Say what runs in the call you are in now: the transcript, the speaker names, the recording, the captions, the broadcast and the streams of other tools, who turned each one on, and what you may change.', 'reads' => 'The call you are in, and the state of its room.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'mtg_turn', 'name' => 'Turn a part of my call on or off', 'toolkit' => 'phone', 'does' => 'Turn the transcript, the speaker names or the captions of the call you are in on or off, or stop a recording or a broadcast. Give item and state, or the person\'s words in text. To stop the transcript of a public body, give the reason. A recording and a broadcast start in the call window, where the person makes the choice. For the item streams (a stream of OBS, a camera or another box in the call): on lets the waiting one in, off takes it out, mute and unmute change its sound.', 'reads' => 'The call you are in, and the state of its room.', 'writes' => 'The transcript, the speaker names, the recording, your captions, the broadcast or the streams of the room, as far as the rules of the room let you.', 'class' => 'W', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'mtg_voice', 'name' => 'My voice in meetings', 'toolkit' => 'phone', 'does' => 'Say whether meetings may use your voice print to write your name beside your words, or take that agreement back. Give state off, or the person\'s words in text. To give the agreement, the person presses the switch on the page Your voice.', 'reads' => 'Whether this box has your voice print, and your agreement.', 'writes' => 'Your agreement, when you take it back.', 'class' => 'W', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'chn_send', 'name' => 'Send on a messaging channel', 'toolkit' => 'phone', 'does' => 'Send one text through your own Telegram bot or WhatsApp Business number. Give the channel (telegram or whatsapp), the receiver and the full text. It is sent only after you approve it.', 'reads' => 'Nothing.', 'writes' => 'One message on Telegram or WhatsApp, sent only after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'play', 'name' => 'Play', 'toolkit' => 'media', 'does' => 'Play a title from your media folder on a speaker, a speaker group or this screen. With no title, go on with what was playing.', 'reads' => 'The file names in your media folder and the names of your speakers.', 'writes' => 'What plays on a speaker or on this screen.', 'class' => 'W', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'pause', 'name' => 'Pause', 'toolkit' => 'media', 'does' => 'Pause or stop what plays on a speaker or on this screen.', 'reads' => 'The names of your speakers.', 'writes' => 'What plays on a speaker or on this screen.', 'class' => 'W', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'next', 'name' => 'Next', 'toolkit' => 'media', 'does' => 'Skip to the next title, or go back one, on a speaker or on this screen.', 'reads' => 'The names of your speakers.', 'writes' => 'What plays on a speaker or on this screen.', 'class' => 'W', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'volume', 'name' => 'Volume', 'toolkit' => 'media', 'does' => 'Set the volume of a speaker, or turn it up or down.', 'reads' => 'The names of your speakers.', 'writes' => 'The volume of a speaker or of this screen.', 'class' => 'W', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'journal', 'name' => 'Journal and notes', 'toolkit' => 'notes', 'does' => 'Save a note and read your latest notes.', 'reads' => 'Your notes and the notes your household shares.', 'writes' => 'New notes of your own.', 'class' => 'W', 'min_surface' => 'S2', 'store' => 'assistant_memory', 'state' => 'built'],
        // Work row W-0920: "did the backup run" answered from the backup status, with no guide open. The owner hears the
        // state; another person hears that only the owner makes and checks backups.
        // Work row W-1111: a change of the code of this box, asked by voice or in the chat. The tool files the request and says where it
        // stands. It never approves, joins, rolls back or offers a change: the owner does that on the code changes page.
        ['id' => 'cdw_change', 'name' => 'Code changes', 'toolkit' => 'node', 'does' => 'Ask the coding agent of this box for a change of its code, or say where the newest change request stands. Give the person\'s words in text, for example: change the code so that the task page shows the due day, how is my code change going, show my code changes. To file a change whose words have another form, give the change in request. Only an owner of the box can ask. The owner reads and approves each change on the code changes page; this tool cannot approve one.', 'reads' => 'The change requests of this box and what the coding agent printed.', 'writes' => 'One new change request. No code of the box changes before the owner approves it on the page.', 'class' => 'W', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'bkp_status', 'name' => 'Backup status', 'toolkit' => 'node', 'does' => 'Say whether the backups of this box ran and passed their checks.', 'reads' => 'The backup status of this box: the newest backup of each kind, its check and its copy.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        // Rows W-0511, W-0513. The logic is in App\Services\Backup\SpokenBackups. Only the owner of the box is heard. No place, key or folder is set here.
        ['id' => 'bkp_act', 'name' => 'Backups: run, plan and test', 'toolkit' => 'node', 'does' => 'Start a backup now, set how often a kind of backup runs, test that the newest backup can be restored, or let the backup drive go so it can be unplugged. A card shows the act first, and it runs only after you approve it.', 'reads' => 'The plan of the backups and the place they go to.', 'writes' => 'The plan of a backup, or the start of one backup or one restore test, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        // Work row W-1116: how the person shows on the map. The logic is in App\Services\Atlas\SpokenMapChoice, the rules in MapChoices.
        ['id' => 'mpc_read', 'name' => 'How you show on the map', 'toolkit' => 'my_settings', 'does' => 'Say how the person shows on the map and who sees it. The operator also hears it for this box.', 'reads' => 'Your own map choice.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'mpc_set', 'name' => 'Change how you show on the map', 'toolkit' => 'my_settings', 'does' => 'Hide the person on the map, count them without a name, or show them as a whole area of their confirmed home. A closer square is picked on the Map settings page.', 'reads' => 'Your own map choice and the names of the places of your confirmed home.', 'writes' => 'Your map choice, after you approve the sentence that says what will show and who sees it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'mpc_who', 'name' => 'Who shows on the map', 'toolkit' => 'my_settings', 'does' => 'Say how many people, organizations and boxes show on the map to the person, for the whole map or one place, and the names they opened.', 'reads' => 'The map entries that were opened to you, on this box and from linked boxes.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        // Work row W-1108: the one list of connections (Integrations\ConnectionList). It opens no guide and takes no key.
        ['id' => 'cnl_connections', 'name' => 'Connections to offer', 'toolkit' => 'node', 'does' => 'Say which outside services are connected, put off or not wanted. Put one off with a reminder tonight, tomorrow, at the weekend or next week, say no to one, or offer one again.', 'reads' => 'The names of your connected services and your answers for the others. No key.', 'writes' => 'Your answer for one connection, and one task with the reminder.', 'class' => 'W', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        // Work row W-1116: the linked boxes. The logic is in App\Services\Mesh\MeshStatusTools.
        ['id' => 'msh_status', 'name' => 'Status of the linked boxes', 'toolkit' => 'node', 'does' => 'Say which linked box answers and what needs attention: a box that does not answer, a key that is not accepted, messages that wait. The owner of the box also hears about copies, backups, certificates, domains, versions and requests to join.', 'reads' => 'The state of the linked boxes and the list of what needs attention, as you see them on the page of the linked boxes.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'msh_check', 'name' => 'Check the linked boxes now', 'toolkit' => 'node', 'does' => 'Ask every linked box now if it is there, and send the messages that wait again. Only the owner of the box.', 'reads' => 'The state of the linked boxes.', 'writes' => 'The result of the check, and the messages that waited, sent again. It runs after your approval.', 'class' => 'W', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        // W-1120. The logic is in App\Services\Integrations\SpokenSignups. No outside service is called and no paid link opens by itself.
        ['id' => 'suc_where', 'name' => 'Where to sign up', 'toolkit' => 'node', 'does' => 'Say where to make an account at an outside service, and who gets the credit when the person signs up there. Give the person\'s words in text.', 'reads' => 'The list of sign-up pages, the public sign-up codes the person may see, and the receiver the person chose.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'suc_set', 'name' => 'Sign-up credits', 'toolkit' => 'node', 'does' => 'Choose who gets the credit when the person signs up at an outside service. The owner of the box also sets the default of the box and shows the codes of an organization to everybody. The owner and an officer save, switch or take away a public sign-up code. A card names the receiver. Nothing changes before you approve the card.', 'reads' => 'The receivers the person may see, and the organizations whose codes the person manages.', 'writes' => 'The choice of the person, the default of the box or one public code, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        // Rows W-0779, W-0793: the map data and the communities of Earth: the state in words, the request of the owner, and the stop.
        ['id' => 'mbd_status', 'name' => 'Map data status', 'toolkit' => 'node', 'does' => 'Say whether this box holds the map and the communities of Earth, and how far a download is.', 'reads' => 'The state of the map data files of this box and of their download.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'mbd_get', 'name' => 'Get the map data', 'toolkit' => 'node', 'does' => 'Ask this box to download the map and the communities of Earth from another box, in the background. Only the owner of the box.', 'reads' => 'The state of the map data files of this box.', 'writes' => 'The request for the files. The download starts after your approval.', 'class' => 'W', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'mbd_stop', 'name' => 'Stop the map data download', 'toolkit' => 'node', 'does' => 'Stop the download of the map data. The part that is here stays. Only the owner of the box.', 'reads' => 'The state of the map data files of this box.', 'writes' => 'The stop of the download.', 'class' => 'W', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        // Rows W-0501, W-0539, W-0673: the mail line, the mail records, the names at home and the tunnel. Only the owner of the box uses them.
        ['id' => 'nbx_status', 'name' => 'Mail line and names at home', 'toolkit' => 'node', 'does' => 'Say how the mail line of this box and its names at home stood at the last test.', 'reads' => 'The last test of the mail line and of the names at home.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'nbx_mail_test', 'name' => 'Test the mail line', 'toolkit' => 'node', 'does' => 'Test if this box can send mail to other mail servers, and if mail from outside reaches it.', 'reads' => 'The answer of two mail servers and of one linked box.', 'writes' => 'The result of the test, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'nbx_records', 'name' => 'Write the mail records', 'toolkit' => 'node', 'does' => 'Put the DNS records of the mail names of this box in place, where this box may write them.', 'reads' => 'The mail names of this box and their DNS records.', 'writes' => 'The mail records in the DNS, after you approve it. A record a person made stays.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'nbx_names_test', 'name' => 'Test the names at home', 'toolkit' => 'node', 'does' => 'Look if each name of your boxes goes straight to its box on the home network.', 'reads' => 'The answer of the DNS server at home, and of each linked box.', 'writes' => 'The result of the test, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'nbx_tunnel', 'name' => 'Make a tunnel', 'toolkit' => 'node', 'does' => 'Make a tunnel so that people reach this box from outside at one name. This box must keep the DNS key of the domain. Give the full name.', 'reads' => 'The domain and the tunnels of your account at the DNS provider.', 'writes' => 'One tunnel and one DNS record at the provider, and the outside address of this box, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        // Row W-1112: the open ports of this box and its firewall. Only the owner of the box uses them.
        ['id' => 'nbx_ports', 'name' => 'What is open on this box', 'toolkit' => 'node', 'does' => 'Say which services of this box answer, from where, and which open port is not on the list.', 'reads' => 'What the firewall helper saw on this box.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'nbx_close', 'name' => 'Close the box', 'toolkit' => 'node', 'does' => 'Close this box to everything that is not on its list. It opens again after two minutes unless you keep it closed.', 'reads' => 'The list of services of this box.', 'writes' => 'The firewall of this box, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'nbx_keep', 'name' => 'Keep the box closed', 'toolkit' => 'node', 'does' => 'Keep this box closed after you saw that it still works. Only in the two minutes after you closed it.', 'reads' => 'The state of the firewall.', 'writes' => 'The firewall of this box, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'nbx_open', 'name' => 'Stop blocking', 'toolkit' => 'node', 'does' => 'Let the firewall of this box only watch again, so nothing is blocked.', 'reads' => 'The state of the firewall.', 'writes' => 'The firewall of this box, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'nbx_port_reach', 'name' => 'Who reaches a service', 'toolkit' => 'node', 'does' => 'Say from where one service of this box may be reached: this box only, at home, linked boxes, or everywhere.', 'reads' => 'The list of services of this box.', 'writes' => 'The list of services and the firewall, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        // Row W-1112: the private network between linked boxes. Only the owner of the box uses them.
        ['id' => 'pvn_state', 'name' => 'State of the private network', 'toolkit' => 'node', 'does' => 'Say whether this box is on the private network, which box is the meeting point, and which boxes are there.', 'reads' => 'The private network of this box.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'pvn_serve', 'name' => 'Be the meeting point', 'toolkit' => 'node', 'does' => 'Make this box a meeting point of the private network. The first one is in use, the others stand ready.', 'reads' => 'The name of this box.', 'writes' => 'The two programs of the private network on this box, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'pvn_stop', 'name' => 'Stop the meeting point', 'toolkit' => 'node', 'does' => 'Stop the meeting point on this box. A box that stands ready takes the role.', 'reads' => 'The private network of this box.', 'writes' => 'The meeting point on this box, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'pvn_join', 'name' => 'Join the private network', 'toolkit' => 'node', 'does' => 'Bring this box onto the private network of a linked box. Give the name of the box when more than one offers it.', 'reads' => 'The meeting points of linked boxes.', 'writes' => 'The private network of this box, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'pvn_leave', 'name' => 'Leave the private network', 'toolkit' => 'node', 'does' => 'Take this box off the private network. Linked boxes still reach it the way they did before.', 'reads' => 'The private network of this box.', 'writes' => 'The private network of this box, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'pvn_move', 'name' => 'Move the meeting point', 'toolkit' => 'node', 'does' => 'Give the role of the meeting point to another box that stands ready, or take it to this box when the other one is gone.', 'reads' => 'The boxes on the private network.', 'writes' => 'Which box is the meeting point, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'pvn_itself', 'name' => 'Move the role by itself', 'toolkit' => 'node', 'does' => 'Say whether this box takes the role of the meeting point by itself when the other box is gone.', 'reads' => 'The private network of this box.', 'writes' => 'One switch of this box, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'pvn_enter', 'name' => 'Come in through a linked box', 'toolkit' => 'node', 'does' => 'Let the visitors of this box come in through a linked box that has a public address. The nearest one is used, or the one you name.', 'reads' => 'The linked boxes that let others in, and the names of this box.', 'writes' => 'The way in of this box and the DNS record of its name, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'pvn_enter_stop', 'name' => 'Stop the way in through a linked box', 'toolkit' => 'node', 'does' => 'Close the way in through the linked box. Visitors from outside do not reach this box that way any more.', 'reads' => 'The way in of this box.', 'writes' => 'The way in of this box, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'pvn_carry', 'name' => 'Let linked boxes in', 'toolkit' => 'node', 'does' => 'Say whether linked boxes may come in through this box, for all of them or for one box that you name.', 'reads' => 'The linked boxes that come in through this box.', 'writes' => 'One switch of this box, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        // Row W-1112: the phones and computers of the household on the private network. A new one is added in the guide own-device, because its code is a secret.
        ['id' => 'pvd_list', 'name' => 'Devices on the private network', 'toolkit' => 'node', 'does' => 'Say which of your phones and computers are on the private network, and which need a new code.', 'reads' => 'Your devices on the private network.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'pvd_remove', 'name' => 'Remove a device from the private network', 'toolkit' => 'node', 'does' => 'Take one of your phones or computers off the private network, for example a lost phone.', 'reads' => 'Your devices on the private network.', 'writes' => 'The list of devices, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'pvd_exit', 'name' => 'Internet through this box', 'toolkit' => 'node', 'does' => 'Say whether the devices of the household may send all their internet traffic through this box.', 'reads' => 'The private network of this box.', 'writes' => 'One switch of this box, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'pvd_let', 'name' => 'Let devices of a linked box in', 'toolkit' => 'node', 'does' => 'Say whether the phones and computers of a linked box of your household may open this box.', 'reads' => 'The boxes that are linked with this box.', 'writes' => 'One switch of this box, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        // Row W-1115: the signing program (DocuSeal).
        ['id' => 'sgn_status', 'name' => 'Signing program', 'toolkit' => 'node', 'does' => 'Say if the signing program of this box runs, which name it has and if it is connected.', 'reads' => 'The state of the program, its name and its connection. Never the key.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'sgn_start', 'name' => 'Turn on the signing program', 'toolkit' => 'node', 'does' => 'Ask the box to start the signing program, so that people sign on their phone.', 'reads' => 'Nothing.', 'writes' => 'One request to the box to start the program, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'sgn_stop', 'name' => 'Turn off the signing program', 'toolkit' => 'node', 'does' => 'Ask the box to stop the signing program. Its documents stay.', 'reads' => 'Nothing.', 'writes' => 'One request to the box to stop the program, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'sgn_test', 'name' => 'Test the signing program', 'toolkit' => 'node', 'does' => 'Ask DocuSeal one time if it takes the key. When it answers, the connection serves everybody on this box.', 'reads' => 'The answer of DocuSeal.', 'writes' => 'The result of the test and the choice of the connection, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        // W-1118: the bridges to outside chats. Only the owner of the box starts and stops one.
        ['id' => 'brg_status', 'name' => 'Bridges to outside chats', 'toolkit' => 'node', 'does' => 'Say which bridges to outside chats run on this box: WhatsApp, Signal, Telegram and Discord.', 'reads' => 'The last report of the box on each bridge.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'brg_start', 'name' => 'Start a bridge', 'toolkit' => 'node', 'does' => 'Start the bridge to WhatsApp, Signal, Telegram or Discord on this box. Only the owner of the box.', 'reads' => 'Whether the bridge has what it needs.', 'writes' => 'One request to start the program, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'brg_stop', 'name' => 'Stop a bridge', 'toolkit' => 'node', 'does' => 'Stop the bridge to WhatsApp, Signal, Telegram or Discord on this box. The chats that are here stay. Only the owner of the box.', 'reads' => 'Nothing.', 'writes' => 'One request to stop the program, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        // W-1118: the outside chat accounts of the person. A link is made on the page Outside chats, because a phone reads a code there.
        ['id' => 'brg_accounts', 'name' => 'Linked chat accounts', 'toolkit' => 'node', 'does' => 'Say which of your own WhatsApp, Signal, Telegram and Discord accounts are linked to this box, and if a link must be made again.', 'reads' => 'The state of your own links. No message is read.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'brg_unlink', 'name' => 'Unlink a chat account', 'toolkit' => 'node', 'does' => 'Unlink your own WhatsApp, Signal, Telegram or Discord account from this box. The chats that are here stay.', 'reads' => 'The state of your own links.', 'writes' => 'It signs your account out of the bridge, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'brg_forget', 'name' => 'Delete stored outside chats', 'toolkit' => 'node', 'does' => 'Delete the WhatsApp, Signal, Telegram or Discord chats that stayed on this box after you unlinked the account.', 'reads' => 'The number of your chats of that service.', 'writes' => 'It deletes these chats from this box, after you approve it. This cannot be undone.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'brg_call', 'name' => 'Call an outside chat', 'toolkit' => 'node', 'does' => 'Post a link to a call in one of your WhatsApp, Signal, Telegram or Discord chats. The people open it in a browser and need no account.', 'reads' => 'The names of your outside chats.', 'writes' => 'One call room of yours and one message in that chat, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'server_status', 'name' => 'Server status', 'toolkit' => 'node', 'does' => 'Read box and service health.', 'reads' => 'Memory, disk and service health of this box.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'briefing', 'name' => 'Briefing now', 'toolkit' => 'daily', 'does' => 'One spoken summary of agenda, inbox and tasks.', 'reads' => 'What the agenda, inbox summary and tasks tools read. Each part follows its own switch.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'my_organizations', 'name' => 'My organizations', 'toolkit' => 'organizations', 'does' => 'List the organizations you belong to now.', 'reads' => 'The names of the organizations you are an active member of.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => 'organization_records', 'state' => 'partial'],
        // W-1113: the named assistants of the person. The words that follow "talk to ..." go to that assistant.
        ['id' => 'ast_assistants', 'name' => 'Open an assistant', 'toolkit' => 'screens', 'does' => 'Open one of your named or shared assistants by its name, list them, make a new one, keep a throwaway one, pin one or put one away, or add one to a private room of yours, say who is in it, agree to one there or remove one. Give the person\'s words in text, for example: talk to the network administrator, list my assistants, make a writer assistant, add the writer assistant to the family room. It deletes none.', 'reads' => 'The names of the assistants you can read now, whose they are, and the assistants of your private rooms.', 'writes' => 'Which assistant your voice talks to, a new assistant of your own, the marks on your own list, and the assistants of a private room as its admins allow.', 'class' => 'W', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        // W-1120. The logic is in App\Services\Organizations\Books\SpokenBooks. It names no payer and calls no outside service.
        ['id' => 'obk_accounts', 'name' => 'Open accounts', 'toolkit' => 'organizations', 'does' => 'Say what your organizations received and paid this year. Give the person\'s words in text.', 'reads' => 'The open accounts of your organizations: the sums of the year. No name of a payer.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'obk_write', 'name' => 'Write in the open accounts', 'toolkit' => 'organizations', 'does' => 'Write one cost or one receipt in the open accounts of an organization whose money you manage, or read the costs of its connected services now. A card shows every value. Nothing happens before you approve the card.', 'reads' => 'The names of the organizations whose money you manage.', 'writes' => 'One line in the accounts of the organization, or the costs its connected services report, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'show_page', 'name' => 'Show a page on a screen', 'toolkit' => 'screens', 'does' => 'Open a page on this screen, or on one of your paired screens when you name it. Give the page, for example calendar, tasks, notes, messages, home or media, or a named item of the public record: the housing bill, the Smith case, the Riverton election, the Riverside Club organization, the community of Riverton.', 'reads' => 'The names of your paired screens and of the screens of your household.', 'writes' => 'Which page a screen shows. Nothing you said is kept.', 'class' => 'W', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'admin', 'name' => 'Provider admin (Twilio, cloud reads)', 'toolkit' => 'node', 'does' => 'Allow-listed actions on outside accounts.', 'reads' => 'Account details at an outside provider.', 'writes' => 'Changes at an outside provider, only after you approve them.', 'class' => 'A', 'min_surface' => 'S1', 'store' => 'vault', 'state' => 'planned'],
        // Lane role-rail.
        ['id' => 'rrl_my_seats', 'name' => 'My seats', 'toolkit' => 'offices', 'does' => 'List the legislature seats you hold now and when each term ends.', 'reads' => 'Your own current seats in a legislature.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => 'community_record', 'state' => 'built', 'role_toolkit' => 'legislature'],
        // form-tools lane (W-0596): the two general form tools. Their logic is in App\Services\Assistant\Forms\FormTools.
        ['id' => 'frm_forms_here', 'name' => 'Forms I may file', 'toolkit' => 'forms', 'does' => 'List the forms your current roles allow. Give place (community, organization, court or personal) to keep the list to what is in front of you.', 'reads' => 'The roles you hold now and the list of forms.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'frm_file_form', 'name' => 'File a form', 'toolkit' => 'forms', 'does' => 'File one form in your own name. Give the form id and the field values. It asks for each missing value, shows a card with every value, and files only after you approve. A secret ballot or a key is never filed this way.', 'reads' => 'The field list of the form.', 'writes' => 'One filing in the record, in your name, after you approve it. The form makes the same checks as on its page.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        // Lane this-context (W-0598). The words "what is this" and "save this" are answered by ThisItem, with the item the page stated.
        ['id' => 'this_item', 'name' => 'What is this', 'toolkit' => 'this', 'does' => 'Tell about the one election, race, bill, petition, court case, organization or place the person has open: its name, its state, its dates and what the person can do there. Give the kind and the id of the item.', 'reads' => 'The public facts of the item you have open, and your own standing on it.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'this_keep', 'name' => 'Save this to my notes', 'toolkit' => 'this', 'does' => 'Save the election, race, bill, petition, court case, organization or place the person has open as one note of their own. Asks the owner first. Give the kind and the id of the item.', 'reads' => 'The public facts of the item you have open.', 'writes' => 'One new note of your own, after you approve it.', 'class' => 'A', 'min_surface' => 'S2', 'store' => 'assistant_memory', 'state' => 'built'],
        // community-read lane (W-0599): six reads of community state. Each reads as the person and changes nothing.
        ['id' => 'community_elections', 'name' => 'Open elections', 'toolkit' => 'community', 'does' => 'List the elections that are open for you now, with the stage, the closing time and the page of each.', 'reads' => 'The elections of the places you are a resident of.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'community_representatives', 'name' => 'My representatives', 'toolkit' => 'community', 'does' => 'Name the members who represent you, for each of your places and each chamber.', 'reads' => 'The seated members of the legislatures of the places you are a resident of.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'community_bills', 'name' => 'Bill status', 'toolkit' => 'community', 'does' => 'Give the status of a bill you name, or of the newest bills in your legislatures. Give the name of the bill in query.', 'reads' => 'The bills of the legislatures of the places you are a resident of.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'community_meeting', 'name' => 'Meeting agenda', 'toolkit' => 'community', 'does' => 'Give the time and the agenda of the next meeting of your legislature, or of a place or committee you name in body.', 'reads' => 'The sessions and committee meetings of the legislatures of the places you are a resident of.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'community_cases', 'name' => 'My cases', 'toolkit' => 'community', 'does' => 'List the court cases you are a party to, where each one stands and its next step.', 'reads' => 'The cases in which you are an active party. Never the cases of another person.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'community_balance', 'name' => 'My balance', 'toolkit' => 'community', 'does' => 'Give the balance of your wallet and your last entries.', 'reads' => 'Your own wallet and its newest entries. Never the wallet of another person.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        // Work row W-1117. The logic is in App\Services\Payments\Outside\SpokenOutsideMoney. The texts of transactions are written by others, so they are data.
        ['id' => 'omy_read', 'name' => 'My bank balances', 'toolkit' => 'outside_money', 'does' => 'Read the balances and the last transactions of the banks and exchanges the person connected. It can move no money. Give the person\'s words in text. When they name a household or an organization, its accounts are read.', 'reads' => 'The balances and transactions this box keeps of your outside accounts, and of a household or an organization whose money you manage.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        // Lane personal-acts (W-0600). Each of these asks for approval first. PersonalActs holds the logic.
        ['id' => 'pac_invite', 'name' => 'Invite to my household', 'toolkit' => 'household_acts', 'does' => 'Invite a person who has an account on this box to a household you are the head of. Give the email address, the role and the full name of the household.', 'reads' => 'The names of the households you are the head of.', 'writes' => 'One invitation in your household, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'pac_message', 'name' => 'Send a message', 'toolkit' => 'messages_posts', 'does' => 'Send a message to one of your own conversations or contacts. Give the full name of the receiver and the full text.', 'reads' => 'The names of your conversations and of your contacts. No message is read.', 'writes' => 'One message from you, after you approve the receiver and the text.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'pac_post', 'name' => 'Write a post', 'toolkit' => 'messages_posts', 'does' => 'Write a post for a named audience. Give the audience and the full text.', 'reads' => 'The names of the households, circles, organizations and communities you can post to.', 'writes' => 'One post from you, after you approve the audience and the text.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'pac_setting', 'name' => 'Change one of my settings', 'toolkit' => 'my_settings', 'does' => 'Change one of these settings of yours: theme, language, time zone, notification choices, quiet hours, captions. It never changes a password, a key, a sharing setting or a security setting.', 'reads' => 'Nothing.', 'writes' => 'One of your own settings from a fixed list, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'pac_device', 'name' => 'Switch a home device', 'toolkit' => 'home_devices', 'does' => 'Switch one of your connected devices on or off, or set its level. Give the full name of the device.', 'reads' => 'The names of the devices you connected.', 'writes' => 'The state of one of your own devices, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        // Lane routines-tools (W-0601).
        ['id' => 'rtn_new_laws', 'name' => 'New laws where I live', 'toolkit' => 'community', 'does' => 'Read the newest laws in force in the places where you are a resident.', 'reads' => 'The public record of laws of the communities you live in.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => 'community_record', 'state' => 'built'],
        // Lane ballot-path (W-0602). These two make their own approval card, with the choices under a seal, so their class is W and not A.
        ['id' => 'blt_cast_ballot', 'name' => 'Cast my ballot', 'toolkit' => 'voting', 'does' => 'Prepare your ranked ballot for a race that is open to you. Give the names in your order of choice. You see the race and the full ranking on a ballot card, and the ballot is cast only after you approve that card.', 'reads' => 'The races open to you and the names on the ballot.', 'writes' => 'One ballot, cast as you, after you approve the ballot card. Your ranking is kept only under a seal on that card and is destroyed when the card is approved, refused or ten minutes old.', 'class' => 'W', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'blt_ballot_approve', 'name' => 'Approve on the open ballot', 'toolkit' => 'voting', 'does' => 'Prepare your approvals for the open ballot, the first phase of an election. Give the names you approve. You see the race and every name on a card, and the approvals are recorded only after you approve that card.', 'reads' => 'The races open to you and the names on the open ballot.', 'writes' => 'Your approvals, recorded as you, after you approve the card. Your choices are kept only under a seal on that card and are destroyed when the card is approved, refused or ten minutes old.', 'class' => 'W', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        // Ruling 2026-12-19 (`voice-ballot-kinds`): the referendum ballot goes the same way as the election ballot.
        ['id' => 'blt_referendum_vote', 'name' => 'Cast my referendum ballot', 'toolkit' => 'voting', 'does' => 'Prepare your yes or no ballot for a referendum question that is open to you. You see the question and your choice on a ballot card, and the ballot is cast only after you approve that card.', 'reads' => 'The referendum questions open to you.', 'writes' => 'One referendum ballot, cast as you, after you approve the ballot card. Your choice is kept only under a seal on that card and is destroyed when the card is approved, refused or ten minutes old.', 'class' => 'W', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        // Work row W-0911: the board chair ballot goes the same way. It is public after the cast, and the tool says so.
        ['id' => 'blt_board_chair_vote', 'name' => 'Cast my board chair ballot', 'toolkit' => 'voting', 'does' => 'Prepare your ranked ballot for the chair of a board where you hold a seat. Give the names in your order of choice. You see the board and the full ranking on a ballot card, and the ballot is cast only after you approve that card. A board vote is public: your ranking is published with your name after the cast.', 'reads' => 'The board chair ballots open to your seats and the names of the seated members.', 'writes' => 'One board chair ballot, cast as you, after you approve the ballot card. Until then your ranking is kept only under a seal on that card. It is destroyed when the card is approved, refused or ten minutes old.', 'class' => 'W', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        // Lane timers (W-0623). SpokenTimers reads the person's words. The same words work by voice with no model.
        ['id' => 'tmr_timers', 'name' => 'Timers and alarms', 'toolkit' => 'timers', 'does' => 'Start, read, pause, resume, add time to and cancel your own timers and alarms. Give the person\'s words in text, for example: set a ten minute timer, how long is left, cancel the eggs timer.', 'reads' => 'Your own timers and alarms.', 'writes' => 'Your own timers and alarms. Nothing of another person.', 'class' => 'W', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        // Lane music-library (W-0621). The logic is in App\Services\Music\MusicTools.
        ['id' => 'mus_find', 'name' => 'Find music', 'toolkit' => 'media', 'does' => 'Find tracks by title, artist or album in your music and in the music your household shares with you. Give the words in query.', 'reads' => 'The titles, artists and albums of the music you may hear.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'mus_play', 'name' => 'Play music in a room', 'toolkit' => 'media', 'does' => 'Play a playlist, found tracks, or the list you had open last, in a room, on a speaker or on this screen. Give what and where. A room with no speaker plays on this screen.', 'reads' => 'Your playlists, the playlists your household shares, the music you may hear and the names of your rooms.', 'writes' => 'What plays in a room.', 'class' => 'W', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'mus_control', 'name' => 'Music in a room', 'toolkit' => 'media', 'does' => 'Play, pause, stop, skip, go back or set the volume of the music in a room. Give where, the action and, for the volume, a level from 0 to 100.', 'reads' => 'The names of your rooms.', 'writes' => 'What plays in a room and its volume.', 'class' => 'W', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        // Lane content-tools (W-0640). The logic is in App\Services\Assistant\Content\ContentTools. Work goes through the project pages' own services.
        ['id' => 'ctl_cut', 'name' => 'Make a cut', 'toolkit' => 'content', 'does' => 'Start a cut of a master of one of your video projects: a clip, a vertical clip, a square clip or a short. Give the project (or "this" on its page), the shape and the part, for example the first minute or from 1:00 to 1:30. A card shows every value, and the work starts only after you approve it.', 'reads' => 'The names of the video projects you see and of their masters.', 'writes' => 'One job of the media worker for a project you own or manage, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'ctl_translate', 'name' => 'Translate captions', 'toolkit' => 'content', 'does' => 'Start a translation of the captions or the transcript of one of your video projects into one language. Text only. It uses your own model connection. A card shows every value, and the work starts only after you approve it.', 'reads' => 'The names of the video projects you see and of their caption files and transcripts.', 'writes' => 'One translation job of the media worker for a project you own or manage, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'ctl_status', 'name' => 'Where is my video', 'toolkit' => 'content', 'does' => 'Say where each of your video projects stands, or the one you name, with the work in progress, its steps and the time left.', 'reads' => 'The video projects you see, their stage and their jobs.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'ctl_prepare', 'name' => 'Prepare a recording', 'toolkit' => 'content', 'does' => 'Start "Prepare this recording" on a recording of one of your video projects: the transcript, the list of repeated lines, the trimmed master, the audio, the captions and the thumbnails. A card shows the recording, and the work starts only after you approve it.', 'reads' => 'The names of the video projects you see and of their recordings.', 'writes' => 'The first job of the preparation for a project you own or manage, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        // Lane publish-tools (W-0647). The logic is in App\Services\Assistant\Publish\PublishTools. Every tool makes only drafts. None approves or sends a post.
        ['id' => 'ptl_deck', 'name' => 'Build a deck', 'toolkit' => 'publishing', 'does' => 'Build a pitch deck from one of your notes or from a concept, in a project you name, in the project in front, or in a new project named from the concept. Your own model connection writes the first draft; without one the template deck is made. A card shows every value, and the deck is made only after you approve it. The deck is a draft. Nothing leaves this box.', 'reads' => 'The content projects you see and your own notes.', 'writes' => 'One deck in a project you own or manage, and a new project when none is named, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'ptl_drafts', 'name' => 'Draft outside posts', 'toolkit' => 'publishing', 'does' => 'Write one draft post for each connected outside account of the owner of a content project, fitted to the rules of each platform, from the title, the description and the transcript. It uses the owner\'s own model connection; without one it makes one plain text from the title and the description. A card shows every value first. It makes only drafts: no post is approved or sent. You approve each post on the Outside posts page.', 'reads' => 'The content projects you see, their description and transcript, and the names of the outside accounts of the owner.', 'writes' => 'Draft posts in the queue of the owner, after you approve it. Never an approval and never a send.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'ptl_schedule', 'name' => 'Schedule a post', 'toolkit' => 'publishing', 'does' => 'Set the publish time of one draft post: give the platform, the time in your own time zone and, when there are more drafts, a few words of the post. A card shows every value first. Only the time changes: the post is not approved and not sent, and an approved post loses its approval. You approve it on the Outside posts page.', 'reads' => 'Your open posts and those of your organizations.', 'writes' => 'The publish time of one post, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'ptl_queue', 'name' => 'My post queue', 'toolkit' => 'publishing', 'does' => 'Say what is in your queue of outside posts, and in the queues of your organizations, one sentence for each post: its platform, its first words, its state and its time.', 'reads' => 'Your posts that have not gone yet, and those of your organizations.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        // Lane follower-counts. The logic is in App\Services\Followers\SpokenFollowers. It reads the kept numbers and calls no outside service.
        ['id' => 'flc_followers', 'name' => 'Followers', 'toolkit' => 'publishing', 'does' => 'Say how many people follow the connected accounts of your organizations, or your own: the number of each account, the day it was read, the change since 30 days, and the total. Give the person\'s words in text.', 'reads' => 'The kept numbers of followers of your organizations and of your own connections.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        // W-1050. The logic is in App\Services\Sites\Toolkit\ToolkitTools. The answer names no person and no address.
        ['id' => 'tkr_queue', 'name' => 'Toolkit requests', 'toolkit' => 'publishing', 'does' => 'Say how many toolkit requests of the sites you edit wait for an answer, are approved and are on their way, and the place and the day of the next ones.', 'reads' => 'The toolkit requests of the sites you edit: the counts, the places and the days. No name and no address.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'tkr_act', 'name' => 'Work on a toolkit request', 'toolkit' => 'publishing', 'does' => 'Approve or refuse one toolkit request, order the toolkit from the print service of the site, or mark it as sent or received. Give the action, and in which the name or the place of the person, or nothing for the next one. A card shows the person, the place and, for an order, if it is a real order that costs money. Nothing happens before you approve the card.', 'reads' => 'The toolkit requests of the sites you edit.', 'writes' => 'The state of one request, or one order at the print service of the site, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        // W-1114. The logic is in App\Services\Assistant\Publish\SocialTools. A draft waits for its own approval; only smm_ad_start can lead to a cost.
        ['id' => 'smm_archive', 'name' => 'My post archive', 'toolkit' => 'publishing', 'does' => 'Say how many posts your archive holds from each outside service, and read the first words of the newest ones, or of the ones that hold your words. Name an organization to hear its archive.', 'reads' => 'Your archive of posts from other services, and the archives of the organizations you publish for. Never a private message.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'smm_figures', 'name' => 'Numbers of my posts', 'toolkit' => 'publishing', 'does' => 'Say how often your newest outside posts were seen, liked, answered and shared, in each place and on this site.', 'reads' => 'The kept numbers of your posts.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'smm_ads', 'name' => 'My paid ads', 'toolkit' => 'publishing', 'does' => 'Say where each of your paid ads stands: its state, its total and what it spent.', 'reads' => 'Your paid ads and the ads of the organizations you publish for.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'smm_profile', 'name' => 'My open profile', 'toolkit' => 'publishing', 'does' => 'Say the name people on open social networks follow you by, how many follow, and how many ask.', 'reads' => 'Your open profile and the number of its followers.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'smm_rooms', 'name' => 'Rooms of my organizations', 'toolkit' => 'publishing', 'does' => 'Say which rooms your organizations have for you.', 'reads' => 'The names of the rooms you may enter in your organizations.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'smm_repost', 'name' => 'Post an old post again', 'toolkit' => 'publishing', 'does' => 'Make a draft of one post of your archive for each account you name. A card shows the post and the accounts. It makes only drafts: you approve each one on the Outside posts page.', 'reads' => 'Your archive of posts and the names of your connected accounts.', 'writes' => 'Draft posts in your queue, after you approve the card. Never a send.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'smm_ad_start', 'name' => 'Start a paid ad', 'toolkit' => 'publishing', 'does' => 'Start one paid ad that is made at the service and paused. A card shows the ad, the service and the exact total, and the ad starts only after you approve it. The service bills your own ad account.', 'reads' => 'Your paid ads.', 'writes' => 'The start of one ad at the outside service. It costs money.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'smm_ad_stop', 'name' => 'Stop a paid ad', 'toolkit' => 'publishing', 'does' => 'Stop one paid ad now. Give its name when you have more than one.', 'reads' => 'Your paid ads.', 'writes' => 'The stop of one ad at the outside service. It costs nothing.', 'class' => 'W', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        // W-1037. The logic is in App\Services\Assistant\SiteTools.
        ['id' => 'sit_status', 'name' => 'My websites', 'toolkit' => 'sites', 'does' => 'Say which of your sites are public or a draft, and how far an import or a move of a site is.', 'reads' => 'The sites you edit, and your imports and moves of sites.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'sit_move', 'name' => 'Move a site to another box', 'toolkit' => 'sites', 'does' => 'Make the file that moves one of your sites to another box. Give the name of the site. The file holds no key and no answer of a form. A card shows the site, and the file is made only after you approve it.', 'reads' => 'The pages, pictures, products and settings of the site you name.', 'writes' => 'One file on this box, after you approve the card. The site stays as it is.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        // Row W-1115: documents out for signature. The logic is in App\Services\Signing\SignatureTools. No tool signs for a person.
        ['id' => 'sgr_list', 'name' => 'Documents to sign', 'toolkit' => 'signatures', 'does' => 'Say which documents wait for the signature of the person, which signed ones wait for the confirmation, and how many people signed the ones that are out.', 'reads' => 'The documents you sign or sent, and who signed them.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'sgr_send', 'name' => 'Send for signature', 'toolkit' => 'signatures', 'does' => 'Send an agreement, a contract or a document of an organization for signature by phone. Give the title of the document. For a document of an organization give the full names of the members who sign it in people. A card shows the document, and it goes out only after you approve it.', 'reads' => 'The titles of the documents you can send, and the names of the members of the organization.', 'writes' => 'One request at the signing program, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'sgr_confirm', 'name' => 'Confirm my signature', 'toolkit' => 'signatures', 'does' => 'Confirm in the app the signature the person made in the signing program. Give the title of the document. The signature counts then. A card shows the document first.', 'reads' => 'The documents you signed.', 'writes' => 'Your signature on the agreement or the contract, in the record, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'sgr_cancel', 'name' => 'Cancel a signature request', 'toolkit' => 'signatures', 'does' => 'Cancel a document that is out for signature. Give the title of the document. The signing links stop working. A card shows the document first.', 'reads' => 'The documents you can cancel.', 'writes' => 'The end of one request, after you approve it.', 'class' => 'A', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        // Lane watches (W-0737). The logic is in App\Services\Watches. The node reads the source. Nothing is written into the outside service.
        ['id' => 'wch_watches', 'name' => 'Watches', 'toolkit' => 'watches', 'does' => 'Make, list and cancel your own watches. A watch tells you once when something happens, or every time if you say so. Give the person\'s words in text, for example: tell me if WAN latency goes above 80 ms, tell me when the front door opens, list my watches, cancel that watch.', 'reads' => 'The measures of your monitoring service, the states of your devices in Home Assistant, your timers and your calendar, as far as you let the assistant read them.', 'writes' => 'Your own watches. Nothing in the outside service.', 'class' => 'W', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        // Lane network-voice (W-0738). The logic is in App\Services\Assistant\Network\NetworkTools. The acknowledge tool makes its own approval card, so its class is W and not A.
        ['id' => 'nvc_problems', 'name' => 'Open machine problems', 'toolkit' => 'network', 'does' => 'Read the open Zabbix problems aloud, one sentence each, with the machine and the time each one started, and say which of the devices this box watches itself (SNMP) are offline.', 'reads' => 'The open problems of the Zabbix connections and the watched devices you may use: your own, and those of your household or organization.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'nvc_ack', 'name' => 'Acknowledge a machine problem', 'toolkit' => 'network', 'does' => 'Acknowledge one open Zabbix problem. Give words from its name in problem, for example disk. With one match a card shows the problem, and Zabbix is told only after you approve it. With more than one match it asks which.', 'reads' => 'The open problems of the Zabbix connections you may use.', 'writes' => 'One acknowledgement in Zabbix with a note that names you, after you approve the card.', 'class' => 'W', 'min_surface' => 'S1', 'store' => null, 'state' => 'built'],
        ['id' => 'nvc_graph', 'name' => 'Graph a measure', 'toolkit' => 'network', 'does' => 'Draw a line chart of one Zabbix measure for the last hour, day or week on your screen, and say the low, the high and the latest value. Give the measure and the range.', 'reads' => 'The history of one measure of the Zabbix connections you may use, in a bounded number of points.', 'writes' => 'Nothing. The chart shows on your screen for a short time.', 'class' => 'R', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'nvc_ap', 'name' => 'Which access point', 'toolkit' => 'network', 'does' => 'Name the access point a device is on and its signal. Give the name of the device.', 'reads' => 'The clients of the UniFi connections you may use, and the device table of the box.', 'writes' => 'Nothing.', 'class' => 'R', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        // Lane voice-join. The logic is in App\Services\Display\DisplayActs, the same code the spoken commands run.
        // No phrases: the phrase router reads these words the way the spoken commands read them (DisplayActs::words).
        ['id' => 'vcj_layout', 'name' => 'Screen layout', 'toolkit' => 'screens', 'does' => 'Change the layout of this screen: one screen, split (side by side), top and bottom, three, four, six or eight screens. Give the layout.', 'reads' => 'The size of this screen.', 'writes' => 'The layout of this screen. The layout before it is kept, so back returns to it.', 'class' => 'W', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'vcj_place', 'name' => 'Put a page in a tile', 'toolkit' => 'screens', 'does' => 'Put a page, a connected service or the assistant in one tile of the screen layout. Give the tile number from 1 to 8 and what to show, for example calendar.', 'reads' => 'The pages open to you and the names of your connected services.', 'writes' => 'What one tile of this screen shows.', 'class' => 'W', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'vcj_close', 'name' => 'Close a tile', 'toolkit' => 'screens', 'does' => 'Close one tile of the screen layout. The tiles after it move up. Give the tile number from 1 to 8.', 'reads' => 'The layout of this screen.', 'writes' => 'The layout of this screen.', 'class' => 'W', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'vcj_back', 'name' => 'Earlier layout', 'toolkit' => 'screens', 'does' => 'Return this screen to the layout before the last change.', 'reads' => 'The earlier layouts of this screen.', 'writes' => 'The layout of this screen.', 'class' => 'W', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'vcj_undo', 'name' => 'Undo the last action', 'toolkit' => 'screens', 'does' => 'Set back your last device, media or mode action on this screen, within a short time after it. A message, a post or a purchase cannot be undone.', 'reads' => 'Your last action on this screen.', 'writes' => 'The state your last action replaced.', 'class' => 'W', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'vcj_mode', 'name' => 'Change the mode', 'toolkit' => 'screens', 'does' => 'Change the assistant mode of this room screen, for example Home, Network, Media or Dictation. Give the name of the mode.', 'reads' => 'The modes you and your household have.', 'writes' => 'The mode of this room screen.', 'class' => 'W', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        // Lane display (W-0741, W-0730). The logic is in App\Services\Display\BoxTools, the same code the spoken commands run.
        // No phrases: the phrase router reads these words with BoxTools::words. A new device is paired on the screen, never by words alone.
        ['id' => 'box_drives', 'name' => 'USB drives of the display', 'toolkit' => 'screens', 'does' => 'Say which USB drives are plugged in at this display, open one on the screen, or eject one so that it is safe to pull out. Give the action and, with more than one drive, its name.', 'reads' => 'The names of the USB drives in this display box.', 'writes' => 'Which drive is open or ejected. Nothing on a drive.', 'class' => 'W', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'box_bluetooth', 'name' => 'Bluetooth of the display', 'toolkit' => 'screens', 'does' => 'List the Bluetooth devices of this display, connect or disconnect a paired speaker, headset or game controller, or open the pairing screen for a new one. Give the action, and the name or the kind of the device.', 'reads' => 'The names of the Bluetooth devices this display box knows.', 'writes' => 'Which paired device is connected. A new device is paired on the screen by a person.', 'class' => 'W', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        // Lane routine-pack (W-0677). The logic is in App\Services\Routines\Pack\RoutineStarter. Each step of a started routine that changes something still asks first.
        // Work row W-0867. The logic is in App\Services\Flows\Spoken\TypedGuides, the same code as typed words to the assistant.
        ['id' => 'flw_guide', 'name' => 'Guides', 'toolkit' => 'guides', 'does' => 'Start a guide from the person\'s words, for example practice voting or teach me to add a task, and read its next step. Give the person\'s words in text. A real act shows a card first, and a secret ballot opens its own page.', 'reads' => 'The guides open to you and the steps of the guide you run.', 'writes' => 'Your own run of a guide. A real act is filed only after you approve its card.', 'class' => 'W', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
        ['id' => 'rpk_routines', 'name' => 'Routines', 'toolkit' => 'routines', 'does' => 'List your routines and how each one starts: by button, at a time of day, by repeat or by its words. Or start one of your routines by its name. Give the action (list or start) and the name.', 'reads' => 'The names, times and words of your own routines.', 'writes' => 'One run of one of your routines. Each step of it that changes something asks you first.', 'class' => 'W', 'min_surface' => 'S2', 'store' => null, 'state' => 'built'],
    ];

    /**
     * Lane routines-tools (W-0601). The tools a routine step may run without a card, when the owner
     * marked that exact step as approved while building it. Each one changes only the owner's own
     * things and the owner can undo it. A tool that files a form, sends a message to other people,
     * moves money or casts a ballot is never listed here. A tool that is not listed always asks.
     */
    public const PREAPPROVE_SAFE = [
        'tasks',
        'journal',
        'play',
        'pause',
        'next',
        'volume',
        'show_page',
    ];

    /** The tools a guest on a shared display may use, to read only. */
    public const GUEST_TOOLS = ['agenda', 'tasks', 'journal'];

    /** Whether the switch table exists. Read once for each instance. */
    private ?bool $hasTable = null;

    /** How long one read of an owner's switches is reused. A long-running worker sees a change after this. */
    private const REUSE_SECONDS = 5.0;

    /** @var array<string, array{tool: array<string, bool>, toolkit: array<string, bool>}> switched-off rows by owner */
    private array $rows = [];

    /** @var array<string, float> when each owner's rows were read */
    private array $readAt = [];

    public function __construct(private readonly NodeChoices $choices, private readonly NodeKits $kits) {}

    /**
     * Every tool with its derived facts: the node kit it belongs to, its status
     * (built, partial or not_built) and whether it asks for approval.
     *
     * @return list<array<string, mixed>>
     */
    public static function all(): array
    {
        $out = [];
        foreach (self::TOOLS as $t) {
            $built = AssistantTools::has($t['id']) && in_array($t['state'], ['built', 'partial'], true);
            $out[] = [
                'id' => $t['id'], 'name' => \App\Support\Words::of($t['name']), 'toolkit' => $t['toolkit'],
                'kit' => $t['store'] === null ? 'individual' : NodeKits::kitForStore($t['store']),
                'does' => __($t['does']), 'reads' => __($t['reads']), 'writes' => __($t['writes']),
                'class' => $t['class'], 'needs_approval' => $t['class'] === 'A',
                'min_surface' => $t['min_surface'], 'phrases' => self::phrases($t['id']), 'store' => $t['store'],
                'status' => $built ? $t['state'] : 'not_built',
                'role_toolkit' => $t['role_toolkit'] ?? null,
            ];
        }

        return $out;
    }

    /**
     * Wave R: the words that start a tool, in the language of the request. They are the list
     * spoken_words_tool_<id> of the catalogue c_spoken (Voice\CommandWords), each entry written out
     * in every way it is said. A language with no list of its own reads the English list. No start
     * phrase is written in this file.
     *
     * @return list<string>
     */
    public static function phrases(string $toolId): array
    {
        return Voice\CommandWords::current()->said('tool_'.$toolId);
    }

    /** @return array<string, mixed>|null */
    public static function find(string $toolId): ?array
    {
        foreach (self::all() as $t) {
            if ($t['id'] === $toolId) {
                return $t;
            }
        }

        return null;
    }

    /** @return list<string> the ids of the tools this catalog says are built or partly built */
    public static function claimedBuilt(): array
    {
        $ids = [];
        foreach (self::TOOLS as $t) {
            if ($t['state'] !== 'planned') {
                $ids[] = $t['id'];
            }
        }

        return $ids;
    }

    /**
     * The rows in the shape the older node pages read (NodeCatalog::assistantTools).
     * Status there is built, partial or planned.
     *
     * @return list<array<string, mixed>>
     */
    public static function legacyRows(): array
    {
        $out = [];
        foreach (self::TOOLS as $t) {
            $out[] = ['id' => $t['id'], 'name' => \App\Support\Words::of($t['name']), 'does' => __($t['does']), 'class' => $t['class'], 'min_surface' => $t['min_surface'],
                'phrases' => self::phrases($t['id']), 'store' => $t['store'], 'status' => $t['state'], 'role_toolkit' => $t['role_toolkit'] ?? null];
        }

        return $out;
    }

    /**
     * Did the person switch this tool off, alone or with its toolkit?
     * $toolsChoice is the person's saved "tools" choice: off and toolkits_off, each a map of id to true.
     *
     * @param  array<string, mixed>  $toolsChoice
     */
    public static function personOff(array $toolsChoice, string $toolId): bool
    {
        if (! empty(($toolsChoice['off'] ?? [])[$toolId])) {
            return true;
        }
        $toolkit = null;
        foreach (self::TOOLS as $t) {
            if ($t['id'] === $toolId) {
                $toolkit = $t['toolkit'];
                break;
            }
        }

        return $toolkit !== null && ! empty(($toolsChoice['toolkits_off'] ?? [])[$toolkit]);
    }

    /**
     * Is the tool on for this turn, and if not, who switched it off.
     * "by" is one of: unknown, not-built, kit, node, household, person. It is null when the tool is on.
     * Pass no person for a guest turn. Pass a household for a turn on its shared display.
     *
     * @return array{on: bool, by: ?string}
     */
    public function state(string $toolId, ?string $userId, ?string $householdId = null): array
    {
        $tool = self::find($toolId);
        if ($tool === null) {
            return ['on' => false, 'by' => 'unknown'];
        }

        return $this->stateOf($tool, $userId === null ? null : ($this->choices->get($userId, 'tools') ?? []), $householdId);
    }

    /**
     * The same answer for a tool row already in hand. $mine is the person's saved "tools" choice,
     * or null for a turn with no person.
     *
     * @param  array<string, mixed>  $tool
     * @param  array<string, mixed>|null  $mine
     * @return array{on: bool, by: ?string}
     */
    private function stateOf(array $tool, ?array $mine, ?string $householdId): array
    {
        if ($tool['status'] === 'not_built') {
            return ['on' => false, 'by' => 'not-built'];
        }
        if (! $this->kits->on($tool['kit'])) {
            return ['on' => false, 'by' => 'kit'];
        }
        if ($this->ownerOff(self::NODE, $tool)) {
            return ['on' => false, 'by' => 'node'];
        }
        if ($householdId !== null && $householdId !== '' && $this->ownerOff($householdId, $tool)) {
            return ['on' => false, 'by' => 'household'];
        }
        if ($mine !== null && self::personOff($mine, (string) $tool['id'])) {
            return ['on' => false, 'by' => 'person'];
        }

        return ['on' => true, 'by' => null];
    }

    /**
     * The tools that are on for one turn. The assistant offers these and no others.
     * A guest turn (no person) is also held to the guest list.
     *
     * @return list<array<string, mixed>>
     */
    public function forTurn(?string $userId, ?string $householdId = null): array
    {
        $out = [];
        // The person's own switches are read once for the turn.
        $mine = $userId === null ? null : ($this->choices->get($userId, 'tools') ?? []);
        foreach (self::all() as $tool) {
            if ($userId === null && ! in_array($tool['id'], self::GUEST_TOOLS, true)) {
                continue;
            }
            if ($this->stateOf($tool, $mine, $householdId)['on']) {
                $out[] = $tool;
            }
        }

        // Lane assistant-modes (W-0733): the toolkits of the person's current mode are tried first. Nothing is switched on or off.
        return \App\Services\Assistant\Modes\ModeTools::first($userId, $out);
    }

    /**
     * What the tools page shows one person: every tool and toolkit with the state of each switch.
     * $households are the households the person heads: id and name.
     *
     * @param  list<array{id: string, name: string}>  $households
     * @return array{toolkits: list<array<string, mixed>>, tools: list<array<string, mixed>>, households: list<array<string, mixed>>}
     */
    public function listing(string $userId, array $households = []): array
    {
        $mine = $this->choices->get($userId, 'tools') ?? [];
        $node = $this->offRows(self::NODE);
        $toolkits = [];
        foreach (self::TOOLKITS as $id => $kit) {
            $toolkits[] = ['id' => $id, 'name' => \App\Support\Words::of($kit['name']), 'note' => __($kit['note']),
                'node_off' => isset($node['toolkit'][$id]),
                'mine_off' => ! empty(($mine['toolkits_off'] ?? [])[$id])];
        }
        $tools = [];
        foreach (self::all() as $tool) {
            $tools[] = $tool + [
                'kit_on' => $this->kits->on($tool['kit']),
                'node_off' => isset($node['tool'][$tool['id']]),
                'mine_off' => ! empty(($mine['off'] ?? [])[$tool['id']]),
                'on' => $this->stateOf($tool, $mine, null)['on'],
            ];
        }
        $homes = [];
        foreach ($households as $h) {
            $rows = $this->offRows((string) $h['id']);
            $homes[] = ['id' => (string) $h['id'], 'name' => (string) $h['name'], 'tools_off' => array_keys($rows['tool']), 'toolkits_off' => array_keys($rows['toolkit'])];
        }

        return ['toolkits' => $toolkits, 'tools' => $tools, 'households' => $homes];
    }

    /**
     * A person switches a tool or a toolkit for their own assistant.
     * Returns a sentence when it cannot be done, else null.
     */
    public function setPerson(string $userId, string $kind, string $id, bool $on): ?string
    {
        if (($problem = $this->problem($kind, $id, $on)) !== null) {
            return $problem;
        }
        $mine = $this->choices->get($userId, 'tools') ?? [];
        $key = $kind === 'toolkit' ? 'toolkits_off' : 'off';
        $map = is_array($mine[$key] ?? null) ? $mine[$key] : [];
        if ($on) {
            unset($map[$id]);
        } else {
            $map[$id] = true;
        }
        $mine[$key] = $map;
        // An empty map is saved as an object, so the page reads it the same way each time.
        foreach (['off', 'toolkits_off'] as $k) {
            if (! is_array($mine[$k] ?? null) || $mine[$k] === []) {
                $mine[$k] = new \stdClass;
            }
        }
        $this->choices->put($userId, 'tools', $mine);

        return null;
    }

    /**
     * The head of a household switches a tool or a toolkit for the household's shared display.
     * The caller checks that the person is the head. Returns a sentence when it cannot be done.
     */
    public function setHousehold(string $householdId, string $kind, string $id, bool $on, string $byUserId): ?string
    {
        if (($problem = $this->problem($kind, $id, $on)) !== null) {
            return $problem;
        }

        return $this->write($householdId, 'household', $kind, $id, $on, $byUserId);
    }

    /**
     * The node operator forbids or allows a tool or a toolkit for everyone on this node.
     * The caller checks that the person is the operator. Returns a sentence when it cannot be done.
     */
    public function setNode(string $kind, string $id, bool $on, string $byUserId): ?string
    {
        if (($problem = $this->problem($kind, $id, false)) !== null) {
            return $problem;
        }

        return $this->write(self::NODE, 'node', $kind, $id, $on, $byUserId);
    }

    /** The reason a switch is refused: an unknown id, or switching on what the node forbids. */
    private function problem(string $kind, string $id, bool $on): ?string
    {
        if ($kind === 'toolkit') {
            if (! isset(self::TOOLKITS[$id])) {
                return __('That toolkit does not exist.');
            }
            if ($on && isset($this->offRows(self::NODE)['toolkit'][$id])) {
                return __('This box does not allow that toolkit.');
            }

            return null;
        }
        $tool = $kind === 'tool' ? self::find($id) : null;
        if ($tool === null) {
            return __('That tool does not exist.');
        }
        if ($on && $this->ownerOff(self::NODE, $tool)) {
            return __('This box does not allow that tool.');
        }

        return null;
    }

    /** Adds or removes one "off" row of an owner. */
    private function write(string $owner, string $ownerKind, string $kind, string $id, bool $on, string $byUserId): ?string
    {
        if (! $this->tableExists()) {
            return __('This box needs a database update before that can be saved.');
        }
        DB::table('assistant_tool_switches')->where(['owner' => $owner, 'kind' => $kind, 'subject' => $id])->delete();
        if (! $on) {
            DB::table('assistant_tool_switches')->insert([
                'id' => (string) Str::uuid(), 'owner' => $owner, 'owner_kind' => $ownerKind, 'kind' => $kind, 'subject' => $id,
                'set_by' => $byUserId, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        unset($this->rows[$owner]);

        return null;
    }

    /** @param array<string, mixed> $tool */
    private function ownerOff(string $owner, array $tool): bool
    {
        $rows = $this->offRows($owner);

        return isset($rows['tool'][$tool['id']]) || isset($rows['toolkit'][$tool['toolkit']]);
    }

    /**
     * The tools and toolkits one owner switched off. One read is reused for a few seconds.
     *
     * @return array{tool: array<string, bool>, toolkit: array<string, bool>}
     */
    private function offRows(string $owner): array
    {
        if (isset($this->rows[$owner]) && (microtime(true) - ($this->readAt[$owner] ?? 0.0)) < self::REUSE_SECONDS) {
            return $this->rows[$owner];
        }
        $this->readAt[$owner] = microtime(true);
        $out = ['tool' => [], 'toolkit' => []];
        if ($this->tableExists()) {
            foreach (DB::table('assistant_tool_switches')->where('owner', $owner)->get(['kind', 'subject']) as $row) {
                if (isset($out[$row->kind])) {
                    $out[$row->kind][(string) $row->subject] = true;
                }
            }
        }

        return $this->rows[$owner] = $out;
    }

    /**
     * Lane routines-tools (W-0601). May the owner approve a routine step of this tool in advance?
     * Only a listed tool, and never one whose class says it asks before it acts.
     *
     * @param  array<string, mixed>  $tool  a catalog row
     */
    public static function preApprovable(array $tool): bool
    {
        return in_array($tool['id'] ?? null, self::PREAPPROVE_SAFE, true) && in_array($tool['class'] ?? null, ['R', 'W'], true);
    }

    /** A node before its database update has no switch table. Nothing is switched off there. */
    private function tableExists(): bool
    {
        return $this->hasTable ??= Schema::hasTable('assistant_tool_switches');
    }
}
