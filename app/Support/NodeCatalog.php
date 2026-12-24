<?php

namespace App\Support;

/**
 * Catalog behind the node surfaces: the datastores a person owns, the audiences that may see
 * them, the bundled tools a box can add, the outside services worth connecting, and the
 * inventory ported from the Jarvis assistant (tools, safety classes, surface levels, brains).
 *
 * This is design data, not user data. A row says what exists or what is offered. A person's own
 * choices (who sees what, which bundles are on) are stored per owner and joined in the controller
 * once the wiring items land. Status values: built, partial, planned.
 *
 * Every text for a person goes through __() here, so each page and each service that reads a row
 * gets it in the language of the reader. A code reads the id, never the name. A product name
 * (Twilio, Kodi) stands as it is.
 */
class NodeCatalog
{
    /** Rings from the who-sees-what design, nearest first. */
    public const AUDIENCES = [
        ['id' => 'me', 'label' => 'Only me'],
        ['id' => 'contact', 'label' => 'One contact'],
        ['id' => 'household', 'label' => 'Household'],
        ['id' => 'organization', 'label' => 'Organization'],
        ['id' => 'community', 'label' => 'Community'],
        ['id' => 'public', 'label' => 'Public'],
    ];

    /** Rights the assistant can hold on a datastore, set by the data owner. */
    public const ASSISTANT_RIGHTS = [
        ['id' => 'read', 'label' => 'Read'],
        ['id' => 'quote', 'label' => 'Quote in notes'],
        ['id' => 'write', 'label' => 'Write'],
    ];

    /** What happens to the assistant's rights when the relationship that granted them ends. */
    public const AFTER_RELATIONSHIP = [
        ['id' => 'drop', 'label' => 'Rights end at once'],
        ['id' => 'read_only', 'label' => 'Keep read access to existing items'],
        ['id' => 'sealed', 'label' => 'Notes stay sealed until the owner releases them'],
    ];

    public static function datastores(): array
    {
        return [
            ['id' => 'calendar', 'name' => __('Calendar'), 'owner' => 'individual', 'status' => 'built', 'table' => 'personal_events', 'audience' => 'me', 'replication' => 'home_box', 'assistant' => ['read'], 'after' => 'drop', 'note' => __('Events, availability, booking slots.')],
            ['id' => 'tasks', 'name' => __('Tasks and projects'), 'owner' => 'individual', 'status' => 'built', 'table' => 'personal_tasks', 'audience' => 'me', 'replication' => 'home_box', 'assistant' => ['read', 'write'], 'after' => 'drop', 'note' => __('Tasks, projects, reminders.')],
            ['id' => 'contacts', 'name' => __('Contacts and CRM'), 'owner' => 'individual', 'status' => 'built', 'table' => 'crm_contacts', 'audience' => 'me', 'replication' => 'home_box', 'assistant' => ['read'], 'after' => 'drop', 'note' => __('People, notes, follow-ups, relationship labels.')],
            ['id' => 'inbox', 'name' => __('Mail and drafts'), 'owner' => 'individual', 'status' => 'built', 'table' => 'mail_messages', 'audience' => 'me', 'replication' => 'home_box', 'assistant' => ['read'], 'after' => 'drop', 'note' => __('The assistant drafts. The owner approves every send.')],
            ['id' => 'messages', 'name' => __('Private rooms and messages'), 'owner' => 'individual', 'status' => 'built', 'table' => null, 'audience' => 'contact', 'replication' => 'home_box', 'assistant' => [], 'after' => 'drop', 'note' => __('Matrix rooms. End-to-end content stays closed to the assistant unless the owner opens a room.')],
            ['id' => 'vault', 'name' => __('Secret vault'), 'owner' => 'individual', 'status' => 'built', 'table' => 'user_secrets', 'audience' => 'me', 'replication' => 'home_box', 'assistant' => [], 'after' => 'drop', 'note' => __('Values never reach the assistant. Tools use a scoped key instead.')],
            ['id' => 'profile', 'name' => __('Profile and external links'), 'owner' => 'individual', 'status' => 'planned', 'table' => null, 'audience' => 'public', 'replication' => 'community_copy', 'assistant' => ['read', 'write'], 'after' => 'read_only', 'note' => __('Profile card, link records with an audience each.')],
            ['id' => 'assistant_memory', 'name' => __('Assistant memory'), 'owner' => 'individual', 'status' => 'built', 'table' => 'personal_notes', 'audience' => 'me', 'replication' => 'home_box', 'assistant' => ['read', 'write'], 'after' => 'sealed', 'note' => __('Notes the assistant writes for recall. Belongs to the user and travels with them.')],
            ['id' => 'smart_home', 'name' => __('Smart home and TV'), 'owner' => 'individual', 'status' => 'built', 'table' => 'user_integrations', 'audience' => 'me', 'replication' => 'home_box', 'assistant' => [], 'after' => 'drop', 'note' => __('Devices reached through your Home Assistant. The credential stays in your vault.')],
            ['id' => 'workflows', 'name' => __('Pipelines and routines'), 'owner' => 'individual', 'status' => 'built', 'table' => 'routines', 'audience' => 'me', 'replication' => 'home_box', 'assistant' => [], 'after' => 'drop', 'note' => __('Your routines, their runs and their step charts. The box runs them itself. An outside workflow program is an optional second list.')],
            ['id' => 'sms', 'name' => __('Text messages and phone'), 'owner' => 'individual', 'status' => 'built', 'table' => 'user_integrations', 'audience' => 'me', 'replication' => 'home_box', 'assistant' => [], 'after' => 'drop', 'note' => __('Texts and calls on your own lines. Sending and dialing are always your own action.')],
            ['id' => 'media_library', 'name' => __('Media library'), 'owner' => 'individual', 'status' => 'built', 'table' => 'user_integrations', 'audience' => 'me', 'replication' => 'home_box', 'assistant' => [], 'after' => 'drop', 'note' => __('A folder on this box you choose. Only you can browse and play it.')],
            ['id' => 'files', 'name' => __('Personal files'), 'owner' => 'individual', 'status' => 'planned', 'table' => null, 'audience' => 'me', 'replication' => 'volunteer_copies', 'assistant' => ['read'], 'after' => 'drop', 'note' => __('Documents and media. Encrypted copies on volunteer boxes.')],
            ['id' => 'household_calendar', 'name' => __('Household calendar and chores'), 'owner' => 'household', 'status' => 'planned', 'table' => null, 'audience' => 'household', 'replication' => 'volunteer_copies', 'assistant' => ['read', 'write'], 'after' => 'drop', 'note' => __('Shared by the household. Rights follow the household presets.')],
            ['id' => 'household_files', 'name' => __('Household shared files'), 'owner' => 'household', 'status' => 'planned', 'table' => null, 'audience' => 'household', 'replication' => 'volunteer_copies', 'assistant' => ['read'], 'after' => 'sealed', 'note' => __('Shared ownership set when the store is made.')],
            ['id' => 'household_notes', 'name' => __('Household notes'), 'owner' => 'household', 'status' => 'built', 'table' => 'personal_notes', 'audience' => 'household', 'replication' => 'home_box', 'assistant' => ['read'], 'after' => 'drop', 'note' => __('Notes a household shares with its members.')],
            ['id' => 'organization_records', 'name' => __('Organization records'), 'owner' => 'organization', 'status' => 'partial', 'table' => null, 'audience' => 'organization', 'replication' => 'community_copy', 'assistant' => ['read'], 'after' => 'drop', 'note' => __('Members, boards, ledgers, minutes. Officers set the policy.')],
            ['id' => 'community_record', 'name' => __('Community record'), 'owner' => 'community', 'status' => 'built', 'table' => null, 'audience' => 'public', 'replication' => 'community_copy', 'assistant' => ['read', 'quote'], 'after' => 'sealed', 'note' => __('Public square, halls, laws. Closed-session material follows the representatives\' policy.')],
            // Lane posts-reach (W-0541): the posts a person, a household or an organization can let a linked node read.
            ['id' => 'posts', 'name' => __('Posts'), 'owner' => 'individual', 'status' => 'built', 'table' => null, 'audience' => 'me', 'replication' => 'home_box', 'assistant' => [], 'after' => 'drop', 'note' => __('Your posts for everyone, and for the circles that name a person on the linked box.')],
            ['id' => 'household_posts', 'name' => __('Household posts'), 'owner' => 'household', 'status' => 'built', 'table' => null, 'audience' => 'household', 'replication' => 'home_box', 'assistant' => [], 'after' => 'drop', 'note' => __('Posts written for the household, for a member on another box.')],
            ['id' => 'organization_posts', 'name' => __('Organization posts'), 'owner' => 'organization', 'status' => 'built', 'table' => null, 'audience' => 'organization', 'replication' => 'home_box', 'assistant' => [], 'after' => 'drop', 'note' => __('Posts written for the organization, for a member on another box.')],
        ];
    }

    /** The word for a status or an owner of a store, in the language of the reader. An unknown code stays a code. */
    public static function word(string $code): string
    {
        return match ($code) {
            'built' => __('built'),
            'partial' => __('partial'),
            'planned' => __('planned'),
            'individual' => __('individual'),
            'household' => __('household'),
            'organization' => __('organization'),
            'community' => __('community'),
            default => $code,
        };
    }

    public static function replication(): array
    {
        return [
            ['id' => 'home_box', 'label' => __('This box only'), 'note' => __('No copies leave the box.')],
            ['id' => 'volunteer_copies', 'label' => __('Encrypted copies on volunteer boxes'), 'note' => __('Holders see ciphertext only. Proofs show a copy is intact.')],
            ['id' => 'community_copy', 'label' => __('Community copy'), 'note' => __('A community box keeps a copy for the audience that may read it.')],
        ];
    }

    /** The peer circle and consent-ledger choices. */
    public static function sharing(): array
    {
        return [
            'paths' => [
                ['id' => 'lan', 'label' => __('Same network'), 'note' => __('Boxes on one LAN talk directly.')],
                ['id' => 'direct', 'label' => __('Direct over the internet'), 'note' => __('Signed grant, both boxes reachable.')],
                ['id' => 'relay', 'label' => __('Community relay'), 'note' => __('The relay carries ciphertext only.')],
                ['id' => 'tree', 'label' => __('Community tree'), 'note' => __('Last resort, up the name chain.')],
            ],
            'resources' => [
                ['id' => 'storage', 'label' => __('Storage'), 'unit' => 'GB', 'note' => __('Disk others may use for encrypted copies.')],
                ['id' => 'compute', 'label' => __('Compute'), 'unit' => __('hours per week'), 'note' => __('Model or job time lent through a subkey.')],
                ['id' => 'bandwidth', 'label' => __('Relay bandwidth'), 'unit' => __('GB per month'), 'note' => __('Traffic this box may carry for peers.')],
                ['id' => 'hours', 'label' => __('People hours'), 'unit' => __('hours per month'), 'note' => __('Time offered to the community.')],
            ],
            'link_kinds' => [__('Household to household'), __('Household to organization'), __('Organization to organization'), __('Person to person')],
            'grant_scopes' => [__('Sync members'), __('Share a calendar'), __('Share a datastore'), __('Direct messages and calls'), __('Lend storage'), __('Lend compute')],
        ];
    }

    public static function bundles(): array
    {
        return [
            ['id' => 'home', 'name' => __('Home and devices'), 'status' => 'running', 'parts' => ['Home Assistant', 'Mosquitto (MQTT)', __('Wyoming voice: openWakeWord, Whisper, Piper')], 'ram_mb' => 1200, 'disk_gb' => 12, 'connects' => __('Tasks and notifications'), 'note' => __('Devices, scenes, voice satellites.')],
            ['id' => 'monitoring', 'name' => __('Monitoring'), 'status' => 'planned', 'parts' => [__('UniFi network controller (running)'), __('Zabbix with an agent on every box (planned)'), __('Central syslog (planned)')], 'ram_mb' => 1500, 'disk_gb' => 20, 'connects' => __('Tasks for the IT role'), 'note' => __('The old Zabbix server has been stopped since June.')],
            ['id' => 'automation', 'name' => __('Automation hub'), 'status' => 'running', 'parts' => [__('n8n (optional)')], 'ram_mb' => 600, 'disk_gb' => 3, 'connects' => __('Scoped keys and webhooks'), 'note' => __('Optional. The box runs its routines, the tool catalog and the pipelines page itself. An outside workflow program adds a second list only.')],
            ['id' => 'media', 'name' => __('Media'), 'status' => 'running', 'parts' => ['Kodi', 'Jellyfin', 'Deluge'], 'ram_mb' => 1200, 'disk_gb' => 500, 'connects' => __('Files and TV surface'), 'note' => __('Shared library for the TV.')],
            ['id' => 'brains', 'name' => __('AI brains'), 'status' => 'running', 'parts' => [__('Ollama gateway'), __('Coding assistant for long jobs'), __('Any OpenAI-compatible endpoint')], 'ram_mb' => 4000, 'disk_gb' => 30, 'connects' => __('Assistant keyset'), 'note' => __('Local models need the most memory. Cloud endpoints need none.')],
            ['id' => 'voice', 'name' => __('Voice and screens'), 'status' => 'running', 'parts' => [__('Standalone assistant app'), __('Softphone'), __('Voice satellites')], 'ram_mb' => 300, 'disk_gb' => 2, 'connects' => __('Assistant surfaces'), 'note' => __('TV, speakers, phone.')],
            ['id' => 'office', 'name' => __('Tasks, calendar and mail replacements'), 'status' => 'planned', 'parts' => ['Vikunja', 'Radicale', 'Stalwart'], 'ram_mb' => 700, 'disk_gb' => 10, 'connects' => __('Native tasks, calendar, inbox'), 'note' => __('Only where the native tools are not enough.')],
            ['id' => 'files', 'name' => __('Files and office'), 'status' => 'planned', 'parts' => ['Nextcloud', __('Collabora or OnlyOffice')], 'ram_mb' => 2000, 'disk_gb' => 100, 'connects' => __('Personal and household files'), 'note' => __('Large. Fits a home server, not a Pi.')],
            ['id' => 'chat', 'name' => __('Notifications and chat'), 'status' => 'planned', 'parts' => ['ntfy', __('Mattermost, Element or Zulip')], 'ram_mb' => 800, 'disk_gb' => 10, 'connects' => __('Rooms and push'), 'note' => __('For teams that want more than Matrix rooms.')],
        ];
    }

    /**
     * The outside services on the page Tools to add (work row W-0527). Each one opens a guided setup:
     * "setups" names the page of each (label: the word of the link). A connected service has its setup
     * at /connections/services/<id>/setup. A service that calls this box with a key (Alexa) has it at
     * /connections/setup/<id>. The setup prepares the steps; a key goes into the vault on the page that
     * owns it, and a check confirms the connection.
     */
    public static function externalConnections(): array
    {
        $service = fn (string $id, string $label = 'setup') => ['label' => $label, 'href' => '/connections/services/'.$id.'/setup'];

        return [
            ['id' => 'google', 'name' => __('Google account'), 'kind' => __('Mail, calendar, contacts'), 'how' => __('Account sign-in. Token in the vault.'), 'status' => 'built', 'setups' => [$service('google')]],
            ['id' => 'microsoft', 'name' => __('Microsoft account'), 'kind' => __('Mail, calendar, Teams'), 'how' => __('Account sign-in. Token in the vault.'), 'status' => 'built', 'setups' => [$service('microsoft')]],
            ['id' => 'twilio', 'name' => __('Twilio'), 'kind' => __('Phone numbers and texts'), 'how' => __('API key in the vault.'), 'status' => 'built', 'setups' => [$service('texts', 'setup_texts'), $service('phone', 'setup_phone')]],
            ['id' => 'alexa', 'name' => __('Alexa'), 'kind' => __('Spoken phrases'), 'how' => __('A private skill calls this node with a key of its person. Surface level S2.'), 'status' => 'built', 'setups' => [['label' => 'setup', 'href' => '/connections/setup/alexa']]],
            ['id' => 'telegram', 'name' => __('Telegram bot'), 'kind' => __('Messages'), 'how' => __('Bot token in the vault.'), 'status' => 'built', 'setups' => [$service('telegram')]],
            ['id' => 'whatsapp', 'name' => __('WhatsApp Business'), 'kind' => __('Messages'), 'how' => __('Business account. Number stays private by default.'), 'status' => 'built', 'setups' => [$service('whatsapp')]],
            ['id' => 'cloudflare', 'name' => __('Cloudflare'), 'kind' => __('Tunnel and DNS'), 'how' => __('API token in the vault. The tunnel is set on the reach page.'), 'status' => 'built', 'setups' => [$service('cloudflare')]],
            ['id' => 'cloud_models', 'name' => __('Cloud model provider'), 'kind' => __('Assistant compute'), 'how' => __('Own key in the vault, or a subkey from a community.'), 'status' => 'built', 'setups' => [$service('model')]],
        ];
    }

    /**
     * The assistant's tools, in the shape the node pages read. The tool catalog service owns the list.
     * Safety class: R read, W reversible write, A needs approval.
     */
    public static function assistantTools(): array
    {
        return \App\Services\Assistant\ToolCatalog::legacyRows();
    }

    public static function safetyClasses(): array
    {
        return [
            ['id' => 'R', 'label' => __('Read only'), 'note' => __('Runs without asking.')],
            ['id' => 'W', 'label' => __('Reversible write'), 'note' => __('Runs, and the owner can undo it.')],
            ['id' => 'A', 'label' => __('Needs approval'), 'note' => __('Money, messages sent as the owner, deletes, bookings for others.')],
        ];
    }

    public static function surfaceLevels(): array
    {
        return [
            ['id' => 'S1', 'label' => __('Owner verified'), 'note' => __('The app signed in, or a satellite at home.')],
            ['id' => 'S2', 'label' => __('Linked voice assistant'), 'note' => __('Alexa or a speaker on the owner\'s devices. Approval-class actions ask first.')],
            ['id' => 'S3', 'label' => __('Phone caller'), 'note' => __('Limits follow the caller\'s CRM class.')],
        ];
    }

    /** The assistant's surfaces: where a person can speak or type to it. */
    public static function assistantSurfaces(): array
    {
        return [
            ['id' => 'app_chat', 'name' => __('App chat and drawer'), 'level' => 'S1', 'status' => 'partial', 'note' => __('Drawer on every page. Browser speech to text and voice capture.')],
            ['id' => 'tv', 'name' => __('TV screen'), 'level' => 'S1', 'status' => 'planned', 'note' => __('Standalone assistant app. Pages and answers routed to a screen on request.')],
            ['id' => 'satellite', 'name' => __('Voice satellites'), 'level' => 'S1', 'status' => 'planned', 'note' => __('Wake word, speech to text, speech back.')],
            ['id' => 'alexa', 'name' => __('Alexa'), 'level' => 'S2', 'status' => 'partial', 'note' => __('A private skill reaches the same tools as a room microphone.')],
            ['id' => 'phone', 'name' => __('Phone line'), 'level' => 'S3', 'status' => 'planned', 'note' => __('Callers get the tools their CRM class allows.')],
            ['id' => 'telegram', 'name' => __('Messaging bots'), 'level' => 'S2', 'status' => 'partial', 'note' => __('Telegram and WhatsApp: the box sends a message after your yes. It takes no messages in.')],
        ];
    }

    /** Jarvis app tabs and what each becomes inside this app. */
    public static function jarvisInventory(): array
    {
        return [
            ['id' => 'phone', 'name' => __('Phone'), 'jarvis' => __('Softphone, pending call shared by voice and screen'), 'here' => __('Calls through LiveKit and SIP'), 'status' => 'planned', 'item' => 'W-0502'],
            ['id' => 'texts', 'name' => __('Texts'), 'jarvis' => __('Text inbox with dictated replies'), 'here' => __('Messenger and carrier texts'), 'status' => 'planned', 'item' => 'W-0509'],
            ['id' => 'contacts', 'name' => __('Contacts'), 'jarvis' => __('Search and call'), 'here' => __('Contacts and CRM (built)'), 'status' => 'partial', 'item' => 'W-0509'],
            ['id' => 'calendar', 'name' => __('Calendar'), 'jarvis' => __('Framed dashboard'), 'here' => __('Calendar (built)'), 'status' => 'partial', 'item' => 'W-0509'],
            ['id' => 'projects', 'name' => __('Projects'), 'jarvis' => __('Framed dashboard'), 'here' => __('Tasks and projects (built)'), 'status' => 'partial', 'item' => 'W-0509'],
            ['id' => 'comms', 'name' => __('Comms'), 'jarvis' => __('Unified mail view'), 'here' => __('Inbox and approval queue (built)'), 'status' => 'partial', 'item' => 'W-0509'],
            ['id' => 'chat', 'name' => __('Chat'), 'jarvis' => __('Assistant chat with swappable brains and per-turn usage'), 'here' => __('Assistant drawer and assistant page'), 'status' => 'partial', 'item' => 'W-0509'],
            ['id' => 'apps', 'name' => __('Apps'), 'jarvis' => __('Add an app to the tab list'), 'here' => __('Bundles page'), 'status' => 'partial', 'item' => 'W-0510'],
            ['id' => 'display', 'name' => __('Display relay'), 'jarvis' => __('One window at a time on the TV'), 'here' => __('Screen routing from the assistant'), 'status' => 'planned', 'item' => 'W-0520'],
            ['id' => 'tabcontrol', 'name' => __('Tab control by voice'), 'jarvis' => __('One bridge call per tab, spoken answer returned'), 'here' => __('Tool catalog act and speech fields'), 'status' => 'planned', 'item' => 'W-0520'],
        ];
    }
}
